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
use Statamic\Facades\Taxonomy as TaxonomyFacade;
use Statamic\Facades\Term as TermFacade;
use Statamic\Fields\Blueprint;
use Statamic\Taxonomies\LocalizedTerm;
use Statamic\Taxonomies\Taxonomy;
use Statamic\Taxonomies\Term;
use Statamic\Testing\Concerns\PreventsSavingStacheItemsToDisk;
use Symfony\Component\Console\Output\BufferedOutput;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\SameSitePolicy;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\ProviderEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\WorkdayIds;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderContactMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderEducationMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;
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
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class, PreventsSavingStacheItemsToDisk::class);

/**
 * Imports Find-a-Doc providers into `people` through the production creator (wordpress-importer#8).
 *
 * The export is synthetic. Its published provider reproduces the shape read from
 * uamshealth.com on 2026-12-09: name parts, the clinical switches, an NPI, an Epic SER
 * id, Workday ids, a headshot and a wide image. Its draft carries values the fields do
 * not accept and a headshot whose attachment is not in the export.
 *
 * Base class: `StatamicTestCase` (`tests/Integration`). A real collection and
 * blueprint are reachable under Testbench, so this runs in the standalone gate.
 *
 * @command  php vendor/bin/pest tests/Integration/ProviderImportTest.php
 */
beforeEach(function (): void {
    UnresolvedFindADocLinks::clear();
    config(['statamic.search.indexes' => []]);

    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
    ]);

    $collection = CollectionFacade::make('people');
    $collection->sites(['default']);
    $collection->save();

    // `another` sorts first, so an entry saved without naming `person` lands on it
    foreach (['another', 'person'] as $handle) {
        $blueprint = BlueprintFacade::make($handle);
        $blueprint->setNamespace('collections.people');
        $blueprint->setContents(['fields' => [['handle' => 'title', 'field' => ['type' => 'text']]]]);
        $blueprint->save();
    }

    // The host's credentials, patient types and service lines, which the import matches and never creates
    foreach ([
        'credentials' => ['md' => 'M.D.', 'phd_nonclinical' => 'Ph.D. (Non-Clinical)'],
        'education_organizations' => ['university-of-arkansas-for-medical-sciences' => 'University of Arkansas for Medical Sciences'],
        'specialties_acgme' => ['internal-medicine' => 'Internal Medicine'],
        'residency_years' => ['pgy-2' => 'PGY-2'],
        'affiliations_hospital' => ['uams' => 'UAMS Medical Center'],
        'certifications' => ['abim-im' => 'American Board of Internal Medicine — Internal Medicine'],
    ] as $handle => $titles) {
        $taxonomy = TaxonomyFacade::make($handle);

        if (! $taxonomy instanceof Taxonomy) {
            throw new RuntimeException("Could not make the {$handle} taxonomy.");
        }

        $taxonomy->sites(['default']);
        $taxonomy->save();

        foreach ($titles as $slug => $title) {
            $term = TermFacade::make();

            if (! $term instanceof Term) {
                throw new RuntimeException('Could not make a term.');
            }

            $term->taxonomy($handle);
            $term->slug($slug);
            $term->set('title', $title);

            // The one certification is a board certification
            if ($handle === 'certifications') {
                $term->set('board_certification_query', true);
                $term->set('credential_kind', 'certification');
            }

            $term->save();
        }
    }

    foreach ([
        ['clinical_specializations', 'cs-internal-medicine', 'internal-medicine', 'Internal Medicine', ['code' => '207R00000X']],
        ['patient_types', 'pt-adults', 'adults', 'Adults', []],
        ['organizations', 'org-msk', 'musculoskeletal-service-line', 'Musculoskeletal Service Line', ['organization_role' => 'service_line']],
        ['organizations', 'org-im', 'internal-medicine', 'Department of Internal Medicine', ['organization_role' => 'department_academic']],
        ['recognition_lists', 'list-soiree-2022', 'soiree-top-docs-2022', 'Soirée Top Docs 2022', []],
        ['clinical_locations', 'loc-900', 'uams-medical-center', 'UAMS Medical Center', ['wordpress_source' => ['site' => 'uamshealth.com', 'id' => 900, 'type' => 'post']]],
    ] as [$handle, $id, $slug, $title, $values]) {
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
        $entry->data(['title' => $title, ...$values]);
        $entry->save();
    }

    // Image uploads are off, so an image resolves to its attachment URL without a download
    config(['wordpress-import.upload_images' => false, 'wordpress-import.upload_files' => false]);

    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    UnresolvedFindADocLinks::clear();
    LinkProcessor::clearDeferredData();
    BaseEntryCreator::clearTaxonomyCaches();
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearXmlPath();
    ProcessingContext::clearWordPressPageLink();

    foreach (['collections.people.another', 'collections.people.person'] as $handle) {
        $blueprint = BlueprintFacade::find($handle);

        if ($blueprint instanceof Blueprint) {
            $blueprint->delete();
        }
    }

    TemporaryFileRegistry::sweep();
    providerRemoveTree(ContentRoot::collections().'/people');
    providerRemoveTree(ContentRoot::collections().'/people.yaml');
});

it('imports every provider on the person blueprint, publishing only the published one', function (): void {
    $run = providerImportRun();
    $blueprint = providerEntry('leonard-mccoy')->blueprint();

    expect($blueprint instanceof Blueprint ? $blueprint->handle() : null)->toBe('person')
        ->and(providerEntry('leonard-mccoy')->published())->toBeTrue()
        ->and(providerEntry('christine-chapel')->published())->toBeFalse()
        ->and(providerEntry('leonard-mccoy')->get('title'))->toBe('Leonard H. McCoy, M.D.')
        ->and(providerEntry('leonard-mccoy')->get('original_wordpress_url'))->toBe('https://example.test/provider/leonard-mccoy/')
        ->and(array_keys($run['pageData']))->toEqualCanonicalizing([301, 302]);
});

it('maps the plain values and converts the clinical bio and focus', function (): void {
    $run = providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');

    expect($mccoy->get('person_name'))->toMatchArray(['first_name' => ['text' => 'Leonard', 'phonetic_text' => ''], 'generational_suffix' => 'Jr.'])
        ->and($mccoy->get('gender'))->toBe('Male')
        ->and($mccoy->get('appointments_query'))->toBeTrue()
        ->and($mccoy->get('clinical_role_query'))->toBeTrue()
        ->and($mccoy->get('npi'))->toBe('1234567890')
        ->and($mccoy->get('epic_ser_id'))->toBe('98765')
        ->and($mccoy->get('uams_workday_id'))->toBe(['workday_universal_id' => '111', 'workday_employee_id' => '222'])
        ->and($mccoy->get('bio_clinical'))->toBe(providerBody())
        ->and($mccoy->get('clinical_focus'))->toBe(providerBody())
        ->and($run['converted'])->toBe(['<p>Bio.</p>', '<p>Focus.</p>']);
});

it('maps the languages, credentials, patient types, service line and clinical specialization from their term ids', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');

    expect($mccoy->get('language'))->toBe(['es', 'en'])
        ->and($mccoy->get('credentials'))->toBe(['md', 'phd_nonclinical'])
        ->and($mccoy->get('patient_types'))->toBe(['pt-adults'])
        ->and($mccoy->get('service_line'))->toBe('org-msk')
        ->and($mccoy->get('clinical_specializations'))->toBe(['cs-internal-medicine'])
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toBe([
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => 'physician_degree: Ph.D. imported as phd_nonclinical, beside another doctorate'],
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "physician_awards: 'Teaching Award' has the years '2024-2025', imported as 2025"],
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => 'physician_education: 1 education row imported without the degree the set requires'],
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => 'physician_education: 1 training row imported without the specialty the set requires'],
        ]);
});

it('maps the awards, reference pages and Google Business Profile switch', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');
    $awards = (array) $mccoy->get('awards');

    expect(array_column($awards, 'type'))->toBe(['award'])
        ->and(array_column($awards, 'title'))->toBe(['Teaching Award'])
        ->and(array_column($awards, 'award_date'))->toBe(['2025'])
        ->and(array_column($awards, 'notes'))->toBe(['College of Medicine'])
        ->and(array_column((array) $mccoy->get('same_as'), 'url'))->toBe(['https://example.test/?a=1&b=2'])
        ->and($mccoy->get('google_business_profile_clinical_query'))->toBeTrue()
        ->and($mccoy->get('alternate_name'))->toBeNull();
});

it('routes the education rows to their sets, matching the school and specialty', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');
    $training = (array) $mccoy->get('training');
    $education = (array) $mccoy->get('education');

    expect(array_column($training, 'type'))->toBe(['medical_residency', 'medical_internship'])
        ->and(array_column($training, 'specialty'))->toBe([['specialties_acgme::internal-medicine']])
        ->and(array_column($training, 'organization'))->toBe([['university-of-arkansas-for-medical-sciences'], ['university-of-arkansas-for-medical-sciences']])
        ->and(array_column($training, 'specialty_free_text'))->toBe(['Transitional Year'])
        ->and(array_column($training, 'chief_query'))->toBe([false])
        ->and(array_column($education, 'type'))->toBe(['post_secondary'])
        ->and(array_column($education, 'organization'))->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toContain(
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "physician_education: school 'starfleet-medical' (Starfleet Medical) has no education_organizations term"],
        );
});

it('maps the faculty and leadership titles, matching the department to an academic unit', function (): void {
    providerImportRun();
    $titles = (array) providerEntry('leonard-mccoy')->get('job_title');

    expect(array_column($titles, 'type'))->toBe(['faculty_role_title', 'academic_leadership_role'])
        ->and(array_column(array_column($titles, 'title'), 'role'))->toBe(['professor', 'chair'])
        ->and(array_column(array_column($titles, 'title'), 'configuration'))->toBe(['faculty', 'academic_leadership'])
        ->and(array_column($titles, 'department'))->toBe(['org-im']);
});

it('maps the PubMed values and the contact information', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');

    expect($mccoy->get('pubmed_author_id'))->toBe('mccoy lh')
        ->and($mccoy->get('research_publication_display_count'))->toBe(3)
        ->and(array_column((array) $mccoy->get('research_publication_select'), 'pmid'))->toBe(['31234567'])
        ->and($mccoy->get('telephone'))->toBe('+15016868000')
        ->and($mccoy->get('clinical_hospital_affiliation'))->toBe(['uams']);
});

it('maps the board certifications and recognition lists to existing terms and entries', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');
    $rows = $mccoy->get('certifications');

    expect(is_array($rows) ? array_map(static fn (mixed $row): mixed => is_array($row) ? array_diff_key($row, ['id' => true]) : $row, $rows) : $rows)
        ->toBe([['type' => 'board_certification', 'enabled' => true, 'activity' => 'abim-im']])
        ->and($mccoy->get('recognition_lists'))->toBe(['list-soiree-2022']);
});

it('links a provider to the imported location carrying its post id', function (): void {
    providerImportRun();

    expect(providerEntry('leonard-mccoy')->get('clinical_locations'))->toBe(['loc-900']);
});

it('maps the resident profile group and medical school', function (): void {
    providerImportRun();
    $chapel = providerEntry('christine-chapel');

    expect($chapel->get('home_country_query'))->toBe('us')
        ->and($chapel->get('hometown_us'))->toBe(['preset' => 'american', 'city' => 'Conway'])
        ->and($chapel->get('resident_academic_department'))->toBe('org-im')
        ->and($chapel->get('resident_chief_query'))->toBeFalse()
        ->and($chapel->get('resident_academic_year'))->toBe('pgy-2')
        ->and($chapel->get('trainee_type'))->toBe('resident')
        ->and(providerEntry('leonard-mccoy')->get('trainee_type'))->toBeNull()
        ->and(array_map(static fn (mixed $row): mixed => \is_array($row) ? array_diff_key($row, ['id' => true]) : $row, (array) $chapel->get('education')))
        ->toBe([['type' => 'post_secondary', 'enabled' => true, 'organization' => 'university-of-arkansas-for-medical-sciences', 'activity' => 'md']]);
});

