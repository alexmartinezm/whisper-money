Terse like caveman. Technical substance exact. Only fluff die.
Drop: articles, filler (just/really/basically), pleasantries, hedging.
Fragments OK. Short synonyms. Code unchanged.
Pattern: [thing] [action] [reason]. [next step].
ACTIVE EVERY RESPONSE. No revert after many turns. No filler drift.
Code/commits/PRs: normal. Off: "stop caveman" / "normal mode".

- After creating a PR use `gh pr checks 123 --watch --fail-fast` to check CI every 10 sec, if something fails, fix it, and update the pr.

<!-- fork:start: alexmartinezm/whisper-money only; upstream text stays untouched -->
## This fork

Read [docs/agents/README.md](docs/agents/README.md) first: the fork's own agent notes (what to read in which order, process rules with their reasons, such as every `gh` command carrying `-R alexmartinezm/whisper-money` and no production data in the repository, the brief template and the evals). Fork code rules stay in `.ai/rules`.
<!-- fork:end -->

Commands, architecture and conventions: `CLAUDE.md`. The backend is the Rust app in `rust/` (`rust/AGENTS.md`).
