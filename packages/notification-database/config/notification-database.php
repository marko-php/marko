<?php

declare(strict_types=1);

return [
    /*
    |--------------------------------------------------------------------------
    | Claim Retention
    |--------------------------------------------------------------------------
    |
    | How many days a once notification is remembered. Within this time the
    | same notification is not sent to the same recipient on the same channel
    | again. After it, the claim is deleted and the same notification can be
    | sent again. Must be a positive integer, or null to remember every
    | notification forever.
    |
    */
    'claim_retention_days' => 30,
];
