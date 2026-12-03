# What moves to gcgov/deploy

## Contents

1. The split
2. The entry, file by file
3. Rules the Validate workflow enforces
4. What the operator does with the draft

## 1. The split

In v6 the application repository held everything: code, per-Environment config with credentials,
`web.config` for each server, and `update-production.ps1`, which ran on the server. In v7 the
application repository builds a **Release**. The **Ops Repo** decides what runs.

| v6, in the application repository | v7, where it lives now |
|---|---|
| `app/config/environment-prod.json` values that are not Secrets | `environment:` in `zones/<zone>/apps/<slug>/compose.yaml` |
| Credentials in `environment-prod.json` | `zones/<zone>/apps/<slug>/secrets.sops.yaml`, encrypted. On the host as Secret Files under `/etc/gcgov/secrets/<slug>/`. |
| `srv/jwtCertificates/*` on the server | `JWT/...` keys in the same `secrets.sops.yaml` |
| `www/web-prod.config` CORS origins | `CORS_ORIGIN_*` in the Ops Repo `compose.yaml` |
| `www/web-prod.config` host binding, TLS | Traefik labels in the Ops Repo `compose.yaml`, and DNS in Cloudflare |
| `update-production.ps1` | `build.yml` (called by the app's `release.yml`) and `deploy.yml` |
| Windows Task Scheduler entries that run `app\cli\prod.bat` | `SCHEDULE` in the `scheduler` service of the Ops Repo `compose.yaml` |
| `version.json` | `zones/<zone>/apps/<slug>/image.env`, written by `deploy.yml` after a healthy deploy |

The application repository keeps `config.json`, which names every value as a Config Reference and
holds none of the production values. One `config.json` serves every Environment.

## 2. The entry, file by file

Write the draft to `docs/v7-migration/deploy/zones/<zone>/apps/<slug>/` in the application
repository. The operator copies it into `gcgov/deploy`.

### `compose.yaml`

Fill in `assets/deploy/compose.yaml`. It matches `zones/bridge/apps/lab-api/compose.yaml`, the
reference entry. Replace every `{{...}}`:

| Placeholder | Value |
|---|---|
| `{{SLUG}}` | the slug |
| `{{APP_KEY}}` | the app key |
| `{{MONGO_DATABASE}}` | the v6 production database name (not a Secret) |
| `{{EXTRA_ENVIRONMENT}}` | one line per remaining non-secret Config Reference, with its production value. Example: `MICROSOFT_DRIVE_ID: b!...`. |
| `{{SECRET_FILES}}` | one `<NAME>_FILE: /run/secrets/{{SLUG}}/<name lowercased>` line per Secret other than `MONGO_URI` |
| `{{CORS_ORIGINS}}` | one `CORS_ORIGIN_<NAME>: https://...` line per origin the image's nginx template names |
| `{{SCHEDULE}}` | the Scheduled Tasks, each line **commented out**. See "The scheduler service" below. With no scheduled route: one line, `# No Scheduled Tasks.` |
| `{{ZONE}}` | the Zone, in the header comment |

Leave `{{.Name}}` in the `logging:` block alone. It is a Docker template, not a placeholder.
Indent the four multi-line placeholders to match the lines around them. `{{SCHEDULE}}` sits under
`SCHEDULE: |`, so each of its lines takes eight spaces.

### The scheduler service

Every entry has a `scheduler` service, scheduled routes or not. It runs the `php` image with
`command: ["gcgov-scheduler"]` in place of php-fpm. `gcgov-scheduler` reads `SCHEDULE`, checks
each line and each route, and hands a crontab to supercronic. ADR 0015 and
`docs/runbooks/schedule-a-task.md` in `gcgov/deploy` are the authority.

- `php` declares `environment: &php-environment` and `volumes: &php-volumes`. The scheduler takes
  both whole, with `<<: *php-environment` and `volumes: *php-volumes`. A task runs the
  configuration a request runs. Do not copy the variables by hand: a copy drifts.
- `TZ: America/New_York`. Every county api uses it. `0 6 * * *` then means 6 AM Eastern all year.
- `SCHEDULE` holds one task per line: `<when> cli <route>`. `<when>` is five cron fields or one
  macro. A `#` line above each task says what it does and why the interval.

Write each task as a `#` line in the draft, with the `#` in front of the cron fields:

```yaml
      SCHEDULE: |
        # Mark permits past their end date as expired. v6 ran it at 02:00 every night.
        # 0 2 * * * cli /cli/expire-permits
```

A schedule of only `#` lines runs nothing, and the stack stays healthy. So the draft is safe to
provision before the v6 Task Scheduler entry stops. The operator removes the `#` from the task
line in the cutover (section 4). Take the interval from the v6 Task Scheduler entry. When nobody
knows it, say so in the `#` line and add an open item. Never write `PLACEHOLDER_` in `SCHEDULE`:
`bin/provision` refuses the whole file, which blocks the first provision too.

Values come from `app/config/environment-prod.json` in the v6 history. Read them with
`git show <v6 commit>:app/config/environment-prod.json`. Copy only values that are not Secrets.
Where the value is a URL, translate it to the v7 host.

A value only IT can supply (a Graph drive id for a new Environment, for example) gets a
`PLACEHOLDER_<WHAT>` value, such as `PLACEHOLDER_MICROSOFT_DRIVE_ID`. `bin/provision` greps for
`PLACEHOLDER_` and refuses to send a compose file that holds one, which is the point. Use
`CHANGEME` only in `secrets.example.yaml`, which is never provisioned.

### `secrets.example.yaml`

Fill in `assets/deploy/secrets.example.yaml`. One key per Secret, each `CHANGEME`. Keys are the
Config Reference names in upper case: `MONGO_URI`, `MICROSOFT_CLIENT_SECRET`, `SMTP_PASSWORD`,
`PAYJUNCTION_PASSWORD`, `SQL_<NAME>_PASSWORD`. `bin/provision` lowercases each key into a file
name, and `compose.yaml` points `<NAME>_FILE` at that file.

The Mongo user in the example is `<slug>-<zone>-g1`, scoped to this app **and** this Zone, with
`readWrite` on its own database only. A shared v6 account must not carry over.

Placeholders in the template:

| Placeholder | Value |
|---|---|
| `{{SLUG}}`, `{{ZONE}}`, `{{MONGO_DATABASE}}` | as in `compose.yaml` |
| `{{MONGO_HOSTS}}` | the host and port part of the v6 production URI, for example `c-mongo:27017`. A host name is not a Secret; the user name and password are. |
| `{{MONGO_AUTH_SOURCE}}` | the database the new user is created in. The v6 URI's `authSource` is the usual answer. |
| `{{MONGO_REPLICA_SET}}` | the replica set name, if known. If not, delete the parameter and add an open item: v7 writes need a replica set. |
| `{{OTHER_SECRETS}}` | one `NAME: "CHANGEME"` line per other Secret, each with a comment that says what it is and where the operator gets a new value (Entra, the vendor portal, the SMTP admin) |

Never write `secrets.sops.yaml`. Only an operator can encrypt it.

### `jwt/README.md`

Copy `assets/deploy/jwt-README.md` unchanged. It tells the operator how to generate the keys and
add them under the `JWT/` prefix. Two traps it covers: `guids.json` is a JSON **array**, and every
filename must be lowercase.

### `image.env`

Copy `assets/deploy/image.env`. `deploy.yml` writes the digests on the first deploy.

## 3. Rules the Validate workflow enforces

The draft must pass these, or the pull request in `gcgov/deploy` fails:

- `name:` equals the directory name, the slug.
- The only host mount is `/etc/gcgov/secrets/<slug>:/run/secrets/<slug>:ro`. No log volume.
- `php` is on the stack's private `backend` network only. `nginx` is on `backend` and `gcgov`.
  FastCGI has no authentication, so `php` on `gcgov` is code execution for every container in
  the Zone.
- Every service on `gcgov` has a Traefik router.
- The `logging:` block uses the `journald` driver with `tag: "{{.Name}}"`.
- `networks.backend` is not `external` and has no fixed `name`.

`tests/compose-schedule.py` holds the scheduler service to the shape it needs. It applies the
YAML merge keys first, then checks these rules:

- The service is named `scheduler`, its command is exactly `["gcgov-scheduler"]`, and the file
  has one of it. A second copy runs each task twice.
- Its `image:` is the `php` service's, character for character.
- Its environment has every variable of the `php` service's, with the same value. Its `volumes:`
  equal the `php` service's. Write the environment as a mapping, not a list.
- It sets `TZ` to a zone name, such as `America/New_York`.
- It sets `SCHEDULE` to a string. `""` and a block of only `#` lines are both allowed.
- Each `SCHEDULE` line is blank, a `#` comment, or `<when> cli <route>`:
  - `<when>` is five cron fields, or one of `@hourly`, `@daily`, `@midnight`, `@weekly`,
    `@monthly`, `@yearly`, `@annually`. Never `@every`, `@reboot` or a seconds field.
  - `cli` is the only kind. `script` is planned and refused.
  - `<route>` is one CLI route, such as `/cli/expire-permits`, with an optional query string. It
    has no empty, `.` or `..` segment.
  - There are at most 32 tasks.
- Its healthcheck test is `["CMD", "gcgov-scheduler", "--health"]`.
- It has no Traefik label, and it is on `backend` only.

`gcgov-scheduler` checks the same lines again when the container starts. It also checks each
route against `vendor/bin/gf cli:list` in that Release. A route the Release lacks fails the deploy,
and the Zone rolls back.

## 4. What the operator does with the draft

The document's steps 2 to 11 walk through it. In order: create the database user, rotate the v6
credentials, generate the JWT keys, copy the draft into a `gcgov/deploy` branch, create and encrypt
`secrets.sops.yaml`, open the pull request, create the DNS records, provision, and push the first
tag. See `docs/runbooks/add-an-application.md` in `gcgov/deploy` for the authoritative
runbook. The document must follow it, not contradict it.

The Scheduled Tasks go live later, in step 13 of the document, in this order. The order keeps v6
and v7 from both running a task against the same database:

1. The first Release carries `gcgov-scheduler`. The template's `Dockerfile` puts it in the `php`
   image (`container-and-ci.md` §2). A Release without it fails the health gate, because the
   scheduler container cannot start.
2. The entry is provisioned and deployed with every task line still behind a `#`.
3. The operator disables each v6 Task Scheduler entry for the application.
4. The operator removes the `#` from the task lines in a `gcgov/deploy` pull request. Validate
   checks it. After the merge: `bin/provision`, then `docker compose up -d` on the host. Compose
   recreates only the scheduler.
5. The operator reads `<slug>-scheduler-1` in the journal. It lists the tasks it runs.
