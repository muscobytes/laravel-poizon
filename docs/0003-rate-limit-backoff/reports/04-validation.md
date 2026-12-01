# Проверки и выпуск задачи 04

Дата: 01.12.2026. Состояние: выполнена; v0.2.0 опубликована, CI и установка подтверждены.

## Совместимость и решение пользователя

Перед выпуском GitHub tags и Packagist перепроверены через сеть: на тот момент опубликована v0.1.3, source d7a48657cab274d54c78792aa88d7f57b16a596e. До публикации v0.2.0 отсутствовал; пользователь выбрал этот minor вместо patch из-за явно согласованного сужения cache-контракта.

Выпуск использует Redis Lua для атомарного максимума deadline/TTL (Redis 6.2+, без serializer/compression); database cache — короткий lock и транзакцию с проверкой owner/lease; array — последовательные операции одного процесса. Другие store завершают remember безопасным UnexpectedIntegrationException. Это сужает прежнее общее требование к cache с locks.

После обсуждения пользователь 01.12.2026 явно согласовал полный вариант задачи 04 и выпуск **v0.2.0** с Redis/database cache. Bank не изменяется. Предыдущее предложение не было принято без объяснения; после проверки фактической конфигурации потребителя решение согласовано. Поле version в composer.json не добавляется; тег v0.2.0 и актуальный main повторно проверены перед выпуском.

## Выполненные проверки

| PHP | Framework | Testbench | validate / lint / PHPUnit | Redis | Локальный install smoke |
| --- | --- | --- | --- | --- | --- |
| 8.2.36 | v12.74.0 | v10.12.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.4.28 | v12.74.0 | v10.12.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.3.37 | v13.44.1 | v11.3.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.5.13 | v13.44.1 | v11.3.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |

PHPUnit 11.5.58. Финальная полная матрица выполнена после всех правок: composer validate --strict, composer update с соответствующим Testbench, composer lint, composer test -- --do-not-cache-result, Redis и install smoke — успешны во всех четырёх средах, exit code 0. Зависимости изолированы в /tmp/poizon-task04-runtime/phpXX, исходные vendor и composer.lock репозитория не изменялись. Первоначальный сетевой timeout Packagist устранён повторным запуском с COMPOSER_IPRESOLVE=4; проверки не подменялись offline-режимом. В PHP 8.2 исходный образ не имел расширения Redis; использован отдельный тестовый образ poizon-task04-php:8.2. Локальные smoke установили синтетическую версию архива 0.1.0; это не служит доказательством публикации 0.2.0; опубликованный режим проверен отдельно ниже.

Redis 7.4.12 / PhpRedis 6.3.0 / serializer NONE. Отдельные контейнер Redis и Docker network poizon-task04-tests, без production env/mounts. tests/redis-backoff.php проверяет числовую строку Cache::get(), второй процесс, пять серий по восемь конкурентных writers 120/30 секунд, максимум и TTL, запоздавшего writer после истечения и замены lease, expiry, безопасную ошибку некорректного cache deadline. Проверены connection prefix task04-client: и cache prefix task04:<PHP-major><PHP-minor>:; параллельные конфигурации не разделяют тестовые ключи. Сценарий добавлен в SDK CI с отдельным Redis service.

Http::preventStrayRequests применяется TestCase. Добавлены проверки code=400010007 на 200 SKU, независимости от msg, ошибок других типов, fallback/Retry-After, общих global/fast gate, независимого app key, expiry, gate во время credentials и между сетевыми попытками, errors/read/put=false/lease/release=false, безопасного контекста и terminal log. OAuth после отправки остаётся uncertain; gate до отправки очищает pending. Реальные Poizon-запросы не выполнялись.

Относительные ссылки всех docs и git diff --check проверены. CI релизного SHA и тега, Packagist source и опубликованный install smoke подтверждены ниже.

## Границы гарантии

У всех процессов должны совпадать backend/store/prefix и app_key; array cache не объединяет процессы. Ключ poizon-open-backoff:<sha256(app_key)> хранит абсолютный Unix deadline, TTL совпадает с оставшимся временем; database использует :mutex в cache_locks. Redis меняет максимум и EXAT одним Lua; DB проверяет owner/lease под row lock. Ошибки cache отображаются без стороннего previous. Отправленные запросы и промежуток между последним gate и фактической отправкой не отменяются.

## Публикация 0.2.0

- Релизный коммит: `438d895cd99064d79cedcd69484c6f3e2b817334`; [исходники v0.2.0](https://github.com/muscobytes/laravel-poizon/tree/v0.2.0), annotated tag object `9ff1a39a137b597ca86e54d71bb7ae7ab4eec193`. Main и новый тег отправлены без force; прежние теги не изменялись. Поле version в composer.json отсутствует.
- [CI main](https://github.com/muscobytes/laravel-poizon/actions/runs/46635583018) и [CI тега](https://github.com/muscobytes/laravel-poizon/actions/runs/46635934642) завершились success на точном релизном SHA. Все четыре jobs PHP 8.2/8.4 + Laravel 12 и PHP 8.3/8.5 + Laravel 13 — completed/success, включая Redis и локальный install smoke.
- [Packagist v0.2.0](https://packagist.org/packages/muscobytes/laravel-poizon#v0.2.0): metadata repo.packagist.org/p2 подтверждает source reference `438d895cd99064d79cedcd69484c6f3e2b817334`.
- В двух новых контейнерах с пустым COMPOSER_HOME выполнен опубликованный режим `LARAVEL_VERSION=12 php tests/smoke.php 0.2.0` (PHP 8.2.36) и `LARAVEL_VERSION=13 php tests/smoke.php 0.2.0` (PHP 8.3.37). Установлены Laravel **12.74.0** и **13.44.1**; оба вывели **Installed package version: v0.2.0**, **Package installation smoke passed**, exit code 0. Composer выполнял настоящий require из Packagist без VCS/custom repositories. Проверены auto-discovery, artisan, публикация config, миграции и config:cache.
- Из-за нестабильного локального маршрута к CDN при опубликованных smoke использован официальный IPv4 repo.packagist.org из ответа Cloudflare DNS в одноразовых Docker --add-host. Домен, Packagist metadata, TLS-проверка и источник пакета сохранены; системные DNS/hosts и репозитории Composer не менялись.
- Bank, его composer.json/composer.lock, production, очереди и deploy не изменялись; реальных Poizon-запросов не было. Для последующего отдельного обновления потребителя constraint ^0.1.1 не допускает 0.2.0: потребуется явно выбрать ^0.2.0. В этом выпуске проактивные квоты 05/06 не реализованы; задача 07 остаётся будущим выпуском квот поверх 0.2.0.