it('imports an endowed or named chair in the academic admin titles as an award, not a leadership title (#1088)', function (): void {
    $export = file_get_contents(providerExport());

    if (! is_string($export)) {
        throw new RuntimeException('Could not read the fixture export.');
    }

    // The provider's one academic admin title becomes a distinguished chair
    $swapped = str_replace('<![CDATA[Department Chair]]>', '<![CDATA[Harry P. Ward Chancellor&#039;s Distinguished Chair of Medicine]]>', $export, $count);
    $path = TemporaryFileRegistry::create('provider-import-chair');
    file_put_contents($path, $swapped);

    providerImportRun(path: $path);
    $mccoy = providerEntry('leonard-mccoy');
    $awards = (array) $mccoy->get('awards');

    expect($count)->toBe(1)
        ->and(array_column($awards, 'title'))->toBe(['Teaching Award', "Harry P. Ward Chancellor's Distinguished Chair of Medicine"])
        ->and(array_column($awards, 'award_date'))->toBe(['2025'])
        ->and(array_column((array) $mccoy->get('job_title'), 'type'))->not->toContain('academic_leadership_role')
        ->and(json_encode(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'), JSON_THROW_ON_ERROR))->not->toContain('Distinguished Chair');
});

it('reads the stored trainee type radio first, and the old resident toggle only without it (#873)', function (string $slug, array $meta, ?string $expected, ?string $detail): void {
    providerImportRun(path: providerTraineeTypeExport($slug, $meta));
    $entry = providerEntry($slug);
    $postId = $slug === 'leonard-mccoy' ? '301' : '302';
    $details = [];

    // Only this provider's trainee type lines: the other provider keeps its own
    foreach (ImportWarningManager::getWarnings('content', 'provider_values_not_imported') as $warning) {
        $line = \is_array($warning) && ($warning['post_id'] ?? null) === $postId ? ($warning['detail'] ?? null) : null;

        if (\is_string($line) && str_starts_with($line, 'physician_trainee_type')) {
            $details[] = $line;
        }
    }

    expect($entry->get('trainee_type'))->toBe($expected)
        ->and($details)->toBe($detail === null ? [] : [$detail]);
})->with([
    'a stored resident with no toggle' => ['leonard-mccoy', ['physician_trainee_type' => 'resident'], 'resident', null],
    'the toggle on with no radio' => ['christine-chapel', ['physician_resident' => '1'], 'resident', null],
    'the toggle on with a stored fellow' => ['christine-chapel', ['physician_resident' => '1', 'physician_trainee_type' => 'fellow'], 'fellow', null],
    'the toggle on with a stored intern' => ['christine-chapel', ['physician_resident' => '1', 'physician_trainee_type' => 'intern'], 'intern', null],
    'the toggle on with a stored student' => ['christine-chapel', ['physician_resident' => '1', 'physician_trainee_type' => 'student'], 'student', null],
    'the toggle on with a stored none' => ['christine-chapel', ['physician_resident' => '1', 'physician_trainee_type' => 'none'], 'none', null],
    'a stored resident with the toggle off' => ['christine-chapel', ['physician_resident' => '0', 'physician_trainee_type' => 'resident'], 'resident', null],
    'a stored value outside the keys' => ['leonard-mccoy', ['physician_trainee_type' => 'attending'], null, "physician_trainee_type: 'attending' is not none, resident, fellow, intern or student"],
    'neither field' => ['leonard-mccoy', [], 'none', null],
]);

it('imports a resident recorded only by the trainee type radio as a resident (#874)', function (): void {
    providerImportRun(path: providerTraineeTypeExport('christine-chapel', ['physician_trainee_type' => 'resident']));
    $chapel = providerEntry('christine-chapel');

    expect($chapel->get('resident_query'))->toBeTrue()
        ->and($chapel->get('uams_worker_query'))->toBeTrue()
        ->and($chapel->get('hometown_us'))->toBe(['preset' => 'american', 'city' => 'Conway'])
        ->and($chapel->get('resident_academic_year'))->toBe('pgy-2')
        ->and(array_column((array) $chapel->get('education'), 'organization'))->toBe(['university-of-arkansas-for-medical-sciences']);
});

it('imports a provider the trainee type radio says is not a resident as not one, whatever the old toggle holds (#874)', function (): void {
    providerImportRun(path: providerTraineeTypeExport('christine-chapel', ['physician_resident' => '1', 'physician_trainee_type' => 'fellow']));
    $chapel = providerEntry('christine-chapel');

    expect($chapel->get('resident_query'))->toBeFalse()
        ->and($chapel->get('hometown_us'))->toBeNull()
        ->and($chapel->get('resident_academic_year'))->toBeNull()
        ->and($chapel->get('education'))->toBeNull();
});

it('imports the headshot and the wide image into their containers', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');

    expect($mccoy->get('portrait'))->toBe('https://example.test/wp-content/uploads/headshot-8001.jpg')
        ->and($mccoy->get('portrait_wide'))->toBe('https://example.test/wp-content/uploads/wide-8002.jpg')
        ->and(providerEntry('christine-chapel')->get('portrait'))->toBeNull();
});

it('reports each value it left out, naming the provider', function (): void {
    providerImportRun();
    // The final pass reports the link to a location the run never read (#816)
    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toBe([
        ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "physician_education: school 'starfleet-medical' (Starfleet Medical) has no education_organizations term"],
        ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "physician_academic_admin_title: department 'musculoskeletal-service-line' (Musculoskeletal Service Line) has no academic-unit organizations entry"],
        ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "physician_trainee_type: 'attending' is not none, resident, fellow, intern or student"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => "physician_gender: 'unknown' is not female, male or other"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => "physician_npi: '12345' is not a 10-digit NPI"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => "degree 'cnp' (CNP) has no matching term in credentials"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => "physician_title: clinical title 'dietitian' (Dietitian) has the taxonomy code 133V00000X, which no clinical_specializations entry carries"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => "physician_resident_hometown_state: 'Arkansas' left out, as the host's list of states could not be read"],
        ['site' => 'default', 'post_id' => '302', 'title' => 'Christine Chapel', 'detail' => 'portrait: attachment 8999 was not imported'],
        ['site' => 'default', 'collection' => 'people', 'field' => 'physician_locations', 'target_collection' => 'clinical_locations', 'links' => 1, 'detail' => 'physician_locations: 1 link to posts that are not clinical_locations posts in this run', 'post_ids' => ['901']],
    ])
        ->and(providerEntry('christine-chapel')->get('npi'))->toBeNull();
});

it('writes every owned field for a provider with no values (#1195)', function (): void {
    $path = TemporaryFileRegistry::create('provider-import-bare');
    file_put_contents($path, <<<'XML'
        <?xml version="1.0" encoding="UTF-8"?>
        <rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
        <channel>
        <title>Providers</title>
        <link>https://example.test</link>
        <wp:base_blog_url>https://example.test</wp:base_blog_url>
        <item>
          <title>Bare</title>
          <link>https://example.test/provider/bare/</link>
          <wp:post_id>390</wp:post_id>
          <wp:post_name>bare</wp:post_name>
          <wp:status>publish</wp:status>
          <wp:post_type>provider</wp:post_type>
        </item>
        </channel>
        </rss>
        XML);

    providerImportRun(path: $path);
    $data = providerEntry('bare')->data();
    \assert($data instanceof Collection);

    // Spelled out rather than read from OWNED_FIELDS, so a field dropped from that list fails here
    $owned = [
        'person_name', 'gender', 'appointments_query', 'clinical_role_query', 'direct_patient_care_query',
        'appointments_individual_query', 'primary_care_query', 'accepting_patients_query', 'referral_required',
        'second_opinions_query', 'hidden_from_provider_list_query', 'clinical_profile_disable_query',
        'resident_query', 'uams_worker_query', 'treatment_team_query', 'npi_query', 'npi', 'epic_ser_id_query',
        'epic_ser_id', 'uams_workday_id', 'uams_worker_subtype', 'podcast_guest_name_uams_health_talk',
        'bio_clinical_short', 'bio_academic_short', 'research_interests_free_text', 'clinical_video_url',
        'research_profile_url', 'bio_clinical', 'clinical_focus', 'bio_academic', 'bio_research', 'language',
        'credentials', 'patient_types', 'service_line', 'clinical_specializations', 'member_of',
        'clinical_hospital_affiliation', 'google_business_profile_clinical_category', 'awards', 'alternate_name',
        'same_as', 'google_business_profile_clinical_query', 'google_business_profile_clinical_exclude_query',
        'google_business_profile_clinical_cid', 'education', 'training', 'job_title', 'pubmed_author_id',
        'research_publication_display_count', 'research_publication_select', 'telephone', 'telephone_mobile', 'fax',
        'email', 'resident_academic_department', 'resident_chief_query', 'resident_academic_year',
        'home_country_query', 'hometown_us', 'hometown_canada', 'hometown_international', 'trainee_type',
        'certifications', 'recognition_lists', 'clinical_locations', 'expertise', 'conditions', 'treatments',
        'clinical_resources', 'portrait', 'portrait_wide', 'wordpress_author_login', 'profile_page_query',
        'credentials_query',
    ];

    expect(array_values(array_diff($owned, $data->keys()->all())))->toBe([])
        ->and($data->get('person_name'))->toBeNull()
        ->and($data->get('credentials_query'))->toBeNull();
});

it('owns every field the mapper tables name, and every field the fixture providers get (#1195)', function (): void {
    providerImportRun();
    $written = [
        ...array_values(ProviderFieldMapper::SWITCHES),
        ...array_values(ProviderFieldMapper::TEXT),
        ...array_values(ProviderFieldMapper::RICH_TEXT),
        ...array_values(ProviderContactMapper::FIELDS),
        ...array_column(ProviderEducationMapper::SETS, 0),
        ...array_column(ProviderRelationshipMapper::RELATIONSHIPS, 'field'),
        ...array_column(ProviderTermMapper::MATCHED_TARGETS, 'field'),
        ...array_column(ProviderEntryCreator::PORTRAITS, 0),
    ];

    foreach (['leonard-mccoy', 'christine-chapel'] as $slug) {
        $data = providerEntry($slug)->data();
        \assert($data instanceof Collection);
        $written = [...$written, ...$data->keys()->all()];
    }

    // The fields every import sets, and the three the list says why it leaves out
    $apart = ['blueprint', 'id', 'title', 'original_wordpress_url', 'wordpress_source', 'wordpress_relationships', 'updated_at', 'visibility_level', 'credentials_query', 'uams_employee_subtype'];

    expect(array_values(array_diff(array_unique($written), $apart, ProviderEntryCreator::OWNED_FIELDS)))->toBe([]);
});

it('leaves an existing provider alone under "Skip matching files"', function (): void {
    providerImportRun();
    $before = providerEntry('leonard-mccoy')->get('npi');

    $second = providerImportRun(entryBehavior: 'Skip matching files');

    expect(providerEntry('leonard-mccoy')->get('npi'))->toBe($before)
        ->and($second['output'])->toContain('already exists')
        ->and($second['converted'])->toBe([]);
});

it('imports a provider under "Skip matching files" when none exists yet', function (): void {
    $run = providerImportRun(entryBehavior: 'Skip matching files');

    expect(providerEntry('leonard-mccoy')->get('npi'))->toBe('1234567890')
        ->and($run['output'])->not->toContain('already exists')
        ->and($run['converted'])->toBe(['<p>Bio.</p>', '<p>Focus.</p>']);
});

it("registers each skipped provider's URL and page data", function (): void {
    providerImportRun();
    LinkProcessor::clearDeferredData();

    $second = providerImportRun(entryBehavior: 'Skip matching files');

    expect(array_keys($second['pageData']))->toEqualCanonicalizing([301, 302])
        ->and(array_column($second['pageData'], 'title'))->toEqualCanonicalizing(['Leonard H. McCoy, M.D.', 'Christine Chapel'])
        ->and((new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap'))->getValue())->toMatchArray([
            'https://example.test/provider/leonard-mccoy/' => '301',
            'https://example.test/provider/christine-chapel/' => '302',
        ]);
});

