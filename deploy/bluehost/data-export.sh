#!/usr/bin/env bash
# Run this on YOUR computer (not on Bluehost). Exports only the DATA (no tables) of the local
# EITF HRMS database to data.sql, ready to import in cPanel > phpPgAdmin AFTER schema.sql.
#
# Usage:   ./data-export.sh                      (uses the defaults below)
#          PGHOST=localhost PGPORT=5435 PGUSER=eitf PGDATABASE=eitf_hrms ./data-export.sh
# Password: set PGPASSWORD in your shell or ~/.pgpass. It is never written to the output file.
#
# If "pg_dump: command not found" on macOS:   brew install libpq
#                                             export PATH="$(brew --prefix libpq)/bin:$PATH"
set -euo pipefail

export PGHOST="${PGHOST:-localhost}"
export PGPORT="${PGPORT:-5435}"
export PGUSER="${PGUSER:-eitf}"
DB="${PGDATABASE:-eitf_hrms}"
OUT="${1:-data.sql}"

if ! command -v pg_dump >/dev/null 2>&1; then
  for d in "$(brew --prefix libpq 2>/dev/null || true)/bin" /opt/homebrew/opt/libpq/bin /usr/local/opt/libpq/bin; do
    [ -x "$d/pg_dump" ] && PATH="$d:$PATH" && break
  done
fi
if ! command -v pg_dump >/dev/null 2>&1; then
  echo "pg_dump not found. On macOS run:  brew install libpq" >&2
  echo "then:  export PATH=\"\$(brew --prefix libpq)/bin:\$PATH\"  and run this script again." >&2
  exit 1
fi

# --column-inserts: plain INSERT statements phpPgAdmin can run; --no-owner/--no-privileges: host-independent.
# Laravel bookkeeping tables are excluded (the installer creates them).
pg_dump --data-only --column-inserts --no-owner --no-privileges \
  --exclude-table-data='migrations' --exclude-table-data='laravel_*' \
  --file "$OUT" "$DB"

# Remove client-only settings lines that need superuser or differ per host.
sed -i.bak -e '/^SET /d' -e '/^SELECT pg_catalog.set_config/d' "$OUT" && rm -f "$OUT.bak"

echo "Wrote $OUT ($(du -h "$OUT" | cut -f1)). Import it in phpPgAdmin: select your database > SQL > Choose file."
echo "If the file is larger than the upload limit, split it:  split -l 20000 $OUT data_part_"
