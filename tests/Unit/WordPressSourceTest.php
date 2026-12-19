<?php

declare(strict_types=1);

/**
 * Tests `WordPressSource`, the `wordpress_source` key that names the WordPress post or term an
 * imported entity came from, with its site (#914, #928).
 *
 * @command  php vendor/bin/pest tests/Unit/WordPressSourceTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Build a WXR `<item>` carrying the given post id, or none.
 *
 * @param  ?string  $postId  The `wp:post_id`, or null to leave it out
 * @return SimpleXMLElement The item
 */
function wordPressSourceItem(
    ?string $postId
): SimpleXMLElement {
    $postIdNode = $postId === null ? '' : "<wp:post_id>{$postId}</wp:post_id>";
    $rss = simplexml_load_string(<<<XML
    <rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
        <channel>
            <item>
                <title>A post</title>
                {$postIdNode}
            </item>
        </channel>
    </rss>
    XML);

    // The fixture is authored here, so a parse failure is a test bug, not a data case
    if (! $rss instanceof SimpleXMLElement || ! $rss->channel->item instanceof SimpleXMLElement) {
        throw new RuntimeException('Test fixture XML failed to parse');
    }

    return $rss->channel->item;
}

describe('building a value', function (): void {
    it('builds a post value and a term value', function (): void {
        expect(WordPressSource::make('uamshealth.com', 42, WordPressSource::POST))->toBe(['site' => 'uamshealth.com', 'id' => 42, 'type' => 'post'])
            ->and(WordPressSource::make('uamshealth.com/northwest', 7, WordPressSource::TERM))->toBe(['site' => 'uamshealth.com/northwest', 'id' => 7, 'type' => 'term']);
    });

    it('refuses a value that names no one object', function (string $site, int $id, string $type, string $message): void {
        expect(static fn (): array => WordPressSource::make($site, $id, $type))->toThrow(InvalidArgumentException::class, $message);
    })->with([
        'a blank site' => ['', 42, 'post', 'A WordPress source needs a site.'],
        'a zero id' => ['uamshealth.com', 0, 'post', 'A WordPress source needs a positive id, not 0.'],
        'a negative id' => ['uamshealth.com', -3, 'post', 'A WordPress source needs a positive id, not -3.'],
        'an unknown type' => ['uamshealth.com', 42, 'attachment', "A WordPress source is a post or a term, not 'attachment'."],
    ]);

    it('names the key it is stored under', function (): void {
        expect(WordPressSource::KEY)->toBe('wordpress_source');
    });
});

describe('reading a value back', function (): void {
    it('reads back every value it builds', function (string $site, int $id, string $type): void {
        $value = WordPressSource::make($site, $id, $type);

        expect(WordPressSource::read($value))->toBe($value);
    })->with([
        'a post' => ['uamshealth.com', 1, 'post'],
        'a term on a subsite' => ['uamshealth.com/northwest', 98765, 'term'],
        'a site with a port' => ['localhost:8080/news', 3, 'post'],
    ]);

    it('reads an id a reload gave back as a string of digits', function (): void {
        expect(WordPressSource::read(['site' => 'uamshealth.com', 'id' => '42', 'type' => 'term']))->toBe(['site' => 'uamshealth.com', 'id' => 42, 'type' => 'term']);
    });

    it('reads nothing from a value that is not a complete, valid one', function (mixed $value): void {
        expect(WordPressSource::read($value))->toBeNull();
    })->with([
        'null' => [null],
        'a bare id' => [42],
        'an object that only acts as an array' => [new ArrayObject(['site' => 'uamshealth.com', 'id' => 42, 'type' => 'post'])],
        'an empty array' => [[]],
        'no site' => [['id' => 42, 'type' => 'post']],
        'no id' => [['site' => 'uamshealth.com', 'type' => 'post']],
        'no type' => [['site' => 'uamshealth.com', 'id' => 42]],
        'a blank site' => [['site' => '', 'id' => 42, 'type' => 'post']],
        'a site that is not text' => [['site' => 5, 'id' => 42, 'type' => 'post']],
        'a zero id' => [['site' => 'uamshealth.com', 'id' => 0, 'type' => 'post']],
        'an id that is not digits' => [['site' => 'uamshealth.com', 'id' => '4x', 'type' => 'post']],
        'a negative id as text' => [['site' => 'uamshealth.com', 'id' => '-4', 'type' => 'post']],
        'a fractional id' => [['site' => 'uamshealth.com', 'id' => 4.0, 'type' => 'post']],
        'an unknown type' => [['site' => 'uamshealth.com', 'id' => 42, 'type' => 'page']],
        'a type that is not text' => [['site' => 'uamshealth.com', 'id' => 42, 'type' => 1]],
    ]);
});

