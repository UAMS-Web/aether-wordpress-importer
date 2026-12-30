<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Http;
use LogicException;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetDownloader;

/**
 * Answers the file downloads an import test makes with small valid files, so
 * the test does not fetch them from the live site (#882).
 *
 * Each test file passes the exact URLs its export carries. Laravel uses the
 * first registered fake that matches, so a pattern that matched a whole host
 * would shadow a fake a single test registers later, and would also answer an
 * address the importer got wrong.
 */
final class DownloadFakes
{
    /**
     * Answer each URL with a small file of the type its extension names.
     *
     * @param  list<string>  $urls  The exact URLs to answer
     */
    public static function register(array $urls): void
    {
        $responses = [];
        foreach ($urls as $url) {
            [$type, $body] = self::fileFor($url);

            // A new response per request: a shared one's body is already read when a second download streams it
            $answer = static fn (): PromiseInterface => Http::response($body, 200, ['Content-Type' => $type]);
            $responses[$url] = $answer;

            // An image is asked for with a query string that no cache holds (#1270)
            $responses[$url.'?'.AssetDownloader::ORIGINAL_QUERY_KEY.'=*'] = $answer;
        }

        Http::fake($responses);
    }

    /**
     * The small file that answers a URL, by its extension.
     *
     * @param  string  $url  The file's URL
     * @return array{string, string} The content type and the file's bytes
     *
     * @throws LogicException When no small file exists for the extension
     */
    private static function fileFor(string $url): array
    {
        $extension = strtolower(pathinfo($url, PATHINFO_EXTENSION));

        return match ($extension) {
            'jpg' => ['image/jpeg', UploadedFile::fake()->image('image.jpg', 40, 30)->getContent()],
            'pdf' => ['application/pdf', "%PDF-1.4\n1 0 obj\n<<>>\nendobj\ntrailer\n<<>>\n%%EOF\n"],
            // Ten silent MPEG-1 Layer III frames (128 kbit/s, 44.1 kHz, 417 bytes each)
            'mp3' => ['audio/mpeg', str_repeat("\xFF\xFB\x90\x64".str_repeat("\0", 413), 10)],
            default => throw new LogicException("No small file to answer {$url} with."),
        };
    }
}