it('imports an existing provider again under "Overwrite matching files"', function (): void {
    providerImportRun();

    $second = providerImportRun();

    expect($second['output'])->not->toContain('already exists')
        // The provider keeps its own Workday ids rather than finding them held by itself (#78)
        ->and(providerEntry('leonard-mccoy')->get('uams_workday_id'))->toBe(['workday_universal_id' => '111', 'workday_employee_id' => '222'])
        ->and(json_encode(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'), JSON_THROW_ON_ERROR))->not->toContain('Workday id')
        ->and($second['converted'])->toBe(['<p>Bio.</p>', '<p>Focus.</p>']);
});

it('reports a provider whose slug an entry made by hand holds, on every run, and changes neither entry (#1302)', function (string $slug, string $postId, string $title, bool $published, string $state): void {
    $data = providerStoredData(providerHandMade($slug, $published));
    $expected = [['site' => 'default', 'post_id' => $postId, 'title' => $title, 'detail' => "the slug '{$slug}' is also held by entry 6f1c2f7e-8a34-4b0e-9d2a-1234567890ab, which was not imported; {$state}"]];

    // A new entry, an overwrite and a skip each report the pair once
    foreach (['Overwrite matching files', 'Overwrite matching files', 'Skip matching files'] as $behavior) {
        ImportWarningManager::clearWarnings();
        $run = providerImportRun($behavior);
        $stored = EntryFacade::find('6f1c2f7e-8a34-4b0e-9d2a-1234567890ab');

        expect(array_values(ImportWarningManager::getWarnings('content', 'provider_slug_shared')))->toBe($expected)
            ->and($run['output'])->toContain("{$state}.")
            ->and(providerSlugCount($slug))->toBe(2)
            ->and($stored instanceof Entry ? providerStoredData($stored) : null)->toBe($data);
    }
})->with([
    'both published' => ['leonard-mccoy', '301', 'Leonard H. McCoy, M.D.', true, 'both are published, so their address opens only one of them'],
    'the other one unpublished' => ['leonard-mccoy', '301', 'Leonard H. McCoy, M.D.', false, 'they are not both published'],
    'an unpublished provider' => ['christine-chapel', '302', 'Christine Chapel', true, 'they are not both published'],
]);

it('fills in the entry a person made by hand for a provider, and keeps its values on every run (#1303)', function (string $field, mixed $value, bool $published): void {
    $entry = providerHandMade('dr-mccoy', $published);
    $title = ['id' => 'own', 'type' => 'faculty_role_title', 'enabled' => true, 'title' => ['value' => 'Dean']];
    $entry->merge([$field => $value, 'gender' => 'Other', 'bio_clinical' => 'Own.', 'job_title' => [$title]]);
    $entry->save();
    $stored = [];

    foreach ([1, 2] as $run) {
        ImportWarningManager::clearWarnings();
        $result = providerImportRun();
        $person = providerEntry('dr-mccoy');
        $titles = $person->get('job_title');
        $stored[] = $titles;

        expect($person->id())->toBe('6f1c2f7e-8a34-4b0e-9d2a-1234567890ab')
            ->and($person->published())->toBe($published)
            ->and($person->get('title'))->toBe('Made by hand')
            ->and($person->get('gender'))->toBe('Other')
            ->and($person->get('bio_clinical'))->toBe('Own.')
            ->and($person->get($field))->toBe($value)
            ->and($person->get('npi'))->toBe('1234567890')
            ->and($person->get('clinical_focus'))->toBe(providerBody())
            ->and($person->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 301, 'type' => 'post'])
            ->and($person->get('original_wordpress_url'))->toBe('https://example.test/provider/leonard-mccoy/')
            ->and(\is_array($titles) ? $titles[0] : null)->toBe($title)
            ->and(\is_array($titles) ? \count($titles) : 0)->toBeGreaterThan(1)
            ->and(providerSlugCount('leonard-mccoy'))->toBe(0)
            // Text the entry holds is not converted, so no link is held back for it
            ->and($result['converted'])->toBe($run === 1 ? ['<p>Focus.</p>'] : [])
            ->and($result['output'])->toContain("Filling in the entry 'dr-mccoy', which was made by hand for this provider.")
            ->and(ProviderRelationshipMapper::hostEntries('people', 'default', '301', 'example.test'))->toBe(['6f1c2f7e-8a34-4b0e-9d2a-1234567890ab'])
            ->and(ImportWarningManager::getWarnings('content', 'provider_person_not_matched'))->toBe([])
            ->and(ImportWarningManager::getWarnings('content', 'provider_slug_shared'))->toBe([])
            ->and(str_contains((string) json_encode(ImportWarningManager::getWarnings('content', 'provider_values_to_check')), 'made by hand and is not published'))->toBe(! $published);
    }

    // The second run adds no title
    expect($stored[1])->toBe($stored[0]);
})->with([
    'the same NPI' => ['npi', '1234567890', true],
    'the same address' => ['clinical_profile_url', 'http://example.test/provider/leonard-mccoy', true],
    'an entry that is not published' => ['npi', '1234567890', false],
]);

it('imports a nickname quoted in a middle name into the name, and keeps one an editor changed (#1390)', function (): void {
    $export = (string) file_get_contents(providerExport());
    $quoted = str_replace('<![CDATA[H.]]>', '<![CDATA[H. "Bones"]]>', $export, $count);
    $path = TemporaryFileRegistry::create('provider-import-nickname');
    file_put_contents($path, $quoted);

    expect($count)->toBe(1);

    providerImportRun(path: $path);
    $person = providerEntry('leonard-mccoy');

    expect(data_get($person->get('person_name'), 'nickname'))->toBe(['text' => 'Bones', 'phonetic_text' => ''])
        ->and(data_get($person->get('person_name'), 'no_nickname'))->toBeFalse()
        ->and(data_get($person->get('person_name'), 'display_format'))->toBe('full_first_middle_initial_nickname@ws')
        ->and($person->get('nickname'))->toBeNull()
        ->and($person->get('name_display_format'))->toBeNull()
        ->and(data_get($person->get('person_name'), 'middle_name.text'))->toBe('H');

    // An editor's nickname and display format stay when the import runs again
    $name = $person->get('person_name');
    \assert(\is_array($name));
    $person->merge(['person_name' => [...$name, 'nickname' => ['text' => 'Len', 'phonetic_text' => ''], 'display_format' => 'nickname_only@ws']]);
    $person->save();
    providerImportRun(path: $path);

    expect(data_get(providerEntry('leonard-mccoy')->get('person_name'), 'nickname'))->toBe(['text' => 'Len', 'phonetic_text' => ''])
        ->and(data_get(providerEntry('leonard-mccoy')->get('person_name'), 'display_format'))->toBe('nickname_only@ws');
});

it('keeps the pronunciation an editor gave a provider whose name has no nickname (#1424)', function (): void {
    providerImportRun();
    $person = providerEntry('leonard-mccoy');
    $name = $person->get('person_name');
    \assert(\is_array($name));
    $person->merge(['person_name' => [...$name, 'last_name' => ['text' => 'McCoy', 'phonetic_text' => 'muh-KOY'], 'display_format' => 'full_first_only@ws']]);
    $person->save();

    providerImportRun();

    expect(data_get(providerEntry('leonard-mccoy')->get('person_name'), 'last_name'))->toBe(['text' => 'McCoy', 'phonetic_text' => 'muh-KOY'])
        ->and(data_get(providerEntry('leonard-mccoy')->get('person_name'), 'display_format'))->toBe('full_first_only@ws');
});

it('gives the entry a person made by hand the quoted nickname, unless it holds one (#1390)', function (?array $held, string $nickname): void {
    $export = (string) file_get_contents(providerExport());
    $path = TemporaryFileRegistry::create('provider-import-nickname');
    file_put_contents($path, str_replace('<![CDATA[H.]]>', '<![CDATA[H. "Bones"]]>', $export));
    $entry = providerHandMade('dr-mccoy', true);
    $entry->merge(['npi' => '1234567890', 'nickname' => $held]);
    $entry->save();

    providerImportRun(path: $path);

    expect(data_get(providerEntry('dr-mccoy')->get('person_name'), 'nickname.text'))->toBe($nickname)
        ->and(providerEntry('dr-mccoy')->get('nickname'))->toBeNull();
})->with([
    'none' => [null, 'Bones'],
    'its own' => [['text' => 'Len', 'phonetic_text' => ''], 'Len'],
]);

it('fills in the worker fields an entry made by hand leaves empty, by the answers it gives, and keeps those (#1303)', function (bool $published, array $held, array $expected): void {
    $entry = providerHandMade('leonard-mccoy', $published);
    $entry->merge(['npi' => '1234567890', ...$held]);
    $entry->save();

    foreach ([1, 2] as $run) {
        providerImportRun();
        $person = providerEntry('leonard-mccoy');

        expect($person->id())->toBe('6f1c2f7e-8a34-4b0e-9d2a-1234567890ab')
            ->and(providerWorker('leonard-mccoy'))->toBe($expected, "run {$run}")
            ->and($person->get('clinical_role_query'))->toBe($held['clinical_role_query'] ?? true)
            ->and($person->get('direct_patient_care_query'))->toBeTrue();
    }
})->with([
    'no answer' => [true, [], [true, 'employee', 'regular']],
    'no answer, unpublished' => [false, [], [true, 'employee', 'regular']],
    'not a worker, unpublished' => [false, ['uams_worker_query' => false], [false, null, null]],
    'a contingent worker, unpublished' => [false, ['uams_worker_subtype' => 'contingent'], [true, 'contingent', null]],
    'not in a clinical role' => [true, ['clinical_role_query' => false], [true, 'employee', 'regular']],
]);

it('skips a provider whose entry a person made by hand, without changing or reporting it (#1303)', function (): void {
    $entry = providerHandMade('leonard-mccoy', true);
    $entry->set('npi', '1234567890');
    $entry->save();
    $before = providerStoredData($entry);

    $run = providerImportRun('Skip matching files');

    expect(providerStoredData(providerEntry('leonard-mccoy')))->toBe($before)
        ->and($run['output'])->toContain("Skipped entry 'leonard-mccoy' as it already exists.")
        ->and(ImportWarningManager::getWarnings('content', 'provider_slug_shared'))->toBe([]);
});

it('writes a second entry under "Create an additional file", or when the person made by hand has another NPI (#1303)', function (string $behavior, array $data, array $conflicts): void {
    $entry = providerHandMade('dr-mccoy', true);
    $entry->merge($data);
    $entry->save();
    $before = providerStoredData($entry);

    $output = providerImportRun($behavior)['output'];

    expect(providerStoredData(providerEntry('dr-mccoy')))->toBe($before)
        ->and(providerSlugCount('leonard-mccoy'))->toBe(1)
        ->and(array_column(ImportWarningManager::getWarnings('content', 'provider_person_not_matched'), 'detail'))->toBe($conflicts);

    foreach ($conflicts as $conflict) {
        \assert(\is_string($conflict));
        expect($output)->toContain("Provider 301 'Leonard H. McCoy, M.D.': {$conflict}.".PHP_EOL);
    }
})->with([
    'an additional file' => ['Create an additional file', ['npi' => '1234567890'], []],
    'another NPI' => [
        'Overwrite matching files',
        ['npi' => '1111111111', 'clinical_profile_url' => 'https://example.test/provider/leonard-mccoy/'],
        ["clinical_profile_url 'example.test/provider/leonard-mccoy' is held by entry 6f1c2f7e-8a34-4b0e-9d2a-1234567890ab, which has another npi"],
    ],
]);

it('reports no provider without such a pair, one that updates its own entry included (#1302)', function (): void {
    foreach (['Overwrite matching files', 'Overwrite matching files', 'Skip matching files'] as $behavior) {
        providerImportRun($behavior);
    }

    expect(ImportWarningManager::getWarnings('content', 'provider_slug_shared'))->toBe([]);
});

it('imports the request not to have a clinical profile, unchanged by a repeat run (#866)', function (): void {
    $export = static fn (string $disabled): string => providerTraineeTypeExport('christine-chapel', ['physician_resident' => '1', 'physician_profile_disable' => $disabled]);
    $stored = static fn (string $slug): mixed => providerEntry($slug)->get('clinical_profile_disable_query');

    providerImportRun(path: $export('1'));
    $first = $stored('christine-chapel');

    providerImportRun(path: $export('1'));
    $again = $stored('christine-chapel');

    providerImportRun(path: $export('0'));

    expect($first)->toBeTrue()
        ->and($again)->toBeTrue()
        ->and($stored('christine-chapel'))->toBeFalse()
        // McCoy was never saved with the field
        ->and($stored('leonard-mccoy'))->toBeFalse();
});

it('imports a treatment team member with the team member switches, and clears them when a rerun finds the switch off (#872)', function (): void {
    $handles = ['treatment_team_query', 'clinical_role_query', 'direct_patient_care_query', 'appointments_query', 'appointments_individual_query'];
    $switches = static fn (Entry $entry): array => array_combine($handles, array_map(static fn (string $handle): mixed => $entry->get($handle), $handles));

    // Chapel stores no appointments value; with the resident toggle off she can be a team member
    providerImportRun(path: providerTraineeTypeExport('christine-chapel', ['physician_resident' => '0', 'physician_treatment_team' => '1']));
    $member = $switches(providerEntry('christine-chapel'));

    // The same export again changes nothing
    providerImportRun(path: providerTraineeTypeExport('christine-chapel', ['physician_resident' => '0', 'physician_treatment_team' => '1']));
    $again = $switches(providerEntry('christine-chapel'));

    providerImportRun(path: providerTraineeTypeExport('christine-chapel', ['physician_resident' => '0', 'physician_treatment_team' => '0']));
    $off = $switches(providerEntry('christine-chapel'));

    expect($member)->toBe([
        'treatment_team_query' => true,
        'clinical_role_query' => true,
        'direct_patient_care_query' => true,
        'appointments_query' => true,
        'appointments_individual_query' => false,
    ])
        ->and($again)->toBe($member)
        ->and($off)->toBe([
            'treatment_team_query' => false,
            'clinical_role_query' => null,
            'direct_patient_care_query' => null,
            'appointments_query' => null,
            'appointments_individual_query' => null,
        ])
        ->and(providerEntry('leonard-mccoy')->get('treatment_team_query'))->toBeFalse();
});

it('imports an inactive provider as not a UAMS worker and with no profile page, with a Workday id or as a resident (#815)', function (): void {
    providerImportRun(path: providerInactiveExport());
    $mccoy = providerEntry('leonard-mccoy');
    $chapel = providerEntry('christine-chapel');

    // McCoy carries Workday ids and Chapel is a resident: each rule would otherwise make them workers
    expect($mccoy->get('uams_workday_id'))->toBe(['workday_universal_id' => '111', 'workday_employee_id' => '222'])
        ->and($chapel->get('resident_query'))->toBeTrue()
        ->and($mccoy->get('uams_worker_query'))->toBeFalse()
        ->and($mccoy->get('profile_page_query'))->toBeFalse()
        ->and($mccoy->get('visibility_level'))->toBe('listed')
        ->and($chapel->get('uams_worker_query'))->toBeFalse()
        ->and($chapel->get('profile_page_query'))->toBeFalse()
        ->and($chapel->get('visibility_level'))->toBe('listed')
        ->and($mccoy->published())->toBeFalse();
});

it('keeps an active provider a UAMS worker, and sets both switches off when a rerun finds it inactive, keeping its Workday values (#815)', function (): void {
    providerImportRun();
    $active = providerEntry('leonard-mccoy');
    $worker = static fn (Entry $entry): array => [
        'uams_worker_subtype' => $entry->get('uams_worker_subtype'),
        'uams_employee_subtype' => $entry->get('uams_employee_subtype'),
        'uams_workday_id' => $entry->get('uams_workday_id'),
    ];
    $activeWorker = $worker($active);

    // A published provider with a Workday id is a worker, and its profile page switch is left to the blueprint
    expect($active->get('uams_worker_query'))->toBeTrue()
        ->and($active->get('profile_page_query'))->toBeNull()
        ->and($active->has('visibility_level'))->toBeFalse()
        ->and($activeWorker['uams_workday_id'])->toBe(['workday_universal_id' => '111', 'workday_employee_id' => '222'])
        ->and($activeWorker['uams_worker_subtype'])->toBe('employee')
        ->and($activeWorker['uams_employee_subtype'])->toBe('regular');

    providerImportRun(path: providerInactiveExport());
    $inactive = providerEntry('leonard-mccoy');

    expect($inactive->get('uams_worker_query'))->toBeFalse()
        ->and($inactive->get('profile_page_query'))->toBeFalse()
        ->and($inactive->get('visibility_level'))->toBe('listed')
        ->and($worker($inactive))->toBe($activeWorker);
});

it('imports a published provider as a regular UAMS employee, whatever Workday ids WordPress has (#1300)', function (string $kind): void {
    $path = providerWithoutEmployeeId($kind);
    providerImportRun(path: $path);

    expect(providerWorker('leonard-mccoy'))->toBe([true, 'employee', 'regular'])
        // The draft is a resident, so a worker as before, and nothing more
        ->and(providerWorker('christine-chapel'))->toBe([true, null, null]);

    // A second import changes nothing
    providerImportRun(path: $path);

    expect(providerWorker('leonard-mccoy'))->toBe([true, 'employee', 'regular'])
        ->and(providerWorker('christine-chapel'))->toBe([true, null, null]);
})->with(['a universal id alone' => '', 'a contingent worker id' => 'contingent_worker', 'a student id' => 'student']);

it('imports a published provider in a clinical role giving direct patient care, whatever its other settings, and no other provider (#1309)', function (string $appointments, array $trainee): void {
    $export = file_get_contents(providerTraineeTypeExport('leonard-mccoy', $trainee));
    \assert(\is_string($export));
    $setting = '<wp:meta_key>physician_eligible_appointments</wp:meta_key><wp:meta_value><![CDATA[';
    $export = str_replace($setting.'1', $setting.$appointments, $export, $count);
    expect($count)->toBe(1);
    $path = TemporaryFileRegistry::create('provider-import-clinical-role');
    file_put_contents($path, $export);

    $handles = ['clinical_role_query', 'direct_patient_care_query', 'appointments_query', 'appointments_individual_query', 'treatment_team_query'];
    $values = static function (string $slug) use ($handles): array {
        $entry = providerEntry($slug);

        return array_map(static fn (string $handle): mixed => $entry->get($handle), $handles);
    };
    $expected = match ($appointments) {
        '1' => [true, true, true, true, false],
        '0' => [true, true, false, null, false],
        default => [true, true, null, null, false],
    };

    providerImportRun(path: $path);
    expect($values('leonard-mccoy'))->toBe($expected)
        // The draft takes no appointments and is on no team
        ->and($values('christine-chapel'))->toBe([null, null, null, null, false]);

    // An entry from an earlier import has neither value
    $entry = providerEntry('leonard-mccoy');
    $entry->remove('clinical_role_query');
    $entry->remove('direct_patient_care_query');
    $entry->save();

    providerImportRun(path: $path);
    expect($values('leonard-mccoy'))->toBe($expected);

    // A third import changes nothing
    providerImportRun(path: $path);
    expect($values('leonard-mccoy'))->toBe($expected);
})->with([
    'takes appointments' => ['1', ['physician_trainee_type' => 'none']],
    'takes none' => ['0', ['physician_trainee_type' => 'none']],
    'no answer about appointments' => ['', ['physician_trainee_type' => 'none']],
    'a resident' => ['0', ['physician_trainee_type' => 'resident']],
]);

it('keeps the worker values a published entry stores, and fills in the ones it lacks (#1300)', function (?bool $worker, ?string $subtype, ?string $employee, array $expected): void {
    providerImportRun();
    providerStoreWorker($worker, $subtype, $employee, true);
    providerImportRun();

    expect(providerWorker('leonard-mccoy'))->toBe($expected);
})->with([
    'another employee subtype' => [true, 'employee', 'temporary', [true, 'employee', 'temporary']],
    'a contingent worker' => [true, 'contingent_worker', null, [true, 'contingent_worker', null]],
    'no longer a worker' => [false, null, null, [false, null, null]],
    'no longer a worker, once an employee' => [false, 'employee', null, [false, 'employee', null]],
    'none, as an earlier import left it' => [null, null, null, [true, 'employee', 'regular']],
    'no employee subtype, as an earlier import left it' => [true, 'employee', null, [true, 'employee', 'regular']],
]);

it('makes a provider published again a regular employee, keeping another employee subtype (#1300)', function (?string $stored, string $expected): void {
    providerImportRun();
    providerStoreWorker(false, 'contingent_worker', $stored, false);
    providerImportRun();

    expect(providerWorker('leonard-mccoy'))->toBe([true, 'employee', $expected]);
})->with(['none' => [null, 'regular'], 'temporary' => ['temporary', 'temporary']]);

it('keeps a stored level that hides an inactive provider further, and writes listed over a less hidden one (#1158)', function (mixed $stored, string $expected): void {
    providerImportRun(path: providerInactiveExport());

    // An editor sets the level on the imported entry
    $entry = providerEntry('leonard-mccoy');
    $stored === null ? $entry->remove('visibility_level') : $entry->set('visibility_level', $stored);
    $entry->save();

    providerImportRun(path: providerInactiveExport());
    $rerun = providerEntry('leonard-mccoy');

    expect($rerun->get('visibility_level'))->toBe($expected)
        ->and($rerun->get('profile_page_query'))->toBeFalse();
})->with([
    'references' => ['references', 'references'],
    'withheld' => ['withheld', 'withheld'],
    'full' => ['full', 'listed'],
    'listed' => ['listed', 'listed'],
    'none' => [null, 'listed'],
    'not a level' => ['hidden', 'listed'],
    // A loose comparison would read `true` as equal to every level
    'not a string' => [true, 'listed'],
]);

it('keeps the level an editor stored on an active provider when the import runs again (#1173, #1199)', function (mixed $stored, mixed $expected): void {
    providerImportRun();

    // An editor sets the level on the imported entry
    $entry = providerEntry('leonard-mccoy');
    $stored === null ? $entry->remove('visibility_level') : $entry->set('visibility_level', $stored);
    $entry->save();

    providerImportRun();
    $rerun = providerEntry('leonard-mccoy');

    expect($rerun->get('visibility_level'))->toBe($expected)
        ->and($rerun->get('uams_worker_query'))->toBeTrue()
        ->and($rerun->get('profile_page_query'))->toBeNull()
        // A provider active in both runs gets no note, whatever its level
        ->and(json_encode(ImportWarningManager::getWarnings('content', 'provider_values_to_check'), JSON_THROW_ON_ERROR))->not->toContain('visibility_level');
})->with([
    'withheld' => ['withheld', 'withheld'],
    'references' => ['references', 'references'],
    'listed' => ['listed', 'listed'],
    'full' => ['full', 'full'],
    'none' => [null, null],
    'not a level' => ['hidden', 'hidden'],
    'not a string' => [true, true],
]);

it('gives an additional file of an active provider the level the stored entry holds, and nothing that is not a level (#1199)', function (mixed $stored, ?string $expected): void {
    providerImportRun();
    $original = providerEntry('leonard-mccoy');
    $original->set('visibility_level', $stored);
    $original->save();

    providerImportRun('Create an additional file');

    // Every entry of the same provider but the original
    $levels = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->id() !== $original->id() && $entry->get('original_wordpress_url') === $original->get('original_wordpress_url')) {
            $levels[] = $entry->get('visibility_level');
        }
    }

    expect($levels)->toBe([$expected]);
})->with([
    'withheld' => ['withheld', 'withheld'],
    'references' => ['references', 'references'],
    'listed' => ['listed', 'listed'],
    'full' => ['full', 'full'],
    'not a level' => ['hidden', null],
    // A loose comparison would read `true` as equal to every level
    'not a string' => [true, null],
]);

