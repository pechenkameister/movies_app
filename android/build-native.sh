#!/usr/bin/env bash
set -euo pipefail
cd "$(dirname "$0")"
./provision-tls.sh
export JAVA_HOME="${JAVA_HOME:-$PWD/.tooling/jdk}"
sdk="${ANDROID_HOME:-$PWD/.tooling/sdk}"
# This AGP version cannot scan decimal platform names (android-37.0).
# Present only the compile platform to Gradle without modifying the shared SDK.
export ANDROID_HOME="$PWD/.tooling/compile-sdk"
mkdir -p "$ANDROID_HOME/platforms" "$ANDROID_HOME/build-tools"
for item in platforms/android-35 build-tools/35.0.0 platform-tools; do
    [[ -d "$sdk/$item" ]] || { echo "Missing SDK component $item" >&2; exit 1; }
    ln -sfn "$sdk/$item" "$ANDROID_HOME/$item"
done
export GRADLE_USER_HOME="${GRADLE_USER_HOME:-$PWD/.tooling/gradle-home}"
export ANDROID_USER_HOME="$PWD/.tooling/android-home"
gradle="${GRADLE_BIN:-$PWD/.tooling/gradle-8.11.1/bin/gradle}"
if [[ ! -x "$gradle" ]]; then gradle=gradle; fi
if [[ $# -gt 0 ]]; then exec "$gradle" "$@"; fi
"$gradle" :native:testDebugUnitTest :native:assembleRelease
tools="$sdk/build-tools/37.0.0"
key=.tooling/signing
apk=native/build/outputs/apk/release/native-release-unsigned.apk
mkdir -p dist
out=dist/giga-family-2.1.apk
candidate=.tooling/native-signed.apk
"$tools/apksigner" sign --ks "$key/family-movies.p12" --ks-key-alias family-movies \
    --ks-pass "file:$key/password.txt" --v4-signing-enabled false --out "$candidate" "$apk"
signer() {
    "$tools/apksigner" verify --print-certs "$1" | sed -nE 's/^(V[0-9.]+ Signer:|Signer #1) certificate SHA-256 digest: ([0-9a-f]{64})$/\2/p' | sort -u
}
"$tools/apksigner" verify --verbose "$candidate"
"$tools/zipalign" -c -P 16 4 "$candidate"
if [[ -f dist/giga-family-1.1-web.apk ]]; then
    old=$(signer dist/giga-family-1.1-web.apk)
    [[ -n "$old" && "$old" == "$(signer "$candidate")" ]] || { echo "Signing certificate mismatch"; exit 1; }
fi
meta=$("$tools/aapt" dump badging "$candidate")
[[ "$meta" == *"name='ru.pechenev.familymovies' versionCode='5' versionName='2.1'"* && "$meta" == *"targetSdkVersion:'37'"* ]]
python3 verify-apk.py "$candidate" "$tools"
mv "$candidate" "$out"
shasum -a 256 "$out"
