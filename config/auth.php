<?php

use App\Models\Customer;
use App\Models\PlatformAdmin;

return [

    'defaults' => [
        'guard' => env('AUTH_GUARD', 'admin'),
        'passwords' => env('AUTH_PASSWORD_BROKER', 'customers'),
    ],

    /*
     * Dois "lados" logados de forma independente, ambos sobre a tabela customers:
     *  - admin:   painel do dono da rifa (/admin)
     *  - website: colaborador que compra números em /share/{codigo}
     * E a gestão da plataforma, sobre a tabela platform_admins (nunca aceita login de dono, e vice-versa):
     *  - platform: dono da plataforma e equipe (prefixo secreto rifa.platform_path)
     */
    'guards' => [
        'admin' => [
            'driver' => 'session',
            'provider' => 'customers',
        ],
        'website' => [
            'driver' => 'session',
            'provider' => 'customers',
        ],
        'platform' => [
            'driver' => 'session',
            'provider' => 'platform_admins',
        ],
    ],

    'providers' => [
        'customers' => [
            'driver' => 'eloquent',
            'model' => env('AUTH_MODEL', Customer::class),
        ],
        'platform_admins' => [
            'driver' => 'eloquent',
            'model' => PlatformAdmin::class,
        ],
    ],

    'passwords' => [
        'customers' => [
            'provider' => 'customers',
            'table' => env('AUTH_PASSWORD_RESET_TOKEN_TABLE', 'password_reset_tokens'),
            'expire' => 60,
            'throttle' => 60,
        ],
        'platform_admins' => [
            'provider' => 'platform_admins',
            'table' => 'platform_password_reset_tokens',
            // Convite e redefinição feitos por um Owner (tela Equipe): link de uso único válido por 24 h
            'expire' => 1440,
            'throttle' => 60,
        ],
    ],

    'password_timeout' => env('AUTH_PASSWORD_TIMEOUT', 10800),

];
