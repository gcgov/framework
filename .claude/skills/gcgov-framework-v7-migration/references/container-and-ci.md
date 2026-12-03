# The container, the local stack, CI and the release workflow

## Contents

1. Where the files come from
2. The scheduler parts
3. Adjust the files from the inventory
4. CI
5. The release workflow
6. Docs in the application repository

## 1. Where the files come from

Copy from the `main` branch of `gcgov/framework-app-template`, the canonical v7 starter. It is
public, so a shallow clone works anywhere:

```bash
git clone --depth 1 https://github.com/gcgov/framework-app-template.git /tmp/fat
```

| Copy | Purpose |
|---|---|
| `Dockerfile` | Targets `base`, `vendor`, `chrome`, `supercronic`, `dev`, `php`, `nginx`. `build.yml` builds `php` and `nginx`. |
| `.dockerignore` | Keeps `.env`, `vendor`, keys and backups out of the build context. |
| `docker/nginx/default.conf.template` | Replaces `web.config`: front controller, CORS, trailing slash, forwarded scheme. |
| `docker/php/conf.d/app.ini`, `dev.ini` | Replace the four `srv/app.*/php.ini` files. |
| `docker/php/php-fpm.d/zz-app.conf` | The FPM pool: non-root, stderr, `clear_env = no`. |
| `docker-compose.yml` | The local stack: nginx, php, one-member Mongo replica set, `mongo-restore`. |
| `docker/scheduler/gcgov-scheduler` | The entrypoint of the `scheduler` service in the Ops Repo. See §2. |
| `tests/Unit/SchedulerEntrypointTest.php` | Runs the real `gcgov-scheduler` under bash and pins its line format. |
| `docker/mongodb/restore.sh`, `db/backup/.gitignore`, `db/backup/README.md` | Restore a `mongodump` into the local database. |
| `.env.example` | What compose interpolates. `gf env --init` appends the app's own variables. |
| `.github/dependabot.yml` | Weekly grouped updates for composer, the `Dockerfile` base images and GitHub Actions. It holds no app-specific value. See §5. |
| `.github/workflows/dependabot-auto-merge.yml`, `.github/workflows/auto-release.yml` | Merge, tag and deploy a minor, patch or security update. See §5. |
| `DOCKER.md`, `LOCAL-DEVELOPMENT.md` | Rewrite for the app. lab-api's versions show the depth to aim for. |

Never copy a file into the Ops Repo from here. Production topology lives in `gcgov/deploy`.

## 2. The scheduler parts

`gcgov/deploy` runs an api's Scheduled Tasks in a `scheduler` service: a second container from the
api's own `php` image, started with `gcgov-scheduler` in place of php-fpm (ADR 0015 in
`gcgov/deploy`). So the image must carry two files:

| Part | In the template | What it does |
|---|---|---|
| `supercronic` | The `supercronic` stage of the `Dockerfile`: `FROM golang:<version>-bookworm`, `ARG SUPERCRONIC_VERSION`, and `go install github.com/aptible/supercronic@${SUPERCRONIC_VERSION}` | Runs each task at its time as the image's user, logs each run, and never starts a task while its last run still goes |
| `gcgov-scheduler` | `docker/scheduler/gcgov-scheduler` | Reads `SCHEDULE` and `TZ`, checks every line and every route against `gf cli:list`, and starts supercronic |

Two `COPY` lines put them in the image. Both the `dev` and the `php` stage carry them:

```dockerfile
COPY --from=supercronic /out/supercronic /usr/local/bin/supercronic
COPY --chmod=0755 docker/scheduler/gcgov-scheduler /usr/local/bin/gcgov-scheduler
```

Keep all of it in every app, scheduled routes or not. The Ops Repo entry has the `scheduler`
service in every app (`deploy-entry.md` §2). An image without `gcgov-scheduler` fails that
service at the health gate. With the parts in place, a task added later is a change in
`gcgov/deploy` only, with no Release first.

- Keep the `supercronic` stage's copy of `/etc/ssl/certs/ca-certificates.crt` from the `base`
  stage. Without it `go install` fails behind the county's inspecting proxy.
