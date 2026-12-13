<?php

declare(strict_types=1);

/*
 * Child process for SmtpMailerFactoryTest. Replaces gethostname() with a value
 * given on the command line, connects through a MockSocket without credentials
 * and prints the lines the factory wrote, as JSON.
 *
 * Usage: php ehlo-without-hostname.php <autoload> <gethostname result as JSON> <encryption>
 */

namespace Marko\Mail\Smtp {
    function gethostname(): string|false
    {
        return $GLOBALS['gethostnameResult'];
    }
}

namespace {
    use Marko\Mail\Smtp\SmtpMailerFactory;
    use Marko\Mail\Smtp\SmtpTransport;
    use Marko\Mail\Smtp\Tests\Unit\Helpers;

    [, $autoload, $gethostnameJson, $encryption] = $argv;

    require $autoload;

    $GLOBALS['gethostnameResult'] = json_decode($gethostnameJson);

    $responses = [
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 SIZE 1000",
    ];

    if ($encryption === 'tls') {
        $responses[] = '220 Ready to start TLS';
        $responses[] = "250-smtp.example.com\r\n250 SIZE 1000";
    }

    $socket = Helpers::createMockSocket($responses);
    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => $encryption,
        'timeout' => 30,
    ]);

    (new SmtpMailerFactory($smtpConfig, new SmtpTransport($socket)))->connect();

    echo json_encode($socket->written);
}
