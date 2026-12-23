<?php

declare(strict_types=1);

// Router of the local server that RemoteFileTest downloads from

$path = (string) parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

file_put_contents((string) getenv('REMOTE_FILE_REQUEST_LOG'), "$path\n", FILE_APPEND);

match ($path) {
    '/missing' => http_response_code(404),
    '/broken' => http_response_code(500),
    '/no-content' => http_response_code(204),
    '/moved' => header('Location: /target', response_code: 302),
    default => null,
};

if (preg_match('#^/bytes/(\d+)$#', $path, $matches) === 1) {
    header("Content-Length: $matches[1]");
    echo str_repeat('a', (int) $matches[1]);

    return;
}

if (str_starts_with($path, '/short')) {
    header(($path === '/short' ? 'Content-Length' : 'content-length') . ': 100');
    echo 'abc';

    return;
}

if ($path === '/user-agent') {
    echo $_SERVER['HTTP_USER_AGENT'] ?? 'none';

    return;
}

echo "# Upgrading\n";
