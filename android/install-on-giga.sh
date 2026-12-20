#!/bin/sh
set -eu
umask 077
mode=$1
release=$2
dest=/opt/share/www/rutorrent
backups=/opt/var/backups
app=/opt/etc/giga-android
service=/opt/etc/init.d/S99giga-android
php=/opt/bin/php-cli
lock=$backups/.giga-native.lock
base='giga-transmission.php giga-device-pairing.php giga-family-access.php giga-catalog.php'
files='giga-native.php giga-catalog.php giga-family-access.php giga-device-pairing.php giga-transmission.php'
fail() { echo "$*" >&2; exit 1; }
base_manifest() {
    echo '95293bee80184ddeb52eed37c579aa1a3e7d9ec99b5110b205c1631a52b801ec  giga-catalog.php'
    echo '6942ca34a26ad05fe4f5fe94e0a11992f818a369349a7fb4a00656026c760f9f  giga-transmission.php'
    echo 'dc3544328ed11d9e9c25a73710e4a4673817488720ac2ef4f4cb59eb3a1f221e  giga-device-pairing.php'
    echo '24d8dd4d062d4f6b84383f582b7a0987800b3b025037fea18747f474ce22ebdb  giga-family-access.php'
}
probe() {
    "$php" -d display_errors=0 -r '
        foreach ($argv[1] === "candidate" ? [false,true] : [false] as $native) {
            $c = curl_init($native ? "https://192.168.1.1:9443/giga-family.php?action=session" : "http://192.168.1.1:81/giga-family.php");
            curl_setopt_array($c, [CURLOPT_RETURNTRANSFER => true, CURLOPT_PROXY => "",
                CURLOPT_FOLLOWLOCATION => false, CURLOPT_CONNECTTIMEOUT => 3, CURLOPT_TIMEOUT => 8]);
            if ($native) curl_setopt_array($c, [CURLOPT_HTTPHEADER => ["X-Giga-Native: 3"],
                CURLOPT_CAINFO => "/opt/etc/giga-android/server.crt", CURLOPT_SSL_VERIFYHOST => 2, CURLOPT_SSL_VERIFYPEER => true]);
            $body = curl_exec($c);
            if (!is_string($body) || curl_getinfo($c, CURLINFO_HTTP_CODE) !== 200) {
                echo "Probe failed. HTTP ",curl_getinfo($c, CURLINFO_HTTP_CODE)," curl ",curl_errno($c),"\n"; exit(1);
            }
            $type = strtolower((string) curl_getinfo($c, CURLINFO_CONTENT_TYPE));
            if ($native) {
                $obj = json_decode($body, true);
                if (!str_starts_with($type, "application/json") || ($obj["status"] ?? "") !== "pair-required"
                    || !preg_match("/^[a-f0-9]{48}$/D", $obj["csrf"] ?? "")) exit(1);
            } elseif (!str_starts_with($type, "text/html") || !str_contains($body, "family-login")
                || !str_contains($body, "family-pair-request")) exit(1);
        }
    ' "$1"
}
verify_old() (
    cd "$1" || exit 1
    for name in $base; do [ -f "$name" ] && [ ! -L "$name" ] || exit 1; done
    base_manifest | sha256sum -c - >/dev/null
)
restore() (
    verify_old "$release/previous" || exit 1
    if [ -x "$service" ]; then "$service" stop || exit 1; fi
    for name in $base; do
        cp -p "$release/previous/$name" "$release/restore-$name" &&
            mv -f "$release/restore-$name" "$dest/$name" || exit 1
    done
    if [ -f "$dest/giga-native.php" ]; then mv "$dest/giga-native.php" "$release/withdrawn.php" || exit 1; fi
    if [ -e "$service" ]; then mv "$service" "$release/withdrawn-init" || exit 1; fi
    if [ -d "$app" ]; then
        if [ -f "$app/server.key" ]; then unlink "$app/server.key" || exit 1; fi
        mv "$app" "$release/withdrawn-service" || exit 1
    fi
    verify_old "$dest" && probe previous
)
dirty=0
finish() {
    result=$?
    trap - EXIT HUP INT TERM
    set +e
    if [ "$dirty" = 1 ]; then
        result=1
        echo "Switch failed. Restoring from $release." >&2
        if restore; then echo 'Previous state verified.' >&2; else echo "Check backup: $release" >&2; fi
    fi
    if [ "$mode" = install ] && [ -f "$PWD/server.key" ]; then unlink "$PWD/server.key"; fi
    rmdir "$lock"
    exit "$result"
}
[ "$(id -u)" = 0 ] && [ "$(uname -m)" = aarch64 ] && [ -x "$php" ] || fail 'Wrong target.'
[ -d "$dest" ] && [ -d "$backups" ] || fail 'Unexpected Giga layout.'
echo '40c317f225b1c7b3c4eb26076226496c0ee5e046bc8aa9dfd720b674365b176a  /opt/share/www/giga-family.php' | sha256sum -c - >/dev/null
mkdir "$lock" || fail 'Another deployment in progress.'
trap finish EXIT
trap 'exit 1' HUP INT TERM
"$php" -r '
    $release = $argv[1];
    if (!is_dir($release) || is_link($release) || fileowner($release) !== 0 ||
        (fileperms($release) & 0777) !== 0700 || stat($release)["dev"] !== stat($argv[2])["dev"]) exit(1);
' "$release" "$dest" || fail 'Unsafe backup path.'
if [ "$mode" = rollback ]; then
    (cd "$dest" && sha256sum -c "$release/installed" >/dev/null) || fail 'Live files changed. No rollback.'
    restore || fail 'Rollback failed.'
    echo 'Previous web version verified.'
    exit 0
fi
[ "$mode" = install ] && [ "$PWD" = "$release/candidate" ] || fail 'Wrong staging folder.'
verify_old "$dest" || fail 'Unexpected live controller. No switch.'
for target in "$dest/giga-native.php" "$service" "$app"; do
    [ ! -e "$target" ] && [ ! -L "$target" ] || fail 'Target already exists.'
done
if netstat -lnt | grep -q ':9443 '; then fail 'Port in use.'; fi
probe previous || fail 'Web baseline unavailable.'
mkdir "$release/previous"
for name in $base; do cp -p "$dest/$name" "$release/previous/"; done
verify_old "$release/previous"
for name in $files; do
    "$php" -l "$name" >/dev/null
    chown 0:0 "$name"
    chmod 644 "$name"
done
sha256sum $files > "$release/installed"
chown 0:0 gateway S99giga-android server.key server.crt
chmod 700 gateway S99giga-android
chmod 600 server.key server.crt
verify_old "$dest"
dirty=1
mkdir "$app"
mv gateway server.key server.crt "$app/"
mv S99giga-android "$service"
"$service" start || fail 'Gateway failed to start.'
for name in $files; do mv -f "$name" "$dest/$name"; done
(cd "$dest" && sha256sum -c "$release/installed" >/dev/null &&
    sha256sum "$app/gateway" "$service" "$app/server.crt" >> "$release/installed")
probe candidate || { sleep 3; probe candidate || fail 'Service health check failed.'; }
dirty=0
echo "Verified: candidate. Backup: $release"
