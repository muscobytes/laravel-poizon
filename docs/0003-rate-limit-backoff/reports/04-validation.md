# Проверки локального кандидата задачи 04

Дата: 01.12.2026. Состояние: реализация подготовлена, задача активна, публикация не выполнена.

## Совместимость и решение пользователя

GitHub tags и Packagist перепроверены через сеть: актуальная опубликованная версия v0.1.3, source d7a48657cab274d54c78792aa88d7f57b16a596e. На момент проверки v0.2.0 отсутствует; пользователь выбрал этот minor вместо patch из-за явно согласованного сужения cache-контракта.

Локальный кандидат использует Redis Lua для атомарного максимума deadline/TTL (Redis 6.2+, без serializer/compression); database cache — короткий lock и транзакцию с проверкой owner/lease; array — последовательные операции одного процесса. Другие store завершают remember безопасным UnexpectedIntegrationException. Это сужает прежнее общее требование к cache с locks.

После обсуждения пользователь 01.12.2026 явно согласовал полный вариант задачи 04 и выпуск **v0.2.0** с Redis/database cache. Bank не изменяется. Предыдущее предложение не было принято без объяснения; после проверки фактической конфигурации потребителя решение согласовано. Поле version в composer.json не добавляется; тег v0.2.0 и актуальный main повторно проверены перед выпуском.

## Выполненные проверки

| PHP | Framework | Testbench | validate / lint / PHPUnit | Redis | Локальный install smoke |
| --- | --- | --- | --- | --- | --- |
| 8.2.36 | v12.74.0 | v10.12.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.4.28 | v12.74.0 | v10.12.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.3.37 | v13.44.1 | v11.3.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |
| 8.5.13 | v13.44.1 | v11.3.0 | пройдены; 184 теста / 1038 проверок | пройден | пройден |

PHPUnit 11.5.58. Финальная полная матрица выполнена после всех правок: composer validate --strict, composer update с соответствующим Testbench, composer lint, composer test -- --do-not-cache-result, Redis и install smoke — успешны во всех четырёх средах, exit code 0. Зависимости изолированы в /tmp/poizon-task04-runtime/phpXX, исходные vendor и composer.lock репозитория не изменялись. Первоначальный сетевой timeout Packagist устранён повторным запуском с COMPOSER_IPRESOLVE=4; проверки не подменялись offline-режимом. В PHP 8.2 исходный образ не имел расширения Redis; использован отдельный тестовый образ poizon-task04-php:8.2. Локальные smoke установили синтетическую версию архива 0.1.0; это ещё не доказательство публикации 0.2.0.

Redis 7.4.12 / PhpRedis 6.3.0 / serializer NONE. Отдельные контейнер Redis и Docker network poizon-task04-tests, без production env/mounts. tests/redis-backoff.php проверяет числовую строку Cache::get(), второй процесс, пять серий по восемь конкурентных writers 120/30 секунд, максимум и TTL, запоздавшего writer после истечения и замены lease, expiry, безопасную ошибку некорректного cache deadline. Проверены connection prefix task04-client: и cache prefix task04:<PHP-major><PHP-minor>:; параллельные конфигурации не разделяют тестовые ключи. Сценарий добавлен в SDK CI с отдельным Redis service.

Http::preventStrayRequests применяется TestCase. Добавлены проверки code=400010007 на 200 SKU, независимости от msg, ошибок других типов, fallback/Retry-After, общих global/fast gate, независимого app key, expiry, gate во время credentials и между сетевыми попытками, errors/read/put=false/lease/release=false, безопасного контекста и terminal log. OAuth после отправки остаётся uncertain; gate до отправки очищает pending. Реальные Poizon-запросы не выполнялись.

Относительные ссылки затронутых документов и git diff --check проверены. CI релизного SHA, опубликованный install smoke и Packagist source нового выпуска **не проверены**: нового выпуска ещё нет.

## Границы гарантии

У всех процессов должны совпадать backend/store/prefix и app_key; array cache не объединяет процессы. Ключ poizon-open-backoff:<sha256(app_key)> хранит абсолютный Unix deadline, TTL совпадает с оставшимся временем; database использует :mutex в cache_locks. Redis меняет максимум и EXAT одним Lua; DB проверяет owner/lease под row lock. Ошибки cache отображаются без стороннего previous. Отправленные запросы и промежуток между последним gate и фактической отправкой не отменяются.
