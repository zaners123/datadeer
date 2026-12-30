# Optional: self-hosted PostgreSQL

These manifests are **NOT part of the Fleet bundle** (`deploy/k8s`). Production
points the app at an internal/managed PostgreSQL server via `DB_HOST` (see
`deploy/k8s/11-secret.example.yaml` and `deploy/README.md`).

Use these only if you want to run PostgreSQL inside the cluster (local/dev or a
self-contained demo):

```
kubectl apply -n datadeer -f deploy/optional-selfhosted-postgres/
```

- `21-postgres-statefulset.yaml` — Postgres 16 StatefulSet + headless Service + PVC.
- `20-postgres-init-configmap.yaml` — first-boot role + schema (generated from
  `deploy/db/schema.sql`; regenerate with `deploy/db/gen-init-configmap.py`).

If you use this, set `DB_HOST=datadeer-postgres` in the Secret/ConfigMap and add
`POSTGRES_PASSWORD` back to the Secret for the superuser.

For the external-DB path, apply the schema to your server instead:

```
psql -h <internal-postgres-host> -U <admin> -d datadeer -f deploy/db/schema.sql
```
(create the `website` login role first; see the grant block in `schema.sql`).
