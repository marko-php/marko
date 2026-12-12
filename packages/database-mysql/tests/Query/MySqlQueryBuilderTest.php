<?php

declare(strict_types=1);

namespace Marko\Database\MySql\Tests\Query;

use Marko\Core\Path\ProjectPaths;
use Marko\Database\Config\DatabaseConfig;
use Marko\Database\Exceptions\InvalidColumnException;
use Marko\Database\Exceptions\UnionShapeMismatchException;
use Marko\Database\MySql\Connection\MySqlConnection;
use Marko\Database\MySql\Query\MySqlQueryBuilder;
use Marko\Database\Query\QueryBuilderInterface;
use PDO;
use ReflectionClass;
use SortDirection;

function createQueryBuilderTestConfig(): DatabaseConfig
{
    $tempDir = sys_get_temp_dir() . '/marko_mysql_qb_' . bin2hex(random_bytes(8));
    mkdir($tempDir . '/config', recursive: true);
    file_put_contents(
        $tempDir . '/config/database.php',
        '<?php return ' . var_export([
            'driver' => 'mysql',
            'host' => 'localhost',
            'port' => 3306,
            'database' => 'test',
            'username' => 'root',
            'password' => '',
        ], true) . ';',
    );

    $paths = new ProjectPaths($tempDir);
    $config = new DatabaseConfig($paths);

    unlink($tempDir . '/config/database.php');
    rmdir($tempDir . '/config');
    rmdir($tempDir);

    return $config;
}

