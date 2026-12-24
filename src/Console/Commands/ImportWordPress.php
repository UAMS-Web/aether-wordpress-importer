<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands;

use App\Services\BardContentSanitizer;
use Illuminate\Console\Command;
use Illuminate\Console\Events\CommandFinished;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Context;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Statamic\Facades\Collection;
use Statamic\Facades\Entry;
use Statamic\Facades\Stache;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ChecksImportMemory;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\DesignatesDepartmentHubPage;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\FinishesImportRun;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\GatesImportContentTypes;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportGate;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportsBuildingFacilities;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportsContentTypeDestinations;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportsFindADocSettings;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportsParkingFacilities;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ImportWordPressMappings;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\PreparesImportRun;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\PreparesImportSite;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ReportsEmbeddedFormOrigins;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ReportsImportResults;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\ScansImportContent;
use UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns\SourcesImportFromApi;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\DeferredProcessingCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Creators\KbEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormPluginCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\GlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\MaterializationScope;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\RevisionParents;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Navigation\NavigationMenuImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\SplitExportPartLocator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\ContentTypeSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\FormidableFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\NinjaFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\MinervaKbSettings\Loader as MinervaKbSettingsLoader;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\MinervaKbSettings\Selector as MinervaKbSettingsSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\NavigationMenuSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\SiteSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\TaxonomyOverwriteBehaviorSelector;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Traits\HasPromptsSupport;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Traits\HasQuestionHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ReusableBlocks\ReusableBlockCoordinator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Structures\TreeBuilder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\AssetReferenceUpdates;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\CollectionStructureManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentRoot;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DatalessEntrySweeper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LinkProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SearchIndexUpdates;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SiteResolver;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\StacheRebuildGuard;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VerificationWorkspace;

use function Laravel\Prompts\confirm;
use function Laravel\Prompts\select;

/**
 * Imports WordPress content from an XML export file into Statamic.
 *
 * This command orchestrates the WordPress import process by parsing the XML file,
 * checking for supported content types, prompting the user for import options,
 * and creating Statamic entries or global sets. It scans selected content types
 * for Classic blocks, alerts the user if found, and offers an option to stop or
 * continue with a note. It delegates specific tasks to service classes for
 * separation of concerns.
 *
 * Default assumptions for content type mappings:
 *   - 'page' -> Pages Collection ('pages')
 *   - 'post' -> Posts Collection ('post')
 *   - 'uamspeople' -> People Collection ('people')
 *   - 'redirect_rule' -> Redirects Global Set ('redirects')
 *   - 'tablepress_table' -> Tables Collection ('tables')
 *   - 'kb' -> Knowledge Base Articles Collection ('knowledge_bases')
 *   - 'logo-list-item' -> Logo List Items Collection ('logo_list_items')
 *   - 'advert' -> Classifieds Collection ('classifieds')
 *   - 'location' -> Clinical Locations Collection ('clinical_locations')
 *   - 'condition' -> Clinical Conditions Collection ('clinical_conditions')
 *   - 'provider' -> People Collection ('people')
 *   - 'clinical-resource' -> Clinical Resources Collection ('clinical_resources')
 *   - 'expertise' -> Clinical Expertise Collection ('clinical_expertise')
 *   - 'treatment' -> Clinical Services Collection ('clinical_services')
 *
 * After selecting a content type, it prompts to confirm the default destination
 * if applicable, auto-setting subsequent responses. If declined or unmapped, it
 * falls back to the full workflow.
 *
 * Note: This command checks for supported content types before prompting for a
 * site, exiting early if none are found. It handles enabling the target
 * collection or global set (e.g., 'pages' or 'redirects') for the selected site
 * during setup, including user prompts. Post-parsing enabling of additional
 * collections/taxonomies (e.g., 'people', 'people_group', 'region') due to
 * shortcodes like 'show-people' or blocks like 'wp:acf/fad-providers' is managed
 * by SiteConfigurator.php. After each cycle, it prompts to import more content,
 * looping if desired.
 *
 * Usage:
 * php artisan cache:clear && php artisan statamic:import:wordpress /path/to/export.xml
 *
 * The command automatically analyzes content item sizes and suggests memory
 * limits for large individual posts/pages that might cause memory exhaustion.
 *
 * While debugging, you can also clear the contents of `laravel.log` as part of
 * the command with this usage:
 *   - Windows environment:
 *     php artisan cache:clear && echo. > storage\logs\laravel.log && php -d memory_limit=1024M artisan statamic:import:wordpress /path/to/export.xml
 *   - Mac environment:
 *     php artisan cache:clear && > storage/logs/laravel.log && php -d memory_limit=1024M artisan statamic:import:wordpress /path/to/export.xml
 */
class ImportWordPress extends Command
{
    /**
     * Include the ChecksImportMemory trait for the export parsing and the memory limit check (#546).
     */
    use ChecksImportMemory;

    /**
     * Include the DesignatesDepartmentHubPage trait for the news page designated from the WordPress posts page (#68).
     */
    use DesignatesDepartmentHubPage;

    /**
     * Include the FinishesImportRun trait for the passes that follow the content types and the report of the run.
     */
    use FinishesImportRun;

    /**
     * Include the GatesImportContentTypes trait for the checks a content type passes before it is written.
     */
    use GatesImportContentTypes;

    /**
     * Include the HasPromptsSupport trait to provide platform detection for Laravel
     * Prompts support.
     */
    use HasPromptsSupport;

    /**
     * Include the HasQuestionHelper trait to provide centralized question handling.
     */
    use HasQuestionHelper;