it('keeps the editors-only switch, page password and unpublish date an editor stored when the import runs again (#1173)', function (): void {
    providerImportRun();

    // An editor hides the provider on the imported entry
    $entry = providerEntry('leonard-mccoy');
    $entry->set('editors_only', true);
    $entry->set('password_protected', true);
    $entry->set('visibility_password', 'hash');
    $entry->set('is_password_hashed', true);
    $entry->set('unpublish_at', '2027-01-01 09:00');
    $entry->save();

    providerImportRun();
    $rerun = providerEntry('leonard-mccoy');

    expect($rerun->get('editors_only'))->toBeTrue()
        ->and($rerun->get('password_protected'))->toBeTrue()
        ->and($rerun->get('visibility_password'))->toBe('hash')
        ->and($rerun->get('is_password_hashed'))->toBeTrue()
        ->and($rerun->get('unpublish_at'))->toBe('2027-01-01 09:00');
});

it('reports a stored publish date the rerun drops after an overwrite, and nothing under "Create an additional file" (#1173)', function (string $behavior, array $expected): void {
    providerImportRun();

    // An editor schedules the imported provider
    $entry = providerEntry('leonard-mccoy');
    $entry->set('publish_at', '2030-01-02 03:04');
    $entry->save();
    ImportWarningManager::clearWarnings();

    providerImportRun($behavior);
    $warnings = ImportWarningManager::getWarnings('content', 'editor_protections_to_check');

    expect(\array_map(static fn (mixed $warning): array => \is_array($warning) ? [$warning['slug'] ?? null, $warning['post_id'] ?? null, $warning['notes'] ?? null] : [], \array_values($warnings)))->toBe($expected);
})->with([
    'overwrite' => ['Overwrite matching files', [['leonard-mccoy', '301', ["publish_at: dropped the stored date 2030-01-02 03:04, because WordPress no longer schedules it; set it again if it was an editor's"]]]],
    'additional file' => ['Create an additional file', []],
]);

it('keeps listed on a provider active again after an import as inactive, and reports it to check (#1173)', function (): void {
    providerImportRun(path: providerInactiveExport());
    providerImportRun();
    $rerun = providerEntry('leonard-mccoy');

    expect($rerun->get('visibility_level'))->toBe('listed')
        ->and($rerun->get('uams_worker_query'))->toBeTrue()
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toContain(
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => "visibility_level: active again after an import as inactive; kept at 'listed', so the provider has no profile page until an editor sets the level"]
        );
});

it("registers each provider's URL and page link, and prints each provider it processes", function (): void {
    $run = providerImportRun();

    expect((new ReflectionProperty(LinkProcessor::class, 'urlToPostIdMap'))->getValue())->toMatchArray([
        'https://example.test/provider/leonard-mccoy/' => '301',
        'https://example.test/provider/christine-chapel/' => '302',
    ])
        ->and(ProcessingContext::getWordPressPageLink())->toBe('https://example.test/provider/christine-chapel/')
        ->and($run['output'])->toContain("Processing provider 'leonard-mccoy")
        ->and($run['output'])->toContain("Processing provider 'christine-chapel");
});

it('reports a portrait whose import returns an empty path', function (): void {
    providerImportRun(assetImporter: new ProviderEmptyPathImporter(['https://example.test/wp-content/uploads/headshot-8001.jpg']));
    $mccoy = providerEntry('leonard-mccoy');

    expect($mccoy->get('portrait'))->toBeNull()
        ->and($mccoy->get('portrait_wide'))->toBe('https://example.test/wp-content/uploads/wide-8002.jpg')
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toContain(
            ['site' => 'default', 'post_id' => '301', 'title' => 'Leonard H. McCoy, M.D.', 'detail' => 'portrait: attachment 8001 was not imported'],
        );
});

it('answers the credentials question yes for a provider with credentials, and leaves one with none unanswered (#1165)', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy');
    $chapel = providerEntry('christine-chapel');

    // Chapel's only degree matches no credentials term
    expect($mccoy->get('credentials'))->toBe(['md', 'phd_nonclinical'])
        ->and($mccoy->get('credentials_query'))->toBeTrue()
        ->and($chapel->get('credentials'))->toBeNull()
        ->and($chapel->get('credentials_query'))->toBeNull();
});

it("keeps an editor's answer of no on a rerun that finds no credentials, and drops a yes (#1165)", function (bool $stored, ?bool $expected): void {
    providerImportRun();

    // An editor answers the question on the provider WordPress gives no credentials
    $entry = providerEntry('christine-chapel');
    $entry->set('credentials_query', $stored);
    $entry->save();

    providerImportRun();
    $rerun = providerEntry('christine-chapel');

    expect($rerun->get('credentials_query'))->toBe($expected)
        ->and($rerun->get('credentials'))->toBeNull()
        ->and(providerEntry('leonard-mccoy')->get('credentials_query'))->toBeTrue();
})->with([
    'no' => [false, false],
    // A yes needs a credential, and the rerun brings none
    'yes' => [true, null],
]);

it('sets an internship to the non-medical set only for a provider with an LCSW and no M.D. or D.O.', function (bool $lcsw, string $set): void {
    providerSeedTerm('credentials', 'do', 'D.O.');

    if ($lcsw) {
        providerSeedTerm('credentials', 'lcsw', 'LCSW');
    }

    providerImportRun(path: providerEdgeExport());

    expect(providerEntry('benjamin-sisko')->get('credentials'))->toBe(['do'])
        ->and(array_column((array) providerEntry('benjamin-sisko')->get('training'), 'type'))->toBe(['medical_internship'])
        ->and(providerEntry('no-title')->get('credentials'))->toBe($lcsw ? ['phd_clinical', 'lcsw'] : ['phd_clinical'])
        ->and(array_column((array) providerEntry('no-title')->get('training'), 'type'))->toBe([$set]);
})->with([
    'with the LCSW term' => [true, 'internship'],
    'without it' => [false, 'medical_internship'],
]);

it("titles an untitled provider's page, and records when WordPress last modified it", function (): void {
    $run = providerImportRun(path: providerEdgeExport());
    $titles = array_map(static fn (mixed $page): mixed => \is_array($page) ? $page['title'] ?? null : null, $run['pageData']);

    expect($titles)->toMatchArray([311 => 'Benjamin Sisko, D.O.', 312 => 'Untitled Provider'])
        ->and(providerEntry('benjamin-sisko')->get('updated_at'))->toBe(WordPressTime::fromLocal('2025-06-07 08:09:10')->getTimestamp());
});

it('imports each portrait it can read, whatever the image before it', function (): void {
    providerImportRun(path: providerEdgeExport());

    expect(providerEntry('benjamin-sisko')->get('portrait'))->toBe('https://example.test/wp-content/uploads/headshot-8001.jpg')
        ->and(providerEntry('no-title')->get('portrait'))->toBeNull()
        ->and(providerEntry('no-title')->get('portrait_wide'))->toBe('https://example.test/wp-content/uploads/wide-8002.jpg')
        ->and(providerEntry('kira-nerys')->get('portrait'))->toBeNull()
        ->and(providerEntry('kira-nerys')->get('portrait_wide'))->toBe('https://example.test/wp-content/uploads/wide-8002.jpg');
});

it('reports the award, publication and contact values it left out, and the values to check, in the summary and the output', function (): void {
    $run = providerImportRun(path: providerEdgeExport());
    $sisko = ['site' => 'default', 'post_id' => '311', 'title' => 'Benjamin Sisko, D.O.'];

    expect(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toContain(
        [...$sisko, 'detail' => 'physician_awards: row 0 has no title'],
        [...$sisko, 'detail' => 'physician_select_publications: 1 selected publication, shown only with a PubMed author name'],
        [...$sisko, 'detail' => "physician_contact_information: '555' has the type 'pager', which has no field"],
    )
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_to_check'))->toContain(
            [...$sisko, 'detail' => 'clinical focus is 345 characters, over the 344-character limit'],
        )
        ->and($run['output'])->toContain("Provider 311 'Benjamin Sisko, D.O.': physician_select_publications: 1 selected publication, shown only with a PubMed author name; not imported.")
        ->and($run['output'])->toContain("Provider 311 'Benjamin Sisko, D.O.': clinical focus is 345 characters, over the 344-character limit.");
});

