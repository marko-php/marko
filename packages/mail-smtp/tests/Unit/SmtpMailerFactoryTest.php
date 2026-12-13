<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp\Tests\Unit;

use Composer\Autoload\ClassLoader;
use Marko\Mail\Smtp\SmtpMailerFactory;
use Marko\Mail\Smtp\SmtpTransport;
use ReflectionClass;
use Time\Duration;

it('returns the injected transport from connect()', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',             // connect banner
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN", // EHLO response
        '220 Ready to start TLS',                        // STARTTLS reply
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN", // re-EHLO after STARTTLS
        '334 VXNlcm5hbWU6',                             // AUTH LOGIN username prompt
        '334 UGFzc3dvcmQ6',                             // AUTH LOGIN password prompt
        '235 Authentication successful',
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'timeout' => 30,
        'auth_mode' => 'login',
        'username' => 'user@example.com',
        'password' => 'secret',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    expect($factory->connect())->toBe($transport);
});

it('sends EHLO, STARTTLS, a second EHLO and AUTH in that order', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '220 Ready to start TLS',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '334 VXNlcm5hbWU6',
        '334 UGFzc3dvcmQ6',
        '235 Authentication successful',
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'timeout' => 30,
        'auth_mode' => 'login',
        'username' => 'user@example.com',
        'password' => 'secret',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    $factory->connect();

    $hostname = gethostname();

    expect($socket->written)->toBe([
        "EHLO $hostname\r\n",
        "STARTTLS\r\n",
        "EHLO $hostname\r\n",
        "AUTH LOGIN\r\n",
        base64_encode('user@example.com') . "\r\n",
        base64_encode('secret') . "\r\n",
    ]);
});

it(
    'connects, sends EHLO, and authenticates using values from SmtpConfig when connect() is called',
    function (): void {
        $socket = Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
            '220 Ready to start TLS',
            "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
            '334 VXNlcm5hbWU6',
            '334 UGFzc3dvcmQ6',
            '235 Authentication successful',
        ]);

        $smtpConfig = Helpers::createSmtpConfig([
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'timeout' => 30,
            'auth_mode' => 'login',
            'username' => 'user@example.com',
            'password' => 'secret',
        ]);

        $transport = new SmtpTransport($socket);

        $factory = new SmtpMailerFactory($smtpConfig, $transport);
        $factory->connect();

        expect($socket->connected)->toBeTrue()
            ->and($socket->written)->toContain('EHLO ' . gethostname() . "\r\n")
            ->and($socket->written)->toContain("AUTH LOGIN\r\n")
            ->and($socket->written)->toContain(base64_encode('user@example.com') . "\r\n")
            ->and($socket->written)->toContain(base64_encode('secret') . "\r\n");
    },
);

it('authenticates when the configured auth mode is lowercase "login" (case-insensitive matching)', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '220 Ready to start TLS',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '334 VXNlcm5hbWU6',
        '334 UGFzc3dvcmQ2',
        '235 Authentication successful',
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'timeout' => 30,
        'auth_mode' => 'login',  // lowercase
        'username' => 'user@example.com',
        'password' => 'secret',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    $factory->connect();

    expect($socket->written)->toContain("AUTH LOGIN\r\n");
});

it('authenticates when the configured auth mode is lowercase "plain"', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '220 Ready to start TLS',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '235 Authentication successful',
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 587,
        'encryption' => 'tls',
        'timeout' => 30,
        'auth_mode' => 'plain',  // lowercase
        'username' => 'user@example.com',
        'password' => 'secret',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    $factory->connect();

    $expectedCredentials = base64_encode("\0user@example.com\0secret");
    expect($socket->written)->toContain("AUTH PLAIN $expectedCredentials\r\n");
});

it(
    'skips authentication when no username/password is configured (null credentials are valid; no exception thrown)',
    function (): void {
        $socket = Helpers::createMockSocket([
            '220 smtp.example.com ESMTP ready',
            "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
            '220 Ready to start TLS',
            "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        ]);

        $smtpConfig = Helpers::createSmtpConfig([
            'host' => 'smtp.example.com',
            'port' => 587,
            'encryption' => 'tls',
            'timeout' => 30,
            'auth_mode' => 'login',
            // no username or password = null credentials
        ]);

        $transport = new SmtpTransport($socket);

        $factory = new SmtpMailerFactory($smtpConfig, $transport);
        $connected = $factory->connect();

        expect($connected)->toBe($transport)
            ->and($socket->written)->not->toContain("AUTH LOGIN\r\n")
            ->and($socket->written)->not->toContain('AUTH PLAIN ');
    },
);

it('does not issue STARTTLS when encryption is "ssl" (implicit TLS from connect)', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
        '334 VXNlcm5hbWU6',
        '334 UGFzc3dvcmQ2',
        '235 Authentication successful',
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 465,
        'encryption' => 'ssl',
        'timeout' => 30,
        'auth_mode' => 'login',
        'username' => 'user@example.com',
        'password' => 'secret',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    $factory->connect();

    expect($socket->written)->not->toContain("STARTTLS\r\n");
});

it('passes the configured timeout Duration from the factory to the transport', function (): void {
    $socket = Helpers::createMockSocket([
        '220 smtp.example.com ESMTP ready',
        "250-smtp.example.com\r\n250 AUTH LOGIN PLAIN",
    ]);

    $smtpConfig = Helpers::createSmtpConfig([
        'host' => 'smtp.example.com',
        'port' => 465,
        'encryption' => 'ssl',
        'timeout' => 7,
        'auth_mode' => 'login',
    ]);

    $transport = new SmtpTransport($socket);

    $factory = new SmtpMailerFactory($smtpConfig, $transport);
    $factory->connect();

    expect($socket->timeout)->toEqual(Duration::fromSeconds(7));
});

/**
 * Connect in a child process whose gethostname() returns the given value.
 *
 * @return list<string> what the factory wrote to the socket
 */
function smtpFactoryTestWrittenWithHostname(
    string $gethostnameJson,
    string $encryption,
): array {
    $autoload = dirname((new ReflectionClass(ClassLoader::class))->getFileName(), 2) . '/autoload.php';
    $env = array_filter(
        getenv(),
        fn (string $name): bool => !in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && !str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );

    $process = proc_open(
        [
            PHP_BINARY,
            '-d',
            'display_errors=stderr',
            dirname(__DIR__) . '/Fixtures/ehlo-without-hostname.php',
            $autoload,
            $gethostnameJson,
            $encryption,
        ],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $env,
    );

    expect($process)->toBeResource();

    $output = (string) stream_get_contents($pipes[1]);
    $errors = (string) stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    $exit = proc_close($process);

    expect($exit)->toBe(0, "exit $exit, stdout: $output, stderr: $errors");

    return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
}

it('greets with the address literal [127.0.0.1] when the machine has no host name', function (): void {
    expect(smtpFactoryTestWrittenWithHostname('false', 'ssl'))->toBe(["EHLO [127.0.0.1]\r\n"]);
});

it('repeats the address literal in the second EHLO after STARTTLS', function (): void {
    expect(smtpFactoryTestWrittenWithHostname('false', 'tls'))->toBe([
        "EHLO [127.0.0.1]\r\n",
        "STARTTLS\r\n",
        "EHLO [127.0.0.1]\r\n",
    ]);
});

it('greets with the address literal when the host name is empty', function (): void {
    expect(smtpFactoryTestWrittenWithHostname('""', 'ssl'))->toBe(["EHLO [127.0.0.1]\r\n"]);
});
