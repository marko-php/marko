<?php

declare(strict_types=1);

use Marko\Mcp\Tests\Fixtures\RecordingConnection;
use Marko\Mcp\Tools\Runtime\Adapters\MarkoQueryConnection;
use Marko\Mcp\Tools\Runtime\QueryDatabaseTool;

/**
 * @param list<array<string, mixed>> $rows
 * @return array{tool: QueryDatabaseTool, connection: RecordingConnection}
 */
function makeQueryTool(
    array $rows = [],
    bool $writesEnabled = false,
    string $driver = 'pgsql',
    ?Throwable $queryFailure = null,
): array {
    $connection = new RecordingConnection($driver, $rows, $queryFailure);
    $tool = QueryDatabaseTool::definition(new MarkoQueryConnection($connection), $writesEnabled)->handler;

    return ['tool' => $tool, 'connection' => $connection];
}

it('registers the query_database tool and runs a SELECT', function (): void {
    $connection = new RecordingConnection(rows: [['id' => 1, 'name' => 'Alice']]);

    $definition = QueryDatabaseTool::definition(new MarkoQueryConnection($connection));
    $result = $definition->handler->handle(['sql' => 'SELECT * FROM users']);

    expect($definition->name)->toBe('query_database')
        ->and($result['content'][0]['text'])->toContain('Alice')
        ->and($result['isError'] ?? false)->toBeFalse();
});

it('runs every read inside a read-only transaction that is always rolled back', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool([['id' => 1]]);

    $tool->handle(['sql' => 'SELECT * FROM users']);

    expect($connection->statements)->toBe([
        'execute: BEGIN READ ONLY',
        'query: SELECT * FROM users',
        'execute: ROLLBACK',
    ]);
});

it('rolls the read-only transaction back when the read fails', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool(
        queryFailure: new RuntimeException('cannot execute DELETE in a read-only transaction'),
    );

    $result = $tool->handle(['sql' => 'SELECT 1']);

    expect($result['isError'])->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('read-only transaction')
        ->and($connection->statements)->toBe([
            'execute: BEGIN READ ONLY',
            'query: SELECT 1',
            'execute: ROLLBACK',
        ]);
});

it('enforces a SELECT/WITH/SHOW/EXPLAIN/DESCRIBE prefix allowlist', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => 'INSERT INTO users VALUES (1)']);

    expect($result['content'][0]['text'])->toContain('not permitted')
        ->and($result['isError'] ?? false)->toBeTrue()
        ->and($connection->statements)->toBe([]);
});

it('rejects the read-only bypass payloads from issue #378 without sending them to the database', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted')
        ->and($connection->statements)->toBe([]);
})->with([
    'semicolon hidden by a quote inside a block comment' => "SELECT 1 /* ' */ ; DELETE FROM users; /* ' */",
    'semicolon hidden by a quote inside a line comment' => "SELECT 1 -- '\n; DROP TABLE users; -- '",
    'semicolon hidden by a quote inside a hash comment' => "SELECT 1 # '\n; DROP TABLE users; # '",
    'data-modifying CTE (DELETE)' => 'WITH d AS (DELETE FROM users RETURNING *) SELECT * FROM d',
    'data-modifying CTE (INSERT)' => "WITH i AS (INSERT INTO users (name) VALUES ('x') RETURNING *) SELECT * FROM i",
    'data-modifying CTE (UPDATE)' => "WITH u AS (UPDATE users SET name = 'x' RETURNING *) SELECT * FROM u",
    'data-modifying CTE (MERGE)' => 'WITH m AS (MERGE INTO users USING src ON true WHEN MATCHED THEN DELETE) SELECT 1',
    'SELECT INTO OUTFILE' => "SELECT * FROM users INTO OUTFILE '/tmp/users.csv'",
    'EXPLAIN ANALYZE of a DELETE' => 'EXPLAIN ANALYZE DELETE FROM users',
    'MySQL executable comment' => 'SELECT 1 /*!50000 ; DELETE FROM users */',
    'MySQL double-dash without a space is not a comment' => 'SELECT 1 --1; DELETE FROM users',
    'MySQL backslash-escaped quote' => "SELECT 'a\\'' ; DELETE FROM users; -- '",
    'PostgreSQL dollar-quoted string' => "SELECT \$\$'\$\$; DELETE FROM users; -- '",
    'MySQL backtick identifier' => "SELECT 1 AS `'`; DELETE FROM users; -- '",
    'unterminated block comment' => 'SELECT 1 /* ; DELETE FROM users',
    'unterminated string' => "SELECT 'abc; DELETE FROM users",
    'side-effecting dblink_exec' => "SELECT dblink_exec('host=x', 'DELETE FROM users')",
    'quoted side-effecting function name' => "SELECT \"pg_read_file\"('/etc/passwd')",
    'setval' => "SELECT setval('users_id_seq', 1)",
    'leading comment hiding the real statement' => '/* SELECT */ DELETE FROM users',
]);

