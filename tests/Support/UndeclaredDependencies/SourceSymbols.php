<?php

declare(strict_types=1);

namespace Marko\Tests\Support\UndeclaredDependencies;

use PhpParser\Node;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\NodeVisitorAbstract;
use PhpParser\ParserFactory;
use SplObjectStorage;

/**
 * The class-like and function names one PHP file uses and declares. Comments and strings
 * never count: only names the parser sees in code.
 */
readonly class SourceSymbols
{
    /**
     * @param list<string> $classes
     * @param list<array{candidates: list<string>, explicit: bool}> $functions every name a call may
     *        mean (the namespaced one first, then the global one), and whether the code spelled it
     *        with a namespace
     * @param list<string> $declared
     */
    public function __construct(
        public array $classes,
        public array $functions,
        public array $declared,
    ) {}

    public static function ofFile(
        string $file,
    ): self {
        $statements = new ParserFactory()->createForNewestSupportedVersion()->parse(file_get_contents($file));
        $collector = new class () extends NodeVisitorAbstract
        {
            /** @var list<string> */
            public array $classes = [];

            /** @var list<array{candidates: list<string>, explicit: bool}> */
            public array $functions = [];

            /** @var list<string> */
            public array $declared = [];

            /** @var SplObjectStorage<Node\Name, null> */
            private SplObjectStorage $notClasses;

            public function __construct()
            {
                $this->notClasses = new SplObjectStorage();
            }

            public function enterNode(
                Node $node,
            ): null {
                if (
                    $node instanceof Node\Expr\FuncCall
                    && $node->name instanceof Node\Name
                ) {
                    $this->notClasses[$node->name] = null;
                    $this->functions[] = $this->functionCall($node->name);
                }

                if (
                    $node instanceof Node\Stmt\Use_
                    || $node instanceof Node\Stmt\GroupUse
                ) {
                    $this->import($node);
                }

                if ($node instanceof Node\Expr\ConstFetch) {
                    $this->notClasses[$node->name] = null;
                }

                if (
                    $node instanceof Node\Name\FullyQualified
                    && !$this->notClasses->offsetExists($node)
                ) {
                    $this->classes[] = $node->toString();
                }

                if (
                    $node instanceof Node\Stmt\ClassLike
                    && $node->namespacedName !== null
                ) {
                    $this->declared[] = $node->namespacedName->toString();
                }

                if (
                    $node instanceof Node\Stmt\Function_
                    && $node->namespacedName !== null
                ) {
                    $this->declared[] = $node->namespacedName->toString();
                }

                return null;
            }

            private function import(
                Node\Stmt\Use_|Node\Stmt\GroupUse $import,
            ): void {
                foreach ($import->uses as $item) {
                    $type = $import->type === Node\Stmt\Use_::TYPE_UNKNOWN
                        ? $item->type
                        : $import->type;
                    $name = $import instanceof Node\Stmt\GroupUse
                        ? Node\Name::concat($import->prefix, $item->name)
                        : $item->name;

                    if ($type === Node\Stmt\Use_::TYPE_NORMAL) {
                        $this->classes[] = $name->toString();
                    } elseif ($type === Node\Stmt\Use_::TYPE_FUNCTION) {
                        $this->functions[] = ['candidates' => [$name->toString()], 'explicit' => true];
                    }
                }
            }

            /**
             * @return array{candidates: list<string>, explicit: bool}
             */
            private function functionCall(
                Node\Name $name,
            ): array {
                if ($name instanceof Node\Name\FullyQualified) {
                    return ['candidates' => [$name->toString()], 'explicit' => true];
                }

                $namespaced = $name->getAttribute('namespacedName');

                return [
                    'candidates' => $namespaced instanceof Node\Name
                        ? [$namespaced->toString(), $name->toString()]
                        : [$name->toString()],
                    'explicit' => false,
                ];
            }
        };

        new NodeTraverser(new NameResolver(), $collector)->traverse($statements);

        return new self($collector->classes, $collector->functions, $collector->declared);
    }
}
