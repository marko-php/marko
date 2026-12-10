<?php

declare(strict_types=1);

use Marko\DevTools\PhpCsFixer\PhpdocConsolidateThrowsFixer;
use Marko\DevTools\PhpCsFixer\RemoveUnnecessaryCurlyBracesFixer;
use PhpCsFixer\Config;
use PhpCsFixer\Finder;

// Load custom fixers
require_once __DIR__ . '/dev/php-cs-fixer/PhpdocConsolidateThrowsFixer.php';
require_once __DIR__ . '/dev/php-cs-fixer/RemoveUnnecessaryCurlyBracesFixer.php';

$finder = Finder::create()
    ->in([
        __DIR__ . '/packages',
    ])
    ->exclude('vendor')
    ->exclude('.phpunit.cache')
    // Fixtures that are invalid PHP on purpose. The config and codeindexer packages test how
    // they behave when handed an unparseable file, so these cannot be made valid — that is the
    // test case. php-cs-fixer lints before fixing and exits non-zero on them even when it has
    // nothing to change, which would fail the Lint job on a permanently red herring.
    ->notPath('config/tests/Unit/fixtures/syntax-error.php')
    ->notPath('codeindexer/tests/Fixtures/AttributeFixtures/src/Broken/SyntaxError.php')
    ->notPath('codeindexer/tests/Fixtures/ConfigFixtures/module-d/config/broken.php')
    ->name('*.php')
    ->ignoreDotFiles(true)
    ->ignoreVCS(true);

$rules = [
    '@PSR12' => true,
    'braces_position' => [
        'anonymous_classes_opening_brace' => 'next_line_unless_newline_at_signature_end',
    ],
    'fully_qualified_strict_types' => ['import_symbols' => true],
    'global_namespace_import' => ['import_classes' => true, 'import_constants' => false, 'import_functions' => false],
    'array_syntax' => ['syntax' => 'short'],
    'trailing_comma_in_multiline' => ['elements' => ['arrays', 'match', 'parameters', 'arguments']],
    'array_indentation' => true,
    'method_argument_space' => ['on_multiline' => 'ensure_fully_multiline', 'after_heredoc' => true, 'attribute_placement' => 'ignore'],
    'class_attributes_separation' => ['elements' => ['method' => 'one', 'property' => 'one']],
    'single_line_empty_body' => true,
    'no_unused_imports' => true,
    'ordered_imports' => ['sort_algorithm' => 'alpha'],
    'single_quote' => true,
    'no_extra_blank_lines' => true,
    'no_whitespace_in_blank_line' => true,
    // A tag that only repeats the native type says nothing; keep tags that add a description or a narrower type.
    'no_superfluous_phpdoc_tags' => ['allow_mixed' => false, 'remove_inheritdoc' => false, 'allow_unused_params' => false],
    'no_empty_phpdoc' => true,
    'phpdoc_trim_consecutive_blank_line_separation' => true,
    'Marko/phpdoc_consolidate_throws' => true,
    'Marko/remove_unnecessary_curly_braces' => true,
];

return (new Config())
    ->setRules($rules)
    ->setFinder($finder)
    ->setRiskyAllowed(true)
    // No php-cs-fixer release supports PHP 8.6 syntax yet. Marko code must parse on PHP 8.5, so no 8.6-only syntax can reach the fixer.
    ->setUnsupportedPhpVersionAllowed(true)
    ->setCacheFile(__DIR__ . '/.php-cs-fixer.cache')
    ->registerCustomFixers([
        new PhpdocConsolidateThrowsFixer(),
        new RemoveUnnecessaryCurlyBracesFixer(),
    ]);
