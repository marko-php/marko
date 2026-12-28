<?php

declare(strict_types=1);

use Marko\Tests\Support\ApiCheck\ApiCheckRepository;
use Marko\Tools\ApiCheck\ApiCheck;
use Marko\Tools\ApiCheck\SurfaceReader;

require_once dirname(__DIR__, 2) . '/tools/api-check/autoload.php';
require_once dirname(__DIR__) . '/Support/ApiCheck/ApiCheckRepository.php';

const API_CHECK_POST = <<<'PHP'
    <?php

    namespace Demo;

    class Post
    {
        public function title(): string
        {
            return '';
        }
    }
    PHP;

beforeEach(function (): void {
    $this->repository = ApiCheckRepository::create();
});

afterEach(function (): void {
    $this->repository->remove();
});

it('exits 0 and says so when nothing breaking changed between two refs', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $this->repository->write('packages/demo/src/Comment.php', "<?php\n\nnamespace Demo;\n\nclass Comment {}\n");
    $head = $this->repository->commit();

    $result = $this->repository->check([$base, $head]);

    expect($result['exitCode'])->toBe(0, $result['all'])
        ->and($result['output'])->toBe("No breaking changes. Class-likes compared: 1\n", $result['all']);
});

it('lists a breaking change between two refs and exits 1', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $this->repository->write('packages/demo/src/Post.php', "<?php\n\nnamespace Demo;\n\nclass Post {}\n");
    $head = $this->repository->commit();

    $result = $this->repository->check([$base, $head]);

    expect($result['exitCode'])->toBe(1, $result['all'])
        ->and(str_starts_with($result['output'], "Breaking changes: 1\n"))->toBeTrue($result['all'])
        ->and(str_contains($result['output'], "\nDemo\\Post::title(): "))->toBeTrue($result['all'])
        ->and(str_contains($result['output'], 'reads signatures only'))->toBeTrue($result['all'])
        ->and(str_contains($result['output'], 'stored data formats'))->toBeTrue($result['all']);
});

it('does not report what the base branch gained after the branches split', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $split = $this->repository->commit();
    $this->repository->write('packages/demo/src/Comment.php', "<?php\n\nnamespace Demo;\n\nclass Comment {}\n");
    $base = $this->repository->commit();
    $this->repository->git('checkout', '--quiet', '--detach', $split);
    $this->repository->write('packages/demo/src/Tag.php', "<?php\n\nnamespace Demo;\n\nclass Tag {}\n");
    $head = $this->repository->commit();

    $result = $this->repository->check([$base, $head]);

    expect($result['exitCode'])->toBe(0, $result['all'])
        ->and($result['output'])->toBe("No breaking changes. Class-likes compared: 1\n", $result['all']);
});

it('compares a ref with the working tree when no head ref is given', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $this->repository->write('packages/demo/src/Http/Page.php', "<?php\n\nnamespace Demo;\n\nclass Page {}\n");
    $base = $this->repository->commit();
    // Not committed: one file removed, one not yet tracked, and invalid PHP outside `packages/*/src`.
    $this->repository->delete('packages/demo/src/Post.php');
    $this->repository->write('packages/demo/src/Comment.php', "<?php\n\nnamespace Demo;\n\nclass Comment {}\n");
    $this->repository->write('packages/demo/tests/Fixtures/app/src/Broken.php', "<?php\n\nclass Broken {\n");

    $result = $this->repository->check([$base]);

    expect($result['exitCode'])->toBe(1, $result['all'])
        ->and(str_starts_with($result['output'], "Breaking changes: 1\n"))->toBeTrue($result['all'])
        ->and(str_contains($result['output'], "\nDemo\\Post: "))->toBeTrue($result['all']);
});

it('exits 2 with a message for a ref that does not exist', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();

    $missingBase = $this->repository->check(['no-such-ref']);
    $missingHead = $this->repository->check([$base, 'no-such-head']);

    expect($missingBase['exitCode'])->toBe(2, $missingBase['all'])
        ->and(str_contains($missingBase['error'], 'no-such-ref is not a commit'))->toBeTrue($missingBase['all'])
        ->and($missingBase['output'])->toBeEmpty()
        ->and($missingHead['exitCode'])->toBe(2, $missingHead['all'])
        ->and(str_contains($missingHead['error'], 'no-such-head is not a commit'))->toBeTrue($missingHead['all']);
});

