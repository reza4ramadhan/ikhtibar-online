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

# PENGAMAN: rsync --delete menghapus apa pun di DEPLOY_PATH yang tidak ada di rilis. Akun SSH
# Hostinger juga memegang file SIMTAD, jadi tujuan wajib folder khusus bernama "ikhtibar"
# (DECISIONS #21), bukan folder home, public_html, atau domains/.
if [ -z "${DRY_RUN:-}" ]; then
    case "$DEPLOY_PATH" in
        */ikhtibar) ;;
        *) echo "DEPLOY_PATH harus folder khusus bernama 'ikhtibar' (mis. /home/u…/ikhtibar), sekarang: '$DEPLOY_PATH'"; exit 1 ;;
    esac
    case "$DEPLOY_PATH" in
        *public_html*|*/domains/*) echo "DEPLOY_PATH tidak boleh di dalam public_html atau domains/: '$DEPLOY_PATH'"; exit 1 ;;
    esac
    # Folder web subdomain yang diisi salinan public/ (Hostinger tidak mengikuti symlink, DECISIONS #22).
    # Wajib satu folder khusus DI DALAM public_html, bukan public_html itu sendiri (isi SIMTAD).
    if [ -n "${DEPLOY_PUBLIC_DIR:-}" ]; then
        case "$DEPLOY_PUBLIC_DIR" in
            */public_html/?*) ;;
            *) echo "DEPLOY_PUBLIC_DIR harus subfolder di dalam public_html, sekarang: '$DEPLOY_PUBLIC_DIR'"; exit 1 ;;
        esac
        case "$DEPLOY_PUBLIC_DIR" in
            */public_html/*/*|*/) echo "DEPLOY_PUBLIC_DIR harus tepat satu tingkat di bawah public_html, tanpa / di akhir: '$DEPLOY_PUBLIC_DIR'"; exit 1 ;;
        esac
    fi
fi
DEPLOY_PORT="${DEPLOY_PORT:-65002}"
DEPLOY_PHP="${DEPLOY_PHP:-php}"
DEPLOY_COMPOSER="${DEPLOY_COMPOSER:-composer}"
SSH_OPTS=(-p "$DEPLOY_PORT")
[ -n "${DEPLOY_SSH_KEY:-}" ] && SSH_OPTS+=(-i "$DEPLOY_SSH_KEY" -o IdentitiesOnly=yes)
SSH=(ssh "${SSH_OPTS[@]}" "$DEPLOY_SSH")
RSYNC_SSH="ssh ${SSH_OPTS[*]}"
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

# Deploy pertama = aplikasi belum terpasang lengkap (vendor/ belum ada), termasuk saat skrip
# dijalankan ulang setelah membuat .env.
FIRST_DEPLOY=0
if ! remote "test -f vendor/autoload.php" 2>/dev/null; then
    FIRST_DEPLOY=1
    echo "Aplikasi belum terpasang lengkap di server: deploy pertama."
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
    -e "$RSYNC_SSH" \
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
# Composer dijalankan dengan PHP 8.4 secara eksplisit: `php` bawaan akun bisa versi lain (7.4 untuk SIMTAD).
remote "$DEPLOY_PHP \$(command -v $DEPLOY_COMPOSER) install --no-dev --optimize-autoloader --no-interaction --no-progress"
# Deploy pertama: APP_KEY dibuat sekali di server (jangan pernah dibuat ulang: session dan data terenkripsi hilang).
remote "grep -q '^APP_KEY=base64:' .env || $DEPLOY_PHP artisan key:generate --force"
remote "$DEPLOY_PHP artisan migrate --force"
remote "$DEPLOY_PHP artisan optimize && $DEPLOY_PHP artisan filament:optimize"

if [ -n "${DEPLOY_PUBLIC_DIR:-}" ]; then
    step "Menyalin public/ ke folder web $DEPLOY_PUBLIC_DIR"
    PUB_Q=$(printf '%q' "$DEPLOY_PUBLIC_DIR")
    # Folder lama berupa symlink (cara pertama) diganti folder biasa.
    remote "if [ -L $PUB_Q ]; then rm $PUB_Q; fi; mkdir -p $PUB_Q"
    # index.php dibuat ulang dengan path absolut ke aplikasi; dikecualikan dari --delete.
    remote "rsync -a --delete --exclude=/index.php public/ $PUB_Q/ && sed \"s#__DIR__.'/../#'$DEPLOY_PATH/#g\" public/index.php > $PUB_Q/index.php.tmp && mv $PUB_Q/index.php.tmp $PUB_Q/index.php && grep -q \"'$DEPLOY_PATH/vendor/autoload.php'\" $PUB_Q/index.php"
fi
remote "$DEPLOY_PHP artisan up"

step "Pemeriksaan setelah deploy"
remote "$DEPLOY_PHP artisan ikhtibar:check --http" || echo "Ada pemeriksaan yang gagal: perbaiki sesuai tabel di atas."

echo
echo "Selesai: $REV terpasang."
