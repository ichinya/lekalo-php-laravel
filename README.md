# lekalo-php-laravel

Framework-пакет Laravel для [Lekalo](https://github.com/ichinya/lekalo), подключаемый внутри процесса языкового адаптера [lekalo-php](https://github.com/ichinya/lekalo-php) через versioned provider API.

- Laravel-факты и сопоставления с семантической моделью: routes, controllers, Policies, FormRequest, storage mappings;
- интеграции Laramago и Laratesto (Mago + Laravel-пресеты, Testo + Laravel-окружение);
- библиотечный пакет с manifest и схемами — собственный демон не требуется.

Эталонное приложение использует Laravel Router и Query Builder с PostgreSQL. Его исходники и зависимости Composer поддерживаются здесь. [Laravel planner](examples/planner-laravel)

## Переносимые правила

Для исходников PHP используйте `lekalo-php` с поддержкой `php.static-router/v1`. Поле `compatibility.runtimes` намеренно опущено, чтобы тот же контракт работал с независимым источником фактов `http.routes/v1`. Этот случай проверяет `test-portable-laravel.php`.

В конфигурации компонента укажите `rules: [gh/ichinya/lekalo-php-laravel]`. Публичный пакет версии 0.3.0 поставляет `contracts/http.json`. Правило `health-route` требует маршрут `GET /health` и проверяет все записи списка. Каждая запись содержит HTTP-метод в верхнем регистре и путь от корня без пробельных символов. Другой runtime может применять те же правила, если он выдаёт факты `http.routes/v1` вида `{"routes":[{"method":"GET","path":"/health"}]}`. Новая версия пакета проверяется при явном обновлении пина через `lekalo runtime lock`.

Для PHP пакет описывает класс регистрации и методы в `bindings.php.static-router/v1`. Поддерживаются прямые вызовы с литеральным путём в `routes/web.php` или `web.php` относительно компонента. Группы, префиксы и динамические пути требуют более полного анализатора. Проверка сообщает о неполном анализе при встрече таких конструкций.

## Состав PHP-провайдера

| Путь | Содержимое |
| --- | --- |
| `src/laravel-provider.php` | Дескриптор провайдера `lekalo-php-laravel@0.1.0` на API `lekalo/provider/v0.1.0`: capability matrix по шести семействам (`migrations.emit`, `routes.emit`, `scenario.runners`, `scenario.emit`, `native.gates`, `lint.framework-semantics`) и хуки загрузки модулей. |
| `src/laravel-migrations.php` | Эмиттер миграций (issue #57): контракт `lekalo/laravel-migration-input/v0.4.0`, рендер Illuminate-классов, append-only ledger. |
| `src/laravel-lint.php` | Eloquent-факты lint (базовый класс модели). |
| `src/{scenario-emit,route-emit,native-policy,native-plan}.php` | Эмиттер Laratesto-тестов, Illuminate-роутер, Composer/artisan execution policy и планировщик native-гейтов. |
| `composer-gates-policy.json` | Composer execution policy (custody-байты подтверждений; verbatim встраивается в единый артефакт). |
| `tests/laravel.php` | Сюита пакета: 42 проверки — регистрация в `lekalo-php`, matrix, раннеры, lint-факты, полиси и юнит-ноги эмиттера миграций (перенесены из сюиты протокола монорепы). |
| `lekalo.php-build.json` | Манифест сборки PHP-провайдера: принадлежащие пакету модули, Composer policy и совместимый provider API. |

## Манифест и контракты Laravel

В подготовленной копии хоста с файлами из `host-test-paths.json` выполните
следующие команды. Для проверки схем нужны PHP 8.3+ и Composer. Версия
`opis/json-schema` закреплена в `tests/contracts/composer.lock` пакета
`lekalo-php`. Зависимости устанавливаются только для тестов.

```sh
php -n scripts/test-adapter-manifest-golden.php
composer install --working-dir=tests/external/lekalo-php/tests/contracts --no-plugins --no-scripts
php scripts/test-php-types-contracts.php
php scripts/test-php-operations-contracts.php
php scripts/test-laravel-migration-contracts.php
```

После пересборки адаптера команда `php -n scripts/regen-php-adapter-manifest.php`
обновляет `adapters/php-laravel/adapter.manifest.json` в копии хоста.
CI сверяет результат с опубликованным манифестом побайтно.

В этой же копии хоста проверьте генерацию PHP 8.3+ без установки
зависимостей приложения. Каждый сценарий создаёт отдельную папку для
входных данных и результата работы адаптера.

```sh
php -n scripts/test-php-laravel-scenario-bindings.php
php -n scripts/test-php-laravel-types.php
php -n scripts/test-php-laravel-type-roundtrip.php
php -n scripts/test-php-laravel-operations.php
php -n scripts/test-php-laravel-native-gates.php
```

Параметр `--regen-goldens` у `test-php-laravel-types.php` создаёт
отсутствующий файл эталонных хешей для разрешённой версии адаптера.
Существующий файл всегда проверяется и остаётся без изменений.

Проверка кодеков выполняет 30 примеров Planner и 16 граничных случаев.
Для обязательной проверки Mago задайте `LEKALO_MAGO` и добавьте к команде
параметр `--require-mago`. Без этого параметра отсутствие Mago отмечается
как пропуск. CI проверяет SHA-256 архива и бинарного файла Mago 1.0.0.

У сгенерированных файлов адаптера 0.9.0 нет нарушений strict-types.
Отдельный запуск analyze выдаёт 9 ошибок и 2 предупреждения. Они
зафиксированы в [эталоне Mago](host-tests/tests/fixtures/php-laravel/types/goldens/mago-1.0.0.product-0.9.0.json).
Проверка сравнивает хеш каждого затронутого файла, смещение, уровень
и код диагностики. Любое расхождение требует проверки. Отдельный файл
с нарушением strict-types должен вызвать именно эту диагностику.

Для проверки маршрутов и сценариев в Laravel установите зависимости тестового
приложения по его `composer.lock` в подготовленной копии хоста.

```sh
composer install --working-dir=tests/fixtures/php-laravel/planner --no-interaction --prefer-dist --no-plugins --no-scripts
php -n scripts/test-php-laravel-routes.php
php -n scripts/test-php-laravel-scenario-tests.php
```

Проверка маршрутов отправляет запросы через HTTP-ядро Laravel и сверяет
ответы и изменения в SQLite. Проверка сценариев запускает Testo в отдельных копиях приложения. Она сверяет
отчёты шести сценариев и отредактированного теста, версии инструментов
и хеш `composer.lock`. Отдельные прогоны проверяют потерю события и
ошибку при запуске приложения.

Из корня подготовленного хоста запустите проверку эталона Node.js и
сравнение с Laravel. Обе команды используют шесть сценариев хоста.
Адаптер, тестовый порт и код запуска Node.js берутся из закреплённой
версии `lekalo-typescript`. Сравнение дополнительно проверяет, что при
потере события обе реализации сообщают об ошибке на одном шаге.
Проверки меняют только временные копии порта.

```sh
node tests/external/lekalo-typescript/scripts/test-observed-baseline.mjs
php scripts/test-php-laravel-parity.php
```

Все девять этапов пилота Laravel и Vue можно пройти одной командой.
Сначала выполните шаги подготовки из [проверки совместимости](.github/workflows/host.yml).
Помимо PHP и Composer нужны Rust, Go и Node.js с доступными через `NODE_PATH`
Ajv 8.20.0, TypeScript 5.9.3, Vue и `@vue/compiler-sfc` 3.4.38, `vue-tsc` 3.1.8.

```sh
php scripts/test-pilot-laravel-vue.php
```

Сценарии Node.js запускает `lekalo-typescript`. PHP проверяет состав шагов
по исходным сценариям и сравнивает отчёты обоих раннеров. Параметр
`--emit-evidence FILE` сохраняет результат для сверки с эталоном.
Проверку интерфейса можно запустить отдельно командой
`node tests/external/lekalo-typescript/scripts/test-planner-ui.mjs`.

Для [эталонных HTTP-приложений](.github/workflows/reference-projects.yml)
используйте `php scripts/test-reference-projects.php`. В режиме `--static`
проверяются только исходники. Живой прогон требует расширений PHP
`curl` и `pdo_pgsql`, Node.js 24 и отдельной локальной базы
`lekalo_reference`. **Между сценариями очищаются планы и квитанции.**
Режим `--extraction` дополнительно проверяет пересылку запросов чтения
через роль PostgreSQL `reference_reader` и отказ в записи.

В пилоте Mago проверяется на сохранённых данных.
Если Mago доступен в `PATH` или задан через `LEKALO_MAGO`,
проверка настоящего инструмента добавляется сразу после проверки на
сохранённых данных. При первой ошибке пилот останавливается и выводит
отчёт JSON в stderr.

Проверить примеры документации можно из той же подготовленной копии хоста.

```sh
php -n scripts/test-docs-examples.php --static
php scripts/test-docs-examples.php --lane planner
```

Первая команда сверяет блоки команд, ссылки и рабочие каталоги с реестром
примеров. Для неё достаточно PHP и файлов хоста. Вторая запускает пилот
во временной копии с отдельным индексом Git. Она сверяет версии зависимостей,
порядок этапов и неизменность исходников. Без аргументов скрипт передаёт
переносимые примеры команде Rust `docs-maintenance examples --lane portable`.

Планирование нативных команд работает с отключёнными функциями запуска
процессов. Проверяются выбор команд, ссылки на пакеты и хеши планов.
Если CLI собран, `native run` дополнительно проверяет план и возвращает
ожидаемый отказ в исполнении. Проверка фактического запуска в изолированной
среде пока пропускается.

Для проверки миграций подготовьте CLI и SQL-провайдер в копии хоста.

```sh
lekalo-external-tool --build-services
cargo build -p lekalo-cli --locked
php -n scripts/test-php-laravel-migrations.php
```

Задайте `LEKALO_MIGRATIONS_PGHOST` для тестового PostgreSQL. При необходимости
укажите `LEKALO_MIGRATIONS_PGPORT`, `LEKALO_MIGRATIONS_PGUSER`,
`LEKALO_MIGRATIONS_PGPASSWORD` и `LEKALO_MIGRATIONS_PGDATABASE`.
Нужны `psql` и `pg_isready`. Проверка создаёт свои схемы и удаляет их
после запуска. Если заданный сервер недоступен, проверка завершается ошибкой.
Без настроенного сервера проверка запускает временный контейнер PostgreSQL 16
через Docker в режиме Linux-контейнеров. Если такой движок недоступен,
пропускается только этап исполнения SQL. Ошибка запуска контейнера на
Linux-движке завершает проверку с ошибкой.

С собранным CLI в `LEKALO_BIN` можно отдельно проверить адаптер и
переносимость правил. Второй сценарий сравнивает Laravel с независимым
поставщиком фактов о маршрутах из файлов `.zen`.

```sh
php -n scripts/test-php-laravel-adapter.php
php -n scripts/test-portable-laravel.php
```

## Проверка AI lint

В подготовленной копии хоста с собранным CLI и доступным PHP запустите
проверку коллектора Laravel. Для этой команды достаточно Rust и PHP.

```sh
cargo run --locked --manifest-path scripts/contracts/Cargo.toml --bin protocol-schema-tool -- ai-lint-adapter php-laravel php --check
```

Проверка сравнивает результаты прямого вызова и установленного адаптера,
проверяет регистрацию наблюдателя и повторяет сканирование с 32 и 33
позициями в исходнике. В обоих случаях должны сохраниться 16 записей.
Для осознанного обновления эталона используйте `--write-goldens` вместо
`--check` и проверьте изменения перед переносом в пакет.

## Проверки Planner, Worklog и Task Links

Из корня подготовленной Git-копии хоста с собранным CLI запустите проверки
моделей и сценариев. Для Worklog проверка нейтральности охватывает данные
проекта, схемы, семь диагностик Worklog, проверки на Rust и два теста на PHP.

```sh
cargo run --locked --manifest-path scripts/contracts/Cargo.toml --bin foundation-contract-gates -- planner-model-neutrality
cargo run --locked --manifest-path scripts/contracts/Cargo.toml --bin foundation-contract-gates -- worklog-changelog-neutrality
cargo run --locked --manifest-path scripts/contracts/Cargo.toml --bin foundation-contract-gates -- task-links-contracts --with-engine
php -n scripts/test-task-links-native.php
```

Флаг `--write` после `planner-model-neutrality` обновляет отчёт в копии
хоста после успешной проверки. Без отдельной базы PHP сообщает
`pending-provisioning`. Для проверки восстановления SQLite и реальных
воркеров Laravel на Linux установите зависимости Planner по файлу блокировки
и запустите PHP с расширением PDO SQLite.

```sh
composer install --no-interaction --prefer-dist --no-scripts --working-dir tests/fixtures/php-laravel/planner
LEKALO_TASKLINKS_NATIVE=1 LEKALO_TASKLINKS_NATIVE_DB="$(mktemp -d)/provisioned.sqlite" php scripts/test-task-links-native.php
```

### Worklog и Changelog

Для проверок нужны CLI, закреплённые сервисы OpenSpec и HLV, PHP с
расширением `mbstring` и тесты из `host-tests/tests/pilot/`. После подготовки хоста
выполните команды из [инструкции Worklog](https://github.com/ichinya/lekalo/blob/594e3c52f30eb5f531a6a85d8a166f4df8a76337/docs/worklog-changelog.md#reproduction).
Rust проверяет схемы и сверяет 17 сценариев с журналом PHP.
Параметр `--case` фильтрует отчёт после проверки полного набора сценариев.

В строгом режиме PHP должен подтвердить исполнение. Для Go проверяется
ожидаемый отказ с `--expect-denied`. В разрешительном режиме сведения
об отсутствии исполнения Go остаются в отчёте. Файл
`tests/pilot/worklog-changelog-printer.php` служит отрицательным примером
для проверки допуска. Тест запускает его отдельно во временной копии.

## Композиция с PHP runtime

```sh
php -n ../lekalo-php/build.php --rules . \
  --id lekalo-target-php-laravel --target php-laravel \
  --output /tmp/laravel-adapter.php
```

Сборщик принадлежит `lekalo-php`; этот пакет объявляет свои модули и ресурсы
в `lekalo.php-build.json` (`kind: rules`). Ядро Lekalo не перечисляет файлы
Laravel. Другой набор правил может использовать тот же provider API и свой
checkout. Пересекающиеся capability families двух providers отказывают;
автоматического приоритета по имени пакета нет.

## Запуск

Для матрицы нужны PHP CLI 8.0+, Docker и актуальный checkout `lekalo-php`
по соседству. Для другого расположения укажите `LEKALO_PHP_SRC` с путём к
его каталогу `src`. Общий запускатель находится в `lekalo-php/scripts/lib`.
В контейнер монтируются только два пакета, оба в режиме чтения.

```sh
php -n tests/laravel.php
php -n scripts/version-matrix.php
```

Матрица проверяет PHP 8.0–8.6. Если локально нет `php:8.6-cli`, выбирается
`php:8.6-rc`. Для явного выбора Docker задайте `LEKALO_DOCKER` с путём
к программе или значением `sudo docker`.

Общий план отделения — [ichinya/lekalo#241](https://github.com/ichinya/lekalo/issues/241); зависимость на совместимую версию lekalo-php — [ichinya/lekalo#239](https://github.com/ichinya/lekalo/issues/239).

В `compat/adapter.php` хранится совместимый артефакт для пользователей target-протокола. Команда сборки выше воспроизводит его байты.

На macOS старый хост копирует `php` во временный каталог перед запуском адаптера.
Для этого режима нужен переносимый PHP CLI в `PATH`. Сборка Homebrew с зависимостями
относительно `@loader_path` теряет доступ к ним при копировании. В CI на Apple
Silicon используется сборка `common` PHP 8.3.37 с проверкой SHA-256.
[Сборки StaticPHP](https://static-php.dev/en/guide/prebuilt-binaries.html)

Проверка входов `lekalo/operations` и `lekalo/routes` до генерации выполняется
[валидатором из lekalo-php](https://github.com/ichinya/lekalo-php/blob/main/services/lekalo-laravel-attachments.php).
Скопируйте `services/lekalo-laravel-attachments.php` из этого пакета в каталог
`tools/` проекта. Для обоих сервисов в `lekalo.yaml` укажите один файл.

```yaml
services:
  attachments/operations:
    command:
      - php
      - tools/lekalo-laravel-attachments.php
  attachments/routes:
    command:
      - php
      - tools/lekalo-laravel-attachments.php
```

Выполните `lekalo runtime lock` и `lekalo runtime check`. Процесс получает текст
входа, канонический IR, проверенные привязки ошибок, транспорт и дайджесты.
Коды диагностик сохранены. Тесты валидатора запускаются в `lekalo-php` командой
`php -n tests/services.php`.

## Legacy migration contract

The [Laravel migration input schema](contracts/laravel-migration-input.schema.v0.4.0.json)
defines the versioned document consumed by the Laravel migration emitter.
`lekalo storage laravel-plan` produces the document after validating and
gating the migration plan. The shared PHP types, operations, and routes
schemas are maintained in [lekalo-php](https://github.com/ichinya/lekalo-php/tree/main/contracts).
