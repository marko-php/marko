<?php

declare(strict_types=1);

use Marko\Core\Container\BindingRegistry;
use Marko\Core\Container\Container;
use Marko\Core\Module\ModuleManifest;
use Marko\Core\Upload\UploadedPathRegistry;
use Marko\Media\Service\UploadedFileChecker;
use Marko\Roadrunner\Http\Psr7RequestBridge;
use Nyholm\Psr7\ServerRequest;
use Nyholm\Psr7\Stream;
use Nyholm\Psr7\UploadedFile as Psr7UploadedFile;

/**
 * Bridges a request carrying one plainfile upload and returns the upload's temp path.
 */
function bridgeUploadedFile(
    Psr7RequestBridge $bridge,
    string $path,
): string {
    $psr7Request = (new ServerRequest('POST', 'https://example.test/upload'))
        ->withUploadedFiles([
            'avatar' => new Psr7UploadedFile(
                Stream::create(fopen($path, 'rb')),
                4,
                UPLOAD_ERR_OK,
                'a.txt',
                'text/plain',
            ),
        ]);

    return $bridge->bridge($psr7Request)->file('avatar')->tempPath();
}

describe('uploaded path registry wiring', function (): void {
    it('trusts the upload a worker request bridged and rejects another path in the media checker', function (): void {
        $registry = new UploadedPathRegistry();
        $checker = new UploadedFileChecker(sapi: 'cli', uploadedPathRegistry: $registry);
        $uploaded = tempnam(sys_get_temp_dir(), 'rr-upload-');
        $other = tempnam(sys_get_temp_dir(), 'rr-other-');
        file_put_contents($uploaded, 'data');

        $tempPath = bridgeUploadedFile(new Psr7RequestBridge($registry), $uploaded);

        expect($checker->isTrusted($tempPath))->toBeTrue()
            ->and($checker->isTrusted($other))->toBeFalse();

        unlink($uploaded);
        unlink($other);
    });

    it('injects the shared registry into the media checker the container builds', function (): void {
        $moduleConfig = require dirname(__DIR__) . '/packages/roadrunner/module.php';
        $container = new Container();
        (new BindingRegistry($container))->registerModule(new ModuleManifest(
            name: 'marko/roadrunner',
            version: 'dev',
            bindings: $moduleConfig['bindings'],
            singletons: $moduleConfig['singletons'],
        ));
        $uploaded = tempnam(sys_get_temp_dir(), 'rr-upload-');
        $other = tempnam(sys_get_temp_dir(), 'rr-other-');
        file_put_contents($uploaded, 'data');

        $bridge = new Psr7RequestBridge($container->get(UploadedPathRegistry::class));
        $tempPath = bridgeUploadedFile($bridge, $uploaded);
        $checker = new UploadedFileChecker(
            sapi: 'cli',
            uploadedPathRegistry: $container->get(UploadedPathRegistry::class),
        );
        $resolved = $container->get(UploadedFileChecker::class);

        expect($resolved)->toBeInstanceOf(UploadedFileChecker::class)
            ->and($checker->isTrusted($tempPath))->toBeTrue()
            ->and($resolved->isTrusted($tempPath))->toBeTrue()
            ->and($resolved->isTrusted($other))->toBeFalse();

        unlink($uploaded);
        unlink($other);
    });
});
