<?php

declare(strict_types=1);

use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Event;
use Statamic\Entries\Entry;
use Statamic\Events\EntrySaving;
use Statamic\Facades\Blueprint as BlueprintFacade;
use Statamic\Facades\Collection as CollectionFacade;
use Statamic\Facades\Entry as EntryFacade;
use Statamic\Facades\Site;
use Statamic\Fields\Blueprint;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\TreatmentFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\TreatmentEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\SlugsByPostId;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Imports Find-a-Doc treatments into `clinical_services` through the production creator
 * (wordpress-importer#4).
 *
 * Every case serves its treatments through the migration API, starting from the
 * captured fixture (`posts/treatment.json`), and goes through the WXR materializer, as
 * an API-sourced run does, so the post type is the one each served record names. The
 * two shared records take their meta from the plugin's treatment field group
 * (`group_uamswp_treatments_cpt.json`): the published test links a condition, a
 * provider, a location and the procedure after it; the draft procedure carries a value
 * a field refuses and a drug the importer does not map yet.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). The collections are made under
 * Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/TreatmentImportTest.php
 */
beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('clinical_services');
    $collection->sites(['default']);
    $collection->save();

    // `another` sorts first, so an entry saved without naming `clinical_service` lands on it
    foreach (['another', 'clinical_service'] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.clinical_services');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    // The entries the links point at, each carrying its WordPress post id
    foreach ([
        ['clinical_conditions', 'cond-500', 'brain-tumor', 'Brain Tumor', 500],
        ['people', 'person-301', 'leonard-mccoy', 'Leonard H. McCoy, M.D.', 301],
        ['clinical_locations', 'loc-900', 'uams-medical-center', 'UAMS Medical Center', 900],
    ] as [$handle, $id, $slug, $title, $postId]) {
        $collection = CollectionFacade::make($handle);
        $collection->sites(['default']);
        $collection->save();

        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Could not make an entry.');
        }

        $entry->collection($handle);
        $entry->locale('default');
        $entry->id($id);
        $entry->slug($slug);
        $entry->data(['title' => $title, 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => $postId, 'type' => 'post']]);
        $entry->save();
    }

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (['collections.clinical_services.another', 'collections.clinical_services.clinical_service'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    foreach (['clinical_services', 'clinical_conditions', 'people', 'clinical_locations'] as $handle) {
        treatmentRemoveTree(ContentRoot::collections().'/'.$handle);
        treatmentRemoveTree(ContentRoot::collections().'/'.$handle.'.yaml');
    }
});

it('imports every treatment on the clinical service blueprint, publishing only the published one', function (): void {
    $run = treatmentImportRun();
    $blueprint = treatmentEntry('mri')->blueprint();

    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('clinical_service')
        ->and(treatmentEntry('mri')->published())->toBeTrue()
        ->and(treatmentEntry('craniotomy')->published())->toBeFalse()
        ->and(treatmentEntry('mri')->get('title'))->toBe('MRI')
        ->and(treatmentEntry('mri')->get('original_wordpress_url'))->toBe('https://example.test/treatment/mri/')
        ->and(treatmentEntry('mri')->get('wordpress_post_id'))->toBeNull()
        ->and(treatmentEntry('mri')->get('wordpress_author_login'))->toBe('example-author-1')
        ->and(treatmentEntry('mri')->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 401, 'type' => 'post'])
        ->and(array_keys($run['pageData']))->toEqualCanonicalizing([401, 402])
        ->and($run['output'])->toContain("Processing treatment 'mri")
        ->and($run['output'])->toContain("Processing treatment 'craniotomy")
        ->and(treatmentEntry('mri')->get('updated_at'))->toBe(WordPressTime::fromLocal('2024-05-06 07:08:09')->getTimestamp())
        ->and((new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap'))->getValue())->toMatchArray([
            'https://example.test/treatment/mri/' => '401',
            'https://example.test/treatment/craniotomy/' => '402',
        ])
        // The last treatment's page link is the one later warnings name
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/treatment/craniotomy/');
});

it('imports every treatment under "Skip matching files" when none exists yet', function (): void {
    $run = treatmentImportRun(entryBehavior: 'Skip matching files');

    expect($run['output'])->not->toContain('already exists')
        ->and(treatmentEntry('mri')->get('title'))->toBe('MRI')
        ->and(treatmentEntry('craniotomy')->get('title'))->toBe('Craniotomy');
});

it('names an untitled treatment by its kind in the page data', function (): void {
    $run = treatmentImportRun(extra: [treatmentRecord(403, 'untitled', '', [])]);
    $page = $run['pageData'][403] ?? null;

    expect(\is_array($page) ? $page['title'] ?? null : null)->toBe('Untitled Treatment');
});

