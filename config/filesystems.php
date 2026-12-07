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

    // v14.00: user-upload bytes are persisted by a nested Coolify bind mount.
    // Keep these paths explicit so health/readiness UI checks the bind mount itself,
    // not the parent app-storage named volume.
    'media_upload_host_path' => env('MEDIA_UPLOAD_HOST_PATH', '/srv/media/projects/karyalayportal/uploads'),
    'media_upload_container_path' => env('MEDIA_UPLOAD_CONTAINER_PATH', storage_path('app/media/uploads')),

    // Thumbnails are generated from a user's file and shown in place of it, so
    // they are user media too and belong on the same NAS-backed storage. They
    // used to sit inside the app-storage named volume, which the SMVS
    // deployment standard blocks for user-generated files.
    'media_thumbnail_host_path' => env('MEDIA_THUMBNAIL_HOST_PATH', '/srv/media/projects/karyalayportal/thumbnails'),
    'media_thumbnail_container_path' => env('MEDIA_THUMBNAIL_CONTAINER_PATH', storage_path('app/media/thumbnails')),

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

        'media' => [
            'driver' => 'local',
            'root' => storage_path('app/media'),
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
