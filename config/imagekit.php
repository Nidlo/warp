<?php

declare(strict_types=1);

return [
    'public_key' => env('IMAGEKIT_PUBLIC_KEY', ''),
    'private_key' => env('IMAGEKIT_PRIVATE_KEY', ''),
    'url_endpoint' => env('IMAGEKIT_URL_ENDPOINT', 'https://ik.imagekit.io/snad'),

    /*
    |--------------------------------------------------------------------------
    | Folder prefix for new uploads
    |--------------------------------------------------------------------------
    |
    | Every uploaded asset lands at `/{folder_prefix}/{collection}/{file}` on
    | the ImageKit account. Scoping the prefix per environment isolates
    | destructive operations (bulk deletes, CDN-side cleanups) so a staging
    | sweep cannot reach production and a local rm cannot touch staging.
    |
    | Default: `nidlo/{APP_ENV}`. Production uploads land at
    | `nidlo/production`, staging at `nidlo/staging`, local at `nidlo/local`,
    | testing at `nidlo/testing`. Override per environment by setting
    | `IMAGEKIT_FOLDER_PREFIX` in `.env`.
    |
    | Pre-existing assets under the legacy `/stitchhub/...` prefix are not
    | affected. Their URLs remain valid because they are stored verbatim in
    | the database. Only NEW uploads route through the prefix below.
    */
    'folder_prefix' => env('IMAGEKIT_FOLDER_PREFIX', 'nidlo/'.env('APP_ENV', 'local')),
];
