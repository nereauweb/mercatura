#!/usr/bin/env bash
# Mercatura — release steps. Run from the application root after the code is in place.
# Needs PHP 8.4 and Node 22 on PATH (Vite 8). On Debian, keep system Node 18 and
# prefix: sudo -u www-data env PATH="/opt/node22/bin:/usr/local/bin:/usr/bin:/bin" bash deploy/deploy.sh
set -euo pipefail

PHP="${PHP:-php8.4}"

# Private packages (vcs repositories in composer.json): check that Composer's GitHub
# token can read each one before composer touches vendor/, so a rejected token stops
# the deploy with the site still running. The token goes to curl on stdin, never in argv;
# it is the last line of the output (old Composer on PHP 8.4 prints deprecations first).
token="$($PHP /usr/bin/composer config github-oauth.github.com 2>/dev/null | tail -n 1 || true)"
for url in $($PHP -r 'foreach ((json_decode(file_get_contents("composer.json"), true)["repositories"] ?? []) as $r) { if (($r["type"] ?? "") === "vcs") echo $r["url"], PHP_EOL; }'); do
    case "$url" in https://github.com/*) ;; *) continue ;; esac
    repo="${url#https://github.com/}"
    repo="${repo%.git}"
    if ! printf 'header = "Authorization: Bearer %s"\n' "$token" | curl -sf -K - -o /dev/null "https://api.github.com/repos/$repo"; then
        echo "Composer's GitHub token cannot read $repo: deploy stopped, vendor/ untouched." >&2
        exit 1
    fi
done

$PHP /usr/bin/composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction
npm ci --no-audit --no-fund
npm run build

$PHP artisan down --retry=30 || true
$PHP artisan migrate --force
$PHP artisan storage:link
$PHP artisan optimize:clear
$PHP artisan config:cache
$PHP artisan route:cache
$PHP artisan view:cache
$PHP artisan event:cache
$PHP artisan queue:restart
$PHP artisan up
$PHP artisan catalog:warm-cache

echo "Deployed. Remember scout:import if the search index is new."