it('maps the links through the relationship mapper it is given', function (): void {
    $mapper = new ClinicalRelationshipMapper(['treatment_procedure_physicians' => ['field' => 'given_mapper_providers', 'collection' => 'people']]);

    treatmentImportRun(creator: new TreatmentEntryCreator(relationshipMapper: $mapper));

    expect(treatmentEntry('mri')->get('given_mapper_providers'))->toBe(['person-301'])
        ->and(treatmentEntry('mri')->get('clinical_providers'))->toBeNull();
});

it('reads every Find-a-Doc link from its own key, into its own field, from its own collection', function (): void {
    $links = [
        'treatment_procedure_schema_primaryprevention' => '500',
        'treatment_procedure_schema_secondaryprevention' => '500',
        'treatment_procedure_schema_treatedmedicalcondition' => '500',
        'treatment_procedure_schema_signdetected_physicalexam' => '500',
        'treatment_procedure_schema_signdetected_medicaltest' => '500',
        'treatment_procedure_schema_duplicatetherapy_schema_medicaltherapy' => '991',
        'treatment_procedure_expertise' => '992',
        'treatment_procedure_clinical_resources' => '993',
    ];
    treatmentImportRun(extra: [treatmentRecord(404, 'linked', 'Linked', array_map(static fn (string $postId): string => serialize([$postId]), $links))]);
    // The final pass reports each link to a post the run never read, once per field (#816)
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);
    $linked = treatmentEntry('linked');
    $reports = array_column(array_filter(
        ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'),
        static fn (mixed $warning): bool => \is_array($warning) && \in_array($warning['field'] ?? null, [
            'treatment_procedure_schema_duplicatetherapy_schema_medicaltherapy',
            'treatment_procedure_expertise',
            'treatment_procedure_clinical_resources',
        ], true),
    ), 'detail');

    expect(array_map(static fn (string $field): mixed => $linked->get($field), [
        'schema_primary_prevention',
        'schema_secondary_prevention',
        'schema_treated_medical_condition',
        'schema_sign_detected_physical_exam',
        'schema_sign_detected_medical_test',
    ]))->toBe(array_fill(0, 5, ['cond-500']))
        ->and($reports)->toBe([
            'treatment_procedure_schema_duplicatetherapy_schema_medicaltherapy: 1 link to posts that are not clinical_services posts in this run',
            'treatment_procedure_expertise: 1 link to posts that are not clinical_expertise posts in this run',
            'treatment_procedure_clinical_resources: 1 link to posts that are not clinical_resources posts in this run',
        ]);
});

