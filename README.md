# Laravel Thumbnails

Локальный Composer-пакет для Laravel 13 и PHP 8.3+. Первый срез поддерживает модели без обложки. Обработка непустого источника запланирована в следующих тикетах.

Laravel подключает провайдер автоматически. Опубликовать конфиг можно командой `php artisan vendor:publish --tag=thumbnails-config`.

```blade
@if ($url = thumb($article->cover?->path)->width(200)->url())
    <img src="{{ $url }}" alt="">
@endif

<img src="{{ thumb_url($article->cover?->path, 'w=200', placeholder: '/images/avatar.svg') }}" alt="">
```

Для DI используйте `ApiMedia\Thumbnails\Thumbnails` и метод `for()`. По умолчанию пустая обложка даёт URL `null`, пустую строку в Blade и `null` в `bytes()`. Настройка `thumbnails.placeholder` принимает URL или `null`. В провайдере приложения вызов `setDefaultPlaceholder()` заменяет это значение, в том числе замыканием без аргументов. Локальный `placeholder()` создаёт независимую ветку. Явный `null` отключает заглушку. Регистрируйте правило в `boot()` провайдера. Для Octane получайте текущий запрос, сайт и локаль внутри замыкания при каждом вызове. Замыкание вычисляется при получении URL и строковом выводе.

В PHP-контейнере включите расширения `exif` и `mbstring`, необходимые Spatie Image. Выполните `composer install`, затем `composer test`, `composer lint` и `composer analyse`. Для демонстрации выполните `composer workbench:build` и `composer workbench:serve`, затем откройте корневую страницу Workbench.

Лицензия [MIT](LICENSE).
