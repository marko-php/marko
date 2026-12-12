<?php

declare(strict_types=1);

namespace Marko\Queue\Tests\Fixtures;

/**
 * The AsyncObserverJob payload as a queue or failed_jobs holds it, written while the job kept the container
 * and the envelope in two properties of its own (develop at e1b9eb24, before handle() took them as parameters).
 *
 * The constant is the literal JobEnvelope output of an AsyncObserverJob: id ID, 1 attempt made, observer
 * StoredAsyncObserver, and a StoredObserverEvent with orderId order-42 wrapped with the same key. The two null
 * properties container and jobEnvelope are in it. Never regenerate it with current code: it proves that jobs
 * stored before the upgrade still run.
 */
class StoredAsyncObserverJobPayloads
{
    public const string ENCRYPTION_KEY = 'stored-job-payloads-key';

    public const string ID = '0123456789abcdef0123456789abcdef';

    public const string STORED = '04a4389819511b697530081e95babba14deae8ba0159b1bca7cd694327807922.b64:TzoyODoiTWFya29cUXVldWVcQXN5bmNPYnNlcnZlckpvYiI6MTQ6e3M6MjoiaWQiO3M6MzI6IjAxMjM0NTY3ODlhYmNkZWYwMTIzNDU2Nzg5YWJjZGVmIjtzOjg6ImF0dGVtcHRzIjtpOjE7czoxMToibWF4QXR0ZW1wdHMiO047czo3OiJiYWNrb2ZmIjtOO3M6NzoidGltZW91dCI7TjtzOjEzOiJtYXhFeGNlcHRpb25zIjtOO3M6MTA6ImV4Y2VwdGlvbnMiO2k6MDtzOjEzOiJyZXRyeURlYWRsaW5lIjtOO3M6MTI6InJlbGVhc2VEZWxheSI7TjtzOjE1OiJ1bmlxdWVMb2NrT3duZXIiO047czozOToiAE1hcmtvXFF1ZXVlXEFzeW5jT2JzZXJ2ZXJKb2IAY29udGFpbmVyIjtOO3M6NDE6IgBNYXJrb1xRdWV1ZVxBc3luY09ic2VydmVySm9iAGpvYkVudmVsb3BlIjtOO3M6MTM6Im9ic2VydmVyQ2xhc3MiO3M6NDY6Ik1hcmtvXFF1ZXVlXFRlc3RzXEZpeHR1cmVzXFN0b3JlZEFzeW5jT2JzZXJ2ZXIiO3M6OToiZXZlbnREYXRhIjtzOjIyNToiZjRjMzhhYzk3YWVmZmZkMzFkOTA0ZTU1ODkwMDRiYTdiYzUyYzY2YjYzNTQ1MzYxNTVhZTM0ZDUxZWFmNDllYi5iNjQ6VHpvME5qb2lUV0Z5YTI5Y1VYVmxkV1ZjVkdWemRITmNSbWw0ZEhWeVpYTmNVM1J2Y21Wa1QySnpaWEoyWlhKRmRtVnVkQ0k2TWpwN2N6b3hPRG9pY0hKdmNHRm5ZWFJwYjI1VGRHOXdjR1ZrSWp0aU9qQTdjem8zT2lKdmNtUmxja2xrSWp0ek9qZzZJbTl5WkdWeUxUUXlJanQ5Ijt9';
}