    /**
     * Include the ImportsBuildingFacilities trait for the Find-a-Doc buildings read from the migration API (#55).
     */
    use ImportsBuildingFacilities;

    /**
     * Include the ImportsContentTypeDestinations trait for writing one content type to its destination.
     */
    use ImportsContentTypeDestinations;

    /**
     * Include the ImportsFindADocSettings trait for the Find-a-Doc ontology removal rules read from the migration API (#71).
     */
    use ImportsFindADocSettings;

    /**
     * Include the ImportsParkingFacilities trait for the Find-a-Doc parking facilities read from the migration API (#56).
     */
    use ImportsParkingFacilities;

    /**
     * Include the ImportWordPressMappings trait for the content type, taxonomy and handle mapping tables (#546).
     */
    use ImportWordPressMappings;

    /**
     * Include the PreparesImportRun trait for the steps that ready a run before its content types are chosen.
     */
    use PreparesImportRun;

    /**
     * Include the PreparesImportSite trait for the site, navigation and department organization setup (#546).
     */
    use PreparesImportSite;

    /**
     * Include the ReportsEmbeddedFormOrigins trait for the report of the Embedded Form origins the pages need (#732).
     */
    use ReportsEmbeddedFormOrigins;

    /**
     * Include the ReportsImportResults trait for the Bard sanitization and the content size report (#546).
     */
    use ReportsImportResults;

    /**
     * Include the ScansImportContent trait for the scans for content the import cannot carry (#546).
     */
    use ScansImportContent;

