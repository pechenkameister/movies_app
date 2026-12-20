#!/usr/bin/env bash
set -euo pipefail

die() {
    printf 'Android build: %s\n' "$*" >&2
    exit 1
}

android_dir=$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd -P)
tooling_dir="$android_dir/.tooling"
source_dir="$android_dir/app/src/main"
manifest="$source_dir/AndroidManifest.xml"
apk="$android_dir/dist/giga-family-android.apk"
app_id='ru.pechenev.familymovies'
min_api=28
target_api=37

export JAVA_HOME="${JAVA_HOME:-$tooling_dir/jdk}"
if [[ ! -x "$JAVA_HOME/bin/javac" && -x "$JAVA_HOME/Contents/Home/bin/javac" ]]; then
    JAVA_HOME="$JAVA_HOME/Contents/Home"
fi
sdk_dir="${ANDROID_SDK_ROOT:-$tooling_dir/sdk}"
build_tools_version="${BUILD_TOOLS_VERSION:-37.0.0}"
build_tools="$sdk_dir/build-tools/$build_tools_version"
android_jar="$sdk_dir/platforms/android-$target_api.0/android.jar"
if [[ ! -r "$android_jar" ]]; then
    android_jar="$sdk_dir/platforms/android-$target_api/android.jar"
fi

for tool in java javac jar keytool; do
    [[ -x "$JAVA_HOME/bin/$tool" ]] || die "Missing JDK tool $JAVA_HOME/bin/$tool. Set JAVA_HOME to a JDK directory."
done
for tool in aapt2 d8 zipalign apksigner; do
    [[ -x "$build_tools/$tool" ]] || die "Missing $build_tools/$tool. Check ANDROID_SDK_ROOT and BUILD_TOOLS_VERSION."
done
command -v zip >/dev/null || die 'The system zip utility is required.'
[[ -r "$android_jar" ]] || die "Install Android SDK Platform $target_api in $sdk_dir."
[[ -r "$manifest" && -d "$source_dir/java" && -d "$source_dir/res" ]] || die 'Missing app manifest, Java sources, or resources.'

mkdir -p "$tooling_dir" "$(dirname "$apk")"
build_dir=$(mktemp -d "$tooling_dir/build.XXXXXXXX")
signing_lock=''

cleanup() {
    if [[ -n "$signing_lock" ]]; then
        rmdir "$signing_lock" || true
    fi
    rm -rf -- "$build_dir"
}

trap cleanup EXIT
# Android rejects a lower versionCode over the native release. This optional
# build uses the previous UI with a higher update code and the same signer.
if [[ "${1:-}" == "--rollback" ]]; then
    apk="$android_dir/dist/giga-family-web-return.apk"
    [[ -s "$tooling_dir/signing/family-movies.p12" ]] || die 'Restore the original key first.'
    sed 's/android:versionCode="2"/android:versionCode="4"/;s/android:versionName="1.1"/android:versionName="2.0-web-return"/' \
        "$manifest" > "$build_dir/AndroidManifest.xml"
    manifest="$build_dir/AndroidManifest.xml"
fi
trap 'exit 130' INT
trap 'exit 143' TERM

mkdir "$build_dir/resources" "$build_dir/generated" "$build_dir/classes" "$build_dir/dex"
unsigned_apk="$build_dir/unsigned.apk"
aligned_apk="$build_dir/aligned.apk"
signed_apk="$build_dir/signed.apk"

"$build_tools/aapt2" compile --dir "$source_dir/res" -o "$build_dir/resources"
shopt -s nullglob
compiled_resources=("$build_dir/resources"/*.flat)
((${#compiled_resources[@]})) || die 'No resources were compiled.'
"$build_tools/aapt2" link -o "$unsigned_apk" -I "$android_jar" \
    --manifest "$manifest" --java "$build_dir/generated" "${compiled_resources[@]}"

find "$source_dir/java" "$build_dir/generated" -type f -name '*.java' -print0 > "$build_dir/java-sources"
sources=()
while IFS= read -r -d '' source; do
    sources+=("$source")
done < "$build_dir/java-sources"
((${#sources[@]})) || die 'No Java sources were found.'
"$JAVA_HOME/bin/javac" --release 8 -encoding UTF-8 -classpath "$android_jar" \
    -d "$build_dir/classes" "${sources[@]}"
"$JAVA_HOME/bin/jar" cf "$build_dir/classes.jar" -C "$build_dir/classes" .
"$build_tools/d8" --release --min-api "$min_api" --lib "$android_jar" \
    --output "$build_dir/dex" "$build_dir/classes.jar"
[[ -s "$build_dir/dex/classes.dex" ]] || die 'D8 did not produce classes.dex.'
(
    cd "$build_dir/dex"
    zip -q -0 "$unsigned_apk" classes*.dex
)
"$build_tools/zipalign" -P 16 -f 4 "$unsigned_apk" "$aligned_apk"

signing_dir="$tooling_dir/signing"
if [[ ! -e "$signing_dir" ]]; then
    lock_path="$tooling_dir/signing.lock"
    (umask 077; mkdir "$lock_path") || die "Cannot lock signing setup. Check that no other build is using $lock_path."
    signing_lock="$lock_path"
    if [[ ! -e "$signing_dir" ]]; then
        [[ ! -e "$apk" ]] || die "A previous APK exists. Restore its signing files in $signing_dir."
        staged_signing_dir="$build_dir/signing"
        (
            umask 077
            mkdir "$staged_signing_dir"
            password_file="$staged_signing_dir/password.txt"
            LC_ALL=C od -An -N32 -tx1 /dev/urandom | LC_ALL=C tr -d '[:space:]' > "$password_file"
            printf '\n' >> "$password_file"
            "$JAVA_HOME/bin/keytool" -genkeypair -noprompt -storetype PKCS12 \
                -keystore "$staged_signing_dir/family-movies.p12" -storepass:file "$password_file" \
                -keypass:file "$password_file" \
                -alias family-movies -keyalg RSA -keysize 3072 -validity 10000 \
                -dname 'CN=Family Movies Android'
        )
        mv "$staged_signing_dir" "$signing_dir"
    fi
    rmdir "$signing_lock"
    signing_lock=''
fi

keystore="$signing_dir/family-movies.p12"
password_file="$signing_dir/password.txt"
[[ -s "$keystore" && -s "$password_file" ]] || die "Restore both signing files in $signing_dir."
"$build_tools/apksigner" sign --ks "$keystore" --ks-key-alias family-movies \
    --ks-pass "file:$password_file" --out "$signed_apk" "$aligned_apk"
"$build_tools/apksigner" verify --verbose --print-certs "$signed_apk"
"$build_tools/zipalign" -c -P 16 4 "$signed_apk"
badging=$("$build_tools/aapt2" dump badging "$signed_apk")
printf '%s\n' "$badging"
[[ "$badging" == *"package: name='$app_id'"* ]] || die "Unexpected application ID, expected $app_id."
[[ ( "$badging" == *"minSdkVersion:'$min_api'"* || "$badging" == *"sdkVersion:'$min_api'"* ) &&
    "$badging" == *"targetSdkVersion:'$target_api'"* ]] || \
    die "Unexpected SDK metadata, expected min $min_api and target $target_api."

chmod 644 "$signed_apk"
mv -f "$signed_apk" "$apk"
printf '\nAPK: %s\n' "$apk"
