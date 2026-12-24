<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Mail\Exceptions\TransportException;
use SensitiveParameter;
use Time\Duration;

class SmtpTransport
{
    private string $host = '';

    private string $username = '';

    public function __construct(
        private readonly SocketInterface $socket,
    ) {}

    /**
     * A null $timeout means 30 seconds.
     *
     * @throws InvalidDurationException|TransportException
     */
    public function connect(
        string $host,
        int $port,
        ?string $encryption = null,
        ?Duration $timeout = null,
    ): void {
        $this->host = $host;
        $this->socket->connect($host, $port, $encryption, $timeout);
        $this->socket->read();
    }

    /**
     * @return array<string> List of server capabilities
     */
    public function ehlo(
        string $hostname,
    ): array {
        $this->socket->write("EHLO $hostname\r\n");
        $response = $this->socket->read();

        return $this->parseCapabilities($response);
    }

    /**
     * @throws TransportException
     */
    public function startTls(): void
    {
        $this->socket->write("STARTTLS\r\n");
        $response = $this->socket->read();
        $this->expectResponseCode($response, 220);

        if (!$this->socket->enableTls()) {
            throw TransportException::tlsFailed($this->host);
        }
    }

    /**
     * @throws TransportException
     */
    public function authenticate(
        string $username,
        #[SensitiveParameter] string $password,
        string $mode = 'LOGIN',
    ): void {
        $this->username = $username;

        match (strtoupper($mode)) {
            'LOGIN' => $this->authenticateLogin($username, $password),
            'PLAIN' => $this->authenticatePlain($username, $password),
            default => throw TransportException::unknownAuthMode($mode),
        };
    }

    /**
     * @throws TransportException
     */
    private function authenticateLogin(
        string $username,
        #[SensitiveParameter] string $password,
    ): void {
        $this->socket->write("AUTH LOGIN\r\n");
        $response = $this->socket->read();
        $this->expectResponseCode($response, 334);

        $this->socket->write(base64_encode($username) . "\r\n");
        $response = $this->socket->read();
        $this->expectResponseCode($response, 334);

        $this->socket->write(base64_encode($password) . "\r\n");
        $response = $this->socket->read();
        $this->expectAuthSuccess($response);
    }

    /**
     * @throws TransportException
     */
    private function authenticatePlain(
        string $username,
        #[SensitiveParameter] string $password,
    ): void {
        $credentials = base64_encode("\0$username\0$password");
        $this->socket->write("AUTH PLAIN $credentials\r\n");
        $response = $this->socket->read();
        $this->expectAuthSuccess($response);
    }

    /**
     * @throws TransportException
     */
    public function mailFrom(
        string $address,
    ): void {
        $this->assertSafeEnvelopeAddress('MAIL FROM', $address);
        $this->socket->write("MAIL FROM:<$address>\r\n");
        $response = $this->socket->read();
        $this->expectSuccess($response);
    }

    /**
     * @throws TransportException
     */
    public function rcptTo(
        string $address,
    ): void {
        $this->assertSafeEnvelopeAddress('RCPT TO', $address);
        $this->socket->write("RCPT TO:<$address>\r\n");
        $response = $this->socket->read();
        $this->expectSuccess($response);
    }

    /**
     * Defence in depth: refuse a CR, LF or NUL byte in an envelope address, which would let the
     * caller end the command line and inject further SMTP commands or recipients.
     *
     * @throws TransportException
     */
    private function assertSafeEnvelopeAddress(
        string $command,
        string $address,
    ): void {
        if (
            str_contains($address, "\r")
            || str_contains($address, "\n")
            || str_contains($address, "\x00")
        ) {
            throw TransportException::commandInjection(command: $command, address: $address);
        }
    }

    /**
     * @throws TransportException
     */
    public function data(
        string $content,
    ): void {
        $this->socket->write("DATA\r\n");
        $response = $this->socket->read();
        $this->expectResponseCode($response, 354);

        $stuffed = $this->dotStuff($content);
        $this->socket->write($stuffed . "\r\n.\r\n");
        $response = $this->socket->read();
        $this->expectSuccess($response);
    }

    private function dotStuff(
        string $content,
    ): string {
        // Normalise bare CR and bare LF to CRLF first, so a line after a lone "\n" is stuffed too;
        // lenient MTAs treat "\n.\r\n" as end-of-data (SMTP smuggling).
        $lines = explode("\n", strtr($content, ["\r\n" => "\n", "\r" => "\n"]));

        foreach ($lines as &$line) {
            if (str_starts_with($line, '.')) {
                $line = '.' . $line;
            }
        }

        return implode("\r\n", $lines);
    }

    public function quit(): void
    {
        $this->socket->write("QUIT\r\n");
        $this->socket->read();
        $this->socket->close();
    }

    /**
     * @throws TransportException
     */
    private function expectAuthSuccess(
        string $response,
    ): void {
        $code = $this->parseResponseCode($response);

        if ($code !== 235) {
            throw TransportException::authenticationFailed($this->username);
        }
    }

    /**
     * @throws TransportException
     */
    private function expectSuccess(
        string $response,
    ): void {
        $code = $this->parseResponseCode($response);

        if (
            $code < 200
            || $code >= 300
        ) {
            throw TransportException::unexpectedResponse(code: $code, response: $response);
        }
    }

    /**
     * @throws TransportException
     */
    private function expectResponseCode(
        string $response,
        int $expected,
    ): void {
        $code = $this->parseResponseCode($response);

        if ($code !== $expected) {
            throw TransportException::unexpectedResponse(code: $code, response: $response);
        }
    }

    private function parseResponseCode(
        string $response,
    ): int {
        if (preg_match('/^(\d{3})/', $response, $matches)) {
            return (int) $matches[1];
        }

        return 0;
    }

    /**
     * @return array<string>
     */
    private function parseCapabilities(
        string $response,
    ): array {
        $capabilities = [];
        $lines = explode("\r\n", $response);

        foreach ($lines as $line) {
            if (preg_match('/^250[- ](.+)$/', $line, $matches)) {
                $capabilities[] = $matches[1];
            }
        }

        return $capabilities;
    }
}
