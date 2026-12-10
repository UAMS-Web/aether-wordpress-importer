<?php

declare(strict_types=1);

/**
 * Tests the location creator's export readers (wordpress-importer#7, #45): the description
 * of each `portal` term a curator needs to add a portal the host lacks, and a location's
 * interpreter languages from its terms and its stored term ids.
 *
 * @command  php vendor/bin/pest tests/Unit/LocationEntryCreatorReadersTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\LocationEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;

/**
 * A parser serving the given terms and counting how often they are read.
 */
final class LocationReaderParser extends XmlParser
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
 * A class whose wakeup is recorded, to show unserialized term ids build no object.
 */
final class LocationReaderWakeup
{
    /**
     * Whether an instance woke.
     */
    public static bool $woke = false;

    /**
     * Whether an instance woke since the flag was cleared.
     */
    public static function woke(): bool
    {
        return self::$woke;
    }

    /**
     * Record the wakeup.
     */
    public function __wakeup(): void
    {
        self::$woke = true;
    }
}

/**
 * An export term, with term meta.
 *
 * @param  string  $id  The term id
 * @param  string  $taxonomy  The taxonomy
 * @param  string  $slug  The slug
 * @param  list<array{string, string}>  $meta  Term meta as key and value pairs
 */
function locationReaderTerm(string $id, string $taxonomy, string $slug, array $meta = []): SimpleXMLElement
{
    $metaXml = '';

    foreach ($meta as [$key, $value]) {
        $metaXml .= "<wp:termmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:termmeta>";
    }

    $root = new SimpleXMLElement('<root xmlns:wp="http://wordpress.org/export/1.2/"><wp:term><wp:term_id>'.$id.'</wp:term_id><wp:term_taxonomy>'.$taxonomy.'</wp:term_taxonomy><wp:term_slug>'.$slug.'</wp:term_slug><wp:term_name>Name '.$slug.'</wp:term_name>'.$metaXml.'</wp:term></root>');
    $term = $root->children('wp', true)[0];

    return $term instanceof SimpleXMLElement ? $term : throw new RuntimeException('No term.');
}

/**
 * Call one of the creator's private readers.
 *
 * @param  LocationEntryCreator  $creator  The creator
 * @param  string  $method  The reader
 * @param  mixed  ...$arguments  Its arguments
 */
function locationReader(LocationEntryCreator $creator, string $method, mixed ...$arguments): mixed
{
    return new ReflectionMethod(LocationEntryCreator::class, $method)->invoke($creator, ...$arguments);
}

/**
 * A creator built without its services, which the readers do not use.
 */
function locationReaderCreator(): LocationEntryCreator
{
    return new ReflectionClass(LocationEntryCreator::class)->newInstanceWithoutConstructor();
}

it('describes each portal by its URL, then its content, with tags and spacing removed', function (): void {
    $parser = new LocationReaderParser([
        'not a term',
        locationReaderTerm('5', 'language', 'spanish', [['portal_url', 'https://lang.example']]),
        locationReaderTerm('6', 'portal', 'mychart', [['portal_content', " <p>Sign\n in</p>  here "], ['other', 'x'], ['portal_url', ' https://mychart.example ']]),
        locationReaderTerm('7', 'portal', 'blank', [['portal_url', ' <br> '], ['portal_content', '']]),
        locationReaderTerm('8', 'portal', 'content-only', [['portal_content', 'Only content']]),
    ]);

    expect(locationReader(locationReaderCreator(), 'portalDetails', $parser))->toBe([
        'portal:mychart' => "portal_url 'https://mychart.example', portal_content 'Sign in here'",
        'portal:content-only' => "portal_content 'Only content'",
    ]);
});

it('shortens a portal description past 120 characters', function (int $length, string $described): void {
    $parser = new LocationReaderParser([locationReaderTerm('6', 'portal', 'mychart', [['portal_content', str_repeat('a', $length)]])]);

    expect(locationReader(locationReaderCreator(), 'portalDetails', $parser))->toBe(['portal:mychart' => "portal_content '{$described}'"]);
})->with([
    'at the limit' => [120, str_repeat('a', 120)],
    'past it' => [121, str_repeat('a', 117).'...'],
]);

