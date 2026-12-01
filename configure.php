<?php

$fail = static function (string $message): never {
    fwrite(STDERR, $message.PHP_EOL);
    exit(1);
};

if ($argc !== 4) {
    $fail("Использование: php configure.php vendor/package 'Vendor\\Package' PackageServiceProvider");
}

[, $name, $namespace, $provider] = $argv;

if (preg_match('~^[a-z0-9]+(?:[_.-][a-z0-9]+)*/[a-z0-9]+(?:(?:[_.]|-{1,2})[a-z0-9]+)*$~D', $name) !== 1) {
    $fail('Укажите Composer-имя в формате vendor/package.');
}

if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*(?:\\\\[A-Za-z_][A-Za-z0-9_]*)*$/D', $namespace) !== 1
    || preg_match('/^(?:[A-Za-z_][A-Za-z0-9_]*)?ServiceProvider$/D', $provider) !== 1) {
    $fail('Укажите PHP namespace и имя класса, оканчивающееся на ServiceProvider.');
}

try {
    token_get_all("<?php namespace $namespace; final class $provider {}", TOKEN_PARSE);
} catch (ParseError) {
    $fail('Укажите синтаксически допустимые PHP namespace и класс провайдера.');
}

// Composer names allow neither a double hyphen in the vendor nor a double underscore.
$configKey = strtr($name, ['/' => '--', '.' => '__']);

$files = [
    'composer.json' => 'composer.json',
    'README.md' => 'README.md',
    '.github/tests/release.sh' => '.github/tests/release.sh',
    'src/LaravelPackageStarterServiceProvider.php' => "src/$provider.php",
    'config/apimediaru--laravel-package-starter.php' => "config/$configKey.php",
    'testbench.yaml' => 'testbench.yaml',
    'tests/Pest.php' => 'tests/Pest.php',
    'tests/TestCase.php' => 'tests/TestCase.php',
    'tests/Feature/WorkbenchTest.php' => 'tests/Feature/WorkbenchTest.php',
    'workbench/resources/views/welcome.blade.php' => 'workbench/resources/views/welcome.blade.php',
];

$namespaceInJson = str_replace('\\', '\\\\', $namespace);
$replacements = [
    'apimediaru/laravel-package-starter' => $name,
    'ApiMedia\\\\LaravelPackageStarter' => $namespaceInJson,
    'ApiMedia\\LaravelPackageStarter' => $namespace,
    'LaravelPackageStarterServiceProvider' => $provider,
    'apimediaru--laravel-package-starter' => $configKey,
    '# Laravel Package Starter' => "# $name",
];

chdir(__DIR__);
$originals = [];
foreach ($files as $source => $destination) {
    if (! is_file($source) || is_link($source) || ! is_readable($source) || ! is_writable($source)) {
        $fail("Недоступен исходный файл $source. Запустите команду в полной копии исходного шаблона.");
    }

    if ($source !== $destination && (file_exists($destination) || is_link($destination))) {
        $fail("Файл $destination уже существует.");
    }

    $original = file_get_contents($source);
    if ($original === false) {
        $fail("Не удалось прочитать $source.");
    }

    $originals[$source] = $original;
}

$composer = json_decode($originals['composer.json'], true);
if (($composer['name'] ?? null) !== 'apimediaru/laravel-package-starter') {
    $fail('Эту команду можно выполнить только для исходного шаблона.');
}

if ($name === $composer['name']) {
    $fail('Укажите новое Composer-имя пакета.');
}

$written = [];
try {
    foreach ($files as $source => $destination) {
        $content = strtr($originals[$source], $replacements);
        $written[$source] = $destination;
        if (file_put_contents($destination, $content, LOCK_EX) !== strlen($content)) {
            throw new RuntimeException("Не удалось записать $destination.");
        }
    }

    foreach ($written as $source => $destination) {
        if ($source !== $destination && ! unlink($source)) {
            throw new RuntimeException("Не удалось убрать прежний файл $source.");
        }
    }
} catch (RuntimeException $exception) {
    foreach ($written as $source => $destination) {
        file_put_contents($source, $originals[$source], LOCK_EX);
        if ($source !== $destination && is_file($destination)) {
            unlink($destination);
        }
    }

    $fail($exception->getMessage());
}

fwrite(STDOUT, "Пакет настроен: $name. Проверьте git diff и запустите composer install.".PHP_EOL);
