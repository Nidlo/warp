<?php

declare(strict_types=1);

return [
    'public_key' => env('IMAGEKIT_PUBLIC_KEY', ''),
    'private_key' => env('IMAGEKIT_PRIVATE_KEY', ''),
    'url_endpoint' => env('IMAGEKIT_URL_ENDPOINT', 'https://ik.imagekit.io/snad'),
];
