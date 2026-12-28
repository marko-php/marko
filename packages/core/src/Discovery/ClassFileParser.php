<?php

declare(strict_types=1);

namespace Marko\Core\Discovery;

use Composer\InstalledVersions;
use Error;
use Marko\Core\Exceptions\MarkoException;
use Marko\Core\Exceptions\ModuleException;
use Marko\Core\Support\StreamContext;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use ReflectionClassConstant;
use ReflectionMethod;
use ReflectionProperty;
use SplFileInfo;
use StreamException;

/**
 * Utility for parsing PHP files to extract class information.
 *
 * Used by discovery mechanisms (observers, routes, preferences, etc.)
 * to find and identify classes in module directories.
 */
class ClassFileParser
{
    /** @var array<string, DiscoverySkip> skips this parser recorded, keyed by file path and class name */
    private array $skippedFiles = [];

    public function __construct(
        private readonly AttributeClassChecker $attributeChecker = new AttributeClassChecker(),
    ) {}

    /**
     * Read a PHP source file.
     *
     * A file that is gone returns an empty source, which declares nothing, so callers skip it.
     * Discovery lists files first and reads them later, so a deploy can remove a file in between,
     * and a dangling symlink (an editor lock file such as `.#Foo.php`) is listed every time.
     * Neither may stop the boot. A file that exists but cannot be read throws.
     *
     * @throws ModuleException
     */
    public function readSource(
        string $filePath,
    ): string {
        if (!DiscoveryScope::isOpen()) {
            return $this->readFile($filePath);
        }

        clearstatcache(true, $filePath);

        if (!is_file($filePath)) {
            return $this->readFile($filePath);
        }

        // Taken before the source is read: a file edited in between is then read again
        $modifiedTime = (int) filemtime($filePath);
        $size = (int) filesize($filePath);
        $source = DiscoveryScope::source($filePath, $modifiedTime, $size);

        if ($source === null) {
            $source = $this->readFile($filePath);
            DiscoveryScope::rememberSource($filePath, $modifiedTime, $size, $source);
        }

        return $source;
    }

    /**
     * @throws ModuleException
     */
    private function readFile(
        string $filePath,
    ): string {
        DiscoveryScope::countRead();

        try {
            $contents = file_get_contents($filePath, false, StreamContext::throwing());
            $reason = StreamContext::lastReason();
        } catch (StreamException $e) {
            clearstatcache(true, $filePath);

            if (!is_file($filePath)) {
                return '';
            }

            throw ModuleException::unreadablePath(path: $filePath, reason: StreamContext::reason($e), previous: $e);
        }

        // An I/O error after the open returns a short string without throwing
        if (
            $contents === false
            || $reason !== null
        ) {
            throw ModuleException::unreadablePath(path: $filePath, reason: $reason ?? 'the file could not be read');
        }

        return $contents;
    }

    /**
     * The namespace a PHP file declares, or an empty string for a file without one.
     *
     * @throws ModuleException
     */
    public function declaredNamespace(
        string $filePath,
    ): string {
        $known = ParsedFiles::find($filePath)?->namespace;

        if ($known !== null) {
            return $known;
        }

        return is_file($filePath) ? (string) $this->parse($filePath)->namespace : '';
    }

    /**
     * Extract the fully qualified class name from a PHP file.
     *
     * Returns the first class, interface, trait or enum the file declares.
     *
     * @throws ModuleException
     */
    public function extractClassName(
        string $filePath,
    ): ?string {
        return $this->extractClassNames($filePath)[0] ?? null;
    }

    /**
     * Extract the fully qualified name of every class, interface, trait and enum a PHP file declares.
     *
     * Each name is qualified with the namespace in effect where it is declared, so a file with
     * several (bracketed) namespaces is handled. Anonymous classes and ::class references are skipped.
     *
     * @return array<int, string>
     * @throws ModuleException
     */
    public function extractClassNames(
        string $filePath,
    ): array {
        $known = ParsedFiles::find($filePath);

        if ($known !== null) {
            return $known->classNames;
        }

        return is_file($filePath) ? $this->parse($filePath)->classNames : [];
    }

