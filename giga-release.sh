#!/bin/sh
set -eu

release_dir=$(CDPATH= cd -- "$(dirname -- "$0")" && pwd)
previous="$release_dir/previous"
candidate="$release_dir/candidate"
destination=/opt/share/www/rutorrent
php=/opt/bin/php-cli

validate() {
    (cd "$candidate" && sha256sum -c SHA256SUMS)
    "$php" -l "$candidate/giga-transmission.php"
    "$php" -l "$candidate/giga-catalog.php"
    "$php" -l "$candidate/giga-family-access.php"
    "$php" -l "$candidate/giga-device-pairing.php"
}

check_services() {
    "$php" -r '
        require $argv[1];
        try {
            $path = "/opt/etc/giga-catalog.json";
            $settings = is_file($path) ? json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : [];
            $token = trim((string) (getenv("GIGA_TMDB_BEARER_TOKEN") ?: ($settings["tmdb_token"] ?? "")));
            $jacred = trim((string) (getenv("GIGA_JACRED_API_KEY") ?: ($settings["jacred_key"] ?? "")));
            $catalog = catalogSearch("Big Buck Bunny", $token);
            foreach ($catalog as $item) {
                if ($item["type"] === "movie" && $item["original_title"] === "Big Buck Bunny") {
                    $releases = catalogReleases($item, $jacred);
                    if ($releases === []) {
                        throw new RuntimeException("JacRed не нашёл раздачи для проверочного фильма.");
                    }
                    fwrite(STDOUT, "TMDB и JacRed отвечают.\n");
                    exit;
                }
            }
            throw new RuntimeException("TMDB не нашла проверочный фильм.");
        } catch (RuntimeException | JsonException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            exit(1);
        }
    ' "$candidate/giga-catalog.php"
}

save_token() (
    if [ ! -t 0 ]; then
        echo 'Откройте сеанс SSH с терминалом (ssh -t).' >&2
        exit 1
    fi
    saved=$(stty -g)
    trap 'stty "$saved"; printf "\n" >&2' EXIT
    trap 'exit 130' INT
    trap 'exit 1' HUP TERM
    umask 077
    printf 'Вставьте API Read Access Token TMDB и нажмите Enter. Ввод скрыт.\n' >&2
    stty -echo
    "$php" -r '
        require $argv[1];
        $pending = false;
        $status = 0;
        try {
            $token = trim(fgets(STDIN, 2050) ?: "");
            $headers = catalogTmdbHeaders($token);
            catalogFetch(CATALOG_TMDB_API . "/configuration", [], $headers, "TMDB");
            $path = "/opt/etc/giga-catalog.json";
            $config = is_file($path) ? json_decode(file_get_contents($path), true, 16, JSON_THROW_ON_ERROR) : [];
            if (!is_array($config)) {
                throw new RuntimeException("Проверьте существующий файл настроек каталога.");
            }
            $config["tmdb_token"] = $token;
            $encoded = json_encode($config, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n";
            $pending = tempnam(dirname($path), ".giga-catalog-");
            if ($pending === false || !chmod($pending, 0600) ||
                file_put_contents($pending, $encoded, LOCK_EX) !== strlen($encoded) ||
                !rename($pending, $path)) {
                throw new RuntimeException("Не удалось сохранить токен на Giga.");
            }
            fwrite(STDOUT, "Токен проверен и сохранён.\n");
        } catch (RuntimeException | JsonException $error) {
            fwrite(STDERR, $error->getMessage() . "\n");
            $status = 1;
        } finally {
            if (is_string($pending) && is_file($pending)) {
                unlink($pending);
            }
        }
        exit($status);
    ' "$candidate/giga-catalog.php"
)

install_file() {
    from=$1
    name=$2
    pending=$(mktemp "$destination/.$name.XXXXXX")
    if cp -p "$from" "$pending" && chmod 644 "$pending" && mv -f "$pending" "$destination/$name"; then
        return
    fi
    rm -f "$pending"
    return 1
}

case "${1:-}" in
    validate)
        validate
        ;;
    check)
        validate
        check_services
        ;;
    save-token)
        save_token
        ;;
    pairing-requests)
        "$php" -r '
            require $argv[1];
            foreach (familyPairPending() as $pair) {
                echo $pair["code"], PHP_EOL;
            }
        ' "$destination/giga-device-pairing.php"
        ;;
    approve-device)
        "$php" -r '
            require $argv[1];
            if (!familyPairApprove($argv[2] ?? "")) {
                fwrite(STDERR, "Действующая заявка с таким кодом не найдена.\n");
                exit(1);
            }
            echo "Устройство подтверждено.\n";
        ' "$destination/giga-device-pairing.php" "${2:-}"
        ;;
    activate)
        validate
        check_services
        (cd "$previous" && sha256sum -c SHA256SUMS)
        if ! cmp -s "$previous/rutorrent/giga-transmission.php" "$destination/giga-transmission.php"; then
            echo 'Действующая версия изменилась после резервного копирования.' >&2
            exit 1
        fi
        install_file "$candidate/giga-catalog.php" giga-catalog.php
        install_file "$candidate/giga-family-access.php" giga-family-access.php
        install_file "$candidate/giga-device-pairing.php" giga-device-pairing.php
        install_file "$candidate/giga-tmdb-logo.svg" giga-tmdb-logo.svg
        install_file "$candidate/giga-transmission.php" giga-transmission.php
        echo 'Единый поиск включён.'
        ;;
    rollback)
        (cd "$previous" && sha256sum -c SHA256SUMS)
        for file in giga-transmission.php giga-catalog.php giga-family-access.php giga-device-pairing.php; do
            old="$previous/rutorrent/$file"
            [ -f "$old" ] || continue
            if ! cmp -s "$old" "$destination/$file" && ! cmp -s "$candidate/$file" "$destination/$file"; then
                echo "Текущий файл $file отличается от версий этого выпуска." >&2
                exit 1
            fi
            "$php" -l "$old"
        done
        for file in giga-transmission.php giga-catalog.php giga-family-access.php giga-device-pairing.php; do
            old="$previous/rutorrent/$file"
            if [ -f "$old" ] && ! cmp -s "$old" "$destination/$file"; then
                install_file "$old" "$file"
            fi
        done
        echo 'Предыдущая версия восстановлена.'
        ;;
    *)
        echo 'Использование: giga-release.sh validate|check|save-token|pairing-requests|approve-device КОД|activate|rollback' >&2
        exit 2
        ;;
esac
