<?php

declare(strict_types=1);

namespace Marko\Tools\ApiCheck;

/**
 * One API surface, looked up by name, with inheritance resolved inside it.
 *
 * A member is named as it follows `::` in a symbol (`title()`, `$title`, `LIMIT`),
 * so the three kinds of member never collide.
 */
readonly class SurfaceIndex
{
    /** @var array<string, ClassSurface> */
    private array $classes;

    /**
     * @param list<ClassSurface> $classes
     */
    public function __construct(
        array $classes,
    ) {
        $this->classes = array_column($classes, null, 'name');
    }

    public function get(
        string $name,
    ): ?ClassSurface {
        return $this->classes[$name] ?? null;
    }

    /**
     * Every parent, interface and trait, all the way up. One outside the surface is known by its name only.
     *
     * @return list<string>
     */
    public function ancestors(
        string $name,
    ): array {
        // Circular inheritance leads back to the class-like itself, which is not its own ancestor.
        return array_values(array_diff(array_unique($this->ancestorsFrom($name, [])), [$name]));
    }

    /**
     * @param list<string> $path the class-likes the walk came through, so circular inheritance ends
     * @return list<string>
     */
    private function ancestorsFrom(
        string $name,
        array $path,
    ): array {
        $class = $this->get($name);

        if (
            $class === null
            || in_array($name, $path, true)
        ) {
            return [];
        }

        $ancestors = [];

        foreach ($this->directAncestors($class) as $ancestor) {
            array_push($ancestors, $ancestor, ...$this->ancestorsFrom($ancestor, [...$path, $name]));
        }

        return $ancestors;
    }

    /**
     * The members as the class-like has them: its own, or else from its traits, parents and interfaces.
     *
     * @return array<string, Member>
     */
    public function members(
        string $name,
    ): array {
        return $this->membersFrom($name, []);
    }

    /**
     * @param list<string> $path the class-likes the walk came through, so circular inheritance ends
     * @return array<string, Member>
     */
    private function membersFrom(
        string $name,
        array $path,
    ): array {
        $class = $this->get($name);

        if (
            $class === null
            || in_array($name, $path, true)
        ) {
            return [];
        }

        $members = array_map(
            fn (MethodSurface|PropertySurface|ConstantSurface $surface): Member => new Member($name, $surface),
            $this->declaredMembers($class),
        );

        foreach ($this->directAncestors($class) as $ancestor) {
            $members += $this->membersFrom($ancestor, [...$path, $name]);
        }

        return $members;
    }

    /**
     * @return array<string, MethodSurface|PropertySurface|ConstantSurface>
     */
    private function declaredMembers(
        ClassSurface $class,
    ): array {
        $members = $class->constants;

        foreach ($class->methods as $name => $method) {
            $members["$name()"] = $method;
        }

        foreach ($class->properties as $name => $property) {
            $members["\$$name"] = $property;
        }

        return $members;
    }

    /**
     * Traits and the parent before interfaces, so an implementation wins over an abstract declaration.
     *
     * @return list<string>
     */
    private function directAncestors(
        ClassSurface $class,
    ): array {
        return array_values(array_filter([...$class->traits, $class->parent, ...$class->interfaces]));
    }
}