it('checks the whole repository when run from a directory inside it', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $this->repository->write('docs/notes.txt', "notes\n");
    $base = $this->repository->commit();
    $this->repository->delete('packages/demo/src/Post.php');

    $result = $this->repository->check([$base], 'docs');

    expect($result['exitCode'])->toBe(1, $result['all'])
        ->and(str_contains($result['output'], "\nDemo\\Post: "))->toBeTrue($result['all']);
});

it('exits 2 outside a git repository', function (): void {
    $directory = ApiCheckRepository::createPlainDirectory();

    try {
        $result = $directory->check(['HEAD']);
    } finally {
        $directory->remove();
    }

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], 'is not inside a git repository'))->toBeTrue($result['all'])
        ->and($result['output'])->toBeEmpty();
});

it('shows git\'s own message when git fails for another reason than a missing repository', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $this->repository->commit();
    // Git refuses to read anything once its config does not parse.
    $this->repository->write('.git/config', "[core\n");

    $result = $this->repository->check(['HEAD']);

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], 'bad config line 1'))->toBeTrue($result['all'])
        ->and(str_contains($result['error'], 'is not inside a git repository'))->toBeFalse($result['all'])
        ->and($result['output'])->toBeEmpty();
});

it('exits 2 when git returns fewer bytes of a file than it announced', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $path = (string) getenv('PATH');
    $bin = trim($this->repository->git('rev-parse', '--show-toplevel')) . '/bin';
    // A git that stops in the middle of a file; every other command goes to the real one.
    $this->repository->write('bin/git', <<<SH
        #!/bin/sh
        if [ "\$1" = "cat-file" ]; then
            read request
            printf '%040d blob 1000\\n<?php\\n' 0
            exit 0
        fi
        PATH='$path' exec git "\$@"
        SH);
    chmod("$bin/git", 0700);
    putenv("PATH=$bin:$path");

    try {
        $result = $this->repository->check([$base, $base]);
    } finally {
        putenv("PATH=$path");
    }

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], 'of 1000 bytes'))->toBeTrue($result['all'])
        ->and(str_contains($result['error'], 'packages/demo/src/Post.php'))->toBeTrue($result['all'])
        ->and($result['output'])->toBeEmpty();
});

it('exits 2 when git reports a file missing', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $blob = trim($this->repository->git('rev-parse', 'HEAD:packages/demo/src/Post.php'));
    $this->repository->delete('.git/objects/' . substr($blob, 0, 2) . '/' . substr($blob, 2));

    $result = $this->repository->check([$base, $base]);

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], "could not read $base:packages/demo/src/Post.php"))
        ->toBeTrue($result['all'])
        ->and(str_contains($result['error'], 'missing'))->toBeTrue($result['all'])
        ->and($result['output'])->toBeEmpty();
});

it('shows git\'s own message when a ref is not a commit', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $this->repository->commit();

    $result = $this->repository->check(['HEAD^{tree}']);

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], 'HEAD^{tree} is not a commit'))->toBeTrue($result['all'])
        ->and(str_contains($result['error'], 'dereferences to tree type'))->toBeTrue($result['all']);
});

it('exits 2 when there is no merge base and says the history may be too shallow', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    // A second root commit, unrelated to the first.
    $unrelated = trim($this->repository->git(
        '-c',
        'user.name=Fixture',
        '-c',
        'user.email=fixture@example.com',
        '-c',
        'commit.gpgsign=false',
        'commit-tree',
        "$base^{tree}",
        '-m',
        'Unrelated',
    ));

    $result = $this->repository->check([$unrelated, $base]);

    expect($result['exitCode'])->toBe(2, $result['all'])
        ->and(str_contains($result['error'], 'No merge base'))->toBeTrue($result['all'])
        ->and(str_contains($result['error'], 'shallow'))->toBeTrue($result['all'])
        ->and($result['output'])->toBeEmpty();
});

it('adds nothing to its message when git gives no reason', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    // A second root commit, unrelated to the first.
    $unrelated = trim($this->repository->git(
        '-c',
        'user.name=Fixture',
        '-c',
        'user.email=fixture@example.com',
        '-c',
        'commit.gpgsign=false',
        'commit-tree',
        "$base^{tree}",
        '-m',
        'Unrelated',
    ));

    $unknownRef = $this->repository->check(['no-such-ref']);
    $noMergeBase = $this->repository->check([$unrelated, $base]);

    $shallow = 'The history may be too shallow: fetch more of it.';
    expect($unknownRef['error'])->toBe("no-such-ref is not a commit of this repository\n", $unknownRef['all'])
        ->and($noMergeBase['error'])
        ->toBe("No merge base between $unrelated and $base. $shallow\n", $noMergeBase['all']);
});

