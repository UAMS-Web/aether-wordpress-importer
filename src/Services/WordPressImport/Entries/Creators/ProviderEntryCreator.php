<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators;

use SimpleXMLElement;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\SharedRelationships;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns\ReadsFindADocItems;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\HandMadeSlugHolder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\ExistingPeople;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\HandMadePerson;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\HeldNameParts;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\QuotedNickname;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\People\WorkdayIds;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderAttachedTerms;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderCertificationMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderCertifyingBodyReport;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderContactMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderEducationMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderMembershipRows;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderPodcastSpeakers;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderPublicationMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRepeaterMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderResidentMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTermMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTitleMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTraineeTypeMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\FileProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\HtmlTagStripper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportProgress;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\MetadataMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Creates `people` entries for WordPress Find-a-Doc `provider` posts (wordpress-importer#8).
 *
 * Each provider becomes an entry on the `person` blueprint, not in the retired
 * `providers` collection. Its plain values come from `ProviderFieldMapper`, its term
 * fields (languages, credentials, patient types, service line and clinical
 * specialization) from `ProviderTermMapper`, its awards, alternate names, reference pages
 * and Google Business Profile values from `ProviderRepeaterMapper`, its education and
 * training from `ProviderEducationMapper`, its faculty and leadership titles from
 * `ProviderTitleMapper`, its PubMed values from `ProviderPublicationMapper`, its contact
 * information from `ProviderContactMapper`, a resident's profile group from
 * `ProviderResidentMapper`, its `trainee_type` from `ProviderTraineeTypeMapper`, its board certifications from `ProviderCertificationMapper`,
 * its recognition lists from `ProviderRecognitionMapper`, its links to locations,
 * expertise, conditions, treatments and clinical resources from
 * `ProviderRelationshipMapper`, and its rich text is converted to Bard. Its headshot
 * (`_thumbnail_id`) is imported into the `portraits` container and its wide image
 * (`physician_image_wide`) into `portraits_wide`. No published provider carries editor content, so the post body
 * is not read.
 *
 * Every field the import owns is written on every run, `null` where it has no value, so
 * that an overwrite clears one WordPress emptied (#1176, #1195).
 *
 * A value a mapper could not read, or chose not to import, is written empty and recorded
 * as a `provider_values_not_imported` content warning naming the site, the WordPress
 * post id and title, and the value, so the run's summary lists it. A Workday id
 * another `people` entry already holds is left out of the group and reported the same way (#78). A value imported
 * as written but worth an editor's check is recorded as `provider_values_to_check`.
 *
 * A provider WordPress marks `inactive` is no longer a UAMS worker and has no profile
 * page, so its entry gets `uams_worker_query` set to `false`, whatever its Workday ids or
 * resident switch say (#815), and is written at the `listed` visibility level, which has no
 * profile page (#1158). A level already stored that hides the person further, `references`
 * or `withheld`, is kept. Its worker subtypes and Workday ids are still written, so the
 * record of who the worker was survives. An active provider keeps whichever level its entry
 * already stores, since WordPress has none to give (#1173); one an earlier run wrote
 * `listed` as inactive is reported as a value to check, since it has no profile page
 * until an editor changes the level.
 *
 * A provider WordPress has published is a UAMS worker, an employee and a regular one (#1300), which
 * the host's rules for a clinical profile ask for, with or without a Workday id. A value that a
 * published entry already stores is kept, since Workday or an administrator set it. Every other
 * status gets the worker fields its Workday ids and resident switch give.
 *
 * A provider with at least one mapped credential answers the `person` blueprint's
 * `credentials_query` question yes, which the Control Panel needs to show the credentials
 * (#1165). A provider with none is left unanswered, since WordPress cannot say the person
 * holds none, and an answer of no an editor gave is kept when a rerun finds none.
 *
 * A provider whose slug is also held by an entry made in the Control Panel is reported as
 * `provider_slug_shared`, on every run while both exist (#1302). Neither entry changes.
 *
 * An entry made in the Control Panel for the same person is updated instead of a second one being
 * written (#1303). `ExistingPeople` finds it by the NPI, then the address of the clinical profile, and
 * `HandMadePerson` keeps each value it holds. Its ID, slug and published state stay as well. What stood
 * in the way of a match is reported as `provider_person_not_matched`. With "Create an additional
 * file", nobody is matched.
 *
 * Each podcast guest name of a saved provider also becomes a row of the podcast speaker
 * mappings global, written by `ProviderPodcastSpeakers` once the last provider is saved (#1265).
 */
class ProviderEntryCreator extends BaseEntryCreator
{
    use ReadsFindADocItems;

    /**
     * The WordPress post type this creator imports.
     */
    public const string POST_TYPE = 'provider';

    /**
     * The blueprint every imported provider uses.
     */
    public const string BLUEPRINT = 'person';

    /**
     * What a provider is called in a console line and an untitled entry.
     */
    public const string ITEM_LABEL = 'Provider';

    /**
     * The WordPress status of a provider who is no longer a UAMS worker (#815).
     */
    public const string INACTIVE_STATUS = 'inactive';

    /**
     * The `aether-people` field holding how publicly a person appears (#1158).
     */
    public const string VISIBILITY_FIELD = 'visibility_level';

    /**
     * The visibility level of a person with no profile page, still shown in listings (#1158).
     */
    public const string LISTED_VISIBILITY = 'listed';

    /**
     * The visibility levels that hide a person more than `listed`, which an inactive rerun keeps (#1158).
     *
     * @var list<string>
     */
    public const array MORE_HIDDEN_VISIBILITY = ['references', 'withheld'];

    /**
     * Every visibility level the `aether-people` field offers, which an active rerun keeps (#1173).
     *
     * @var list<string>
     */
    public const array VISIBILITY_LEVELS = ['full', self::LISTED_VISIBILITY, ...self::MORE_HIDDEN_VISIBILITY];

    /**
     * The `aether-people` question whether the person holds any credentials (#1165).
     */
    public const string CREDENTIALS_QUERY_FIELD = 'credentials_query';

    /**
     * The fields the import may have no value for (#1195).
     *
     * An overwriting import keeps every stored field it does not write (#1176), so each
     * of these is written on every import, `null` where the provider has no value. A
     * new field a mapper writes belongs here. `visibility_level` is not listed: WordPress
     * has none, so a stored level is the editor's. `credentials_query` is handled apart,
     * since an editor's answer of no is kept, and so is `uams_employee_subtype`, which only a
     * published provider is given (#1300).
     *
     * @var list<string>
     */
    public const array OWNED_FIELDS = [
        'person_name',
        'gender',
        'appointments_query',
        'clinical_role_query',
        'direct_patient_care_query',
        'appointments_individual_query',
        'primary_care_query',
        'accepting_patients_query',
        'referral_required',
        'second_opinions_query',
        'hidden_from_provider_list_query',
        'clinical_profile_disable_query',
        'resident_query',
        'uams_worker_query',
        'treatment_team_query',
        'npi_query',
        'npi',
        'epic_ser_id_query',
        'epic_ser_id',
        'uams_workday_id',
        'uams_worker_subtype',
        'podcast_guest_name_uams_health_talk',
        'bio_clinical_short',
        'bio_academic_short',
        'research_interests_free_text',
        'clinical_video_url',
        'research_profile_url',
        'bio_clinical',
        'clinical_focus',
        'bio_academic',
        'bio_research',
        'language',
        'credentials',
        'patient_types',
        'service_line',
        'clinical_specializations',
        'member_of',
        'clinical_hospital_affiliation',
        'google_business_profile_clinical_category',
        'awards',
        'alternate_name',
        'same_as',
        'google_business_profile_clinical_query',
        'google_business_profile_clinical_exclude_query',
        'google_business_profile_clinical_cid',
        'education',
        'training',
        'job_title',
        'pubmed_author_id',
        'research_publication_display_count',
        'research_publication_select',
        'telephone',
        'telephone_mobile',
        'fax',
        'email',
        'resident_academic_department',
        'resident_chief_query',
        'resident_academic_year',
        'home_country_query',
        'hometown_us',
        'hometown_canada',
        'hometown_international',
        'trainee_type',
        'certifications',
        'recognition_lists',
        'clinical_locations',
        'expertise',
        'conditions',
        'treatments',
        'clinical_resources',
        'portrait',
        'portrait_wide',
        'wordpress_author_login',
        'profile_page_query',
    ];

    /**
     * The portrait fields, by WordPress key: the handle, the container and the description.
     *
     * @var array<string, array{string, string, string}>
     */
    public const array PORTRAITS = [
        '_thumbnail_id' => ['portrait', 'portraits', 'portrait'],
        'physician_image_wide' => ['portrait_wide', 'portraits_wide', 'wide portrait'],
    ];

    /**
     * The entry made by hand for the provider being imported, if there is one (#1303).
     */
    private ?Entry $handMade = null;

    /**
     * Create the creator.
     *
     * @param  ProviderFieldMapper  $fieldMapper  Maps the plain values
     * @param  ProviderTermMapper  $termMapper  Maps the term fields
     * @param  ProviderRepeaterMapper  $repeaterMapper  Maps the repeaters and Google Business Profile values
     * @param  ProviderEducationMapper  $educationMapper  Maps the education and training
     * @param  ProviderTitleMapper  $titleMapper  Maps the faculty and leadership titles
     * @param  ProviderPublicationMapper  $publicationMapper  Maps the PubMed values
     * @param  ProviderContactMapper  $contactMapper  Maps the contact information
     * @param  ProviderResidentMapper  $residentMapper  Maps a resident's profile group
     * @param  ProviderCertificationMapper  $certificationMapper  Maps the board certifications
     * @param  ProviderRecognitionMapper  $recognitionMapper  Maps the recognition lists
     * @param  ProviderRelationshipMapper  $relationshipMapper  Maps the links to other Find-a-Doc posts
     * @param  ProviderCertifyingBodyReport  $certifyingBodyReport  Lists the certifying bodies the host does not have
     * @param  ProviderTraineeTypeMapper  $traineeTypeMapper  Maps the trainee type
     * @param  ProviderPodcastSpeakers  $podcastSpeakers  Adds the podcast speaker mapping rows
     * @param  ExistingPeople  $existingPeople  Finds the entries made by hand for the same people
     */
    public function __construct(
        private readonly ProviderFieldMapper $fieldMapper = new ProviderFieldMapper,
        private readonly ProviderTermMapper $termMapper = new ProviderTermMapper,
        private readonly ProviderRepeaterMapper $repeaterMapper = new ProviderRepeaterMapper,
        private readonly ProviderEducationMapper $educationMapper = new ProviderEducationMapper,
        private readonly ProviderTitleMapper $titleMapper = new ProviderTitleMapper,
        private readonly ProviderPublicationMapper $publicationMapper = new ProviderPublicationMapper,
        private readonly ProviderContactMapper $contactMapper = new ProviderContactMapper,
        private readonly ProviderResidentMapper $residentMapper = new ProviderResidentMapper,
        private readonly ProviderCertificationMapper $certificationMapper = new ProviderCertificationMapper,
        private readonly ProviderRecognitionMapper $recognitionMapper = new ProviderRecognitionMapper,
        private readonly ProviderRelationshipMapper $relationshipMapper = new ProviderRelationshipMapper,
        private readonly ProviderCertifyingBodyReport $certifyingBodyReport = new ProviderCertifyingBodyReport,
        private readonly ProviderTraineeTypeMapper $traineeTypeMapper = new ProviderTraineeTypeMapper,
        private readonly ProviderPodcastSpeakers $podcastSpeakers = new ProviderPodcastSpeakers,
        private readonly ExistingPeople $existingPeople = new ExistingPeople
    ) {}

    /**
     * Create entries for every provider in the export.
     *
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle (`people`)
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output interface for progress logging
     * @param  MetadataMapper  $metadataMapper  Unused; the blueprint's SEO fields are not mapped here
     * @param  ContentProcessor  $contentProcessor  Converts rich text to Bard
     * @param  array<int|string, mixed>|null  $minervaKbSettings  Unused; part of the shared signature
     * @return array<int|string, mixed> The page data recorded for each saved provider
     */
    public function createEntries(
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        MetadataMapper $metadataMapper,
        ContentProcessor $contentProcessor,
        ?array $minervaKbSettings = null
    ): array {
        // Open a streaming parser spanning every part of the export
        $xmlStreamParser = ContentStreamFactory::open(
            $xmlParser,
            'ProviderEntryCreator::createEntries'
        );

        // Read the slugs the export sets, for the items that carry none (#894). People are
        // imported into the same collection, so a provider keeps off their slugs too (#987)
        $this->readExportSlugs($xmlStreamParser, self::POST_TYPE, ...PeopleEntryCreator::POST_TYPES);

        // Import each provider
        foreach (ImportProgress::track($output, self::POST_TYPE, $xmlStreamParser->streamItems(self::POST_TYPE), static fn (): int => $xmlStreamParser->countItems(self::POST_TYPE)) as $provider) {
            $this->importProvider(
                $provider,
                $site,
                $collectionHandle,
                $xmlParser,
                $assetImporter,
                $output,
                $contentProcessor
            );

            // Release the provider before the next one in this long-running loop
            unset($provider);

            // Memory only; nothing observable depends on when cycles are collected
            // @pest-mutate-ignore: RemoveFunctionCall
            gc_collect_cycles();
        }

        // Add the podcast speaker mapping rows in one step, now that every provider is saved (#1265)
        $this->writePodcastSpeakers($site, $output);

        // Report the export's certifying bodies the host does not have, for an editor to seed (#42)
        foreach ($this->certifyingBodyReport->unmatched($this->exportTerms($xmlParser, 'certifying_body')) as $detail) {
            ImportWarningManager::addWarning('content', 'certifying_bodies_not_matched', ['site' => $site, 'detail' => $detail]);
            $output->writeln("<comment>Certifying body {$detail}; seed it to match.</comment>");
        }

        return $this->pageData;
    }

    /**
     * Import one provider.
     *
     * @param  SimpleXMLElement  $provider  The provider's `<item>` element
     * @param  string  $site  The Statamic site handle
     * @param  string  $collectionHandle  The collection handle
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  ContentProcessor  $contentProcessor  Converts rich text to Bard
     */
    private function importProvider(
        SimpleXMLElement $provider,
        string $site,
        string $collectionHandle,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        ContentProcessor $contentProcessor
    ): void {
        // Read the provider's identity
        $title = HtmlTagStripper::strip(XpathHelper::getStringValue($provider, 'title'));
        $slug = XpathHelper::getStringValue($provider, 'wp:post_name');
        $postId = XpathHelper::getStringValue($provider, 'wp:post_id');

        // Note the post as one the run carries, so a link to it is not read as a link to nothing (#816)
        $this->recordRunPost($collectionHandle, $site, $postId);
        $status = XpathHelper::getStringValue($provider, 'wp:status');
        $menuOrder = (int) XpathHelper::getStringValue($provider, 'wp:menu_order', '0');
        $postDate = $this->extractPostDateString($provider);
        $link = XpathHelper::getStringValue($provider, 'link');
        // A term field without postmeta gets the attached terms, as WordPress shows them (#1333)
        $attached = ProviderAttachedTerms::fill(
            $this->postMeta($provider),
            $this->categories($provider),
            fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy)
        );
        $meta = $attached['meta'];
        ProcessingContext::setWordPressPageLink($link);

        // Generate the entry slug and id
        [$entrySlug, $entryId] = $this->generateSlugAndId(
            $this->slugForItem($collectionHandle, $site, $slug, $postId, $title),
            $postId,
            $title
        );

        // Map the plain values
        $fields = $this->fieldMapper->map($meta);

        // Find the entry an earlier import wrote, or the one a person made by hand (#1303)
        $source = WordPressSource::forItem($xmlParser->getBaseBlogUrl(), $provider);
        $this->handMade = null;
        $existing = $this->findExistingEntry($collectionHandle, $site, $entryId, $entrySlug);

        if (! $existing instanceof Entry && $this->entryOverwriteBehavior !== 'Create an additional file') {
            $match = $this->existingPeople->find($collectionHandle, $site, $source[WordPressSource::KEY] ?? null, $fields['data']['npi'] ?? null, $link);
            $existing = $match['entry'];
            $this->handMade = $match['entry'];

            if ($match['conflict'] !== null) {
                $this->report('provider_person_not_matched', '', [$match['conflict']], $site, $postId, $title, $output);
            }
        }

        // The entry made by hand keeps its address
        if ($this->handMade instanceof Entry) {
            $handMadeSlug = $this->handMade->slug();
            $entrySlug = \is_string($handMadeSlug) ? $handMadeSlug : $entrySlug;
        }

        // Honor "Skip matching files"
        if ($existing instanceof Entry && $this->entryOverwriteBehavior === 'Skip matching files') {
            LinkProcessor::registerUrlMapping($link, $postId);
            $this->addPageData($postId, $entryId, '0', $menuOrder, $title, $link, $existing);
            $output->writeln("<comment>Skipped entry '$entrySlug' as it already exists.</comment>");
            $this->reportSharedSlug($existing, $site, $postId, $title, $output);

            return;
        }

        $output->writeln("Processing provider '$entrySlug'...");

        // Map the term fields, the repeaters and the portraits
        $terms = $this->termMapper->map(
            $meta,
            fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy),
            fn (string $taxonomy, string $metaKey): array => $this->exportTermMeta($xmlParser, $taxonomy, $metaKey),
            $collectionHandle
        );
        // A chair in the academic admin titles is written with the awards (#1088)
        $titles = $this->titleMapper->map($meta, fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy), $status === 'publish');
        $repeaters = $this->repeaterMapper->map($meta, $titles['chairs']);
        $credentials = $terms['data']['credentials'] ?? [];
        $education = $this->educationMapper->map(
            $meta,
            fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy),
            \is_array($credentials) ? $credentials : []
        );
        $resident = $this->residentMapper->map($meta, fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy));
        $traineeType = $this->traineeTypeMapper->map($meta);
        $publications = $this->publicationMapper->map($meta);
        $contact = $this->contactMapper->map($meta);
        $certifications = $this->certificationMapper->map($meta, fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy));
        $recognitions = $this->recognitionMapper->map($meta, fn (string $taxonomy): array => $this->exportTerms($xmlParser, $taxonomy));
        // The linked posts' entries are on the site the run targets, not the one the provider is written to (#891)
        $linkSite = $this->runSite ?? $site;
        $relationships = $this->relationshipMapper->map($meta, $linkSite);
        $portraits = $this->portraits($meta, $site, $xmlParser, $assetImporter, $output, $link);

        // Leave out each Workday id another entry already holds (#78)
        $workday = WorkdayIds::claimIn($fields['data'], $collectionHandle, $this->idTheSaveWillUse($existing, $entryId));

        $data = [
            'blueprint' => self::BLUEPRINT,
            'id' => $entryId,
            'title' => $title,
            ...$workday['data'],
            ...$terms['data'],
            ...$repeaters['data'],
            ...$education['data'],
            ...$titles['data'],
            ...$publications['data'],
            ...$contact['data'],
            ...$resident['data'],
            ...$traineeType['data'],
            ...$certifications['data'],
            ...$recognitions['data'],
            ...$relationships['data'],
            ...$portraits['data'],
            'original_wordpress_url' => $link,
            // The author key the migration redirect generator reads (wordpress-importer-archive#446)
            ...XpathHelper::extractMigrationRedirectMetadata($provider),
            // The WordPress post this entry came from, named with its site (#928)
            ...$source,
            // The posts it names, to tell its own links from the other side's (#1283)
            ...SharedRelationships::stamp($meta, ProviderRelationshipMapper::RELATIONSHIPS),
        ];

        // Write the memberships as grid rows, each keeping the level an editor chose (#1331)
        $organizations = $terms['data'][ProviderMembershipRows::FIELD] ?? [];

        if (\is_array($organizations) && $organizations !== []) {
            $data[ProviderMembershipRows::FIELD] = ProviderMembershipRows::make($organizations, $existing?->get(ProviderMembershipRows::FIELD));
        }

        // Answer the credentials question: yes beside mapped credentials, and an editor's no kept when
        // WordPress has none, since the owned fields below are otherwise cleared (#1165)
        if (($data['credentials'] ?? []) !== []) {
            $data[self::CREDENTIALS_QUERY_FIELD] = true;
        } elseif ($existing?->get(self::CREDENTIALS_QUERY_FIELD) === false) {
            $data[self::CREDENTIALS_QUERY_FIELD] = false;
        }

        // A published provider is a regular UAMS employee (#1300) in a clinical role, giving direct
        // patient care (#1309), whatever the mappers set
        if ($status === 'publish') {
            $data = [...$data, ...self::employment($existing, $this->handMade instanceof Entry), 'clinical_role_query' => true, 'direct_patient_care_query' => true];
        }

        // The visibility level notes for an editor, if any
        $visibilityNotes = [];

        // An inactive provider is not a UAMS worker and has no profile page, whatever the mappers set
        if ($status === self::INACTIVE_STATUS) {
            $data['uams_worker_query'] = false;
            $data[self::VISIBILITY_FIELD] = self::inactiveVisibility($existing);
            // Read by `aether-people` v0.26.0 and earlier, which have no visibility level; without it a
            // site on those releases gives the provider a profile page. Drop it once no site runs them (#1158)
            $data['profile_page_query'] = false;
        } elseif (\in_array($storedVisibility = $existing?->get(self::VISIBILITY_FIELD), self::VISIBILITY_LEVELS, true)) {
            // An active provider keeps the level an editor chose, since WordPress has none (#1173)
            $data[self::VISIBILITY_FIELD] = $storedVisibility;

            // A provider an earlier run imported as inactive keeps `listed`, which that run wrote, so an
            // editor is told the provider is active again and has no profile page until the level changes
            if ($storedVisibility === self::LISTED_VISIBILITY && $existing->get('uams_worker_query') === false) {
                $visibilityNotes[] = self::VISIBILITY_FIELD.": active again after an import as inactive; kept at 'listed', so the provider has no profile page until an editor sets the level";
            }
        }

        // Convert each rich-text value to Bard, except where an entry made by hand holds its own: the
        // links the conversion holds back would otherwise be written into that text (#1303)
        foreach ($fields['richText'] as $handle => $html) {
            if ($this->handMade instanceof Entry && HandMadePerson::holds($this->handMade, $handle)) {
                continue;
            }

            $content = $this->toBard($html, $handle, 'provider', $site, $assetImporter, $output, $xmlParser, $title, $postId, $link, $data, $collectionHandle, $entrySlug, $entryId, $contentProcessor);

            if ($content !== null) {
                $data[$handle] = $content;
            }
        }

        // Write each owned field with no value as null, so an overwrite clears it, including the
        // question about credentials unless an editor answered no (#1195)
        foreach ([...self::OWNED_FIELDS, self::CREDENTIALS_QUERY_FIELD] as $field) {
            $data[$field] ??= null;
        }

        // The status an entry made by hand has stays, and an editor is told when WordPress publishes the provider
        $published = $this->handMade instanceof Entry ? $this->handMade->published() === true : $status === 'publish';

        if (! $published && $status === 'publish') {
            $visibilityNotes[] = 'the entry was made by hand and is not published; WordPress publishes the provider';
        }

        // Report every value left out, and every value to check
        $this->report('provider_values_not_imported', '; not imported', [...$fields['unreadable'], ...$workday['held'], ...$attached['unreadable'], ...$terms['unreadable'], ...$repeaters['unreadable'], ...$education['unreadable'], ...$titles['unreadable'], ...$publications['unreadable'], ...$contact['unreadable'], ...$resident['unreadable'], ...$traineeType['unreadable'], ...$certifications['unreadable'], ...$recognitions['unreadable'], ...$relationships['unreadable'], ...$portraits['unreadable']], $site, $postId, $title, $output);

        // Leave each link to a post no entry carries to the final pass, which reports it (#816).
        // That pass runs for the site the run targets, so the links are held under it (#891)
        $this->holdUnresolvedLinks('provider_values_not_imported', $collectionHandle, $linkSite, $postId, $title, $relationships['missing']);
        $this->report('provider_values_to_check', '', [...$fields['notes'], ...$terms['notes'], ...$repeaters['notes'], ...$education['notes'], ...$titles['notes'], ...$visibilityNotes], $site, $postId, $title, $output);

        // Record when WordPress last modified the provider
        $this->addUpdatedAtField(
            $data,
            $provider,
            'ProviderEntryCreator::importProvider'
        );

        // An entry made by hand keeps each value it holds (#1303)
        if ($this->handMade instanceof Entry) {
            $data = HandMadePerson::merge($this->handMade, $data);
            $output->writeln("Filling in the entry '{$entrySlug}', which was made by hand for this provider.");
        }

        // Keep what the entry holds about the name that WordPress has no field for (#1424)
        $data = HeldNameParts::keep($data, $existing);

        // Add the nickname a middle name held, unless the entry has its own (#1390)
        $data = QuotedNickname::add($data, $fields['nickname']);

        // Register the provider's URL for internal link resolution
        LinkProcessor::registerUrlMapping($link, $postId);

        // Save, published only when the provider is published in WordPress
        $entry = $this->saveEntry(
            $collectionHandle,
            $site,
            $entrySlug,
            $data,
            $output,
            null,
            $published,
            $postDate
        );

        if ($entry instanceof Entry) {
            $this->reportSharedSlug($entry, $site, $postId, $title, $output);

            // Record the Workday ids the saved entry holds (#78)
            WorkdayIds::hold($collectionHandle, $entry->id(), $entry->get(WorkdayIds::GROUP));

            // Collect the podcast guest names, whatever status the provider is saved in (#1265)
            $guestNames = $entry->get('podcast_guest_name_uams_health_talk');
            $savedId = $entry->id();

            if (\is_string($guestNames) && \is_string($savedId)) {
                $this->podcastSpeakers->collect($guestNames, $savedId, $postId, $title);
            }

            $this->addPageData(
                $postId,
                $entryId,
                '0',
                $menuOrder,
                $title !== '' ? $title : 'Untitled '.self::ITEM_LABEL,
                $link,
                $entry
            );
        }
    }

    /**
     * Find the entry the provider updates: the one an import wrote, or the one made by hand (#1303).
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $site  The site handle
     * @param  string  $entryId  The entry ID to check
     * @param  string  $entrySlug  The entry slug to check
     * @return ?Entry The entry, or null when there is none
     */
    protected function findExistingEntry(
        string $collectionHandle,
        string $site,
        string $entryId,
        string $entrySlug
    ): ?Entry {
        return $this->handMade ?? parent::findExistingEntry($collectionHandle, $site, $entryId, $entrySlug);
    }

    /**
     * Report a provider whose slug an entry made in the Control Panel also holds (#1302).
     *
     * @param  Entry  $entry  The provider's entry
     * @param  string  $site  The Statamic site handle, for the report
     * @param  string  $postId  The WordPress post id
     * @param  string  $title  The provider's title
     * @param  OutputInterface  $output  Console output
     */
    private function reportSharedSlug(
        Entry $entry,
        string $site,
        string $postId,
        string $title,
        OutputInterface $output
    ): void {
        $holder = HandMadeSlugHolder::find($entry);

        if ($holder instanceof Entry) {
            $this->report('provider_slug_shared', '', [HandMadeSlugHolder::describe($entry, $holder)], $site, $postId, $title, $output);
        }
    }

    /**
     * The worker fields of a published provider: a regular UAMS employee, except where the entry says otherwise (#1300).
     *
     * This import never writes another answer to a published entry, so one that is stored is taken as
     * Workday's or an administrator's. An unpublished entry can hold what an import wrote for an inactive
     * provider, so only its employee subtype is kept, which no import writes for one. An entry made by
     * hand keeps what it holds, published or not, so its answers decide what is filled in beside them (#1303).
     *
     * @param  ?Entry  $existing  The entry the import overwrites, if any
     * @param  bool  $handMade  Whether a person made that entry by hand
     * @return array{uams_worker_query: mixed, uams_worker_subtype: mixed, uams_employee_subtype: mixed} The fields
     */
    private static function employment(?Entry $existing, bool $handMade): array
    {
        $stated = $handMade || $existing?->published() === true ? $existing : null;
        $worker = $stated?->get('uams_worker_query') ?? true;
        $subtype = $stated?->get('uams_worker_subtype') ?? ($worker === true ? 'employee' : null);

        return [
            'uams_worker_query' => $worker,
            'uams_worker_subtype' => $subtype,
            'uams_employee_subtype' => $existing?->get('uams_employee_subtype') ?? ($worker === true && $subtype === 'employee' ? 'regular' : null),
        ];
    }

    /**
     * Write the podcast speaker mapping rows of the saved providers, and report what happened (#1265).
     *
     * @param  string  $site  The Statamic site handle, for the report
     * @param  OutputInterface  $output  Console output
     */
    private function writePodcastSpeakers(
        string $site,
        OutputInterface $output
    ): void {
        $result = $this->podcastSpeakers->write();

        // Report rows that had nowhere to go, or that the site refused
        if ($result['problem'] !== null) {
            ImportWarningManager::addWarning('content', 'podcast_speaker_mappings_not_written', ['site' => $site, 'detail' => $result['problem']]);
            $output->writeln("<comment>{$result['problem']}.</comment>");
        }

        // Report each name another person already holds
        foreach ($result['conflicts'] as $conflict) {
            $this->report('provider_values_to_check', '', [$conflict['detail']], $site, $conflict['postId'], $conflict['title'], $output);
        }

        if ($result['added'] + $result['mapped'] > 0) {
            $output->writeln("Podcast speaker mappings: {$result['added']} added, {$result['mapped']} unmapped row(s) set to the imported person.");
        }
    }

    /**
     * The visibility level an inactive provider is written at: `listed`, or the level its entry
     * already stores when that hides the person further (#1158).
     *
     * The import always writes the level of an inactive provider, so a level kept here is one it writes back.
     *
     * @param  Entry|null  $existing  The provider's entry from an earlier run, if any
     * @return string The visibility level
     */
    private static function inactiveVisibility(
        ?Entry $existing
    ): string {
        $stored = $existing?->get(self::VISIBILITY_FIELD);

        return \in_array($stored, self::MORE_HIDDEN_VISIBILITY, true) ? $stored : self::LISTED_VISIBILITY;
    }

    /**
     * Import a provider's headshot and wide image.
     *
     * @param  array<string, string>  $meta  The provider's postmeta, one value per key
     * @param  string  $site  The Statamic site handle
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  string  $link  The provider's WordPress URL, for log context
     * @return array{data: array<string, string>, unreadable: list<string>} The portrait fields, and a description of each image left out
     */
    private function portraits(
        array $meta,
        string $site,
        XmlParser $xmlParser,
        AssetImporter $assetImporter,
        OutputInterface $output,
        string $link
    ): array {
        $data = [];
        $unreadable = [];

        foreach (self::PORTRAITS as $key => [$handle, $container, $description]) {
            $id = trim($meta[$key] ?? '');

            if ($id === '' || $id === '0') {
                continue;
            }

            $path = FileProcessor::importFileFromAttachmentWithDisabledUploadHandling(
                $id,
                $xmlParser->getAttachments(),
                $site,
                $assetImporter,
                $output,
                $container,
                $description,
                'ProviderEntryCreator::portraits',
                $link
            );

            if ($path === null || $path === '') {
                $unreadable[] = "{$description}: attachment {$id} was not imported";

                continue;
            }

            $data[$handle] = $path;
        }

        return ['data' => $data, 'unreadable' => $unreadable];
    }

    /**
     * Indicates whether this content type uses ShowPeople functionality.
     *
     * @return bool Always false; providers carry no ShowPeople shortcodes
     */
    public function hasShowPeople(): bool
    {
        return false;
    }

    /**
     * Get the post categories this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; providers carry no categories
     */
    public function getPostCategories(): array
    {
        return [];
    }

    /**
     * Get the post tags this creator recorded.
     *
     * @return array<int|string, mixed> Always empty; providers carry no tags
     */
    public function getPostTags(): array
    {
        return [];
    }

    /**
     * Validate the taxonomies this creator writes.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $site  The Statamic site handle
     * @param  OutputInterface  $output  Console output
     */
    public function validateTaxonomies(
        string $collectionHandle,
        string $site,
        OutputInterface $output
    ): void {
        // Providers write no taxonomy terms yet
    }
}
