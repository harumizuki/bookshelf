<?php

return [
    'guard' => 'web',
    'middleware' => ['web'],
    'auth_middleware' => 'auth',
    'username' => 'email',
    'email' => 'email',
    'lowercase_usernames' => false,

    // Registration/login actions and their success redirects remain unconfigured.
    'views' => false,
    'home' => null,
    'features' => [],
    'redirects' => [
        'logout' => '/login',
    ],
];
