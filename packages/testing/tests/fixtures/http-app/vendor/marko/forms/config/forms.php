<?php

declare(strict_types=1);

return [
    'never_flash' => [
        'password',
        'password_confirmation',
        'current_password',
    ],
    'fallback_redirect' => '/',
    'csrf_expired' => [
        'redirect' => false,
        'message' => 'Your session expired. Please try again.',
    ],
];
