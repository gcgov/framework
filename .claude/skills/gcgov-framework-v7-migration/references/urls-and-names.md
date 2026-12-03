# Names, URLs and the Zone

## Contents

1. The URL change
2. Names that derive from the slug
3. Values that change with the host
4. Clients that must learn the new URL
5. The old URL after cutover
6. Choosing the Zone

## 1. The URL change

A v6 API is a sub-path of a shared IIS site. A v7 API is a host of its own behind the Zone's Traefik.

| | v6 | v7 |
|---|---|---|
| API root URL (`APP_ROOT_URL`) | `https://apps.garrettcounty.org` or `https://apps.garrettcountymd.gov` (sometimes `https://internal-apps.garrettcountymd.gov`) | `https://api.<app key>.apps.garrettcountymd.gov` |
| Base path (`APP_BASE_PATH`) | `/<app key>/api/` | `/` |
| Full API URL | `https://apps.garrettcounty.org/<app key>/api/` | `https://api.<app key>.apps.garrettcountymd.gov/` |
| Frontend URL | `https://apps.garrettcounty.org/<app key>/app/` | `https://<app key>.apps.garrettcountymd.gov` |
| Health (internal only) | none | `/health`, `/health/ready` |

The **app key** is the path segment before `/api` in the v6 base path: `/lab/api/` gives `lab`.
`inventory.py` derives it. If the v6 base path has no such segment, ask the user.

### Why the base path is `/`

A v7 API has a host of its own, so a path segment adds nothing. lab-api, dmr-api and
`framework-app-template` all serve the API at the root of the host. Use `/` in every Environment,
the developer's `.env` included, so a path that works locally works in the Zone.

An earlier version of this skill kept `/api`, because the image's health probe was said to fetch
`/api/health`. No image ever did. lab-api served `/api` in the Zone while its image and its own
docs said `/`, until `gcgov/deploy` moved it to the root.

Every place that names the path must agree. A mismatch is quiet: the probe gets a 404, Docker marks
nginx unhealthy, and Traefik drops the container without a log line at INFO.

