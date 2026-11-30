<?php

/*
| Stateless API: no session guard and no Laravel user provider. The HRMS uses its own
| JWT access tokens + refresh_tokens table (ported from Nest's auth module). The auth port
| registers a custom guard here (see README "Auth").
*/

return [
    'defaults' => [
        'guard' => 'api',
        'passwords' => null,
    ],

    'guards' => [
        // 'api' => ['driver' => 'jwt'],  // registered by the auth module
    ],

    'providers' => [],

    'passwords' => [],

    'password_timeout' => 10800,
];
