<?php

declare(strict_types=1);

$ciPath = dirname(__DIR__) . '/.github/workflows/ci.yml';
$nightlyPath = dirname(__DIR__) . '/.github/workflows/nightly.yml';
$ci = file_exists($ciPath) ? file_get_contents($ciPath) : '';
$nightly = file_exists($nightlyPath) ? file_get_contents($nightlyPath) : '';
$imagickCommit = '6e058f221ce6e51173608b99da6e47e45b621934';
$workflowJob = static function (string $workflow, string $job): string {
    $found = preg_match('/^  ' . preg_quote($job, '/') . ':\n(.*?)(?=^  \w[\w-]*:\n|\z)/ms', $workflow, $match);

    return $found === 1 ? $match[1] : '';
};

it('creates a CI workflow at .github/workflows/ci.yml', function () use ($ciPath): void {
    expect(file_exists($ciPath))->toBeTrue('.github/workflows/ci.yml must exist');
});

it('gates every pull request, not just those touching certain paths', function () use ($ci): void {
    // A paths: filter here would let a PR skip the gate entirely.
    $trigger = substr($ci, 0, (int) strpos($ci, 'jobs:'));

    expect($trigger)
        ->toContain('pull_request')
        ->not->toContain('paths:');
});

it('also runs on pushes to develop and main', function () use ($ci): void {
    expect($ci)
        ->toContain('branches:')
        ->toContain('- develop')
        ->toContain('- main');
});

it('runs tests, lint, and static analysis as separate jobs', function () use ($ci): void {
    expect($ci)
        ->toContain('name: Tests')
        ->toContain('name: Lint')
        ->toContain('name: Static analysis')
        ->toContain('composer test')
        ->toContain('phpcs --standard=phpcs.xml')
        ->toContain('php-cs-fixer fix --config=.php-cs-fixer.php --dry-run')
        ->toContain('composer phpstan');
});

it('runs docs:lint in the required Lint job on every pull request', function () use ($ci): void {
    $start = (int) strpos($ci, 'name: Lint');
    $lintJob = substr($ci, $start, (int) strpos($ci, 'name: Static analysis') - $start);

    expect($lintJob)->toContain('run: composer docs:lint');
});

it('runs the positional arguments check in the required Lint job', function () use ($ci, $workflowJob): void {
    expect($workflowJob($ci, 'lint'))
        ->toContain('name: Lint')
        // Still runs when an earlier lint step failed, so one run reports everything
        ->toMatch('/if: \$\{\{ !cancelled\(\) \}\}\n\s+run: composer rector:check\n/');
});

it('runs the release script unit tests in the lint job', function () use ($ci): void {
    $start = (int) strpos($ci, 'name: Lint');
    $lintJob = substr($ci, $start, (int) strpos($ci, 'name: Static analysis') - $start);

    expect($lintJob)->toContain('python3 -m unittest discover -s .github/scripts');
});

it('includes docs:lint in composer ci', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['scripts']['docs:lint'])->toBe(['php bin/docs-lint.php', 'php bin/docs-sidebar-lint.php'])
        ->and($composer['scripts']['ci'])->toContain('@docs:lint');
});

it(
    'defines a rector:check composer script that runs only the positional arguments rule as a dry run',
    function (): void {
        $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

        expect($composer['scripts'])->toHaveKey('rector:check')
            ->and($composer['scripts']['rector:check'])
            ->toStartWith('rector process ')
            ->toContain('--dry-run')
            // Rector's cache misses a change in the rule or in another file's signature
            ->toContain('--clear-cache')
            // Only this rule: CI has never run the stock rules over all of packages/
            ->toContain('--only=PositionalArgumentsRector');
    },
);

it('includes rector:check in composer ci', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['scripts']['ci'])->toContain('@rector:check');
});

it(
    'runs the integration-services group in its own job against postgres and redis services',
    function () use ($ci): void {
        $job = substr($ci, (int) strpos($ci, 'name: Integration'));

        expect($ci)->toContain('name: Integration')
            ->and($job)
            ->toContain('services:')
            ->toContain('image: mirror.gcr.io/library/postgres:17')
            ->toContain('image: mirror.gcr.io/library/redis:7')
            ->toContain('- 5432:5432')
            ->toContain('- 6379:6379')
            ->toContain('pdo_pgsql')
            ->toContain('DB_HOST: 127.0.0.1')
            ->toContain('REDIS_HOST: 127.0.0.1')
            ->toContain('run: composer test:integration');
    },
);

