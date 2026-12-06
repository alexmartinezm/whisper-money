# Eval: upstream sync triage

Measures one decision of the fork's most frequent agent job, the upstream sync
(41 of the 80 first-parent commits on `main` between 2026-08-01 and 2026-12-04):
given an upstream PR, does the agent answer `take`, `port`, `partial`, `skip`
or `ask` as the fork actually did? The rules under test are the fork's written
notes, by default `.ai/rules/general.md` and
`docs/agents/upstream-sync-triage.md`; the eval tells whether a change to them
helps an agent decide.

## Cases

`cases.jsonl` holds 21 real upstream PRs, each with:

- `input`: what the agent sees, the upstream commit's title, message and
  changed files (copied from the `upstream` remote's git objects, attribution
  lines removed; nothing from any database).
- `expected`: the classes that pass. Two are accepted where the fork's PR
  shows both are defensible (a port that also leaves hunks out).
- `must_mention`: when set, the answer's reason must contain one of these words
  (case-insensitive), so the right class for the wrong rule fails.
- `source`: the fork PR and the sentence of its body that gives the verdict.

Mix: 4 take, 5 port, 4 partial, 7 skip, 1 ask. They come from fork PRs #66,
#69, #72, #75, #78, #82, #83, #85, #86, #87, #91 and #95. The
history gives many more `skip` cases of the same kind (pricing, onboarding,
docs); one of each was kept, so the set does not reward repeating one rule.
Only two `ask` cases exist in the PR bodies; none was made up. One of them,
#1464 (the rename, left for the owner in fork PR #97 and taken in #101), was
dropped after the first run: the triage page now records that decision, so the
historic answer `ask` is no longer the right one with the page in hand.

Not covered: the `already` class and whether a commit applies cleanly, which
`wm-sync-map` computes mechanically, and sequencing ("belongs to another
wave"), which is planning, not triage.

## Run

From the repository root, on a machine with the `claude` CLI signed in (the
default agent runs Claude Haiku with no tools, from an empty temporary
directory, with the prompt on stdin):

```bash
python3 evals/upstream-sync-triage/eval.py run --label 2026-12-05-baseline --repeat 3
```

- `--context <file>` (repeatable) replaces the notes given to the agent.
- `--agent "<command>"` or `EVAL_AGENT` uses another agent; it must read the
  prompt on stdin and print one JSON object `{"class": …, "reason": …}`.
- `--only up-1348 up-1378` runs some cases.
- `eval.py grade <results file>` prints the score of a past run.
- `eval.py prompt up-1348` prints one prompt, to answer by hand: the eval then
  works as a checklist, comparing the answer with `expected` in `cases.jsonl`.
- `eval.py selftest` checks the parser, the grader and `compare` without
  calling any agent; run it after changing the script.

Each case and run is graded pass/fail; the script prints the score per run,
the mean and the failures, and writes `results/<label>.jsonl`. The label is a
plain file name (letters, digits, `.`, `_`, `-`) and must be new: an existing
results file is never overwritten.

## Compare a change

Change one thing (a rule, a sentence of the triage page, the model), run the
eval with `--repeat 3` or more under a new label, then:

```bash
d=evals/upstream-sync-triage
python3 "$d/eval.py" compare "$d/results/<before>.jsonl" "$d/results/<after>.jsonl"
```

It prints each case's pass rate before and after, over the cases both files
share. Keep the change only if the
total goes up, and look at every case that went down (`<`): a rule that fixes
one case by breaking another is not progress. Answers vary between runs, so a
difference of one case in one run is noise.

## Known limits

- The reason is checked by keywords only, so a reason that names the right
  rule but contradicts it still passes; read the failures and a sample of the
  passes.
- A case whose upstream number (`#N`) appears in the notes is marked `cited`
  when the run starts, and the score is also given without those cases,
  because the notes may hand over the answer.
- Each case is answered as of its sync. A later decision written into the notes
  can change the right answer; drop or update the case when that happens.

## Adding a case

Take it from a merged sync PR whose body states the verdict, quote that
sentence in `source`, and copy the upstream commit's title, message and file
list into `input`. Never take a case from production data or invent one.

## Results so far

2026-12-05, default agent (Claude Haiku), three runs each, graded with the
current `cases.jsonl` (`eval.py grade` and `compare` always grade again):

| Notes given | Mean | On the 15 cases the notes do not cite |
| --- | --- | --- |
| `general.md` alone (`results/2026-12-05-general-only.jsonl`) | 8.7/21 | 8.7/15 |
| plus `docs/agents/upstream-sync-triage.md` (`results/2026-12-05-with-triage-page.jsonl`) | 13.7/21 | 9.3/15 |

Most of the gain comes from cases the page names by number (the decisions it
records), so the uncited figure is the fairer one, and there the page barely
helps. Read the failures before the next change: the "new feature area is
`ask`" step sends real features (#1357, #1422, #1426) to `ask`, and the `ask` case
(#1378) comes back as `partial`. Step 6 of the page is the
first thing to try changing.

2026-12-06, same settings. A second run of the unchanged page measured the
spread, then one change at a time (labels in `results/`):

| Run | Mean | Uncited | Kept |
| --- | --- | --- | --- |
| unchanged page, second run (`2026-12-06-with-triage-page`) | 14.3/21 | 8.3/15 | baseline |
| step 6 reads "new feature area" narrowly (`2026-12-06-step6-features-taken`) | 14.3/21 | 11.0/15 | yes |
| plus: an excluded mechanism is ported onto the fork's own (`2026-12-06-excluded-mechanism-port`) | 15.0/21 | 10.7/15 | no |
| plus: only files the notes name are fork-owned (`2026-12-06-named-files-only`) | 15.3/21 | 10.7/15 | no |
| step 6 change, applied only after steps 1 to 5 (`2026-12-06-step6-after-exclusions`) | 16.3/21 | 11.3/15 | yes (current page) |

The two later changes raised the total through cited cases but not the
uncited figure, so they were reverted. Still failing often: the beta case
(#1370) and the forecast trend (#1426) come back as `skip` or `take`, and the
first step 6 change cost cited cases until its precedence was stated (the
last row, added after review: a standing exclusion or a recorded decision
always wins).

`must_mention` was widened for #1324, #1251 and #1469 after the first run,
because answers with the right class gave a reason the fork's PR also gives
(the dashboard, the owner's today, `WhisperMoneyServer.php`); the figures above
use the widened list.
