<?php

declare(strict_types=1);

namespace Marko\Mail\Plugin;

use Marko\Core\Attributes\Before;
use Marko\Core\Attributes\Plugin;
use Marko\Core\Container\ContainerInterface;
use Marko\Mail\Contracts\MailerInterface;
use Marko\Mail\Exceptions\ViewNotInstalledException;
use Marko\Mail\Message;
use Marko\View\ViewInterface;
use Psr\Container\ContainerExceptionInterface;

/**
 * Renders the template of a Message built with Message::view() into its HTML body before any
 * driver sends it, so every MailerInterface gets templates with no driver code.
 *
 * It asks the container for marko/view only when a message has a template: marko/view is optional.
 */
#[Plugin(target: MailerInterface::class)]
readonly class MessageTemplatePlugin
{
    public function __construct(
        private ContainerInterface $container,
    ) {}

    /**
     * Always returns null: any other value would skip the driver's send().
     *
     * @throws ViewNotInstalledException|ContainerExceptionInterface
     */
    #[Before(method: 'send')]
    public function renderTemplate(
        Message $message,
    ): null {
        if ($message->view === null) {
            return null;
        }

        if (!$this->viewInstalled()) {
            throw ViewNotInstalledException::forTemplate($message->view);
        }

        $view = $this->container->get(ViewInterface::class);

        $message->html($view->renderToString($message->view, $message->viewData));

        return null;
    }

    /**
     * Whether marko/view, which owns ViewInterface, is installed.
     */
    protected function viewInstalled(): bool
    {
        return interface_exists(ViewInterface::class);
    }
}
