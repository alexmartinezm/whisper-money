# The production image of the Rust backend

`Dockerfile.rust` builds the image production runs: the
`whisper-money` binary, Vite's build, and what the app runs or reads while it works (Bun for the
SSR server and the widget compiler, Chromium for the summary cards). It has no nginx or Redis.
This fork's CI publishes it for amd64 as `ghcr.io/alexmartinezm/whisper-money`
(`.github/workflows/rust-image.yml`): `rust-<commit>` on every push to `feat/rust` or `main`, and
`latest` from `main` only. To build it yourself:

```sh
docker build -f Dockerfile.rust -t whisper-money-rust .
```

`--build-arg CARGO_BUILD_JOBS=6` compiles fewer crates at once on a machine short of memory. The
Sentry build arguments are `SENTRY_RELEASE` (the release the source maps are uploaded under),
`SENTRY_ORG` and `SENTRY_PROJECT` (where they go), `SENTRY_URL` (Sentry's EU region unless set) and
`SENTRY_UPLOAD_REQUIRED=true` (fail when they can't be uploaded), with the `sentry_auth_token` secret
(`--secret id=sentry_auth_token,env=SENTRY_AUTH_TOKEN`), never a build argument, which the image's
history would keep. Without the secret, the organization or the project, no map is uploaded. CI takes
them from the repository secrets `SENTRY_AUTH_TOKEN`, `SENTRY_ORG` and `SENTRY_PROJECT` and the
variable `SENTRY_URL`: all optional, and without the three secrets the build passes and uploads
nothing.

Vite writes the frontend's settings into the bundle while the image builds, so they are build
arguments, not the container's variables: `VITE_APP_NAME` (the tab title; `Whisper Money` unless
set), `VITE_POSTHOG_ENABLED`, `VITE_POSTHOG_API_KEY`, `VITE_POSTHOG_HOST`, `VITE_POSTHOG_UI_HOST`,
`VITE_POSTHOG_SESSION_RECORDING_ENABLED`, `VITE_POSTHOG_ONBOARDING_RECORDING_ENABLED` and
`SENTRY_LARAVEL_DSN` (the browser's Sentry). CI passes the
repository variables (Settings → Secrets and variables → Actions → Variables) of the same names;
they ship in every browser, so none of them is a secret. Without them the browser sends nothing to
PostHog or Sentry. PostHog takes three switches: `VITE_POSTHOG_ENABLED=true` and
`VITE_POSTHOG_API_KEY` in the build, and `TELEMETRY_ENABLED=true` in the container. Leave
`VITE_POSTHOG_SESSION_RECORDING_ENABLED` unset: the privacy page promises no recording outside
onboarding.

## What runs

One container. `entrypoint.sh` checks the settings, waits for MySQL and migrates; then
supervisor (`supervisord.conf`) keeps up:

- `server`, on port 80, which also serves `public/`. Point the platform's health check at `/up`.
- the queue workers;
- `scheduler` (`schedule:work`): run it in one container (during a deploy, two may overlap: each task
  still runs once);
- `inertia-ssr`.

All of them log to the container's output (`docker logs`). To run a command:
`docker exec -u www-data <container> whisper-money <command>`.

Mount a volume at `/app/storage`: it holds the bank logos, the cards, the OAuth keys and the Enable
Banking key when its path is under it.

The OAuth keys: with `PASSPORT_PRIVATE_KEY` unset, the container copies `oauth-private.key` and
`oauth-public.key` from `/app/storage/keys` to `/app/storage` when both are there. It never writes to
`/app/storage/keys`, which may be mounted read-only, nor changes the owner of its files, so they (the
Enable Banking key too) must be readable by `www-data` (uid 33). Without that pair it keeps the one in
`/app/storage`, or makes one. It copies at start only: after changing the pair, redeploy. A pair made in
the container's `/app/storage` is lost on the next deploy, unless all of `/app/storage` is a volume, as
in `docker-compose.production.yml` and the Coolify template. Keep the pair, and `APP_KEY`: without the
keys every OAuth token is refused, and with another `APP_KEY` the bank credentials and two-factor
secrets can't be read.

## Running a part of it

These are `true` unless set to `false`; the container refuses to start with anything else.

| Variable | With `false` |
| --- | --- |
| `RUN_MIGRATIONS` | Never runs `migrate`. It runs `schema:check`, which only reads, and doesn't start when the database lacks a migration the image was built with, naming it. Migrations the image doesn't know are fine. |
| `RUN_WORKERS` | No queue workers. What the web queues waits until another container's workers take it. |
| `RUN_SCHEDULER` | No scheduler. |

The server and `inertia-ssr` always run.

Several containers on one database share the host directories `/app/storage/keys` and
`/app/storage/app/public`, `APP_URL` (which the links in mails are built from), `DB_QUEUE_PREFIX` and
`CACHE_PREFIX`; only one of them runs the migrations and the scheduler. **Don't
change or remove the prefixes on one alone, nor the queue's while `jobs` has rows with it**: a worker
reads only its own prefix, so what is queued under another waits for ever, and the locks, rate limits
and "already sent" marks are kept under the cache's. The prefix is added in the database alone: the
`--queue` options of `supervisord.conf` and of `queue:work` keep the plain names, while `failed_jobs`
records the prefixed one.

## Deploying

Nothing deploys itself: CI only publishes the image, and the owner deploys a `rust-<commit>` by hand.

**Migrations.** The container with `RUN_MIGRATIONS=true` runs `migrate` before anything else, and
`migrate` takes no lock: start only one such container at a time, before any with
`RUN_MIGRATIONS=false`, which don't start while one is pending. It does nothing when none is pending.
When writing one:

- The old container may run on the new schema until the new one is healthy: add first, and drop what no
  code uses in a later deploy.
- It has to end within the time the container's health check allows (start period, plus retries times
  interval), or the platform stops the container halfway, and MySQL doesn't undo what a migration already did.
  Raise the start period before a slow one.
- One that fails isn't recorded, and runs again each time Docker restarts the container and on the next
  deploy. So make each a single schema change, or safe to repeat, and never mix data changes in it.
- The first one also ends the way back to a 0.x image, which expects the schema as it left it.

**The schedule.** During a rolling deploy the old and the new container run side by side until the new one is
healthy, both with the scheduler. Each task still runs once: the first to reach it claims it
([The schedule](../../rust/README.md#the-schedule)). One the deploy cuts off isn't run again, so when
deploying keep away from:

| When | What |
| --- | --- |
| `:00` of every hour | `budgets:generate-periods`, `savings-goals:generate-periods`, `forecast:refresh`, `email:monthly-summary` (3rd–10th of the month) |
| 00:00, 06:00, 12:00, 18:00 UTC | `banking:sync` |
| 04:00–05:00 Madrid | `demo:reset --press`, `--review`, `achievements:sweep`, `model:prune` |
| 09:00–10:20 Madrid | the daily mails and reports, `banking:health --email` |
| the 1st of the month, 00:00 UTC and 09:00–09:10 Madrid | `real-estate:apply-revaluation`, `loans:generate-balances`, the monthly reports |
| the last day of the month, 18:00 UTC | `banking:cancel-free-enablebanking` |
| Sunday 00:00 UTC | `banks:check-logos` |

The server's clock is UTC. A good slot is `:15`–`:45` past an hour outside those rows (11:15–11:45 Madrid,
say). To run a skipped task by hand: `docker exec -u www-data <container> whisper-money <command>`.

**Rolling back.** Deploy the previous `rust-<commit>`. The database stays as it is: an image starts on
a schema newer than its own.

## Rehearsing on a copy of a database

`rust/scripts/f4-local-rehearsal.sh up <dump.gz> [env-file]` loads a gzipped mysqldump of one
database into a MySQL 8.0 of its own and runs this image against it. It runs `schema:check` and
`migrate:status`, starts the server with the start-up migrations on (workers and scheduler off),
and fails if that `migrate` changed the schema or the recorded migrations. Mail goes to the log,
the Stripe, bank, AI, mail provider, Discord and Sentry keys are blank, and both containers sit on
an internal Docker network, so the server reaches nothing outside the machine. The dump and the
env file (`~/.cache/wm-qa/f4/prod.env` by default, mode `600`, with production's `APP_KEY` and
`PASSPORT_*` keys) stay in `~/.cache/wm-qa/f4`, never in the repository. `down` removes the
containers with their data and deletes the dump (`--keep-dump` keeps it for another `up`).

## Settings

These variables take fewer values than in the 0.x image, and the container refuses to start with
the others:

| Variable | Value |
| --- | --- |
| `LOG_CHANNEL` | `stderr` or `daily`. `LOG_STACK` isn't read. |
| `SESSION_DRIVER` | `database`, `redis`, `file` or `cookie`; use one of the first two ([Signing in](../../rust/README.md#signing-in)). `redis` keeps the sessions out of MySQL, so a backup that locks the tables doesn't hold up every request. |
| `CACHE_STORE`, `QUEUE_CONNECTION` | `database`. The server, the workers and the scheduler share their locks in the `cache_locks` table. |

The image sets these values, so leaving the variables out works too. `templates/coolify/whisper-money.yaml`
had the 0.x image's in the compose file itself up to v0.2.16: on an install made from it, edit the file. The image also
sets `SERVER_PORT=80`, `SERVER_HOST=0.0.0.0` and `INERTIA_SSR=true`.

- In production, the server answers `400` to hosts that aren't `APP_URL`'s or its subdomains (`/up` aside).
- With `SESSION_DRIVER=redis`, Redis is reached from `REDIS_HOST` (a `tls://` host
  connects over TLS), `REDIS_PORT`, `REDIS_USERNAME`, `REDIS_PASSWORD` and `REDIS_DB`, or
  `REDIS_URL` instead of them all, which has to be a `redis://` or `rediss://` URL with its own
  credentials. The image runs no Redis of its own, so `REDIS_HOST=127.0.0.1` from the 0.x compose file
  reaches nothing: the container refuses to start when `session:check` can't store a session.
- A request may take 60 seconds and a JSON or form body 8 MB; an upload, 16 MB. A command run
  from `/admin/commands` isn't cut off: it may use 60 seconds of processor time. Nor are
  Stripe's and SES's webhooks, which wait out a backup that locks the tables. Each one holds a database
  connection meanwhile, so back up with `mysqldump --single-transaction`, which locks nothing.
- `TRUSTED_PROXIES` is the platform's proxy: nothing sits between it and the app.

## Webhooks

The calls a provider makes from its servers to the app's domain:

- `POST /stripe/webhook`: Stripe (`STRIPE_WEBHOOK_SECRET` checks it);
- `POST /api/ses/feedback`: SES bounces and complaints through SNS (a signed URL, so `APP_KEY` and
  `APP_URL` check it; `AWS_SES_TOPIC_ARN` checks the topic).

`docker exec -u www-data <container> whisper-money ses:feedback-url` prints the URL the SNS subscription
needs. It changes with `APP_KEY` and `APP_URL`, and SNS doesn't retry a `4xx`, so a bounce sent to an old
URL is lost: update the subscription together with either.

After touching them: an unsigned POST gets a `403` from both, and in Stripe, Developers → Webhooks → the
endpoint → Event deliveries, the next live events answer `200`. Stripe retries a failed delivery for days;
SNS only for a minute or so.
