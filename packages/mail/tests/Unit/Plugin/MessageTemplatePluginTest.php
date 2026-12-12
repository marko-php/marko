<?php

declare(strict_types=1);

use Marko\Core\Container\ContainerInterface;
use Marko\Mail\Exceptions\MailException;
use Marko\Mail\Exceptions\ViewNotInstalledException;
use Marko\Mail\Message;
use Marko\Mail\Plugin\MessageTemplatePlugin;

describe('MessageTemplatePlugin', function (): void {
    it('throws when a message has a template and marko/view is not installed', function (): void {
        $plugin = new readonly class ($this->createStub(ContainerInterface::class)) extends MessageTemplatePlugin
        {
            protected function viewInstalled(): bool
            {
                return false;
            }
        };
        $message = Message::create()->view('shop::emails/order');

        try {
            $plugin->renderTemplate($message);
            $this->fail('A template message without marko/view must throw.');
        } catch (ViewNotInstalledException $e) {
            expect($e)->toBeInstanceOf(MailException::class)
                ->and($e->getMessage())->toContain('shop::emails/order')
                ->toContain('marko/view is not installed')
                ->and($e->getSuggestion())->toContain('composer require marko/view-twig')
                ->toContain('composer require marko/view-latte');
        }
    });

    it('leaves a message without a template unchanged', function (): void {
        $plugin = new MessageTemplatePlugin($this->createStub(ContainerInterface::class));
        $message = Message::create()->html('<p>Hello</p>')->text('Hello');

        expect($plugin->renderTemplate($message))->toBeNull()
            ->and($message->html)->toBe('<p>Hello</p>')
            ->and($message->text)->toBe('Hello');
    });

    it('does not resolve the view for a message without a template', function (): void {
        $container = $this->createMock(ContainerInterface::class);
        $container->expects($this->never())->method('get');
        $plugin = new readonly class ($container) extends MessageTemplatePlugin
        {
            protected function viewInstalled(): bool
            {
                return false;
            }
        };

        expect($plugin->renderTemplate(Message::create()->text('Hello')))->toBeNull();
    });
});
