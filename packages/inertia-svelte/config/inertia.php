<?php

declare(strict_types=1);

use Marko\Config\Env;

return [
    'asset_entry' => Env::string('INERTIA_SVELTE_CLIENT_ENTRY', 'app/svelte-web/resources/js/app.js'),
];
