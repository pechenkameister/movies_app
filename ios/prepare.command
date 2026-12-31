#!/bin/bash
set -euo pipefail
umask 077
cd "$(dirname "$0")"
mkdir -p Local
pin=../android/.tooling/public-res/raw/giga_router.der
if [[ ! -s Local/giga_router.der ]]; then
    [[ -s "$pin" ]] || { echo "Поместите сверенный публичный сертификат Giga в Local/giga_router.der"; exit 1; }
    cp "$pin" Local/
fi
openssl x509 -in Local/giga_router.der -inform DER -checkend 0 -noout
# Strict TLS is the default. Never approve a new certificate automatically.
digest=nil
if [[ -f Local/approved-legacy.sha256 ]]; then
    approved=$(cat Local/approved-legacy.sha256)
    actual=$(shasum -a 256 Local/giga_router.der | cut -d ' ' -f1)
    [[ "$approved" =~ ^[0-9a-f]{64}$ && "$approved" == "$actual" ]] || {
        echo 'Сверенный отпечаток не совпадает с сертификатом. Подготовка остановлена.'
        exit 1
    }
    digest="\"$approved\""
fi
printf 'enum RouterPolicy { static let legacyDigest: String? = %s }\n' "$digest" > Local/RouterPolicy.swift.tmp
mv Local/RouterPolicy.swift.tmp Local/RouterPolicy.swift
if [[ ! -e Cinema.xcodeproj/project.pbxproj ]]; then
    xcodegen generate
fi
