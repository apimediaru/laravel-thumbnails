<?php

return [
    /*
    |--------------------------------------------------------------------------
    | Thumbnail defaults
    |--------------------------------------------------------------------------
    |
    | Output formats: webp, jpeg (or jpg), and png. Quality ranges from 0 to 100
    | for WebP and JPEG. When the image is unavailable, url() returns the
    | placeholder URL, or null if no placeholder is configured.
    */

    'format' => 'webp',
    'quality' => 80,
    'placeholder' => null,

    /*
    |--------------------------------------------------------------------------
    | Thumbnail storage
    |--------------------------------------------------------------------------
    |
    | disk and private_disk name disks defined in config/filesystems.php.
    | directory and private_directory are output paths relative to those disks.
    | Protected thumbnails require a separate disk outside the public web root.
    */

    'disk' => 'public',
    'directory' => 'thumbnails',
    'private_disk' => 'local',
    'private_directory' => 'thumbnails-private',

    // Locks and temporary files. Defaults to storage/app/.thumbnail-state.
    // See docs/storage.md in the package for shared storage and flock requirements.
    'state_directory' => null,

    // Remote disks whose originals may be published, e.g. ['s3-public'].
    // Only list disks where every image can have a public thumbnail URL.
    'public_source_disks' => [],

    // Named watermarks, e.g. ['logo' => resource_path('images/logo.png')].
    'watermarks' => [],

    /*
    |--------------------------------------------------------------------------
    | HTTP endpoint (GET /thumbnails)
    |--------------------------------------------------------------------------
    |
    | Enable the route and choose its Laravel middleware groups or classes.
    | The settings and limits below apply only to this endpoint.
    */

    'http' => [
        'enabled' => false,
        'middleware' => ['web'],

        // Map site URL prefixes to source disks, e.g. ['/storage' => 'public'].
        'public_paths' => [],
        // E.g. ['/attachments' => 'local']. These paths and Media ID requests
        // require the thumbnails.view ability on every request.
        'protected_paths' => [],

        // Recipe keys clients can supply. See docs/geometry.md for accepted values.
        'allowed' => ['w', 'h', 'fit', 'format'],

        'requests_per_minute' => 60, // Per user, or per IP for guests.
        'max_variants' => 32, // Variants the endpoint can create per original.
        'max_side' => 2048, // Maximum output width or height in pixels.
        'max_output_pixels' => 4_000_000, // Output width times height.
        'max_source_pixels' => 24_000_000, // Original width times height.
        'max_source_bytes' => 32 * 1024 * 1024, // Original file size in bytes (32 MiB).
    ],
];
