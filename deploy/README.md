# FTP deployment

The host has FTP only (no shell, `composer` or `artisan`). Everything is built locally by
`deploy/ftp-release.sh`, which also tells you exactly which files to upload or delete.

Working folder (outside the repo, default `../tilltrack.deploy`, override with `DEPLOY_DIR`):

| Folder                 | Meaning                                                                    |
| ---------------------- | -------------------------------------------------------------------------- |
| `build/`               | full build workspace (keeps `vendor/`, `node_modules/` as caches)          |
| `release/`             | exactly what should be on the server                                       |
| `live/`                | snapshot of what **is** on the server (updated by `commit`)                |
| `out/<time>-<commit>/` | `upload.txt`, `delete.txt`, `changes/`, `migrations.txt`, `migrations.sql` |

What the build does for you:

- `composer install --no-dev`
- `bootstrap/cache/packages.php` regenerated without dev packages
- Filament assets published
- `npm run build`, which includes Wayfinder
- strips tests, docs, tool configs and frontend sources

It **never** ships:

- `.env`
- `storage/` data (only the empty folder skeleton)
- config or route caches

## Settings (env vars)

```bash
export HOST_PHP=8.4                        # host PHP version; build warns if dependencies need newer
export BUILD_ENV_FILE=~/tilltrack.prod.env # optional: APP_NAME / VITE_* values baked into JS (no secrets needed)
export PRETEND_ENV_FILE=$PWD/.env.local    # optional: local MySQL used to turn new migrations into SQL
```

`PRETEND_ENV_FILE` must point to a MySQL/MariaDB database of the same engine as the host. Nothing is
executed against it (pretend mode); it is only needed for the SQL grammar. **Don't point it at production.**

## One-time setup

1. **Check host PHP.** Upload a `phpinfo.php` (`<?php phpinfo();`), read the version and extensions, then delete it.
   The current `composer.lock` needs **PHP ≥ 8.4**. Needed extensions:
    - pdo_mysql
    - mbstring
    - openssl
    - tokenizer
    - xml
    - ctype
    - fileinfo
    - intl (Filament)
    - zip (imports)
2. **Commit the root `.htaccess`.** It rewrites requests to `public/`, and only committed files are built.
3. **Create the server `.env`** by hand from `.env.example`, then upload it once. Set:
    - `APP_ENV=production`
    - `APP_DEBUG=false`
    - `APP_URL`
    - `APP_KEY` (generate locally: `php artisan key:generate --show`)
    - `DB_*`
    - `SESSION_DRIVER`, `CACHE_STORE`, `QUEUE_CONNECTION` (`database` is fine)
4. **Permissions:** in the FTP client, set `storage/` (recursively) and `bootstrap/cache/` to 755, or 775 if the host requires it.
5. **Database:**
    - Fresh install: run `migrations.sql` from the first build (see below), then the seed data (e.g. an export of a locally seeded DB).
    - Existing install: just make sure the `migrations` table matches the deployed code.
6. **Seed the `live/` snapshot**, choosing one of two options:
    - Fresh server: leave `live/` empty. The first build lists everything, so you upload `changes/` completely.
    - Already-deployed server: download the whole site over FTP once into a folder, then
      `deploy/ftp-release.sh init-live /path/to/download`.

## Every release

1. **Commit** your changes. The build uses `HEAD`; uncommitted changes are refused unless you pass `--allow-dirty`, and even then they are not included.
2. **Build:**
    ```bash
    deploy/ftp-release.sh build
    ```
    The summary prints:
    - the number of files to upload and delete
    - whether `vendor/` or the frontend changed
    - any new migrations
3. **Review:**
    - `out/<latest>/upload.txt`
    - `delete.txt`
    - `migrations.sql`, if present
4. **(Optional) maintenance mode:** locally run `php artisan down --render="errors::503"`, upload the generated
   `storage/framework/down` file to the same path on the server, then run `php artisan up` locally.
5. **Database (phpMyAdmin → SQL tab):** run `migrations.sql`.
    - Additive changes (new tables or columns): run them _before_ uploading code.
    - Changes that drop or rename columns: run them _after_.
    - The file ends each migration with an `INSERT INTO migrations …`, so a later real `migrate` won't re-run it.
    - Check data migrations by hand: pretend mode can't see rows, so only the schema SQL is captured. Example: `convert_model_morph_types_to_aliases` produced only `select exists …` lines; its `UPDATE`s must be written manually.
6. **Upload** the contents of `out/<latest>/changes/` to the site root (the folder that contains `public/`), in this order:
    1. `vendor/` (if changed)
    2. `public/build/assets/` (new hashed files don't break the running site)
    3. everything else (`app/`, `config/`, `routes/`, `resources/views/`, `database/`, `bootstrap/`, `public/` …)
    4. `public/build/manifest.json` **last**
7. **Delete** the paths listed in `delete.txt` on the server (old build assets, removed classes…).
8. **Clear caches by hand** (the server has no `artisan`):
    - delete `bootstrap/cache/config.php`, `routes-v7.php` and `events.php` if they exist
    - if views changed and look stale, empty `storage/framework/views/` (keep `.gitignore`)
9. If you enabled maintenance mode, delete `storage/framework/down`.
10. **Smoke test:**
    - login
    - New Sale screen
    - `/admin` (Filament)
11. **Mark as uploaded:**
    ```bash
    deploy/ftp-release.sh commit
    ```
    Only do this after the upload succeeded, otherwise the next diff will be wrong. If an upload failed
    half-way, don't commit; just upload the same `changes/` again.

## Notes

- **Why not upload local `vendor/`?** It has dev packages, and its `bootstrap/cache/packages.php` references them, which crashes production.
- **Composer changes** (`composer.lock` changed) can touch thousands of `vendor/` files; they are all in `upload.txt`.
- **No `config:cache` / `route:cache`:** they bake in local absolute paths and the local `.env`.
- **Rollback:** check out the previous commit, run `build`, and upload the resulting `changes/`. Revert DB changes by hand.
- **Automation alternative:** if the host allows it, `lftp -e "mirror -R --only-newer release/ /site/root"` can upload
  directly, but it uses timestamps, not checksums, so the `upload.txt` workflow is more precise.
- `storage/app/.release` on the server contains the deployed commit hash.
