#!/usr/bin/env bash
#
# Build a production release locally and list what changed since the last FTP upload.
#
#   deploy/ftp-release.sh build [--allow-dirty]   build release/ and write out/<timestamp>/
#   deploy/ftp-release.sh commit                  mark release/ as uploaded (copy to live/)
#   deploy/ftp-release.sh init-live <dir>         seed live/ from a full download of the server
#
# Environment variables:
#   DEPLOY_DIR        working dir (default: <repo>/../tilltrack.deploy)
#   BUILD_ENV_FILE    .env used for the build, e.g. production values for APP_NAME/VITE_*
#                     (default: .env.example). Secrets are not needed, nothing is shipped.
#   PRETEND_ENV_FILE  .env pointing to a MySQL DB (same engine as the host) used to generate
#                     migrations.sql. Optional; without it new migrations are only listed.
#   HOST_PHP          host PHP version, e.g. 8.3 (checked against composer.lock requirements)
#
set -euo pipefail

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
DEPLOY_DIR="${DEPLOY_DIR:-$(dirname "$REPO_DIR")/tilltrack.deploy}"
SRC_DIR="$DEPLOY_DIR/src"
BUILD_DIR="$DEPLOY_DIR/build"
RELEASE_DIR="$DEPLOY_DIR/release"
LIVE_DIR="$DEPLOY_DIR/live"
OUT_ROOT="$DEPLOY_DIR/out"

info() { printf '\033[1;34m==>\033[0m %s\n' "$*"; }
warn() { printf '\033[1;33mWARNING:\033[0m %s\n' "$*" >&2; }
die() { printf '\033[1;31mERROR:\033[0m %s\n' "$*" >&2; exit 1; }

# Paths (relative to the project root) never shipped to the server.
RELEASE_EXCLUDES=(
    '/.*'  # all root dotfiles/dirs (.env, .git, .npmrc, tool configs); root .htaccess is re-included
    '/AGENTS.md' '/CLAUDE.md' '/README.md' '/boost.json' '/opencode.json*'
    '/node_modules' '/tests' '/docs' '/deploy'
    '/phpstan.neon' '/phpunit.xml' '/pint.json' '/rector.php' '/peck.json'
    '/components.json' '/tsconfig.json' '/vite.config.*' '/eslint.config.*'
    '/package.json' '/package-lock.json' '/pnpm-workspace.yaml' '/pnpm-lock.yaml'
    '/resources/js' '/resources/css'
    '/public/hot' '/public/fonts-manifest.dev.json'
    '/vendor/bin'
    '*.sql' '*.zip'
)

build_env_file() {
    local source_env="${BUILD_ENV_FILE:-$BUILD_DIR/.env.example}"
    [[ -f "$source_env" ]] || die "Build env file not found: $source_env"

    local overrides=(
        'APP_ENV=production'
        'APP_DEBUG=false'
        "APP_KEY=base64:$(head -c 32 /dev/urandom | base64)"
        'DB_CONNECTION=sqlite'
        'DB_DATABASE=:memory:'
        'CACHE_STORE=array'
        'SESSION_DRIVER=array'
        'QUEUE_CONNECTION=sync'
        'LOG_CHANNEL=stderr'
    )
    local keys_pattern
    keys_pattern="^($(printf '%s\n' "${overrides[@]}" | cut -d= -f1 | paste -sd'|'))="

    { grep -Ev "$keys_pattern" "$source_env" || true; printf '%s\n' "${overrides[@]}"; } > "$BUILD_DIR/.env"
}

