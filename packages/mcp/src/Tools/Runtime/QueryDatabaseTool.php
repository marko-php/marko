<?php

declare(strict_types=1);

namespace Marko\Mcp\Tools\Runtime;

use Marko\Mcp\Tools\Runtime\Adapters\MarkoQueryConnection;
use Marko\Mcp\Tools\ToolDefinition;
use Marko\Mcp\Tools\ToolHandlerInterface;
use Throwable;

/**
 * The query_database MCP tool.
 *
 * Reads are guarded twice. The SQL is checked first: it must be one statement that starts with an allowed keyword
 * and contains no data-modifying keyword or known side-effecting function. It then runs inside a read-only
 * transaction that is always rolled back (MarkoQueryConnection::readOnlyQuery()), so the database refuses any write
 * the check missed.
 *
 * Writes are off unless the server operator enables them with the mcp.database.allow_writes config key
 * (MCP_ALLOW_WRITES). The model-supplied allowWrite and confirm arguments can never enable writes on their own:
 * prompt-injected content reaching the agent could set them too.
 */
readonly class QueryDatabaseTool implements ToolHandlerInterface
{
    private const array ALLOWED_PREFIXES = ['SELECT', 'WITH', 'SHOW', 'EXPLAIN', 'DESCRIBE'];

    private const string REGEX_FAILURE = 'the regular expression engine failed while checking it, so it cannot be shown to be a read';

    private const string UNTERMINATED = 'it has an unterminated string, identifier or comment';

    private const string EXECUTABLE_COMMENT = 'it has a MySQL or MariaDB executable comment (/*! */ or /*M! */), whose content runs as SQL';

    private const string UNICODE_ESCAPE = 'it has a Unicode escape string or identifier (U&\'...\' or U&"..."), which can spell a forbidden name the check cannot see';

    private const string NESTED_COMMENT = 'it has a nested block comment (/* inside /* */), which PostgreSQL and MySQL read differently';

    /**
     * One byte that can be part of an unquoted identifier: letters, digits, underscore, dollar and any byte of a
     * multibyte character (PostgreSQL's \200-\377). Byte-oriented on purpose: no /u flag.
     */
    private const string IDENTIFIER_BYTE = '/[A-Za-z0-9_$\x80-\xFF]/';

    /**
     * A PostgreSQL dollar-quote delimiter ($$ or $tag$). The tag may contain any byte >= 0x80, like PostgreSQL's
     * scanner (\200-\377). No /u flag: under /u, \x80-\xFF would mean code points and $日$ would slip through.
     */
    private const string DOLLAR_TAG = '/\G\$([A-Za-z\x80-\xFF_][A-Za-z0-9\x80-\xFF_]*)?\$/';

    /**
     * Keywords a read never needs. INSERT/UPDATE/DELETE/MERGE catch data-modifying CTEs and EXPLAIN ANALYZE <write>;
     * INTO catches SELECT ... INTO OUTFILE/DUMPFILE and SELECT INTO new_table.
     */
    private const string FORBIDDEN_KEYWORDS = '/\b(INSERT|UPDATE|DELETE|MERGE|INTO)\b/i';

    /**
     * Functions with side effects outside the transaction (other connections, server files, sequences, sessions).
     */
    private const string FORBIDDEN_FUNCTIONS = '/\b(dblink\w*|pg_read_\w*|pg_ls_\w*|pg_stat_file|lo_\w*|loread|lowrite'
        . '|pg_file_\w*|pg_logdir_ls|pg_terminate_backend|pg_cancel_backend|pg_reload_conf|pg_rotate_logfile'
        . '|pg_advisory_\w*|pg_try_advisory_\w*|pg_sleep\w*|pg_create_\w*|pg_drop_replication_slot|pg_switch_wal'
        . '|pg_promote|pg_stat_reset\w*|query_to_xml\w*|xpath_table|ts_stat|ts_rewrite|crosstab\w*'
        . '|set_config|setval|nextval|load_file|get_lock|sys_exec|sys_eval|sleep|benchmark)\s*\(/i';

    /**
     * Lexical rules of each SQL dialect the check scans the statement under. The statement is rejected if ANY
     * dialect sees a problem, so a quote, comment or escape that one database reads differently from another cannot
     * hide a second statement.
     *
     * @var array<string, array{backslashEscapes: bool, hashComments: bool, dashCommentNeedsSpace: bool, lineCommentEnds: string, dollarQuotes: bool, identifierQuotes: list<string>}>
     */
    private const array DIALECTS = [
        'pgsql' => [
            'backslashEscapes' => false,
            'hashComments' => false,
            'dashCommentNeedsSpace' => false,
            'lineCommentEnds' => "\r\n",
            'dollarQuotes' => true,
            'identifierQuotes' => ['"'],
        ],
        'mysql' => [
            'backslashEscapes' => true,
            'hashComments' => true,
            'dashCommentNeedsSpace' => true,
            'lineCommentEnds' => "\n",
            'dollarQuotes' => false,
            'identifierQuotes' => ['`'],
        ],
        'mysql (NO_BACKSLASH_ESCAPES)' => [
            'backslashEscapes' => false,
            'hashComments' => true,
            'dashCommentNeedsSpace' => true,
            'lineCommentEnds' => "\n",
            'dollarQuotes' => false,
            'identifierQuotes' => ['`'],
        ],
        'sqlite' => [
            'backslashEscapes' => false,
            'hashComments' => false,
            'dashCommentNeedsSpace' => false,
            'lineCommentEnds' => "\n",
            'dollarQuotes' => false,
            'identifierQuotes' => ['"', '`', '['],
        ],
    ];

    public function __construct(
        private MarkoQueryConnection $connection,
        private bool $writesEnabled = false,
    ) {}

    public static function definition(
        MarkoQueryConnection $connection,
        bool $writesEnabled = false,
    ): ToolDefinition {
        $properties = ['sql' => ['type' => 'string', 'description' => 'SQL statement to execute']];

        if ($writesEnabled) {
            $properties['allowWrite'] = ['type' => 'boolean', 'description' => 'Set true to run a write operation'];
            $properties['confirm'] = ['type' => 'boolean', 'description' => 'Set true to confirm the write operation'];
        }

        return new ToolDefinition(
            name: 'query_database',
            description: $writesEnabled
                ? 'Query the database. Read-only by default (single statement, run in a read-only transaction); '
                    . 'set allowWrite+confirm for a write operation.'
                : 'Query the database. Read-only: a single SELECT, WITH, SHOW, EXPLAIN or DESCRIBE statement, run in '
                    . 'a read-only transaction. Writes are disabled by the server config.',
            inputSchema: [
                'type' => 'object',
                'required' => ['sql'],
                'properties' => $properties,
            ],
            handler: new self($connection, $writesEnabled),
        );
    }

    public function handle(
        array $arguments,
    ): array {
        $sql = trim((string) ($arguments['sql'] ?? ''));
        $allowWrite = (bool) ($arguments['allowWrite'] ?? false);
        $confirm = (bool) ($arguments['confirm'] ?? false);

        if ($allowWrite) {
            return $this->handleWrite($sql, $confirm);
        }

        $rejection = $this->readRejection($sql);

        if ($rejection !== null) {
            return $this->error("SQL statement not permitted: $rejection");
        }

        try {
            $rows = $this->connection->readOnlyQuery($sql);
        } catch (Throwable $e) {
            return $this->error('ERROR: ' . $e->getMessage());
        }

        return ['content' => [['type' => 'text', 'text' => $this->formatRows($rows)]]];
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError?: bool}
     */
    private function handleWrite(
        string $sql,
        bool $confirm,
    ): array {
        if (! $this->writesEnabled) {
            return $this->error(
                'Write operations are disabled. query_database is read-only unless the server operator sets the '
                . 'mcp.database.allow_writes config key to true (MCP_ALLOW_WRITES=true). The allowWrite and confirm '
                . 'arguments cannot enable writes on their own.',
            );
        }

        if (! $confirm) {
            return $this->error(
                'Write operation requires confirm=true to proceed. Set both allowWrite=true and confirm=true.',
            );
        }

        try {
            $rows = $this->connection->query($sql);
        } catch (Throwable $e) {
            return $this->error('ERROR: ' . $e->getMessage());
        }

        $text = "WARNING: WRITE OPERATION executed.\n\n" . $this->formatRows($rows);

        return ['content' => [['type' => 'text', 'text' => $text]]];
    }

    /**
     * Why a read is not permitted, or null when every dialect accepts it.
     */
    private function readRejection(
        string $sql,
    ): ?string {
        foreach (self::DIALECTS as $name => $dialect) {
            $lexed = $this->stripLiteralsAndComments($sql, $dialect);

            if ($lexed['rejection'] !== null) {
                return $lexed['rejection'] . " (as read by $name).";
            }

            $rejection = $this->codeRejection($lexed['code'])
                ?? $this->contentsRejection($lexed['contents']);

            if ($rejection !== null) {
                return "$rejection (as read by $name).";
            }
        }

        return null;
    }

    /**
     * Only forbidden function calls are looked for in string literals and comments. Keywords and semicolons are
     * ordinary text there. This is defence in depth: string concatenation defeats it, so the functions that evaluate
     * SQL text are banned by name too.
     *
     * @param list<string> $contents
     */
    private function contentsRejection(
        array $contents,
    ): ?string {
        foreach ($contents as $content) {
            $function = preg_match(self::FORBIDDEN_FUNCTIONS, $content, $match);

            if ($function === false) {
                return self::REGEX_FAILURE;
            }

            if ($function === 1) {
                return "the function {$match[1]}() is called inside a string literal or comment, where the function it is passed to may run it as SQL";
            }
        }

        return null;
    }

    private function codeRejection(
        string $code,
    ): ?string {
        $code = trim($code);

        if (
            preg_match('/^[A-Za-z]+/', $code, $match) !== 1
            || ! in_array(strtoupper($match[0]), self::ALLOWED_PREFIXES, strict: true)
        ) {
            return 'only a single SELECT, WITH, SHOW, EXPLAIN or DESCRIBE statement is allowed';
        }

        // One trailing semicolon is allowed; any other one separates statements.
        $withoutTrailingSemicolon = preg_replace('/;\s*$/', '', $code);

        if ($withoutTrailingSemicolon === null) {
            return self::REGEX_FAILURE;
        }

        if (str_contains($withoutTrailingSemicolon, ';')) {
            return 'only one statement is allowed; a semicolon outside a string literal separates statements';
        }

        $keyword = preg_match(self::FORBIDDEN_KEYWORDS, $code, $match);

        if ($keyword === false) {
            return self::REGEX_FAILURE;
        }

        if ($keyword === 1) {
            return "the keyword {$match[1]} is not allowed in a read (data-modifying CTEs, EXPLAIN ANALYZE of a write and SELECT ... INTO are rejected)";
        }

        $function = preg_match(self::FORBIDDEN_FUNCTIONS, $code, $match);

        if ($function === false) {
            return self::REGEX_FAILURE;
        }

        if ($function === 1) {
            return "the function {$match[1]}() has side effects and is not allowed in a read";
        }

        return null;
    }

    /**
     * The statement with comments removed and string literals blanked, as the given dialect lexes it. Quoted
     * identifiers keep their name (unquoted) so a quoted function name is still checked. The contents of string
     * literals and comments are returned separately. When a literal, identifier or comment is unterminated, nested
     * or executable, the result carries the reason instead.
     *
     * @param array{backslashEscapes: bool, hashComments: bool, dashCommentNeedsSpace: bool, lineCommentEnds: string, dollarQuotes: bool, identifierQuotes: list<string>} $dialect
     * @return array{code: string, contents: list<string>, rejection: ?string}
     */
    private function stripLiteralsAndComments(
        string $sql,
        array $dialect,
    ): array {
        $code = '';
        $contents = [];
        $length = strlen($sql);
        $i = 0;

        while ($i < $length) {
            $char = $sql[$i];
            $next = $sql[$i + 1] ?? '';

            if (
                $char === '/'
                && $next === '*'
            ) {
                $end = strpos($sql, '*/', $i + 2);

                if ($end === false) {
                    return $this->lexRejection(self::UNTERMINATED);
                }

                $body = substr($sql, $i + 2, $end - $i - 2);

                if (preg_match('/^(!|M!)/i', $body) !== 0) {
                    return $this->lexRejection(self::EXECUTABLE_COMMENT);
                }

                if (str_contains($body, '/*')) {
                    return $this->lexRejection(self::NESTED_COMMENT);
                }

                $code .= ' ';
                $contents[] = $body;
                $i = $end + 2;

                continue;
            }

            // MySQL only starts a -- comment when whitespace or a control character follows: --1 is minus minus 1.
            $afterDashes = $sql[$i + 2] ?? "\n";
            $isDashComment = $char === '-'
                && $next === '-'
                && (
                    ! $dialect['dashCommentNeedsSpace']
                    || ctype_space($afterDashes)
                    || ctype_cntrl($afterDashes)
                );

            if (
                $isDashComment
                || (
                    $char === '#'
                    && $dialect['hashComments']
                )
            ) {
                $commentLength = strcspn($sql, $dialect['lineCommentEnds'], $i);
                $code .= ' ';
                $contents[] = substr($sql, $i, $commentLength);
                $i = min($length, $i + $commentLength + 1);

                continue;
            }

            if (
                (
                    $char === "'"
                    || $char === '"'
                )
                && $this->opensUnicodeEscape($sql, $i)
            ) {
                return $this->lexRejection(self::UNICODE_ESCAPE);
            }

            if (
                $char === "'"
                || (
                    $char === '"'
                    && ! in_array('"', $dialect['identifierQuotes'], true)
                )
            ) {
                $end = $this->closingQuote($sql, $i, $char, $dialect['backslashEscapes']);

                if ($end === null) {
                    return $this->lexRejection(self::UNTERMINATED);
                }

                $code .= ' ';
                $contents[] = substr($sql, $i + 1, $end - $i - 1);
                $i = $end + 1;

                continue;
            }

            if (in_array($char, $dialect['identifierQuotes'], true)) {
                $close = $char === '[' ? ']' : $char;
                $end = $this->closingQuote($sql, $i, $close, false);

                if ($end === null) {
                    return $this->lexRejection(self::UNTERMINATED);
                }

                $code .= ' ' . str_replace($close . $close, $close, substr($sql, $i + 1, $end - $i - 1)) . ' ';
                $i = $end + 1;

                continue;
            }

            if (
                $char === '$'
                && $dialect['dollarQuotes']
            ) {
                $delimiter = $this->dollarQuoteDelimiter($sql, $i);

                if ($delimiter === false) {
                    return $this->lexRejection(self::REGEX_FAILURE);
                }

                if ($delimiter !== null) {
                    $bodyStart = $i + strlen($delimiter);
                    $end = strpos($sql, $delimiter, $bodyStart);

                    if ($end === false) {
                        return $this->lexRejection(self::UNTERMINATED);
                    }

                    $code .= ' ';
                    $contents[] = substr($sql, $bodyStart, $end - $bodyStart);
                    $i = $end + strlen($delimiter);

                    continue;
                }
            }

            $code .= $char;
            $i++;
        }

        return ['code' => $code, 'contents' => $contents, 'rejection' => null];
    }

    /**
     * The dollar-quote delimiter ($$ or $tag$) that opens at $position, null when none does, or false when the
     * regex engine failed (the caller must reject: a failure is never "no delimiter").
     */
    private function dollarQuoteDelimiter(
        string $sql,
        int $position,
    ): string|false|null {
        if ($position > 0) {
            $followsIdentifier = preg_match(self::IDENTIFIER_BYTE, $sql[$position - 1]);

            if ($followsIdentifier !== 0) {
                return $followsIdentifier === false ? false : null;
            }
        }

        $isTag = preg_match(self::DOLLAR_TAG, $sql, $match, 0, $position);

        if ($isTag === false) {
            return false;
        }

        return $isTag === 1 ? $match[0] : null;
    }

    /**
     * Whether the quote at $quotePosition is preceded by a standalone U& (PostgreSQL Unicode escape prefix). Fails
     * closed when the boundary check itself errors.
     */
    private function opensUnicodeEscape(
        string $sql,
        int $quotePosition,
    ): bool {
        if (
            $quotePosition < 2
            || $sql[$quotePosition - 1] !== '&'
            || strtoupper($sql[$quotePosition - 2]) !== 'U'
        ) {
            return false;
        }

        return $quotePosition === 2
            || preg_match(self::IDENTIFIER_BYTE, $sql[$quotePosition - 3]) !== 1;
    }

    /**
     * @return array{code: string, contents: list<string>, rejection: string}
     */
    private function lexRejection(
        string $reason,
    ): array {
        return ['code' => '', 'contents' => [], 'rejection' => $reason];
    }

    /**
     * Position of the quote that closes the literal or identifier opened at $start, or null when unterminated.
     * A doubled quote is an escaped quote; so is a backslash-escaped one when the dialect uses backslash escapes.
     */
    private function closingQuote(
        string $sql,
        int $start,
        string $quote,
        bool $backslashEscapes,
    ): ?int {
        $length = strlen($sql);

        for ($i = $start + 1; $i < $length; $i++) {
            if (
                $backslashEscapes
                && $sql[$i] === '\\'
            ) {
                $i++;

                continue;
            }

            if ($sql[$i] === $quote) {
                if (($sql[$i + 1] ?? '') === $quote) {
                    $i++;

                    continue;
                }

                return $i;
            }
        }

        return null;
    }

    /**
     * @return array{content: list<array{type: string, text: string}>, isError: bool}
     */
    private function error(
        string $message,
    ): array {
        return ['content' => [['type' => 'text', 'text' => $message]], 'isError' => true];
    }

    /** @param list<array<string, mixed>> $rows */
    private function formatRows(
        array $rows,
    ): string {
        if ($rows === []) {
            return '(no rows returned)';
        }

        return implode("\n", array_map(
            fn (array $row): string => implode(', ', array_map(
                fn (string $k, mixed $v): string => "$k: $v",
                array_keys($row),
                array_values($row),
            )),
            $rows,
        ));
    }
}
