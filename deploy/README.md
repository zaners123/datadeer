# DataDeer — Deployment & Migration (Rancher Fleet + PostgreSQL)

This directory contains everything needed to build and deploy DataDeer on
Kubernetes via **Rancher Fleet**, using **PostgreSQL** instead of the original
MySQL/MariaDB backend, with secrets supplied through the environment / a
Kubernetes Secret (no more `pass.ini`).

> Branch: `dwx-update`. Internal remote:
> `https://gitlab.devops.dwxenterprises.net/yeehawitsjake/datadeer`

## Layout

```
deploy/
  Dockerfile                     # php:8.2-apache image (pdo_pgsql), layout = /var/www/{html,php}
  docker/
    datadeer.apache.conf         # vhost; denies /var/www/php, exposes /healthz
    php.ini                      # prod hardening (expose_php off, disable_functions, sessions)
  db/
    schema.sql                   # canonical Postgres schema (apply to your DB server)
  k8s/                           # the Fleet bundle (one GitRepo path) — APP ONLY
    00-namespace.yaml
    10-configmap.yaml            # non-secret config (DB_PORT/NAME/USER, COUCH_URL, ...)
    11-secret.example.yaml       # EXAMPLE ONLY — real secret supplied out-of-band
    30-app-deployment.yaml       # web Deployment + Service
    31-app-ingress.yaml          # Ingress (nginx + cert-manager Cloudflare DNS-01)
    40-couchdb.yaml              # CouchDB StatefulSet + Service (in-cluster)
    41-couchdb-setup-job.yaml    # Helm-hook job: single-node + create app DBs
    fleet.yaml                   # Fleet bundle options
    .fleetignore                 # excludes the example secret
  optional-selfhosted-postgres/  # NOT in the Fleet bundle — only for local/dev
    20-postgres-init-configmap.yaml
    21-postgres-statefulset.yaml
    README.md
  fleet-gitrepo.example.yaml     # GitRepo CR registering this repo with Fleet
```

**Databases:** the app uses two.
- **PostgreSQL** — an **internal/managed** server (prod does NOT run a PG pod).
  Apply `db/schema.sql` to it once and set `DB_HOST` in the Secret. For local/dev
  you can run PG in-cluster instead (`optional-selfhosted-postgres/`).
- **CouchDB** — runs **in-cluster** (`40-couchdb.yaml`; the only service using
  it). `41-couchdb-setup-job.yaml` enables single-node mode and creates the app
  databases (`finance, gamematch, hits, profile, share, todo, tracker`).

## Configuration (environment variables)

All configuration is read by `php/config.php` via `cfg()` with an optional
legacy `pass.ini` fallback. Set these through the ConfigMap (non-secret) and
Secret (secret):

| Variable            | Source     | Purpose                                   |
|---------------------|------------|-------------------------------------------|
| `DB_HOST`           | **Secret** | Internal/managed Postgres address         |
| `DB_PORT`           | ConfigMap  | Postgres port (`5432`)                    |
| `DB_NAME`           | ConfigMap  | Database name (`datadeer`)                |
| `DB_USER`           | ConfigMap  | App DB role (`website`)                   |
| `DB_PASSWORD`       | **Secret** | App DB role password                      |
| `TRUSTED_PROXIES`   | ConfigMap  | Trusted reverse-proxy IPs/CIDRs for forwarded headers (empty = ignore them) |
| `REAL_IP_HEADER`    | ConfigMap  | Preferred real-client-IP header from a trusted proxy (`CF-Connecting-IP`); empty = use X-Forwarded-For |
| `COUCH_URL`         | ConfigMap  | CouchDB base URL (`http://datadeer-couchdb:5984`) |
| `COUCHDB_USER`      | ConfigMap  | CouchDB admin user (`admin`)              |
| `COUCH_AUTH`        | **Secret** | CouchDB `user:password` (app auth)        |
| `COUCHDB_PASSWORD`  | **Secret** | CouchDB admin password (pod; = COUCH_AUTH pw) |
| `RECAPTCHA_SECRET`  | **Secret** | Google reCAPTCHA secret (signup)          |
| `FLICKR_API_KEY`    | **Secret** | Flickr image search key                   |
| `DB_CONNECTION`     | ConfigMap  | `pgsql` for the bundled Laravel `rocks/`  |

## MySQL → PostgreSQL mapping

The old code used several MySQL *databases* (`userdata`, `md5`, `search`,
`fbla`). These map to **schemas** inside one Postgres database `datadeer`.
`getPDO("userdata")` selects the schema via `SET search_path`. See
`db/schema.sql`.

### Migrating existing data
Dump from MySQL and load into the matching schema, e.g. with `pgloader`:
```
pgloader mysql://website@oldhost/userdata \
         postgresql://website@<internal-postgres-host>/datadeer?search_path=userdata
```
Then run `db/schema.sql` to ensure constraints/grants. **Note:** the `remember`
table's `rememberkey` is now a SHA-256 *hash*; legacy plaintext tokens will not
validate, so users simply re-authenticate once (their accounts are unaffected).

## CI/CD (build is automated — no hand-issued credentials)

The GitLab runner is a single **shell executor** with host Docker (the same host
that builds the `raven` project), so `.gitlab-ci.yml` calls the host docker
daemon directly (not kaniko — `image:`/`services:` are ignored on a shell
executor). Auth uses the predefined `CI_JOB_TOKEN`-based `$CI_REGISTRY*`
variables; nothing to supply.

