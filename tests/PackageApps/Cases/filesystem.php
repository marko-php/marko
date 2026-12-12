<?php

declare(strict_types=1);

use Marko\Core\Application;
use Marko\Tests\PackageApps\PackageCase;
use PackageApps\Filesystem\Notebook;

return new PackageCase(
    with: ['filesystem-local'],
    files: [
        'config/filesystem.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            return [
                'default' => 'main',
                'disks' => [
                    'main' => ['driver' => 'local', 'path' => 'storage/main'],
                    'archive' => ['driver' => 'local', 'path' => 'storage/archive'],
                ],
            ];
            PHP,
        ...packageAppModule('PackageApps\\Filesystem\\'),
        'app/package-app/src/Notebook.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace PackageApps\Filesystem;

            use Marko\Filesystem\Contracts\FilesystemInterface;
            use Marko\Filesystem\Contracts\FilesystemManagerInterface;
            use Marko\Filesystem\Values\DirectoryEntry;

            readonly class Notebook
            {
                public function __construct(
                    private FilesystemInterface $filesystem,
                    private FilesystemManagerInterface $filesystemManager,
                ) {}

                public function save(
                    string $name,
                    string $text,
                ): void {
                    $this->filesystem->write("notes/$name", $text);
                }

                public function read(
                    string $name,
                ): string {
                    return $this->filesystem->read("notes/$name");
                }

                public function has(
                    string $name,
                ): bool {
                    return $this->filesystem->exists("notes/$name");
                }

                public function remove(
                    string $name,
                ): void {
                    $this->filesystem->delete("notes/$name");
                }

                /**
                 * @return list<string>
                 */
                public function names(): array
                {
                    $names = array_map(
                        fn (DirectoryEntry $entry): string => $entry->basename(),
                        $this->filesystem->listDirectory('notes')->files(),
                    );
                    sort($names);

                    return $names;
                }

                public function archive(
                    string $name,
                    string $text,
                ): void {
                    $this->filesystemManager->disk('archive')->write("notes/$name", $text);
                }

                public function archived(
                    string $name,
                ): string {
                    return $this->filesystemManager->disk('archive')->read("notes/$name");
                }
            }
            PHP,
    ],
    use: function (Application $app): void {
        $notebook = $app->container->get(Notebook::class);

        $notebook->save('a.txt', 'first');
        $notebook->save('b.txt', 'second');

        expect($notebook->names())->toBe(['a.txt', 'b.txt'])
            ->and($notebook->read('b.txt'))->toBe('second')
            ->and(file_get_contents(getcwd() . '/storage/main/notes/b.txt'))->toBe('second');

        $notebook->remove('a.txt');

        expect($notebook->names())->toBe(['b.txt'])
            ->and($notebook->has('a.txt'))->toBeFalse()
            ->and(file_exists(getcwd() . '/storage/main/notes/a.txt'))->toBeFalse();

        $notebook->archive('old.txt', 'archived');

        expect($notebook->archived('old.txt'))->toBe('archived')
            ->and($notebook->has('old.txt'))->toBeFalse()
            ->and($notebook->names())->toBe(['b.txt'])
            ->and(file_get_contents(getcwd() . '/storage/archive/notes/old.txt'))->toBe('archived');
    },
);
