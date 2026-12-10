<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Default Filesystem Disk
    |--------------------------------------------------------------------------
    |
    | Here you may specify the default filesystem disk that should be used
    | by the framework. The "local" disk, as well as a variety of cloud
    | based disks are available to your application for file storage.
    |
    */

    'default' => env('FILESYSTEM_DISK', 'local'),

    /*
    |--------------------------------------------------------------------------
    | Filesystem Disks
    |--------------------------------------------------------------------------
    |
    | Below you may configure as many filesystem disks as necessary, and you
    | may even configure multiple disks for the same driver. Examples for
    | most supported storage drivers are configured here for reference.
    |
    | Supported drivers: "local", "ftp", "sftp", "s3"
    |
    */

    'disks' => [

        'local' => [
            'driver' => 'local',
            'root' => storage_path('app/private'),
            'serve' => true,
            'throw' => false,
            'report' => false,
        ],

        'public' => [
            'driver' => 'local',
            'root' => storage_path('app/public'),
            'url' => rtrim(env('APP_URL', 'http://localhost'), '/').'/storage',
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],

        's3' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('AWS_BUCKET'),
            'url' => env('AWS_URL'),
            'endpoint' => env('AWS_ENDPOINT'),
            'use_path_style_endpoint' => env('AWS_USE_PATH_STYLE_ENDPOINT', false),
            'throw' => false,
            'report' => false,
        ],

        /*
         * Customer-facing imagery: dish photos, storefront pictures, banners,
         * cuisine tiles. Readable without a signature, so a phone and a CDN
         * can cache it.
         *
         * Separate from the `s3` disk above on purpose, and not merely a
         * different prefix in the same bucket. The bucket above holds Aadhaar
         * and PAN scans, photographs of customers' front doors and their
         * profile photos; the only safe way to publish food photography is a
         * bucket that cannot contain any of those. See config/media.php.
         *
         * MEDIA_PUBLIC_BUCKET unset means this disk is not configured, and
         * ImageService falls back to the private disk for everything — which
         * is how this code ships before the bucket exists.
         */
        's3_public' => [
            'driver' => 's3',
            'key' => env('AWS_ACCESS_KEY_ID'),
            'secret' => env('AWS_SECRET_ACCESS_KEY'),
            'region' => env('AWS_DEFAULT_REGION'),
            'bucket' => env('MEDIA_PUBLIC_BUCKET'),

            /*
             * The CDN in front of the bucket. Set this to the CloudFront
             * domain and every URL the API returns changes with it, because
             * ImageService asks the disk for the URL rather than building one.
             *
             * Left unset, Flysystem falls back to the bucket's own S3 URL,
             * which still works and is still cacheable — just without edge
             * locations.
             */
            'url' => env('MEDIA_PUBLIC_URL'),
            'visibility' => 'public',
            'throw' => false,
            'report' => false,
        ],


    ],

    /*
    |--------------------------------------------------------------------------
    | Symbolic Links
    |--------------------------------------------------------------------------
    |
    | Here you may configure the symbolic links that will be created when the
    | `storage:link` Artisan command is executed. The array keys should be
    | the locations of the links and the values should be their targets.
    |
    */

    'links' => [
        public_path('storage') => storage_path('app/public'),
    ],

];
