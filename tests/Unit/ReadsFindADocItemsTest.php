<?php

declare(strict_types=1);

/**
 * Tests the item reading the Find-a-Doc creators share (#7, #8): the export's terms and term
 * meta of a taxonomy, read once per export; an item's categories and postmeta; the rich text
 * handed to the Bard converter, and the values a mapper left out, reported.
 *
 * @command  php vendor/bin/pest tests/Unit/ReadsFindADocItemsTest.php
 */

use Statamic\Facades\Collection;
use Statamic\Fields\Blueprint;
use Statamic\Fields\Field;
use Statamic\Fieldtypes\Bard;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ClassicQuotes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * A creator using the trait, with each reader made public.
 */
final class ReadsFindADocItemsHost
{
    use ReadsFindADocItems;

    /**
     * What the items are called.
     */
    public const string ITEM_LABEL = 'Location';

    /**
     * The export's terms of a taxonomy.
     *
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $taxonomy  The taxonomy
     * @return array<array-key, array{slug: string, name: string}> The terms, by term id
     */
    public function terms(XmlParser $xmlParser, string $taxonomy): array
    {
        return $this->exportTerms($xmlParser, $taxonomy);
    }

    /**
     * One meta value of each of a taxonomy's terms.
     *
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $taxonomy  The taxonomy
     * @param  string  $metaKey  The meta key
     * @return array<array-key, string> The values, by term id
     */
    public function termMeta(XmlParser $xmlParser, string $taxonomy, string $metaKey): array
    {
        return $this->exportTermMeta($xmlParser, $taxonomy, $metaKey);
    }

    /**
     * An item's categories.
     *
     * @param  SimpleXMLElement  $item  The item
     * @return list<array{taxonomy: string, slug: string, name: string}> The categories
     */
    public function itemCategories(SimpleXMLElement $item): array
    {
        return $this->categories($item);
    }

    /**
     * An item's postmeta.
     *
     * @param  SimpleXMLElement  $item  The item
     * @return array<string, string> The values, by key
     */
    public function meta(SimpleXMLElement $item): array
    {
        return $this->postMeta($item);
    }

    /**
     * Convert rich text, with the item's other arguments fixed.
     *
     * @param  string  $html  The rich text
     * @param  string  $title  The item's title
     * @param  ContentProcessor  $contentProcessor  The converter
     * @param  string  $link  The item's URL
     * @param  array<string, mixed>  $data  The entry data so far
     * @param  OutputInterface  $output  Console output
     * @return ?array<array-key, mixed> The Bard content, or null
     */
    public function bard(
        string $html,
        string $title,
        ContentProcessor $contentProcessor,
        string $link = 'https://example.test/location/',
        array $data = [],
        OutputInterface $output = new BufferedOutput
    ): ?array {
        return $this->toBard(
            $html,
            'about',
            'location',
            'default',
            new ReflectionClass(AssetImporter::class)->newInstanceWithoutConstructor(),
            $output,
            readsFadParser([]),
            $title,
            '12',
            $link,
            $data,
            'locations',
            'example',
            'entry-id',
            $contentProcessor
        );
    }

    /**
     * Report values.
     *
     * @param  list<string>  $details  The values
     * @param  OutputInterface  $output  Console output
     */
    public function reportValues(array $details, OutputInterface $output): void
    {
        $this->report('location_value', ', left out', $details, 'default', '12', 'Example Clinic', $output);
    }

    /**
     * Whether converted content is empty. An empty paragraph stands in for the default message.
     *
     * @param  array<array-key, mixed>  $content  The content
     */
    private function isEmptyContent(array $content): bool
    {
        return $content === [] || $content === [['type' => 'paragraph', 'content' => []]];
    }
}

/**
 * A parser serving the given terms, counting each read.
 */
final class ReadsFadParser extends XmlParser
{
    /**
     * How many times the terms were read.
     */
    public int $reads = 0;

    /**
     * Hold the terms.
     *
     * @param  list<mixed>  $served  The terms
     */
    public function __construct(private readonly array $served) {}

    /**
     * Serve the terms.
     *
     * @return list<mixed> The terms
     */
    public function getTerms(): array
    {
        $this->reads++;

        return $this->served;
    }
}

/**
 * A parser serving the given terms.
 *
 * @param  list<mixed>  $terms  The terms
 */
