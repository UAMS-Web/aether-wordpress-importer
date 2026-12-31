<?php

declare(strict_types=1);

/**
 * Tests the location creator's private helpers directly: the export terms it caches per
 * parser, the categories and postmeta it reads from an item, and when it hands a body to
 * the converter (#7).
 *
 * @command  php vendor/bin/pest tests/Integration/LocationEntryCreatorHelpersTest.php
 */

use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Call one of the creator's private helpers.
 *
 * @param  LocationEntryCreator  $creator  The creator
 * @param  string  $method  The helper
 * @param  mixed  ...$arguments  Its arguments
 * @return mixed What it returned
 */
function locationCreatorCall(LocationEntryCreator $creator, string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(LocationEntryCreator::class, $method)->invoke($creator, ...$arguments);
}

/**
 * One `<wp:term>` element.
 *
 * @param  string  $taxonomy  The taxonomy
 * @param  string  $id  The term id
 * @param  string  $slug  The slug
 * @param  string  $name  The name
 * @return SimpleXMLElement The element
 */
function locationHelperTerm(string $taxonomy, string $id, string $slug, string $name): SimpleXMLElement
{
    $xml = simplexml_load_string(
        '<rss xmlns:wp="http://wordpress.org/export/1.2/"><wp:term>'
        ."<wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$taxonomy}</wp:term_taxonomy>"
        ."<wp:term_slug>{$slug}</wp:term_slug><wp:term_name>{$name}</wp:term_name>"
        .'</wp:term></rss>'
    );

    if (! $xml instanceof SimpleXMLElement) {
        throw new RuntimeException('Could not build a term.');
    }

    return $xml->children('wp', true)->term;
}

/**
 * One location `<item>` element, from the markup inside it.
 *
 * @param  string  $inner  The markup
 * @return SimpleXMLElement The element
 */
function locationHelperItem(string $inner): SimpleXMLElement
{
    $xml = simplexml_load_string('<rss xmlns:wp="http://wordpress.org/export/1.2/"><item>'.$inner.'</item></rss>');

    if (! $xml instanceof SimpleXMLElement) {
        throw new RuntimeException('Could not build an item.');
    }

    return $xml->item;
}

/**
 * A parser whose terms are fixed, counting how often they are read.
 */
final class LocationHelperParser extends XmlParser
{
    /**
     * How many times the terms were read.
     */
    public int $reads = 0;

    /**
     * @param  array<int|string, mixed>  $terms  The terms to return
     */
    public function __construct(private readonly array $terms) {}

    /**
     * Count the read and return the fixed terms.
     *
     * @return array<int|string, mixed> The terms
     */
    public function getTerms(): array
    {
        $this->reads++;

        return $this->terms;
    }
}

/**
 * A converter that records each call and returns a fixed body.
 */
final class LocationHelperConverter extends ContentProcessor
{
    /**
     * The HTML and title of each call, in order.
     *
     * @var list<array{html: string, title: string}>
     */
    public array $calls = [];

    /**
     * Build the converter without `ContentProcessor`'s constructor, which needs the host app.
     *
     * @return self The converter
     */
    public static function make(): self
    {
        return new ReflectionClass(self::class)->newInstanceWithoutConstructor();
    }

    /**
     * Record the call and return a one-paragraph body.
     *
     * @param  string  $content  The HTML
     * @param  string  $site  The site handle
     * @param  AssetImporter  $assetImporter  The asset importer
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $pageTitle  The location title
     * @param  string  $pageId  The WordPress post id
     * @param  string  $pageLink  The location URL
     * @param  array<int|string, mixed>  $attachments  Attachment elements
     * @param  array<int|string, mixed>  $terms  Term elements
     * @param  array<int|string, mixed>  $items  Items
     * @param  array<int|string, mixed>  $data  The entry data so far
     * @param  string  $collectionHandle  The collection handle
     * @param  ?string  $pageSlug  The entry slug
     * @param  ?string  $statamicEntryId  The entry id
     * @return array{content: mixed, page_builder: array<int|string, mixed>} The body
     */
    public function process(
        string $content,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $pageTitle = '',
        string $pageId = '',
        string $pageLink = '',
        array $attachments = [],
        array $terms = [],
        array $items = [],
        array $data = [],
        string $collectionHandle = '',
        ?string $pageSlug = null,
        ?string $statamicEntryId = null
    ): array {
        $this->calls[] = ['html' => $content, 'title' => $pageTitle];

        return ['content' => [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]], 'page_builder' => []];
    }
}

