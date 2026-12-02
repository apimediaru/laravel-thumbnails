@use('ApiMedia\Thumbnails\Enums\Position')
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Портретная обложка</title>
</head>
<body>
    <main>
        <h1>Портретная обложка</h1>
        <figure>
            <img src="{{ thumb($cover)->cover(200, 300, Position::Top, upscale: true) }}" width="200" height="300" alt="Горы и закат">
            <figcaption>Кадр 200 × 300 из горизонтального оригинала 400 × 150.</figcaption>
        </figure>
        <a href="/thumbnails?src=/storage/catalog/cover.png&amp;w=200">Миниатюра через HTTP</a>
        <a href="/">Статья без обложки</a>
    </main>
</body>
</html>
