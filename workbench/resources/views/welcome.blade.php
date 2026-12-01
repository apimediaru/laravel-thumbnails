@use('ApiMedia\LaravelPackageStarter\LaravelPackageStarterServiceProvider')
<!doctype html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Workbench</title>
</head>
<body>
    <main>
        <h1>Workbench</h1>
        <p>{{ config(LaravelPackageStarterServiceProvider::NAME.'.message') }}</p>
    </main>
</body>
</html>