/**
 * Convert a body through the creator's `toBard()`.
 *
 * @param  LocationHelperConverter  $converter  The converter
 * @param  string  $html  The body
 * @param  string  $title  The location title
 * @return mixed The Bard document, or null
 */
function locationHelperBard(LocationHelperConverter $converter, string $html, string $title = 'Main Clinic'): mixed
{
    return locationCreatorCall(
        new LocationEntryCreator,
        'toBard',
        $html,
        'about',
        'location',
        'default',
        new AssetImporter,
        new BufferedOutput,
        new LocationHelperParser([]),
        $title,
        '201',
        'https://example.test/location/main-clinic/',
        [],
        'clinical_locations',
        'main-clinic',
        'id-main-clinic',
        $converter
    );
}

it('reads the export terms of a taxonomy once per parser', function (): void {
    $creator = new LocationEntryCreator;
    $parser = new LocationHelperParser([
        'not a term',
        locationHelperTerm('brand_organization', '7', 'uams-health', 'UAMS Health'),
        locationHelperTerm('service_line', '9', 'ortho', 'Orthopaedics'),
    ]);

    $first = locationCreatorCall($creator, 'exportTerms', $parser, 'brand_organization');
    $again = locationCreatorCall($creator, 'exportTerms', $parser, 'brand_organization');
    $other = locationCreatorCall($creator, 'exportTerms', $parser, 'service_line');

    expect($first)->toBe(['7' => ['slug' => 'uams-health', 'name' => 'UAMS Health']])
        ->and($again)->toBe($first)
        ->and($other)->toBe(['9' => ['slug' => 'ortho', 'name' => 'Orthopaedics']])
        ->and($parser->reads)->toBe(2);
});

it("reads a new parser's terms afresh", function (): void {
    $creator = new LocationEntryCreator;
    $old = new LocationHelperParser([locationHelperTerm('brand_organization', '7', 'old', 'Old')]);
    $new = new LocationHelperParser([locationHelperTerm('brand_organization', '7', 'new', 'New')]);

    locationCreatorCall($creator, 'exportTerms', $old, 'brand_organization');

    expect(locationCreatorCall($creator, 'exportTerms', $new, 'brand_organization'))->toBe(['7' => ['slug' => 'new', 'name' => 'New']])
        ->and(locationCreatorCall($creator, 'exportTerms', $old, 'brand_organization'))->toBe(['7' => ['slug' => 'old', 'name' => 'Old']])
        ->and($old->reads)->toBe(2);
});

it('trims the name of a category', function (): void {
    $item = locationHelperItem('<category domain="building" nicename="campus"><![CDATA[  Campus  ]]></category>');

    expect(locationCreatorCall(new LocationEntryCreator, 'categories', $item))
        ->toBe([['taxonomy' => 'building', 'slug' => 'campus', 'name' => 'Campus']]);
});

it('keeps the first value of a repeated meta key', function (): void {
    $item = locationHelperItem(
        '<wp:postmeta><wp:meta_key>phone</wp:meta_key><wp:meta_value>first</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>phone</wp:meta_key><wp:meta_value>second</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>fax</wp:meta_key><wp:meta_value>   </wp:meta_value></wp:postmeta>'
    );

    expect(locationCreatorCall(new LocationEntryCreator, 'postMeta', $item))->toBe(['phone' => 'first', 'fax' => '']);
});

it('treats a body of HTML5 whitespace entities as empty', function (string $html): void {
    $converter = LocationHelperConverter::make();

    expect(locationHelperBard($converter, $html))->toBeNull()
        ->and($converter->calls)->toBe([]);
})->with(['new line' => '<p>&NewLine;</p>', 'tab' => '&Tab;', 'non-breaking space' => '&nbsp;']);

it('converts a body with text, under the location title', function (string $title, string $expected): void {
    $converter = LocationHelperConverter::make();

    expect(locationHelperBard($converter, '<p>Hello</p>', $title))->toBe([['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Hello']]]])
        ->and($converter->calls)->toBe([['html' => '<p>Hello</p>', 'title' => $expected]]);
})->with(['titled' => ['Main Clinic', 'Main Clinic'], 'untitled' => ['', 'Untitled Location']]);
