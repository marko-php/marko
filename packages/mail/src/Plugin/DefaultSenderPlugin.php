<?php

declare(strict_types=1);

namespace Marko\Mail\Plugin;

use Marko\Config\Exceptions\ConfigNotFoundException;
use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Mail\Config\MailConfig;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exceptions\MessageException;
use Marko\Mail\Message;

/**
 * Gives a Message with no from() the sender configured as mail.from, before any driver sends it,
 * so every MailerInterface gets the default sender with no driver code.
 *
 * With no sender on the message and none configured it throws, instead of letting a driver fail on it.
 *
 * The list in marko/mail's module.php runs it after the other send() plugins, so an app plugin that
 * sets a sender wins over the default.
 */
#[Plugin(target: MailerInterface::class)]
readonly class DefaultSenderPlugin
{
    public function __construct(
        private MailConfig $mailConfig,
    ) {}

    /**
     * Always returns null: any other value would skip the driver's send().
     *
     * @throws MessageException|ConfigNotFoundException
     */
    #[Before(method: 'send')]
    public function applyDefaultSender(
        Message $message,
    ): null {
        if ($message->from !== null) {
            return null;
        }

        $address = $this->mailConfig->fromAddress();

        if ($address === '') {
            throw MessageException::noSender();
        }

        $name = $this->mailConfig->fromName();

        // An empty name would be written as `"" <address>`.
        $message->from($address, $name === '' ? null : $name);

        return null;
    }
}