function readsFadParser(array $terms): ReadsFadParser
{
    return new ReadsFadParser($terms);
}

/**
 * A `<wp:term>` element.
 *
 * @param  string  $id  The term id
 * @param  string  $taxonomy  The taxonomy
 * @param  string  $slug  The slug
 * @param  array<int, array{0: string, 1: string}>  $meta  Meta key and value pairs, in order
 */
function readsFadTerm(string $id, string $taxonomy, string $slug, array $meta = []): SimpleXMLElement
{
    $metaXml = '';

    foreach ($meta as [$key, $value]) {
        $metaXml .= "<wp:termmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value>{$value}</wp:meta_value></wp:termmeta>";
    }

    return readsFadXml("<wp:term><wp:term_id>{$id}</wp:term_id><wp:term_taxonomy>{$taxonomy}</wp:term_taxonomy><wp:term_slug>{$slug}</wp:term_slug><wp:term_name>Name {$slug}</wp:term_name>{$metaXml}</wp:term>");
}

/**
 * Parse an element in the WordPress export namespace.
 *
 * @param  string  $xml  The element
 */
function readsFadXml(string $xml): SimpleXMLElement
{
    $root = new SimpleXMLElement('<root xmlns:wp="http://wordpress.org/export/1.2/">'.$xml.'</root>');
    $children = $root->children('wp', true);
    $element = $children->count() > 0 ? $children[0] : $root->children()[0];

    return $element instanceof SimpleXMLElement ? $element : throw new RuntimeException('No element.');
}

/**
 * A converter recording the title it was given and answering the given content.
 *
 * @param  array<array-key, mixed>  $content  What the conversion answers
 */
function readsFadConverter(array $content): ReadsFadConverter
{
    // The parent constructor builds parsers that need the host app, and nothing here uses them
    $converter = new ReflectionClass(ReadsFadConverter::class)->newInstanceWithoutConstructor();
    $converter->answer = $content;

    return $converter;
}

/**
 * A converter recording the title it was given and answering the given content.
 */
final class ReadsFadConverter extends ContentProcessor
{
    /**
     * The titles each conversion was given.
     *
     * @var list<string>
     */
    public array $titles = [];

    /**
     * Whether a bare quote became a Quote block in each conversion.
     *
     * @var list<bool>
     */
    public array $quotes = [];

    /**
     * What each conversion answers.
     *
     * @var array<array-key, mixed>
     */
    public array $answer = [];

    /**
     * Record the title and answer.
     *
     * @param  array<int|string, mixed>  $attachments  Unused
     * @param  array<int|string, mixed>  $terms  Unused
     * @param  array<int|string, mixed>  $items  Unused
     * @param  array<int|string, mixed>  $data  Unused
     * @return array{content: mixed, page_builder: array<int|string, mixed>} The answer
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
        $this->titles[] = $pageTitle;

        // Read a bare quote, to see which sets the field is said to take
        $root = new DOMDocument;
        $root->loadXML('<div><blockquote>One</blockquote></div>');
        $element = $root->documentElement;

        if ($element instanceof DOMElement) {
            ClassicQuotes::mark($element);
        }

        $this->quotes[] = str_contains((string) $root->saveXML(), 'wp:quote');

        return ['content' => $this->answer, 'page_builder' => []];
    }
}

beforeEach(function (): void {
    // No host serves the collection, so its fields declare no sets
    Collection::swap(new class
    {
        /**
         * Find no collection.
         *
         * @param  string  $handle  The handle
         * @return null Always
         */
        public function findByHandle(string $handle): null
        {
            return null;
        }
    });
});

afterEach(function (): void {
    Collection::clearResolvedInstances();
    ImportWarningManager::clearWarnings();
});

it("reads a taxonomy's terms by id, skipping other taxonomies and non-elements", function (): void {
    $parser = readsFadParser([
        'not an element',
        readsFadTerm('4', 'service_line', 'heart'),
        readsFadTerm('5', 'region', 'central'),
        readsFadTerm('6', 'service_line', 'lungs'),
    ]);

    expect(new ReadsFindADocItemsHost()->terms($parser, 'service_line'))->toBe([
        4 => ['slug' => 'heart', 'name' => 'Name heart'],
        6 => ['slug' => 'lungs', 'name' => 'Name lungs'],
    ]);
});