it('exits 2, never 1, for any other exception', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $failingReader = new readonly class () extends SurfaceReader
    {
        public function read(
            string $source,
        ): array {
            throw new LogicException('Something unforeseen');
        }
    };
    $output = fopen('php://memory', 'r+');
    $errors = fopen('php://memory', 'r+');
    $top = trim($this->repository->git('rev-parse', '--show-toplevel'));

    $exitCode = new ApiCheck($failingReader)->run([$base], $top, $output, $errors);

    rewind($output);
    rewind($errors);
    expect($exitCode)->toBe(2)
        ->and(stream_get_contents($errors))->toBe("LogicException: Something unforeseen\n")
        ->and(stream_get_contents($output))->toBeEmpty();
});

it('exits 2 and names the file when a file does not parse', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $this->repository->write('packages/demo/src/Post.php', "<?php\n\nclass Post {\n");
    $head = $this->repository->commit();

    $committed = $this->repository->check([$base, 'HEAD']);
    $workingTree = $this->repository->check([$base]);
    $baseSide = $this->repository->check([$head, $head]);

    $parserMessage = 'Syntax error, unexpected EOF on line 4';
    expect($committed['exitCode'])->toBe(2, $committed['all'])
        ->and(str_contains($committed['error'], "packages/demo/src/Post.php at HEAD: $parserMessage"))
        ->toBeTrue($committed['all'])
        ->and($committed['output'])->toBeEmpty()
        ->and($workingTree['exitCode'])->toBe(2, $workingTree['all'])
        ->and(str_contains($workingTree['error'], "packages/demo/src/Post.php in the working tree: $parserMessage"))
        ->toBeTrue($workingTree['all'])
        ->and($baseSide['exitCode'])->toBe(2, $baseSide['all'])
        ->and(str_contains($baseSide['error'], "packages/demo/src/Post.php at $head: $parserMessage"))
        ->toBeTrue($baseSide['all']);
});

it('exits 0 for breaking changes when they are allowed, and says why, but still 2 for an error', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();
    $this->repository->write('packages/demo/src/Post.php', "<?php\n\nnamespace Demo;\n\nclass Post {}\n");
    $head = $this->repository->commit();

    $blocked = $this->repository->check([$base, $head]);
    $allowed = $this->repository->check(['--allow-breaking', $base, $head]);
    $failed = $this->repository->check(['--allow-breaking', 'no-such-ref']);

    $accepted = "\nThese breaking changes are accepted because the change is marked as breaking.\n";
    expect($allowed['exitCode'])->toBe(0, $allowed['all'])
        ->and($allowed['output'])->toBe($blocked['output'] . $accepted, $allowed['all'])
        ->and($failed['exitCode'])->toBe(2, $failed['all'])
        ->and(str_contains($failed['error'], 'no-such-ref is not a commit'))->toBeTrue($failed['all']);
});

it('exits 2 with the usage for a missing base ref or an argument it does not know', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    $base = $this->repository->commit();

    $noArguments = $this->repository->check([]);
    $onlyOption = $this->repository->check(['--allow-breaking']);
    $unknownOption = $this->repository->check(['--allow', $base]);
    $thirdRef = $this->repository->check([$base, $base, $base]);

    $usage = 'Usage: php tools/api-check.php [--allow-breaking] <base ref> [<head ref>]';

    foreach ([$noArguments, $onlyOption, $unknownOption, $thirdRef] as $result) {
        expect($result['exitCode'])->toBe(2, $result['all'])
            ->and($result['error'])->toBe("$usage\n", $result['all'])
            ->and($result['output'])->toBeEmpty();
    }
});

it('defines an api:check composer script', function (): void {
    $composer = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/composer.json'), true);

    expect($composer['scripts'])->toHaveKey('api:check')
        ->and($composer['scripts']['api:check'])->toBe('php tools/api-check.php');
});

it('reads only PHP files under packages/*/src', function (): void {
    $this->repository->write('packages/demo/src/Post.php', API_CHECK_POST);
    // Invalid PHP, as codeindexer's own fixture is.
    $this->repository->write('packages/demo/tests/Fixtures/app/src/Broken.php', "<?php\n\nclass Broken {\n");
    $this->repository->write('packages/demo/tests/Helper.php', "<?php\n\nclass Helper {}\n");
    $this->repository->write('packages/demo/src/notes.txt', "<?php\n\nclass {\n");
    $base = $this->repository->commit();

    $result = $this->repository->check([$base, $base]);

    expect($result['exitCode'])->toBe(0, $result['all'])
        ->and($result['output'])->toBe("No breaking changes. Class-likes compared: 1\n", $result['all']);
});
