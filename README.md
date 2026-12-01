# Laravel Package Starter

Шаблон Composer-пакета для PHP 8.3 и Laravel 13. Провайдер на Spatie Laravel Package Tools подхватывается через Laravel package discovery, подключает конфигурацию и позволяет опубликовать её в приложении. Workbench показывает значение из конфигурации на отдельной странице.

## Новый пакет из шаблона

Создайте отдельный репозиторий из полной копии исходников. Используйте `git clone` или **Use this template** на GitHub, если исходный репозиторий отмечен как шаблон. В корне новой копии выполните команду до установки зависимостей.

```bash
php configure.php acme/laravel-catalog 'Acme\Catalog' CatalogServiceProvider
```

Команда обновляет имя Composer-пакета, PHP namespace, имя провайдера и имя конфигурации в исходниках, тестах и Workbench. Ключ конфигурации включает vendor и пакет: для `acme/app.name` он равен `acme--app__name`. Проверьте изменения через `git status` и `git diff`, затем обновите описание в `composer.json`, демо и README под свою задачу. Если зависимости уже установлены, выполните `composer update --lock`, чтобы обновить lock-файл и автозагрузку.

Архив Composer предназначен для установки пакета в приложение. Полная копия исходников содержит команду `configure.php`, Workbench и тесты.

## Разработка

Выполняйте команды из корня пакета в окружении с PHP 8.3+ и Composer 2. При разработке в Docker установку и проверки запускайте внутри PHP-контейнера, в который смонтирован checkout.

```bash
composer install
composer test
composer lint
composer analyse
```

`composer format` применяет Laravel Pint. `composer lint` проверяет форматирование без правок. Pest запускает тесты в Testbench, Larastan анализирует код пакета и маршруты Workbench. GitHub Actions выполняет проверки на push и pull request.

## Workbench

```bash
composer workbench:build
composer workbench:serve
```

При сборке Workbench создаёт локальный ключ шифрования в игнорируемом `workbench/.env` и синхронизирует окружение Testbench. Повторная сборка сохраняет ключ. Откройте `http://localhost:8000`. В Docker запускайте `composer workbench:serve -- --host=0.0.0.0` и публикуйте порт контейнера через `127.0.0.1:8000:8000`. Страница показывает настройку `message` из [`config/apimediaru--laravel-package-starter.php`](config/apimediaru--laravel-package-starter.php). Для этого примера не нужны база данных и сборка фронтенда. Демонстрационные маршруты и шаблоны находятся в `workbench/`.

## Публикация и установка

После проверок создайте и отправьте тег релиза, например `v0.1.0`, и зарегистрируйте URL репозитория в Packagist. Composer определит версию по Git-тегу. Правила в `.gitattributes` исключают Workbench, тесты и конфигурацию инструментов разработки из архива релиза.

После публикации добавьте пакет в Laravel-приложение. Для пакета, созданного из этого шаблона, подставьте своё Composer-имя и класс провайдера.

```bash
composer require apimediaru/laravel-package-starter
php artisan vendor:publish --provider='ApiMedia\LaravelPackageStarter\LaravelPackageStarterServiceProvider'
```

Публикация конфигурации нужна для изменения значений в приложении. По умолчанию Laravel использует конфигурацию из пакета.

Лицензия [MIT](LICENSE).