it('health-checks the integration services before running the suite', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)
        ->toContain('--health-cmd "pg_isready')
        ->toContain('--health-cmd "redis-cli ping"');
});

it('fails the integration job instead of skipping when services are unreachable', function () use ($ci): void {
    // Without this the job would go green with every case skipped.
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)->toContain("MARKO_INTEGRATION_REQUIRED: '1'");
});

it('runs a mysql service with a health check in the integration job', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)
        ->toContain('image: mirror.gcr.io/library/mysql:8.4')
        ->toContain('- 3306:3306')
        ->toContain('MYSQL_DATABASE: marko_test')
        ->toContain('--health-cmd "mysqladmin ping');
});

it('runs a rabbitmq service with a health check in the integration job', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)
        ->toContain('image: mirror.gcr.io/library/rabbitmq:4')
        ->toContain('- 5672:5672')
        ->toContain('MARKO_TEST_RABBITMQ_HOST: 127.0.0.1')
        ->toContain('MARKO_TEST_RABBITMQ_PORT: 5672');
});

it('checks rabbitmq only after the server has created its cookie', function (string $path): void {
    $config = (string) file_get_contents(dirname(__DIR__) . '/' . $path);

    expect($config)->toContain(
        'test -s /var/lib/rabbitmq/.erlang.cookie && rabbitmq-diagnostics -q check_port_connectivity',
    );
})->with([
    'ci.yml' => ['.github/workflows/ci.yml'],
    'compose.yml' => ['tests/Integration/compose.yml'],
]);

it('installs pdo_mysql alongside pdo_pgsql in the integration job', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)->toContain('extensions: sockets, pdo_pgsql, pdo_mysql');
});

it('installs the pgsql extension for the pub/sub driver in the integration job', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    // ext-pgsql (amphp/postgres) is not pdo_pgsql, and "pgsql" alone matches inside "pdo_pgsql"
    expect($job)->toContain('pdo_mysql, pgsql');
});

it(
    'points the pgsql driver integration tests at the postgres service with their own database',
    function () use ($ci): void {
        // The fixture suite drops marko_integration before every case, so the
        // driver tests need a database of their own, created before the run.
        $job = substr($ci, (int) strpos($ci, 'name: Integration'));
        $createdAt = strpos($job, 'createdb -U marko marko_test');
        $suiteAt = strpos($job, 'run: composer test:integration');

        expect($job)
            ->toContain('MARKO_TEST_PGSQL_HOST: 127.0.0.1')
            ->toContain('MARKO_TEST_PGSQL_PORT: 5432')
            ->toContain('MARKO_TEST_PGSQL_DATABASE: marko_test')
            ->toContain('MARKO_TEST_PGSQL_USERNAME: marko')
            ->toContain('MARKO_TEST_PGSQL_PASSWORD: marko')
            ->and($createdAt)->not->toBeFalse()
            ->and($createdAt)->toBeLessThan($suiteAt);
    },
);

it('runs the queue and session MySQL suites against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));
    $suites = [
        'packages/queue-database/tests/Integration/MySqlRoundTripTest.php',
        'packages/session-database/tests/Integration/MySql',
        'tests/Integration/App/QueueSessionTablesMySqlTest.php',
    ];

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            fn (string $step): bool => array_all($suites, str_contains($step, ?)),
        ))->toHaveCount(2);
})->issue(337);

it('runs the search MySQL suite against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            str_contains(?, 'packages/search/tests/Integration/MySql'),
        ))->toHaveCount(2);
})->issue(338);

it('runs the validation-database MySQL suite against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            str_contains(?, 'packages/validation-database/tests/Integration/MySql'),
        ))->toHaveCount(2);
})->issue(563);

it('runs the notification-database MySQL suite against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            str_contains(?, 'packages/notification-database/tests/Integration/MySql'),
        ))->toHaveCount(2);
})->issue(959);

it('runs the authentication-database MySQL suite against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            str_contains(?, 'packages/authentication-database/tests/Integration/MySql'),
        ))->toHaveCount(2);
})->issue(870);

