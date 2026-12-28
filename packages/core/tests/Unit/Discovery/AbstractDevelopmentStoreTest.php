<?php

declare(strict_types=1);

use Marko\Core\Discovery\AbstractDevelopmentStore;
use Marko\Core\Discovery\DevelopmentClassNames;
use Marko\Core\Discovery\DevelopmentVendorFiles;
use Marko\Core\Path\ProjectPaths;

it('shares one base class between the two development stores', function (): void {
    $projectPaths = new ProjectPaths(sys_get_temp_dir());

    expect(new DevelopmentClassNames($projectPaths))->toBeInstanceOf(AbstractDevelopmentStore::class)
        ->and(new DevelopmentVendorFiles($projectPaths))->toBeInstanceOf(AbstractDevelopmentStore::class);
});
