#!/bin/bash
set -euo pipefail
cd "$(dirname "$0")"
mkdir -p .build
./prepare.command
compile_swift() { swiftc -parse-as-library -swift-version 5 -module-cache-path "$PWD/.build/modules" "$@"; }
plutil -lint Info.plist Cinema/PrivacyInfo.xcprivacy Cinema.xcodeproj/project.pbxproj
compile_swift Local/RouterPolicy.swift Cinema/{GigaClient,Models,CinemaModel}.swift Tests/ModelCheck.swift -o .build/ModelCheck
.build/ModelCheck
if [[ "$*" == *--live* ]]; then
    compile_swift Local/RouterPolicy.swift Cinema/GigaClient.swift Tests/TransportCheck.swift -o .build/TransportCheck
    .build/TransportCheck Local/giga_router.der
fi
if [[ -x /Applications/Xcode.app/Contents/Developer/usr/bin/xcodebuild ]]; then
    export DEVELOPER_DIR=/Applications/Xcode.app/Contents/Developer
    # Simulator needs signed entitlements to use the app's Keychain. No Apple account is used.
    for target in 'iOS Simulator' 'iOS'; do
        signing=(CODE_SIGNING_ALLOWED=NO)
        if [[ "$target" == 'iOS Simulator' ]]; then
            signing=(CODE_SIGNING_ALLOWED=YES CODE_SIGN_IDENTITY=-)
        fi
        xcodebuild -quiet -project Cinema.xcodeproj -scheme Cinema -configuration Release \
          -destination "generic/platform=$target" -derivedDataPath "$PWD/.build/Derived" "${signing[@]}" build
    done
else
    echo 'Xcode отсутствует. Проверяю SwiftUI на SDK macOS 27. Сборка iOS пропущена.'
    compile_swift -target "$(uname -m)-apple-macosx27.0" Local/RouterPolicy.swift Cinema/*.swift -o .build/CinemaCheck
fi