it('rejects a stacked statement that starts with SELECT', function (): void {
    ['tool' => $tool] = makeQueryTool();

    $result = $tool->handle(['sql' => 'SELECT 1; DELETE FROM users']);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted');
});

it('allows a single SELECT statement with a trailing semicolon', function (): void {
    ['tool' => $tool] = makeQueryTool([['id' => 1]]);

    $result = $tool->handle(['sql' => 'SELECT 1;']);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('id');
});

it('does not treat a semicolon or keyword inside a string literal as a statement separator', function (): void {
    ['tool' => $tool] = makeQueryTool([['val' => 'hello; delete world']]);

    $result = $tool->handle(['sql' => "SELECT 'hello; delete world' AS val -- a trailing comment"]);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])->toContain('val');
});

it('allows read-only CTEs and columns whose names only contain a write keyword', function (): void {
    ['tool' => $tool] = makeQueryTool([['id' => 1]]);

    $result = $tool->handle([
        'sql' => 'WITH recent AS (SELECT id, updated_at, deleted_at FROM users) SELECT * FROM recent',
    ]);

    expect($result['isError'] ?? false)->toBeFalse();
});

it('rejects writes when the server config does not enable them, even with allowWrite and confirm', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool([['affected' => 1]]);

    $result = $tool->handle([
        'sql' => 'DELETE FROM users WHERE id = 1',
        'allowWrite' => true,
        'confirm' => true,
    ]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])
        ->toContain('mcp.database.allow_writes')
        ->toContain('MCP_ALLOW_WRITES')
        ->and($connection->statements)->toBe([]);
});

it('does not advertise allowWrite or confirm when writes are disabled', function (): void {
    $definition = QueryDatabaseTool::definition(new MarkoQueryConnection(new RecordingConnection()));

    expect($definition->inputSchema['properties'])->not->toHaveKeys(['allowWrite', 'confirm'])
        ->and($definition->description)->toContain('Read-only');
});

it('advertises allowWrite and confirm when writes are enabled by the server config', function (): void {
    $definition = QueryDatabaseTool::definition(new MarkoQueryConnection(new RecordingConnection()), true);

    expect($definition->inputSchema['properties'])->toHaveKeys(['allowWrite', 'confirm']);
});

it('requires confirm when writes are enabled and allowWrite is set', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool(writesEnabled: true);

    $result = $tool->handle(['sql' => 'DELETE FROM users WHERE id = 1', 'allowWrite' => true]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('confirm=true')
        ->and($connection->statements)->toBe([]);
});

it('still runs reads read-only when writes are enabled but allowWrite is not set', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool(writesEnabled: true);

    $result = $tool->handle(['sql' => 'DELETE FROM users WHERE id = 1']);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted')
        ->and($connection->statements)->toBe([]);
});

