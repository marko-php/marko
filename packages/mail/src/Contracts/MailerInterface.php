<?php

declare(strict_types=1);

namespace Marko\Mail\Contracts;

use Marko\Mail\Exceptions\MessageException;
use Marko\Mail\Exceptions\TransportException;
use Marko\Mail\Message;

interface MailerInterface
{
    /**
     * Send an email message.
     *
     * A message with no sender takes the one configured as mail.from. When none is configured
     * either, send() throws a MessageException. A delivery failure throws a TransportException.
     *
     * @throws MessageException|TransportException
     */
    public function send(
        Message $message,
    ): bool;

    /**
     * Send a raw email (pre-formatted string).
     *
     * @throws TransportException On delivery failure
     */
    public function sendRaw(
        string $to,
        string $raw,
    ): bool;
}
