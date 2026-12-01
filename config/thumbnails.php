<?php

return [
    'format' => 'webp',
    'quality' => 80,
    'placeholder' => null,
    'disk' => 'public',
    'directory' => 'thumbnails',
    'private_disk' => 'local',
    'private_directory' => 'thumbnails-private',
    'state_directory' => null,
    'public_source_disks' => [],
    'watermarks' => [],
    'http' => [
        'enabled' => false,
        'middleware' => ['web'],
        'public_paths' => [],
        'protected_paths' => [],
        'allowed' => ['w', 'h', 'fit', 'format'],
        'requests_per_minute' => 60,
        'max_variants' => 32,
        'max_side' => 2048,
        'max_output_pixels' => 4_000_000,
        'max_source_pixels' => 24_000_000,
        'max_source_bytes' => 32 * 1024 * 1024,
    ],
];
