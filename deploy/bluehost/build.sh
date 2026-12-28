#!/usr/bin/env bash
# Builds the upload bundle for Bluehost shared hosting into dist/bluehost/.
#
#   deploy/bluehost/build.sh --domain example.com [--api-sub api] [--web-sub hrms] [--skip-flutter] [--apk]
#
# Output (dist/bluehost/):
#   hrms-api.zip          Laravel API; extracts to ~/hrms-api/ (outside public_html); docroot -> ~/hrms-api/public
#   hrms-web.zip          Flutter web build + .htaccess; extract into the web subdomain's document root
#   database/schema.sql   run in phpPgAdmin first;  database/data-export.sh creates data.sql locally
#   env.production.template  copy to ~/hrms-api/.env and fill in
#   app-release.apk       (only with --apk)
set -euo pipefail

DOMAIN="example.com"; API_SUB="api"; WEB_SUB="hrms"; SKIP_FLUTTER=0; BUILD_APK=0
while [ $# -gt 0 ]; do
  case "$1" in
    --domain) DOMAIN="${2:?--domain needs a value}"; shift 2 ;;
    --api-sub) API_SUB="${2:?}"; shift 2 ;;
    --web-sub) WEB_SUB="${2:?}"; shift 2 ;;
    --skip-flutter) SKIP_FLUTTER=1; shift ;;
    --apk) BUILD_APK=1; shift ;;
    -h|--help) sed -n '2,12p' "$0"; exit 0 ;;
    *) echo "Unknown option: $1" >&2; exit 2 ;;
  esac
done

ROOT="$(cd "$(dirname "$0")/../.." && pwd)"
SRC="$ROOT/deploy/bluehost"
API_DIR="$ROOT/apps/api-php"
FLUTTER_DIR="$ROOT/apps/flutter"
OUT="$ROOT/dist/bluehost"
API_URL="https://$API_SUB.$DOMAIN"
WEB_URL="https://$WEB_SUB.$DOMAIN"

# Homebrew tools (composer/flutter) when not already on PATH.
if ! command -v composer >/dev/null 2>&1 && [ -x /opt/homebrew/bin/brew ]; then eval "$(/opt/homebrew/bin/brew shellenv)"; fi
command -v composer >/dev/null 2>&1 || { echo "composer not found (brew install composer)" >&2; exit 1; }
# Prefer PHP 8.2 (the hosting target) for composer when available.
COMPOSER_CMD=(composer)
if [ -x /opt/homebrew/opt/php@8.2/bin/php ]; then COMPOSER_CMD=(/opt/homebrew/opt/php@8.2/bin/php "$(command -v composer)"); fi
command -v zip >/dev/null 2>&1 || { echo "zip not found" >&2; exit 1; }

echo "== Bluehost bundle for $WEB_URL (web) and $API_URL (api)"
rm -rf "$OUT"; mkdir -p "$OUT/database"
STAGE="$(mktemp -d)"; trap 'rm -rf "$STAGE"' EXIT

fill() { sed -e "s|{{API_URL}}|$API_URL|g" -e "s|{{WEB_URL}}|$WEB_URL|g" -e "s|{{DOMAIN}}|$DOMAIN|g" "$1"; }

# ---------------------------------------------------------------- API
echo "== API: copying source"
mkdir -p "$STAGE/hrms-api"
rsync -a \
  --exclude '/vendor' --exclude '/.env' --exclude '/.env.*' --exclude '/tests' --exclude '/node_modules' \
  --exclude '/.phpunit*' --exclude '/phpunit.xml' --exclude '/.git*' --exclude '/.editorconfig' \
  --exclude '/storage/logs/*' --exclude '/storage/framework/cache/data/*' --exclude '/storage/framework/sessions/*' \
  --exclude '/storage/framework/views/*' --exclude '/storage/framework/testing/*' --exclude '/storage/app/public/*' \
  --exclude '/storage/app/private/*' --exclude '/storage/app/installed.lock' --exclude '/bootstrap/cache/*.php' \
  --exclude '/public/storage' --exclude '/public/hot' --exclude '.DS_Store' \
  "$API_DIR/" "$STAGE/hrms-api/"
rm -f "$STAGE/hrms-api/.env.example"

echo "== API: composer install --no-dev (platform php 8.2)"
# Extension requirements are checked on the host by the installer, not on this build machine.
( cd "$STAGE/hrms-api" && "${COMPOSER_CMD[@]}" install --no-dev --optimize-autoloader --no-interaction --prefer-dist \
    --ignore-platform-req='ext-*' >/dev/null )
