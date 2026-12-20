#!/bin/bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
export PATH="/opt/homebrew/bin:$PATH"
dir=.tooling/tls
mkdir -p "$dir" .tooling/public-res/raw
chmod 700 "$dir"
key=$dir/server.key
crt=$dir/server.crt
if [[ ${1:-} == create && ! -e $key && ! -e $crt ]]; then
    openssl req -x509 -newkey ec -pkeyopt ec_paramgen_curve:prime256v1 -nodes -sha256 -days 1825 \
        -subj '/CN=Family Cinema Giga' -addext 'subjectAltName=IP:192.168.1.1' \
        -addext 'basicConstraints=critical,CA:FALSE' -addext 'keyUsage=critical,digitalSignature' \
        -addext 'extendedKeyUsage=serverAuth' -keyout "$key" -out "$crt"
fi
[[ -s $key && -s $crt && ! -L $key && ! -L $crt ]] || { echo "Missing Giga TLS identity. Restore it before rebuilding." >&2; exit 1; }
chmod 600 "$key"
openssl x509 -in "$crt" -checkend 86400 -noout >/dev/null
openssl verify -trusted "$crt" -verify_ip 192.168.1.1 -purpose sslserver "$crt"
cmp <(openssl pkey -in "$key" -pubout) <(openssl x509 -in "$crt" -pubkey -noout)
openssl x509 -in "$crt" -outform DER -out .tooling/public-res/raw/giga_router.der
