<?php

declare(strict_types=1);

namespace Marko\AdminAuth\Http;

use Marko\Authentication\Http\IntendedUrl;

/**
 * The intended URL of the admin area, kept under `auth.admin_intended_url`.
 *
 * It has a session key of its own so a frontend login never redirects to an
 * admin page, and an admin login never to a frontend page. All behaviour,
 * including the check that keeps the URL on this host, is inherited from
 * IntendedUrl, which reads its key with `static::SESSION_KEY`.
 */
readonly class AdminIntendedUrl extends IntendedUrl
{
    public const string SESSION_KEY = 'auth.admin_intended_url';
}
