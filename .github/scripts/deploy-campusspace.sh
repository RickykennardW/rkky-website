#!/usr/bin/env bash
set -Eeuo pipefail
umask 022
revision="${1:-}"
stage="${2:-}"
mode=normal
[[ "$revision" =~ ^[0-9a-f]{40}$ && "$stage" =~ ^/tmp/campusspace-deploy\.[A-Za-z0-9]{8}$ ]]
[[ "$(realpath -- "$stage")" == "$stage" && -s "$stage/assets.tar.gz" && "${3:-normal}" == normal ]]
project=$(realpath -- "$HOME/htdocs/rkky.my.id")
root="$HOME/campusspace-releases"
current="$root/current"
[[ -L "$current" && -r "$project/.env" && -d "$project/.git" ]]
previous=$(realpath -e -- "$current")
[[ "$previous" == "$project" || "$previous" == "$(realpath -- "$root")"/release.* ]]
cd "$project"
[[ "$(git symbolic-ref --short HEAD)" == main && -z "$(git ls-files -- .env)" ]]
case "$(git remote get-url origin)" in
    https://github.com/RickykennardW/rkky-website|https://github.com/RickykennardW/rkky-website.git|git@github.com:RickykennardW/rkky-website.git) ;;
    *) exit 1 ;;
esac
exec 9>"$root/deploy.lock"
flock -n 9
# CloudPanel must route /public through current before the first automated switch.
previous_sha=$(cat "$previous/storage/app/campusspace-release")
[[ "$previous_sha" =~ ^[0-9a-f]{40}$ ]]
previous_healthy() {
    curl -fsS --max-time 15 https://rkky.my.id/health/campusspace |
        php -r '$h=json_decode(stream_get_contents(STDIN),true); exit(($h["ready"]??false) && ($h["release"]??null)===$argv[1] ? 0 : 1);' "$previous_sha"
}
previous_healthy
check_tip() {
    GIT_TERMINAL_PROMPT=0 git -C "$project" fetch --no-tags origin refs/heads/main
    [[ "$(git -C "$project" rev-parse FETCH_HEAD)" == "$revision" ]]
}
check_tip
git merge-base --is-ancestor "$previous_sha" "$revision"
release=$(mktemp -d "$root/release.XXXXXXXX")
# Keep this directory traversable for the site PHP-FPM group and web server.
chmod 755 "$release"
switch_to() {
    ln -s -- "$1" "$release/.switch"
    mv -Tf -- "$release/.switch" "$current"
}
finish() {
    result=$?
    trap - EXIT
    if ((result != 0)) && [[ "$(readlink -- "$current")" == "$release" ]]; then
        switch_to "$previous"
        previous_healthy || printf 'Rollback switched back; previous health needs operator review.\n' >&2
    fi
    rm -rf -- "$stage"
    exit "$result"
}
trap finish EXIT
# Deploy the reviewed object into a fresh directory. Keep the previous tree intact.
git archive "$revision" | tar -x -C "$release"
cd "$release"
ln -s -- "$project/.env" .env
mkdir -p public/build
tar -xzf "$stage/assets.tar.gz" -C public/build --no-same-owner --no-same-permissions
[[ -s public/build/manifest.json ]]
for shared in storage/app/public storage/app/private storage/framework/sessions storage/framework/cache/data storage/logs; do
    [[ -d "$project/$shared" && -w "$project/$shared" ]]
    # Git archives can contain placeholder files; move only fresh release directories.
    if [[ -e "$shared" ]]; then mv -- "$shared" "$stage/placeholder-${shared//\//-}"; fi
    mkdir -p "$(dirname "$shared")"
    ln -s -- "$project/$shared" "$shared"
done
ln -s -- "$project/storage/app/public" public/storage
for path in storage/framework/views bootstrap/cache; do
    mkdir -p "$path"
    chgrp --reference="$project/$path" "$path"
    chmod 2770 "$path"
done
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
php artisan optimize --except=views --no-interaction
php artisan campusspace:check-production --mode=normal --schema --no-interaction
printf '%s\n' "$revision" > storage/app/campusspace-release
check_tip
switch_to "$release"
verify_https() {
    local path="$1" destination="$2" status result
    if status=$(curl --silent --show-error --max-time 20 --retry 1 --retry-max-time 25 \
        --proto '=https' --output "$destination" --write-out '%{http_code}' "https://rkky.my.id$path"); then
        case "$status" in
            200) return 0 ;;
            403) printf 'HTTPS returned 403 for %s. Check the CloudPanel public document root and permissions.\n' "$path" >&2 ;;
            404) printf 'HTTPS returned 404 for %s. Check the CloudPanel document root and Laravel route fallback.\n' "$path" >&2 ;;
            500|503) printf 'HTTPS returned %s for %s. Check the site PHP-FPM and Laravel logs.\n' "$status" "$path" >&2 ;;
            *) printf 'HTTPS returned %s for %s. Expected HTTP 200 from CampusSpace.\n' "$status" "$path" >&2 ;;
        esac
        return 1
    else
        result=$?
        if [[ "$result" -eq 60 ]]; then
            printf 'The public HTTPS certificate could not be verified. Check the certificate and chain in CloudPanel.\n' >&2
        fi
        return "$result"
    fi
}

printf 'CampusSpace %s is installed in the server checkout. Verifying the public domain.\n' "$revision"
verify_https /health/campusspace "$stage/health.json"
php -r '
$health = json_decode(stream_get_contents(STDIN), true);
exit(($health["app"] ?? null) === "CampusSpace" && ($health["ready"] ?? false) === true
    && ($health["release"] ?? null) === $argv[1] && ($health["mode"] ?? null) === $argv[2] ? 0 : 1);
' "$revision" "$mode" < "$stage/health.json" || {
    printf 'HTTPS health did not report the expected ready CampusSpace release.\n' >&2
    exit 1
}
verify_https / "$stage/home.html"
grep -Fq 'data-app="campusspace"' "$stage/home.html" || {
    printf 'HTTPS homepage is missing the CampusSpace layout marker.\n' >&2
    exit 1
}

printf 'CampusSpace %s is serving verified HTTPS content at rkky.my.id.\n' "$revision"
