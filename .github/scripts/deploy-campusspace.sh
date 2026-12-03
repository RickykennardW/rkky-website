#!/usr/bin/env bash
set -Eeuo pipefail
umask 022
phase=arguments
diagnostic() { printf '[campusspace] %s\n' "$*" >&2; }
fail() { diagnostic "FAIL phase=$phase reason=$1"; exit 1; }
# Never print commands or environment values: they can include credentials.
trap 'code=$?; diagnostic "ERROR phase=$phase line=$LINENO exit=$code"' ERR
revision="${1:-}"
stage="${2:-}"
mode=normal
[[ "$revision" =~ ^[0-9a-f]{40}$ && "$stage" =~ ^/tmp/campusspace-deploy\.[A-Za-z0-9]{8}$ ]]
[[ "$(realpath -- "$stage")" == "$stage" && -s "$stage/assets.tar.gz" && "${3:-normal}" == normal ]]
phase=host-prerequisites
project=$(realpath -- "$HOME/htdocs/rkky.my.id")
root="$(dirname -- "$project")/.campusspace-releases"
current="$root/current"
[[ -L "$current" ]] || fail "current symlink missing; operator must prepare atomic release root and CloudPanel document root"
[[ -r "$project/.env" ]] || fail "production environment file is not readable"
[[ -d "$project/.git" ]] || fail "deployment checkout is not a Git directory"
[[ -w "$root" ]] || fail "release root is not writable"
diagnostic "PASS phase=$phase current symlink and environment prerequisites"

previous=$(realpath -e -- "$current")
# CloudPanel may enforce same-owner symlinks, including the first legacy baseline.
[[ "$(stat -c %u -- "$current")" == "$(stat -Lc %u -- "$current")" ]] || fail "current symlink and release owner differ; prepare a same-owner baseline before cutover"
[[ "$previous" == "$project" || "$previous" == "$(realpath -- "$root")"/release.* ]]
cd "$project"
[[ "$(git symbolic-ref --short HEAD)" == main && -z "$(git ls-files -- .env)" ]]
case "$(git remote get-url origin)" in
    https://github.com/RickykennardW/rkky-website|https://github.com/RickykennardW/rkky-website.git|git@github.com:RickykennardW/rkky-website.git) ;;
    *) exit 1 ;;
esac
exec 9>"$root/deploy.lock"
flock -n 9 || fail "another deployment holds the release lock"
# CloudPanel must route /public through current before the first automated switch.
previous_sha=$(cat "$previous/storage/app/campusspace-release")
[[ "$previous_sha" =~ ^[0-9a-f]{40}$ ]]
previous_healthy() {
    curl -fsS --max-time 15 https://rkky.my.id/health/campusspace |
        php -r '$h=json_decode(stream_get_contents(STDIN),true); exit(($h["ready"]??false) && ($h["release"]??null)===$argv[1] ? 0 : 1);' "$previous_sha"
}
phase=previous-health
previous_healthy
diagnostic "PASS phase=$phase"
check_tip() {
    GIT_TERMINAL_PROMPT=0 git -C "$project" fetch --no-tags origin refs/heads/main
    [[ "$(git -C "$project" rev-parse FETCH_HEAD)" == "$revision" ]]
}
phase=validate-revision
check_tip
git merge-base --is-ancestor "$previous_sha" "$revision"
phase=prepare-release
release=$(mktemp -d "$root/release.XXXXXXXX")
# Keep this directory traversable for the site PHP-FPM group and web server.
chmod 2750 "$release"
switch_to() {
    ln -s -- "$1" "$release/.switch"
    mv -Tf -- "$release/.switch" "$current"
}
finish() {
    result=$?
    trap - EXIT
    if ((result != 0)) && [[ "$(readlink -- "$current")" == "$release" ]]; then
        diagnostic "ROLLBACK phase=$phase restoring previous pointer"
        if ! switch_to "$previous"; then
            diagnostic "FAIL phase=rollback operator intervention required"
            exit "$result"
        fi
        previous_healthy || printf 'Rollback switched back; previous health needs operator review.\n' >&2
    fi
    rm -rf -- "$stage"
    exit "$result"
}
trap finish EXIT
trap 'exit 143' TERM
trap 'exit 130' INT
# Deploy the reviewed object into a fresh directory. Keep the previous tree intact.
git archive "$revision" | tar -x -C "$release"
cd "$release"
ln -s -- "$project/.env" .env
mkdir -p public/build
# Keep prior hashed assets usable for pages opened just before cutover.
[[ -d "$previous/public/build/assets" ]] || fail "previous asset baseline is unavailable"
mkdir -p public/build/assets
cp -a -- "$previous/public/build/assets/." public/build/assets/
tar -xzf "$stage/assets.tar.gz" -C public/build --no-same-owner --no-same-permissions
[[ -s public/build/manifest.json ]]
for shared in storage/app/public storage/app/private storage/framework/sessions storage/framework/cache/data storage/logs; do
    [[ -d "$project/$shared" && -w "$project/$shared" ]] || fail "shared directory missing or not writable: $shared"
    # Git archives can contain placeholder files; move only fresh release directories.
    if [[ -e "$shared" ]]; then mv -- "$shared" "$stage/placeholder-${shared//\//-}"; fi
    mkdir -p "$(dirname "$shared")"
    ln -s -- "$project/$shared" "$shared"
