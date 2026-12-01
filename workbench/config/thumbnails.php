<?php

if (env('APP_ENV') === 'testing') {
    return [];
}

return [
    'http' => [
        'enabled' => true,
        'public_paths' => ['/storage' => 'public'],
    ],
];
