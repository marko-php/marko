<?php

declare(strict_types=1);

use Marko\Lsp\Features\ReceiverCalls;

const RECEIVER_CALLS_CONFIG_TYPES = [
    'Marko\Config\ConfigRepositoryInterface',
    'Marko\Config\ConfigRepository',
];

/**
 * The keys of the calls found in a document, with get counting on the config types.
 *
 * @return list<string>
 */
function receiverCallsKeys(
    string $documentText,
): array {
    $calls = new ReceiverCalls()->find($documentText, ['getString'], RECEIVER_CALLS_CONFIG_TYPES);

    return array_column($calls, 'key');
}

it('recognises parameters, properties, promoted properties and nullable types', function (): void {
    $documents = [
        'nullable parameter' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            function demo(
                int $count,
                ?ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'closure parameter' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            $run = function (ConfigRepositoryInterface $config) use ($other): void {
                $config->get('a.b');
            };
            PHP,
        'arrow function parameter' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            $run = fn (ConfigRepositoryInterface $config) => $config->get('a.b');
            PHP,
        'property' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                private ConfigRepositoryInterface $config;

                public function run(): void
                {
                    $this->config->get('a.b');
                }
            }
            PHP,
        'promoted parameter, as property' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                public function __construct(private readonly ConfigRepositoryInterface $config) {}

                public function run(): void
                {
                    $this->config->get('a.b');
                }
            }
            PHP,
        'promoted parameter, as variable' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                public function __construct(
                    private readonly ConfigRepositoryInterface $config,
                ) {
                    $config->get('a.b');
                }
            }
            PHP,
        'property after a string with interpolated variables' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                public function label(
                    string $name,
                ): string {
                    return "${name} {$name}";
                }

                private ConfigRepositoryInterface $config;

                public function run(): void
                {
                    $this->config->get('a.b');
                }
            }
            PHP,
        'union with null after the class' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            function demo(
                ConfigRepositoryInterface|null $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'union with null before the class' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            function demo(
                null|ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'modifiers, attribute and default value' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                #[Inject]
                public private(set) ?ConfigRepositoryInterface $config = null;

                public function run(
                    #[Sensitive] ?ConfigRepositoryInterface $other = null,
                ): void {
                    $this->config->get('a.b');
                    $other->get('c.d');
                }
            }
            PHP,
    ];

    foreach ($documents as $name => $document) {
        expect(receiverCallsKeys($document))->toBe(
            $name === 'modifiers, attribute and default value' ? ['a.b', 'c.d'] : ['a.b'],
            $name,
        );
    }
});

it('matches the nullsafe operator', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface;

        class Demo
        {
            public function __construct(private ConfigRepositoryInterface $config) {}

            public function run(
                ?ConfigRepositoryInterface $other,
            ): void {
                $other?->get('a.b');
                $this?->config?->get('c.d');
                $this->config ?-> get ('e.f');
            }
        }
        PHP);

    expect($keys)->toBe(['a.b', 'c.d', 'e.f']);
});

it('ignores a class with the same short name from another namespace', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        namespace App;

        use Other\ConfigRepositoryInterface as Imported;
        use Marko\Config\ConfigRepositoryInterface;

        function imported(
            Imported $imported,
        ): void {
            $imported->get('from.import');
        }

        function sameNamespace(
            Local\ConfigRepositoryInterface $local,
            \Elsewhere\ConfigRepository $other,
        ): void {
            $local->get('from.partly.qualified');
            $other->get('from.backslash');
        }

        function real(
            ConfigRepositoryInterface $config,
        ): void {
            $config->get('real');
        }
        PHP);

    expect($keys)->toBe(['real']);
});

it('ignores a union with another class', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface;

        function demo(
            Other|ConfigRepositoryInterface $first,
            ConfigRepositoryInterface|Other $second,
            Other&ConfigRepositoryInterface $third,
            ConfigRepositoryInterface&Other $fourth,
            ConfigRepositoryInterface|Other|null $fifth,
            (Other&ConfigRepositoryInterface)|null $sixth,
            ConfigRepositoryInterface $real,
        ): void {
            $first->get('first');
            $second->get('second');
            $third->get('third');
            $fourth->get('fourth');
            $fifth->get('fifth');
            $sixth->get('sixth');
            $real->get('real');
        }
        PHP);

    expect($keys)->toBe(['real']);
});

