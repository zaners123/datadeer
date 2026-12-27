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
    schema.sql                   # canonical Postgres schema (schemas + core userdata tables)
  k8s/                           # the Fleet bundle (one GitRepo path)
    00-namespace.yaml
    10-configmap.yaml            # non-secret config (DB_HOST, DB_NAME, COUCH_URL, ...)
    11-secret.example.yaml       # EXAMPLE ONLY — real secret supplied out-of-band
    20-postgres-init-configmap.yaml  # role creation + schema (first-boot initdb)
    21-postgres-statefulset.yaml # Postgres 16 + PVC + headless service
    30-app-deployment.yaml       # web Deployment + Service
    31-app-ingress.yaml          # Ingress (Traefik + cert-manager)
    fleet.yaml                   # Fleet bundle options
    .fleetignore                 # excludes the example secret
  fleet-gitrepo.example.yaml     # GitRepo CR registering this repo with Fleet
```

## Configuration (environment variables)

All configuration is read by `php/config.php` via `cfg()` with an optional
legacy `pass.ini` fallback. Set these through the ConfigMap (non-secret) and
Secret (secret):

| Variable            | Source     | Purpose                                   |
|---------------------|------------|-------------------------------------------|
| `DB_HOST`           | ConfigMap  | Postgres host (`datadeer-postgres`)       |
| `DB_PORT`           | ConfigMap  | Postgres port (`5432`)                    |
| `DB_NAME`           | ConfigMap  | Database name (`datadeer`)                |
| `DB_USER`           | ConfigMap  | App DB role (`website`)                   |
| `DB_PASSWORD`       | **Secret** | App DB role password                      |
| `COUCH_URL`         | ConfigMap  | CouchDB base URL                          |
| `COUCH_AUTH`        | **Secret** | CouchDB `user:password`                   |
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
         postgresql://website@datadeer-postgres/datadeer?search_path=userdata
```
Then run `db/schema.sql` to ensure constraints/grants. **Note:** the `remember`
table's `rememberkey` is now a SHA-256 *hash*; legacy plaintext tokens will not
validate, so users simply re-authenticate once (their accounts are unaffected).

## Build & push the image

```
docker build -f deploy/Dockerfile -t \
  registry.devops.dwxenterprises.net/yeehawitsjake/datadeer:latest .
docker push registry.devops.dwxenterprises.net/yeehawitsjake/datadeer:latest
```

## Deploy via Fleet

1. Create the real Secret in the downstream cluster (do **not** commit it):
   ```
   kubectl create namespace datadeer
   kubectl -n datadeer create secret generic datadeer-secrets \
     --from-literal=DB_PASSWORD=... \
     --from-literal=POSTGRES_PASSWORD=... \
     --from-literal=COUCH_AUTH=admin:... \
     --from-literal=RECAPTCHA_SECRET=... \
     --from-literal=FLICKR_API_KEY=...
   ```
   (Or manage it with SealedSecrets / External Secrets.)
2. Register the repo with Fleet (on the Fleet-managing cluster):
   ```
   kubectl apply -f deploy/fleet-gitrepo.example.yaml
   ```
   Fleet watches `deploy/k8s` on branch `dwx-update` and rolls out the bundle.

The app pods may `CrashLoop`/`NotReady` briefly until Postgres finishes its
first-boot init; they recover automatically.

## Security changes applied in this branch (core)

- **SQL injection**: core data access (`php/Service_Auth.php`, `php/deercoinLib.php`)
  rewritten to **PDO prepared statements**. The unescaped `$reason` injection in
  `transferCoins()` is fixed; the balance-check/insert now runs in a transaction
  (prevents DeerCoin double-spend races).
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

## Remaining work (tracked)

The following feature files still use the old `mysqli_connect(... pass.ini ...)`
pattern and must be ported to `getPDO()` + prepared statements (and their SQL
translated from MySQL to Postgres dialect — backticks, `REPLACE INTO`, etc.):

- `html/chats/chatFunc.php`, `html/chats/gchat/chatLib.php`, `html/chats/pchat/index.php`
- `html/game/v1/boardMaster.php`
- `html/game/v2/index.php`, `html/game/v2/join.php`, `html/game/v2/lib.php`
- `html/game/v2/poker/lib.php`, `html/game/v2/tictactoe/lib.php`
- `html/md5/api.php`, `html/md5/myfeeder.php`, `html/md5/lib.php`
- `html/search/index.php`
- `html/phone/sendNotRead.php`
- `html/cs/index.php`
- `html/dognet/doglib.php`

**Dependency note:** `deercoinLib.php` now type-hints a `PDO $conn`.
`html/dognet/doglib.php` and `html/game/v2/poker/lib.php` call `transferCoins()`
with a mysqli handle, so they must be migrated to pass `getPDO("userdata")`
(do these together with the DeerCoin callers).

Other hardening to follow up on: tighten CSP to nonces (remove
`'unsafe-inline'`), review ImageMagick usage in `dognet` (ImageTragick), and add
per-feature table DDL to `db/schema.sql` as each is ported.
