<?php

declare(strict_types=1);

namespace Marko\Webhook\Tests\Fixtures;

/**
 * A DispatchWebhookJob payload as the queue holds it, written before webhook timeouts and retry delays became Time\Duration.
 *
 * STORED is the literal JobEnvelope output of a job captured from develop before that change: job id ID, 1 attempt made,
 * attemptNumber 2, url https://example.com/hook, event order.created, data order_id 42, payload id stored-delivery-id,
 * secret test-signing-secret sealed with FakeEncryptor, signed with ENCRYPTION_KEY.
 * Never regenerate it with current code: it proves that jobs stored before the upgrade still load, run and retry.
 */
class StoredWebhookJobPayloads
{
    public const string ENCRYPTION_KEY = 'webhook-test-key';

    public const string ID = '0123456789abcdef0123456789abcdef';

    public const string STORED = 'a3703c1c72407873e579ee224395356f192ec57bc928909659a5586c0d47eba1.b64:TzozNzoiTWFya29cV2ViaG9va1xKb2JzXERpc3BhdGNoV2ViaG9va0pvYiI6MTM6e3M6MjoiaWQiO3M6MzI6IjAxMjM0NTY3ODlhYmNkZWYwMTIzNDU2Nzg5YWJjZGVmIjtzOjg6ImF0dGVtcHRzIjtpOjE7czoxMToibWF4QXR0ZW1wdHMiO047czo3OiJiYWNrb2ZmIjtOO3M6NzoidGltZW91dCI7TjtzOjEzOiJtYXhFeGNlcHRpb25zIjtOO3M6MTA6ImV4Y2VwdGlvbnMiO2k6MDtzOjEzOiJyZXRyeURlYWRsaW5lIjtOO3M6MTI6InJlbGVhc2VEZWxheSI7TjtzOjE1OiJ1bmlxdWVMb2NrT3duZXIiO047czo0ODoiAE1hcmtvXFdlYmhvb2tcSm9ic1xEaXNwYXRjaFdlYmhvb2tKb2IAY29udGFpbmVyIjtOO3M6NzoicGF5bG9hZCI7Tzo0MDoiTWFya29cV2ViaG9va1xWYWx1ZVxTZWFsZWRXZWJob29rUGF5bG9hZCI6NTp7czozOiJ1cmwiO3M6MjQ6Imh0dHBzOi8vZXhhbXBsZS5jb20vaG9vayI7czo1OiJldmVudCI7czoxMzoib3JkZXIuY3JlYXRlZCI7czo0OiJkYXRhIjthOjE6e3M6ODoib3JkZXJfaWQiO2k6NDI7fXM6MjoiaWQiO3M6MTg6InN0b3JlZC1kZWxpdmVyeS1pZCI7czoxNToiZW5jcnlwdGVkU2VjcmV0IjtzOjEyMDoiZmFrZS1lbmNyeXB0ZWQ6YldGeWEyOHZkMlZpYUc5dmF6cHpkRzl5WldRdFpHVnNhWFpsY25rdGFXUTZhSFIwY0hNNkx5OWxlR0Z0Y0d4bExtTnZiUzlvYjI5cjpkR1Z5WTJWekxXZHVhVzVuYVhNdGRITmxkQT09Ijt9czoxMzoiYXR0ZW1wdE51bWJlciI7aToyO30=';
}