- Change the example route in the header comment of `gcgov-scheduler` to one of this app's CLI
  Routes, or leave the template's. Change nothing else in the script. `gcgov/deploy`'s
  `tests/compose-schedule.py` restates its line rules, so the two must stay the same.
- Keep `SchedulerEntrypointTest.php` as it is. It uses a stand-in `gf cli:list` table, not the
  app's routes.
- Dependabot moves the `golang` image, but not `SUPERCRONIC_VERSION`, a build argument. Keep the
  template's `dependabot.yml` comment that says so.

The schedule itself never goes in the application repository. It lives in `SCHEDULE` in the Ops
Repo, so a change to an interval is a provision run, not a Release.

## 3. Adjust the files from the inventory

Each row is a fact from `inventory.py` and the change it calls for. lab-api's `main` branch shows
each change made for a real app.

| Inventory fact | Change |
|---|---|
| Base path is `/` (always) | Keep the template's values. The `Dockerfile` nginx stage has `ENV HEALTH_URL="http://localhost/health"`, `docker-compose.yml` checks `/health`, and the nginx template has `listen [::]:80;` beside `listen 80;`. Do not remove the IPv6 listen line: `localhost` resolves to `::1` first in the Alpine image. The Ops Repo entry sets `HEALTH_URL` to `http://127.0.0.1/health`. |
| CORS origins in `web-prod.config` | One `CORS_ORIGIN_<NAME>` per origin, translated to v7 hosts (`urls-and-names.md` §3). Name it in five places: the nginx template's `map`, `docker-compose.yml`, `.env.example`, CI's nginx lint job, and the Ops Repo `compose.yaml`. The template has three (`APP`, `FRONTEND`, `SWAGGER`); lab-api added `DMR`. |
| Headless Chrome (`services\chrome`, `controllerPdfResponse`, `HeadlessChromium`) | Keep the template's parts. Its `Dockerfile` pins `FROM php:8.4-fpm-bookworm`, has the `chrome` stage that runs `vendor/bin/gf chrome:install`, installs the shared libraries in the `dev` and `php` stages, and copies `srv/chrome` in. Its `.dockerignore` has `srv/chrome/*`, its `docker-compose.yml` has the `/var/www/app/srv/chrome` anonymous volume, and its nginx template has `fastcgi_read_timeout 300`. lab-api's `Dockerfile` shows the same parts in a real app. |
| `PhpSpreadsheet`, `ZipArchive` | `ext-zip` in `composer.json` and CI. The template's base stage already builds `zip`. |
| `imagick` | Add `libmagickwand-dev`, `pecl install imagick`, `docker-php-ext-enable imagick` to the base stage. |
| `gd` functions | Add `libfreetype6-dev libjpeg62-turbo-dev libpng-dev` and `gd` to `docker-php-ext-install`, as lab-api did. |
| `pdo_sqlsrv` in prod `php.ini` | The Microsoft ODBC driver and `pecl install pdo_sqlsrv`. This is not in any template; flag it as an open item for review. |
| Upload limits in `php.ini` or `web.config` | `upload_max_filesize`, `post_max_size` in `app.ini` must be at least nginx `client_max_body_size`. |
| `max_execution_time` above 30 | Carry it to `app.ini` and to nginx `fastcgi_read_timeout`. |
| Static files under `www/theme` | Keep the template's `location ~ ^/(theme/|favicon\.ico)` block. With none, delete that block and the dead `template.wrapper.php`; a pass-through matches before the `\.php$` deny. |
| No static files | lab-api's nginx template has no static location at all. |
| Database name | `MONGO_DATABASE` in `.env.example` comment and `LOCAL-DEVELOPMENT.md`. |

### The two variables that differ by side

`.env` is read by the host `gf` CLI and by the php container. Two values cannot be right on both
sides, so `docker-compose.yml` pins the container's value under `environment:`, which beats
`env_file:`. The template already does this for `APP_JWT_KEY_PATH` and `MONGO_URI`. Keep both
pins. Losing one is silent: the host's value resolves inside the container and points nowhere.

## 4. CI

Start from the template's `.github/workflows/ci.yml`. Then:

- Delete every step that checks out `gcgov/framework` or a `framework-service-*` sibling, and
  the `cp composer-ci.json composer.json` step.