    /**
     * Include the SourcesImportFromApi trait for the migration API materialization and its reports (#546).
     */
    use SourcesImportFromApi;

    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'statamic:import:wordpress {file? : The path to the WordPress XML export file, or the directory to materialize into when --source=api}
        {--source=wxr : Where content comes from: wxr (a local export file) or api (the migration API)}
        {--site= : The network site id to read, when --source=api. A positive whole number; the run is refused if it is anything else}
        {--statamic-site= : The Statamic site handle to import into, supplying without a prompt what the run would otherwise ask for. A handle that is not configured is refused before anything is written. Providers, people showcase and team showcase posts, and building and parking facilities, always go to the default site, whatever this names}
        {--modified-after= : Only read posts modified after this timestamp, when --source=api. YYYY-MM-DD, "YYYY-MM-DD HH:MM" (GMT, seconds optional), or ISO 8601; anything else is refused by the API}
        {--network= : The network WordPress address to read, when --source=api. An absolute https:// URL, supplying without a prompt what the run would otherwise ask for. Required by --key-from-stdin}
        {--key-from-stdin : Read that network\'s migration API key from the first line of standard input rather than asking for it, so an API-sourced run needs no terminal. Requires --network}
        {--unsupported-content=abort : Non-interactive policy for content containing unsupported blocks (Classic, Freeform, Details) or KB entries without topics: abort|skip|import}
        {--content-type= : The single content type to import, for an unattended run. Without it a non-interactive run imports the first supported type and reports the rest as untouched, exiting non-zero}
        {--minerva-generation= : The MinervaKB generation this site runs, v1 or v2, when --source=api, as read from the network plugins page. Needed only where the migration API serves no plugin header naming the generation and both generations\' settings rows are served, which is otherwise refused. A declaration the header contradicts is refused}
        {--verify : Run the whole import against a temporary copy of the content and assets, print the same counts, and leave the application\'s own directories unchanged}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Imports content from a WordPress XML export into Statamic';

    /**
     * Default content type to destination mappings.
     *
     * @var array<string, array{type: string, handle: string, name: string}>
     */
    protected array $defaultMappings;

    /**
     * Create a new command instance with its dependencies.
     *
     * @param  XmlParser  $xmlParser  Service for parsing WordPress XML files
     * @param  SiteSelector  $siteSelector  Service for selecting the target site
     * @param  ContentTypeSelector  $contentTypeSelector  Service for selecting the content type
     * @param  TaxonomyOverwriteBehaviorSelector  $taxonomyOverwriteBehaviorSelector  Service for selecting taxonomy overwrite behavior
     * @param  MinervaKbSettingsSelector  $minervaKbSettingsSelector  Service for selecting MinervaKB settings
     * @param  MinervaKbSettingsLoader  $minervaKbSettingsLoader  Loader whose source this command configures
     * @param  GravityFormsLoader  $gravityFormsLoader  Gravity Forms sourcing seam, whose source this command configures
     * @param  NinjaFormsLoader  $ninjaFormsLoader  Ninja Forms sourcing seam, whose source this command configures
     * @param  FormidableFormsLoader  $formidableFormsLoader  Formidable Forms sourcing seam, whose source this command configures
     * @param  EntryCreator  $entryCreator  Service for creating Statamic entries
     * @param  GlobalCreator  $globalCreator  Service for creating/modifying Statamic global sets
     * @param  TreeBuilder  $treeBuilder  Service for building collection trees
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  KbEntryCreator  $kbEntryCreator  The KbEntryCreator instance
     * @param  FormPluginCoordinator  $formPluginCoordinator  The FormPluginCoordinator instance
     * @param  SiteManager  $siteManager  The SiteManager instance
     * @param  NavigationMenuSelector  $navigationMenuSelector  The NavigationMenuSelector instance
     * @param  NavigationMenuImporter  $navigationMenuImporter  The NavigationMenuImporter instance
     * @param  ReusableBlockCoordinator  $reusableBlockCoordinator  The ReusableBlockCoordinator instance
     * @param  CollectionStructureManager  $collectionStructureManager  The CollectionStructureManager instance
     * @param  DeferredProcessingCoordinator  $deferredProcessingCoordinator  The DeferredProcessingCoordinator instance
     * @param  BardContentSanitizer  $bardContentSanitizer  The Bard content sanitizer service instance
     */
    public function __construct(
        protected XmlParser $xmlParser,
        protected SiteSelector $siteSelector,
        protected ContentTypeSelector $contentTypeSelector,
        protected TaxonomyOverwriteBehaviorSelector $taxonomyOverwriteBehaviorSelector,
        protected MinervaKbSettingsSelector $minervaKbSettingsSelector,
        protected MinervaKbSettingsLoader $minervaKbSettingsLoader,
        protected EntryCreator $entryCreator,
        protected GlobalCreator $globalCreator,
        protected TreeBuilder $treeBuilder,
        protected AssetImporter $assetImporter,
        protected KbEntryCreator $kbEntryCreator,
        protected FormPluginCoordinator $formPluginCoordinator,
        protected SiteManager $siteManager,
        protected NavigationMenuSelector $navigationMenuSelector,
        protected NavigationMenuImporter $navigationMenuImporter,
        protected ReusableBlockCoordinator $reusableBlockCoordinator,
        protected CollectionStructureManager $collectionStructureManager,
        protected DeferredProcessingCoordinator $deferredProcessingCoordinator,
        BardContentSanitizer $bardContentSanitizer,
        protected GravityFormsLoader $gravityFormsLoader,
        protected NinjaFormsLoader $ninjaFormsLoader,
        protected FormidableFormsLoader $formidableFormsLoader
    ) {
        parent::__construct();
        $this->bardContentSanitizer = $bardContentSanitizer;

        // Initialize default mappings from static method
        $this->defaultMappings = self::getDefaultMappings();

        // Set form plugin coordinator on EntryCreator for post-processing
        $this->entryCreator->setFormPluginCoordinator($this->formPluginCoordinator);

        // Set reusable block coordinator on EntryCreator for post-processing
        $this->entryCreator->setReusableBlockCoordinator($this->reusableBlockCoordinator);

        // Set deferred processing coordinator on EntryCreator for post-processing
        $this->entryCreator->setDeferredProcessingCoordinator(
            $this->deferredProcessingCoordinator
        );

        // Set site manager on dependent services
        $this->entryCreator->setSiteManager($this->siteManager);
    }

    /**
     * When this run began, as a Unix timestamp with microseconds.
     *
     * Bounds the dataless-entry sweep to files this run produced (wordpress-importer-archive#1160).
     */
    // Every run sets this before the sweep reads it, and any default predates every file, so
    // a default of 1.0 or -1.0 sweeps exactly what 0.0 does.
    // @pest-mutate-ignore: IncrementFloat, DecrementFloat
    private float $runStartedAt = 0.0;

    /**
     * Whether this command is running an import, so a command that finishes inside it
     * hands Laravel Prompts back (#228).
     */
    // Only the listener runImportForParts() registers reads this, and that method sets it to
    // true before any command can finish, so the starting value is never read.
    // @pest-mutate-ignore: FalseToTrue
    private bool $importing = false;

    /**
     * How existing terms, term-built entries and facilities are handled, once the run has asked (#819).
     */
    private ?string $taxonomyOverwriteChoice = null;

    /**
     * How existing terms are handled in this run.
     *
     * Asked when the run first has terms or facilities to import, and only then: the facilities
     * come from terms and are written ahead of the content types, and a site's terms are
     * written once per run, so one answer covers the run.
     */
    private function taxonomyOverwriteChoice(): string
    {
        return $this->taxonomyOverwriteChoice ??= $this->taxonomyOverwriteBehaviorSelector->select(
            $this->input,
            $this->output,
            $this
        );
    }

    /**
     * Whether an existing facility is overwritten in this run.
     */
    private function overwritesTerms(): bool
    {
        return $this->taxonomyOverwriteChoice() === 'Overwrite matching terms';
    }

    /**
     * Remove entry files this run materialized with no data in them, and report them.
     *
     * **The defect this answers wrote into a site the run never named** — 37 `knowledge_bases`
     * entries into a site with no content on disk, inside 70 milliseconds, each carrying an `id`
     * and a `blueprint` and nothing else. Nothing in the output, the summary or the log mentioned
     * them, and the host app rejects every one: saving a `knowledge_bases` entry with no Topic
     * parent throws from its own validation listener. So a run invented content that had never
     * existed, in a shape the app considers invalid.
     *
     * Because it writes into a site the run does not know about, the sweep cannot be scoped by
     * collection or site. It is scoped by **time** instead: only files written since this run
     * began. That bound is what keeps a delete from reaching content the run did not produce.
     *
     * The root comes from `ContentRoot`, never `base_path('content/…')` — the host serves a
     * disposable mirror under `APP_ENV=testing`, and a surface pointed at the wrong one deletes
     * content no run produced.
     */
    private function sweepDatalessEntries(): void
    {
        $removed = DatalessEntrySweeper::sweep(
            ContentRoot::collections(),
            $this->runStartedAt
        );

        if ($removed === []) {
            return;
        }

        foreach ($removed as $entry) {
            // Logged individually, because the collection, site, slug and id are what an operator
            // needs to tell an invented entry from one they were expecting.
            Log::warning(
                'ImportWordPress: removed a dataless entry file this run materialized.',
                $entry
            );

            ImportWarningManager::addWarning(
                'content',
                'dataless_entries_removed',
                $entry
            );
        }

        $this->warn(\sprintf(
            '  - Removed %d dataless entry file(s) this run materialized. See the warning summary.',
            \count($removed)
        ));
    }

    /**
     * Execute the console command.
     *
     * Thin wrapper that runs {@see self::runImport()} with two of Statamic's
     * per-save sweeps disabled for the duration of the import:
     *
     *   - {@see AssetReferenceUpdates}: the importer deletes the existing asset on
     *     each overwrite to force a fresh upload, which fires AssetDeleted and
     *     triggers a full scan of every entry, term, global, and user to null-out
     *     references. That sweep is unnecessary here (the importer rewrites asset
     *     references itself) and crashes on a single term with a null blueprint.
     *   - {@see SearchIndexUpdates}: every term/entry save fires Statamic's search
     *     `UpdateItemIndexes`, which rebuilds the `default` (all-content) index by
     *     scanning every searchable across all sites — ~12s per save. Disabling it
     *     for the run and rebuilding the indexes once at the end (see runImport())
     *     turns hundreds of full rebuilds into a single pass.
     *
     * Both restore their listeners afterwards — even if the import throws — so the
     * changes never leak into other commands sharing the process.
     *
     * The import also runs marked as a bulk write: see {@see self::runMarkedAsBulkWrite()}.
     *
     * @return int Exit code (0 for success, 1 for failure)
     */
    public function handle(): int
    {
        // Stamped before any work so the dataless-entry sweep can bound itself to files this
        // run produced. Anything older predates it and is not this run's to delete (wordpress-importer-archive#1160).
        $this->runStartedAt = \microtime(true);

        $run = fn (): int => AssetReferenceUpdates::withDisabled(
            fn (): int => SearchIndexUpdates::withDisabled(
                fn (): int => $this->runMarkedAsBulkWrite()
            )
        );

        return $this->isVerificationRun() ? $this->runInWorkspace($run) : $run();
    }

    /**
     * Run the import with the process marked as doing a bulk write (#1030).
     *
     * The mark is hidden Laravel context, `bulk_write`, true until the import ends, however
     * it ends. A host app can read it to skip work meant for one editor's save. Laravel
     * carries the context into a job queued meanwhile, so the mark outlasts a job run on the
     * `sync` queue and reaches a worker that runs one later.
     *
     * @return int Exit code (0 for success, 1 for failure)
     */
    private function runMarkedAsBulkWrite(): int
    {
        Context::addHidden('bulk_write', true);

        try {
            return $this->runImport();
        } finally {
            Context::forgetHidden('bulk_write');
        }
    }

    /**
     * Whether this run leaves the application's own directories unchanged (#254).
     */
    private function isVerificationRun(): bool
    {
        return $this->option('verify') === true;
    }

    /**
     * Run the import against a temporary copy of what it writes, removing the copy however
     * the run ends (#254).
     *
     * @param  callable(): int  $run  The import
     * @return int The import's exit code, or 1 when the workspace cannot be set up
     */
    private function runInWorkspace(callable $run): int
    {
        try {
            $workspace = VerificationWorkspace::enter();
        } catch (RuntimeException $runtimeException) {
            $this->error("The verification run was refused: {$runtimeException->getMessage()} Nothing was imported.");

            return 1;
        }

        // The copies are newer than the old stamp, and the sweep bounds itself by it
        $this->runStartedAt = \microtime(true);

        $this->info("Verification run: writing to a temporary copy. This application's content and assets will not change.");

        try {
            return $run();
        } finally {
            if ($workspace->leave()) {
                $this->info('Verification run: the temporary copy was removed.');
            } else {
                $this->warn("Verification run: the temporary copy at '{$workspace->root()}' could not be removed. Delete it by hand.");
            }
        }
    }

    /**
     * The site a content type's entries are written to (#887).
     *
     * A type mapped to a collection whose entries belong to the default site only
     * (`DefaultSiteCollections`, which holds `people` for providers, people showcase and
     * team showcase posts) is written there whatever site the run targets. Every other
     * type is written to the run's site.
     *
     * @param  string  $contentType  The WordPress content type being imported
     * @param  string  $runSite  The site the run targets
     * @return string The site handle to write this type's entries to
     */
    private function siteForContentType(string $contentType, string $runSite): string
    {
        $handle = $this->defaultMappings[$contentType]['handle'] ?? null;

        return \is_string($handle) ? DefaultSiteCollections::for($handle, $runSite) : $runSite;
    }

    /**
     * Resolve and validate the --statamic-site option (#887).
     *
     * Reports an unknown handle, naming the configured ones, so the run can end before
     * anything is written.
     *
     * @return string|false|null The named site handle, null when none was named, or false
     *                           when the named handle is not a configured site
     */
    private function requestedStatamicSite(): string|false|null
    {
        $requested = $this->option('statamic-site');

        // No option, or an empty one, leaves the prompt to choose as before
        if (! \is_string($requested) || \trim($requested) === '') {
            return null;
        }

        $requested = \trim($requested);

        if ($this->siteSelector->validate($requested)) {
            return $requested;
        }

        $configured = $this->siteSelector->availableSiteHandles();
        $this->error(\sprintf(
            "The --statamic-site '%s' is not a configured Statamic site. %s Nothing was imported.",
            $requested,
            $configured === [] ? 'No sites are configured.' : 'Configured sites: '.\implode(', ', $configured).'.'
        ));

        return false;
    }

    /**
     * Resolve and validate the --unsupported-content policy option.
     *
     * @return ?string The validated policy (abort|skip|import), or null when the supplied value is invalid
     */
    private function resolveUnsupportedContentPolicy(): ?string
    {
        // Read the raw option value from the console input
        $policy = $this->option('unsupported-content');

        // Treat a missing value as the default policy, as a bare --unsupported-content gives
        if ($policy === null) {
            return 'abort';
        }

        // Reject non-string values defensively. The console answers a string for an option
        // that takes a value, so this only types it.
        if (! is_string($policy)) {
            // @pest-mutate-ignore: RemoveEarlyReturn
            return null;
        }

        // Accept only the supported policy values. Every value compared is a string, so
        // a loose comparison accepts the same ones.
        // @pest-mutate-ignore: TrueToFalse
        return \in_array($policy, ['abort', 'skip', 'import'], true)
            ? $policy
            : null;
    }

    /**
     * Orchestrate the WordPress import process.
     *
     * Orchestrates the import process by:
     *   1. Validating the XML file path.
     *   2. Checking memory requirements and prompting user if needed.
     *   3. Parsing the XML to analyze content types.
     *   4. Checking for supported content types, exiting if none found.
     *   5. Prompting for site selection if supported content exists.
     *   6. Looping to prompt for content type, scanning for Classic blocks, and
     *      handling user choice.
     *   7. Confirming/enabling default destinations or falling back to full
     *      selection if applicable.
     *   8. Checking/enabling relevant taxonomies (e.g., people_group) for the site.
     *   9. Prompting for overwrite behaviors for the selected collection, assets,
     *      and tables (if TablePress content detected).
     *   10. Importing content and validating taxonomies.
     *   11. Asking to import more, repeating if yes.
     *   12. Clearing the Laravel cache and reporting completion when done.
     *
     * @return int Exit code (0 for success, 1 for failure)
     */
    private function runImport(): int
    {
        // ---
        // Resolve the content source (wordpress-importer-archive#587)
        // ---

        $source = $this->option('source');
        $source = \is_string($source) ? \strtolower($source) : 'wxr';

        if ($source !== 'wxr' && $source !== 'api') {
            $this->error("Unknown --source '{$source}'. Use 'wxr' or 'api'.");

            return 1;
        }

        // Refuse an unknown target site before anything is read or written (#887)
        if ($this->requestedStatamicSite() === false) {
            return 1;
        }

        // A file-sourced run reads MinervaKB settings from the file the operator picks, so a
        // declared generation would decide nothing there. Refused rather than ignored, so an
        // operator who passed it is not left believing it applied (wordpress-importer-archive#1235).
        $minervaGeneration = $this->option('minerva-generation');

        if ($source === 'wxr' && $minervaGeneration !== null && $minervaGeneration !== '') {
            $this->error('The --minerva-generation option applies only with --source=api.');

            return 1;
        }

        // The API source materializes WXR parts and rejoins the file flow below, so every
        // importer subsystem downstream reads real files exactly as it always has.
        if ($source === 'api') {
            // Start the run's warning summary before materializing rather than at the import:
            // the materializer records warnings of its own (what the API does not serve, the
            // posts the cleaner emptied), and clearing at the import discarded every one of
            // them before the summary printed (#611).
            ImportWarningManager::clearWarnings();

            $materialized = $this->materializeFromApi();

            if ($materialized === null) {
                return 1;
            }

            return $this->runImportForParts($materialized, warningsStarted: true);
        }

        // Set the MinervaKB loader's source explicitly rather than relying on it being
        // unset: it is a container singleton, so a previous run in this process would
        // otherwise still be the source (wordpress-importer-archive#586).
        $this->minervaKbSettingsLoader->clearMigrationApiSource();
        $this->navigationMenuSelector->clearMigrationApiSource();
        $this->gravityFormsLoader->clearMigrationApiSource();
        $this->ninjaFormsLoader->clearMigrationApiSource();
        $this->formidableFormsLoader->clearMigrationApiSource();
        $this->setPostsPageSource(null);
        $this->setParkingFacilitiesSource(null);
        $this->setFindADocSettingsSource(null);
        $this->setEmbeddedFormOriginsSource(null);

        // A file carries no revision rows to ask about, and the lookup is process-global like the scope below (#1068)
        RevisionParents::clear();

        // A file-sourced export is whatever the operator exported, so no scope applies to it.
        // Cleared for the same reason as the seams above: it is process-global (wordpress-importer-archive#1179).
        MaterializationScope::clear();

        // Validate the XML file path
        $filePath = $this->argument('file');

        if (! is_string($filePath) || $filePath === '') {
            $this->error('A valid XML file path is required.');

            return 1;
        }

        // Check if the file does not exist
        if (! \file_exists($filePath)) {
            // Show error for missing file
            $this->error("The file '{$filePath}' does not exist.");

            // Exit with error status code
            return 1;
        }

        // ---
        // Resolve the split-export part-set (a plain single file has no siblings)
        // ---

        // Discover any numbered sibling parts of a split export from the given path
        $partSet = SplitExportPartLocator::locate($filePath);

        // Refuse to import a numbered sequence with a gap rather than a partial set
        if ($partSet->hasGap()) {
            // Format the missing part indices as .NNN.xml for a clear operator message
            $missingLabels = \implode(
                ', ',
                \array_map(
                    fn (int $index): string => sprintf('.%03d.xml', $index),
                    $partSet->missingParts
                )
            );

            // Show error naming the missing parts and abort the import
            $this->error("Split export is missing part(s): {$missingLabels}. Refusing to import a partial set — restore the missing part(s) and retry.");

            // Exit with error status code
            return 1;
        }

        // Resolve the ordered parts driving this import (one entry for a single file)
        $parts = $partSet->parts;

        // Inform the operator when a multi-part split export was detected
        if ($partSet->isSplit) {
            // Report how many parts will be imported together as one logical import
            $partCount = \count($parts);

            $this->info("Detected split export: importing {$partCount} parts as a single import.");
        }

        // Hand the resolved part-set to the shared import flow. The API source rejoins
        // here with materialized parts, so nothing below this point knows which it was.
        return $this->runImportForParts($parts);
    }

    /**
     * Run the import for an already-resolved part-set.
     *
     * Both sources converge here: a local WXR export supplies its own parts, and the
     * migration API supplies parts materialized from it. Everything downstream reads real
     * files, which is why no importer subsystem had to change (wordpress-importer-archive#587).
     *
     * Protected so a test can stand in for the import itself while it covers what
     * leads to it.
     *
     * Every Laravel command points the static Laravel Prompts configuration at itself when
     * it runs, and `Artisan::call()` does not point it back. A command called that way
     * inside the import, as a host app's `EntrySaved` listener can do through a synchronous
     * queue, leaves every later question drawn into that command's buffered output while
     * this one waits on the keyboard (#228). So each command that finishes during the
     * import hands Prompts back.
     *
     * @param  list<string>  $parts  Ordered part paths (one entry for a single-file export)
     * @param  bool  $warningsStarted  Whether the run already cleared the warning summary, so
     *                                 the warnings recorded since then are kept (#611)
     * @return int Exit code (0 for success, 1 for failure)
     */
    protected function runImportForParts(
        array $parts,
        // PCOV records no line for a parameter default, so the mutation plugin never runs a
        // mutant of it; changing it by hand fails tests in ImportWordPressRunImportTest (#68)
        // @pest-mutate-ignore: FalseToTrue
        bool $warningsStarted = false
    ): int {
        // Hand Prompts back after each nested command, and only while this import runs
        Event::listen(CommandFinished::class, function (): void {
            if ($this->importing) {
                $this->configurePrompts($this->input);
            }
        });

        $this->importing = true;

        try {
            return $this->importParts($parts, $warningsStarted);
        } finally {
            $this->importing = false;
        }
    }

    /**
     * Import an already-resolved part-set.
     *
     * @param  list<string>  $parts  Ordered part paths (one entry for a single-file export)
     * @param  bool  $warningsStarted  Whether the run already cleared the warning summary
     * @return int Exit code (0 for success, 1 for failure)
     */
    private function importParts(
        array $parts,
        bool $warningsStarted
    ): int {
        // Resolve the non-interactive policy for unsupported-content gates
        $unsupportedContentPolicy = $this->resolveUnsupportedContentPolicy();

        // Check if the supplied policy value is invalid
        if ($unsupportedContentPolicy === null) {
            // Show error for invalid option value
            $this->error('The --unsupported-content option must be one of: abort, skip, import.');

            // Exit with error status code
            return 1;
        }

        // Notify user that import is starting. Naming the first part rather than the file
        // argument keeps this true for both sources — the argument is an output directory
        // when the content came from the API.
        $this->info("Starting WordPress import from: {$parts[0]}");

        // Clear deferred processing data from previous imports
        LinkProcessor::clearDeferredData();

        // Measure the application directory before the import, when enabled
        $this->measureInitialFilesize();

        // Forget what a previous run recorded, and clear the warnings unless the run already did
        $this->forgetPreviousRunState($warningsStarted);

        // Check the memory the parts need, then parse them
        if (! $this->readParts($parts)) {
            // Exit with error status code
            return 1;
        }

        // Handle form plugin detection and user interaction
        $this->formPluginCoordinator->handleFormPluginDetection(
            $this->xmlParser,
            $this->input,
            $this->output,
            $this
        );

        // ---
        // Display content types found in XML
        // ---

        // Notify user that content types are being displayed
        $this->info('Content types found in the XML:');

        // Get all content types from the XML parser
        $allContentTypes = $this->xmlParser->getContentTypes();

        // Display content types in a table format
        $this->table(
            [
                'Content Type',
                'Count',
            ],
            $allContentTypes
        );

        // Initialize MinervaKB settings variable for later use when processing kb content
        $minervaKbSettings = null;

        // Extract content type names from the content types array for checking
        $xmlTypes = array_column(
            $allContentTypes,
            0
        );

        // Check if kb content type exists in the XML export. Content type names are
        // strings, so a loose comparison finds the same ones.
        // @pest-mutate-ignore: TrueToFalse
        if (
            \in_array(
                'kb',
                $xmlTypes,
                true
            )
        ) {
            // Prompt user for MinervaKB settings export file to map configuration values
            $minervaKbSettings = $this->minervaKbSettingsSelector->select(
                $this->input,
                $this->output,
                $this
            );
        }

        // ---
        // Check for supported content types before proceeding
        // ---

        // Filter content types to only include supported ones, comparing names as
        // strings either way
        // @pest-mutate-ignore: TrueToFalse
        $supportedContentTypes = \array_filter(
            $allContentTypes,
            fn (array $type): bool => \in_array(
                $type[0],
                $this->supportedContentTypes(),
                true
            )
        );

        // Check if no supported content types were found
        if ($supportedContentTypes === []) {
            // Show error for missing supported content types
            $this->error('No supported content types (page, post, uamspeople, redirect_rule, tablepress_table, kb) found in the XML.');

            // Exit with error status code
            return 1;
        }

        // ---
        // Resolve --content-type, the unattended caller's way of naming what to import
        // ---

        // The handles actually present in this export, for validation and for the
        // untouched-types report at the end.
        // `nav_menu_item` is deliberately absent: `ContentTypeSelector` filters it out of
        // the selectable options because menu items ride along with the navigation pass
        // rather than being imported as a content type of their own. Including it here
        // would advertise a handle `--content-type=` cannot honour, and would list it as
        // "not imported" forever — telling a caller to re-run with a flag that fails.
        $availableContentTypes = \array_filter(
            \array_map(
                fn (array $type): string => $type[0],
                $supportedContentTypes
            ),
            fn (string $handle): bool => $handle !== 'nav_menu_item'
        );

        $requestedContentType = $this->option('content-type');
        $requestedContentType = \is_string($requestedContentType) && \trim($requestedContentType) !== ''
            ? \trim($requestedContentType)
            : null;

        // Refuse an unknown handle rather than silently importing something else. A typo
        // that fell through to the default selector would import the alphabetically first
        // type and report success, which is the defect this option exists to remove (wordpress-importer-archive#706).
        // Handles are strings, so a loose comparison refuses the same ones.
        // @pest-mutate-ignore: TrueToFalse
        if (
            $requestedContentType !== null
            && ! \in_array($requestedContentType, $availableContentTypes, true)
        ) {
            $this->error(
                \sprintf(
                    "'%s' is not a supported content type present in this export.",
                    $requestedContentType
                )
            );

            $this->info('Available: '.\implode(', ', $availableContentTypes).'.');

            // Exit with error status code
            return 1;
        }

        // ---
        // List unsupported content types found in the XML
        // ---

        // Extract content type names from the content types array
        $xmlTypes = array_column(
            $allContentTypes,
            0
        );

        // Find content types that are not in the supported list
        $unsupportedTypes = array_diff(
            $xmlTypes,
            $this->supportedContentTypes()
        );

        // Check if unsupported types were found
        if ($unsupportedTypes !== []) {
            // Inform user about unsupported content types
            $this->comment('Unsupported content types: '.\implode(
                ', ',
                $unsupportedTypes
            ));

        } else { // Otherwise
            // Inform user that all content types are supported
            $this->comment('All content types in XML are supported.');
        }

        // ---
        // Select site
        // ---

        // Take the site the command named, or prompt for one
        $site = $this->selectImportSite();

        // An unknown site ends the run
        if ($site === null) {
            // Exit with error status code
            return 1;
        }
        // Apply this site's Departmental News Hub designation (wordpress-importer-archive#768). Runs once per
        // site, before the content-type loop, because the designation is a property
        // of the site rather than of anything being imported into it.
        $this->designateDepartmentOrganization($site);

        // Get base blog URL from XML parser for asset URL processing
        $baseBlogUrl = $this->xmlParser->getBaseBlogUrl();

        // Name the site the readers match entries against (#945)
        ProcessingContext::setSourceSite($baseBlogUrl);

        // Get upload images configuration setting. Only the || below reads it, which
        // yields a boolean either way, so the cast only types it.
        // @pest-mutate-ignore: RemoveBooleanCast
        $uploadImages = (bool) config(
            'wordpress-import.upload_images',
            true
        );

        // Get upload files configuration setting, read the same way
        // @pest-mutate-ignore: RemoveBooleanCast
        $uploadFiles = (bool) config(
            'wordpress-import.upload_files',
            true
        );

        // Determine if asset uploads are enabled
        $assetsEnabled = $uploadImages || $uploadFiles;

        // Set the base blog URL on the AssetImporter for site-specific asset filtering
        $this->assetImporter->setBaseBlogUrl($baseBlogUrl);

        // Track content types already handled this run. In non-interactive mode the
        // selector deterministically returns the first option every iteration, so a
        // content type skipped at a gate (or at any other `continue` in the loop body)
        // would otherwise be re-selected and re-skipped forever; recording handled types
        // and excluding them lets the loop advance to the next type or terminate (wordpress-importer-archive#389).
        // Content types this run actually selected. Reported at the end so a run that
        // imported one type of seven cannot pass for a complete one (wordpress-importer-archive#706).
        /** @var list<string> $importedContentTypes */
        $importedContentTypes = [];

        // Content types abandoned at a destination gate. Tracked because a gate skip
        // discards *every* item of its type, and the command used to report that as a
        // clean success — a 39-page import that wrote nothing exited 0 (wordpress-importer-archive#704).
        /** @var list<string> $skippedAtGate */
        $skippedAtGate = [];

        // The answer about existing terms is this run's own
        $this->taxonomyOverwriteChoice = null;

        // Import the Find-a-Doc parking facilities (#56), then the buildings that link to them
        // (#55). They are a network-wide list kept by one WordPress site, so every API-sourced
        // run asks, whatever content types it selected. They come before the content types so
        // that a location's building finds its facility on the first run (#7); each import
        // warns rather than throws, so a failure here leaves the content import to run. Only
        // the host-bound ImportWordPressCommandTest runs the sequence these calls sit in;
        // ParkingFacilitiesCommandTest and BuildingFacilitiesCommandTest cover the methods they call
        $parking = $this->importParkingFacilities($site, $baseBlogUrl);

        // @pest-mutate-ignore: RemoveMethodCall
        $this->importBuildingFacilities($site, $parking, $baseBlogUrl);

        // The site the run targets. A pass for a type that belongs to one site only writes
        // there instead, and the run's site is restored when the loop ends (#887).
        $runSite = $site;
        $this->entryCreator->setRunSite($runSite);

        // ---
        // Loop to process multiple content types. Each pass selects a type not yet
        // handled, so a run makes at most one pass per supported type; iterating the
        // supported types bounds the loop there, keeping it finite whatever its body does.
        // The empty-pool check below still ends a run that has handled every type before
        // its passes are spent.
        // ---
        foreach ($supportedContentTypes as $unused) {
            // Narrow the pool to types not yet handled this run, and to the requested
            // type when one was named. `nav_menu_item` is excluded by
            // `ContentTypeSelector` itself, so that filter is not duplicated here.
            //
            // Excluding handled types is wordpress-importer-archive#389's guard and it is load-bearing, not
            // bookkeeping: a `continue` from any skip gate below re-enters this loop
            // *before* `$continue` is ever assigned, so the deterministic selector
            // would return the same type forever. wordpress-importer-archive#707 removed it on the reasoning
            // that the continuation prompt ends the loop; the prompt is never reached
            // on that path. Restored with the empty-pool `break`, which is what
            // actually terminates the run (wordpress-importer-archive#711).
            // Handled types are names, compared as strings either way
            // @pest-mutate-ignore: TrueToFalse
            $selectableContentTypes = \array_values(
                \array_filter(
                    $supportedContentTypes,
                    fn (array $type): bool => ! \in_array($type[0], $importedContentTypes, true)
                        && ($requestedContentType === null || $type[0] === $requestedContentType)
                )
            );

            // Nothing left to select — every candidate has been handled, so end the
            // loop rather than re-offering a type the selector would return again.
            // The pass bound would end it as well, each remaining pass finding the same
            // empty pool, so continuing instead changes nothing a run can observe.
            if ($selectableContentTypes === []) {
                // @pest-mutate-ignore: BreakToContinue
                break;
            }

            // Select content type
            $contentType = $this->contentTypeSelector->select(
                $selectableContentTypes,
                $this->input,
                $this->output,
                $this
            );

            $importedContentTypes[] = $contentType;

            // Confirm selected content type to user
            $this->info("Selected content type: '$contentType'");

            // Write this type to the site it belongs to, which for `people` content is
            // always the default site, whatever site the run targets (#887)
            $site = $this->siteForContentType($contentType, $runSite);
            SiteResolver::setSelectedSite($site);

            if ($site !== $runSite) {
                $this->info("'$contentType' content belongs to the '$site' site, so it is written there rather than to '$runSite'.");
            }

            // ---
            // Skip navigation menu items during main import loop. Navigation import will be
            // handled after all content types are imported to ensure all entries are fully
            // processed and cached before navigation import.
            // ---

            // Check if content type is navigation menu item
            if ($contentType === 'nav_menu_item') {
                // Inform user that navigation import is deferred until after content import
                $this->info('Navigation menu items will be imported after all content types are processed.');

                // Skip to the import completion prompt without processing navigation items
                goto import_complete;
            }

            // Gate the type on Classic, Freeform and Details blocks and on KB entries without topics
            $gate = $this->gateUnsupportedBlocks($contentType, $unsupportedContentPolicy);

            // An abort fails the run
            if ($gate === ImportGate::Abort) {
                return 1;
            }

            // A skip moves on to the next type
            if ($gate === ImportGate::Skip) {
                continue;
            }

            // Gate the type on its default mapping and destination
            $gate = $this->gateDefaultMapping($contentType, $site, $skippedAtGate);

            // An abort fails the run
            if ($gate === ImportGate::Abort) {
                return 1;
            }

            // A skip moves on to the next type
            if ($gate === ImportGate::Skip) {
                continue;
            }

            $destinationType = $this->defaultMappings[$contentType]['type'];
            $destinationHandle = $this->defaultMappings[$contentType]['handle'];

            // Gate the type on the taxonomies its destination needs
            if ($this->gateTaxonomies($destinationType, $contentType, $site, $skippedAtGate) === ImportGate::Skip) {
                continue;
            }

            // ---
            // Handle collection-specific imports
            // ---

            // Check if destination type is collection
            if ($destinationType === 'collection') {
                // Ask how existing entries, assets and tables are handled
                $this->promptForCollectionOverwrites($contentType, $destinationHandle, $assetsEnabled);

                // Create the entries and the structures that depend on them
                $this->importCollectionContent($site, $contentType, $destinationHandle, $baseBlogUrl, $minervaKbSettings);
            } elseif ($destinationType === 'global') { // Check if destination type is global
                // Create the globals
                $this->importGlobalContent($site, $contentType, $destinationHandle);
            } else { // Otherwise
                // Inform user that taxonomy import is not yet implemented
                $this->info('Taxonomy import not implemented yet. Stopping this cycle.');
            }

            // Forget what this pass recorded, and report the assets it failed to fetch
            $this->finishContentTypePass();

            // Label for import complete
            import_complete:

            // Prompt to import more content
            $continue = $this->isPromptsSupported() && $this->input->isInteractive()
                ? confirm(
                    label: 'Would you like to import more content?',
                    default: false
                )
                : $this->confirm(
                    'Would you like to import more content?',
                    false
                );

            // End the loop when no more content is wanted
            if (! $continue) {
                break;
            }
        }

        // Every later step works on the site the run targets (#887)
        $site = $runSite;
        SiteResolver::setSelectedSite($runSite);

        // Run the passes that follow the content types, and report the run
        return $this->finishImport(
            $site,
            $importedContentTypes,
            $availableContentTypes,
            $requestedContentType,
            $skippedAtGate
        );
    }

    /**
     * Clear the whole Stache before the navigation import, so the menus resolve
     * every entry the run created.
     *
     * A transient cache-write failure skips the clear rather than ending the run
     * (#325): `StacheRebuildGuard` records it in the run's warnings, and the
     * navigation import goes ahead against the cache as it stands.
     */
    protected function clearStacheBeforeNavigation(): void
    {
        // Clear the Stache, retrying once if a cache write is refused
        $cleared = StacheRebuildGuard::run(
            'before the navigation import',
            'all',
            static function (): void {
                Stache::clear();
            }
        );

        // Tell the user whether the Stache was refreshed
        if ($cleared) {
            $this->info('Stache cache cleared before navigation import.');

            return;
        }

        $this->warn('Stache cache could not be cleared before navigation import; continuing with the cache as it stands.');
    }
}
