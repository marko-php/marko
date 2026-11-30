<?php

declare(strict_types=1);

return [
    'timeout' => 30,
    'max_retries' => 3,
    'retry_delay' => 60,
    'timestamp_tolerance' => 300,
    'allow_http' => false,
    'max_body_bytes' => 1048576,
    'max_response_bytes' => 65536,
    'replay_protection' => false,
];
