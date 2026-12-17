<?php

declare(strict_types=1);

namespace Marko\Filesystem\Tests\Feature\CapabilityPlugin;

use Marko\Core\Application;
use Marko\Filesystem\Contracts\FilesystemManagerInterface;
use Marko\Filesystem\Contracts\RangedReadInterface;

describe('a capability of a disk with a plugin on FilesystemInterface', function (): void {
    beforeEach(function (): void {
        $this->base = createIntegrationProject(['core', 'config', 'filesystem', 'filesystem-local']);
        $namespace = 'CapabilityPlugin' . bin2hex(random_bytes(6));

        makeIntegrationDirectory("$this->base/config");
        makeIntegrationDirectory("$this->base/app/shop/src");

        file_put_contents(
            "$this->base/config/filesystem.php",
            "<?php\n\nreturn ['default' => 'local', 'disks' => " . var_export([
                'local' => ['driver' => 'local', 'path' => 'storage', 'public' => false],
            ], true) . "];\n",
        );

        file_put_contents(
            "$this->base/app/shop/composer.json",
            json_encode([
                'name' => 'app/shop',
                'autoload' => ['psr-4' => ["$namespace\\" => 'src/']],
                'extra' => ['marko' => ['module' => true]],
            ], JSON_THROW_ON_ERROR),
        );

        file_put_contents(
            "$this->base/app/shop/src/RangedLocalFilesystem.php",
            <<<PHP
                <?php

                declare(strict_types=1);

                namespace $namespace;

                use Marko\Core\Attributes\Preference;
                use Marko\Filesystem\Contracts\RangedReadInterface;
                use Marko\Filesystem\Local\Filesystem\LocalFilesystem;

                #[Preference(replaces: LocalFilesystem::class)]
                readonly class RangedLocalFilesystem extends LocalFilesystem implements RangedReadInterface
                {
                    public function readRange(
                        string \$path,
                        int \$offset,
                        ?int \$length = null,
                    ): iterable {
                        return ['ranged'];
                    }
                }
                PHP,
        );

        file_put_contents(
            "$this->base/app/shop/src/ExistsPlugin.php",
            <<<PHP
                <?php

                declare(strict_types=1);

                namespace $namespace;

                use Marko\Core\Attributes\After;
                use Marko\Core\Attributes\Plugin;
                use Marko\Filesystem\Contracts\FilesystemInterface;

                #[Plugin(target: FilesystemInterface::class)]
                class ExistsPlugin
                {
                    #[After]
                    public function exists(
                        bool \$result,
                    ): bool {
                        return true;
                    }
                }
                PHP,
        );

        $this->app = Application::boot($this->base);
    });

    afterEach(function (): void {
        $this->app->shutdown();
        removeIntegrationProject($this->base);
    });

    it('finds the capability of a disk with a plugin on FilesystemInterface', function (): void {
        $manager = $this->app->container->get(FilesystemManagerInterface::class);
        $disk = $manager->disk('local');

        $capability = $manager->capability(RangedReadInterface::class, 'local');

        expect($disk->exists('missing.txt'))->toBeTrue()
            ->and($capability)->toBeInstanceOf(RangedReadInterface::class)
            ->toBe($disk)
            ->and(iterator_to_array($capability->readRange('a.txt', 0)))->toBe(['ranged']);
    });
});