    /**
     * Tokenize a file and record what it declares.
     *
     * @throws ModuleException
     */
    private function parse(
        string $filePath,
    ): ParsedFile {
        // Taken before the source is read: a file edited in between is then parsed again
        $modifiedTime = (int) filemtime($filePath);
        $size = (int) filesize($filePath);

        $tokens = token_get_all($this->readSource($filePath));
        $namespace = '';
        $firstNamespace = null;
        $classNames = [];
        $prevSignificant = null;
        $tokenCount = count($tokens);

        for ($i = 0; $i < $tokenCount; $i++) {
            $token = $tokens[$i];

            if (!is_array($token)) {
                $prevSignificant = $token;
                continue;
            }

            [$id] = $token;

            // Skip whitespace and comments for tracking purposes
            if (in_array($id, [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)) {
                continue;
            }

            if ($id === T_NAMESPACE) {
                $namespace = $this->readNamespace($tokens, $i + 1);
                $firstNamespace ??= $namespace;
                $prevSignificant = $token;
                continue;
            }

            if (in_array($id, [T_CLASS, T_INTERFACE, T_TRAIT, T_ENUM], true)) {
                if ($this->isClassReference($prevSignificant)) {
                    $prevSignificant = $token;
                    continue;
                }

                $typeName = $this->readTypeName($tokens, $i + 1);

                if ($typeName !== null) {
                    $classNames[] = $namespace !== '' ? $namespace . '\\' . $typeName : $typeName;
                }
            }

            $prevSignificant = $token;
        }

        $parsed = new ParsedFile($filePath, $modifiedTime, $size, $classNames, $firstNamespace ?? '');
        ParsedFiles::record($parsed);

        return $parsed;
    }

    /**
     * Read a namespace name, starting just after the namespace keyword, until ';' or '{'.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function readNamespace(
        array $tokens,
        int $start,
    ): string {
        $namespaceParts = [];
        $tokenCount = count($tokens);

        for ($j = $start; $j < $tokenCount; $j++) {
            $t = $tokens[$j];
            if (!is_array($t)) {
                // ';' or '{' ends the namespace
                break;
            }
            [$tid, $tval] = $t;
            if (in_array($tid, [T_STRING, T_NAME_QUALIFIED, T_NS_SEPARATOR], true)) {
                $namespaceParts[] = $tval;
            } elseif ($tid !== T_WHITESPACE) {
                break;
            }
        }

        return implode('', $namespaceParts);
    }

    /**
     * Whether a class-like keyword is a ::class constant reference or an anonymous class (new class).
     *
     * @param array{0: int, 1: string, 2: int}|string|null $prevSignificant
     */
    private function isClassReference(
        array|string|null $prevSignificant,
    ): bool {
        if ($prevSignificant === '::') {
            return true;
        }

        return is_array($prevSignificant)
            && in_array($prevSignificant[0], [T_DOUBLE_COLON, T_NEW], true);
    }

    /**
     * Read the name token (T_STRING) after a type keyword, skipping whitespace.
     *
     * @param array<int, array{0: int, 1: string, 2: int}|string> $tokens
     */
    private function readTypeName(
        array $tokens,
        int $start,
    ): ?string {
        $tokenCount = count($tokens);

        for ($j = $start; $j < $tokenCount; $j++) {
            $t = $tokens[$j];
            if (!is_array($t)) {
                return null;
            }
            [$tid, $tval] = $t;
            if ($tid === T_WHITESPACE) {
                continue;
            }

            return $tid === T_STRING ? $tval : null;
        }

        return null;
    }

    /**
     * Load a class file and verify the class exists.
     *
     * A file that needs a missing Marko class throws a ModuleException, in every
     * environment. The one exception is a module that lists the missing package
     * under "suggest" in its composer.json while it is not installed: that file is
     * skipped and recorded on this parser (skippedFiles()) and in DiscoverySkips.
     * A class file that needs a missing class outside Marko re-throws the original Error.
     *
     * @return bool True if the class was loaded, false if it was skipped or is no class (interface, trait)
     * @throws Error|ModuleException
     */
    public function loadClass(
        string $filePath,
        string $className,
    ): bool {
        if (class_exists($className, false)) {
            $this->attributeChecker->check($className);

            return true;
        }

        try {
            require_once $filePath;

            if (!class_exists($className)) {
                return false;
            }
        } catch (Error $e) {
            $missingClass = MarkoException::extractMissingClass($e);

            if (
                $missingClass === null
                || MarkoException::inferBasePackageName($missingClass) === null
            ) {
                throw $e;
            }

            if ($this->skipForSuggestedPackage($filePath, $className, $missingClass)) {
                return false;
            }

            throw ModuleException::missingClassInFile(
                filePath: $filePath,
                className: $className,
                missingClass: $missingClass,
                previous: $e,
            );
        }

        $this->attributeChecker->check($className);

        return true;
    }

    /**
     * Record a skip of a file when its module suggests the package of the missing class and it is not installed.
     *
     * @param list<string> $presentPackages Packages that are there although Composer did not install them, in
     *        lower case
     * @return bool True when the skip is recorded, false when the missing class is an error
     * @throws ModuleException
     */
    public function skipForSuggestedPackage(
        string $filePath,
        string $className,
        string $missingClass,
        array $presentPackages = [],
    ): bool {
        $suggestedPackage = $this->suggestedPackageFor($filePath, $missingClass, $presentPackages);

        if ($suggestedPackage === null) {
            return false;
        }

        $this->recordSkip(new DiscoverySkip($filePath, $className, $missingClass, $suggestedPackage));

        return true;
    }

    /**
     * Classes this parser skipped because their module suggests a package that is not installed.
     *
     * @return list<DiscoverySkip>
     */
    public function skippedFiles(): array
    {
        return array_values($this->skippedFiles);
    }

    private function recordSkip(
        DiscoverySkip $skip,
    ): void {
        $this->skippedFiles[$skip->key()] = $skip;

        DiscoverySkips::record($skip);
    }

    /**
     * The package that the module lists under "suggest" for a missing class, when it is not installed.
     *
     * An installed package that is still missing the class means the class name is wrong.
     *
     * @param list<string> $presentPackages
     * @throws ModuleException
     */
    private function suggestedPackageFor(
        string $filePath,
        string $missingClass,
        array $presentPackages,
    ): ?string {
        $composerFile = $this->findNearestComposerFile($filePath);

        if ($composerFile === null) {
            return null;
        }

        $composer = json_decode($this->readSource($composerFile), true);
        $suggested = (is_array($composer) && is_array($composer['suggest'] ?? null))
            ? array_map(strval(?), array_keys($composer['suggest']))
            : [];
        $matcher = new SuggestedPackageMatcher();

        return array_find(
            $suggested,
            fn (string $package): bool => $matcher->matches($package, $missingClass)
                && !in_array(strtolower($package), $presentPackages, true)
                && !InstalledVersions::isInstalled(strtolower($package)),
        );
    }

    /**
     * The composer.json of the package a file belongs to.
     */
    public function findNearestComposerFile(
        string $filePath,
    ): ?string {
        $directory = dirname($filePath);

        while (true) {
            if (is_file($directory . '/composer.json')) {
                return $directory . '/composer.json';
            }

            $parent = dirname($directory);

            if ($parent === $directory) {
                return null;
            }

            $directory = $parent;
        }
    }

    /**
     * Find all PHP files in a directory recursively.
     *
     * @return iterable<SplFileInfo>
     */
    public function findPhpFiles(
        string $directory,
    ): iterable {
        if (!is_dir($directory)) {
            return;
        }

        if (!DiscoveryScope::isOpen()) {
            yield from $this->walkPhpFiles($directory);

            return;
        }

        $paths = DiscoveryScope::listing($directory);

        if ($paths === null) {
            $paths = [];

            foreach ($this->walkPhpFiles($directory) as $file) {
                $paths[] = $file->getPathname();
            }

            DiscoveryScope::rememberListing($directory, $paths);
        }

        foreach ($paths as $path) {
            yield new SplFileInfo($path);
        }
    }

    /**
     * The PHP files of a directory that can carry an attribute.
     *
     * Every PHP file, except that in a Composer-installed vendor package in development only those that
     * can carry an attribute, own or inherited, are returned. A scanner that selects through an attribute
     * on a class or a member asks this method; one that selects in any other way asks findPhpFiles().
     *
     * @return iterable<SplFileInfo>
     * @throws Error|ModuleException
     */
    public function findPhpFilesWithAttributes(
        string $directory,
    ): iterable {
        if (!VendorAttributeFiles::covers($directory)) {
            yield from $this->findPhpFiles($directory);

            return;
        }

        $paths = VendorAttributeFiles::find($directory);

        if ($paths === null) {
            $paths = $this->buildAttributeFileList($directory);
            VendorAttributeFiles::record($directory, $paths);
        }

        foreach ($paths as $path) {
            if (is_file($path)) {
                yield new SplFileInfo($path);
            }
        }
    }

    /**
     * @return list<string>
     * @throws Error|ModuleException
     */
    private function buildAttributeFileList(
        string $directory,
    ): array {
        $paths = [];

        foreach ($this->findPhpFiles($directory) as $file) {
            $path = $file->getPathname();

            if ($this->canCarryAttribute($path)) {
                $paths[] = $path;
            }
        }

        return $paths;
    }

    /**
     * Whether the file has to be on the list of its directory. No scanner's own filter is applied, so the
     * list is the same whoever asks first.
     *
     * @throws Error|ModuleException
     */
    private function canCarryAttribute(
        string $filePath,
    ): bool {
        // The scanners load such a file themselves
        if (str_contains($this->readSource($filePath), '#[')) {
            return true;
        }

        // A plain script is never required
        $className = $this->extractClassName($filePath);

        if ($className === null) {
            return false;
        }

        if ($this->loadClass($filePath, $className)) {
            return $this->hasAttributedMember($className);
        }

        // Kept so that the skip is recorded again on the next boot. Asked of DiscoverySkips, because
        // require_once does not run a file again that another parser already tried
        return array_any(
            DiscoverySkips::all(),
            fn (DiscoverySkip $skip): bool => $skip->filePath === $filePath
                && $skip->className === $className,
        );
    }

    /**
     * Whether a method, property or constant of the class, its own or inherited, has an attribute.
     */
    private function hasAttributedMember(
        string $className,
    ): bool {
        $class = new ReflectionClass($className);

        return array_any(
            [...$class->getMethods(), ...$class->getProperties(), ...$class->getReflectionConstants()],
            fn (ReflectionMethod|ReflectionProperty|ReflectionClassConstant $member): bool
                => $member->getAttributes() !== [],
        );
    }

    /**
     * @return iterable<SplFileInfo>
     */
    private function walkPhpFiles(
        string $directory,
    ): iterable {
        DiscoveryScope::countWalk();

        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($directory),
        );

        foreach ($iterator as $file) {
            if (
                $file->isDir()
                || $file->getExtension() !== 'php'
            ) {
                continue;
            }

            yield $file;
        }
    }
}
