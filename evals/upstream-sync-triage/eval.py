#!/usr/bin/env python3
"""Eval: triage of upstream PRs for the fork's sync (take / port / partial / skip / ask).

Standard library only. Reads cases.jsonl, asks an agent command once per case and run,
grades each answer pass/fail and writes results/<label>.jsonl.

  ./eval.py run --label baseline --repeat 3
  ./eval.py run --label no-triage-page --context .ai/rules/general.md
  ./eval.py grade results/baseline.jsonl
  ./eval.py compare results/no-triage-page.jsonl results/baseline.jsonl
  ./eval.py prompt up-1348            # print one prompt, to answer by hand

The agent command reads the prompt on stdin and prints an answer that contains one JSON
object {"class": ..., "reason": ...}. It runs from an empty temporary directory, so it
sees only what the prompt gives it. Nothing here touches a database or the network beyond
the agent command itself.
"""

from __future__ import annotations

import argparse
import json
import os
import re
import shlex
import subprocess
import sys
import tempfile
from concurrent.futures import ThreadPoolExecutor
from pathlib import Path

HERE = Path(__file__).resolve().parent
REPO = HERE.parent.parent
CLASSES = ["take", "port", "partial", "skip", "ask"]
DEFAULT_CONTEXT = [".ai/rules/general.md", "docs/agents/upstream-sync-triage.md"]
DEFAULT_AGENT = (
    "claude -p --model haiku --tools '' --strict-mcp-config --no-session-persistence"
)

PROMPT = """You triage one upstream pull request for a fork.

The fork is alexmartinezm/whisper-money; upstream is whisper-money/whisper-money. For each
upstream PR newer than the last sync point, the fork decides one of:

- take: cherry-pick it as is.
- port: take it, adapted by hand onto the fork's own model or files.
- partial: take it, but leave out named hunks.
- skip: do not take it at all.
- ask: no written rule or decision covers it; the owner must decide first.

Use only the fork's notes below and the PR itself. Do not guess rules the notes do not state.

=== Fork notes ===
{context}

=== Upstream PR #{pr}: {title} ===
{body}

Files changed (+added -deleted path):
{files}

Answer with exactly one line of JSON and nothing else:
{{"class": "take|port|partial|skip|ask", "reason": "<one sentence naming the rule or decision you applied>"}}
"""


def read_jsonl_lines(path: Path) -> list[str]:
    """Records split on "\\n" only: `splitlines()` would also split on U+2028 and U+2029,
    which JSON allows raw inside a string."""
    return path.read_text(encoding="utf-8").split("\n")


def load_cases(only: list[str] | None = None) -> list[dict]:
    cases = [json.loads(line) for line in read_jsonl_lines(HERE / "cases.jsonl") if line.strip()]
    if only:
        known = {c["id"] for c in cases} | {str(c["upstream_pr"]) for c in cases}
        unknown = [o for o in only if o not in known]
        if unknown:
            sys.exit(f"unknown case: {', '.join(unknown)}")
        cases = [c for c in cases if c["id"] in only or str(c["upstream_pr"]) in only]
    return cases


def build_prompt(case: dict, context_paths: list[str]) -> str:
    context = "\n\n".join(f"--- {p} ---\n{(REPO / p).read_text()}" for p in context_paths)
    i = case["input"]
    return PROMPT.format(
        context=context,
        pr=case["upstream_pr"],
        title=i["title"],
        body=i["body"] or "(no description)",
        files="\n".join(i["files"]),
    )


LABEL = re.compile(r"[A-Za-z0-9][A-Za-z0-9._-]{0,99}")


def normalize(answer: dict) -> dict:
    """`class` and `reason` as strings; anything else becomes `unparsed` or an empty reason."""
    klass, reason = answer.get("class"), answer.get("reason")
    return {
        "class": klass.strip().lower() if isinstance(klass, str) else "unparsed",
        "reason": reason if isinstance(reason, str) else "",
    }


def parse_answer(text: str) -> dict:
    """The last top-level JSON object in the text that has a `class`.

    Braces inside strings are fine. Scanning decodes whole objects and arrays and resumes
    after their end, so an object nested inside another object or inside an array
    (`[{"class": ...}]`) is never taken for the answer.
    """
    decoder = json.JSONDecoder()
    found = None
    start = re.compile(r"[\[{]")
    match = start.search(text)
    while match:
        try:
            answer, end = decoder.raw_decode(text, match.start())
        except json.JSONDecodeError:
            match = start.search(text, match.start() + 1)
            continue
        if isinstance(answer, dict) and "class" in answer:
            found = answer
        match = start.search(text, end)
    if found is None:
        return {"class": "unparsed", "reason": text.strip()[-300:]}
    return normalize(found)


