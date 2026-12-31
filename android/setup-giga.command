#!/bin/bash
# Companion installer for this Mac only. The pinned router key is never bundled in the APK.
set -euo pipefail
umask 077
cd "$(dirname "$0")"
host=root@192.168.1.1
pins="$PWD/.tooling/giga-known-hosts"
[[ -s "$pins" ]] || { echo "Нет сохранённого ключа Giga. Требуется сверить ключ роутера."; exit 1; }
scratch=$(mktemp -d /tmp/giga-android.XXXXXX)
# OpenSSH interprets spaces in UserKnownHostsFile as a list of files.
cp "$pins" "$scratch/known_hosts"
options=(-F /dev/null -S "$scratch/ssh" -o "UserKnownHostsFile=$scratch/known_hosts" -o StrictHostKeyChecking=yes -o GlobalKnownHostsFile=/dev/null -o UpdateHostKeys=no -o ConnectTimeout=8)
end_session() {
    ssh "${options[@]}" -O exit "$host" >/dev/null 2>&1 || true
    unlink "$scratch/known_hosts"
    rmdir "$scratch" 2>/dev/null || true
}
trap end_session EXIT
echo 'Введите пароль SSH от Giga. Символы пароля не отображаются.'
ssh "${options[@]}" -fNM -o ControlPersist=15m "$host"
deploy=(--known-hosts "$scratch/known_hosts" --socket "$scratch/ssh")
last="$PWD/.tooling/native-release"
case "${1:-install}" in
    rollback)
        ./deploy-api.sh rollback "$(cat "$last")" "${deploy[@]}"
        exit ;;
    install)
        if ssh "${options[@]}" -o BatchMode=yes "$host" 'test -f /opt/share/www/rutorrent/giga-native.php'; then
            localHashes=$(cd .. && shasum -a 256 giga-catalog.php giga-native.php giga-transmission.php giga-device-pairing.php giga-family-access.php)
            remoteHashes=$(ssh "${options[@]}" -o BatchMode=yes "$host" 'cd /opt/share/www/rutorrent && sha256sum giga-catalog.php giga-native.php giga-transmission.php giga-device-pairing.php giga-family-access.php')
            [[ "$localHashes" == "$remoteHashes" ]] || { echo 'На Giga другая версия. Установка остановлена.'; exit 1; }
            echo 'Эта версия API уже установлена.'
        else
            ./deploy-api.sh install "${deploy[@]}" | tee "$scratch/result"
            sed -n 's/^Verified: candidate\. Backup: //p' "$scratch/result" > "$last"
            unlink "$scratch/result"
            echo 'Обновление на роутере установлено.'
        fi ;;
    list)
        ssh "${options[@]}" -o BatchMode=yes "$host" '/opt/bin/php-cli /opt/share/www/rutorrent/giga-family-access.php list'
        exit ;;
    revoke)
        [[ ${2:-} =~ ^[0-9a-f]{16}$ ]] || { echo 'Сначала выберите ID из списка устройств.'; exit 1; }
        ssh "${options[@]}" -o BatchMode=yes "$host" "/opt/bin/php-cli /opt/share/www/rutorrent/giga-family-access.php revoke $2"
        echo 'Доступ выбранного устройства отозван.'
        exit ;;
    pair) ;;
    *) echo 'Ожидается install, pair, list, revoke или rollback.'; exit 1 ;;
esac
echo 'Откройте «Кинотеатр Печеневых» на телефоне и нажмите «Подключить устройство».'
echo 'Вводите только код со своего телефона. Чтобы отложить привязку, нажмите Enter.'
read -rs -p 'Шесть цифр с телефона: ' code
echo
[[ -n "$code" ]] || exit 0
[[ "$code" =~ ^[0-9]{6}$ ]] || { echo 'Код должен содержать 6 цифр.'; exit 1; }
printf '%s\n' "$code" | ssh "${options[@]}" -o BatchMode=yes "$host" "/opt/bin/php-cli -r 'require \"/opt/share/www/rutorrent/giga-device-pairing.php\"; exit(familyPairApprove(trim(fgets(STDIN)), \"android\") ? 0 : 1);' " || {
    echo 'Код не найден или уже истёк. Запросите новый код на телефоне.'; exit 1; }
echo 'Телефон подтверждён. Нажмите «Проверить подключение» в приложении.'