it('reads each Find-a-Doc link into the entry field and collection the #4 field map names', function (): void {
    expect(TreatmentEntryCreator::RELATIONSHIPS)->toBe([
        'treatment_conditions' => ['field' => 'clinical_conditions', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_primaryprevention' => ['field' => 'schema_primary_prevention', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_secondaryprevention' => ['field' => 'schema_secondary_prevention', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_treatedmedicalcondition' => ['field' => 'schema_treated_medical_condition', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_signdetected_physicalexam' => ['field' => 'schema_sign_detected_physical_exam', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_signdetected_medicaltest' => ['field' => 'schema_sign_detected_medical_test', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_usedtodiagnose' => ['field' => 'schema_used_to_diagnose', 'collection' => 'clinical_conditions'],
        'treatment_procedure_schema_duplicatetherapy_schema_medicaltherapy' => ['field' => 'schema_duplicate_therapy', 'collection' => 'clinical_services'],
        'treatment_procedure_schema_subtest_schema_medicaltest' => ['field' => 'schema_subtest', 'collection' => 'clinical_services'],
        'treatment_procedure_expertise' => ['field' => 'clinical_expertise', 'collection' => 'clinical_expertise'],
        'treatment_procedure_locations' => ['field' => 'clinical_locations', 'collection' => 'clinical_locations'],
        'treatment_procedure_physicians' => ['field' => 'clinical_providers', 'collection' => 'people'],
        'treatment_procedure_clinical_resources' => ['field' => 'clinical_resources', 'collection' => 'clinical_resources'],
    ]);
});

it('maps the plain and schema values', function (): void {
    treatmentImportRun();
    $mri = treatmentEntry('mri');

    expect(array_column((array) $mri->get('alternate_name'), 'text'))->toBe(['Magnetic resonance imaging'])
        ->and($mri->get('excerpt'))->toBe('Pictures of the inside of the body.')
        ->and($mri->get('searchable'))->toBeTrue()
        ->and($mri->get('schema_type'))->toBe(['selections' => ['MedicalTest', 'ImagingTest'], 'value' => 'ImagingTest'])
        ->and($mri->get('schema_relevant_specialty'))->toBe(['Radiography'])
        ->and($mri->get('schema_imaging_technique'))->toBe('MRI')
        ->and(array_column((array) $mri->get('same_as'), 'url'))->toBe(['https://en.wikipedia.org/wiki/Magnetic_resonance_imaging'])
        ->and(treatmentEntry('craniotomy')->get('schema_type'))->toBe([
            'selections' => ['MedicalProcedure', 'TherapeuticProcedure'],
            'chain_complete' => true,
            'value' => 'TherapeuticProcedure',
        ]);
});

it('links the conditions, provider and location carrying each post id, and creates none', function (): void {
    treatmentImportRun();
    $mri = treatmentEntry('mri');

    expect($mri->get('clinical_conditions'))->toBe(['cond-500'])
        ->and($mri->get('schema_used_to_diagnose'))->toBe(['cond-500'])
        ->and($mri->get('clinical_providers'))->toBe(['person-301'])
        ->and($mri->get('clinical_locations'))->toBe(['loc-900'])
        ->and(array_filter(EntryFacade::all()->all(), static fn (mixed $entry): bool => $entry instanceof Entry && $entry->collectionHandle() === 'clinical_conditions'))->toHaveCount(1);
});

it('links a treatment imported after the one naming it on the next run', function (): void {
    treatmentImportRun();

    expect(treatmentEntry('mri')->get('schema_subtest'))->toBeNull();

    treatmentImportRun();

    expect(treatmentEntry('mri')->get('schema_subtest'))->toBe([treatmentEntry('craniotomy')->id()]);
});

it('reports each value it left out, and each value to check, naming the treatment', function (): void {
    treatmentImportRun();
    // The final pass reports the links no entry resolved: post 402 is a treatment the run
    // read, so its link is reported against MRI, and post 501 one it never read (#816)
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '402', 'title' => 'Craniotomy', 'detail' => "schema_medicalproceduretype: 'Invasive' is not one of NoninvasiveProcedure, PercutaneousProcedure"],
        ['site' => 'default', 'post_id' => '401', 'title' => 'MRI', 'detail' => 'treatment_procedure_schema_subtest_schema_medicaltest: post 402 has no clinical_services entry'],
        ['site' => 'default', 'collection' => 'clinical_services', 'field' => 'treatment_procedure_schema_usedtodiagnose', 'target_collection' => 'clinical_conditions', 'links' => 1, 'detail' => 'treatment_procedure_schema_usedtodiagnose: 1 link to posts that are not clinical_conditions posts in this run', 'post_ids' => ['501']],
    ])
        ->and(ImportWarningManager::getWarnings('content', 'treatment_values_to_check'))->toBe([
            ['site' => 'default', 'post_id' => '402', 'title' => 'Craniotomy', 'detail' => 'treatment_procedure_short_desc: 161 characters, over the excerpt\'s 160'],
            ['site' => 'default', 'post_id' => '402', 'title' => 'Craniotomy', 'detail' => 'schema_drug_0: imported without proprietaryname, which the field requires'],
            ['site' => 'default', 'post_id' => '402', 'title' => 'Craniotomy', 'detail' => 'schema_drug_0: imported without nonproprietaryname, which the field requires'],
        ])
        ->and(treatmentEntry('craniotomy')->get('schema_procedure_type'))->toBeNull();
});

it('puts a block or classic body in one page builder row headed by the title, hidden (#1035)', function (string $content): void {
    treatmentImportRun(extra: [treatmentRecord(406, 'described', 'Described', [], ['content' => $content])]);

    $rows = treatmentEntry('described')->get('page_builder');
    $row = \is_array($rows) ? $rows[0] ?? null : null;

    expect($rows)->toHaveCount(1)
        ->and(\is_array($row) ? [$row['type'] ?? null, $row['block_heading'] ?? null, $row['hide_block_heading'] ?? null] : null)->toBe(['uamsweb_block_content', 'Described', true])
        ->and(json_encode(\is_array($row) ? $row['body'] ?? null : null))->toContain('About this treatment.')
        ->and(json_encode($rows))->not->toContain('Placeholder');
})->with([
    'block markup' => ["<!-- wp:paragraph -->\n<p>About this treatment.</p>\n<!-- /wp:paragraph -->"],
    'classic HTML' => ['<h2>Overview</h2><p>About this treatment.</p>'],
]);

it('adds no row for an empty body (#1035)', function (string $content): void {
    treatmentImportRun(extra: [treatmentRecord(406, 'blank', 'Blank', [], ['content' => $content])]);

    expect(treatmentEntry('blank')->get('page_builder'))->toBeNull();
})->with(['', '<p> </p>', "<!-- wp:paragraph -->\n<p></p>\n<!-- /wp:paragraph -->"]);

