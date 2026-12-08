#!/usr/bin/env bash
# One-time local development setup for the Grocery Shopping app (LAMPP).
#
# Creates/recreates the grocery_auth and grocery_template databases and loads
# the schema + seed files. Safe to re-run (drops and recreates both DBs, but
# never touches grocery_acct_* account databases).
#
# Usage: scripts/setup_dev.sh [mysql-root-password]

set -euo pipefail

cd "$(dirname "$0")/.."

MYSQL=/opt/lampp/bin/mysql
PASS="${1:-}"
AUTH_DB=grocery_auth
TEMPLATE_DB=grocery_template

run_sql() {
  if [ -n "$PASS" ]; then
    "$MYSQL" -u root -p"$PASS" "$@"
  else
    "$MYSQL" -u root "$@"
  fi
}

echo "Recreating $AUTH_DB and $TEMPLATE_DB ..."
run_sql <<SQL
DROP DATABASE IF EXISTS $AUTH_DB;
DROP DATABASE IF EXISTS $TEMPLATE_DB;
CREATE DATABASE $AUTH_DB     CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
CREATE DATABASE $TEMPLATE_DB CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;
SQL

echo "Loading schemas ..."
run_sql "$AUTH_DB"     < sql/auth_schema.sql
run_sql "$TEMPLATE_DB" < sql/template_schema.sql
run_sql "$TEMPLATE_DB" < sql/template_seed.sql

echo "Done."
echo
echo "Next steps:"
echo "  1. Install the Apache alias (see apache/grocery.conf header) if not done."
echo "  2. Open http://localhost/grocery/ and create an account."
echo "  3. Optional: run the Access migration (scripts/import_access.php)."