describe('the site key', function (): void {
    it('reduces a site URL to its host, port and path', function (string $url, string $key): void {
        expect(WordPressSource::siteKey($url))->toBe($key);
    })->with([
        'a root site' => ['https://uamshealth.com', 'uamshealth.com'],
        'a trailing slash' => ['https://uamshealth.com/', 'uamshealth.com'],
        'a subsite' => ['https://uamshealth.com/northwest/', 'uamshealth.com/northwest'],
        'an uppercase host, keeping the path case' => ['https://UAMSHealth.com/NorthWest', 'uamshealth.com/NorthWest'],
        'a port' => ['http://localhost:8080/news', 'localhost:8080/news'],
        'surrounding space' => ['  https://uamshealth.com/news/  ', 'uamshealth.com/news'],
        'a query, which is dropped' => ['https://uamshealth.com/news?x=1', 'uamshealth.com/news'],
    ]);

    it('gives no key for a URL with no host', function (string $url): void {
        expect(WordPressSource::siteKey($url))->toBeNull();
    })->with([
        'blank' => [''],
        'a bare path' => ['/news'],
        'a malformed URL' => ['http://:80'],
    ]);
});

describe('stamping data', function (): void {
    it('stamps a post and a term from the export\'s site URL and id', function (): void {
        expect(WordPressSource::stamp('https://uamshealth.com/news/', '42', WordPressSource::POST))->toBe(['wordpress_source' => ['site' => 'uamshealth.com/news', 'id' => 42, 'type' => 'post']])
            ->and(WordPressSource::stamp('https://uamshealth.com', 7, WordPressSource::TERM))->toBe(['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 7, 'type' => 'term']])
            ->and(WordPressSource::stamp('https://uamshealth.com', ' 9 ', WordPressSource::TERM))->toBe(['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 9, 'type' => 'term']]);
    });

    it('reads an id as the export carries it', function (int|string $id, ?int $expected): void {
        expect(WordPressSource::id($id))->toBe($expected);
    })->with([
        'digits' => ['42', 42],
        'a number' => [42, 42],
        'the smallest id' => ['1', 1],
        'padded with spaces' => [' 42 ', 42],
        'zero' => ['0', null],
        'zero as a number' => [0, null],
        'a negative number' => [-1, null],
        'digits then letters' => ['12abc', null],
        'blank' => ['', null],
    ]);

    it('stamps the smallest id a WordPress object can have', function (): void {
        expect(WordPressSource::stamp('https://uamshealth.com', 1, WordPressSource::POST))->toBe(['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 1, 'type' => 'post']])
            ->and(WordPressSource::stamp('https://uamshealth.com', '1', WordPressSource::POST))->toBe(['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 1, 'type' => 'post']]);
    });

    it('stamps nothing it could not name one object by', function (string $siteUrl, int|string $id): void {
        expect(WordPressSource::stamp($siteUrl, $id, WordPressSource::POST))->toBe([]);
    })->with([
        'no site URL' => ['', '42'],
        'a site URL with no host' => ['/news', '42'],
        'a blank id' => ['https://uamshealth.com', ''],
        'a zero id' => ['https://uamshealth.com', '0'],
        'a zero id as a number' => ['https://uamshealth.com', 0],
        'an id that is not digits' => ['https://uamshealth.com', '4x'],
        'a negative id' => ['https://uamshealth.com', -1],
        'a negative id as text' => ['https://uamshealth.com', '-1'],
    ]);

    it('reads back what it stamps', function (): void {
        $stamp = WordPressSource::stamp('https://uamshealth.com/northwest', '15', WordPressSource::TERM);

        expect(WordPressSource::read($stamp[WordPressSource::KEY] ?? null))->toBe(['site' => 'uamshealth.com/northwest', 'id' => 15, 'type' => 'term']);
    });

    it('stamps an item with its post id', function (): void {
        expect(WordPressSource::forItem('https://uamshealth.com/', wordPressSourceItem('4207')))->toBe(['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 4207, 'type' => 'post']]);
    });

    it('stamps nothing for an item with no post id', function (): void {
        expect(WordPressSource::forItem('https://uamshealth.com/', wordPressSourceItem(null)))->toBe([]);
    });
});