it('imports the ACF blocks of a body as rows, and names one with no destination (#1332)', function (): void {
    treatmentImportRun(extra: [treatmentRecord(406, 'blocks', 'Blocks', [], ['content' => "<p>About this treatment.</p>\n<!-- wp:acf/cta {\"name\":\"acf/cta\",\"data\":{\"cta_bar_heading\":\"Make a Referral\",\"cta_bar_body\":\"Fax the form.\",\"cta_bar_action_type\":\"url\",\"cta_bar_button_text\":\"Get the form\",\"cta_bar_button_url\":{\"title\":\"\",\"url\":\"https://example.test/form\",\"target\":\"\"}}} /-->\n<!-- wp:acf/unknown {\"name\":\"acf/unknown\"} /-->"])]);

    $rows = treatmentEntry('blocks')->get('page_builder');

    expect(is_array($rows) ? array_column($rows, 'type') : null)->toBe(['uamsweb_block_content', 'uamsweb_block_cta'])
        ->and(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toContain('content: ACF blocks not imported (acf/unknown)');
});

it('does not import the content custom field, which WordPress does not print (#1021)', function (): void {
    treatmentImportRun(extra: [treatmentRecord(407, 'without-body', 'Without Body', ['treatment_procedure_content' => '<p>Not printed.</p>'])]);

    expect(treatmentEntry('without-body')->get('page_builder'))->toBeNull();
});

it('reports a repeater count that is not digits, naming the treatment, the key and the count', function (): void {
    treatmentImportRun(extra: [treatmentRecord(405, 'uncounted', 'Uncounted', [
        'treatment_procedure_alternate' => 'two',
        'treatment_procedure_alternate_0_text' => 'Unread',
        'schema_medicaldevice' => 'x',
        'schema_medicaldevice_0_schema_medicaldevice_name' => 'Unread',
    ])]);
    $reports = array_values(array_filter(
        ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'),
        static fn (mixed $warning): bool => \is_array($warning) && ($warning['post_id'] ?? null) === '405',
    ));

    expect($reports)->toBe([
        ['site' => 'default', 'post_id' => '405', 'title' => 'Uncounted', 'detail' => "treatment_procedure_alternate: row count 'two' is not digits"],
        ['site' => 'default', 'post_id' => '405', 'title' => 'Uncounted', 'detail' => "schema_medicaldevice: row count 'x' is not digits"],
    ])
        ->and(treatmentEntry('uncounted')->get('alternate_name'))->toBeNull()
        ->and(treatmentEntry('uncounted')->get('schema_uses_device'))->toBeNull();
});

it('saves a drug row with the query that shows it on', function (): void {
    treatmentImportRun();
    $craniotomy = treatmentEntry('craniotomy');
    $drugs = $craniotomy->get('schema_drug');

    expect(\is_array($drugs) ? \array_map(static fn (mixed $row): mixed => \is_array($row) ? \array_diff_key($row, ['id' => true]) : $row, $drugs) : $drugs)->toBe([
        ['type' => 'new_set', 'enabled' => true, 'rxcui' => '12345'],
    ])
        ->and($craniotomy->get('schema_drug_query'))->toBeTrue();
});

it('prints each value to check as one line, and each value left out as not imported', function (): void {
    $output = treatmentImportRun()['output'];

    expect($output)->toContain("Treatment 402 'Craniotomy': treatment_procedure_short_desc: 161 characters, over the excerpt's 160.")
        ->and($output)->toContain("Treatment 402 'Craniotomy': schema_medicalproceduretype: 'Invasive' is not one of NoninvasiveProcedure, PercutaneousProcedure; not imported.");
});

it('leaves an existing treatment alone under "Skip matching files", keeping its page data', function (): void {
    treatmentImportRun();
    LinkProcessor::clearDeferredData();

    $second = treatmentImportRun(entryBehavior: 'Skip matching files');

    expect($second['output'])->toContain('already exists')
        ->and($second['output'])->not->toContain('Processing treatment')
        ->and(array_keys($second['pageData']))->toEqualCanonicalizing([401, 402])
        ->and((new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap'))->getValue())->toMatchArray([
            'https://example.test/treatment/mri/' => '401',
            'https://example.test/treatment/craniotomy/' => '402',
        ]);
});

it('writes every owned field empty for a treatment with no values (#1198)', function (): void {
    treatmentImportRun(extra: [treatmentRecord(408, 'bare', 'Bare', [], ['author' => null])]);
    $data = treatmentData('bare');
    $empty = array_keys(array_filter($data, static fn (mixed $value): bool => $value === null));

    expect($empty)->toEqualCanonicalizing([
        'alternate_name', 'excerpt', 'searchable', 'schema_type', 'schema_relevant_specialty', 'schema_medicine_system',
        'additional_type', 'same_as', 'schema_tissue_sample', 'schema_imaging_technique', 'schema_procedure_type',
        'schema_code', 'schema_uses_device', 'schema_drug', 'schema_drug_query',
        'clinical_conditions', 'schema_primary_prevention', 'schema_secondary_prevention', 'schema_treated_medical_condition',
        'schema_sign_detected_physical_exam', 'schema_sign_detected_medical_test', 'schema_used_to_diagnose',
        'schema_duplicate_therapy', 'schema_subtest', 'clinical_expertise', 'clinical_locations', 'clinical_providers',
        'clinical_resources', 'page_builder', 'wordpress_author_login',
    ]);
});

it('keeps each value WordPress has, writing no field map() does not own (#1198)', function (): void {
    treatmentImportRun();
    $data = treatmentData('mri');
    $mapped = (new TreatmentFieldMapper)->map([
        'treatment_procedure_alternate' => '1', 'treatment_procedure_alternate_0_text' => 'a',
        'treatment_procedure_short_desc' => 'b', 'treatment_procedure_searchable' => '0',
        'schema_medicalentity_subtype_availableservice' => 'MedicalProcedure',
        'schema_medicalprocedure_subtype' => 'TherapeuticProcedure', 'schema_therapeuticprocedure_subtype' => '0',
        'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple' => serialize(['Radiography']),
        'schema_medicinesystem' => serialize(['WesternConventional']),
        'schema_additionalType' => '1', 'schema_additionalType_0_schema_additionalType_uri' => 'c',
        'schema_sameas' => '1', 'schema_sameas_0_schema_sameas_url' => 'd',
        'schema_tissuesample' => '1', 'schema_tissuesample_0_schema_tissuesample_text' => 'e',
        'schema_medicalimagingtechnique' => 'MRI', 'schema_medicalproceduretype' => 'NoninvasiveProcedure',
        'schema_medicalcode' => '1', 'schema_medicalcode_0_schema_medicalcode_codingsystem' => 'ICD-10-CM',
        'schema_medicalcode_0_schema_medicalcode_codevalue' => 'f', 'schema_medicalcode_0_schema_medicalcode_name' => 'n',
        'schema_medicaldevice' => '1', 'schema_medicaldevice_0_schema_medicaldevice_name' => 'g',
        'schema_drug' => '1', 'schema_drug_0_schema_drug_rxcui' => '1',
    ])['data'];

    expect(array_keys($mapped))->toEqualCanonicalizing(TreatmentFieldMapper::OWNED_FIELDS)
        ->and($data['excerpt'] ?? null)->toBe('Pictures of the inside of the body.')
        ->and($data['searchable'] ?? null)->toBeTrue()
        ->and($data['clinical_conditions'] ?? null)->toBe(['cond-500'])
        ->and($data['wordpress_author_login'] ?? null)->toBe('example-author-1');
});

it('imports the treatment records of the captured migration API fixture as served', function (): void {
    $records = [MigrationApiFixtures::record('posts/treatment'), MigrationApiFixtures::record('posts/treatment', index: 1)];
    $run = treatmentApiImportRun($records);
    $missing = ImportWarningManager::getWarnings('content', 'treatment_values_not_imported');

    expect(array_keys($run['pageData']))->toBe([1001, 1002]);

    foreach ($records as $record) {
        $meta = $record['meta'];
        $shortDesc = \is_array($meta) && \is_array($meta['treatment_procedure_short_desc'] ?? null) ? $meta['treatment_procedure_short_desc'][0] ?? null : null;
        $entry = treatmentEntry(\is_string($record['slug']) ? $record['slug'] : '');
        $blueprint = $entry->blueprint();

        expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('clinical_service')
            ->and($entry->published())->toBeTrue()
            ->and($entry->get('title'))->toBe($record['title'])
            ->and($entry->get('wordpress_source'))->toMatchArray(['id' => $record['id'], 'type' => 'post'])
            ->and($entry->get('original_wordpress_url'))->toBe($record['link'])
            ->and($entry->get('excerpt'))->toBeString()->toBe($shortDesc);
    }

    // The fixture's invented values are not post ids, so each link is reported rather than guessed
    // at, and the drug row the fixture now fills (#776) has an invented RxCUI that is not digits.
    // Each record's body has text, which the blueprint has no field for (#1021), and neither has it
    // one for the podcast topic and the CTA bar (#1427)
    $reported = [];

    foreach ($missing as $warning) {
        $postId = \is_array($warning) ? $warning['post_id'] ?? null : null;
        $detail = \is_array($warning) ? $warning['detail'] ?? null : null;
        $reported[] = (\is_string($postId) ? $postId : '?').' '.(\is_string($detail) ? strstr($detail, ':', true) : '?');
    }

    expect($reported)->toBe([
        '1001 schema_drug_0_schema_drug_rxcui',
        '1001 treatment_conditions',
        '1001 treatment_procedure_schema_primaryprevention',
        '1001 treatment_procedure_schema_secondaryprevention',
        '1001 treatment_procedure_schema_treatedmedicalcondition',
        '1001 treatment_procedure_expertise',
        '1001 treatment_procedure_locations',
        '1001 treatment_procedure_physicians',
        '1001 treatment_procedure_clinical_resources',
        '1001 treatment_procedure_youtube_link',
        '1001 treatment_procedure_clinical_trials',
        '1001 treatment_procedure_cta row 0',
        '1001 podcast_topic_name_uams_health_talk',
        '1001 cta',
        '1002 schema_drug_0_schema_drug_rxcui',
        '1002 treatment_conditions',
        '1002 treatment_procedure_schema_primaryprevention',
        '1002 treatment_procedure_schema_secondaryprevention',
        '1002 treatment_procedure_schema_treatedmedicalcondition',
        '1002 treatment_procedure_expertise',
        '1002 treatment_procedure_locations',
        '1002 treatment_procedure_physicians',
        '1002 treatment_procedure_clinical_resources',
        '1002 treatment_procedure_youtube_link',
        '1002 treatment_procedure_clinical_trials',
        '1002 treatment_procedure_cta row 0',
        '1002 podcast_topic_name_uams_health_talk',
        '1002 cta',
    ])
        // The rows and choices the fixture now fills (#776) reach the checks behind them
        ->and(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_to_check'), 'detail'))->toBe([
            'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple: WordPress says None, which schema_relevant_specialty does not offer; left empty',
            'schema_drug_0: imported without rxcui, which the field requires',
            "schema_medicaldevice: imported, but schema_uses_device shows only for BloodTest, ImagingTest, MedicalTestPanel, PathologyTest, and an editor's save drops a hidden field",
            "schema_drug: imported, but schema_drug shows only for TherapeuticProcedure, and an editor's save drops a hidden field",
            'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple: WordPress says None, which schema_relevant_specialty does not offer; left empty',
            'schema_drug_0: imported without rxcui, which the field requires',
            "schema_medicaldevice: imported, but schema_uses_device shows only for BloodTest, ImagingTest, MedicalTestPanel, PathologyTest, and an editor's save drops a hidden field",
            "schema_drug: imported, but schema_drug shows only for TherapeuticProcedure, and an editor's save drops a hidden field",
        ]);
});

