<?php

declare(strict_types=1);

namespace Marko\Webhook\Sending;

use Marko\Core\Id\UuidGeneratorInterface;
use Marko\Webhook\Exceptions\InvalidWebhookPayloadException;
use Marko\Webhook\Value\WebhookPayload;
use Random\RandomException;
use SensitiveParameter;

/**
 * Builds payloads whose delivery ID comes from the bound UuidGeneratorInterface.
 */
readonly class WebhookPayloadFactory
{
    public function __construct(
        private UuidGeneratorInterface $uuidGenerator,
    ) {}

    /**
     * @param array<string, mixed> $data
     *
     * @throws InvalidWebhookPayloadException|RandomException
     */
    public function create(
        string $url,
        string $event,
        array $data,
        #[SensitiveParameter] string $secret,
    ): WebhookPayload {
        return new WebhookPayload(
            url: $url,
            event: $event,
            data: $data,
            secret: $secret,
            id: $this->uuidGenerator->generate(),
        );
    }
}