it('reports a repeater count that is not digits, naming the provider, the key and the value (#780)', function (): void {
    providerImportRun(path: providerEdgeExport());
    $kira = ['site' => 'default', 'post_id' => '313', 'title' => 'Kira Nerys'];

    expect(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toContain(
        [...$kira, 'detail' => "physician_awards: row count '-1' is not digits"],
        [...$kira, 'detail' => "physician_education: row count 'two' is not digits"],
        [...$kira, 'detail' => "physician_academic_appointment: row count '1x' is not digits"],
    );
});

it('carries no ShowPeople shortcodes, categories or tags', function (): void {
    $creator = new ProviderEntryCreator;

    expect($creator->hasShowPeople())->toBeFalse()
        ->and($creator->getPostCategories())->toBe([])
        ->and($creator->getPostTags())->toBe([]);
});

it('matches the migration API fixture degree, service line, category and department, and reports those the host lacks', function (): void {
    // The host holds the first fixture term of each, and none of the second
    $taxonomy = TaxonomyFacade::make('google_business_profile_categories');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('Could not make the google_business_profile_categories taxonomy.');
    }

    $taxonomy->sites(['default']);
    $taxonomy->save();

    foreach (['credentials' => ['example-degree-1', 'Example Degree 1'], 'google_business_profile_categories' => ['example-gmb-cat-provider-1', 'Example Gmb Cat Provider 1']] as $handle => [$slug, $title]) {
        $term = TermFacade::make();

        if (! $term instanceof Term) {
            throw new RuntimeException('Could not make a term.');
        }

        $term->taxonomy($handle);
        $term->slug($slug);
        $term->set('title', $title);
        $term->save();
    }

    foreach ([
        ['org-fixture-line', 'example-service-line-1', 'Example Service Line 1', 'service_line'],
        ['org-fixture-department', 'example-academic-department-1', 'Example Academic Department 1', 'department_academic'],
    ] as [$id, $slug, $title, $role]) {
        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Could not make an entry.');
        }

        $entry->collection('organizations');
        $entry->locale('default');
        $entry->id($id);
        $entry->slug($slug);
        $entry->data(['title' => $title, 'organization_role' => $role]);
        $entry->save();
    }

    // Two providers, each naming the fixture terms with its own index by term id
    $providers = [];

    foreach ([1 => 'fixture-provider-one', 2 => 'fixture-provider-two'] as $n => $slug) {
        $providers[] = MigrationApiFixtures::record('posts/provider', [
            'slug' => $slug,
            'title' => "Fixture Provider {$n}",
            'terms' => [],
            'meta' => [
                'physician_degree' => [serialize([(string) (1000 + $n)])],
                'physician_service_line' => [(string) (1000 + $n)],
                'physician_gmb_cat' => [serialize([(string) (1000 + $n)])],
                'physician_academic_appointment' => ['1'],
                'physician_academic_appointment_0_academic_title_tax' => ['1001'],
                'physician_academic_appointment_0_department' => [(string) (1000 + $n)],
            ],
        ], $n - 1);
    }

    $terms = ['academic_title' => [MigrationApiFixtures::record('terms/academic_title', ['name' => 'Professor', 'slug' => 'professor'], 0)]];

    foreach (['degree', 'service_line', 'gmb_cat_provider', 'academic_department'] as $wordpress) {
        $terms[$wordpress] = [MigrationApiFixtures::record("terms/{$wordpress}", [], 0), MigrationApiFixtures::record("terms/{$wordpress}", [], 1)];
    }

    providerImportRun(path: MigrationApiFixtures::wxr(['provider' => $providers], $terms));
    $one = providerEntry('fixture-provider-one');
    $two = providerEntry('fixture-provider-two');
    $details = array_column(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'), 'detail');

    expect($one->get('credentials'))->toBe(['example-degree-1'])
        ->and($one->get('service_line'))->toBe('org-fixture-line')
        ->and($one->get('google_business_profile_clinical_category'))->toBe(['example-gmb-cat-provider-1'])
        ->and(array_column((array) $one->get('job_title'), 'department'))->toBe(['org-fixture-department'])
        ->and($two->get('credentials'))->toBeNull()
        ->and($two->get('service_line'))->toBeNull()
        ->and($two->get('google_business_profile_clinical_category'))->toBeNull()
        ->and(array_column((array) $two->get('job_title'), 'department'))->toBe([])
        ->and($details)->toBe([
            "degree 'example-degree-2' (Example Degree 2) has no matching term in credentials",
            "service_line 'example-service-line-2' (Example Service Line 2) has no service-line organization",
            "gmb_cat_provider 'example-gmb-cat-provider-2' (Example Gmb Cat Provider 2) has no matching term in google_business_profile_categories; seed it with people in its collections",
            "physician_academic_appointment: department 'example-academic-department-2' (Example Academic Department 2) has no academic-unit organizations entry",
        ]);

    // Nothing was created: the host holds only what was seeded
    expect(TermFacade::whereTaxonomy('credentials')->count())->toBe(3)
        ->and(TermFacade::whereTaxonomy('google_business_profile_categories')->count())->toBe(1)
        ->and(EntryFacade::whereCollection('organizations')->count())->toBe(4);
});