it('maps the values and links of a treatment the migration API serves', function (): void {
    treatmentApiImportRun([MigrationApiFixtures::post('treatment', [
        'id' => 411,
        'slug' => 'mri',
        'title' => 'MRI',
        'link' => 'https://example.test/treatment/mri/',
        'content' => '',
        'meta' => [
            'treatment_procedure_alternate' => ['1'],
            '_treatment_procedure_alternate' => ['field_5a1b2c3d4e5f6'],
            'treatment_procedure_alternate_0_text' => ['Magnetic resonance imaging'],
            'treatment_procedure_short_desc' => ['Pictures of the inside of the body.'],
            'schema_medicalentity_subtype_availableservice' => ['MedicalTest'],
            'schema_medicaltest_subtype' => ['ImagingTest'],
            'treatment_conditions' => [serialize(['500'])],
            '_treatment_conditions' => ['field_5a1b2c3d4e5f7'],
            'treatment_procedure_physicians' => [serialize(['301'])],
            'treatment_procedure_locations' => [serialize(['900'])],
        ],
    ])]);
    $mri = treatmentEntry('mri');

    expect(array_column((array) $mri->get('alternate_name'), 'text'))->toBe(['Magnetic resonance imaging'])
        ->and($mri->get('excerpt'))->toBe('Pictures of the inside of the body.')
        ->and($mri->get('schema_type'))->toBe(['selections' => ['MedicalTest', 'ImagingTest'], 'value' => 'ImagingTest'])
        ->and($mri->get('clinical_conditions'))->toBe(['cond-500'])
        ->and($mri->get('clinical_providers'))->toBe(['person-301'])
        ->and($mri->get('clinical_locations'))->toBe(['loc-900'])
        ->and(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'))->toBe([]);
});

it('imports only the records the migration API serves as treatments', function (): void {
    $run = treatmentApiImportRun(
        [MigrationApiFixtures::post('treatment', ['id' => 412, 'slug' => 'biopsy', 'title' => 'Biopsy', 'meta' => []])],
        ['condition' => [MigrationApiFixtures::post('condition', ['id' => 413, 'slug' => 'asthma', 'title' => 'Asthma', 'meta' => []])]]
    );
    $services = array_filter(EntryFacade::all()->all(), static fn (mixed $entry): bool => $entry instanceof Entry && $entry->collectionHandle() === 'clinical_services');

    expect(array_keys($run['pageData']))->toBe([412])
        ->and($services)->toHaveCount(1)
        ->and(treatmentEntry('biopsy')->get('title'))->toBe('Biopsy')
        ->and($run['output'])->not->toContain('asthma');
});

it('carries no ShowPeople shortcodes, categories or tags', function (): void {
    $creator = new TreatmentEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([])
        ->and($creator->getPostTags())->toBe([]);
});

it('gives a slug-less draft a slug a published treatment of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('treatment', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => []]),
        MigrationApiFixtures::post('treatment', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => []]),
    ];

    treatmentApiImportRun($posts);

    expect(SlugsByPostId::in('clinical_services'))->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

