<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

use PhpParser\Error;
use PhpParser\Node;
use PhpParser\Node\Name;
use PhpParser\Node\Param;
use PhpParser\Node\Stmt\Class_;
use PhpParser\Node\Stmt\ClassConst;
use PhpParser\Node\Stmt\ClassLike;
use PhpParser\Node\Stmt\ClassMethod;
use PhpParser\Node\Stmt\Enum_;
use PhpParser\Node\Stmt\EnumCase;
use PhpParser\Node\Stmt\Interface_;
use PhpParser\Node\Stmt\Property;
use PhpParser\Node\Stmt\Trait_;
use PhpParser\Node\Stmt\TraitUse;
use PhpParser\NodeFinder;
use PhpParser\NodeTraverser;
use PhpParser\NodeVisitor\NameResolver;
use PhpParser\Parser;
use PhpParser\ParserFactory;

/**
 * Reads the API surface from PHP source text, without loading the code.
 */
readonly class SurfaceReader
{
    /** The tag only counts at the start of a docblock line, not as a word in prose. */
    private const string INTERNAL_TAG = '#^[ \t]*(?:/\*\*|\*)?[ \t]*@internal(?![\w-])#m';

    private Parser $parser;

    public function __construct()
    {
        $this->parser = new ParserFactory()->createForHostVersion();
    }

    /**
     * @return list<ClassSurface>
     * @throws SourceParseException
     */
    public function read(
        string $source,
    ): array {
        try {
            $statements = new NodeTraverser(new NameResolver())->traverse($this->parser->parse($source) ?? []);
        } catch (Error $error) {
            throw new SourceParseException($error->getMessage(), 0, $error);
        }

        $classes = array_filter(
            new NodeFinder()->findInstanceOf($statements, ClassLike::class),
            fn (ClassLike $class): bool => $class->name !== null,
        );

        return array_values(array_map($this->readClass(?), $classes));
    }

    private function readClass(
        ClassLike $class,
    ): ClassSurface {
        // Only a class can be final, abstract or readonly, or have a parent.
        $concrete = $class instanceof Class_ ? $class : null;

        return new ClassSurface(
            (string) $class->namespacedName,
            match (true) {
                $class instanceof Interface_ => Kind::Interface,
                $class instanceof Trait_ => Kind::Trait,
                $class instanceof Enum_ => Kind::Enum,
                default => Kind::RegularClass,
            },
            $class instanceof Enum_ ? TypeName::of($class->scalarType) : null,
            $concrete?->isFinal() ?? false,
            $concrete?->isAbstract() ?? false,
            $concrete?->isReadonly() ?? false,
            $concrete?->extends?->toString(),
            $this->names(match (true) {
                $class instanceof Class_, $class instanceof Enum_ => $class->implements,
                $class instanceof Interface_ => $class->extends,
                default => [],
            }),
            $this->names(array_merge(...array_map(fn (TraitUse $use): array => $use->traits, $class->getTraitUses()))),
            $this->readMethods($class),
            $this->readProperties($class),
            $this->readConstants($class),
            $this->isInternal($class),
        );
    }

    private function isInternal(
        Node $node,
    ): bool {
        return preg_match(self::INTERNAL_TAG, $node->getDocComment()?->getText() ?? '') === 1;
    }

    /**
     * @return array<string, ConstantSurface>
     */
    private function readConstants(
        ClassLike $class,
    ): array {
        $constants = [];

        foreach ($class->stmts as $statement) {
            if ($statement instanceof EnumCase) {
                $name = $statement->name->toString();
                $constants[$name] = new ConstantSurface(
                    $name,
                    Visibility::Public,
                    null,
                    false,
                    true,
                    $this->isInternal($statement),
                );
            }

            if (
                $statement instanceof ClassConst
                && !$statement->isPrivate()
            ) {
                foreach ($statement->consts as $item) {
                    $name = $item->name->toString();
                    $constants[$name] = new ConstantSurface(
                        $name,
                        $this->visibility($statement),
                        TypeName::of($statement->type),
                        $statement->isFinal(),
                        false,
                        $this->isInternal($statement),
                    );
                }
            }
        }

        return $constants;
    }

    /**
     * Declared properties first, then the ones promoted from the constructor.
     *
     * @return array<string, PropertySurface>
     */
    private function readProperties(
        ClassLike $class,
    ): array {
        $properties = [];

        foreach ($class->getProperties() as $property) {
            if ($property->isPrivate()) {
                continue;
            }

            foreach ($property->props as $item) {
                $name = $item->name->toString();
                $properties[$name] = $this->property($class, $property, $name);
            }
        }

        foreach ($class->getMethod('__construct')->params ?? [] as $parameter) {
            if (
                $parameter->isPromoted()
                && !$parameter->isPrivate()
            ) {
                $name = (string) $parameter->var->name;
                $properties[$name] = $this->property($class, $parameter, $name);
            }
        }

        return $properties;
    }

    private function property(
        ClassLike $class,
        Property|Param $node,
        string $name,
    ): PropertySurface {
        $visibility = $this->visibility($node);
        $readonly = ($class instanceof Class_
            && $class->isReadonly())
            || $node->isReadonly();

        return new PropertySurface(
            $name,
            $visibility,
            $this->setVisibility($node, $visibility, $readonly),
            TypeName::of($node->type),
            $node instanceof Property
                && $node->isStatic(),
            $node->isFinal(),
            $class instanceof Interface_
                || (
                    $node instanceof Property
                    && $node->isAbstract()
                ),
            $readonly,
            $this->isInternal($node),
        );
    }

    /**
     * Of a member that is recorded. The only private one is a constructor.
     */
    private function visibility(
        ClassConst|ClassMethod|Property|Param $node,
    ): Visibility {
        return match (true) {
            $node->isPrivate() => Visibility::Private,
            $node->isProtected() => Visibility::Protected,
            default => Visibility::Public,
        };
    }

    /**
     * As PHP applies it: a readonly property without a set modifier is protected(set).
     */
    private function setVisibility(
        Property|Param $node,
        Visibility $visibility,
        bool $readonly,
    ): Visibility {
        return match (true) {
            $node->isPrivateSet() => Visibility::Private,
            $node->isProtectedSet() => Visibility::Protected,
            $node->isPublicSet() => Visibility::Public,
            $readonly => Visibility::Protected,
            default => $visibility,
        };
    }

    /**
     * @return array<string, MethodSurface>
     */
    private function readMethods(
        ClassLike $class,
    ): array {
        $methods = [];

        foreach ($class->getMethods() as $method) {
            $name = $method->name->toString();

            // A private constructor is read too: it stops `new`.
            if (
                $method->isPrivate()
                && $method->name->toLowerString() !== '__construct'
            ) {
                continue;
            }

            $methods[$name] = new MethodSurface(
                $name,
                $this->visibility($method),
                $method->isStatic(),
                $method->isFinal(),
                $class instanceof Interface_
                    || $method->isAbstract(),
                TypeName::of($method->returnType),
                array_values(array_map($this->readParameter(?), $method->params)),
                $this->isInternal($method),
            );
        }

        return $methods;
    }

    private function readParameter(
        Param $parameter,
    ): ParameterSurface {
        return new ParameterSurface(
            (string) $parameter->var->name,
            TypeName::of($parameter->type),
            $parameter->default !== null,
            $parameter->variadic,
            $parameter->byRef,
        );
    }

    /**
     * @param array<Name> $names
     * @return list<string>
     */
    private function names(
        array $names,
    ): array {
        return array_values(array_map(fn (Name $name): string => $name->toString(), $names));
    }
}