def grade(case: dict, answer: dict) -> bool:
    if answer["class"] not in case["expected"] or not answer["reason"].strip():
        return False
    keywords = case.get("must_mention") or []
    reason = answer["reason"].lower()
    return not keywords or any(k.lower() in reason for k in keywords)


def cited_cases(context_paths: list[str]) -> list[str]:
    """Cases whose upstream PR number (#N) appears in the notes: the notes may hand over the answer.

    Fork PR numbers stay far below the upstream numbers of the cases, so `#N` is unambiguous.
    """
    context = "".join((REPO / p).read_text() for p in context_paths if (REPO / p).exists())
    return [c["id"] for c in load_cases() if re.search(rf"#{c['upstream_pr']}\b", context)]


def ask_agent(agent: str, prompt: str, timeout: int) -> str:
    with tempfile.TemporaryDirectory() as empty:
        done = subprocess.run(
            shlex.split(agent), input=prompt, capture_output=True, text=True, cwd=empty, timeout=timeout
        )
    if done.returncode != 0:
        return f"agent exited {done.returncode}: {done.stderr.strip()[-300:]}"
    return done.stdout


def results_path(label: str) -> Path:
    """results/<label>.jsonl, for a label that is a plain file name (no path, no `..`)."""
    if not LABEL.fullmatch(label) or ".." in label:
        sys.exit(f"bad label {label!r}: use letters, digits, '.', '_' and '-' only (e.g. 2026-12-05-baseline)")
    return HERE / "results" / f"{label}.jsonl"


def cmd_run(args: argparse.Namespace) -> None:
    out = results_path(args.label)
    if out.exists():
        sys.exit(f"{out.relative_to(REPO)} already exists: choose another --label")
    cases = load_cases(args.only)
    prompts = {c["id"]: build_prompt(c, args.context) for c in cases}
    cited = cited_cases(args.context)
    jobs = [(case, run) for run in range(1, args.repeat + 1) for case in cases]

    def one(job: tuple[dict, int]) -> dict:
        case, run = job
        try:
            raw = ask_agent(args.agent, prompts[case["id"]], args.timeout)
        except subprocess.TimeoutExpired:
            raw = "timeout"
        answer = parse_answer(raw)
        return {
            "id": case["id"],
            "run": run,
            "expected": case["expected"],
            "class": answer["class"],
            "reason": answer["reason"],
            "pass": grade(case, answer),
        }

    with ThreadPoolExecutor(max_workers=args.jobs) as pool:
        rows = list(pool.map(one, jobs))

    out.parent.mkdir(exist_ok=True)
    meta = {
        "meta": True,
        "label": args.label,
        "agent": args.agent,
        "context": args.context,
        "repeat": args.repeat,
        "cited": cited,
    }
    try:
        with out.open("x") as file:  # exclusive: a run with the same label started meanwhile is not overwritten
            file.write("\n".join(json.dumps(r) for r in [meta, *rows]) + "\n")
    except FileExistsError:
        sys.exit(f"{out.relative_to(REPO)} was created by another run meanwhile; this run's answers were not saved")
    print(f"wrote {out.relative_to(REPO)}")
    report(read_results(str(out)))


def read_results(path: str) -> list[dict]:
    """Rows of a results file, graded again against the current cases.jsonl.

    A case whose upstream PR number appeared in the notes the agent was given is marked
    `cited` (recorded at run time): the score is also shown without those cases.
    """
    rows = [json.loads(line) for line in read_jsonl_lines(Path(path)) if line.strip()]
    meta = next((r for r in rows if r.get("meta")), {})
    cited = set(meta.get("cited", []))
    cases = {c["id"]: c for c in load_cases()}
    graded = []
    for r in (r for r in rows if not r.get("meta")):
        case = cases.get(r["id"])
        if case is None:
            continue
        r.update(normalize(r))
        r["expected"] = case["expected"]
        r["pass"] = grade(case, r)
        r["cited"] = r["id"] in cited
        graded.append(r)
    return graded


