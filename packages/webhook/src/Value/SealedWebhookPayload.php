<?php

declare(strict_types=1);

namespace Marko\Webhook\Value;

use Marko\Encryption\Contracts\EncryptorInterface;
use Marko\Encryption\Exceptions\DecryptionException;
use Marko\Encryption\Exceptions\EncryptionException;
use Marko\Webhook\Exceptions\InvalidWebhookPayloadException;
use Marko\Webhook\Exceptions\InvalidWebhookSecretException;
use Marko\Webhook\WebhookSecret;
use Random\RandomException;
use SensitiveParameter;

/**
 * A WebhookPayload whose signing secret is encrypted, so it can be serialized into a queue
 * backend (database, Redis, RabbitMQ) without exposing the secret to anyone who can read
 * the queue store or its backups. Everything else is stored as is.
 */
readonly class SealedWebhookPayload
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public string $url,
        public string $event,
        public array $data,
        public string $id,
        #[SensitiveParameter] public string $encryptedSecret,
    ) {}

    /**
     * @throws InvalidWebhookSecretException|EncryptionException
     */
    public static function seal(
        WebhookPayload $payload,
        EncryptorInterface $encryptor,
    ): self {
        WebhookSecret::assertValid($payload->secret);

        return new self(
            $payload->url,
            $payload->event,
            $payload->data,
            $payload->id,
            $encryptor->encrypt($payload->secret, self::associatedData($payload->id, $payload->url)),
        );
    }

    /**
     * The ciphertext is bound to the delivery ID and URL, so an encrypted secret copied into another
     * job (for example one pointing at an attacker's URL) fails to decrypt instead of signing for it.
     */
    private static function associatedData(
        string $id,
        string $url,
    ): string {
        return "marko/webhook:$id:$url";
    }

    /**
     * @throws DecryptionException|InvalidWebhookPayloadException|RandomException
     */
    public function unseal(
        EncryptorInterface $encryptor,
    ): WebhookPayload {
        return new WebhookPayload(
            $this->url,
            $this->event,
            $this->data,
            $encryptor->decrypt($this->encryptedSecret, self::associatedData($this->id, $this->url)),
            $this->id,
        );
    }
}
