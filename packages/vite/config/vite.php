<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Core\Environment\AppEnvironment;

return [
    'entry' => Env::string('VITE_ENTRY', ''),
    'build_directory' => 'build',
    'manifest_filename' => '.vite/manifest.json',
    'dev_server_url' => Env::string('VITE_DEV_SERVER_URL', ''),
    'dev_server_stylesheets' => [],
    'use_dev_server' => Env::bool('VITE_USE_DEV_SERVER', new AppEnvironment()->isDevelopment()),
];