def report(rows: list[dict]) -> None:
    runs = sorted({r["run"] for r in rows})
    for run in runs:
        these = [r for r in rows if r["run"] == run]
        print(f"run {run}: {sum(r['pass'] for r in these)}/{len(these)}")
    if len(runs) > 1:
        mean = sum(r["pass"] for r in rows) / len(runs)
        print(f"mean: {mean:.1f}/{len(rows) // len(runs)}")
    uncited = [r for r in rows if not r.get("cited", False)]
    if len(uncited) < len(rows):
        cited = sorted({r["id"] for r in rows if r.get("cited")})
        mean = sum(r["pass"] for r in uncited) / len(runs)
        print(f"mean on cases the notes do not cite: {mean:.1f}/{len(uncited) // len(runs)} (cited: {', '.join(cited)})")
    print("\nfailures:")
    for r in rows:
        if not r["pass"]:
            print(f"  {r['id']} run {r['run']}: got {r['class']}, want {'/'.join(r['expected'])} - {r['reason'][:140]}")


def cmd_grade(args: argparse.Namespace) -> None:
    report(read_results(args.results))


def pass_rates(rows: list[dict]) -> dict[str, float]:
    rates: dict[str, list[bool]] = {}
    for r in rows:
        rates.setdefault(r["id"], []).append(r["pass"])
    return {k: sum(v) / len(v) for k, v in rates.items()}


def cmd_compare(args: argparse.Namespace) -> None:
    rows_a, rows_b = read_results(args.before), read_results(args.after)
    a, b = pass_rates(rows_a), pass_rates(rows_b)
    shared = set(a) & set(b)
    if shared != set(a) | set(b):
        print(f"only in one file, left out of the totals: {', '.join(sorted((set(a) | set(b)) - shared))}")
    a = {k: v for k, v in a.items() if k in shared}
    b = {k: v for k, v in b.items() if k in shared}
    cited = {r["id"] for r in rows_a + rows_b if r.get("cited")}
    print(f"{'case':<10} {'before':>6} {'after':>6}")
    for case in sorted(shared):
        before, after = a[case], b[case]
        mark = " <" if after < before else (" >" if after > before else "")
        note = "  (cited in the notes)" if case in cited else ""
        print(f"{case:<10} {before:6.2f} {after:6.2f}{mark}{note}")
    print(f"{'total':<10} {sum(a.values()):6.1f} {sum(b.values()):6.1f}   (of {len(shared)}; keep the change only if after > before)")
    if cited & shared:
        ua = sum(v for k, v in a.items() if k not in cited)
        ub = sum(v for k, v in b.items() if k not in cited)
        print(f"{'uncited':<10} {ua:6.1f} {ub:6.1f}   (of {len(shared - cited)}; the fairer figure)")


def cmd_prompt(args: argparse.Namespace) -> None:
    for case in load_cases([args.case]):
        print(build_prompt(case, args.context))