it('ignores a name that the document declares with two types or without a type', function (): void {
    $documents = [
        'declared with two types' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function first(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('first');
                }

                function second(Other $config): void {}

                function third(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('third');
                }
                PHP,
            [],
        ],
        'declared without a type' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function first(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('first');
                }

                function second($config): void {}
                PHP,
            [],
        ],
        'property declared without a type' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                class Demo
                {
                    public $config;

                    public function __construct(private ConfigRepositoryInterface $config) {}

                    public function run(): void
                    {
                        $this->config->get('a.b');
                    }
                }
                PHP,
            [],
        ],
        'by reference' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function first(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('first');
                }

                function second(ConfigRepositoryInterface &$config): void {}
                PHP,
            [],
        ],
        'variadic' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function first(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('first');
                }

                function second(ConfigRepositoryInterface ...$config): void {}
                PHP,
            [],
        ],
        'catch variable' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function first(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('first');

                    try {
                    } catch (Exception $config) {
                    }
                }
                PHP,
            [],
        ],
        'a property and a parameter of the same name stay apart' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                class Demo
                {
                    private ConfigRepositoryInterface $config;

                    public function run(
                        ConfigRepositoryInterface $typed,
                    ): void {
                        $this->config->get('property');
                        $config->get('undeclared variable');
                        $this->typed->get('undeclared property');
                        $typed->get('parameter');
                    }
                }
                PHP,
            ['property', 'parameter'],
        ],
        'a variable named in a closure use' => [
            <<<'PHP'
                <?php
                use Marko\Config\ConfigRepositoryInterface;

                function demo(
                    ConfigRepositoryInterface $config,
                ): void {
                    $run = function () use ($config): void {
                        $config->get('inside');
                    };
                }
                PHP,
            ['inside'],
        ],
    ];

    foreach ($documents as $name => [$document, $expected]) {
        expect(receiverCallsKeys($document))->toBe($expected, $name);
    }
});

it('ignores a variable that is assigned or is a foreach variable', function (): void {
    $statements = [
        'assignment' => '$config = $other;',
        'null coalescing assignment' => '$config ??= $other;',
        'destructuring with brackets' => '[$config, $second] = $other;',
        'destructuring with a key' => '[\'key\' => $config] = $other;',
        'nested destructuring' => '[$first, [$config]] = $other;',
        'destructuring with list' => 'list($config) = $other;',
        'foreach value' => 'foreach ($other as $config) {}',
        'foreach key' => 'foreach ($other as $config => $value) {}',
        'foreach destructured value' => 'foreach ($other as [$first, $config]) {}',
        'foreach destructured with list' => 'foreach ($other as $key => list($config)) {}',
        'global' => 'global $config;',
        'static' => 'static $first, $config;',
    ];

    foreach ($statements as $name => $statement) {
        $keys = receiverCallsKeys(<<<PHP
            <?php
            use Marko\\Config\\ConfigRepositoryInterface;

            function demo(
                ConfigRepositoryInterface \$config,
                \$other,
            ): void {
                \$config->get('before');
                $statement
            }
            PHP);

        expect($keys)->toBeEmpty($name);
    }
});

it('keeps a variable that is only read, indexed or compared', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface;

        class Demo
        {
            private ConfigRepositoryInterface $config;

            public function run(
                ConfigRepositoryInterface $config,
                array $items,
                ?ConfigRepositoryInterface $other = null,
            ): void {
                $this->config = $config;
                $items[$config] = 1;
                $same = $config === $other;
                $run = static fn (int $x): int => $x + 1;
                $config->get('a.b');
                $this->config->get('c.d');
            }
        }
        PHP);

    expect($keys)->toBe(['a.b', 'c.d']);
});

it('ignores static properties and properties of other objects', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface;

        class Demo
        {
            private ConfigRepositoryInterface $config;

            public function run(
                ConfigRepositoryInterface $config,
                Demo $other,
                string $name,
            ): void {
                $config->get('variable');
                $this->config->get('property');
                self::$config->get('self static');
                static::$config->get('static static');
                Other::$config->get('other static');
                $$config->get('variable variable');
                $other->config->get('property of another object');
                $other->$config->get('variable property');
                $this->config->withScope('x')->get('returned object');
                $this->config['key']->get('array element');
                $config->first()->get('returned by a method');
            }
        }
        PHP);

    expect($keys)->toBe(['variable', 'property']);
});