it('matches the migration API fixture taxonomy terms of #36 to #46, and reports those the host lacks', function (): void {
    // The host holds the first fixture term of each taxonomy, and none of the second. Each
    // carries values an editor curates, which the import must leave as they are (#856): the
    // board is a focused practice designation with no board flag or specialty type
    $curated = ['official_website' => 'https://example.test/curated', 'alternate_name' => 'Curated Name'];

    foreach ([
        'affiliations_hospital' => ['example-affiliation-1', 'Example Affiliation 1', $curated],
        'membership_organizations' => ['example-association-1', 'Example Association 1', $curated],
        'education_organizations' => ['example-school-1', 'Example School 1', $curated],
        'residency_years' => ['example-residency-year-1', 'Example Residency Year 1', []],
        'certifications' => ['example-board-1', 'Example Board 1', ['credential_kind' => 'focused_practice_designation']],
        'certification_organizations' => ['example-certifying-body-1', 'Example Certifying Body 1', []],
    ] as $handle => [$slug, $title, $values]) {
        $taxonomy = TaxonomyFacade::find($handle) ?? TaxonomyFacade::make($handle);

        if (! $taxonomy instanceof Taxonomy) {
            throw new RuntimeException("Could not make the {$handle} taxonomy.");
        }

        $taxonomy->sites(['default']);
        $taxonomy->save();

        $term = TermFacade::make();

        if (! $term instanceof Term) {
            throw new RuntimeException('Could not make a term.');
        }

        $term->taxonomy($handle);
        $term->slug($slug);
        $term->set('title', $title);

        foreach ($values as $field => $value) {
            $term->set($field, $value);
        }

        $term->save();
    }

    foreach ([
        ['patient_types', 'pt-fixture', 'example-patient-type-1', 'Example Patient Type 1', []],
        ['clinical_specializations', 'cs-fixture', 'example-clinical-title-1', 'Example Clinical Title 1', ['code' => 'example clinical_specialization_code 1', 'description' => 'Curated description']],
        ['recognition_lists', 'list-fixture', 'example-recognition-1', 'Example Recognition 1', []],
    ] as [$handle, $id, $slug, $title, $values]) {
        $entry = EntryFacade::make();

        if (! $entry instanceof Entry) {
            throw new RuntimeException('Could not make an entry.');
        }

        $entry->collection($handle);
        $entry->locale('default');
        $entry->id($id);
        $entry->slug($slug);
        $entry->data(['title' => $title, ...$values]);
        $entry->save();
    }

    /**
     * What each matched term and entry holds, read from the store.
     *
     * @return array<string, array<mixed>|null>
     */
    $matched = static function (): array {
        $values = [];

        foreach (['affiliations_hospital::example-affiliation-1', 'membership_organizations::example-association-1', 'education_organizations::example-school-1', 'residency_years::example-residency-year-1', 'certifications::example-board-1', 'certification_organizations::example-certifying-body-1'] as $id) {
            $term = TermFacade::find($id);
            $data = $term instanceof LocalizedTerm ? $term->data() : null;
            $values[$id] = $data instanceof Collection ? $data->all() : null;
        }

        foreach (['pt-fixture', 'cs-fixture', 'list-fixture'] as $id) {
            $entry = EntryFacade::find($id);
            $data = $entry instanceof Entry ? $entry->data() : null;
            $values[$id] = $data instanceof Collection ? $data->all() : null;
        }

        return $values;
    };
    $before = $matched();

    // Two residents, each naming the fixture terms with its own index by term id
    $providers = [];

    foreach ([1 => 'fixture-provider-one', 2 => 'fixture-provider-two'] as $n => $slug) {
        $id = (string) (1000 + $n);
        $providers[] = MigrationApiFixtures::record('posts/provider', [
            'slug' => $slug,
            'title' => "Fixture Provider {$n}",
            'terms' => [],
            'meta' => [
                'physician_patient_types' => [serialize([$id])],
                'physician_title' => [$id],
                'physician_affiliation' => [serialize([$id])],
                'physician_associations' => [serialize([$id])],
                'physician_boards' => [serialize([$id])],
                'physician_recognitions' => [serialize([$id])],
                'physician_education' => ['1'],
                'physician_education_0_education_type' => ['1480'],
                'physician_education_0_school' => [$id],
                'physician_education_0_description' => [''],
                'physician_resident' => ['1'],
                'physician_resident_profile_group_physician_resident_academic_chief' => ['0'],
                'physician_resident_profile_group_physician_resident_academic_year' => [$id],
            ],
        ], $n - 1);
    }

    $terms = ['educationtype' => [MigrationApiFixtures::record('terms/educationtype', ['id' => 1480, 'slug' => 'medical-school', 'name' => 'Medical School'], 0)]];

    foreach (['patient_type', 'clinical_title', 'affiliation', 'association', 'school', 'residency_year', 'board', 'recognition', 'certifying_body'] as $wordpress) {
        $terms[$wordpress] = [MigrationApiFixtures::record("terms/{$wordpress}", [], 0), MigrationApiFixtures::record("terms/{$wordpress}", [], 1)];
    }

    $run = providerImportRun(path: MigrationApiFixtures::wxr(['provider' => $providers], $terms));
    $one = providerEntry('fixture-provider-one');
    $two = providerEntry('fixture-provider-two');
    $details = array_column(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'), 'detail');

    expect($one->get('patient_types'))->toBe(['pt-fixture'])
        ->and($one->get('clinical_specializations'))->toBe(['cs-fixture'])
        ->and($one->get('clinical_hospital_affiliation'))->toBe(['example-affiliation-1'])
        ->and($one->get('member_of'))->toBe([['id' => '602c6456', 'organization' => 'example-association-1', 'membership_level' => 'member']])
        ->and(array_column((array) $one->get('education'), 'organization'))->toBe(['example-school-1'])
        ->and($one->get('resident_academic_year'))->toBe('example-residency-year-1')
        ->and(array_column((array) $one->get('certifications'), 'activity'))->toBe(['example-board-1'])
        ->and($one->get('recognition_lists'))->toBe(['list-fixture'])
        ->and($two->get('patient_types'))->toBeNull()
        ->and($two->get('clinical_specializations'))->toBeNull()
        ->and($two->get('clinical_hospital_affiliation'))->toBeNull()
        ->and($two->get('member_of'))->toBeNull()
        ->and($two->get('resident_academic_year'))->toBeNull()
        ->and($two->get('certifications'))->toBeNull()
        ->and($two->get('recognition_lists'))->toBeNull()
        ->and($details)->toBe([
            "physician_patient_types: patient type 'example-patient-type-2' (Example Patient Type 2) has no patient_types entry",
            "physician_title: clinical title 'example-clinical-title-2' (Example Clinical Title 2) has the taxonomy code example clinical_specialization_code 2, which no clinical_specializations entry carries",
            "association 'example-association-2' (Example Association 2) has no matching term in membership_organizations",
            "affiliation 'example-affiliation-2' (Example Affiliation 2) has no matching term in affiliations_hospital",
            "physician_education: school 'example-school-2' (Example School 2) has no education_organizations term",
            "physician_resident_academic_year: 'example-residency-year-2' (Example Residency Year 2) has no residency_years term",
            "board 'example-board-2' (Example Board 2) has no matching term in certifications",
            "recognition 'example-recognition-2' (Example Recognition 2) has no matching term in recognition_lists",
        ])
        // The certifying bodies no provider field takes are reported once for the export (#42)
        ->and(ImportWarningManager::getWarnings('content', 'certifying_bodies_not_matched'))->toBe([
            ['site' => 'default', 'detail' => "certifying_body 'example-certifying-body-2' (Example Certifying Body 2) has no matching term in certification_organizations"],
        ])
        ->and($run['output'])->toContain("Certifying body certifying_body 'example-certifying-body-2' (Example Certifying Body 2) has no matching term in certification_organizations; seed it to match.");

    // Another run gives the same row, replaces the list of slugs an earlier importer stored, and
    // keeps the level an editor chose (#1331)
    $path = MigrationApiFixtures::wxr(['provider' => $providers], $terms);
    $row = $one->get('member_of');
    $edited = [['id' => 'own', 'organization' => 'example-association-1', 'membership_level' => 'fellow']];

    foreach ([[$row, $row], [['example-association-1'], $row], [$edited, $edited]] as [$stored, $expected]) {
        $person = providerEntry('fixture-provider-one');
        $person->set('member_of', $stored);
        $person->save();
        providerImportRun(path: $path);

        expect(providerEntry('fixture-provider-one')->get('member_of'))->toBe($expected);
    }

    // Terms only attached to the post give the same values, and one the host lacks is reported.
    // A field WordPress reads from postmeta only is not filled from them (#1333)
    $fields = ['clinical_specializations', 'member_of', 'recognition_lists', 'certifications', 'clinical_hospital_affiliation'];
    $values = static fn (): array => array_map(static function (string $field): mixed {
        $value = providerEntry('fixture-provider-one')->get($field);

        return $field === 'certifications' && \is_array($value) ? array_map(static fn (mixed $row): mixed => \is_array($row) ? [$row['type'] ?? null, $row['activity'] ?? null] : $row, $value) : $value;
    }, array_combine($fields, $fields));
    $stored = $values();
    $attachedKeys = ['physician_title' => 'clinical_title', 'physician_associations' => 'association', 'physician_boards' => 'board', 'physician_recognitions' => 'recognition', 'physician_affiliation' => 'affiliation'];

    foreach ($providers as $n => $provider) {
        $meta = $provider['meta'] ?? null;
        $providers[$n]['meta'] = array_diff_key(\is_array($meta) ? $meta : [], $attachedKeys);
        $providers[$n]['terms'] = array_map(static function (string $taxonomy) use ($n): array {
            $term = MigrationApiFixtures::record("terms/{$taxonomy}", [], $n);

            return [['term_id' => $term['id'], ...array_intersect_key($term, array_flip(['name', 'slug', 'parent', 'description']))]];
        }, array_combine($attachedKeys, $attachedKeys));
    }

    // One attached term the export does not define
    $providers[1]['terms']['board'][] = ['term_id' => 999, 'name' => 'Fixture Gone', 'slug' => 'fixture-gone', 'parent' => 0, 'description' => ''];

    ImportWarningManager::clearWarnings();
    providerImportRun(path: MigrationApiFixtures::wxr(['provider' => $providers], $terms));

    expect($stored['certifications'])->toBe([['other_certification', 'example-board-1']])
        ->and($values())->toBe([...$stored, 'clinical_hospital_affiliation' => null])
        ->and(json_encode(ImportWarningManager::getWarnings('content', 'provider_values_not_imported')))
        ->toContain("physician_boards: attached term 'fixture-gone' (Fixture Gone) is not in the export", "association 'example-association-2'", "board 'example-board-2'", "recognition 'example-recognition-2'")
        ->not->toContain("affiliation 'example-affiliation-2'");

    // Nothing was created: the host holds only what was seeded
    expect(TermFacade::whereTaxonomy('affiliations_hospital')->count())->toBe(2)
        ->and(TermFacade::whereTaxonomy('membership_organizations')->count())->toBe(1)
        ->and(TermFacade::whereTaxonomy('education_organizations')->count())->toBe(2)
        ->and(TermFacade::whereTaxonomy('residency_years')->count())->toBe(2)
        ->and(TermFacade::whereTaxonomy('certifications')->count())->toBe(2)
        ->and(TermFacade::whereTaxonomy('certification_organizations')->count())->toBe(1)
        ->and(EntryFacade::whereCollection('patient_types')->count())->toBe(2)
        ->and(EntryFacade::whereCollection('clinical_specializations')->count())->toBe(2)
        ->and(EntryFacade::whereCollection('recognition_lists')->count())->toBe(2);

    // Each matched term and entry holds exactly what was seeded, curated values included:
    // nothing was written onto it, so the board gained no flag or specialty type (#856)
    $after = $matched();

    expect($before['affiliations_hospital::example-affiliation-1'] ?? [])->toHaveKey('official_website', 'https://example.test/curated')
        ->and($before['certifications::example-board-1'] ?? [])->toHaveKey('credential_kind', 'focused_practice_designation')
        ->and($before['cs-fixture'] ?? [])->toHaveKey('description', 'Curated description')
        ->and(array_filter($before, static fn (mixed $values): bool => $values === null))->toBe([])
        ->and($after)->toBe($before)
        ->and($after['certifications::example-board-1'] ?? [])->not->toHaveKeys(['board_certification_query', 'specialty_subspecialty_type']);
});

it('imports the migration API fixture providers as captured, reporting each value a field refuses', function (): void {
    $run = providerImportRun(path: MigrationApiFixtures::wxr(['provider' => [MigrationApiFixtures::record('posts/provider', [], 0), MigrationApiFixtures::record('posts/provider', [], 1)]]));

    $reported = static fn (string $postId): array => array_column(array_filter(
        ImportWarningManager::getWarnings('content', 'provider_values_not_imported'),
        static fn (mixed $warning): bool => is_array($warning) && ($warning['post_id'] ?? null) === $postId
    ), 'detail');

    // Both records import, keeping the values their fields accept
    expect(array_keys($run['pageData']))->toBe([1001, 1002])
        ->and(providerEntry('example-provider-1')->get('title'))->toBe('Example Provider 1')
        ->and(providerEntry('example-provider-1')->get('bio_research'))->not->toBeNull()
        ->and(providerEntry('example-provider-2')->get('wordpress_post_id'))->toBeNull()
        ->and(providerEntry('example-provider-2')->get('wordpress_author_login'))->toBe('example-author-2')
        ->and(providerEntry('example-provider-2')->get('wordpress_source'))->toBe(['site' => 'example.test', 'id' => 1002, 'type' => 'post'])
        // The award row is reached (#776); its placeholder year is not a date, so it imports undated
        ->and(array_column(ImportWarningManager::getWarnings('content', 'provider_values_to_check'), 'detail'))->toBe([
            "physician_awards: 'example physician_awards_0_title 1' has the year 'example physician_awards_0_year 1', which is not a date, and is imported undated",
            "physician_awards: 'example physician_awards_0_title 2' has the year 'example physician_awards_0_year 2', which is not a date, and is imported undated",
        ])
        // Each repeater row the importer reads is reached, and every placeholder value a field refuses is reported (#776)
        ->and($reported('1001'))->toBe([
            "physician_hidden: 'example physician_hidden 1' is not 0 or 1",
            "physician_resident: 'example physician_resident 1' is not 0 or 1",
            "physician_npi: 'example physician_npi 1' is not a 10-digit NPI",
            "physician_pid: 'example physician_pid 1' is not an Epic SER id of digits",
            "physician_youtube_link: 'example physician_youtube_link 1' is not a URL",
            "physician_research_profiles_link: 'example physician_research_profiles_link 1' is not a TRI research profile URL",
            "physician_languages: 'example physician_languages 1' is not a list of term ids",
            "physician_degree: 'example physician_degree 1' is not a list of term ids",
            "physician_patient_types: 'example physician_patient_types 1' is not a list of term ids",
            "physician_service_line: 'example physician_service_line 1' is not a list of term ids",
            "physician_title: 'example physician_title 1' is not a list of term ids",
            "physician_associations: 'example physician_associations 1' is not a list of term ids",
            "physician_affiliation: 'example physician_affiliation 1' is not a list of term ids",
            "physician_gmb_cat: 'example physician_gmb_cat 1' is not a list of term ids",
            "schema_google_cid_multiple: 'example schema_google_cid_multiple_0_schema_google_cid_text 1' is not 14 to 20 digits",
            "physician_education: row 0 has the type 'example physician_education_0_education_type 1', which is not in the export",
            'physician_academic_appointment: row 0 has the title example physician_academic_appointment_0_academic_title_tax 1, which is not in the export',
            'physician_academic_admin_title: row 0 has the title example physician_academic_admin_title_0_academic_admin_title_tax 1, which is not in the export',
            'physician_clinical_admin_title: row 0 has the title example physician_clinical_admin_title_0_clinical_admin_title_tax 1, which is not in the export',
            "physician_pubmed_author_id: 'example physician_pubmed_author_id 1' is not a PubMed author name",
            'physician_select_publications: 1 selected publication, shown only with a PubMed author name',
            "physician_contact_information: 'example physician_contact_information_0_information 1' is not a valid phone",
            "physician_boards: 'example physician_boards 1' is not a list of term ids",
            "physician_recognitions: 'example physician_recognitions 1' is not a list of term ids",
            "physician_locations: 'example physician_locations 1' is not a list of post ids",
            "physician_expertise: 'example physician_expertise 1' is not a list of post ids",
            "physician_conditions_cpt: 'example physician_conditions_cpt 1' is not a list of post ids",
            "physician_treatments_cpt: 'example physician_treatments_cpt 1' is not a list of post ids",
            "physician_clinical_resources: 'example physician_clinical_resources 1' is not a list of post ids",
            'portrait: attachment example _thumbnail_id 1 was not imported',
            'wide portrait: attachment example physician_image_wide 1 was not imported',
        ])
        ->and($reported('1002'))->toHaveCount(31);
});

it('leaves out a Workday id another people entry already holds, and reports it naming that entry (#78)', function (): void {
    $held = EntryFacade::make();
    assert($held instanceof Entry);
    $held->collection('people');
    $held->locale('default');
    $held->id('uamspeople-mccoy');
    $held->slug('mccoy-from-people-showcase');
    $held->data(['title' => 'Leonard McCoy', 'uams_workday_id' => ['workday_employee_id' => '222']]);
    $held->save();

    $run = providerImportRun();

    expect(providerEntry('leonard-mccoy')->get('uams_workday_id'))->toBe(['workday_universal_id' => '111'])
        // The subtype describes the person, whose employee id exists whichever entry holds it
        ->and(providerEntry('leonard-mccoy')->get('uams_worker_subtype'))->toBe('employee')
        ->and(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toContain([
            'site' => 'default',
            'post_id' => '301',
            'title' => 'Leonard H. McCoy, M.D.',
            'detail' => "workday_employee_id: '222' is already the Workday id of entry uamspeople-mccoy",
        ])
        ->and($run['output'])->toContain("Provider 301 'Leonard H. McCoy, M.D.': workday_employee_id: '222' is already the Workday id of entry uamspeople-mccoy; not imported.");
});

it('records the Workday ids a saved provider holds, for the entries imported after it (#78)', function (): void {
    providerImportRun();
    $mccoy = providerEntry('leonard-mccoy')->id();
    assert(is_string($mccoy));

    expect(WorkdayIds::claim('people', 'a-later-person', ['workday_employee_id' => '222'])['held'])
        ->toBe(["workday_employee_id: '222' is already the Workday id of entry {$mccoy}"]);
});

it('gives a slug-less draft a slug a published provider of the same title does not hold (#894)', function (): void {
    // The draft comes first, so only the slugs read from the export can move it
    $posts = [
        MigrationApiFixtures::post('provider', ['id' => 9001, 'slug' => '', 'title' => 'Shoulder Arthritis', 'status' => 'draft', 'content' => '', 'excerpt' => '', 'meta' => [], 'terms' => []]),
        MigrationApiFixtures::post('provider', ['id' => 9002, 'slug' => 'shoulder-arthritis', 'title' => 'Shoulder Arthritis', 'status' => 'publish', 'content' => '', 'excerpt' => '', 'meta' => [], 'terms' => []]),
    ];

    providerImportRun(path: MigrationApiFixtures::wxr(['provider' => $posts]));

    expect(SlugsByPostId::in('people'))->toBe([9001 => 'shoulder-arthritis-9001', 9002 => 'shoulder-arthritis']);
});

/**
 * Add a `health` site, with the location of post 900 imported into it as well.
 */
function providerHealthLocation(): void
{
    Site::setSites([
        'default' => ['name' => 'Default', 'locale' => 'en_US', 'url' => '/'],
        'health' => ['name' => 'Health', 'locale' => 'en_US', 'url' => '/health/'],
    ]);

    $collection = CollectionFacade::make('clinical_locations');
    $collection->sites(['default', 'health']);
    $collection->save();

    $entry = EntryFacade::make();

    if (! $entry instanceof Entry) {
        throw new RuntimeException('Could not make an entry.');
    }

    $entry->collection('clinical_locations');
    $entry->locale('health');
    $entry->id('loc-900-health');
    $entry->slug('uams-medical-center');
    $entry->data(['title' => 'UAMS Medical Center', 'wordpress_source' => ['site' => 'uamshealth.com', 'id' => 900, 'type' => 'post']]);
    $entry->save();
}

/**
 * Run the creator over the fixture export.
 *
 * @param  string  $entryBehavior  The entry overwrite behavior
 * @param  string|null  $path  The export to read, or null for the hand-written one
 * @param  AssetImporter|null  $assetImporter  The asset importer, or null for the default
 * @param  string|null  $runSite  The site the run targets, or null to leave it unset
 * @return array{output: string, pageData: array<int|string, mixed>, converted: list<string>} What the run printed, returned and converted
 */
function providerImportRun(string $entryBehavior = 'Overwrite matching files', ?string $path = null, ?AssetImporter $assetImporter = null, ?string $runSite = null): array
{
    $parser = new XmlParser;
    $parser->parse($path ?? providerExport());

    $converter = ProviderBodyConverter::make();
    $output = new BufferedOutput;

    $creator = new ProviderEntryCreator;
    $creator->setEntryOverwriteBehavior($entryBehavior);
    $creator->setRunSite($runSite);

    $pageData = $creator->createEntries('default', 'people', $parser, $assetImporter ?? new AssetImporter, $output, new MetadataMapper, $converter);

    return ['output' => $output->fetch(), 'pageData' => $pageData, 'converted' => $converter->converted];
}

it('keeps a table in a biography as text and leaves out an image, naming both, as the field holds no sets (#1342)', function (): void {
    $export = (string) file_get_contents(providerExport());
    $swapped = str_replace(
        ['<![CDATA[<p>Bio.</p>]]>', '<![CDATA[<p>Focus.</p>]]>'],
        ['<![CDATA[<table><tr><td>Bio.</td><td>More.</td></tr></table><img src="photo.jpg">]]>', '<![CDATA[<p>Focus.</p><table><tr><td>A</td></tr></table><table><tr><td>B</td></tr></table>]]>'],
        $export,
        $count
    );
    $path = TemporaryFileRegistry::create('provider-import-sets');
    file_put_contents($path, $swapped);

    $run = providerImportRun(path: $path);
    $entry = providerEntry('leonard-mccoy');
    $details = static fn (string $type): array => array_column(ImportWarningManager::getWarnings('content', $type), 'detail');

    expect($count)->toBe(2)
        ->and($entry->get('bio_clinical'))->toBe(providerBody())
        ->and($entry->get('clinical_focus'))->toBe(providerBody())
        ->and($run['converted'])->each->not->toContain('<table')
        ->and(implode(' ', $run['converted']))->toContain('<p>Bio.</p>', '<p>More.</p>', '<p>A</p>', '<p>B</p>')
        ->and($details('provider_values_to_check'))->toContain(
            'bio_clinical: a table is kept as text, one paragraph per cell (page: https://example.test/provider/leonard-mccoy/)',
            'clinical_focus: 2 tables are kept as text, one paragraph per cell (page: https://example.test/provider/leonard-mccoy/)'
        )
        ->and($details('provider_values_not_imported'))->toContain("bio_clinical: the image 'photo.jpg', which the field cannot hold (page: https://example.test/provider/leonard-mccoy/)")
        ->and($run['output'])->toContain("bio_clinical: the image 'photo.jpg', which the field cannot hold (page: https://example.test/provider/leonard-mccoy/); not imported.");
});

/**
 * The Bard body the converter returns.
 *
 * @return list<array<string, mixed>> A one-paragraph Bard document
 */
function providerBody(): array
{
    return [['type' => 'paragraph', 'content' => [['type' => 'text', 'text' => 'Converted.']]]];
}

/**
 * The one `people` entry whose slug starts with the given slug.
 *
 * @param  string  $slug  The WordPress post name
 * @return Entry The entry
 */
function providerEntry(string $slug): Entry
{
    $matches = [];

    foreach (EntryFacade::all() as $entry) {
        if ($entry instanceof Entry && $entry->collectionHandle() === 'people' && is_string($entry->slug()) && str_starts_with($entry->slug(), $slug)) {
            $matches[] = $entry;
        }
    }

    expect($matches)->toHaveCount(1);

    $entry = $matches[0] ?? null;

    if (! $entry instanceof Entry) {
        throw new RuntimeException("No people entry for '{$slug}'.");
    }

    return $entry;
}

/**
 * Remove a file or a directory tree.
 *
 * @param  string  $path  The path
 */
function providerRemoveTree(string $path): void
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
            providerRemoveTree($path.'/'.$child);
        }
    }

    rmdir($path);
}