**build** pushes three tags of `reg.devops.dwxenterprises.net/yeehawitsjake/datadeer`:
`:$CI_COMMIT_SHA` (immutable), `:$CI_COMMIT_REF_SLUG` (e.g. `:dwx-update`), and
`:0.0.$CI_PIPELINE_IID` (SemVer, for Fleet image-scan ordering).

**Deploy loop:** push → CI builds+pushes → Fleet syncs the manifests → rollout.
(Fleet does not build images; GitLab CI does.)

Image pull: the registry is private, so the web Deployment references a
read-only pull secret **`datadeer-pull`** (a `read_registry` GitLab deploy token,
created in the `datadeer` namespace out-of-band — not in git).

Release automation (enable after the first healthy deploy): either switch the
Deployment image to a Fleet **image-scan** marker on the `0.0.N` SemVer tags
(matches raven; Fleet writes the new tag back to git), or add a CI commit-bump.
Until then the Deployment pins `:dwx-update` with `imagePullPolicy: Always`.

A manual build is only needed for local testing:
`docker build -f deploy/Dockerfile -t reg.devops.dwxenterprises.net/yeehawitsjake/datadeer:dev .`

## Deploy via Fleet

0. Prepare the internal PostgreSQL once: create the `website` login role and
   apply the schema:
   ```
   psql -h <internal-postgres-host> -U <admin> -d datadeer -f deploy/db/schema.sql
   ```
1. Create the real Secret in the downstream cluster (do **not** commit it):
   ```
   kubectl create namespace datadeer
   kubectl -n datadeer create secret generic datadeer-secrets \
     --from-literal=DB_HOST=<internal-postgres-ip> \
     --from-literal=DB_PASSWORD=... \
     --from-literal=COUCH_AUTH=admin:... \
     --from-literal=RECAPTCHA_SECRET=... \
     --from-literal=FLICKR_API_KEY=...
   ```
   (Or manage it with SealedSecrets / External Secrets.) The read-only image
   pull secret `datadeer-pull` must also exist in the namespace.
2. Register the repo with Fleet (on the Fleet-managing cluster):
   ```
   kubectl apply -f deploy/fleet-gitrepo.example.yaml
   ```
   Fleet watches `deploy/k8s` on branch `dwx-update` and rolls out the bundle.

## Security changes applied in this branch

- **SQL injection**: ALL data access is now **PDO prepared statements**. Besides
  the core (`Service_Auth`, `deercoinLib`), every feature file was migrated:
  chats (private + group), the v1/v2 game engine (`GameBoard`), poker,
  tic-tac-toe, minesweeper listing, md5 hash tool, page search, phone sync, and
  the (disabled) FBLA tracker. The unescaped `$reason` injection in
  `transferCoins()` is fixed; the balance-check/insert now runs in a transaction
  (prevents DeerCoin double-spend races). Output that echoes DB values now passes
  through `htmlspecialchars()`.
- **Secrets**: removed `parse_ini_file("/var/www/php/pass.ini")` from the core
  path; secrets now come from the environment / K8s Secret.
- **Sessions**: `startSession.php` sets `HttpOnly` + `Secure` (on HTTPS) +
  `SameSite=Lax` + strict mode; session ID is regenerated on login (fixation).
- **"Remember me"**: tokens stored **hashed** (SHA-256), compared with
  `hash_equals()`; cookies are `HttpOnly`/`Secure`/`SameSite`; sign-out deletes
  them with the correct path.
- **Uploads** (`php/lib.php`): re-enabled extension/length checks (previously
  commented out) and switched the stored filename to a CSPRNG (`random_int`).
- **Headers** (`php/httpHeader.php`): added a Content-Security-Policy, dropped
  the deprecated `X-XSS-Protection`.
- **PHP runtime** (`docker/php.ini`): `expose_php=Off`, `display_errors=Off`,
  dangerous unused functions disabled (`shell_exec` left on — see note below).

## MySQL→Postgres dialect changes made during migration

For reference, the per-feature translations applied:

- `REPLACE INTO` / `insert ... on duplicate` → `INSERT ... ON CONFLICT (...) DO UPDATE/NOTHING`
- `UNIX_TIMESTAMP(NOW())` → `extract(epoch from now())`
- `(x+1) MOD n` → `mod(x+1, cast(n as int))`
- `unhex(...)` / `md5()` binary → `decode(..., 'hex')` into `bytea`
- `concat(a,b)` → `a || b`
- backtick-quoted identifiers → double-quoted; reserved words `"user"`, `"in"`,
  `"out"`, `"length"` are quoted in both schema and queries
- `mysqli_insert_id()` → `INSERT ... RETURNING id`

The schema for every migrated table lives in `db/schema.sql` (validated against
PostgreSQL 16); apply it to the internal DB server. The optional self-hosted
init ConfigMap (`optional-selfhosted-postgres/20-postgres-init-configmap.yaml`)
is **generated** from it via `db/gen-init-configmap.py` — edit `schema.sql`, then
regenerate.

## Follow-up hardening (optional, non-blocking)

- Tighten the CSP to nonces (remove `'unsafe-inline'`).
- Review ImageMagick usage in `dognet` (ImageTragick / policy.xml).
- Consider persistent volumes for uploads (`share`, `dognet`, `filepile`) and
  for the legal logs if you must retain them across pod restarts.