| Place | Value |
|---|---|
| `.env` and the Ops Repo `compose.yaml` | `APP_BASE_PATH=/` |
| `Dockerfile`, nginx stage | `ENV HEALTH_URL="http://localhost/health"` (the template's) |
| `docker-compose.yml`, nginx healthcheck | `http://localhost/health` (the template's) |
| Ops Repo `compose.yaml` | `HEALTH_URL: http://127.0.0.1/health`, the router rule's health exclusion, and the Traefik healthcheck path `/health/ready` |
| The frontend's Ops Repo entry | `APP_API_URL: https://api.<app key>.apps.${ZONE_DOMAIN}/`, with no `/api/` |
| `app/app.php` | `#[OA\Server(url:'/')]`, a relative URL |
| `app/router.php` | `config::getRoutePrefix()`, never a literal. It returns `''` at the root. |

The framework derives `jwtAuth.tokenPermittedFor` from the base path. A change to the base path
after go-live refuses every token in circulation, and every user signs in again.

In the Alpine nginx image `localhost` resolves to `::1` first. The template's nginx template has
`listen [::]:80;` beside `listen 80;` for that reason, so keep both lines. The Ops Repo entry uses
`127.0.0.1` in `HEALTH_URL`, which works with either.

## 2. Names that derive from the slug

The slug is the repository name. `build.yml` rejects anything but `^[a-z0-9]([a-z0-9-]*[a-z0-9])?$`.

| Thing | Value |
|---|---|
| Images | `ghcr.io/gcgov/<slug>/php`, `ghcr.io/gcgov/<slug>/nginx` |
| Ops Repo directory | `zones/<zone>/apps/<slug>/` |
| Compose project `name:` | `<slug>`. Validate refuses any other value. |
| Secrets on the host | `/etc/gcgov/secrets/<slug>/`, mounted at `/run/secrets/<slug>/` |
| Traefik router and service | `<slug>` |
| Containers | `<slug>-php-1`, `<slug>-scheduler-1`, `<slug>-nginx-1` |
| Database user | `<slug>-<zone>-g1` (generation suffix for rotation) |
| Frontend slug, if any | its own repository name, for example `lab-app` |

The hostname does **not** derive from the slug. `lab-api` serves `api.lab.apps.garrettcountymd.gov`.

## 3. Values that change with the host

| Value | v6 | v7 |
|---|---|---|
| `jwtAuth.tokenIssuedBy` | the v6 root URL | omit it. The framework derives it from `rootUrl`. |
| `jwtAuth.tokenPermittedFor` | the v6 base path | omit it. The framework derives it from `basePath`. |
| `jwtAuth.redirectAfterLoginUrl` | `.../<app key>/app/auth/sign-in` | `https://<app key>.apps.garrettcountymd.gov/auth/sign-in` |
| `jwtAuth.redirectAfterLogoutUrl` | `.../<app key>/app/auth/sign-out` | `https://<app key>.apps.garrettcountymd.gov/auth/sign-out` |
| CORS origins | `<add origin=...>` in `web-prod.config` | `CORS_ORIGIN_*` in the Ops Repo `compose.yaml` |
| OAuth third-party callback | `<v6 URL>auth/hybridauth/<provider>` | `https://api.<app key>.apps.garrettcountymd.gov/auth/hybridauth/<provider>` |

**Tokens.** Every token in circulation stops working at cutover. The issuer changes with the
host, and the frontend moves to a new origin, so its stored tokens are gone anyway. Every user
signs in once. Say so in the document. Pin `tokenIssuedBy` and `tokenPermittedFor` only when a
client outside the frontend checks `iss` or `aud`; then pin them to the new values.

**CORS.** Carry each v6 production origin across, translated to its v7 host. Drop
`https://apps.garrettcounty.org` and `https://apps.garrettcountymd.gov` once the frontend moves.
Add the new frontend host. Keep every origin distinct and non-empty: each one is a key in an
nginx `map`, and a duplicate or an unset one stops nginx. A client not yet served from a Zone
keeps its current origin (lab-api kept `https://dmr.garrettcountymd.gov`).

**Entra ID.** An app that uses `services.auth` with `provider: "oauth"` and Microsoft sign-in
redirects to the callback in the table. Its Entra app registration needs that URL as a redirect
URI. A frontend that uses `provider: "msFront"` needs its new host as an SPA redirect URI.

## 4. Clients that must learn the new URL

A redirect does not move an API client. A browser follows a 301 for a `GET`, but a `POST` with an
`Authorization` header is not safe to redirect, and a CORS preflight never follows one. List every
client in the document:

- the application's own frontend: `APP_API_URL` in its Ops Repo entry, or its build config if it is
  still on IIS,
- other county applications that call this API (search their repositories for the v6 URL),
- webhooks or integrations that call in (`grep` the v6 URL in the app's `db/`, `README.md`, and
  anything that registers a callback with a vendor),
- Swagger UI or Postman collections that name the old server.

## 5. The old URL after cutover

- `apps.garrettcounty.org` is being retired to a Cloudflare bulk redirect, not served from an
  origin (see `zones/bridge/zone.env` in `gcgov/deploy`). Add the app's path to that redirect list.
- `apps.garrettcountymd.gov/<app key>/` and `internal-apps.garrettcountymd.gov/<app key>/` stay
  on the v6 IIS server until someone removes the site. Keep the v6 site running, unchanged, until
  the v7 Release passes its checks. It is the rollback path. Its Task Scheduler entries stop
  earlier, in the Scheduled Tasks cutover (SKILL.md step 10). Then stop the site.

## 6. Choosing the Zone

| Zone | Application host | Reaches internal | Reachable from the internet |
|---|---|---|---|
| `internal` | `c-web-internal` | yes | no |
| `bridge` | `dev-web-container` | yes | yes |
| `isolated` | `c-web-isolated` | **no** | yes |

`zones/<zone>/zone.env` in `gcgov/deploy` is the source of truth for each host name.

Questions that decide it:

- Do people outside the county network use it? If not, `internal`.
- Does it reach an internal system (the county MongoDB, file shares, SQL Server, Graph is fine
  everywhere)? A public app that does goes in `bridge`. A public app that does not goes in
  `isolated`.

Infer a default, explain it, and let the user decide. An `internal` hostname gets no public `A`
record, only the ACME CNAME.