/**
 * Run the creator over the fixture treatments, served by the migration API and
 * materialized as an API-sourced run materializes them.
 *
 * @param  string  $entryBehavior  The entry overwrite behavior
 * @param  list<array<string, mixed>>  $extra  More treatment records to serve after the two
 * @param  ?TreatmentEntryCreator  $creator  The creator to run; the default one when null
 * @return array{output: string, pageData: array<int|string, mixed>} What the run printed and returned
 */
function treatmentImportRun(string $entryBehavior = 'Overwrite matching files', array $extra = [], ?TreatmentEntryCreator $creator = null): array
{
    return treatmentApiImportRun([...treatmentRecords(), ...$extra], creator: $creator, entryBehavior: $entryBehavior);
}

/**
 * Run the creator over records served by the migration API, materialized as an
 * API-sourced run materializes them.
 *
 * @param  list<array<string, mixed>>  $treatments  The records served for `treatment`
 * @param  array<string, list<array<string, mixed>>>  $otherTypes  Records served for other post types
 * @param  ?TreatmentEntryCreator  $creator  The creator to run; the default one when null
 * @param  string  $entryBehavior  The entry overwrite behavior
 * @return array{output: string, pageData: array<int|string, mixed>} What the run printed and returned
 */
function treatmentApiImportRun(array $treatments, array $otherTypes = [], ?TreatmentEntryCreator $creator = null, string $entryBehavior = 'Overwrite matching files'): array
{
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['treatment' => $treatments] + $otherTypes));

    $output = new BufferedOutput;

    $creator ??= new TreatmentEntryCreator;
    $creator->setEntryOverwriteBehavior($entryBehavior);

    $pageData = $creator->createEntries('default', 'clinical_services', $parser, new AssetImporter, $output, new MetadataMapper, new ContentProcessor);

    return ['output' => $output->fetch(), 'pageData' => $pageData];
}