it('finds calls in a document that is not finished', function (): void {
    $endings = [
        'an open brace' => 'if ($other) {',
        'an open string' => '$text = \'unfinished',
        'an open double quoted string' => '$text = "unfinished $other',
        'an open comment' => '/* unfinished',
        'an open bracket' => '[$other,',
        'a list without parentheses' => 'list',
        'a parameter list that is not closed' => 'function (ConfigRepositoryInterface $config,',
        'an open heredoc' => '$text = <<<TEXT' . "\n" . 'unfinished',
    ];

    foreach ($endings as $name => $ending) {
        $document = <<<PHP
            <?php
            use Marko\\Config\\ConfigRepositoryInterface;

            function demo(
                ConfigRepositoryInterface \$config,
                \$other,
            ): void {
                \$config->get('a.b');
                $ending
            PHP;

        error_clear_last();

        $keys = receiverCallsKeys($document);

        expect($keys)->toBe(['a.b'], $name)
            ->and(error_get_last())->toBeNull();
    }
});

it('does not report a config key built from a variable', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        $config->getString("mail.$driver");
        $config->getString("mail.{$driver}.host");
        $config->getString('mail.' . $driver);
        $config->getString('mail.'
            . $driver);
        $config->getString('mail.' .
            $driver);
        $config->getString('mail.driver' . 'x');
        $config->getString('mail.driver' ?? 'x');
        $config->getString('mail.driver'[0]);
        $config->getString('mail.driver' . $a, 'x');
        $config->getString($driver);
        $config->getString(MAIL_DRIVER);
        $config->getString(self::KEY);
        $config->getString(key());
        $config->getString(<<<TEXT
            mail.driver
            TEXT);
        // $config->getString('in.a.comment');
        /** $config->getString('in.a.docblock'); */
        $text = "->getString('in.a.string')";
        $config->getString('after.comma', 'x');
        $config->getString('after.space' );
        $config->getString('paren.on.next.line'
        );
        $config->getString('comma.on.next.line'
            , 'x');
        $config->getString('unfinished.call
        PHP);

    expect($keys)->toBe(['after.comma', 'after.space', 'paren.on.next.line', 'comma.on.next.line']);
});

it('returns the line and character of the key', function (): void {
    $document = <<<'PHP'
        <?php
        function demo(
            Marko\Config\ConfigRepositoryInterface $config,
        ): void {
            $config->get('a.b'); $config->get("c.d");
            $text = 'é'; $config->get('e.f');
              $config ?-> get ( 'g.h' );
        }
        PHP;
    $lines = explode("\n", $document);

    $calls = new ReceiverCalls()->find($document, [], RECEIVER_CALLS_CONFIG_TYPES);

    expect($calls)->toBe([
        ['key' => 'a.b', 'line' => 3, 'character' => strpos($lines[3], 'a.b')],
        ['key' => 'c.d', 'line' => 3, 'character' => strpos($lines[3], 'c.d')],
        ['key' => 'e.f', 'line' => 4, 'character' => strpos($lines[4], 'e.f')],
        ['key' => 'g.h', 'line' => 5, 'character' => strpos($lines[5], 'g.h')],
    ]);
});

it('matches the listed methods by name, after any expression', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        $config->getString('on.variable');
        $this->config->getString('on.property');
        $this->config->withScope('x')->getString('on.returned.object');
        $this
            ->getString('at.start.of.line');
        $config->getInt('other.method');
        $config->getString(
            'key.on.next.line'
        );
        $config->getString($variable);
        $config->getString('');
        $config->has('not.listed');
        PHP);

    expect($keys)->toBe(['on.variable', 'on.property', 'on.returned.object', 'at.start.of.line']);
});

it('recognises group imports, partly qualified names and names with a leading backslash', function (): void {
    $documents = [
        'group import with an alias' => <<<'PHP'
            <?php
            use Marko\Config\{ConfigRepositoryInterface as Repo, Other};

            function demo(
                Repo $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'group import without an alias' => <<<'PHP'
            <?php
            use Marko\Config\{Other, ConfigRepository};

            function demo(
                ConfigRepository $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'plain import' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepository;

            function demo(
                ConfigRepository $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'function and constant imports are not classes' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;
            use function Other\ConfigRepositoryInterface;
            use const Other\ConfigRepositoryInterface;

            function demo(
                ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'a trait in a class body is not an import' => <<<'PHP'
            <?php
            use Marko\Config\ConfigRepositoryInterface;

            class Demo
            {
                use Other\ConfigRepositoryInterface;

                public function run(
                    ConfigRepositoryInterface $config,
                ): void {
                    $config->get('a.b');
                }
            }
            PHP,
        'partly qualified name' => <<<'PHP'
            <?php
            use Marko\Config;

            function demo(
                Config\ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'leading backslash' => <<<'PHP'
            <?php
            function demo(
                \Marko\Config\ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
        'the namespace of the document' => <<<'PHP'
            <?php
            namespace Marko\Config;

            function demo(
                ConfigRepositoryInterface $config,
            ): void {
                $config->get('a.b');
            }
            PHP,
    ];

    foreach ($documents as $name => $document) {
        expect(receiverCallsKeys($document))->toBe(['a.b'], $name);
    }
});

it('recognises a receiver typed through an import alias', function (): void {
    $keys = receiverCallsKeys(<<<'PHP'
        <?php
        use Marko\Config\ConfigRepositoryInterface as Repo;

        function demo(
            Repo $config,
        ): void {
            $config->get('a.b');
        }
        PHP);

    expect($keys)->toBe(['a.b']);
});