it('runs a write unguarded with a loud warning when config and both flags allow it', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool([['affected' => 1]], writesEnabled: true);

    $result = $tool->handle([
        'sql' => 'DELETE FROM users WHERE id = 1',
        'allowWrite' => true,
        'confirm' => true,
    ]);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($result['content'][0]['text'])
        ->toContain('WRITE OPERATION')
        ->toContain('affected')
        ->and($connection->statements)->toBe(['query: DELETE FROM users WHERE id = 1']);
});

it('propagates database errors from a write as an error result', function (): void {
    ['tool' => $tool] = makeQueryTool(
        writesEnabled: true,
        queryFailure: new RuntimeException('duplicate key'),
    );

    $result = $tool->handle([
        'sql' => 'INSERT INTO users VALUES (1)',
        'allowWrite' => true,
        'confirm' => true,
    ]);

    expect($result['content'][0]['text'])->toContain('ERROR: duplicate key')
        ->and($result['isError'] ?? false)->toBeTrue();
});

it('still runs ordinary reads with plain comments and string literals', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool([['id' => 1]]);

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeFalse()
        ->and($connection->statements)->toContain("query: $sql");
})->with([
    'join with plain and trailing comments' => 'SELECT u.id /* plain */ FROM users u JOIN posts p ON p.user_id = u.id -- trailing',
    'write keywords inside strings' => "SELECT id FROM audit WHERE action = 'update' OR kind = 'insert'",
    'forbidden function name without a call' => "SELECT 'the nextval of things'",
    'common table expression' => 'WITH recent AS (SELECT id FROM users) SELECT id FROM recent',
    'plain dollar-quoted body' => 'SELECT $$plain text$$',
    'ampersand inside a string' => "SELECT 'R&D'",
]);

it('rejects a statement with a nested block comment', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])
        ->toContain('not permitted')
        ->toContain('nested block comment')
        ->and($connection->statements)->toBe([]);
})->with([
    'nested comment hiding a file read' => "SELECT 1 /* /* */ ' */ , pg_read_file('/etc/passwd') -- '",
    'nested comment hiding stacked statements' => "SELECT 1 /* /* */ ' */ ; COMMIT; DELETE FROM users -- '",
]);

it('rejects MariaDB executable comments', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])
        ->toContain('not permitted')
        ->toContain('executable comment')
        ->and($connection->statements)->toBe([]);
})->with([
    'M! into outfile' => "SELECT 1 /*M! INTO OUTFILE '/tmp/x' */",
    'M! with version' => "SELECT 1 /*M!100000 INTO OUTFILE '/tmp/x' */",
    'M! load_file' => "SELECT 1 /*M! , load_file('/etc/passwd') */",
    'lowercase m!' => "SELECT 1 /*m! , load_file('/etc/passwd') */",
]);

it('rejects Unicode escaped identifiers and strings', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])
        ->toContain('not permitted')
        ->toContain('Unicode escape')
        ->and($connection->statements)->toBe([]);
})->with([
    'escaped function name' => 'SELECT U&"pg\005Fread_file"(\'/etc/passwd\')',
    'escaped string' => 'SELECT u&\'\0041\'',
]);

it('ends a PostgreSQL line comment at a carriage return', function (): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => "SELECT 1 -- x\r, pg_read_file('/etc/passwd')"]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted')
        ->and($connection->statements)->toBe([]);
});

it('recognises PostgreSQL dollar-quote tags with non-ASCII letters', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted')
        ->and($connection->statements)->toBe([]);
})->with([
    'accented tag' => "SELECT \$é\$ ' \$é\$ , pg_read_file('/etc/passwd') -- '",
    'CJK tag' => "SELECT \$日\$ ' \$日\$ , pg_read_file('/etc/passwd') -- '",
]);

it('rejects a forbidden function call carried inside a string literal', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])
        ->toContain('not permitted')
        ->toContain('inside a string literal')
        ->and($connection->statements)->toBe([]);
})->with([
    'single-quoted argument' => "SELECT ext_run_query('select pg_read_file(''/etc/passwd'')')",
    'dollar-quoted argument' => "SELECT ext_run_query(\$\$select pg_read_file('/etc/passwd')\$\$)",
]);