cmd_build() {
    local allow_dirty=false
    [[ "${1:-}" == "--allow-dirty" ]] && allow_dirty=true

    cd "$REPO_DIR"
    if [[ -n "$(git status --porcelain --untracked-files=no)" ]]; then
        $allow_dirty || die "Uncommitted changes in tracked files. Commit them or pass --allow-dirty (only committed code is built)."
        warn "Tracked files have uncommitted changes; they are NOT included (build uses HEAD)."
    fi
    git ls-files --error-unmatch .htaccess >/dev/null 2>&1 \
        || warn "Root .htaccess is not committed, so it is not in the release. Commit it (it rewrites requests to public/)."

    local commit
    commit="$(git rev-parse --short HEAD)"
    info "Building commit $commit into $DEPLOY_DIR"
    mkdir -p "$SRC_DIR" "$BUILD_DIR" "$RELEASE_DIR" "$LIVE_DIR" "$OUT_ROOT"

    info "Exporting committed files"
    rm -rf "$SRC_DIR" && mkdir -p "$SRC_DIR"
    git archive HEAD | tar -x -C "$SRC_DIR"
    # Keep vendor/ and node_modules/ between runs as install caches.
    rsync -a --delete --exclude=/vendor --exclude=/node_modules "$SRC_DIR/" "$BUILD_DIR/"

    build_env_file

    cd "$BUILD_DIR"
    info "composer install --no-dev"
    composer install --no-dev --optimize-autoloader --no-interaction --no-progress

    if [[ -n "${HOST_PHP:-}" ]]; then
        info "Checking platform requirements against host PHP $HOST_PHP"
        local min_php_id
        min_php_id="$(grep -oE 'PHP_VERSION_ID >= [0-9]+' vendor/composer/platform_check.php | grep -oE '[0-9]+$' | sort -n | tail -1)"
        local min_php="$((min_php_id / 10000)).$(((min_php_id / 100) % 100))"
        if php -r "exit(version_compare('$HOST_PHP', '$min_php', '>=') ? 0 : 1);"; then
            info "Host PHP $HOST_PHP satisfies the required PHP >= $min_php"
        else
            warn "Dependencies need PHP >= $min_php but host has $HOST_PHP. The site will refuse to boot!"
        fi
    else
        warn "HOST_PHP not set; skipping host PHP compatibility check."
    fi

    info "npm ci && npm run build"
    npm ci --no-audit --no-fund
    npm run build

    [[ -f public/build/manifest.json ]] || die "Vite manifest missing after build"
    if grep -q "laravel/boost\|barryvdh/laravel-debugbar\|laravel/pail" bootstrap/cache/packages.php 2>/dev/null; then
        die "bootstrap/cache/packages.php still lists dev packages"
    fi

    info "Assembling release/"
    local rsync_args=(-a --delete --delete-excluded --include='/.htaccess'
        # storage/: ship only the directory skeleton (.gitignore files), never data
        --include='/storage/' --include='/storage/**/' --include='/storage/**/.gitignore' --exclude='/storage/**'
        # bootstrap/cache/: only the package manifests regenerated by --no-dev install
        --include='/bootstrap/cache/.gitignore' --include='/bootstrap/cache/packages.php'
        --include='/bootstrap/cache/services.php' --exclude='/bootstrap/cache/*'
    )
    local pattern
    for pattern in "${RELEASE_EXCLUDES[@]}"; do
        rsync_args+=(--exclude="$pattern")
    done
    rsync "${rsync_args[@]}" "$BUILD_DIR/" "$RELEASE_DIR/"
    echo "$commit" > "$RELEASE_DIR/storage/app/.release"  # not served; handy to know what is live

    local symlinks
    symlinks="$(find "$RELEASE_DIR" -type l | head -5)"
    [[ -z "$symlinks" ]] || warn "Release contains symlinks (FTP can't upload them):"$'\n'"$symlinks"

    diff_release "$commit"
}

