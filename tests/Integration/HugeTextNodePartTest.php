<?php

declare(strict_types=1);

/**
 * Tests that an export part holding one text node over libxml's 10 MB limit is read
 * the way any other part is (wordpress-importer#895): the link lookup and
 * `XpathHelper::findItemByPostId()` resolve an item in it, `XmlParser` and
 * `XmlStreamParser` still reach every item around the large one, and a part that
 * cannot be parsed at all is reported once in the run's warnings with its name.
 *
 * @command  php vendor/bin/pest tests/Integration/HugeTextNodePartTest.php
 */

use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlStreamParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    // A link that falls through to fetching its page must not reach the network
    Http::preventStrayRequests();
    LinkProcessor::clearDeferredData();
    ImportWarningManager::clearWarnings();

    $this->exportDirectory = sys_get_temp_dir().'/huge-text-node-'.bin2hex(random_bytes(6));
    File::ensureDirectoryExists($this->exportDirectory);
});

afterEach(function (): void {
    LinkProcessor::clearDeferredData();
    ImportWarningManager::clearWarnings();

    File::deleteDirectory($this->exportDirectory);
});

/**
 * A post item, with a body of the given size in bytes.
 */
function hugeNodeItem(string $id, string $name, string $link, int $bodyBytes = 0): string
{
    return "<item><title>{$name}</title><link>{$link}</link><wp:post_id>{$id}</wp:post_id>"
        ."<wp:post_name>{$name}</wp:post_name><wp:post_parent>0</wp:post_parent>"
        .'<wp:post_type>page</wp:post_type><wp:status>publish</wp:status>'
        .'<content:encoded>'.str_repeat('a', $bodyBytes).'</content:encoded></item>';
}

/**
 * Write an export part holding the given items, and return its path.
 */
function hugeNodePart(string $directory, string $name, string ...$items): string
{
    $path = $directory.'/'.$name;

    File::put(
        $path,
        '<?xml version="1.0" encoding="UTF-8"?><rss xmlns:wp="http://wordpress.org/export/1.2/"'
        .' xmlns:content="http://purl.org/rss/1.0/modules/content/"><channel>'
        .'<wp:base_blog_url>http://93.184.216.34/site</wp:base_blog_url>'.implode('', $items).'</channel></rss>'
    );

    return $path;
}

/**
 * Run the processor's private link lookup.
 *
 * @return array<mixed, mixed>|null
 */
function hugeNodeLookup(string $url, string $path): ?array
{
    // The host app turns a warning into an exception, so a warning fails the test
    set_error_handler(static function (int $level, string $message): never {
        throw new ErrorException($message, 0, $level);
    });

    try {
        $found = new ReflectionMethod(LinkProcessor::class, 'findPostDataByUrl')->invoke(new LinkProcessor, $url, $path);

        return is_array($found) ? $found : null;
    } finally {
        restore_error_handler();
    }
}

/** One byte over libxml's text node limit. */
const HUGE_NODE_BYTES = 10 * 1024 * 1024 + 1;

it('resolves a link in a part with a text node over 10 MB', function (): void {
    $path = hugeNodePart(
        $this->exportDirectory,
        'huge.xml',
        hugeNodeItem('7', 'big-page', 'http://93.184.216.34/site/big-page/', HUGE_NODE_BYTES),
        hugeNodeItem('8', 'small-page', 'http://93.184.216.34/site/small-page/')
    );

    $big = hugeNodeLookup('http://93.184.216.34/site/big-page/', $path);
    $small = hugeNodeLookup('http://93.184.216.34/site/small-page/', $path);

    expect($big)->not->toBeNull()
        ->and($big['post_id'] ?? null)->toBe('7')
        ->and($small)->not->toBeNull()
        ->and($small['post_id'] ?? null)->toBe('8')
        ->and(ImportWarningManager::getWarnings('content', 'unparseable_export_part'))->toBe([]);
});

it('finds an item by post id in a part with a text node over 10 MB', function (): void {
    $path = hugeNodePart(
        $this->exportDirectory,
        'huge.xml',
        hugeNodeItem('7', 'big-page', 'http://93.184.216.34/site/big-page/', HUGE_NODE_BYTES),
        hugeNodeItem('8', 'small-page', 'http://93.184.216.34/site/small-page/')
    );

    $item = XpathHelper::findItemByPostId($path, '8');

    expect($item)->not->toBeNull()
        ->and((string) $item?->children('wp', true)->post_name)->toBe('small-page');
});

it('counts the items of a part with a text node over 10 MB in XmlParser', function (): void {
    $path = hugeNodePart(
        $this->exportDirectory,
        'huge.xml',
        hugeNodeItem('7', 'big-page', 'http://93.184.216.34/site/big-page/', HUGE_NODE_BYTES),
        hugeNodeItem('8', 'small-page', 'http://93.184.216.34/site/small-page/')
    );

    $parser = new XmlParser;
    $parser->parse($path);

    expect($parser->getContentTypes())->toBe([['page', 2]]);
});