done
# PHP-FPM owns the existing lock tree. Share it across releases so session locks
# remain consistent; the deployment user only needs traversal, not lock writes.
[[ -d "$project/storage/framework/cache/locks" && -x "$project/storage/framework/cache/locks" ]] || fail "shared PHP-FPM cache lock directory is unavailable"
ln -s -- "$project/storage/framework/cache/locks" storage/framework/cache/locks
ln -s -- "$project/storage/app/public" public/storage
for path in storage/framework/views bootstrap/cache; do
    mkdir -p "$path"
    chgrp --reference="$project/$path" "$path"
    chmod 2770 "$path"
done
phase=install-dependencies
diagnostic "START phase=$phase"
composer install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
phase=cache-release
diagnostic "START phase=$phase"
php artisan optimize --except=views --no-interaction
phase=production-readiness
php artisan campusspace:check-production --mode=normal --schema --no-interaction --no-ansi
printf '%s\n' "$revision" > storage/app/campusspace-release
phase=revalidate-revision
check_tip
phase=cutover
switch_to "$release"
diagnostic "PASS phase=$phase"
phase=verify-release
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
        diagnostic "FAIL phase=$phase HTTPS status=$status path=$path"
        return 1
    else
        result=$?
        if [[ "$result" -eq 60 ]]; then
            printf 'The public HTTPS certificate could not be verified. Check the certificate and chain in CloudPanel.\n' >&2
        fi
        return "$result"
    fi
}

printf 'CampusSpace %s is prepared as an isolated release. Verifying the public domain.\n' "$revision"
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

phase=verify-assets
# A healthy PHP release does not prove that Nginx serves the matching Vite build.
# Check the rendered entry URLs and compare their HTTPS bytes with the CI artifact.
php -r '
$manifest = json_decode(file_get_contents("public/build/manifest.json"), true);
foreach (["resources/css/app.css", "resources/js/app.js"] as $entry) {
    $file = $manifest[$entry]["file"] ?? "";
    if (! preg_match("~^assets/[A-Za-z0-9_-]+\\.(css|js)$~D", $file) || ! is_file("public/build/".$file)) {
        exit(1);
    }
    echo $file, PHP_EOL;
}
' > "$stage/asset-paths" || fail "CI asset manifest has invalid or missing entry files"
while IFS= read -r asset; do
    grep -Fq "/build/$asset" "$stage/home.html" || fail "homepage does not reference the validated Vite entry"
    verify_https "/build/$asset" "$stage/asset-response" || fail "Vite entry is unavailable over HTTPS"
    expected=$(sha256sum "public/build/$asset")
    actual=$(sha256sum "$stage/asset-response")
    [[ "${expected%% *}" == "${actual%% *}" ]] || fail "HTTPS Vite entry differs from the validated CI artifact"
done < "$stage/asset-paths"
diagnostic "PASS phase=$phase CSS and JavaScript match the validated CI artifact"
diagnostic "DEPLOYED release=$revision mode=$mode"
printf 'CampusSpace %s is serving verified HTTPS content at rkky.my.id.\n' "$revision"