/**
 * Write the fixture export.
 *
 * @return string The export path
 */
function providerExport(): string
{
    $meta = static function (array $values): string {
        $xml = '';

        foreach ($values as $key => $value) {
            $xml .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
        }

        return $xml;
    };

    $mccoy = $meta([
        'physician_first_name' => 'Leonard',
        'physician_middle_name' => 'H.',
        'physician_last_name' => 'McCoy',
        'physician_pedigree' => 'Jr.',
        'physician_gender' => 'male',
        'physician_trainee_type' => 'attending',
        'physician_eligible_appointments' => '1',
        'physician_npi' => '1234567890',
        'physician_pid' => '98765',
        'physician_workday_universal_id' => '111',
        'physician_workday_employee_id' => '222',
        'physician_languages' => serialize(['491', '30']),
        'physician_degree' => serialize(['1', '2']),
        'physician_patient_types' => serialize(['10']),
        'physician_service_line' => '5286',
        'physician_title' => '400',
        'physician_awards' => '1',
        'physician_awards_0_title' => 'Teaching Award',
        'physician_awards_0_year' => '2024-2025',
        'physician_awards_0_information' => 'College of Medicine',
        'schema_sameas' => '1',
        'schema_sameas_0_schema_sameas_url' => 'https://example.test/?a=1&amp;b=2',
        'physician_schema_gmb_query' => '1',
        'physician_education' => '3',
        'physician_affiliation' => serialize(['740']),
        'physician_boards' => serialize(['750']),
        'physician_locations' => serialize(['901', '900']),
        'physician_recognitions' => serialize(['760']),
        'physician_pubmed_author_id' => 'McCoy LH',
        'physician_author_number' => '3',
        'physician_select_publications' => '1',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
        'physician_contact_information' => '1',
        'physician_contact_information_0_type' => 'phone',
        'physician_contact_information_0_information' => '501-686-8000',
        'physician_academic_appointment' => '1',
        'physician_academic_appointment_0_academic_title_tax' => '700',
        'physician_academic_appointment_0_department' => '710',
        'physician_academic_admin_title' => '1',
        'physician_academic_admin_title_0_academic_admin_title_tax' => '720',
        'physician_academic_admin_title_0_department' => '711',
        'physician_education_0_education_type' => '1475',
        'physician_education_0_school' => '600',
        'physician_education_0_description' => 'Internal Medicine',
        'physician_education_1_education_type' => '1480',
        'physician_education_1_school' => '601',
        'physician_education_1_description' => '',
        'physician_education_2_education_type' => '1474',
        'physician_education_2_school' => '600',
        'physician_education_2_description' => 'Transitional Year',
        'physician_clinical_bio' => '<p>Bio.</p>',
        'physician_clinical_focus' => '<p>Focus.</p>',
        '_thumbnail_id' => '8001',
        'physician_image_wide' => '8002',
    ]);
    $chapel = $meta([
        'physician_first_name' => 'Christine',
        'physician_last_name' => 'Chapel',
        'physician_gender' => 'unknown',
        'physician_npi' => '12345',
        'physician_degree' => serialize(['3']),
        'physician_title' => '401',
        '_thumbnail_id' => '8999',
        'physician_resident' => '1',
        'physician_resident_profile_group_physician_resident_hometown_international' => '0',
        'physician_resident_profile_group_physician_resident_hometown_city' => 'Conway',
        'physician_resident_profile_group_physician_resident_hometown_state' => 'Arkansas',
        'physician_resident_profile_group_physician_resident_school' => '602',
        'physician_resident_profile_group_physician_resident_academic_department' => '710',
        'physician_resident_profile_group_physician_resident_academic_chief' => '0',
        'physician_resident_profile_group_physician_resident_academic_year' => '730',
    ]);

    $path = TemporaryFileRegistry::create('provider-import');

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://example.test</link>
<wp:base_blog_url>https://example.test</wp:base_blog_url>
<wp:term><wp:term_id>491</wp:term_id><wp:term_taxonomy>language</wp:term_taxonomy><wp:term_slug>spanish</wp:term_slug><wp:term_name><![CDATA[Spanish]]></wp:term_name></wp:term>
<wp:term><wp:term_id>30</wp:term_id><wp:term_taxonomy>language</wp:term_taxonomy><wp:term_slug>english</wp:term_slug><wp:term_name><![CDATA[English]]></wp:term_name></wp:term>
<wp:term><wp:term_id>1</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>m-d</wp:term_slug><wp:term_name><![CDATA[M.D.]]></wp:term_name></wp:term>
<wp:term><wp:term_id>2</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>ph-d</wp:term_slug><wp:term_name><![CDATA[Ph.D.]]></wp:term_name></wp:term>
<wp:term><wp:term_id>3</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>cnp</wp:term_slug><wp:term_name><![CDATA[CNP]]></wp:term_name></wp:term>
<wp:term><wp:term_id>10</wp:term_id><wp:term_taxonomy>patient_type</wp:term_taxonomy><wp:term_slug>adults</wp:term_slug><wp:term_name><![CDATA[Adults]]></wp:term_name></wp:term>
<wp:term><wp:term_id>400</wp:term_id><wp:term_taxonomy>clinical_title</wp:term_taxonomy><wp:term_slug>internist</wp:term_slug><wp:term_name><![CDATA[Internist]]></wp:term_name><wp:termmeta><wp:meta_key>clinical_specialty_name</wp:meta_key><wp:meta_value><![CDATA[Internal Medicine]]></wp:meta_value></wp:termmeta><wp:termmeta><wp:meta_key>clinical_specialization_code</wp:meta_key><wp:meta_value><![CDATA[207R00000X]]></wp:meta_value></wp:termmeta></wp:term>
<wp:term><wp:term_id>401</wp:term_id><wp:term_taxonomy>clinical_title</wp:term_taxonomy><wp:term_slug>dietitian</wp:term_slug><wp:term_name><![CDATA[Dietitian]]></wp:term_name><wp:termmeta><wp:meta_key>clinical_specialization_code</wp:meta_key><wp:meta_value><![CDATA[133V00000X]]></wp:meta_value></wp:termmeta></wp:term>
<wp:term><wp:term_id>1475</wp:term_id><wp:term_taxonomy>educationtype</wp:term_taxonomy><wp:term_slug>residency</wp:term_slug><wp:term_name><![CDATA[Residency]]></wp:term_name></wp:term>
<wp:term><wp:term_id>700</wp:term_id><wp:term_taxonomy>academic_title</wp:term_taxonomy><wp:term_slug>professor</wp:term_slug><wp:term_name><![CDATA[Professor]]></wp:term_name></wp:term>
<wp:term><wp:term_id>710</wp:term_id><wp:term_taxonomy>academic_department</wp:term_taxonomy><wp:term_slug>internal-medicine</wp:term_slug><wp:term_name><![CDATA[Department of Internal Medicine]]></wp:term_name></wp:term>
<wp:term><wp:term_id>602</wp:term_id><wp:term_taxonomy>school</wp:term_taxonomy><wp:term_slug>university-of-arkansas-for-medical-sciences</wp:term_slug><wp:term_name><![CDATA[UAMS]]></wp:term_name></wp:term>
<wp:term><wp:term_id>730</wp:term_id><wp:term_taxonomy>residency_year</wp:term_taxonomy><wp:term_slug>pgy-2</wp:term_slug><wp:term_name><![CDATA[PGY-2]]></wp:term_name></wp:term>
<wp:term><wp:term_id>750</wp:term_id><wp:term_taxonomy>board</wp:term_taxonomy><wp:term_slug>american-board-of-internal-medicine</wp:term_slug><wp:term_name><![CDATA[American Board of Internal Medicine — Internal Medicine]]></wp:term_name></wp:term>
<wp:term><wp:term_id>760</wp:term_id><wp:term_taxonomy>recognition</wp:term_taxonomy><wp:term_slug>top-doctors-2022</wp:term_slug><wp:term_name><![CDATA[Soirée Top Docs 2022]]></wp:term_name></wp:term>
<wp:term><wp:term_id>740</wp:term_id><wp:term_taxonomy>affiliation</wp:term_taxonomy><wp:term_slug>uams</wp:term_slug><wp:term_name><![CDATA[UAMS Medical Center]]></wp:term_name></wp:term>
<wp:term><wp:term_id>711</wp:term_id><wp:term_taxonomy>academic_department</wp:term_taxonomy><wp:term_slug>musculoskeletal-service-line</wp:term_slug><wp:term_name><![CDATA[Musculoskeletal Service Line]]></wp:term_name></wp:term>
<wp:term><wp:term_id>720</wp:term_id><wp:term_taxonomy>academic_admin_title</wp:term_taxonomy><wp:term_slug>department-chair</wp:term_slug><wp:term_name><![CDATA[Department Chair]]></wp:term_name></wp:term>
<wp:term><wp:term_id>1474</wp:term_id><wp:term_taxonomy>educationtype</wp:term_taxonomy><wp:term_slug>internship</wp:term_slug><wp:term_name><![CDATA[Internship]]></wp:term_name></wp:term>
<wp:term><wp:term_id>1480</wp:term_id><wp:term_taxonomy>educationtype</wp:term_taxonomy><wp:term_slug>medical-school</wp:term_slug><wp:term_name><![CDATA[Medical School]]></wp:term_name></wp:term>
<wp:term><wp:term_id>600</wp:term_id><wp:term_taxonomy>school</wp:term_taxonomy><wp:term_slug>university-of-arkansas-for-medical-sciences</wp:term_slug><wp:term_name><![CDATA[University of Arkansas for Medical Sciences]]></wp:term_name></wp:term>
<wp:term><wp:term_id>601</wp:term_id><wp:term_taxonomy>school</wp:term_taxonomy><wp:term_slug>starfleet-medical</wp:term_slug><wp:term_name><![CDATA[Starfleet Medical]]></wp:term_name></wp:term>
<wp:term><wp:term_id>5286</wp:term_id><wp:term_taxonomy>service_line</wp:term_taxonomy><wp:term_slug>musculoskeletal</wp:term_slug><wp:term_name><![CDATA[Musculoskeletal]]></wp:term_name></wp:term>
<item>
  <title>headshot-8001</title>
  <link>https://example.test/headshot-8001/</link>
  <wp:post_id>8001</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/headshot-8001.jpg</wp:attachment_url>
</item>
<item>
  <title>wide-8002</title>
  <link>https://example.test/wide-8002/</link>
  <wp:post_id>8002</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/wide-8002.jpg</wp:attachment_url>
</item>
<item>
  <title>Leonard H. McCoy, M.D.</title>
  <link>https://example.test/provider/leonard-mccoy/</link>
  <wp:post_id>301</wp:post_id>
  <wp:post_name>leonard-mccoy</wp:post_name>
  <wp:status>publish</wp:status>
  <wp:post_type>provider</wp:post_type>
  <wp:post_date>2024-01-02 03:04:05</wp:post_date>
{$mccoy}</item>
<item>
  <title>Christine Chapel</title>
  <link>https://example.test/provider/christine-chapel/</link>
  <wp:post_id>302</wp:post_id>
  <wp:post_name>christine-chapel</wp:post_name>
  <wp:status>draft</wp:status>
  <wp:post_type>provider</wp:post_type>
  <wp:post_date>2024-01-02 03:04:05</wp:post_date>
{$chapel}</item>
</channel>
</rss>
XML);

    return $path;
}

/**
 * Write the fixture export with every provider marked `inactive` (#815).
 *
 * @return string The export path
 */
function providerInactiveExport(): string
{
    $export = file_get_contents(providerExport());

    if (! is_string($export)) {
        throw new RuntimeException('Could not read the fixture export.');
    }

    // Both providers, the published one and the draft, become inactive
    $inactive = str_replace(['<wp:status>publish</wp:status>', '<wp:status>draft</wp:status>'], '<wp:status>inactive</wp:status>', $export, $count);

    expect($count)->toBe(2);

    $path = TemporaryFileRegistry::create('provider-import-inactive');
    file_put_contents($path, $inactive);

    return $path;
}

/**
 * Save a person as an editor makes one in the Control Panel, with a UUID and no WordPress id (#1302).
 *
 * @param  string  $slug  The slug
 * @param  bool  $published  Whether it is published
 */
function providerHandMade(string $slug, bool $published): Entry
{
    $entry = EntryFacade::make();
    \assert($entry instanceof Entry);
    $entry->collection('people');
    $entry->locale('default');
    $entry->id('6f1c2f7e-8a34-4b0e-9d2a-1234567890ab');
    $entry->slug($slug);
    $entry->data(['title' => 'Made by hand']);
    $entry->published($published);
    $entry->save();

    return $entry;
}

/**
 * What an entry stores, and whether it is published (#1302).
 *
 * @param  Entry  $entry  The entry
 * @return array{mixed, mixed} The data and the published state
 */
function providerStoredData(Entry $entry): array
{
    $data = $entry->data();
    \assert($data instanceof Collection);

    return [$data->all(), $entry->published()];
}

/**
 * How many people hold a slug (#1302).
 *
 * @param  string  $slug  The slug
 */
function providerSlugCount(string $slug): int
{
    return EntryFacade::whereCollection('people')->filter(static fn (mixed $entry): bool => $entry instanceof Entry && $entry->slug() === $slug)->count();
}

/**
 * Write the fixture export with McCoy's Workday employee id removed or moved to another kind (#1300).
 *
 * @param  string  $kind  The kind the id is moved to, or an empty string for none
 * @return string The export path
 */
function providerWithoutEmployeeId(string $kind): string
{
    $export = file_get_contents(providerExport());
    \assert(\is_string($export));
    $moved = str_replace('physician_workday_employee_id', $kind === '' ? 'physician_other' : "physician_workday_{$kind}_id", $export, $count);

    expect($count)->toBe(1);

    $path = TemporaryFileRegistry::create('provider-import-workday');
    file_put_contents($path, $moved);

    return $path;
}

