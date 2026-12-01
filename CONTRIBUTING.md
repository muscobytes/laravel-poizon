# Разработка

Требуются PHP 8.2+, Composer 2 и расширения для Testbench/PHPUnit, включая PDO SQLite, mbstring, DOM и XML. Поддерживаются Laravel 12 (PHP 8.2+) и Laravel 13 (PHP 8.3+).

```sh
composer install
composer validate --strict
composer lint
composer test
```

Для форматирования: `composer format`. Используйте PSR-4, стиль Laravel Pint и тесты `*Test.php` с методами `test_descriptive_behavior`. Добавляйте регрессионные проверки при изменении поведения; HTTP подменяйте через `Http::fake()`.

Pull request должен описывать изменение поведения и результаты проверок. Не включайте секреты, реальные OAuth-ответы и персональные данные. Коммиты оформляйте по Conventional Commits.

## Выпуск

1. Дождитесь успешных проверок, обновите changelog и создайте тег `vX.Y.Z`. Поле `version` в Composer не добавляйте. До 1.0 несовместимые изменения повышают minor-версию.
2. Отправьте ветку и тег в публичный `https://github.com/muscobytes/laravel-poizon`.
3. При первом выпуске зарегистрируйте HTTPS URL репозитория на Packagist под учётной записью с доступом к vendor `muscobytes`. Настройте GitHub webhook/интеграцию Packagist и убедитесь, что автообновление включено.
4. Проверьте наличие версии на Packagist и установку в чистых Laravel 12 и Laravel 13 приложениях: `composer require muscobytes/laravel-poizon:^0.2.0` без VCS-настроек. Проверьте `artisan list`, публикацию конфига, миграции и `config:cache`.

Сценарий `php tests/smoke.php` выполняется из корня пакета; он проверяет установку из локального Composer-архива в отдельное приложение без dev-зависимостей пакета. Нужны Composer в PATH и доступ к Packagist. Сценарий создаёт и удаляет только собственный временный каталог.

После публикации запустите `php tests/smoke.php 0.2.0`: этот режим выполняет настоящий `composer require muscobytes/laravel-poizon:^0.2.0` без пользовательского `repositories`, проверяет точную установленную версию и новые DTO. Локальный режим использует синтетическую версию архива `0.1.0` и не доказывает публикацию на Packagist.

Для выбора версии framework в тестах используйте `composer update --with orchestra/testbench:^10.0` (Laravel 12) или `composer update --with orchestra/testbench:^11.0` (Laravel 13), затем `composer test`.

Smoke-сценарий по умолчанию проверяет Laravel 12; `LARAVEL_VERSION=13 php tests/smoke.php` проверяет Laravel 13. После публикации выполните оба варианта: `php tests/smoke.php 0.2.0` и `LARAVEL_VERSION=13 php tests/smoke.php 0.2.0`.

Межпроцессный backoff проверяется отдельно: в изолированном Redis 6.2+ без production-данных выполните `REDIS_HOST=127.0.0.1 php tests/redis-backoff.php` с расширением PhpRedis (serializer/compression NONE). Сценарий использует только префикс `task04:` и фиктивный app key, создаёт дочерние PHP-процессы и очищает свои ключи. CI запускает его во всех четырёх конфигурациях с отдельным Redis service. Проверяются числовая строка из Cache, 40 конкурентных записей, максимум/TTL, запоздавший writer после смены lease, второй процесс и истечение.
