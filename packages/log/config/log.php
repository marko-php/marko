<?php

declare(strict_types=1);

use Marko\Config\Env;
use Marko\Config\Range;

return [
    // Handlers that receive every record, in order: 'file' (marko/log-file), 'stream' (marko/log-stream).
    // Several stack, e.g. LOG_HANDLERS=file,stream. Each handler package adds its name to 'handler_map'.
    'handlers' => Env::list('LOG_HANDLERS', ['file']),
    // 'line' (human-readable, the format below) or 'json' (one JSON object per line).
    'formatter' => Env::string('LOG_FORMATTER', 'line'),
    'path' => Env::string('LOG_PATH', 'storage/logs'),
    'level' => Env::string('LOG_LEVEL', 'debug'),
    'channel' => Env::string('LOG_CHANNEL', 'app'),
    // Log every unexpected exception that nothing handles during a request, once, at level error.
    // LOG_UNHANDLED_EXCEPTIONS=false turns it off. marko/routing hands the exceptions over.
    'unhandled_exceptions' => Env::bool('LOG_UNHANDLED_EXCEPTIONS', true),
    'format' => '[{datetime}] {channel}.{level}: {message} {context}',
    'date_format' => 'Y-m-d H:i:s',
    // Days to keep log files, 0 keeps them forever.
    'max_files' => Env::int('LOG_MAX_FILES', 30, Range::atLeast(0)),
    'max_file_size' => Env::int('LOG_MAX_FILE_SIZE', 10 * 1024 * 1024, Range::atLeast(1)),
    'escape_newlines' => true,
    // Context keys (at any depth, including public properties of logged objects) whose values are
    // written as [redacted]. Matching ignores case and '-', '_' and spaces, so rememberToken,
    // remember_token and Remember-Token are the same key. Every entry matches a key of that name;
    // the credential words password, token, secret, api_key, authorization and cookie also match any
    // key that contains them (access_token, client_secret, X-Api-Key, Set-Cookie). That over-redacts
    // harmless keys such as token_count, which is intended. An empty list turns redaction off.
    'redact_keys' => [
        'password',
        'password_confirmation',
        'token',
        'secret',
        'api_key',
        'authorization',
        'cookie',
    ],
    // Permissions for newly created log files and directories (owner-only by default).
    'file_mode' => 0600,
    'dir_mode' => 0700,
];
