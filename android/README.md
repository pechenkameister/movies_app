# Сборка APK

Из корня проекта запустите `./android/build-apk.sh`. Скрипт использует локальные JDK 17+, Android SDK Platform 37 и Build Tools 37.0.0. По умолчанию он ищет JDK в `android/.tooling/jdk`, SDK в `android/.tooling/sdk`. Сборка не требует Gradle или Android Studio и не скачивает инструменты.

Чтобы взять инструменты из другого каталога, укажите их перед командой.

```sh
JAVA_HOME=/path/to/jdk ANDROID_SDK_ROOT=/path/to/sdk BUILD_TOOLS_VERSION=37.0.0 ./android/build-apk.sh
```

Результат находится в `android/dist/giga-family-android.apk`. Скрипт проверяет подпись, выравнивание и параметры пакета `ru.pechenev.familymovies`. APK рассчитан на Android 9 и новее, compile SDK и target SDK — 37.

При первой сборке скрипт создаёт `android/.tooling/signing/family-movies.p12` и `android/.tooling/signing/password.txt`. Сохраните оба файла в защищённой резервной копии. Ключ требуется для установки следующих версий поверх уже установленного приложения. При выпуске обновления используйте прежний ключ и увеличьте `versionCode` в `app/src/main/AndroidManifest.xml`. Храните каталог `.tooling` вне Git.

## Первый запуск

Откройте APK на телефоне и подтвердите установку. Подключитесь к домашнему Wi‑Fi Netcraze и запустите «Фильмы семьи Печеневых». На Android 17 разрешите доступ к локальной сети. Введите пароль от семейной страницы. Приложение сохраняет её сеанс входа отдельно от браузера и iPhone.