it("reads an export's terms once per taxonomy, and again for a new export", function (): void {
    $host = new ReadsFindADocItemsHost;
    $first = readsFadParser([readsFadTerm('4', 'service_line', 'heart')]);
    $second = readsFadParser([readsFadTerm('9', 'service_line', 'skin')]);

    $host->terms($first, 'service_line');
    $host->terms($first, 'service_line');
    $host->terms($first, 'region');

    expect($first->reads)->toBe(2)
        ->and($host->terms($second, 'service_line'))->toBe([9 => ['slug' => 'skin', 'name' => 'Name skin']])
        ->and($host->terms($first, 'service_line'))->toBe([4 => ['slug' => 'heart', 'name' => 'Name heart']])
        ->and($first->reads)->toBe(3);
});

it('reads one meta value of each term, the first entry with the key', function (): void {
    $parser = readsFadParser([
        'not an element',
        readsFadTerm('4', 'service_line', 'heart', [['color', 'red'], ['icon', 'pulse'], ['icon', 'later']]),
        readsFadTerm('5', 'region', 'central', [['icon', 'map']]),
        readsFadTerm('6', 'service_line', 'lungs', [['color', 'blue']]),
        readsFadTerm('7', 'service_line', 'skin', [['color', 'tan'], ['icon', 'sun']]),
    ]);

    expect(new ReadsFindADocItemsHost()->termMeta($parser, 'service_line', 'icon'))->toBe([4 => 'pulse', 7 => 'sun']);
});

it('reads term meta once per taxonomy and key, and again for a new export', function (): void {
    $host = new ReadsFindADocItemsHost;
    $first = readsFadParser([readsFadTerm('4', 'service_line', 'heart', [['icon', 'pulse']])]);
    $second = readsFadParser([readsFadTerm('9', 'service_line', 'skin', [['icon', 'sun']])]);

    $host->termMeta($first, 'service_line', 'icon');
    $host->termMeta($first, 'service_line', 'icon');
    $host->termMeta($first, 'service_line', 'color');

    expect($first->reads)->toBe(2)
        ->and($host->termMeta($second, 'service_line', 'icon'))->toBe([9 => 'sun'])
        ->and($host->termMeta($first, 'service_line', 'icon'))->toBe([4 => 'pulse'])
        ->and($first->reads)->toBe(3);
});

it("reads an item's categories, with each name trimmed", function (): void {
    $item = readsFadXml('<item><category domain="service_line" nicename="heart"><![CDATA[  Heart  ]]></category><category>No domain</category></item>');

    expect(new ReadsFindADocItemsHost()->itemCategories($item))->toBe([
        ['taxonomy' => 'service_line', 'slug' => 'heart', 'name' => 'Heart'],
    ]);
});

it('reads postmeta, keeping the first row of a key and skipping a row with no key', function (): void {
    $item = readsFadXml('<item>'
        .'<wp:postmeta><wp:meta_key></wp:meta_key><wp:meta_value>orphan</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>phone</wp:meta_key><wp:meta_value>555</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>phone</wp:meta_key><wp:meta_value>666</wp:meta_value></wp:postmeta>'
        .'<wp:postmeta><wp:meta_key>blank</wp:meta_key><wp:meta_value>   </wp:meta_value></wp:postmeta>'
        .'</item>');

    expect(new ReadsFindADocItemsHost()->meta($item))->toBe(['phone' => '555', 'blank' => '']);
});

it('converts nothing for formatting with no text, a tab entity included', function (string $html): void {
    $converter = readsFadConverter([['type' => 'paragraph']]);

    expect(new ReadsFindADocItemsHost()->bard($html, 'Example Clinic', $converter))->toBeNull()
        ->and($converter->titles)->toBe([]);
})->with([
    'empty paragraphs' => ['<p> </p><br>'],
    'an HTML5 tab entity' => ['<p>&Tab;</p>'],
]);

it("converts text under the item's title, or an untitled label", function (string $title, string $expected): void {
    $converter = readsFadConverter([['type' => 'paragraph']]);

    expect(new ReadsFindADocItemsHost()->bard('<p>Open late</p>', $title, $converter))->toBe([['type' => 'paragraph']])
        ->and($converter->titles)->toBe([$expected]);
})->with([
    'titled' => ['Example Clinic', 'Example Clinic'],
    'untitled' => ['', 'Untitled Location'],
]);

