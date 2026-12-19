<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Marko\Core\Exceptions\MarkoException;

/**
 * Tells whether a package name a module suggests is the package of a missing Marko class.
 *
 * A driver package matches without regard to hyphens: Marko\Database\MySql is marko/database-mysql.
 */
class SuggestedPackageMatcher
{
    /** The one driver package whose name does not follow from its namespace */
    private const array RENAMED_PACKAGES = [
        'Marko\\Cache\\Memory' => 'marko/cache-array',
    ];

    public function matches(
        string $package,
        string $missingClass,
    ): bool {
        $candidates = array_map(
            $this->withoutHyphens(?),
            array_filter([
                MarkoException::inferBasePackageName($missingClass),
                MarkoException::inferPackageName($missingClass),
                $this->renamedPackage($missingClass),
            ]),
        );

        return in_array($this->withoutHyphens($package), $candidates, true);
    }

    private function renamedPackage(
        string $missingClass,
    ): ?string {
        $namespace = implode('\\', array_slice(explode('\\', ltrim($missingClass, '\\')), 0, 3));

        return self::RENAMED_PACKAGES[$namespace] ?? null;
    }

    private function withoutHyphens(
        string $packageName,
    ): string {
        return str_replace('-', '', $packageName);
    }
}