it('reads the portals once per export', function (): void {
    $creator = locationReaderCreator();
    $first = new LocationReaderParser([locationReaderTerm('6', 'portal', 'mychart', [['portal_url', 'https://one.example']])]);
    $second = new LocationReaderParser([locationReaderTerm('6', 'portal', 'mychart', [['portal_url', 'https://two.example']])]);

    locationReader($creator, 'portalDetails', $first);
    $again = locationReader($creator, 'portalDetails', $first);
    $next = locationReader($creator, 'portalDetails', $second);

    expect($first->reads)->toBe(1)
        ->and($again)->toBe(['portal:mychart' => "portal_url 'https://one.example'"])
        ->and($next)->toBe(['portal:mychart' => "portal_url 'https://two.example'"]);
});

it('collects the language terms, then the stored term ids they do not already name', function (string $value, array $slugs, array $unreadable): void {
    $parser = new LocationReaderParser([
        locationReaderTerm('12', 'language', 'spanish'),
        locationReaderTerm('13', 'language', 'arabic'),
        locationReaderTerm('14', 'portal', 'french'),
    ]);
    $categories = [
        ['taxonomy' => 'language', 'slug' => 'spanish', 'name' => 'Spanish'],
        ['taxonomy' => 'specialty', 'slug' => 'cardiology', 'name' => 'Cardiology'],
    ];

    $result = locationReader(locationReaderCreator(), 'languages', $categories, $value, $parser);

    expect($result)->toBe(['terms' => $slugs, 'unreadable' => $unreadable]);
})->with([
    'nothing stored' => ['', [['slug' => 'spanish', 'name' => 'Spanish']], []],
    'only spaces' => ['  ', [['slug' => 'spanish', 'name' => 'Spanish']], []],
    'one padded id' => [' 13 ', [['slug' => 'spanish', 'name' => 'Spanish'], ['slug' => 'arabic', 'name' => 'Name arabic']], []],
    'a list naming a term again' => [serialize([12, '13']), [['slug' => 'spanish', 'name' => 'Spanish'], ['slug' => 'arabic', 'name' => 'Name arabic']], []],
    'ids not in the export' => [serialize(['99', 14, 13]), [['slug' => 'spanish', 'name' => 'Spanish'], ['slug' => 'arabic', 'name' => 'Name arabic']], [
        "location_interpreter_languages: term '99' is not in the export",
        'location_interpreter_languages: term 14 is not in the export',
    ]],
    'not a list' => [serialize('spanish'), [['slug' => 'spanish', 'name' => 'Spanish']], ['location_interpreter_languages: '.var_export(serialize('spanish'), true).' is not a list of term ids']],
]);

it('keys the stored language list from zero', function (): void {
    $parser = new LocationReaderParser([locationReaderTerm('13', 'language', 'arabic')]);
    $categories = [['taxonomy' => 'language', 'slug' => 'spanish', 'name' => 'Spanish']];

    $result = locationReader(locationReaderCreator(), 'languages', $categories, '', $parser);
    $listed = locationReader(locationReaderCreator(), 'languages', [], '13', $parser);

    expect($result)->toBe(['terms' => [['slug' => 'spanish', 'name' => 'Spanish']], 'unreadable' => []])
        ->and($listed)->toBe(['terms' => [['slug' => 'arabic', 'name' => 'Name arabic']], 'unreadable' => []]);
});

it('does not rebuild an object stored with the term ids', function (): void {
    LocationReaderWakeup::$woke = false;

    $result = locationReader(locationReaderCreator(), 'languages', [], serialize([new LocationReaderWakeup]), new LocationReaderParser([]));

    expect(LocationReaderWakeup::woke())->toBeFalse()
        ->and($result)->toHaveKey('terms', [])
        ->and($result)->toHaveKey('unreadable.0');
});
