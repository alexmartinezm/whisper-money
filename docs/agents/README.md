# Agent notes for this fork

This page is the fork's own memory for coding agents (Claude Code, Codex, Pi…).
`AGENTS.md` and `CLAUDE.md` come from upstream (whisper-money/whisper-money) and
are synced with it; they only carry a short, marked pointer to this page, so a
sync never conflicts on fork text. Everything fork-specific for agents lives
here, in `docs/agents/`, or in `.ai/rules`.

## Read first, in this order

1. This page.
2. `.ai/rules/index.md`, then every rule file whose globs cover the paths you
   will touch (the instruction in `CLAUDE.md` § Project Rules).
   `.ai/rules/general.md` applies to every path: it holds the fork's standing
   decisions (what a sync never takes, the files that are always ported by hand,
   dates, currency scale).
3. For an upstream sync: [upstream-sync-triage.md](upstream-sync-triage.md).
4. Then the task's own files and their tests.

## How this memory is kept

- **Append, do not overwrite.** A new fact gets a new dated line. When a fact
  stops being true, mark it `Superseded YYYY-MM-DD: <what replaced it>` and keep
  it. Why: the history of a decision is what stops the next agent from reopening
  it.
- **Date every new fact** (`YYYY-MM-DD`, the day it was decided or verified).
- **Every rule says why.** Write "never X, because Y". A rule without its reason
  gets broken the first time it is inconvenient.
- **Where a rule goes:** a code rule tied to paths goes to `.ai/rules` through
  `record-rule` (never by hand, see `CLAUDE.md`); a process rule (how agents
  work in this fork) goes here.
- **Never write here** secrets, `.env` values, infrastructure identifiers, or
  anything read from the production database. This repository is public.

## Fork rules

Each rule is dated with the day it was recorded or confirmed.

- **2026-11-25 — PRs and `gh` commands go to the fork.** Pass
  `-R alexmartinezm/whisper-money` to every `gh pr`, `gh issue` and `gh run`
  command, and check `gh repo view --json nameWithOwner` before opening a PR.
  Why: the checkout has an `upstream` remote, `gh` then defaults to upstream,
  and a PR was opened there by mistake (whisper-money/whisper-money#1405); a
  closed PR stays public on someone else's repository. This also applies to the
  `gh pr checks` line at the top of `AGENTS.md`.
- **2026-11-25 — Nothing read from production goes into the repository.** No
  counts, dates, amounts, names or ids from the production database in a PR
  title or body, a commit message, a fixture or a doc; tests use factories.
  Why: the data is the owner's personal finances and the repository is public.
  Production figures go only to the owner in chat.
- **2026-10-23 — Merging `main` does not deploy.** The owner deploys by hand.
  Why: an agent once announced a deploy that never happened. Never merge without
  the owner's explicit OK, and do not assume production changed after a merge.
- **2026-12-05 — Fork text in `AGENTS.md` and `CLAUDE.md` stays inside the
  marked block** (`<!-- fork:start -->` … `<!-- fork:end -->`). Why: those files
  are upstream's and the Boost block inside them is regenerated; text spread
  through them conflicts on every sync.
- **2026-12-05 — A task given to an agent carries a brief** (template below).
  Why: an agent that starts without the goal, what counts as done and what to
  avoid guesses them, and review then has to catch every wrong guess.

## Brief template

Use it when handing a task to an agent, or ask for the missing parts before
starting.

```text
Goal:        what should exist or be true at the end, in one or two sentences.
Context:     the files, PRs, rules (.ai/rules/...) and decisions that matter.
Done means:  the checks that prove it (tests, commands, screens to look at).
Avoid:       what must not change, and why.
Verify:      how to check the work (commands, the eval, a review).
Questions:   before starting, ask up to five real questions; otherwise state
             your assumptions and go.
```

## Evals

`evals/` holds small evaluation sets for recurring agent jobs, built from real
cases of this repository. Change one thing at a time (a rule, a page, a prompt),
run the eval several times, and keep the change only if the score goes up. See
`evals/upstream-sync-triage/README.md`.

## Log

New dated facts about how agents work here, newest last.

- 2026-12-05 — Created this page and the first eval
  (`evals/upstream-sync-triage`). The upstream sync is the most frequent agent
  job in this fork: 41 of the 80 first-parent commits on `main` between
  2026-08-01 and 2026-12-04 are syncs.
- 2026-12-28 — The fork moves to upstream's Rust backend on `feat/rust`; PHP on
  `main` only takes security fixes. On `feat/rust` there is no
  `.ai/rules/index.md`, `record-rule` or Boost: each rule file's `paths` say
  what it covers, and the PHP rules and adaptation points these pages name are
  the ones on `main`.
