<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    /*
    |--------------------------------------------------------------------------
    | Mail Driver
    |--------------------------------------------------------------------------
    |
    | The default mail driver used for sending emails. Drivers ship as
    | separate packages: "smtp" (marko/mail-smtp), "log" (marko/mail-log).
    |
    */
    'driver' => 'smtp',

    /*
    |--------------------------------------------------------------------------
    | Global "From" Address
    |--------------------------------------------------------------------------
    |
    | The sender of messages that do not call from(). With an empty address,
    | those messages throw a MessageException.
    |
    */
    'from' => [
        'address' => Env::string('MAIL_FROM_ADDRESS', ''),
        'name' => Env::string('MAIL_FROM_NAME', 'Marko Application'),
    ],

    /*
    |--------------------------------------------------------------------------
    | SMTP Configuration
    |--------------------------------------------------------------------------
    |
    | Configuration for the SMTP mail driver.
    |
    */
    'smtp' => [
        'host' => 'localhost',
        'port' => 587,
        'encryption' => 'tls',
        'username' => null,
        'password' => null,
        'timeout' => 30,
        'auth_mode' => 'login',
    ],
];
