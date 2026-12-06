<?php

namespace Tests\Helpers;

use GdImage;
use Spatie\MediaLibrary\Downloaders\Downloader;

/**
 * Offline cover download for media-library tests.
 *
 * The media library's default downloader copies the URL with PHP's own
 * stream wrapper, which Http::fake() cannot intercept. Every BGG sync test
 * that reached the cover step therefore performed a real network request
 * and — having no reachable image — never produced a cover. Binding this
 * downloader through config('media-library.media_downloader') keeps the step
 * instant and offline, and records every requested URL, so a test can
 * assert that a sync with nothing to fetch really fetched nothing.
 */
final class FakeCoverDownloader implements Downloader
{
    /** @var list<string> */
    private static array $downloaded = [];

    public function getTempFile(string $url): string
    {
        self::$downloaded[] = $url;

        $temporaryFile = tempnam(sys_get_temp_dir(), 'fake-cover');
        assert(is_string($temporaryFile));

        $image = imagecreatetruecolor(24, 24);
        assert($image instanceof GdImage);
        imagejpeg($image, $temporaryFile);

        return $temporaryFile;
    }

    /**
     * Every URL requested since the last reset, oldest first.
     *
     * @return list<string>
     */
    public static function downloaded(): array
    {
        return self::$downloaded;
    }

    public static function reset(): void
    {
        self::$downloaded = [];
    }
}
