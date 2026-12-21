<?php

declare(strict_types=1);

use Statamic\Entries\Entry;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Imports fellows through the production creator and checks their faculty appointment
 * arrives as the clinical provider profile rule reads it (#868): a fellow qualifies only
 * with a `faculty_role_title` row holding both a title and a department.
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderFellowAppointmentTest.php
 */
beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    ImportWarningManager::clearWarnings();
    config(['statamic.search.indexes' => [], 'wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);
    Site::setSites(['default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/']]);

    foreach (['people', 'organizations'] as $handle) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default']);
        $collection->save();
    }

    $blueprint = BlueprintFacade::make('person');
    $blueprint->setNamespace('collections.people');
    $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
    $blueprint->save();

    $department = EntryFacade::make();

    if (! $department instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $department->collection('organizations');
    $department->locale('default');
    $department->id('org-im');
    $department->slug('internal-medicine');
    $department->data(['title' => 'Department of Internal Medicine', 'organization_role' => 'department_academic']);
    $department->save();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();
    BlueprintFacade::find('collections.people.person')?->delete();
    TemporaryFileRegistry::sweep();
});

/**
 * Import one fellow with the given appointment postmeta.
 *
 * @param  array<array-key, mixed>  $appointment  The `physician_academic_appointment` rows, key to value
 * @param  string  $status  The provider's WordPress status
 * @return Entry The imported `people` entry
 */
function fellowImport(array $appointment, string $status = 'publish'): Entry
{
    $meta = '';

    foreach (['physician_first_name' => 'Julian', 'physician_last_name' => 'Bashir', 'physician_trainee_type' => 'fellow', ...$appointment] as $key => $value) {
        $meta .= "<wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[".(is_string($value) ? $value : '').']]></wp:meta_value></wp:postmeta>';
    }

    $path = TemporaryFileRegistry::create('provider-fellow');
    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://example.test</link>
<wp:base_blog_url>https://example.test</wp:base_blog_url>
<wp:term><wp:term_id>700</wp:term_id><wp:term_taxonomy>academic_title</wp:term_taxonomy><wp:term_slug>instructor</wp:term_slug><wp:term_name><![CDATA[Instructor]]></wp:term_name></wp:term>
<wp:term><wp:term_id>710</wp:term_id><wp:term_taxonomy>academic_department</wp:term_taxonomy><wp:term_slug>internal-medicine</wp:term_slug><wp:term_name><![CDATA[Internal Medicine]]></wp:term_name></wp:term>
<item><title>Julian Bashir, M.D.</title><link>https://example.test/provider/julian-bashir/</link><content:encoded><![CDATA[]]></content:encoded><wp:post_id>501</wp:post_id><wp:post_name>julian-bashir</wp:post_name><wp:status>{$status}</wp:status><wp:post_type>provider</wp:post_type>{$meta}</item>
</channel>
</rss>
XML);

    $parser = new XmlParser;
    $parser->parse($path);

    $creator = new ProviderEntryCreator;
    $creator->setEntryOverwriteBehavior('Overwrite matching files');
    $creator->createEntries('default', 'people', $parser, new AssetImporter, new BufferedOutput, new MetadataMapper, new ReflectionClass(ContentProcessor::class)->newInstanceWithoutConstructor());

    $people = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'people') {
            $people[] = $entry;
        }
    }

    expect($people)->toHaveCount(1);

    return $people[0] ?? throw new RuntimeException('No fellow was imported.');
}

it('imports a fellow with the faculty appointment parts its row holds', function (array $appointment, array $parts, ?string $role): void {
    $fellow = fellowImport($appointment);
    $rows = (array) $fellow->get('job_title');
    $row = (array) ($rows[0] ?? []);

    expect($fellow->get('trainee_type'))->toBe('fellow')
        ->and($rows)->toHaveCount(1)
        ->and(array_diff_key($row, ['id' => true, 'title' => true]))->toBe(['type' => 'faculty_role_title', 'enabled' => true, ...$parts])
        ->and(array_key_exists('title', $row))->toBe($role !== null)
        ->and(data_get($row, 'title.role'))->toBe($role);
})->with([
    'a complete row' => [
        ['physician_academic_appointment' => '1', 'physician_academic_appointment_0_academic_title_tax' => '700', 'physician_academic_appointment_0_department' => '710'],
        ['department' => 'org-im'],
        'instructor',
    ],
    'a row missing its department' => [
        ['physician_academic_appointment' => '1', 'physician_academic_appointment_0_academic_title_tax' => '700', 'physician_academic_appointment_0_department' => ''],
        [],
        'instructor',
    ],
    'a row missing its title' => [
        ['physician_academic_appointment' => '1', 'physician_academic_appointment_0_academic_title_tax' => '', 'physician_academic_appointment_0_department' => '710'],
        ['department' => 'org-im'],
        null,
    ],
]);

it('imports a fellow with no faculty appointment without a Faculty Role row', function (array $appointment): void {
    $fellow = fellowImport($appointment);

    expect($fellow->get('trainee_type'))->toBe('fellow')
        ->and($fellow->has('job_title'))->toBeFalse();
})->with([
    'no rows stored' => [[]],
    'a zero row count' => [['physician_academic_appointment' => '0']],
]);

it('lists a faculty appointment with a department and no title as a value to check, naming the provider', function (): void {
    fellowImport(['physician_academic_appointment' => '1', 'physician_academic_appointment_0_department' => '710']);

    expect(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toContain(
        ['site' => 'default', 'post_id' => '501', 'title' => 'Julian Bashir, M.D.', 'detail' => 'physician_academic_appointment: row 0 has a department and no title'],
    );
});

it('imports an unpublished provider\'s faculty appointment with a department and no title the same way, and does not report it (#1089)', function (string $status): void {
    $fellow = fellowImport(['physician_academic_appointment' => '1', 'physician_academic_appointment_0_department' => '710'], $status);

    expect($fellow->published())->toBeFalse()
        ->and(array_map(static fn (mixed $row): mixed => \is_array($row) ? array_diff_key($row, ['id' => true]) : $row, (array) $fellow->get('job_title')))
        ->toBe([['type' => 'faculty_role_title', 'enabled' => true, 'department' => 'org-im']])
        ->and(json_encode(ImportWarningManager::getWarnings('content', 'provider_values_to_check'), JSON_THROW_ON_ERROR))->not->toContain('has a department and no title');
})->with(['draft', 'private', 'pending']);