it('runs the worker database MySQL suite against both MariaDB services', function () use ($ci): void {
    $steps = array_values(array_filter(
        preg_split('/\n(?=      - name: )/', $ci) ?: [],
        str_contains(?, 'MARKO_TEST_MYSQL_SERVER: mariadb'),
    ));

    expect($steps)->toHaveCount(2)
        ->and(array_filter(
            $steps,
            str_contains(?, 'tests/Integration/App/WorkerDatabaseMySqlTest.php'),
        ))->toHaveCount(2);
})->issue(858);

it('points the mysql driver integration tests at the mysql service', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    expect($job)
        ->toContain('MARKO_TEST_MYSQL_HOST: 127.0.0.1')
        ->toContain('MARKO_TEST_MYSQL_PORT: 3306')
        ->toContain('MARKO_TEST_MYSQL_DATABASE: marko_test')
        ->toContain('MARKO_TEST_MYSQL_USERNAME: root')
        ->toContain('MARKO_TEST_MYSQL_PASSWORD: marko');
});

it('defines every integration service in the local compose file', function (): void {
    $compose = (string) file_get_contents(dirname(__DIR__) . '/tests/Integration/compose.yml');
    $init = (string) file_get_contents(
        dirname(__DIR__) . '/tests/Integration/postgres-init/01-create-driver-test-database.sql',
    );

    expect($compose)
        ->toContain('image: postgres:17')
        ->toContain('image: mysql:8.4')
        ->toContain('image: redis:7')
        ->toContain('image: rabbitmq:4')
        ->toContain('MYSQL_DATABASE: marko_test')
        ->toContain('./postgres-init:/docker-entrypoint-initdb.d')
        ->and($init)->toContain('CREATE DATABASE marko_test');
});

it('exposes a composer test:integration script scoped to the integration-services group', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['scripts'])->toHaveKey('test:integration')
        ->and($composer['scripts']['test:integration'])->toContain('--group=integration-services')
        ->and($composer['scripts']['test'])->not->toContain('integration-services');
});

it('pins PHP 8.6 in every job', function () use ($ci): void {
    expect(substr_count($ci, "php-version: '8.6'"))->toBe(substr_count($ci, 'runs-on: ubuntu-latest'))
        ->and($ci)->not->toContain("php-version: '8.5'")
        ->and($ci)->toContain("name: Tests\n")
        ->and($ci)->not->toContain('strategy:')
        ->and($ci)->not->toContain('matrix:');
});

it('pins PHP 8.6 in every nightly job', function () use ($nightly): void {
    expect(substr_count($nightly, "php-version: '8.6'"))->toBe(substr_count($nightly, 'runs-on: ubuntu-latest'))
        ->and($nightly)->not->toContain("php-version: '8.5'")
        ->and($nightly)->not->toContain('strategy:')
        ->and($nightly)->not->toContain('matrix:');
});

it('has no separate PHP 8.6 test job', function () use ($ci): void {
    expect($ci)
        ->not->toContain('Tests (PHP 8.6)')
        ->not->toContain('test-php86');
});

it(
    'builds imagick from the pinned upstream commit in the jobs that run the unit suite',
    function () use ($ci, $nightly, $workflowJob, $imagickCommit): void {
        expect($workflowJob($ci, 'test'))
            ->toContain($imagickCommit)
            ->not->toContain(':imagick')
            ->and($workflowJob($nightly, 'destructive'))
            ->toContain($imagickCommit)
            ->not->toContain(':imagick');
    },
);

it(
    'installs the pgsql extension in the jobs that run the unit suite',
    function () use ($ci, $nightly, $workflowJob): void {
        expect($workflowJob($ci, 'test'))
            ->toContain('extensions: sockets, pgsql')
            ->and($workflowJob($nightly, 'destructive'))
            ->toContain('extensions: sockets, pgsql');
    },
);

it(
    'ignores only the imagick platform requirement, and only in jobs that run no unit tests',
    function () use ($ci, $nightly, $workflowJob): void {
        preg_match_all('/--ignore-platform-req=(\S+)/', $ci . $nightly, $matches);

        expect($matches[1])->not->toBeEmpty()
            ->and($matches[1])->each->toBe('ext-imagick')
            ->and($workflowJob($ci, 'test'))->not->toContain('--ignore-platform-req')
            ->and($workflowJob($nightly, 'destructive'))->not->toContain('--ignore-platform-req');
    },
);