/**
 * The data of the one `clinical_services` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The WordPress post name
 * @return array<array-key, mixed> The entry data, null values included
 */
function treatmentData(string $slug): array
{
    $data = treatmentEntry($slug)->data();
    \assert($data instanceof Collection);

    return $data->all();
}

/**
 * The one `clinical_services` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The WordPress post name
 * @return Entry The entry
 */
function treatmentEntry(string $slug): Entry
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'clinical_services' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No clinical_services entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * Remove a file or a directory tree.
 *
 * @param  string  $path  The path
 */
function treatmentRemoveTree(string $path): void
{
    if (is_file($path) || is_link($path)) {
        unlink($path);

        return;
    }

    if (! is_dir($path)) {
        return;
    }

    $children = scandir($path);

    foreach (is_array($children) ? $children : [] as $child) {
        if ($child !== '.' && $child !== '..') {
            treatmentRemoveTree($path.'/'.$child);
        }
    }

    rmdir($path);
}

/**
 * One treatment record as the migration API serves it, from the captured fixture.
 *
 * @param  int  $id  The post id
 * @param  string  $slug  The post name
 * @param  string  $title  The title
 * @param  array<string, string>  $meta  The postmeta, one value per key
 * @param  array<string, mixed>  $overrides  Other members to replace
 * @return array<string, mixed> The record
 */
function treatmentRecord(int $id, string $slug, string $title, array $meta, array $overrides = []): array
{
    return MigrationApiFixtures::post('treatment', [
        'id' => $id,
        'slug' => $slug,
        'title' => $title,
        'status' => 'publish',
        'link' => "https://example.test/treatment/{$slug}/",
        'date_created' => '2024-01-02 03:04:05',
        'date_created_gmt' => '2024-01-02 03:04:05',
        'content' => '',
        // The API serves each meta key as a list of its values
        'meta' => array_map(static fn (string $value): array => [$value], $meta),
        ...$overrides,
    ]);
}

/**
 * The two fixture treatments: a published test and a draft procedure.
 *
 * @return list<array<string, mixed>> The records
 */
