#!/usr/bin/env python3
"""Generate the Postgres init ConfigMap from schema.sql (single source of truth).

Usage:
    python3 deploy/db/gen-init-configmap.py > deploy/optional-selfhosted-postgres/20-postgres-init-configmap.yaml

The ConfigMap is mounted at /docker-entrypoint-initdb.d in the Postgres
StatefulSet. 00-create-role.sh creates the application role from the injected
password; 01-schema.sql (generated below) builds the schema.
"""
import os

HERE = os.path.dirname(os.path.abspath(__file__))
schema = open(os.path.join(HERE, "schema.sql")).read().rstrip("\n")

# Indent every schema line by 4 spaces to sit under "01-schema.sql: |".
schema_block = "\n".join(
    ("    " + ln).rstrip() if ln.strip() else "" for ln in schema.split("\n")
)

# The role-creation script. A plain (non "<<-") heredoc is used so there are no
# tabs inside the YAML literal block; after YAML strips the 4-space indent the
# closing "SQL" sits at column 0 as the heredoc requires.
yaml = '''# GENERATED FILE - do not edit by hand.
# Regenerate from the schema source of truth with:
#   python3 deploy/db/gen-init-configmap.py > deploy/optional-selfhosted-postgres/20-postgres-init-configmap.yaml
#
# Scripts in /docker-entrypoint-initdb.d run (in filename order) the FIRST time
# the Postgres data directory is initialized.
apiVersion: v1
kind: ConfigMap
metadata:
  name: datadeer-postgres-init
  namespace: datadeer
data:
  00-create-role.sh: |
    #!/bin/bash
    set -euo pipefail
    # Create the least-privilege application role. Password is injected via env
    # (WEBSITE_DB_PASSWORD) so it is never baked into the image or git.
    psql -v ON_ERROR_STOP=1 --username "$POSTGRES_USER" --dbname "$POSTGRES_DB" <<SQL
    DO \\$\\$
    BEGIN
      IF NOT EXISTS (SELECT FROM pg_roles WHERE rolname = 'website') THEN
        CREATE ROLE website LOGIN PASSWORD '${WEBSITE_DB_PASSWORD}';
      ELSE
        ALTER ROLE website LOGIN PASSWORD '${WEBSITE_DB_PASSWORD}';
      END IF;
    END
    \\$\\$;
    SQL

  01-schema.sql: |
'''
print(yaml + schema_block)
