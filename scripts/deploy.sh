#!/usr/bin/env bash
# Deploy Ikhtibar ke Hostinger lewat SSH (docs/DEPLOY.md).
#   scripts/deploy.sh            deploy commit HEAD
#   FORCE=1 scripts/deploy.sh    lewati pemeriksaan "ada ujian berjalan" (hanya kalau yakin)
#   SKIP_TESTS=1 ...             lewati test lokal (tidak disarankan)
#   DRY_RUN=/path scripts/deploy.sh   hanya siapkan paket rilis ke folder itu (gladi lokal), tanpa server
# Yang dikirim: isi commit HEAD (git archive) + aset Vite hasil build lokal. .env, storage/,
# dan vendor/ di server tidak disentuh; vendor dipasang ulang oleh composer di server.
set -euo pipefail

cd "$(dirname "$0")/.."
ROOT="$(pwd)"

if [ -z "${DRY_RUN:-}" ]; then
    [ -f scripts/deploy.env ] || { echo "scripts/deploy.env belum ada (salin dari scripts/deploy.env.example)."; exit 1; }
    # shellcheck disable=SC1091
    source scripts/deploy.env
    : "${DEPLOY_SSH:?}" "${DEPLOY_PATH:?}"
fi
DEPLOY_SSH="${DEPLOY_SSH:-}"
DEPLOY_PATH="${DEPLOY_PATH:-}"
DEPLOY_PORT="${DEPLOY_PORT:-65002}"
DEPLOY_PHP="${DEPLOY_PHP:-php}"
DEPLOY_COMPOSER="${DEPLOY_COMPOSER:-composer}"
SSH=(ssh -p "$DEPLOY_PORT" "$DEPLOY_SSH")
remote() { "${SSH[@]}" "cd $(printf '%q' "$DEPLOY_PATH") && $*"; }

step() { printf '\n\033[1m== %s\033[0m\n' "$*"; }

step "Memeriksa repo lokal"
if [ -n "$(git status --porcelain)" ]; then
    echo "Ada perubahan yang belum di-commit. Commit dulu supaya yang dideploy jelas versinya."
    exit 1
fi
REV="$(git rev-parse --short HEAD)"
echo "Commit: $REV ($(git log -1 --format=%s))"

if [ "${SKIP_TESTS:-0}" != "1" ]; then
    step "Menjalankan test"
    php artisan test --compact
fi

step "Build aset (Vite)"
npm ci --no-audit --no-fund >/dev/null
npm run build >/dev/null
echo "public/build siap."

step "Menyiapkan paket rilis"
STAGE="$(mktemp -d)"
trap 'rm -rf "$STAGE"' EXIT
git archive HEAD | tar -x -C "$STAGE"
cp -R public/build "$STAGE/public/build"
rm -rf "$STAGE/tests" "$STAGE/.github" "$STAGE/node_modules"
echo "$REV" > "$STAGE/REVISION"

if [ -n "${DRY_RUN:-}" ]; then
    mkdir -p "$DRY_RUN"
    rsync -a --delete --exclude='/.env' --exclude='/storage/' --exclude='/vendor/' "$STAGE/" "$DRY_RUN/"
    echo "Paket rilis $REV disalin ke $DRY_RUN (tanpa server)."
    exit 0
fi

FIRST_DEPLOY=0
if ! remote "test -f artisan" 2>/dev/null; then
    FIRST_DEPLOY=1
    echo "Server belum berisi aplikasi: deploy pertama."
fi

if [ "$FIRST_DEPLOY" = "0" ] && [ "${FORCE:-0}" != "1" ]; then
    step "Pemeriksaan server sebelum deploy"
    remote "$DEPLOY_PHP artisan ikhtibar:check --before-deploy" || {
        echo "Pemeriksaan gagal (lihat tabel di atas). Perbaiki dulu, atau FORCE=1 kalau yakin."
        exit 1
    }
fi

step "Mengirim file ke $DEPLOY_SSH:$DEPLOY_PATH"
remote "true" 2>/dev/null || "${SSH[@]}" "mkdir -p $(printf '%q' "$DEPLOY_PATH")"
rsync -az --delete \
    -e "ssh -p $DEPLOY_PORT" \
    --exclude='/.env' \
    --exclude='/storage/' \
    --exclude='/vendor/' \
    --exclude='/bootstrap/cache/*.php' \
    --exclude='/public/css/filament/' \
    --exclude='/public/js/filament/' \
    --exclude='/public/fonts/filament/' \
    "$STAGE/" "$DEPLOY_SSH:$DEPLOY_PATH/"

step "Memasang dependency dan migrasi di server"
remote "mkdir -p storage/app/private storage/framework/cache storage/framework/sessions storage/framework/views storage/logs bootstrap/cache && chmod -R u+rwX,go-w storage bootstrap/cache"
if [ "$FIRST_DEPLOY" = "1" ] && ! remote "test -f .env"; then
    echo
    echo "File .env belum ada di server. Buat dari .env.production.example (lihat docs/DEPLOY.md langkah 4),"
    echo "lalu jalankan skrip ini lagi."
    exit 1
fi
remote "test ! -f vendor/autoload.php || $DEPLOY_PHP artisan down --retry=30"
remote "$DEPLOY_COMPOSER install --no-dev --optimize-autoloader --no-interaction --no-progress"
# Deploy pertama: APP_KEY dibuat sekali di server (jangan pernah dibuat ulang: session dan data terenkripsi hilang).
remote "grep -q '^APP_KEY=base64:' .env || $DEPLOY_PHP artisan key:generate --force"
remote "$DEPLOY_PHP artisan migrate --force"
remote "$DEPLOY_PHP artisan optimize && $DEPLOY_PHP artisan filament:optimize"
remote "$DEPLOY_PHP artisan up"

step "Pemeriksaan setelah deploy"
remote "$DEPLOY_PHP artisan ikhtibar:check --http" || echo "Ada pemeriksaan yang gagal: perbaiki sesuai tabel di atas."

echo
echo "Selesai: $REV terpasang."
