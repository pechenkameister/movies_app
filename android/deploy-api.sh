#!/bin/bash
# Pinned Mac -> Giga. Existing web server and Transmission remain running.
set -euo pipefail
umask 077
usage() {
    echo "Usage: $0 install --known-hosts FILE [--socket SOCKET]" >&2
    echo "       $0 rollback /opt/var/backups/giga-native.XXXXXX --known-hosts FILE [--socket SOCKET]" >&2
    exit 2
}
mode=${1:-}
case "$mode" in
    install) release=-; shift ;;
    rollback)
        release=${2:-}
        [[ "$release" =~ ^/opt/var/backups/giga-native\.[a-zA-Z0-9]{6}$ ]] || usage
        shift 2 ;;
    *) usage ;;
esac
known= socket=
while (( $# )); do
    (( $# >= 2 )) || usage
    case "$1" in
        --known-hosts) known=$2 ;;
        --socket) socket=$2 ;;
        *) usage ;;
    esac
    shift 2
done
host=192.168.1.1
[[ -s "$known" && "$known" == /* && "$known" != *[[:space:]%]* ]] || usage
ssh-keygen -F "$host" -f "$known" >/dev/null || { echo 'No pinned Giga key.' >&2; exit 1; }
args=(-F /dev/null -T -o "UserKnownHostsFile=$known" -o GlobalKnownHostsFile=/dev/null
      -o StrictHostKeyChecking=yes -o UpdateHostKeys=no -o ConnectTimeout=8
      -o ForwardAgent=no -o ClearAllForwardings=yes)
if [[ -n "$socket" ]]; then
    [[ -S "$socket" && "$socket" == /* ]] || { echo 'SSH socket unavailable.' >&2; exit 1; }
    args+=(-S "$socket" -o BatchMode=yes)
    ssh "${args[@]}" -O check "root@$host"
fi

cd "$(dirname "$0")"
if [[ $mode == rollback ]]; then
    ssh "${args[@]}" "root@$host" "sh -s -- rollback $release" < install-on-giga.sh
    exit
fi
./provision-tls.sh
[[ -x .tooling/gateway-arm64 ]] || ./build-gateway.sh
stage=$(mktemp -d "$PWD/.tooling/install.XXXXXX")
trap 'for item in "$stage"/*; do if [[ -f $item ]]; then unlink "$item"; fi; done; rmdir "$stage"' EXIT
cp ../giga-{catalog,transmission,native,device-pairing,family-access}.php install-on-giga.sh S99giga-android "$stage/"
cp .tooling/gateway-arm64 "$stage/gateway"
cp .tooling/tls/server.{crt,key} "$stage/"
cd "$stage"
shasum -a 256 ./* > ../"$(basename "$stage")".manifest
mv ../"$(basename "$stage")".manifest SHA256SUMS
COPYFILE_DISABLE=1 tar --format ustar -cf - ./* | ssh "${args[@]}" "root@$host" '
    set -eu
    umask 077
    dir=$(mktemp -d /opt/var/backups/giga-native.XXXXXX)
    echo "Backup: $dir"
    mkdir "$dir/candidate"
    cd "$dir/candidate"
    trap "if [ -f server.key ]; then unlink server.key; fi" EXIT
    tar -xf -
    sha256sum -c SHA256SUMS >/dev/null
    sh install-on-giga.sh install "$dir"'
