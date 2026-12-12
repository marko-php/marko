<?php

declare(strict_types=1);

namespace Marko\Notification\Tests\Fixtures;

/**
 * A SendNotificationJob payload as the queue holds it, written before the job took NotificationSender as a handle() parameter.
 *
 * STORED is the literal JobEnvelope output of a job captured from develop at e1b9eb24 before that change: job id ID,
 * 1 attempt made, two StoredNotifiable notifiables with ids 1 and 2, and a StoredNotification with the text
 * "Your order shipped", signed with ENCRYPTION_KEY. It still holds the removed container property.
 * Never regenerate it with current code: it proves that jobs stored before the upgrade still load and run.
 */
class StoredNotificationJobPayloads
{
    public const string ENCRYPTION_KEY = 'notification-test-key';

    public const string ID = '0123456789abcdef0123456789abcdef';

    public const string STORED = '85f6359a6abeeb4902b5cb6252055a6a47c4dd9d9a20602f15fdca41a1a47682.b64:Tzo0MjoiTWFya29cTm90aWZpY2F0aW9uXEpvYlxTZW5kTm90aWZpY2F0aW9uSm9iIjoxMzp7czoyOiJpZCI7czozMjoiMDEyMzQ1Njc4OWFiY2RlZjAxMjM0NTY3ODlhYmNkZWYiO3M6ODoiYXR0ZW1wdHMiO2k6MTtzOjExOiJtYXhBdHRlbXB0cyI7TjtzOjc6ImJhY2tvZmYiO047czo3OiJ0aW1lb3V0IjtOO3M6MTM6Im1heEV4Y2VwdGlvbnMiO047czoxMDoiZXhjZXB0aW9ucyI7aTowO3M6MTM6InJldHJ5RGVhZGxpbmUiO047czoxMjoicmVsZWFzZURlbGF5IjtOO3M6MTU6InVuaXF1ZUxvY2tPd25lciI7TjtzOjUzOiIATWFya29cTm90aWZpY2F0aW9uXEpvYlxTZW5kTm90aWZpY2F0aW9uSm9iAGNvbnRhaW5lciI7TjtzOjExOiJub3RpZmlhYmxlcyI7YToyOntpOjA7Tzo1MDoiTWFya29cTm90aWZpY2F0aW9uXFRlc3RzXEZpeHR1cmVzXFN0b3JlZE5vdGlmaWFibGUiOjE6e3M6MjoiaWQiO2k6MTt9aToxO086NTA6Ik1hcmtvXE5vdGlmaWNhdGlvblxUZXN0c1xGaXh0dXJlc1xTdG9yZWROb3RpZmlhYmxlIjoxOntzOjI6ImlkIjtpOjI7fX1zOjEyOiJub3RpZmljYXRpb24iO086NTI6Ik1hcmtvXE5vdGlmaWNhdGlvblxUZXN0c1xGaXh0dXJlc1xTdG9yZWROb3RpZmljYXRpb24iOjE6e3M6NDoidGV4dCI7czoxODoiWW91ciBvcmRlciBzaGlwcGVkIjt9fQ==';
}
