<?php

declare(strict_types=1);

namespace Marko\Mail\Smtp;

use Marko\Core\Exceptions\InvalidDurationException;
use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Exceptions\TransportException;

readonly class SmtpMailerFactory
{
    public function __construct(
        private SmtpConfig $smtpConfig,
        private SmtpTransport $transport,
    ) {}

    /**
     * @throws InvalidDurationException|MailException|TransportException
     */
    public function connect(): SmtpTransport
    {
        $host = $this->smtpConfig->host();
        $port = $this->smtpConfig->port();
        $encryption = $this->smtpConfig->encryption();
        $hostname = gethostname() ?: '[127.0.0.1]';

        $this->transport->connect($host, $port, $encryption, $this->smtpConfig->timeout());
        $this->transport->ehlo($hostname);

        if ($encryption === 'tls') {
            $this->transport->startTls();
            $this->transport->ehlo($hostname);
        }

        $username = $this->smtpConfig->username();
        $password = $this->smtpConfig->password();

        if (
            $username !== null
            && $password !== null
        ) {
            $this->transport->authenticate($username, $password, $this->smtpConfig->authMode());
        }

        return $this->transport;
    }
}