it('rejects advisory lock, directory listing, sleep and query-evaluating functions', function (
    string $sql,
): void {
    ['tool' => $tool, 'connection' => $connection] = makeQueryTool();

    $result = $tool->handle(['sql' => $sql]);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('not permitted')
        ->and($connection->statements)->toBe([]);
})->with([
    'session advisory lock' => 'SELECT pg_try_advisory_lock(1)',
    'log directory listing' => 'SELECT pg_ls_logdir()',
    'pg_sleep' => 'SELECT pg_sleep(100000)',
    'MySQL sleep' => 'SELECT sleep(100)',
    'MySQL benchmark' => "SELECT benchmark(1000000, md5('x'))",
    'query_to_xml' => "SELECT query_to_xml('select pg_read_file(''/etc/passwd'')', true, false, '')",
    'query_to_xml with concatenation' => "SELECT query_to_xml('select pg_' || 'read_file(''/etc/passwd'')', true, false, '')",
    'ts_stat' => "SELECT ts_stat('select 1')",
    'crosstab' => "SELECT crosstab('select 1')",
    'adminpack file write' => "SELECT pg_file_write('/tmp/x', 'y', false)",
    'replication slot' => "SELECT pg_create_physical_replication_slot('s')",
]);

/**
 * Runs the statement through the tool in a fresh PHP process whose PCRE engine cannot match anything: JIT is off
 * and the backtrack limit is 3. A process of its own is the only reliable way to force a regex failure. PHP keeps
 * every compiled pattern for the life of the process, and a pattern the test run already compiled with JIT ignores
 * a later ini_set() of pcre.jit and pcre.backtrack_limit, so an in-process override reaches the failure path only
 * when the test runs alone.
 *
 * @return array{result: array{content: list<array{text: string}>, isError?: bool}, statements: list<string>}
 */
function queryUnderFailingRegexEngine(
    string $sql,
): array {
    $script = <<<'PHP'
        require $argv[1];
        $connection = new Marko\Mcp\Tests\Fixtures\RecordingConnection();
        $tool = Marko\Mcp\Tools\Runtime\QueryDatabaseTool::definition(
            new Marko\Mcp\Tools\Runtime\Adapters\MarkoQueryConnection($connection),
        )->handler;

        echo json_encode(['result' => $tool->handle(['sql' => $argv[2]]), 'statements' => $connection->statements]);
        PHP;
    $environment = array_filter(
        getenv(),
        fn (string $name): bool => ! in_array($name, ['PARATEST', 'TEST_TOKEN', 'UNIQUE_TEST_TOKEN'], true)
            && ! str_starts_with($name, 'PEST_PARALLEL'),
        ARRAY_FILTER_USE_KEY,
    );
    $process = proc_open(
        [PHP_BINARY, '-d', 'pcre.jit=0', '-d', 'pcre.backtrack_limit=3', '-r', $script, __DIR__ . '/../../../../../../vendor/autoload.php', $sql],
        [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
        $pipes,
        null,
        $environment,
    );
    $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
    proc_close($process);
    $decoded = json_decode($output, true);

    expect($decoded)->toBeArray($output);

    return $decoded;
}

it('refuses the query when the read-check pattern fails, in any run order', function (
    string $sql,
): void {
    ['result' => $result, 'statements' => $statements] = queryUnderFailingRegexEngine($sql);

    expect($result['isError'] ?? false)->toBeTrue()
        ->and($result['content'][0]['text'])->toContain('regular expression engine failed')
        ->and($statements)->toBe([]);
})->with([
    'dollar-quote tag pattern' => "SELECT \$\$ ' \$\$ ; DELETE FROM users; -- '",
    'forbidden function pattern' => 'SELECT 1 FROM users WHERE dblink_exec (1) AND x = 1',
]);
