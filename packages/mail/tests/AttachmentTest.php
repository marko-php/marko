<?php

declare(strict_types=1);

use Marko\Mail\Attachment;
use Marko\Mail\Exceptions\MessageException;

describe('Attachment', function (): void {
    beforeEach(function (): void {
        $this->directory = sys_get_temp_dir() . '/marko-mail-attachment-' . bin2hex(random_bytes(6));
        mkdir($this->directory);
    });

    afterEach(function (): void {
        foreach (array_diff(scandir($this->directory), ['.', '..']) as $file) {
            unlink($this->directory . '/' . $file);
        }

        rmdir($this->directory);
    });

    it('fromPath reads file content', function (): void {
        $testFile = $this->directory . '/test-attachment.txt';
        file_put_contents($testFile, 'Hello, World!');

        $attachment = Attachment::fromPath($testFile);

        expect($attachment->content)->toBe('Hello, World!');
    });

    it('fromPath uses filename as default name', function (): void {
        $testFile = $this->directory . '/my-document.pdf';
        file_put_contents($testFile, 'PDF content');

        $attachment = Attachment::fromPath($testFile);

        expect($attachment->name)->toBe('my-document.pdf');
    });

    it('fromPath throws MessageException for missing file', function (): void {
        expect(fn () => Attachment::fromPath('/nonexistent/file.txt'))
            ->toThrow(MessageException::class, "Attachment file not found: '/nonexistent/file.txt'");
    });

    it('fromPath detects mime type', function (): void {
        $testFile = $this->directory . '/test-image.png';
        // Create a minimal valid PNG file (8x8 transparent)
        $pngData = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAADklEQVQI12P4////GQYJAAAFRgF+O+bnIwAAAABJRU5ErkJggg==',
        );
        file_put_contents($testFile, $pngData);

        $attachment = Attachment::fromPath($testFile);

        expect($attachment->mimeType)->toBe('image/png');
    });

    it('fromContent stores raw content', function (): void {
        $content = 'Raw binary data here';

        $attachment = Attachment::fromContent($content, 'data.bin');

        expect($attachment->content)->toBe('Raw binary data here')
            ->and($attachment->name)->toBe('data.bin')
            ->and($attachment->mimeType)->toBe('application/octet-stream');
    });

    it('inline sets content ID', function (): void {
        $testFile = $this->directory . '/inline-image.png';
        $pngData = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAADklEQVQI12P4////GQYJAAAFRgF+O+bnIwAAAABJRU5ErkJggg==',
        );
        file_put_contents($testFile, $pngData);

        $attachment = Attachment::inline($testFile, 'logo');

        expect($attachment->contentId)->toBe('logo')
            ->and($attachment->content)->toBe($pngData)
            ->and($attachment->name)->toBe('inline-image.png');
    });

    it('is readonly', function (): void {
        $reflection = new ReflectionClass(Attachment::class);

        expect($reflection->isReadOnly())->toBeTrue();
    });

    it('detects various mime types', function (string $extension, string $content, string $expectedMime): void {
        $testFile = $this->directory . '/test-file.' . $extension;
        file_put_contents($testFile, $content);

        $attachment = Attachment::fromPath($testFile);

        expect($attachment->mimeType)->toBe($expectedMime);
    })->with([
        'plain text file' => ['txt', 'Hello, World!', 'text/plain'],
        'HTML file' => ['html', '<!DOCTYPE html><html lang=""><body>Test</body></html>', 'text/html'],
        'JSON file' => ['json', '{"key": "value"}', 'application/json'],
        'JPEG image' => [
            'jpg',
            base64_decode(
                '/9j/4AAQSkZJRgABAQEASABIAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/wAALCAABAAEBAREA/8QAFAABAAAAAAAAAAAAAAAAAAAACf/EABQQAQAAAAAAAAAAAAAAAAAAAAD/2gAIAQEAAD8AVN//2Q==',
            ),
            'image/jpeg',
        ],
        'GIF image' => [
            'gif',
            base64_decode('R0lGODlhAQABAIAAAAUEBAAAACH5BAEAAAEALAAAAAABAAEAAAICRAEAOw=='),
            'image/gif',
        ],
        'PDF document' => [
            'pdf',
            '%PDF-1.4' . "\n" . '1 0 obj<</Type/Catalog>>endobj',
            'application/pdf',
        ],
        'XML file' => ['xml', '<?xml version="1.0"?><root></root>', 'text/xml'],
    ]);

    it('handles special characters in filenames', function (string $filename): void {
        $testFile = $this->directory . '/' . $filename;
        file_put_contents($testFile, 'Test content');

        $attachment = Attachment::fromPath($testFile);

        expect($attachment->name)->toBe($filename);
    })->with([
        'spaces in filename' => ['my document.txt'],
        'unicode characters' => ['archivo_español.txt'],
        'multiple dots' => ['file.backup.2024.txt'],
        'hyphens and underscores' => ['my-file_name.txt'],
        'parentheses' => ['report (final).txt'],
        'ampersand' => ['tom & jerry.txt'],
        'plus sign' => ['file+extra.txt'],
        'at symbol' => ['email@backup.txt'],
        'exclamation mark' => ['urgent!.txt'],
        'numbers' => ['file123.txt'],
    ]);

    it('inline uses correct content disposition via contentId', function (): void {
        $testFile = $this->directory . '/inline-test.png';
        $pngData = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAgAAAAICAIAAABLbSncAAAADklEQVQI12P4////GQYJAAAFRgF+O+bnIwAAAABJRU5ErkJggg==',
        );
        file_put_contents($testFile, $pngData);

        $inline = Attachment::inline($testFile, 'my-logo');
        $regular = Attachment::fromPath($testFile);

        // Inline attachments have contentId set (indicating inline disposition)
        expect($inline->contentId)->toBe('my-logo')
            ->and($inline->name)->toBe('inline-test.png')
            ->and($inline->mimeType)->toBe('image/png')
            ->and($regular->contentId)->toBeNull()
            ->and($regular->name)->toBe('inline-test.png');

        // Regular attachments have null contentId (indicating attachment disposition)
    });

    it('inline allows custom name and mime type', function (): void {
        $testFile = $this->directory . '/inline-custom.txt';
        file_put_contents($testFile, 'Test content');

        $attachment = Attachment::inline(
            $testFile,
            'custom-id',
            'custom-name.jpg',
            'image/jpeg',
        );

        expect($attachment->contentId)->toBe('custom-id')
            ->and($attachment->name)->toBe('custom-name.jpg')
            ->and($attachment->mimeType)->toBe('image/jpeg');
    });

    it('inline throws for non-existent file', function (): void {
        expect(fn () => Attachment::inline('/nonexistent/file.png', 'id'))
            ->toThrow(MessageException::class, "Attachment file not found: '/nonexistent/file.png'");
    });

    it('rejects CR, LF or NUL in the attachment name', function (string $name): void {
        expect(fn () => Attachment::fromContent('data', $name))
            ->toThrow(MessageException::class, 'Header injection attempt detected in attachment name');
    })->with([
        'carriage return' => ["file\r.txt"],
        'line feed' => ["file\nContent-Type: text/html.txt"],
        'NUL byte' => ["file\0.txt"],
        'bare-LF dot sequence' => ["a\n.\r\nMAIL FROM:<evil@example.com>"],
    ]);

    it('rejects CR, LF or NUL in the mime type', function (string $mimeType): void {
        expect(fn () => Attachment::fromContent('data', 'file.txt', $mimeType))
            ->toThrow(MessageException::class, 'Header injection attempt detected in attachment mime type');
    })->with([
        'carriage return' => ["text/plain\r"],
        'line feed' => ["text/plain\nX-Injected: yes"],
        'NUL byte' => ["text/plain\0"],
    ]);

    it('rejects a mime type that is not a type/subtype token pair', function (string $mimeType): void {
        expect(fn () => Attachment::fromContent('data', 'file.txt', $mimeType))
            ->toThrow(MessageException::class, "Invalid attachment mime type: '$mimeType'");
    })->with([
        'no subtype' => ['text'],
        'empty' => [''],
        'with parameters' => ['text/plain; charset=UTF-8'],
        'quote' => ['text/"html'],
        'space' => ['text/ html'],
        'extra slash' => ['text/plain/html'],
    ]);

    it('accepts valid mime types', function (string $mimeType): void {
        expect(Attachment::fromContent('data', 'file.bin', $mimeType)->mimeType)->toBe($mimeType);
    })->with([
        ['application/octet-stream'],
        ['image/svg+xml'],
        ['application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
        ['application/x-www-form-urlencoded'],
    ]);

    it('rejects CR, LF or NUL in the content ID', function (string $contentId): void {
        $testFile = $this->directory . '/inline-cid-crlf.png';
        file_put_contents($testFile, 'png');

        expect(fn () => Attachment::inline($testFile, $contentId))
            ->toThrow(MessageException::class, 'Header injection attempt detected in attachment content ID');
    })->with([
        'carriage return' => ["logo\r"],
        'line feed' => ["logo>\nX-Injected: yes"],
        'NUL byte' => ["logo\0"],
    ]);

    it('rejects a content ID outside the RFC 5322 msg-id charset', function (string $contentId): void {
        $testFile = $this->directory . '/inline-cid-charset.png';
        file_put_contents($testFile, 'png');

        expect(fn () => Attachment::inline($testFile, $contentId))
            ->toThrow(MessageException::class, "Invalid attachment content ID: '$contentId'");
    })->with([
        'empty' => [''],
        'angle bracket' => ['logo>'],
        'space' => ['my logo'],
        'quote' => ['logo"'],
        'semicolon' => ['logo;x'],
        'non-ASCII' => ['logö'],
    ]);

    it('accepts content IDs in the RFC 5322 msg-id charset', function (string $contentId): void {
        $testFile = $this->directory . '/inline-cid-valid.png';
        file_put_contents($testFile, 'png');

        expect(Attachment::inline($testFile, $contentId)->contentId)->toBe($contentId);
    })->with([
        ['logo'],
        ['logo.v2-2024'],
        ['part1.abc123@example.com'],
        ["a!#$%&'*+/=?^_`{|}~b"],
    ]);
});
