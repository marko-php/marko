<?php

declare(strict_types=1);

return [
    // Input fields that are never flashed back into the form after a failed
    // submission. Dot paths reach nested fields (for example 'user.password').
    // The CSRF token and uploaded files are never flashed either.
    'never_flash' => [
        'password',
        'password_confirmation',
        'current_password',
    ],

    // Where ValidationErrorResponder and ExpiredCsrfTokenResponder send the
    // user when the request has no Referer, or one from another origin. Must
    // be a path on this site.
    'fallback_redirect' => '/',

    // A form posted with an expired CSRF token.
    'csrf_expired' => [
        // false answers with the bare 419 page. true sends the user back to the
        // form (303) with the message below, and the old input when the post
        // came from this site. JSON requests always get the 419.
        'redirect' => false,

        // Shown on the form as an error under the '_token' key. Must not be empty.
        'message' => 'Your session expired. Please try again.',
    ],
];