it(
    'gives every job that installs dependencies either the imagick build or the imagick ignore',
    function () use ($ci, $nightly, $imagickCommit): void {
        $both = $ci . $nightly;

        expect(substr_count($both, $imagickCommit) + substr_count($both, '--ignore-platform-req=ext-imagick'))
            ->toBe(substr_count($both, 'ramsey/composer-install'));
    },
);

it('pins actions to a major version rather than a floating ref', function () use ($ci, $nightly): void {
    preg_match_all('/uses: (\S+)/', $ci . $nightly, $matches);

    expect($matches[1])->not->toBeEmpty()
        ->and($matches[1])->each->toMatch('/@v\d+$/');
});

it('runs the destructive group on a schedule instead of on every PR', function () use ($ci, $nightly): void {
    expect($nightly)
        ->toContain('schedule:')
        ->toContain('cron:')
        ->toContain('composer test:all')
        ->and($ci)->toContain('composer test')
        ->and($ci)->not->toContain('test:all');
});

it(
    'provides a redis service so the redis integration suites never silently skip',
    function () use ($ci, $nightly): void {
        $redisService = "    services:\n      # Redis integration suites (packages/cache-redis, packages/ratelimiter)\n"
            . "      # skip without a server; this keeps them running on every build.\n"
            . "      redis:\n        image: mirror.gcr.io/library/redis:7-alpine\n        ports:\n          - 6379:6379\n";

        expect($ci)->toContain("    name: Tests\n    runs-on: ubuntu-latest\n" . $redisService)
            ->and($nightly)->toContain($redisService);
    },
);

it(
    'pulls service images from the Google mirror, never rate-limited Docker Hub or ECR',
    function () use ($ci, $nightly): void {
        // Anonymous Docker Hub pulls on shared runners hit `toomanyrequests`, then the
        // ECR mirror answered `Data limit exceeded`; both fail jobs before a
        // single test runs. mirror.gcr.io mirrors the same official images.
        foreach (['ci.yml' => $ci, 'nightly.yml' => $nightly] as $workflow => $content) {
            preg_match_all('/^\s+image: (\S+)$/m', $content, $matches);

            expect($matches[1])->not->toBeEmpty("$workflow declares no service images")
                ->and($content)->not->toContain('ecr.aws');

            foreach ($matches[1] as $image) {
                expect($image)->toStartWith('mirror.gcr.io/library/', "$workflow pulls $image from another registry");
            }
        }
    },
);

it('installs the roadrunner binary in the nightly workflow', function () use ($nightly): void {
    // Without this, packages/roadrunner's end-to-end suite finds no `rr`
    // binary on the nightly runner and every one of its security-critical
    // isolation assertions silently skips, defeating the plan's own stated
    // mitigation of running "locally and nightly" — this assertion exists
    // so a future edit cannot quietly drop the step and reintroduce that.
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    $dependenciesInstalledAt = strpos($nightly, 'ramsey/composer-install');
    $binaryInstalledAt = strpos($nightly, 'vendor/bin/rr get-binary');
    $testsRunAt = strpos($nightly, 'composer test:all');

    expect($composer['require-dev'])->toHaveKey('spiral/roadrunner-cli')
        ->and($dependenciesInstalledAt)->not->toBeFalse()
        ->and($binaryInstalledAt)->not->toBeFalse()
        ->and($testsRunAt)->not->toBeFalse()
        ->and($binaryInstalledAt)->toBeGreaterThan($dependenciesInstalledAt)
        ->and($binaryInstalledAt)->toBeLessThan($testsRunAt)
        ->and($nightly)->toContain('GITHUB_TOKEN: ${{ github.token }}');
});