function treatmentRecords(): array
{
    return [
        treatmentRecord(401, 'mri', 'MRI', [
            'treatment_procedure_searchable' => '1',
            'treatment_procedure_alternate' => '1',
            'treatment_procedure_alternate_0_text' => 'Magnetic resonance imaging',
            'treatment_procedure_short_desc' => 'Pictures of the inside of the body.',
            'schema_medicalentity_subtype_availableservice' => 'MedicalTest',
            'schema_medicaltest_subtype' => 'ImagingTest',
            'treatment_procedure_schema_relevantspecialty_schema_medicalspecialty_multiple' => serialize(['Radiography']),
            'schema_medicalimagingtechnique' => 'MRI',
            'schema_sameas' => '1',
            'schema_sameas_0_schema_sameas_url' => 'https://en.wikipedia.org/wiki/Magnetic_resonance_imaging',
            'treatment_conditions' => serialize(['500']),
            'treatment_procedure_schema_usedtodiagnose' => serialize(['500', '501']),
            'treatment_procedure_schema_subtest_schema_medicaltest' => serialize(['402']),
            'treatment_procedure_physicians' => serialize(['301']),
            'treatment_procedure_locations' => serialize(['900']),
            'treatment_procedure_content' => '<p>Not read.</p>',
        ], ['date_modified' => '2024-05-06 07:08:09', 'date_modified_gmt' => '2024-05-06 07:08:09']),
        treatmentRecord(402, 'craniotomy', 'Craniotomy', [
            'treatment_procedure_short_desc' => str_repeat('a', 161),
            'schema_medicalentity_subtype_availableservice' => 'MedicalProcedure',
            'schema_medicalprocedure_subtype' => 'TherapeuticProcedure',
            'schema_therapeuticprocedure_subtype' => '0',
            'schema_medicalproceduretype' => 'Invasive',
            'schema_drug' => '1',
            'schema_drug_0_schema_drug_rxcui' => '12345',
        ], ['status' => 'draft']),
    ];
}

it('leaves a treatment the site refused to save out of the page data, reporting it (#837)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $run = treatmentImportRun();

    expect($run['pageData'])->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->not->toBe([])
        ->and($run['output'])->not->toContain('Created entry');
});

it('reports a body holding only media the converter cannot keep, rather than reading it as empty (#1035)', function (string $content): void {
    treatmentImportRun(extra: [treatmentRecord(408, 'media', 'Media', [], ['content' => $content])]);

    expect(treatmentEntry('media')->get('page_builder'))->toBeNull()
        ->and(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toContain('content: the page content converted to nothing');
})->with([
    'iframe' => ['<iframe src="https://www.youtube.com/embed/abc123"></iframe>'],
    'video' => ['<video></video>'],
    'audio' => ['<audio></audio>'],
    'embed' => ['<embed src="https://example.test/a.pdf">'],
    'object' => ['<object></object>'],
]);

it('reports the ACF blocks of a body that otherwise converts to nothing (#1035)', function (): void {
    treatmentImportRun(extra: [treatmentRecord(409, 'acf-only', 'Acf Only', [], ['content' => "<iframe src=\"https://example.test/map\"></iframe>\n<!-- wp:acf/unknown {\"name\":\"acf/unknown\"} /-->"])]);

    $reported = array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail');

    expect($reported)->toContain('content: the page content converted to nothing')
        ->and($reported)->toContain('content: ACF blocks not imported (acf/unknown)');
});

it("imports the fields behind the page's other sections, and reports what it left out (#1427)", function (): void {
    $blueprint = BlueprintFacade::find('collections.clinical_services.clinical_service');
    \assert($blueprint instanceof Blueprint);
    $blueprint->setContents(['fields' => array_map(
        static fn (string $handle): array => ['handle' => $handle, 'field' => ['type' => 'text']],
        ['title', 'video_url', 'clinical_trials', 'cta']
    )]);
    $blueprint->save();

    treatmentApiImportRun([MigrationApiFixtures::post('treatment', ['id' => 345, 'slug' => 'example-treatment', 'title' => 'Example', 'content' => '', 'meta' => ['treatment_procedure_podcast_name' => 'Example topic', 'treatment_procedure_youtube_link' => 'https://youtu.be/abcdefghijk', 'treatment_procedure_clinical_trials' => 'yes', 'treatment_procedure_cta' => '3', 'treatment_procedure_cta_0_cta_bar_heading' => 'One', 'treatment_procedure_cta_1_cta_bar_heading' => 'Two', 'treatment_procedure_cta_2_cta_bar_heading' => 'Three']])]);

    $data = treatmentData('example-treatment');
    $reports = json_encode(ImportWarningManager::getWarningsByCategory('content'));

    expect($data)->toHaveKey('video_url', 'https://youtu.be/abcdefghijk')
        ->toHaveKey('clinical_trials', null)
        ->not->toHaveKey('podcast_topic_name_uams_health_talk')
        ->and($data['cta'] ?? null)->toHaveCount(3)
        ->and($reports)->toContain("treatment_procedure_clinical_trials: 'yes' is not 0 or 1")
        ->toContain('podcast_topic_name_uams_health_talk: the clinical_service blueprint has no such field')
        ->toContain('treatment_values_to_check')
        ->toContain('cta: 3 CTA bars, more than the field allows (2)');
});
