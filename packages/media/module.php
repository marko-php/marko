<?php

declare(strict_types=1);

use Marko\Media\Contracts\AttachmentInterface;
use Marko\Media\Contracts\MediaAttachmentRepositoryInterface;
use Marko\Media\Contracts\MediaManagerInterface;
use Marko\Media\Contracts\MediaRepositoryInterface;
use Marko\Media\Contracts\UploadedFileCheckerInterface;
use Marko\Media\Contracts\UrlGeneratorInterface;
use Marko\Media\Repository\MediaAttachmentRepository;
use Marko\Media\Repository\MediaRepository;
use Marko\Media\Service\AttachmentManager;
use Marko\Media\Service\MediaManager;
use Marko\Media\Service\UploadedFileChecker;
use Marko\Media\Service\UrlGenerator;

return [
    'bindings' => [
        UploadedFileCheckerInterface::class => UploadedFileChecker::class,
        MediaManagerInterface::class => MediaManager::class,
        UrlGeneratorInterface::class => UrlGenerator::class,
        AttachmentInterface::class => AttachmentManager::class,
        MediaRepositoryInterface::class => MediaRepository::class,
        MediaAttachmentRepositoryInterface::class => MediaAttachmentRepository::class,
    ],
];