describe('MySqlQueryBuilder', function (): void {
    beforeEach(function (): void {
        $config = createQueryBuilderTestConfig();

        // Create a testable connection with SQLite for testing
        $this->connection = new class ($config) extends MySqlConnection
        {
            private ?PDO $testPdo = null;

            protected function createPdo(
                string $dsn,
                string $username,
                string $password,
                array $options,
            ): PDO {
                $this->testPdo = new PDO(
                    'sqlite::memory:',
                    options: array_diff_key($options, [PDO\Mysql::ATTR_INIT_COMMAND => true]),
                );
                // Create test tables using SQLite syntax
                $this->testPdo->exec(
                    'CREATE TABLE users (id INTEGER PRIMARY KEY AUTOINCREMENT, name TEXT, email TEXT, status TEXT)',
                );
                $this->testPdo->exec(
                    'CREATE TABLE posts (id INTEGER PRIMARY KEY AUTOINCREMENT, user_id INTEGER, title TEXT, content TEXT)',
                );
                $this->testPdo->exec(
                    'CREATE TABLE comments (id INTEGER PRIMARY KEY AUTOINCREMENT, post_id INTEGER, body TEXT)',
                );

                // Seed some data
                $this->testPdo->exec(
                    "INSERT INTO users (name, email, status) VALUES ('Alice', 'alice@example.com', 'active')",
                );
                $this->testPdo->exec(
                    "INSERT INTO users (name, email, status) VALUES ('Bob', 'bob@example.com', 'inactive')",
                );
                $this->testPdo->exec(
                    "INSERT INTO users (name, email, status) VALUES ('Charlie', 'charlie@example.com', 'active')",
                );

                $this->testPdo->exec(
                    "INSERT INTO posts (user_id, title, content) VALUES (1, 'First Post', 'Hello World')",
                );
                $this->testPdo->exec(
                    "INSERT INTO posts (user_id, title, content) VALUES (1, 'Second Post', 'More content')",
                );
                $this->testPdo->exec(
                    "INSERT INTO posts (user_id, title, content) VALUES (2, 'Bobs Post', 'Bobs content')",
                );

                return $this->testPdo;
            }

            public function lastInsertId(): int
            {
                return (int) $this->testPdo->lastInsertId();
            }
        };

        $this->connection->connect();
        $this->builder = new MySqlQueryBuilder($this->connection);
    });

    it('implements QueryBuilderInterface', function (): void {
        expect($this->builder)->toBeInstanceOf(QueryBuilderInterface::class);
    });

    it('quotes identifiers with backticks', function (): void {
        $builder = new MySqlQueryBuilder($this->connection);

        // Test the quoteIdentifier method via reflection (protected method)
        $reflection = new ReflectionClass($builder);
        $method = $reflection->getMethod('quoteIdentifier');

        expect($method->invoke($builder, 'users'))
            ->toBe('`users`')
            ->and($method->invoke($builder, 'table.column'))->toBe('`table`.`column`')
            ->and($method->invoke($builder, 'column'))->toBe('`column`');
    });

    it('builds SELECT queries with column selection', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('name', 'email')
            ->get();

        expect($results)
            ->toHaveCount(3)
            ->and($results[0])->toHaveKeys(['name', 'email'])
            ->and($results[0]['name'])->toBe('Alice');
    });

    it('builds WHERE clauses with parameter binding', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('name', 'email')
            ->where('status', '=', 'active')
            ->get();

        expect($results)
            ->toHaveCount(2)
            ->and($results[0]['name'])->toBe('Alice')
            ->and($results[1]['name'])->toBe('Charlie');
    });

    it('builds WHERE IN clauses correctly', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('name')
            ->whereIn('name', ['Alice', 'Charlie'])
            ->get();

        $names = array_column($results, 'name');
        expect($results)
            ->toHaveCount(2)
            ->and($names)->toContain('Alice')
            ->and($names)->toContain('Charlie');
    });

    it('builds JOIN clauses with proper syntax', function (): void {
        $results = $this->builder
            ->table('posts')
            ->select('posts.title', 'users.name')
            ->join('users', 'posts.user_id', '=', 'users.id')
            ->get();

        expect($results)
            ->toHaveCount(3)
            ->and($results[0])->toHaveKeys(['title', 'name']);
    });

    it('builds ORDER BY with ASC/DESC', function (): void {
        $resultsAsc = $this->builder
            ->table('users')
            ->select('name')
            ->orderBy('name', SortDirection::Ascending)
            ->get();

        expect($resultsAsc[0]['name'])
            ->toBe('Alice')
            ->and($resultsAsc[1]['name'])->toBe('Bob')
            ->and($resultsAsc[2]['name'])->toBe('Charlie');

        // Need a fresh builder for the second query
        $builder2 = new MySqlQueryBuilder($this->connection);
        $resultsDesc = $builder2
            ->table('users')
            ->select('name')
            ->orderBy('name', SortDirection::Descending)
            ->get();

        expect($resultsDesc[0]['name'])
            ->toBe('Charlie')
            ->and($resultsDesc[1]['name'])->toBe('Bob')
            ->and($resultsDesc[2]['name'])->toBe('Alice');
    });

    it('builds LIMIT and OFFSET clauses', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('name')
            ->orderBy('name', SortDirection::Ascending)
            ->limit(2)
            ->get();

        expect($results)
            ->toHaveCount(2)
            ->and($results[0]['name'])->toBe('Alice')
            ->and($results[1]['name'])->toBe('Bob');

        // Test with offset
        $builder2 = new MySqlQueryBuilder($this->connection);
        $resultsWithOffset = $builder2
            ->table('users')
            ->select('name')
            ->orderBy('name')
            ->limit(2)
            ->offset(1)
            ->get();

        expect($resultsWithOffset)
            ->toHaveCount(2)
            ->and($resultsWithOffset[0]['name'])->toBe('Bob')
            ->and($resultsWithOffset[1]['name'])->toBe('Charlie');
    });

    it('builds INSERT statements with parameter binding', function (): void {
        $id = $this->builder
            ->table('users')
            ->insert([
                'name' => 'David',
                'email' => 'david@example.com',
                'status' => 'active',
            ]);

        expect($id)->toBeGreaterThan(0);

        // Verify the insert
        $builder2 = new MySqlQueryBuilder($this->connection);
        $result = $builder2
            ->table('users')
            ->where('name', '=', 'David')
            ->first();

        expect($result)
            ->not->toBeNull()
            ->and($result['email'])->toBe('david@example.com');
    });

    it('builds UPDATE statements with WHERE clause', function (): void {
        $affected = $this->builder
            ->table('users')
            ->where('name', '=', 'Alice')
            ->update(['status' => 'premium']);

        expect($affected)->toBe(1);

        // Verify the update
        $builder2 = new MySqlQueryBuilder($this->connection);
        $result = $builder2
            ->table('users')
            ->where('name', '=', 'Alice')
            ->first();

        expect($result['status'])->toBe('premium');
    });

    it('builds DELETE statements with WHERE clause', function (): void {
        $affected = $this->builder
            ->table('users')
            ->where('name', '=', 'Bob')
            ->delete();

        expect($affected)->toBe(1);

        // Verify the delete
        $builder2 = new MySqlQueryBuilder($this->connection);
        $count = $builder2
            ->table('users')
            ->count();

        expect($count)->toBe(2);
    });

    it('returns last insert ID after insert', function (): void {
        $id = $this->builder
            ->table('users')
            ->insert([
                'name' => 'Eve',
                'email' => 'eve@example.com',
                'status' => 'active',
            ]);

        expect($id)->toBe(4); // 3 existing + 1 new
    });

    it('returns affected row count after update/delete', function (): void {
        // Update multiple rows
        $affected = $this->builder
            ->table('users')
            ->where('status', '=', 'active')
            ->update(['status' => 'verified']);

        expect($affected)->toBe(2); // Alice and Charlie

        // Delete multiple rows
        $builder2 = new MySqlQueryBuilder($this->connection);
        $deleted = $builder2
            ->table('users')
            ->where('status', '=', 'verified')
            ->delete();

        expect($deleted)->toBe(2);
    });

    it('executes raw queries with parameter binding', function (): void {
        $results = $this->builder->raw(
            'SELECT name FROM users WHERE status = ?',
            ['active'],
        );

        $names = array_column($results, 'name');
        expect($results)
            ->toHaveCount(2)
            ->and($names)->toContain('Alice')
            ->and($names)->toContain('Charlie');
    });

    it('combines two queries with UNION producing deduplicated rows', function (): void {
        // Verify SQL output: backtick quoting and parenthesized UNION form
        $recordedSql = '';
        $recordedBindings = [];

        $recordingConnection = new class ($recordedSql, $recordedBindings) extends MySqlConnection
        {
            public function __construct(
                public string &$lastSql,
                public array &$lastBindings,
            ) {}

            public function connect(): void {}

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                $this->lastSql = $sql;
                $this->lastBindings = $bindings;

                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                return 0;
            }
        };

        $left = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name')
            ->where('status', '=', 'active');

        $right = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name')
            ->where('status', '=', 'inactive');

        $left->union($right)->get();

        expect($recordedSql)->toBe(
            '(SELECT `name` FROM `users` WHERE `status` = ?) UNION (SELECT `name` FROM `users` WHERE `status` = ?)',
        )
            ->and($recordedBindings)->toBe(['active', 'inactive']);
    });

    it(
        'throws UnionShapeMismatchException when the two queries select different numbers of columns',
        function (): void {
            $left = (new MySqlQueryBuilder($this->connection))
                ->table('users')
                ->select('name', 'email');

            $right = (new MySqlQueryBuilder($this->connection))
                ->table('users')
                ->select('name');

            expect(fn () => $left->union($right))
                ->toThrow(UnionShapeMismatchException::class);
        },
    );

    it('combines two queries with UNION ALL preserving duplicates', function (): void {
        $recordedSql = '';
        $recordedBindings = [];

        $recordingConnection = new class ($recordedSql, $recordedBindings) extends MySqlConnection
        {
            public function __construct(
                public string &$lastSql,
                public array &$lastBindings,
            ) {}

            public function connect(): void {}

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                $this->lastSql = $sql;
                $this->lastBindings = $bindings;

                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                return 0;
            }
        };

        $left = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name')
            ->where('status', '=', 'active');

        $right = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name')
            ->where('status', '=', 'inactive');

        $left->unionAll($right)->get();

        expect($recordedSql)->toBe(
            '(SELECT `name` FROM `users` WHERE `status` = ?) UNION ALL (SELECT `name` FROM `users` WHERE `status` = ?)',
        )
            ->and($recordedBindings)->toBe(['active', 'inactive']);
    });

    it('composes UNION with ORDER BY applied to the combined result', function (): void {
        $recordedSql = '';
        $recordingConnection = new class ($recordedSql) extends MySqlConnection
        {
            public function __construct(public string &$lastSql) {}

            public function connect(): void {}

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                $this->lastSql = $sql;

                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                return 0;
            }
        };

        $left = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name');

        $right = (new MySqlQueryBuilder($recordingConnection))
            ->table('admins')
            ->select('name');

        $left->union($right)->orderBy('name', SortDirection::Ascending)->get();

        expect($recordedSql)->toBe(
            '(SELECT `name` FROM `users`) UNION (SELECT `name` FROM `admins`) ORDER BY `name` ASC',
        );
    });

    it('composes UNION with LIMIT applied to the combined result', function (): void {
        $recordedSql = '';
        $recordingConnection = new class ($recordedSql) extends MySqlConnection
        {
            public function __construct(public string &$lastSql) {}

            public function connect(): void {}

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                $this->lastSql = $sql;

                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                return 0;
            }
        };

        $left = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name');

        $right = (new MySqlQueryBuilder($recordingConnection))
            ->table('admins')
            ->select('name');

        $left->union($right)->limit(5)->get();

        expect($recordedSql)->toBe(
            '(SELECT `name` FROM `users`) UNION (SELECT `name` FROM `admins`) LIMIT 5',
        );
    });

    it('parameterizes bindings from both sides of the UNION safely', function (): void {
        $recordedSql = '';
        $recordedBindings = [];

        $recordingConnection = new class ($recordedSql, $recordedBindings) extends MySqlConnection
        {
            public function __construct(
                public string &$lastSql,
                public array &$lastBindings,
            ) {}

            public function connect(): void {}

            public function query(
                string $sql,
                array $bindings = [],
            ): array {
                $this->lastSql = $sql;
                $this->lastBindings = $bindings;

                return [];
            }

            public function execute(
                string $sql,
                array $bindings = [],
            ): int {
                return 0;
            }
        };

        $left = (new MySqlQueryBuilder($recordingConnection))
            ->table('users')
            ->select('name')
            ->where('status', '=', 'active');

        $right = (new MySqlQueryBuilder($recordingConnection))
            ->table('admins')
            ->select('name')
            ->where('role', '=', 'superadmin');

        $left->union($right)->get();

        expect($recordedSql)->toBe(
            '(SELECT `name` FROM `users` WHERE `status` = ?) UNION (SELECT `name` FROM `admins` WHERE `role` = ?)',
        )
            ->and($recordedBindings)->toBe(['active', 'superadmin']);
    });

    it('returns distinct rows for a query that would otherwise duplicate due to joins', function (): void {
        // Alice has 2 posts; joining users to posts without DISTINCT yields duplicate user rows
        $withoutDistinct = (new MySqlQueryBuilder($this->connection))
            ->table('users')
            ->select('users.name')
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->where('users.name', '=', 'Alice')
            ->get();

        expect($withoutDistinct)->toHaveCount(2); // duplicated

        $withDistinct = (new MySqlQueryBuilder($this->connection))
            ->table('users')
            ->select('users.name')
            ->join('posts', 'users.id', '=', 'posts.user_id')
            ->where('users.name', '=', 'Alice')
            ->distinct()
            ->get();

        expect($withDistinct)
            ->toHaveCount(1)
            ->and($withDistinct[0]['name'])->toBe('Alice');
    });

    it('quotes both the column and the alias using driver-specific identifier quoting', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('users.name as author_name')
            ->get();

        expect($results)->toHaveCount(3)
            ->and($results[0])->toHaveKey('author_name')
            ->and($results[0]['author_name'])->toBe('Alice');
    });

    it('returns rows keyed by alias when a select uses an alias', function (): void {
        $results = $this->builder
            ->table('users')
            ->select('name as author_name', 'email as contact')
            ->where('status', '=', 'active')
            ->get();

        expect($results)->toHaveCount(2)
            ->and($results[0])->toHaveKeys(['author_name', 'contact'])
            ->and(array_key_exists('name', $results[0]))->toBeFalse()
            ->and(array_key_exists('email', $results[0]))->toBeFalse()
            ->and($results[0]['author_name'])->toBe('Alice')
            ->and($results[0]['contact'])->toBe('alice@example.com');
    });

    describe('selectRaw', function (): void {
        it('selectRaw appends the expression to the SELECT list after regular columns', function (): void {
            $results = $this->builder
                ->table('users')
                ->select('name')
                ->selectRaw("'static' AS extra")
                ->get();

            expect($results)->toHaveCount(3)
                ->and($results[0])->toHaveKeys(['name', 'extra'])
                ->and($results[0]['extra'])->toBe('static');
        });

        it(
            'selectRaw alone (no prior select call) emits "SELECT *, <expression>" preserving the default *',
            function (): void {
                $recordedSql = '';
                $recordingConnection = new class ($recordedSql) extends MySqlConnection
                {
                    public function __construct(public string &$lastSql) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastSql = $sql;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->selectRaw('1 AS one')
                    ->get();

                expect($recordedSql)->toBe('SELECT *, 1 AS one FROM `users`');
            },
        );

        it(
            'selectRaw can be called multiple times; expressions appear in call order in the SELECT list',
            function (): void {
                $recordedSql = '';
                $recordingConnection = new class ($recordedSql) extends MySqlConnection
                {
                    public function __construct(public string &$lastSql) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastSql = $sql;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->select('name')
                    ->selectRaw('1 AS first')
                    ->selectRaw('2 AS second')
                    ->get();

                expect($recordedSql)->toBe('SELECT `name`, 1 AS first, 2 AS second FROM `users`');
            },
        );

        it(
            'selectRaw together with select() emits select() columns first then selectRaw expressions',
            function (): void {
                $recordedSql = '';
                $recordingConnection = new class ($recordedSql) extends MySqlConnection
                {
                    public function __construct(public string &$lastSql) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastSql = $sql;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->select('name', 'email')
                    ->selectRaw('1 AS computed')
                    ->get();

                expect($recordedSql)->toBe('SELECT `name`, `email`, 1 AS computed FROM `users`');
            },
        );

        it(
            'selectRaw with bindings places the bindings BEFORE WHERE bindings in the compiled bindings array',
            function (): void {
                $recordedBindings = [];
                $recordingConnection = new class ($recordedBindings) extends MySqlConnection
                {
                    public function __construct(public array &$lastBindings) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastBindings = $bindings;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->selectRaw('? AS val', [42])
                    ->where('status', '=', 'active')
                    ->get();

                expect($recordedBindings)->toBe([42, 'active']);
            },
        );

        it('selectRaw bindings from multiple calls concatenate in call order', function (): void {
            $recordedBindings = [];
            $recordingConnection = new class ($recordedBindings) extends MySqlConnection
            {
                public function __construct(public array &$lastBindings) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastBindings = $bindings;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->selectRaw('? AS first', [1])
                ->selectRaw('? AS second', [2])
                ->get();

            expect($recordedBindings)->toBe([1, 2]);
        });

        it(
            'running ->get() twice on the same builder produces identical SQL and bindings (no mutation of internal raw state)',
            function (): void {
                $sqls = [];
                $bindingsList = [];
                $recordingConnection = new class ($sqls, $bindingsList) extends MySqlConnection
                {
                    public function __construct(
                        public array &$sqls,
                        public array &$bindingsList,
                    ) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->sqls[] = $sql;
                        $this->bindingsList[] = $bindings;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                $builder = (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->selectRaw('? AS val', [99])
                    ->where('status', '=', 'active');

                $builder->get();
                $builder->get();

                expect($sqls[0])->toBe($sqls[1])
                    ->and($bindingsList[0])->toBe($bindingsList[1]);
            },
        );

        it('selectRaw throws InvalidColumnException when the expression contains a semicolon', function (): void {
            expect(fn () => $this->builder->selectRaw('1; DROP TABLE users'))
                ->toThrow(InvalidColumnException::class);
        });

        it(
            'selectRaw throws InvalidColumnException when the expression contains a -- comment marker',
            function (): void {
                expect(fn () => $this->builder->selectRaw('1 -- comment'))
                    ->toThrow(InvalidColumnException::class);
            },
        );

        it(
            'selectRaw throws InvalidColumnException when the expression contains a /* or */ block-comment marker',
            function (): void {
                expect(fn () => $this->builder->selectRaw('/* comment */ 1'))
                    ->toThrow(InvalidColumnException::class);
            },
        );

        it('selectRaw throws InvalidColumnException when the expression contains a backtick', function (): void {
            expect(fn () => $this->builder->selectRaw('`name`'))
                ->toThrow(InvalidColumnException::class);
        });

        it('selectRaw returns the builder for fluent chaining', function (): void {
            $result = $this->builder->selectRaw('1 AS one');
            expect($result)->toBe($this->builder);
        });
    });

    describe('whereRaw', function (): void {
        it(
            'whereRaw appends the expression to the WHERE clause AND-combined with other conditions',
            function (): void {
                $results = $this->builder
                    ->table('users')
                    ->select('name')
                    ->where('status', '=', 'active')
                    ->whereRaw("name != 'Bob'")
                    ->get();

                $names = array_column($results, 'name');
                expect($results)->toHaveCount(2)
                    ->and($names)->toContain('Alice')
                    ->and($names)->toContain('Charlie');
            },
        );

        it('whereRaw used alone (no prior where) emits "WHERE <expression>" with no leading AND', function (): void {
            $recordedSql = '';
            $recordingConnection = new class ($recordedSql) extends MySqlConnection
            {
                public function __construct(public string &$lastSql) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastSql = $sql;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->whereRaw('status = ?', ['active'])
                ->get();

            expect($recordedSql)->toBe('SELECT * FROM `users` WHERE status = ?');
        });

        it('whereRaw can be called multiple times; expressions appear in call order, AND-combined', function (): void {
            $recordedSql = '';
            $recordingConnection = new class ($recordedSql) extends MySqlConnection
            {
                public function __construct(public string &$lastSql) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastSql = $sql;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->whereRaw('status = ?', ['active'])
                ->whereRaw('name != ?', ['Bob'])
                ->get();

            expect($recordedSql)->toBe('SELECT * FROM `users` WHERE (status = ?) AND (name != ?)');
        });

        it(
            'whereRaw together with where() emits the regular where condition first then the raw expression, AND-combined',
            function (): void {
                $recordedSql = '';
                $recordingConnection = new class ($recordedSql) extends MySqlConnection
                {
                    public function __construct(public string &$lastSql) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastSql = $sql;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->where('status', '=', 'active')
                    ->whereRaw('name != ?', ['Bob'])
                    ->get();

                expect($recordedSql)->toBe('SELECT * FROM `users` WHERE `status` = ? AND (name != ?)');
            },
        );

        it(
            'whereRaw with bindings places its bindings in the WHERE position of the bindings array (after selectRaw bindings, after regular where bindings if both exist)',
            function (): void {
                $recordedBindings = [];
                $recordingConnection = new class ($recordedBindings) extends MySqlConnection
                {
                    public function __construct(public array &$lastBindings) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastBindings = $bindings;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->selectRaw('? AS sel', ['sel_val'])
                    ->where('status', '=', 'active')
                    ->whereRaw('name != ?', ['Bob'])
                    ->get();

                expect($recordedBindings)->toBe(['sel_val', 'active', 'Bob']);
            },
        );

        it('whereRaw bindings from multiple calls concatenate in call order', function (): void {
            $recordedBindings = [];
            $recordingConnection = new class ($recordedBindings) extends MySqlConnection
            {
                public function __construct(public array &$lastBindings) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastBindings = $bindings;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->whereRaw('a = ?', [1])
                ->whereRaw('b = ?', [2])
                ->get();

            expect($recordedBindings)->toBe([1, 2]);
        });

        it('count() honors whereRaw conditions (filtered count, not full-table count)', function (): void {
            $count = $this->builder
                ->table('users')
                ->whereRaw("status = 'active'")
                ->count();

            expect($count)->toBe(2);
        });

        it('min() / max() / sum() / avg() honor whereRaw conditions', function (): void {
            $min = (new MySqlQueryBuilder($this->connection))
                ->table('users')
                ->whereRaw("status = 'active'")
                ->min('id');

            $max = (new MySqlQueryBuilder($this->connection))
                ->table('users')
                ->whereRaw("status = 'active'")
                ->max('id');

            expect($min)->toBe(1)
                ->and($max)->toBe(3);
        });

        it('whereRaw throws InvalidColumnException when the expression contains a semicolon', function (): void {
            expect(fn () => $this->builder->whereRaw('1; DROP TABLE users'))
                ->toThrow(InvalidColumnException::class);
        });

        it(
            'whereRaw throws InvalidColumnException when the expression contains a -- comment marker',
            function (): void {
                expect(fn () => $this->builder->whereRaw('1 -- comment'))
                    ->toThrow(InvalidColumnException::class);
            },
        );

        it(
            'whereRaw throws InvalidColumnException when the expression contains a /* or */ block-comment marker',
            function (): void {
                expect(fn () => $this->builder->whereRaw('/* comment */ 1'))
                    ->toThrow(InvalidColumnException::class);
            },
        );

        it('whereRaw throws InvalidColumnException when the expression contains a backtick', function (): void {
            expect(fn () => $this->builder->whereRaw('`name` = ?', ['Alice']))
                ->toThrow(InvalidColumnException::class);
        });

        it('whereRaw returns the builder for fluent chaining', function (): void {
            $result = $this->builder->whereRaw('1 = 1');
            expect($result)->toBe($this->builder);
        });
    });

    describe('selectRaw and whereRaw combined', function (): void {
        it(
            'selectRaw and whereRaw used together produce bindings in [select-bindings..., where-bindings...] order in the final bindings array',
            function (): void {
                $recordedBindings = [];
                $recordingConnection = new class ($recordedBindings) extends MySqlConnection
                {
                    public function __construct(public array &$lastBindings) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastBindings = $bindings;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->selectRaw('? AS sel', ['sel_val'])
                    ->whereRaw('status = ?', ['active'])
                    ->get();

                expect($recordedBindings)->toBe(['sel_val', 'active']);
            },
        );

        it(
            'selectRaw and whereRaw flow correctly through compileSubquery() when this builder is used as a UNION right-hand side',
            function (): void {
                $recordedSql = '';
                $recordedBindings = [];
                $recordingConnection = new class ($recordedSql, $recordedBindings) extends MySqlConnection
                {
                    public function __construct(
                        public string &$lastSql,
                        public array &$lastBindings,
                    ) {}

                    public function connect(): void {}

                    public function query(
                        string $sql,
                        array $bindings = [],
                    ): array {
                        $this->lastSql = $sql;
                        $this->lastBindings = $bindings;

                        return [];
                    }

                    public function execute(
                        string $sql,
                        array $bindings = [],
                    ): int {
                        return 0;
                    }
                };

                $left = (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->select('name');

                $right = (new MySqlQueryBuilder($recordingConnection))
                    ->table('users')
                    ->select('name')
                    ->selectRaw('? AS sel', ['sel_val'])
                    ->whereRaw('status = ?', ['active']);

                $left->union($right)->get();

                expect($recordedSql)->toContain('? AS sel')
                    ->and($recordedSql)->toContain('status = ?')
                    ->and($recordedBindings)->toBe(['sel_val', 'active']);
            },
        );
    });

    describe('orderByRaw compilation', function (): void {
        it('compiles a raw ORDER BY expression with the given direction', function (): void {
            $recordedSql = '';
            $recordingConnection = new class ($recordedSql) extends MySqlConnection
            {
                public function __construct(public string &$lastSql) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastSql = $sql;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->select('name')
                ->orderByRaw('LENGTH(name)', SortDirection::Descending)
                ->get();

            expect($recordedSql)->toBe('SELECT `name` FROM `users` ORDER BY LENGTH(name) DESC');
        });

        it('defaults direction to ASC when omitted', function (): void {
            $recordedSql = '';
            $recordingConnection = new class ($recordedSql) extends MySqlConnection
            {
                public function __construct(public string &$lastSql) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastSql = $sql;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->select('name')
                ->orderByRaw('LENGTH(name)')
                ->get();

            expect($recordedSql)->toBe('SELECT `name` FROM `users` ORDER BY LENGTH(name) ASC');
        });

        it('preserves call order when mixing orderBy and orderByRaw', function (): void {
            $recordedSql = '';
            $recordingConnection = new class ($recordedSql) extends MySqlConnection
            {
                public function __construct(public string &$lastSql) {}

                public function connect(): void {}

                public function query(
                    string $sql,
                    array $bindings = [],
                ): array {
                    $this->lastSql = $sql;

                    return [];
                }

                public function execute(
                    string $sql,
                    array $bindings = [],
                ): int {
                    return 0;
                }
            };

            (new MySqlQueryBuilder($recordingConnection))
                ->table('users')
                ->select('name')
                ->orderBy('status', SortDirection::Ascending)
                ->orderByRaw('LENGTH(name)', SortDirection::Descending)
                ->get();

            expect($recordedSql)->toBe('SELECT `name` FROM `users` ORDER BY `status` ASC, LENGTH(name) DESC');
        });

        it('returns the builder for fluent chaining', function (): void {
            $result = $this->builder->orderByRaw('LENGTH(name)');
            expect($result)->toBe($this->builder);
        });
    });

    describe('orderByRaw denylist', function (): void {
        it('throws InvalidColumnException when the expression contains a semicolon', function (): void {
            expect(fn () => $this->builder->orderByRaw('name; DROP TABLE users'))
                ->toThrow(InvalidColumnException::class);
        });

        it('throws InvalidColumnException when the expression contains a -- comment marker', function (): void {
            expect(fn () => $this->builder->orderByRaw('name -- comment'))
                ->toThrow(InvalidColumnException::class);
        });

        it('throws InvalidColumnException when the expression contains a /* block-comment marker', function (): void {
            expect(fn () => $this->builder->orderByRaw('name /* comment */'))
                ->toThrow(InvalidColumnException::class);
        });

        it('throws InvalidColumnException when the expression contains a backtick', function (): void {
            expect(fn () => $this->builder->orderByRaw('`name`'))
                ->toThrow(InvalidColumnException::class);
        });
    });

    describe('having denylist (shared with raw helpers)', function (): void {
        it('throws InvalidColumnException when having() expression contains a backtick', function (): void {
            expect(fn () => $this->builder->having('`count` > ?', [5]))
                ->toThrow(InvalidColumnException::class);
        });
    });

    describe('# comment marker denylist', function (): void {
        it('rejects a # comment marker in every raw fragment', function (): void {
            $injected = "name = '' OR 1=1 #'";

            expect(fn () => $this->builder->whereRaw($injected))
                ->toThrow(InvalidColumnException::class)
                ->and(fn () => $this->builder->selectRaw('1 # comment'))
                ->toThrow(InvalidColumnException::class)
                ->and(fn () => $this->builder->having('COUNT(*) > 1 # comment'))
                ->toThrow(InvalidColumnException::class)
                ->and(fn () => $this->builder->orderByRaw('name # comment'))
                ->toThrow(InvalidColumnException::class);
        });
    });
});