diff_release() {
    local commit="$1"
    local out_dir
    out_dir="$OUT_ROOT/$(date +%Y%m%d-%H%M%S)-$commit"
    mkdir -p "$out_dir/changes"

    info "Comparing release/ with live/ (checksums)"
    local itemized="$out_dir/rsync-itemized.txt"
    rsync -rlcn --delete --itemize-changes "$RELEASE_DIR/" "$LIVE_DIR/" > "$itemized"

    # ">f..." = file to upload (new or changed), "*deleting" = remove from server
    grep -E '^[<>c]f' "$itemized" | cut -c13- | sort > "$out_dir/upload.txt" || true
    grep -E '^\*deleting' "$itemized" | sed -E 's/^\*deleting +//' | sort -r > "$out_dir/delete.txt" || true

    if [[ -s "$out_dir/upload.txt" ]]; then
        rsync -a --files-from="$out_dir/upload.txt" "$RELEASE_DIR/" "$out_dir/changes/"
    fi

    write_migrations_sql "$out_dir"

    local upload_count delete_count
    upload_count="$(wc -l < "$out_dir/upload.txt")"
    delete_count="$(wc -l < "$out_dir/delete.txt")"

    echo
    info "Release $commit"
    echo "  Files to upload : $upload_count   ($out_dir/upload.txt)"
    echo "  Paths to delete : $delete_count   ($out_dir/delete.txt)"
    echo "  Changed files   : $out_dir/changes/   <- upload this folder's contents to the site root"
    grep -q '^vendor/' "$out_dir/upload.txt" && echo "  * vendor/ changed ($(grep -c '^vendor/' "$out_dir/upload.txt") files): upload it first"
    grep -q '^public/build/' "$out_dir/upload.txt" && echo "  * Frontend changed: upload public/build/manifest.json LAST"
    grep -qE '^(config|routes|bootstrap)/' "$out_dir/upload.txt" && echo "  * config/routes/bootstrap changed: delete bootstrap/cache/config.php & routes-*.php on server if present"
    [[ -f "$out_dir/migrations.txt" ]] && echo "  * NEW MIGRATIONS: see $out_dir/migrations.txt and migrations.sql"
    echo
    echo "After a successful upload run:  deploy/ftp-release.sh commit"
}

write_migrations_sql() {
    local out_dir="$1"
    local migrations
    migrations="$(grep -E '^database/migrations/[^/]+\.php$' "$out_dir/upload.txt" | while read -r file; do
        [[ -f "$LIVE_DIR/$file" ]] || echo "$file"
    done || true)"
    [[ -n "$migrations" ]] || return 0

    echo "$migrations" > "$out_dir/migrations.txt"
    warn "New migrations:"$'\n'"$migrations"

    if [[ -z "${PRETEND_ENV_FILE:-}" ]]; then
        warn "PRETEND_ENV_FILE not set: migrations.sql NOT generated. Write the SQL by hand or set it and re-run."
        return 0
    fi
    [[ -f "$PRETEND_ENV_FILE" ]] || die "PRETEND_ENV_FILE not found: $PRETEND_ENV_FILE"

    info "Generating migrations.sql (pretend mode, nothing is executed)"
    cp "$PRETEND_ENV_FILE" "$BUILD_DIR/.env.pretend"
    local files=()
    while read -r file; do files+=("$BUILD_DIR/$file"); done <<< "$migrations"
    if ! php "$REPO_DIR/deploy/pretend-migrations.php" "$BUILD_DIR" .env.pretend "${files[@]}" > "$out_dir/migrations.sql"; then
        rm -f "$BUILD_DIR/.env.pretend"
        die "Generating migrations.sql failed (check the DB in $PRETEND_ENV_FILE is reachable)"
    fi
    rm -f "$BUILD_DIR/.env.pretend"
}

cmd_commit() {
    [[ -d "$RELEASE_DIR" ]] || die "No release built yet"
    info "Marking release as live (release/ -> live/)"
    rsync -a --delete "$RELEASE_DIR/" "$LIVE_DIR/"
    info "Done. live/ now mirrors $(cat "$RELEASE_DIR/storage/app/.release" 2>/dev/null || echo 'the release')"
}

cmd_init_live() {
    local server_copy="${1:-}"
    [[ -d "$server_copy" ]] || die "Usage: $0 init-live <dir-with-full-download-of-server>"
    info "Seeding live/ from $server_copy (server data in storage/ and .env are ignored)"
    mkdir -p "$LIVE_DIR"
    rsync -a --delete --exclude='/.env*' \
        --include='/storage/' --include='/storage/**/' --include='/storage/**/.gitignore' --exclude='/storage/**' \
        --include='/bootstrap/cache/.gitignore' --include='/bootstrap/cache/packages.php' \
        --include='/bootstrap/cache/services.php' --exclude='/bootstrap/cache/*' \
        "$server_copy/" "$LIVE_DIR/"
}

case "${1:-}" in
    build) shift; cmd_build "$@" ;;
    commit) cmd_commit ;;
    init-live) shift; cmd_init_live "$@" ;;
    *) sed -n '3,17p' "$0" | sed 's/^# \{0,1\}//'; exit 1 ;;
esac
