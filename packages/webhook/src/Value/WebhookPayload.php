<?php

declare(strict_types=1);

namespace Marko\Webhook\Value;

use JsonSerializable;
use Marko\Core\Attributes\Hidden;
use Marko\Core\Exceptions\HiddenPropertyException;
use Marko\Core\Id\RandomUuidGenerator;
use Marko\Core\Support\HiddenProperties;
use Marko\Webhook\Exceptions\InvalidWebhookPayloadException;
use Random\RandomException;
use SensitiveParameter;

readonly class WebhookPayload implements JsonSerializable
{
    /**
     * Unique delivery ID, sent as the X-Webhook-Id header and covered by the signature.
     * Retries of a queued delivery keep the same ID, so receivers can deduplicate them.
     */
    public string $id;

    /**
     * @param array<string, mixed> $data
     * @param string|null $id Delivery ID; a random UUID v4 when omitted
     *
     * @throws InvalidWebhookPayloadException|RandomException
     */
    public function __construct(
        public string $url,
        public string $event,
        public array $data,
        #[Hidden, SensitiveParameter] public string $secret,
        ?string $id = null,
    ) {
        if ($id === '') {
            throw InvalidWebhookPayloadException::emptyId();
        }

        $this->id = $id ?? new RandomUuidGenerator()->generate();
    }

    /**
     * The payload without the signing secret, so it never reaches a response or a log.
     *
     * @throws HiddenPropertyException
     */
    public function jsonSerialize(): object
    {
        return HiddenProperties::omit($this);
    }
}