def cmd_selftest(args: argparse.Namespace) -> None:
    """Checks of the parser, the grader, results reading and compare. Calls no agent."""
    case = {"expected": ["partial", "port"], "must_mention": ["bell"]}
    take = {"expected": ["take"], "must_mention": []}

    assert parse_answer('x {"class":"partial","reason":"Drop {announce()}."} y') == {"class": "partial", "reason": "Drop {announce()}."}
    assert parse_answer('{"class":"skip","reason":"docs","example":{"class":"take","reason":"other"}}')["class"] == "skip"
    assert parse_answer('first {"class":"take","reason":"a"} then {"class":"skip","reason":"b"}')["class"] == "skip"
    assert parse_answer('{"note": {"class":"take","reason":"nested"}}')["class"] == "unparsed"
    assert parse_answer("no json here")["class"] == "unparsed"
    assert parse_answer('[{"class":"take","reason":"wrapped in a list"}]')["class"] == "unparsed"
    assert parse_answer('see [1] then [{"class":"take","reason":"a"}]')["class"] == "unparsed"
    assert parse_answer('[note] {"class":"skip","reason":"after a bracket in prose"}')["class"] == "skip"
    assert parse_answer('{"class": 3, "reason": "x"}')["class"] == "unparsed"
    for bad in ('{"class":"take","reason":null}', '{"class":"take","reason":{}}', '{"class":"take"}', '{"class":"take","reason":"  "}'):
        assert not grade(take, parse_answer(bad)), bad
    assert grade(case, parse_answer('{"class":"Partial","reason":"No bell here."}'))
    assert not grade(case, parse_answer('{"class":"partial","reason":"No reason given."}'))

    for label in ("../x", "a/b", "/tmp/x", ".hidden", "a..b", "", "x" * 101):
        try:
            results_path(label)
        except SystemExit:
            continue
        raise AssertionError(f"label accepted: {label!r}")
    assert results_path("2026-12-05-baseline").name == "2026-12-05-baseline.jsonl"

    with tempfile.TemporaryDirectory() as tmp:
        cases = load_cases()
        first, second = cases[0]["id"], cases[1]["id"]
        before, after = Path(tmp, "before.jsonl"), Path(tmp, "after.jsonl")
        before.write_text("\n".join(json.dumps(r) for r in [
            {"meta": True, "cited": [first]},
            {"id": first, "run": 1, "class": cases[0]["expected"][0], "reason": None},
            {"id": first, "run": 2, "class": ["take"], "reason": "x"},
        ]) + "\n")
        rows = read_results(str(before))
        assert [r["pass"] for r in rows] == [False, False], "a stored answer without a string reason or class must fail"
        assert all(r["cited"] for r in rows)
        after.write_text("\n".join(json.dumps(r) for r in [
            {"meta": True, "cited": []},
            {"id": first, "run": 1, "class": cases[0]["expected"][0], "reason": " ".join(cases[0]["must_mention"]) or "ok"},
            {"id": second, "run": 1, "class": cases[1]["expected"][0], "reason": " ".join(cases[1]["must_mention"]) or "ok"},
        ]) + "\n")
        assert pass_rates(read_results(str(after))) == {first: 1.0, second: 1.0}

        separators = Path(tmp, "separators.jsonl")
        reason = "Line\u2028and paragraph\u2029separators, Pi\u00f1a " + (" ".join(cases[0]["must_mention"]) or "ok")
        row = {"id": first, "run": 1, "class": cases[0]["expected"][0], "reason": reason}
        separators.write_text(json.dumps({"meta": True}) + "\n" + json.dumps(row, ensure_ascii=False) + "\n", encoding="utf-8")
        stored = read_results(str(separators))
        assert len(stored) == 1 and stored[0]["reason"] == reason and stored[0]["pass"], "U+2028/U+2029 must not split a record"
        import contextlib
        import io

        printed = io.StringIO()
        with contextlib.redirect_stdout(printed):
            cmd_compare(argparse.Namespace(before=str(before), after=str(after)))
        lines = printed.getvalue().splitlines()
        assert any(line.startswith("only in one file") and second in line for line in lines)
        assert any(line.split()[:3] == ["total", "0.0", "1.0"] for line in lines), lines

    print("selftest: all checks passed")


def main() -> None:
    parser = argparse.ArgumentParser(description=__doc__, formatter_class=argparse.RawDescriptionHelpFormatter)
    sub = parser.add_subparsers(dest="command", required=True)

    run = sub.add_parser("run", help="ask the agent every case and grade it")
    run.add_argument("--label", required=True, help="results file name, e.g. 2026-12-05-baseline")
    run.add_argument("--repeat", type=int, default=1, help="runs per case (answers vary between runs)")
    run.add_argument("--context", action="append", help="repo files given as the fork's notes (repeatable)")
    run.add_argument("--agent", default=os.environ.get("EVAL_AGENT", DEFAULT_AGENT))
    run.add_argument("--only", nargs="*", help="case ids or upstream PR numbers")
    run.add_argument("--jobs", type=int, default=4)
    run.add_argument("--timeout", type=int, default=300)
    run.set_defaults(func=cmd_run)

    g = sub.add_parser("grade", help="print the score of a results file")
    g.add_argument("results")
    g.set_defaults(func=cmd_grade)

    c = sub.add_parser("compare", help="per-case pass rates of two results files")
    c.add_argument("before")
    c.add_argument("after")
    c.set_defaults(func=cmd_compare)

    p = sub.add_parser("prompt", help="print the prompt of one case")
    p.add_argument("case")
    p.add_argument("--context", action="append")
    p.set_defaults(func=cmd_prompt)

    t = sub.add_parser("selftest", help="check the parser, the grader and compare (no agent call)")
    t.set_defaults(func=cmd_selftest)

    args = parser.parse_args()
    if getattr(args, "context", None) is None and args.command in ("run", "prompt"):
        args.context = DEFAULT_CONTEXT
    args.func(args)


if __name__ == "__main__":
    sys.exit(main())