it('installs the roadrunner binary in the integration job before the suite runs', function () use ($ci): void {
    $job = substr($ci, (int) strpos($ci, 'name: Integration'));

    $dependenciesInstalledAt = strpos($job, 'ramsey/composer-install');
    $binaryInstalledAt = strpos($job, 'run: vendor/bin/rr get-binary');
    $suiteRunAt = strpos($job, 'run: composer test:integration');

    expect($dependenciesInstalledAt)->not->toBeFalse()
        ->and($binaryInstalledAt)->not->toBeFalse()
        ->and($suiteRunAt)->not->toBeFalse()
        ->and($binaryInstalledAt)->toBeGreaterThan($dependenciesInstalledAt)
        ->and($binaryInstalledAt)->toBeLessThan($suiteRunAt)
        ->and($job)->toContain('GITHUB_TOKEN: ${{ github.token }}');
});

it('exposes composer phpstan and composer ci scripts the workflow depends on', function (): void {
    $composer = json_decode(file_get_contents(dirname(__DIR__) . '/composer.json'), true);

    expect($composer['scripts'])->toHaveKey('phpstan')
        ->and($composer['scripts'])->toHaveKey('ci')
        ->and($composer['scripts']['ci'])->toContain('@test')
        ->and($composer['scripts']['ci'])->toContain('@phpstan');
});

it('excludes deliberately-unparseable fixtures from both linters', function (): void {
    // php-cs-fixer lints before fixing and exits 4 on invalid PHP even with nothing to change;
    // phpcs aborts on the file. Either would fail the Lint job forever.
    $csFixer = file_get_contents(dirname(__DIR__) . '/.php-cs-fixer.php');
    $phpcs = file_get_contents(dirname(__DIR__) . '/phpcs.xml');

    $brokenFixtures = [
        'packages/config/tests/Unit/fixtures/syntax-error.php',
        'packages/codeindexer/tests/Fixtures/AttributeFixtures/src/Broken/SyntaxError.php',
        'packages/codeindexer/tests/Fixtures/ConfigFixtures/module-d/config/broken.php',
    ];

    foreach ($brokenFixtures as $fixture) {
        expect(file_exists(dirname(__DIR__) . '/' . $fixture))
            ->toBeTrue("$fixture should still exist")
            ->and($csFixer)->toContain(str_replace('packages/', '', $fixture));
    }

    expect($phpcs)->toContain('src/Broken/');
});

$workflowFiles = glob(dirname(__DIR__) . '/.github/workflows/*.yml');
$workflowsContaining = fn (string $needle): array => array_values(array_map(
    basename(...),
    array_filter($workflowFiles, fn (string $file): bool => str_contains(file_get_contents($file), $needle)),
));

it(
    'references the retired MARKO_BUILD_PAT secret in no workflow',
    function () use ($workflowFiles, $workflowsContaining): void {
        expect($workflowFiles)->not->toBeEmpty()
            ->and($workflowsContaining('MARKO_BUILD_PAT'))->toBeEmpty();
    },
);

it(
    'uses the split token only in the split workflow and the docs token only in the docs deploy workflow',
    function () use ($workflowsContaining): void {
        expect($workflowsContaining('MARKO_SPLIT_TOKEN'))->toBe(['split.yml'])
            ->and($workflowsContaining('MARKO_DOCS_TOKEN'))->toBe(['deploy-docs.yml']);
    },
);

it('runs the dependency check every night', function () use ($nightly): void {
    $job = preg_match('/^  dependencies:\n(.*)\z/ms', $nightly, $match) === 1 ? $match[1] : '';

    expect($job)
        ->toContain('name: Dependency advisories and major versions')
        ->toContain('runs-on: ubuntu-latest')
        ->toContain('uses: ramsey/composer-install@v4')
        ->toContain('run: composer deps:check')
        ->and(strpos($job, 'ramsey/composer-install'))->toBeLessThan(strpos($job, 'run: composer deps:check'));
});

it('keeps GitHub Actions and the docs npm packages updated with Dependabot', function (): void {
    $dependabotPath = dirname(__DIR__) . '/.github/dependabot.yml';
    $dependabot = file_exists($dependabotPath) ? (string) file_get_contents($dependabotPath) : '';

    expect($dependabot)
        ->toContain('version: 2')
        ->toMatch(
            '/package-ecosystem: github-actions\n\s+directory: \/\n\s+schedule:\n\s+interval: weekly\n\s+target-branch: develop/',
        )
        ->toMatch(
            '/package-ecosystem: npm\n\s+directory: \/docs\n\s+schedule:\n\s+interval: weekly\n\s+target-branch: develop/',
        );
});
