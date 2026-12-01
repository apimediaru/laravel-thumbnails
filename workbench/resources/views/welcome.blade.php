<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Workbench</title>
</head>
<body>
    <main>
        <h1>{{ $article->title }}</h1>
        @php($cover = thumb($article->cover?->path)->width(200))
        @if ($url = $cover->url())
            <img src="{{ $url }}" alt="">
        @endif
        <a href="/portrait">Пример портретной обложки</a>
    </main>
</body>
</html>