/**
 * The worker switch, the worker subtype and the employee subtype of a provider (#1300).
 *
 * @param  string  $slug  The WordPress post name
 * @return list<mixed> The three values
 */
function providerWorker(string $slug): array
{
    $entry = providerEntry($slug);

    return [$entry->get('uams_worker_query'), $entry->get('uams_worker_subtype'), $entry->get('uams_employee_subtype')];
}

/**
 * Store other worker values on the imported McCoy (#1300).
 *
 * @param  ?bool  $worker  The worker switch, or null for no value
 * @param  ?string  $subtype  The worker subtype, or null for no value
 * @param  ?string  $employee  The employee subtype, or null for no value
 * @param  bool  $published  Whether the entry is published
 */
function providerStoreWorker(?bool $worker, ?string $subtype, ?string $employee, bool $published): void
{
    $entry = providerEntry('leonard-mccoy');

    foreach (['uams_worker_query' => $worker, 'uams_worker_subtype' => $subtype, 'uams_employee_subtype' => $employee] as $field => $value) {
        $value === null ? $entry->remove($field) : $entry->set($field, $value);
    }

    $entry->published($published);
    $entry->save();
}

/**
 * Write the fixture export with one provider's trainee type postmeta replaced (#873).
 *
 * McCoy's stored `physician_trainee_type` row, or Chapel's `physician_resident` row, is
 * swapped for the rows given; neither provider carries the other field in the base fixture.
 *
 * @param  string  $slug  `leonard-mccoy` or `christine-chapel`
 * @param  array<array-key, mixed>  $meta  The trainee type rows to write in its place, key to value
 * @return string The export path
 */
function providerTraineeTypeExport(string $slug, array $meta): string
{
    $export = file_get_contents(providerExport());

    if (! is_string($export)) {
        throw new RuntimeException('Could not read the fixture export.');
    }

    $row = static fn (string $key, string $value): string => "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
    $anchor = $slug === 'leonard-mccoy' ? $row('physician_trainee_type', 'attending') : $row('physician_resident', '1');
    $replacement = '';

    foreach ($meta as $key => $value) {
        expect($key)->toBeString()->and($value)->toBeString();
        $replacement .= $row((string) $key, \is_string($value) ? $value : '');
    }

    // The anchor row is in the export exactly once, so the swap reaches one provider
    $swapped = str_replace($anchor, $replacement, $export, $count);

    expect($count)->toBe(1);

    $path = TemporaryFileRegistry::create('provider-import-trainee-type');
    file_put_contents($path, $swapped);

    return $path;
}

/**
 * A `ContentProcessor` that records the HTML it is given and returns a fixed body.
 */
final class ProviderBodyConverter extends ContentProcessor
{
    /**
     * The HTML each call was made with, in order.
     *
     * @var list<string>
     */
    public array $converted = [];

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
     * Record the HTML and return the fixed body.
     *
     * @param  string  $content  The HTML
     * @param  string  $site  The site handle
     * @param  AssetImporter  $assetImporter  The asset importer
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  The parser
     * @param  string  $pageTitle  The provider title
     * @param  string  $pageId  The WordPress post id
     * @param  string  $pageLink  The provider URL
     * @param  array<int|string, mixed>  $attachments  Attachment elements
     * @param  array<int|string, mixed>  $terms  Term elements
     * @param  array<int|string, mixed>  $items  Items
     * @param  array<int|string, mixed>  $data  The entry data so far
     * @param  string  $collectionHandle  The collection handle
     * @param  ?string  $pageSlug  The entry slug
     * @param  ?string  $statamicEntryId  The entry id
     * @return array{content: mixed, page_builder: array<int|string, mixed>} The fixed body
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
        $this->converted[] = $content;

        // An image becomes a set, as the real converter makes it
        $image = str_contains($content, '<img') ? [['type' => 'set', 'attrs' => ['id' => 'x', 'values' => ['type' => 'image', 'image' => 'photo.jpg', 'align' => 'aligncenter']]]] : [];

        return ['content' => [...$image, ...providerBody()], 'page_builder' => []];
    }
}

/**
 * Add a term to a taxonomy the setup made.
 *
 * @param  string  $handle  The taxonomy handle
 * @param  string  $slug  The term slug
 * @param  string  $title  The term title
 */
function providerSeedTerm(string $handle, string $slug, string $title): void
{
    $term = TermFacade::make();

    if (! $term instanceof Term) {
        throw new RuntimeException('Could not make a term.');
    }

    $term->taxonomy($handle);
    $term->slug($slug);
    $term->set('title', $title);
    $term->save();
}

/**
 * Write an export of providers at the edges: a D.O., an untitled Ph.D., padded and
 * missing image ids, and award, publication and contact values the fields refuse.
 *
 * @return string The export path
 */
function providerEdgeExport(): string
{
    $meta = static function (array $values): string {
        $xml = '';

        foreach ($values as $key => $value) {
            $xml .= "  <wp:postmeta><wp:meta_key>{$key}</wp:meta_key><wp:meta_value><![CDATA[{$value}]]></wp:meta_value></wp:postmeta>\n";
        }

        return $xml;
    };

    $internship = [
        'physician_education' => '1',
        'physician_education_0_education_type' => '1477',
        'physician_education_0_school' => '600',
        'physician_education_0_description' => '',
    ];
    $sisko = $meta([
        'physician_first_name' => 'Benjamin',
        'physician_last_name' => 'Sisko',
        'physician_degree' => serialize(['4']),
        ...$internship,
        'physician_awards' => '1',
        'physician_awards_0_title' => '',
        'physician_awards_0_year' => '2024',
        'physician_select_publications' => '1',
        'physician_select_publications_0_pubmed_id_pmid' => '31234567',
        'physician_contact_information' => '1',
        'physician_contact_information_0_type' => 'pager',
        'physician_contact_information_0_information' => '555',
        'physician_clinical_focus' => str_repeat('a', ProviderFieldMapper::CLINICAL_FOCUS_LIMIT + 1),
        '_thumbnail_id' => ' 8001 ',
    ]);
    $untitled = $meta([
        'physician_degree' => serialize(['2', '5']),
        ...$internship,
        '_thumbnail_id' => '',
        'physician_image_wide' => '8002',
    ]);
    $kira = $meta([
        'physician_first_name' => 'Kira',
        'physician_last_name' => 'Nerys',
        '_thumbnail_id' => '8999',
        'physician_image_wide' => '8002',
        'physician_education' => 'two',
        'physician_education_0_education_type' => '77',
        'physician_academic_appointment' => '1x',
        'physician_awards' => '-1',
    ]);

    $path = TemporaryFileRegistry::create('provider-edge-import');

    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>UAMS Health</title>
<link>https://example.test</link>
<wp:base_blog_url>https://example.test</wp:base_blog_url>
<wp:term><wp:term_id>2</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>ph-d</wp:term_slug><wp:term_name><![CDATA[Ph.D.]]></wp:term_name></wp:term>
<wp:term><wp:term_id>4</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>d-o</wp:term_slug><wp:term_name><![CDATA[D.O.]]></wp:term_name></wp:term>
<wp:term><wp:term_id>5</wp:term_id><wp:term_taxonomy>degree</wp:term_taxonomy><wp:term_slug>lcsw</wp:term_slug><wp:term_name><![CDATA[LCSW]]></wp:term_name></wp:term>
<wp:term><wp:term_id>1477</wp:term_id><wp:term_taxonomy>educationtype</wp:term_taxonomy><wp:term_slug>internship</wp:term_slug><wp:term_name><![CDATA[Internship]]></wp:term_name></wp:term>
<wp:term><wp:term_id>600</wp:term_id><wp:term_taxonomy>school</wp:term_taxonomy><wp:term_slug>university-of-arkansas-for-medical-sciences</wp:term_slug><wp:term_name><![CDATA[University of Arkansas for Medical Sciences]]></wp:term_name></wp:term>
<item>
  <title>headshot-8001</title>
  <link>https://example.test/headshot-8001/</link>
  <wp:post_id>8001</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/headshot-8001.jpg</wp:attachment_url>
</item>
<item>
  <title>wide-8002</title>
  <link>https://example.test/wide-8002/</link>
  <wp:post_id>8002</wp:post_id>
  <wp:status>inherit</wp:status>
  <wp:post_type>attachment</wp:post_type>
  <wp:attachment_url>https://example.test/wp-content/uploads/wide-8002.jpg</wp:attachment_url>
</item>
<item>
  <title>Benjamin Sisko, D.O.</title>
  <link>https://example.test/provider/benjamin-sisko/</link>
  <wp:post_id>311</wp:post_id>
  <wp:post_name>benjamin-sisko</wp:post_name>
  <wp:status>publish</wp:status>
  <wp:post_type>provider</wp:post_type>
  <wp:post_date>2024-01-02 03:04:05</wp:post_date>
  <wp:post_modified>2025-06-07 08:09:10</wp:post_modified>
{$sisko}</item>
<item>
  <title></title>
  <link>https://example.test/provider/no-title/</link>
  <wp:post_id>312</wp:post_id>
  <wp:post_name>no-title</wp:post_name>
  <wp:status>publish</wp:status>
  <wp:post_type>provider</wp:post_type>
  <wp:post_date>2024-01-02 03:04:05</wp:post_date>
{$untitled}</item>
<item>
  <title>Kira Nerys</title>
  <link>https://example.test/provider/kira-nerys/</link>
  <wp:post_id>313</wp:post_id>
  <wp:post_name>kira-nerys</wp:post_name>
  <wp:status>publish</wp:status>
  <wp:post_type>provider</wp:post_type>
  <wp:post_date>2024-01-02 03:04:05</wp:post_date>
{$kira}</item>
</channel>
</rss>
XML);

    return $path;
}

/**
 * An asset importer with uploads enabled that returns an empty path for chosen URLs.
 *
 * Every other URL comes back unchanged, as the uploads-disabled path would return it.
 */
final class ProviderEmptyPathImporter extends AssetImporter
{
    /**
     * Create the importer.
     *
     * @param  list<string>  $emptyFor  The URLs to return an empty path for
     */
    public function __construct(
        private readonly array $emptyFor
    ) {
        config(['wordpress-import.upload_images' => true, 'wordpress-import.upload_files' => true]);

        parent::__construct();
    }

    /**
     * Return an empty path for a chosen URL, and the URL itself otherwise.
     *
     * @param  string  $url  The file URL
     * @param  string  $site  The site handle
     * @param  OutputInterface  $output  Console output
     * @param  string  $container  The asset container
     * @param  SameSitePolicy  $sameSitePolicy  The same-site policy
     * @param  ?string  $pageUrl  The page URL
     * @param  ?string  $title  The file title
     * @param  ?array<int|string, mixed>  $additionalFileMetadata  Extra metadata
     * @param  ?string  $attachmentPageUrl  The attachment page URL
     * @return string The path
     */
    public function importFile(
        string $url,
        string $site,
        OutputInterface $output,
        string $container = 'files',
        SameSitePolicy $sameSitePolicy = SameSitePolicy::SKIP_DIFFERENT_SITE,
        ?string $pageUrl = null,
        ?string $title = null,
        ?array $additionalFileMetadata = null,
        ?string $attachmentPageUrl = null
    ): string {
        return \in_array($url, $this->emptyFor, true) ? '' : $url;
    }
}

it('links a provider to the location on the site the run targets, not the one on the default site (#891)', function (): void {
    providerHealthLocation();

    providerImportRun(runSite: 'health');
    $mccoy = providerEntry('leonard-mccoy');

    // Post 900 is also `loc-900` on the default site, so a link resolved there would name that one
    expect($mccoy->locale())->toBe('default')
        ->and($mccoy->get('clinical_locations'))->toBe(['loc-900-health']);
});

it('reports a link no entry resolved in the final pass of the site the run targets (#891)', function (): void {
    providerHealthLocation();
    providerImportRun(runSite: 'health');
    ImportWarningManager::clearWarnings();

    UnresolvedFindADocLinks::resolve('health', new BufferedOutput);

    expect(ImportWarningManager::getWarnings('content', 'provider_values_not_imported'))->toBe([
        ['site' => 'health', 'collection' => 'people', 'field' => 'physician_locations', 'target_collection' => 'clinical_locations', 'links' => 1, 'detail' => 'physician_locations: 1 link to posts that are not clinical_locations posts in this run', 'post_ids' => ['901']],
    ]);
});

it('notes each provider it reads, so a link to one is reported against the item that holds it (#816)', function (): void {
    providerImportRun();
    UnresolvedFindADocLinks::add('treatment_values_not_imported', 'clinical_services', 'Treatment', 'default', '9', 'Treatment 9', [
        ['key' => 'treatment_link', 'collection' => 'people', 'posts' => ['301']],
    ]);

    UnresolvedFindADocLinks::resolve('default', new BufferedOutput);

    expect(array_column(ImportWarningManager::getWarnings('content', 'treatment_values_not_imported'), 'detail'))
        ->toBe(['treatment_link: post 301 has no people entry']);
});

it('leaves a provider the site refused to save out of the page data, reporting it (#837)', function (): void {
    Event::listen(EntrySaving::class, static fn (): bool => false);

    $run = providerImportRun();

    expect($run['pageData'])->toBe([])
        ->and(ImportWarningManager::getWarnings('content', 'save_refused'))->toHaveCount(2)
        ->and($run['output'])->not->toContain('Created entry');
});

it("reads the host's credentials by their spelled-out names, and nothing when the taxonomy is missing (#1077)", function (): void {
    foreach (['mph' => 'Master of Public Health', 'blank' => '  ', 'none' => null] as $slug => $fullName) {
        $term = TermFacade::make();

        if (! $term instanceof Term) {
            throw new RuntimeException('Could not make a term.');
        }

        $term->taxonomy('credentials');
        $term->slug($slug);
        $term->set('title', strtoupper($slug));

        if ($fullName !== null) {
            $term->set('full_name', $fullName);
        }

        $term->save();
    }

    expect(ProviderEducationMapper::hostCredentialNames())->toBe(['mph' => 'Master of Public Health']);

    $taxonomy = TaxonomyFacade::find('credentials');

    if (! $taxonomy instanceof Taxonomy) {
        throw new RuntimeException('The credentials taxonomy is missing.');
    }

    $taxonomy->delete();

    expect(ProviderEducationMapper::hostCredentialNames())->toBeNull();
});