- `PHP_VERSION: '8.4'`. Extensions: `mongodb, sodium, fileinfo, pdo, zip` plus what the app needs.
- `composer validate --no-check-publish --no-check-all` before every install. A stale lock
  otherwise installs the wrong framework quietly.
- Keep the app's own jobs (code style, coverage, integration). Integration tests need
  `docker run -d --name mongodb -p 127.0.0.1:27017:27017 mongo:7 --replSet rs0 --bind_ip_all`.
- The unit suite runs `SchedulerEntrypointTest.php`, which needs `bash` on the runner.
  GitHub-hosted runners have it.
- Add a `config` job that runs `vendor/bin/gf env` with a dummy value for every Config
  Reference. It proves `config.json` resolves through the real CLI.
- Add the nginx lint job with every `CORS_ORIGIN_*` set and `--add-host=php:127.0.0.1`.
- Add a `docker-build` job for the `php` and `nginx` targets. lab-api's job also asserts that no
  key material and no `.env` reached the image, that the image runs as `www-data`, and that Chrome
  starts. Copy the assertions that apply.

## 5. The release workflow

Copy `assets/app/release.yml` to `.github/workflows/release.yml` and fill in the slug and the Zone.

- A push to `main` builds and publishes the images. A `v*` tag also requests a deploy.
- The **calling job** declares `permissions: contents: read, packages: write`. A called workflow
  cannot widen the caller's token, so without it the GHCR push fails after the whole build.
- `OPS_DISPATCH_TOKEN` is a repository secret the operator adds. Without it a tag builds and
  publishes, and the dispatch step fails with `OPS_DISPATCH_TOKEN is not set`.
- `kind: api` builds `php` and `nginx`. It is `build.yml`'s default. The asset names it anyway.
- `workflow_dispatch` lets `auto-release.yml` start this workflow on a tag it creates. A tag that
  `GITHUB_TOKEN` pushes fires no push event, so without the trigger an automatic Release never
  builds. A dispatch on a tag deploys like a push of that tag.

### Dependabot auto-release

The template ships a chain that takes a Dependabot update to production with no person but the
Zone reviewer. Copy all three files from §1, unchanged:

1. `dependabot.yml` opens one grouped pull request per ecosystem each week.
2. `dependabot-auto-merge.yml` arms auto-merge on a minor, patch or non-major security update. It
   merges once the required CI checks pass.
3. `auto-release.yml` waits for the workflow named `CI` to pass on `main`. Then it tags the next
   patch version and starts `release.yml` on that tag.

Rules for a migrated app:

- Keep `name: CI` in `ci.yml`. `auto-release.yml` listens for that name, and a rename stops every
  automatic Release without an error.
- `auto-release.yml` tags only when every commit since the newest `vX.Y.Z` tag is Dependabot's.
  The migration commits are a person's, so nothing tags until a person pushes the first v7 tag
  (step 10 of the document). After that tag, a merged Dependabot update tags and deploys on its
  own, even one a person merged by hand. Say so in the document.
- Nothing merges on its own until the repository has the settings, the merge GitHub App and the
  two Dependabot secrets, `AUTOMERGE_APP_CLIENT_ID` and `AUTOMERGE_APP_PRIVATE_KEY`. Until then
  the auto-merge workflow logs a warning and merges nothing. The migration does not do this setup.
  The `dependabot-auto-release` skill in `gcgov/deploy` walks a developer through it, and the
  template's `DOCKER.md` "Dependency updates" section lists the settings.
- The template's `DOCKER.md` "Dependency updates" section is the model for the app's own.

## 6. Docs in the application repository

- `README.md`: replace the v6 "copy composer-local.json" and `update-production.ps1` text with the
  v7 setup (`composer install`, `gf env --init`, `docker compose up`), and point at `DOCKER.md`.
- `DOCKER.md`: the images, the Config References table, which are Secrets, health routes, logs,
  Scheduled Tasks, and "production topology lives in gcgov/deploy". lab-api's "Scheduled Tasks"
  section is the model: the parts, where `SCHEDULE` lives, and how the scheduler fails closed.
- `LOCAL-DEVELOPMENT.md`: bootstrap to a signed-in request. Include `gf user:create` for the
  Bootstrap User and the `mongo-restore` path.
- A note that the v6 credentials are in the git history and were rotated (or must be).