it('reads the terms, tags and categories after a text node over 10 MB in XmlParser', function (): void {
    // The channel-level readers stream the part, so the large node comes before the terms
    $path = hugeNodePart(
        $this->exportDirectory,
        'huge.xml',
        '<description>'.str_repeat('a', HUGE_NODE_BYTES).'</description>',
        '<wp:term><wp:term_id>2</wp:term_id><wp:term_taxonomy>topic</wp:term_taxonomy><wp:term_slug>heart</wp:term_slug></wp:term>',
        '<wp:tag><wp:term_id>3</wp:term_id><wp:tag_slug>cardiology</wp:tag_slug></wp:tag>',
        '<wp:category><wp:term_id>4</wp:term_id><wp:category_nicename>news</wp:category_nicename></wp:category>'
    );

    $parser = new XmlParser;
    $parser->setFilePath($path);

    $terms = $parser->getTerms();
    $tags = $parser->getTags();
    $categories = $parser->getCategories();

    // The slug each reader found, read from its wp child element
    $slug = static function (mixed $node, string $child): string {
        $element = $node instanceof SimpleXMLElement ? $node->children('wp', true)->{$child} : null;

        return $element instanceof SimpleXMLElement ? (string) $element : '';
    };

    expect($terms)->toHaveCount(1)
        ->and($tags)->toHaveCount(1)
        ->and($categories)->toHaveCount(1)
        ->and($slug($terms[0] ?? null, 'term_slug'))->toBe('heart')
        ->and($slug($tags[0] ?? null, 'tag_slug'))->toBe('cardiology')
        ->and($slug($categories[0] ?? null, 'category_nicename'))->toBe('news');
});

it('streams every item around one with a text node over 10 MB', function (): void {
    $path = hugeNodePart(
        $this->exportDirectory,
        'huge.xml',
        hugeNodeItem('6', 'first-page', 'http://93.184.216.34/site/first-page/'),
        hugeNodeItem('7', 'big-page', 'http://93.184.216.34/site/big-page/', HUGE_NODE_BYTES),
        hugeNodeItem('8', 'last-page', 'http://93.184.216.34/site/last-page/')
    );

    $stream = new XmlStreamParser($path);
    $names = [];

    foreach ($stream->streamItems('page') as $item) {
        $names[] = (string) $item->children('wp', true)->post_name;
    }

    expect($names)->toBe(['first-page', 'big-page', 'last-page'])
        ->and($stream->countItems('page'))->toBe(3);
});

it('reports a part it cannot parse once, with its name, however many lookups reach it', function (): void {
    $path = $this->exportDirectory.'/broken.xml';
    File::put($path, '<?xml version="1.0"?><rss><channel><item><link>unclosed');

    // Neither link is in the part, so each falls through to fetching its page, which is
    // not found; the stray-request guard refuses any request not faked here (#883)
    Http::fake(['93.184.216.34/site/*' => Http::response('', 404)]);

    // Two links, each reading the same part; neither can resolve
    $first = hugeNodeLookup('http://93.184.216.34/site/one/', $path);
    $second = hugeNodeLookup('http://93.184.216.34/site/two/', $path);

    $warnings = ImportWarningManager::getWarnings('content', 'unparseable_export_part');

    expect($first)->toBeNull()
        ->and($second)->toBeNull()
        ->and($warnings)->toHaveCount(1)
        ->and(data_get($warnings, '0.part'))->toBe('broken.xml');

    // libxml's own message, trimmed of the line break it ends with
    $reason = data_get($warnings, '0.reason');

    expect($reason)->toBeString()
        ->not->toBe('')
        ->not->toBe('unknown')
        ->and(is_string($reason) && $reason === trim($reason))->toBeTrue();
});

it('leaves no libxml error behind from a part it cannot parse', function (): void {
    $path = $this->exportDirectory.'/broken.xml';
    File::put($path, '<?xml version="1.0"?><rss><channel><item><link>unclosed');

    // With internal errors on beforehand, restoring the mode does not clear the buffer
    $before = libxml_use_internal_errors(true);
    libxml_clear_errors();

    try {
        expect(XpathHelper::loadPart($path))->toBeFalse()
            ->and(libxml_get_errors())->toBe([]);
    } finally {
        libxml_clear_errors();
        libxml_use_internal_errors($before);
    }
});

it('leaves the libxml error mode as it found it', function (): void {
    $path = hugeNodePart($this->exportDirectory, 'ok.xml', hugeNodeItem('8', 'small-page', 'http://x/'));

    $before = libxml_use_internal_errors(false);

    try {
        XpathHelper::loadPart($path);

        expect(libxml_use_internal_errors(false))->toBeFalse();
    } finally {
        libxml_use_internal_errors($before);
    }
});