it('reads a quote as a set only for a field that declares one', function (array $sets, bool $quote): void {
    $fieldtype = Mockery::mock(Bard::class);
    $fieldtype->shouldReceive('flattenedSetsConfig')->andReturn(collect($sets));
    $field = Mockery::mock(Field::class);
    $field->shouldReceive('fieldtype')->andReturn($fieldtype);
    $blueprint = Mockery::mock(Blueprint::class);
    $blueprint->shouldReceive('field')->andReturn($field);
    Collection::swap(new readonly class($blueprint)
    {
        /**
         * Hold the blueprint.
         *
         * @param  mixed  $blueprint  The blueprint
         */
        public function __construct(private mixed $blueprint) {}

        /**
         * Find the collection.
         *
         * @param  string  $handle  The handle
         * @return self The collection
         */
        public function findByHandle(string $handle): self
        {
            return $this;
        }

        /**
         * Answer the blueprint.
         *
         * @param  string  $blueprint  The handle
         * @return mixed The blueprint
         */
        public function entryBlueprint(string $blueprint): mixed
        {
            return $this->blueprint;
        }
    });
    $converter = readsFadConverter([['type' => 'paragraph']]);

    new ReadsFindADocItemsHost()->bard('<p>Open late</p>', 'Example Clinic', $converter);

    expect($converter->quotes)->toBe([$quote]);
})->with([
    'a quote and a video' => [['pull_quote' => [], 'youtube' => []], true],
    'a video only' => [['youtube' => []], false],
]);

it('answers null when the conversion is empty', function (array $content): void {
    expect(new ReadsFindADocItemsHost()->bard('<p>Open late</p>', 'Example Clinic', readsFadConverter($content)))->toBeNull();
})->with([
    'no content' => [[]],
    'an empty paragraph' => [[['type' => 'paragraph', 'content' => []]]],
]);

it('reports a removed set and a table kept as text, with the page only when it is known', function (string $link, string $page): void {
    $output = new BufferedOutput;
    $converter = readsFadConverter([['type' => 'paragraph'], ['type' => 'set', 'attrs' => ['values' => ['type' => 'youtube']]]]);

    expect(new ReadsFindADocItemsHost()->bard('<table><tr><td>One</td></tr></table>', 'Example Clinic', $converter, $link, output: $output))->toBe([['type' => 'paragraph']])
        ->and($output->fetch())->toBe(
            "Location 12 'Example Clinic': about: a 'youtube' set, which the field cannot hold{$page}; not imported.".PHP_EOL
            ."Location 12 'Example Clinic': about: a table is kept as text, one paragraph per cell{$page}.".PHP_EOL
        );
})->with([
    'a known page' => ['https://example.test/location/', ' (page: https://example.test/location/)'],
    'no page' => ['', ''],
]);

it("reads the field from the entry's blueprint, and from the collection's own without one", function (string $blueprint): void {
    $collection = new class
    {
        /**
         * The blueprints asked for.
         *
         * @var list<string>
         */
        public array $asked = [];

        /**
         * Find the collection.
         *
         * @param  string  $handle  The handle
         * @return self The collection
         */
        public function findByHandle(string $handle): self
        {
            return $this;
        }

        /**
         * Record the blueprint asked for.
         *
         * @param  string  $blueprint  The blueprint handle
         * @return null Always
         */
        public function entryBlueprint(string $blueprint): null
        {
            $this->asked[] = $blueprint;

            return null;
        }
    };
    Collection::swap($collection);

    new ReadsFindADocItemsHost()->bard('<p>Open late</p>', 'Example Clinic', readsFadConverter([['type' => 'paragraph']]), data: $blueprint === '' ? [] : ['blueprint' => $blueprint]);

    expect($collection->asked)->toBe([$blueprint]);
})->with([
    'a blueprint' => ['clinic'],
    'no blueprint' => [''],
]);

it('reports each value left out, for the summary and the console', function (): void {
    $output = new BufferedOutput;

    new ReadsFindADocItemsHost()->reportValues(['first', 'second'], $output);

    expect($output->fetch())->toBe("Location 12 'Example Clinic': first, left out.".PHP_EOL."Location 12 'Example Clinic': second, left out.".PHP_EOL)
        ->and(ImportWarningManager::getWarningCount())->toBe(2);
});
