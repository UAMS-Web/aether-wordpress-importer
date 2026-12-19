<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use Illuminate\Support\Facades\Log;
use Statamic\Entries\Entry;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\ClinicalRelationshipMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\ClinicalResources\ClinicalResourceFieldMapper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryFinder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Registry of Find-a-Doc links to finish after all content is imported (#795, #700).
 *
 * A clinical resource links to providers, locations, areas of expertise, conditions,
 * treatments and other resources, and a location to providers, areas of expertise,
 * conditions, treatments and clinical resources. A linked post imported later in the run
 * has no entry when the item is saved, and an item can never link to one imported after
 * it. So the item's fields still waiting on a post are recorded here when it is saved,
 * and finished in the final deferred pass, once every collection has been imported.
 *
 * A finished field adds its entries to what the saved entry already holds rather than
 * replacing it. The host keeps each of these links on both sides, so a target imported
 * after the item has already added itself to the item's field; replacing the field would
 * make the host remove that link from both sides (#700).
 *
 * Only a resource the run saved is recorded, so the pass writes nothing to one the run
 * skipped under "Skip matching files". A link the pass resolves is written onto the
 * saved entry; one still without an entry is handed to UnresolvedFindADocLinks, which
 * reports it once the run's links are all known (#816).
 *
 * Mirrors DeferredKnowledgeBaseMounts.
 */
class DeferredClinicalResourceLinks
{
    /**
     * The warning type a link left out is recorded under.
     */
    public const string WARNING_TYPE = 'clinical_resource_values_not_imported';

    /**
     * Pending resources, each with the mapper that left its fields waiting.
     *
     * @var list<array{collection: string, entry_id: string, site: string, post_id: string, title: string, label: string, pending: array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>, mapper: ClinicalRelationshipMapper, warning_type: string}>
     */
    private static array $resources = [];

    /**
     * Record a saved resource's fields still waiting on a post.
     *
     * @param  string  $collection  The resource's collection
     * @param  string  $entryId  The saved entry's id
     * @param  string  $site  The site handle
     * @param  string  $postId  The resource's WordPress post id, for a report
     * @param  string  $title  The resource's title, for a report
     * @param  string  $label  What the item is called in a console line
     * @param  array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>  $pending  The fields the mapper returned as pending, by meta key
     * @param  ClinicalRelationshipMapper  $mapper  The mapper that returned them, which finishes them
     * @param  string  $warningType  The warning type a link left out is recorded under
     */
    public static function defer(
        string $collection,
        string $entryId,
        string $site,
        string $postId,
        string $title,
        string $label,
        array $pending,
        ClinicalRelationshipMapper $mapper,
        string $warningType = self::WARNING_TYPE
    ): void {
        self::$resources[] = [
            'collection' => $collection,
            'entry_id' => $entryId,
            'site' => $site,
            'post_id' => $postId,
            'title' => $title,
            'label' => $label,
            'pending' => $pending,
            'mapper' => $mapper,
            'warning_type' => $warningType,
        ];
    }

    /**
     * Return all pending resources (for tests and inspection).
     *
     * @return list<array{collection: string, entry_id: string, site: string, post_id: string, title: string, label: string, pending: array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>, mapper: ClinicalRelationshipMapper, warning_type: string}>
     */
    public static function all(): array
    {
        return self::$resources;
    }

    /**
     * Clear all pending resources.
     */
    public static function clear(): void
    {
        self::$resources = [];
    }

    /**
     * Finish every pending resource of the given site.
     *
     * Resources of other sites are kept for their own final pass.
     *
     * @param  string  $site  The site handle whose resources to finish
     * @param  OutputInterface  $output  Console output interface
     */
    public static function resolve(
        string $site,
        OutputInterface $output
    ): void {
        $remaining = [];

        // Say how far the pass has got, since it can run for many minutes (#906)
        $progress = new PassProgress($output, 'Deferred clinical resource links', \count(\array_filter(
            self::$resources,
            static fn (array $resource): bool => $resource['site'] === $site
        )));

        foreach (self::$resources as $resource) {
            // Keep another site's resources for its own pass
            if ($resource['site'] !== $site) {
                $remaining[] = $resource;

                continue;
            }

            // Resolve the waiting posts now that the run's entries exist
            $links = $resource['mapper']->complete($resource['pending'], $site);

            // Write the fields that gained an entry onto the saved resource
            if ($links['data'] !== []) {
                // A spotlight's tether follows its featured provider (#65)
                self::write($resource, ClinicalResourceFieldMapper::withPublishDependency($links['data']), $output);
            }

            // Leave each link still without an entry to UnresolvedFindADocLinks (#816)
            UnresolvedFindADocLinks::add($resource['warning_type'], $resource['collection'], $resource['label'], $site, $resource['post_id'], $resource['title'], $links['missing']);

            // Report each other link left out, as the main pass reports one
            foreach ($links['unreadable'] as $detail) {
                ImportWarningManager::addWarning('content', $resource['warning_type'], [
                    'site' => $site,
                    'post_id' => $resource['post_id'],
                    'title' => $resource['title'],
                    'detail' => $detail,
                ]);
                $output->writeln("<comment>{$resource['label']} {$resource['post_id']} '{$resource['title']}': {$detail}; not imported.</comment>");
            }

            $progress->advance();
        }

        self::$resources = $remaining;
    }

    /**
     * Write finished fields onto a saved resource, saving it only when one changed.
     *
     * @param  array{collection: string, entry_id: string, site: string, post_id: string, title: string, label: string, pending: array<string, array{field: string, collection: string, slots: list<array{entry: string}|array{post: string}>}>, mapper: ClinicalRelationshipMapper, warning_type: string}  $resource  The pending resource
     * @param  array<string, list<string>>  $fields  The finished fields
     * @param  OutputInterface  $output  Console output interface
     */
    private static function write(
        array $resource,
        array $fields,
        OutputInterface $output
    ): void {
        // A fresh lookup only drops the cached copy before the same query, and finds the
        // same entry a cached one does here
        // @pest-mutate-ignore: FalseToTrue
        $entry = EntryFinder::findEntryById(
            $resource['collection'],
            $resource['entry_id'],
            false,
            $resource['site']
        );

        // The run saved this entry, so it is missing only if something removed it since
        if (! $entry instanceof Entry) {
            $detail = "its entry '{$resource['entry_id']}' was not found, so the links resolved after it was saved (".implode(', ', array_keys($fields)).') are not written';
            ImportWarningManager::addWarning('content', $resource['warning_type'], [
                'site' => $resource['site'],
                'post_id' => $resource['post_id'],
                'title' => $resource['title'],
                'detail' => $detail,
            ]);
            $output->writeln("<comment>{$resource['label']} {$resource['post_id']} '{$resource['title']}': {$detail}.</comment>");
            Log::warning("DeferredClinicalResourceLinks::resolve: {$resource['label']} {$resource['post_id']} in '{$resource['collection']}' for site {$resource['site']}: {$detail}");

            return;
        }

        $changed = false;

        foreach ($fields as $field => $entryIds) {
            // Keep the links the host added from the other side after the entry's own, in place
            $merged = self::withSavedLinks($entryIds, $entry->get($field));

            if ($entry->get($field) !== $merged) {
                $entry->set($field, $merged);
                $changed = true;
            }
        }

        if ($changed) {
            $entry->save();
            $output->writeln("Linked {$resource['label']} {$resource['post_id']} '{$resource['title']}' to entries imported after it.");
        }
    }

    /**
     * Add the links a saved field already holds after the item's own, each once.
     *
     * @param  list<string>  $entryIds  The item's own links, in WordPress order
     * @param  mixed  $saved  The field's saved value
     * @return list<string> The item's links, then each saved link it does not hold, in saved order
     */
    public static function withSavedLinks(
        array $entryIds,
        mixed $saved
    ): array {
        $merged = $entryIds;

        foreach (\is_array($saved) ? $saved : [] as $entryId) {
            if (\is_string($entryId) && ! \in_array($entryId, $merged, true)) {
                $merged[] = $entryId;
            }
        }

        return $merged;
    }
}
