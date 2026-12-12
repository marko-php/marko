<?php

declare(strict_types=1);

namespace Marko\Mail\Exceptions;

use Marko\Mail\Exception\MailException;

class ViewNotInstalledException extends MailException
{
    public static function forTemplate(
        string $template,
    ): self {
        return new self(
            message: "Message template $template cannot be rendered: marko/view is not installed.",
            context: 'Message::view() renders its template through Marko\View\ViewInterface, which marko/view provides.'
                . ' marko/mail only suggests marko/view, so it is not installed unless your app requires it.',
            suggestion: 'Run `composer require marko/view-twig` or `composer require marko/view-latte`;'
                . ' each installs marko/view.',
        );
    }
}