# composer's post-autoload-dump ran package:discover; drop the generated manifests so the host rebuilds them.
rm -f "$STAGE/hrms-api/bootstrap/cache/"*.php
mkdir -p "$STAGE/hrms-api/bootstrap/cache"
for d in storage/app/public storage/app/private storage/framework/cache/data storage/framework/sessions storage/framework/views storage/framework/testing storage/logs; do
  mkdir -p "$STAGE/hrms-api/$d"; : > "$STAGE/hrms-api/$d/.gitkeep"
done
[ -f "$STAGE/hrms-api/bootstrap/cache/.gitignore" ] || printf '*\n!.gitignore\n' > "$STAGE/hrms-api/bootstrap/cache/.gitignore"

cp "$SRC/api.htaccess" "$STAGE/hrms-api/public/.htaccess"
# Safety net: if the document root is ever pointed at ~/hrms-api by mistake, serve nothing.
printf 'Require all denied\n' > "$STAGE/hrms-api/.htaccess"
cp "$ROOT/apps/api-php/database/schema.sql" "$STAGE/hrms-api/database/schema.sql"
cat > "$STAGE/hrms-api/DEPLOY-README.txt" <<EOF
EITF HRMS API - place this folder at  ~/hrms-api/  (next to public_html, NOT inside it).
Point the subdomain $API_SUB.$DOMAIN document root at  ~/hrms-api/public
Create ~/hrms-api/.env from env.production.template, then open $API_URL/install?token=YOUR_INSTALL_TOKEN
Full guide: docs/HOSTING-BLUEHOST-SHARED.md
EOF
# Directories storage/ and bootstrap/cache need to be writable by PHP (755 is normally enough on cPanel).
( cd "$STAGE" && zip -qr "$OUT/hrms-api.zip" hrms-api )

# ---------------------------------------------------------------- DB + env
cp "$API_DIR/database/schema.sql" "$OUT/database/schema.sql"
cp "$SRC/data-export.sh" "$OUT/database/data-export.sh"; chmod +x "$OUT/database/data-export.sh"
fill "$SRC/env.production.template" > "$OUT/env.production.template"

# ---------------------------------------------------------------- Flutter
FLUTTER_OK=0
if [ "$SKIP_FLUTTER" = 1 ]; then
  echo "== Flutter: skipped (--skip-flutter)"
elif [ ! -f "$FLUTTER_DIR/pubspec.yaml" ]; then
  echo "WARNING: $FLUTTER_DIR does not exist yet; skipping web/apk builds." >&2
else
  command -v flutter >/dev/null 2>&1 || { echo "flutter not found" >&2; exit 1; }
  FLUTTER_OK=1
  DEFINE="--dart-define=API_BASE_URL=$API_URL/api/v1"
  HASHED=0
  # Embed CanvasKit locally (strict CSP, no Google CDN); content-hash filenames when supported.
  WEBFLAGS="--release $DEFINE"
  HELP="$(cd "$FLUTTER_DIR" && flutter build web -h 2>&1 || true)"
  case "$HELP" in *no-web-resources-cdn*) WEBFLAGS="$WEBFLAGS --no-web-resources-cdn" ;; esac
  case "$HELP" in *web-content-hash*) WEBFLAGS="$WEBFLAGS --web-content-hash"; HASHED=1 ;; esac
  echo "== Flutter web: flutter build web $WEBFLAGS"
  ( cd "$FLUTTER_DIR" && flutter pub get >/dev/null && flutter build web $WEBFLAGS )
  mkdir -p "$STAGE/web"
  cp -R "$FLUTTER_DIR/build/web/." "$STAGE/web/"
  if [ "$HASHED" = 1 ]; then
    fill "$SRC/web.htaccess" > "$STAGE/web/.htaccess"
  else
    fill "$SRC/web.htaccess" | sed '/^#HASHED_BEGIN/,/^#HASHED_END/d' > "$STAGE/web/.htaccess"
  fi
  ( cd "$STAGE/web" && zip -qr "$OUT/hrms-web.zip" . )

  if [ "$BUILD_APK" = 1 ]; then
    echo "== Flutter apk"
    ( cd "$FLUTTER_DIR" && flutter build apk --release $DEFINE )
    cp "$FLUTTER_DIR/build/app/outputs/flutter-apk/app-release.apk" "$OUT/app-release.apk"
  fi
fi
[ "$BUILD_APK" = 1 ] && [ "$FLUTTER_OK" = 0 ] && echo "WARNING: --apk ignored (no Flutter build)" >&2

echo
echo "== Done: $OUT"
ls -lh "$OUT" "$OUT/database" | sed 's/^/   /'
echo "Next: follow docs/HOSTING-BLUEHOST-SHARED.md"
