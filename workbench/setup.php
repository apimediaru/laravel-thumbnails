<?php

use Dotenv\Dotenv;

require dirname(__DIR__).'/vendor/autoload.php';

$path = __DIR__.'/.env';
$env = fopen($path, 'c+');
if ($env === false || ! flock($env, LOCK_EX)) {
    throw new RuntimeException('Cannot open Workbench environment.');
}

try {
    $content = stream_get_contents($env);
    if ($content === false) {
        throw new RuntimeException('Cannot read Workbench environment.');
    }

    $append = '';
    if ($content === '') {
        $append = file_get_contents(__DIR__.'/.env.example');
        if ($append === false) {
            throw new RuntimeException('Cannot read Workbench environment template.');
        }
    }

    if ((Dotenv::parse($content.$append)['APP_KEY'] ?? '') === '') {
        $append .= "\nAPP_KEY=base64:".base64_encode(random_bytes(32))."\n";
    }

    if ($append !== '' && fwrite($env, $append) !== strlen($append)) {
        throw new RuntimeException('Cannot save Workbench environment.');
    }
} finally {
    fclose($env);
}
