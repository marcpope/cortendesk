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

        /*
         * Uploaded client installers (System -> Client Downloads).
         *
         * Private, and rooted OUTSIDE storage/ by default in Docker: the image
         * mounts nothing at /app/storage, so anything written there is lost the
         * next time the container is recreated. docker/entrypoint.sh points
         * this at /data/downloads, inside the volume that already holds the
         * database and the server key pair. Files are streamed by
         * ClientDownloadController, so no public symlink is involved.
         */
        'downloads' => [
            'driver' => 'local',
            'root' => env('CORTENDESK_DOWNLOADS_PATH', storage_path('app/downloads')),
            'throw' => false,
            'report' => false,
        ],

        /*
         * Livewire's temporary uploads: an installer waits here between the
         * upload and Save. By default the same folder as before
         * (storage/app/private/livewire-tmp). docker/entrypoint.sh points it
         * beside the downloads folder, so a multi-gigabyte upload uses the data
         * volume instead of the container's own layer and Save can move the
         * file into place instead of copying it (issue #192).
         */
        'incoming' => [
            'driver' => 'local',
            'root' => env('CORTENDESK_UPLOAD_TMP', storage_path('app/private')),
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
