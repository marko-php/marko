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
 */
#[Plugin(target: MailerInterface::class)]
readonly class DefaultSenderPlugin
{
    /**
     * Runs after MessageTemplatePlugin (0) and after the app's own plugins with a lower order,
     * so an app plugin that sets a sender still wins over the default.
     */
    public const int SORT_ORDER = 100;

    public function __construct(
        private MailConfig $mailConfig,
    ) {}

    /**
     * Always returns null: any other value would skip the driver's send().
     *
     * @throws MessageException|ConfigNotFoundException
     */
    #[Before(sortOrder: self::SORT_ORDER, method: 'send')]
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
