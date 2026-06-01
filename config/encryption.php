<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | KEK driver
    |--------------------------------------------------------------------------
    |
    | Selects how the encryption module sources the 32-byte Key Encryption
    | Key. Each driver implements App\Services\Security\KekProvider.
    |
    | - "app_key" (default): derives sha256(APP_KEY). Same behaviour Inc 1A
    |   shipped with. KEK rotation = APP_KEY rotation = the operator
    |   re-wraps every row in data_encryption_keys following the runbook
    |   in docs/security/encryption.md.
    |
    | - "kms" (future, Inc 1C): unwraps the KEK via AWS KMS / GCP KMS /
    |   HashiCorp Vault. The provider class would live in
    |   app/Services/Security and be added to the driver map below.
    |
    */

    'driver' => env('ENCRYPTION_KEK_DRIVER', 'app_key'),

    /*
    |--------------------------------------------------------------------------
    | Driver map
    |--------------------------------------------------------------------------
    |
    | Maps the `driver` value above to a concrete KekProvider class. The
    | service container resolves the class; constructor arguments come
    | from config or other bindings in AppServiceProvider.
    |
    */

    'drivers' => [
        'app_key' => App\Services\Security\AppKeyKekProvider::class,
        'file' => App\Services\Security\FileKekProvider::class,
    ],

    /*
    |--------------------------------------------------------------------------
    | File driver: path to the 32-byte raw KEK
    |--------------------------------------------------------------------------
    |
    | Only consulted when `driver` is `file`. The file must hold exactly
    | 32 raw bytes (head -c 32 /dev/urandom > /etc/nidlo/kek.bin).
    | Keep the file mode 0400 and the owner the same UID php-fpm runs
    | as so a foothold via another service can't read it.
    |
    */

    'kek_file_path' => env('ENCRYPTION_KEK_PATH', '/etc/nidlo/kek.bin'),
];
