<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Console\Commands\Concerns;

use Statamic\Facades\Collection;
use Statamic\Facades\GlobalSet;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\EntryCreator;

/**
 * The gates a content type passes before the import writes anything for it.
 *
 * A gate either lets the type through, skips it, or aborts the run. Each is a step of
 * `ImportWordPress::importParts()` moved here whole, so the command keeps its contract.
 */
trait GatesImportContentTypes
{
    /**
     * Gate a content type on Classic, Freeform and Details blocks and on KB entries without topics.
     *
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $unsupportedContentPolicy  The resolved `--unsupported-content` policy
     */
    private function gateUnsupportedBlocks(string $contentType, string $unsupportedContentPolicy): ImportGate
    {
        // Scan for mixed Classic and Gutenberg block content
        $classicPages = $this->scanForClassicBlocks($contentType);

        // Check if Classic block pages were found
        if ($classicPages !== []) {
            // Warn user about detected Classic block content
            $this->warn("Mixed Classic and Gutenberg block content detected in '$contentType' content:");

            // Loop through Classic block pages to display details
            foreach ($classicPages as $page) {
                // Display page details to user
                $this->line(" - Title: '{$page['title']}', ID: {$page['id']}, Permalink: {$page['link']}");
            }

            // Warn user about mapping limitations and provide guidance
            $this->warn('Mixed Classic and Gutenberg block content is not currently mapped to the Statamic Bard format. To import it correctly, edit the original page(s) and choose the "Convert to blocks" option. Once the affected pages have been updated, re-run the WordPress export tool and then restart this importer with the new XML file.');

            // Resolve the policy: prompt when interactive, otherwise honor --unsupported-content
            $decision = $this->resolveUnsupportedContent(
                "Would you like to continue importing '$contentType' content?",
                $unsupportedContentPolicy,
                $this->input,
                $this->output,
                $this
            );

            // Check if the run should abort on unsupported content
            if ($decision === 'abort') {
                // Fail the run so unattended imports cannot silently drop content
                $this->error("Aborting import of '$contentType' due to Classic block presence (see affected pages above).");

                // Exit with error status code
                return ImportGate::Abort;
            }

            // Check if the content type should be skipped
            if ($decision !== 'import') {
                // Inform user that import is being skipped
                $this->info("Skipping import of '$contentType' due to Classic block presence.");

                // Skip to next iteration of loop
                return ImportGate::Skip;
            }

            // Pass Classic block pages to EntryCreator for note addition
            $this->entryCreator->setClassicBlockPages($classicPages); // Pass to EntryCreator for note addition
        }

        // Scan for Freeform blocks
        $freeformPages = $this->scanForFreeformBlocks($contentType);

        // Check if Freeform block pages were found
        if ($freeformPages !== []) {
            // Warn user about detected Freeform block content
            $this->warn("Freeform block content detected in '$contentType' content:");

            // Loop through Freeform block pages to display details
            foreach ($freeformPages as $page) {
                // Display page details to user
                $this->line(" - Title: '{$page['title']}', ID: {$page['id']}, Permalink: {$page['link']}");
            }

            // Warn user about mapping limitations and provide guidance
            $this->warn('Freeform blocks are not currently mapped to the Statamic Bard format. To import it correctly, edit the original page(s) and choose the "Convert to blocks" option. Once the affected pages have been updated, re-run the WordPress export tool and then restart this importer with the new XML file.');

            // Resolve the policy: prompt when interactive, otherwise honor --unsupported-content
            $decision = $this->resolveUnsupportedContent(
                "Would you like to continue importing '$contentType' content?",
                $unsupportedContentPolicy,
                $this->input,
                $this->output,
                $this
            );

            // Check if the run should abort on unsupported content
            if ($decision === 'abort') {
                // Fail the run so unattended imports cannot silently drop content
                $this->error("Aborting import of '$contentType' due to Freeform block presence (see affected pages above).");

                // Exit with error status code
                return ImportGate::Abort;
            }

            // Check if the content type should be skipped
            if ($decision !== 'import') {
                // Inform user that import is being skipped
                $this->info("Skipping import of '$contentType' due to Freeform block presence.");

                // Skip to next iteration of loop
                return ImportGate::Skip;
            }

            // Pass to EntryCreator for note addition
            $this->entryCreator->setFreeformBlockPages($freeformPages);
        }

        // Scan for Details blocks
        $detailsPages = $this->scanForDetailsBlocks($contentType);

        // Check if Details block pages were found
        if ($detailsPages !== []) {
            // Warn user about detected Details block content
            $this->warn("Details block content detected in '$contentType' content:");

            // Loop through Details block pages to display details
            foreach ($detailsPages as $page) {
                // Display page details to user
                $this->line(" - Title: '{$page['title']}', ID: {$page['id']}, Permalink: {$page['link']}");
            }

            // Warn user about mapping limitations and provide guidance
            $this->warn('Details blocks are not currently mapped to the Statamic Bard format. To import it correctly, edit the original page(s) and choose the "Convert to blocks" option. Once the affected pages have been updated, re-run the WordPress export tool and then restart this importer with the new XML file.');

            // Resolve the policy: prompt when interactive, otherwise honor --unsupported-content
            $decision = $this->resolveUnsupportedContent(
                "Would you like to continue importing '$contentType' content?",
                $unsupportedContentPolicy,
                $this->input,
                $this->output,
                $this
            );

            // Check if the run should abort on unsupported content
            if ($decision === 'abort') {
                // Fail the run so unattended imports cannot silently drop content
                $this->error("Aborting import of '$contentType' due to Details block presence (see affected pages above).");

                // Exit with error status code
                return ImportGate::Abort;
            }

            // Check if the content type should be skipped
            if ($decision !== 'import') {
                // Inform user that import is being skipped
                $this->info("Skipping import of '$contentType' due to Details block presence.");

                // Skip to next iteration of loop
                return ImportGate::Skip;
            }

            // Pass to EntryCreator for note addition
            $this->entryCreator->setDetailsBlockPages($detailsPages);
        }

        // ---
        // Scan for kb entries without associated topics
        // ---

        // Check if content type is knowledge base
        if ($contentType === 'kb') {
            // Call the method to scan for kb entries missing associated topics
            $kbWithoutTopics = $this->scanForKbWithoutTopics($contentType);

            // Check if any entries without topics were found
            if ($kbWithoutTopics !== []) {
                // Warn the user about the detected entries without topics
                $this->warn("Knowledge Base entries without associated topics detected in '$contentType' content:");

                // ---
                // List each affected entry with details for user reference
                // ---

                // Loop through entries without topics to display details
                foreach ($kbWithoutTopics as $entry) {
                    // Display entry details to user
                    $this->line(" - Title: '{$entry['title']}', ID: {$entry['id']}, Permalink: {$entry['link']}");
                }

                // Provide guidance on resolving the issue before import
                $this->warn('Knowledge Base entries without associated topics will not be imported. To include these entries, resolve the issue on the source site by assigning topics to all entries, then re-run the WordPress export tool and restart this importer with the new XML file.');

                // ---
                // Resolve the policy: prompt when interactive, otherwise honor --unsupported-content
                // ---
                $decision = $this->resolveUnsupportedContent(
                    "Would you like to continue importing '$contentType' content despite entries without topics?",
                    $unsupportedContentPolicy,
                    $this->input,
                    $this->output,
                    $this
                );

                // ---
                // Abort, skip, or import the affected entries per the resolved decision
                // ---

                // Check if the run should abort on unsupported content
                if ($decision === 'abort') {
                    // Fail the run so unattended imports cannot silently drop content
                    $this->error("Aborting import of '$contentType' due to entries without associated topics (see affected entries above).");

                    // Exit with error status code
                    return ImportGate::Abort;
                }

                // Check if the content type should be skipped
                if ($decision !== 'import') {
                    // Inform user that import is being skipped
                    $this->info("Skipping import of '$contentType' due to entries without associated topics.");

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }

                // Pass the list of affected entries to EntryCreator for potential note addition
                $this->entryCreator->setKbWithoutTopics($kbWithoutTopics);
            }
        }

        // Nothing unsupported stopped this type
        return ImportGate::Proceed;
    }

    /**
     * Gate a content type on its default mapping and on the destination existing.
     *
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $site  The site the type is written to
     * @param  list<string>  $skippedAtGate  The types abandoned at a gate, added to when this one is
     */
    private function gateDefaultMapping(string $contentType, string $site, array &$skippedAtGate): ImportGate
    {
        // Check for default mapping
        if (isset($this->defaultMappings[$contentType])) {
            // Get default mapping configuration for this content type
            $default = $this->defaultMappings[$contentType];

            // Extract default handle from mapping
            $defaultHandle = $default['handle'];

            // Extract default type from mapping
            $defaultType = $default['type'];

            // Check if default type is collection
            if ($defaultType === 'collection') {
                // Find collection by handle
                $collection = Collection::findByHandle($defaultHandle);

                // Check if collection does not exist
                if ($collection === null) {
                    // Warn user that collection is missing
                    $this->warn("The '$defaultHandle' collection does not exist in Statamic.");

                    // Inform user that collection needs to be created
                    $this->info("Please create and configure the '$defaultHandle' collection before importing '$contentType' content.");

                    // Record the abandonment so the exit code reflects it (#291)
                    $skippedAtGate[] = "$contentType (needs the '$defaultHandle' collection)";

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }

                // Check if collection is not enabled for the site
                if (
                    ! $this->isCollectionEnabledForSite(
                        $site,
                        $defaultHandle
                    )
                ) {
                    // Enable collection for the site
                    $this->enableCollectionForSite(
                        $site,
                        $defaultHandle
                    );

                    // Confirm to user that collection was enabled
                    $this->info("Enabled '$site' for collection '$defaultHandle'.");
                }
            } elseif ($defaultType === 'global') { // Check if default type is global
                // Find global set by handle
                $global = GlobalSet::findByHandle($defaultHandle);

                // Check if global set does not exist
                if ($global === null) {
                    // Warn user that global set is missing
                    $this->warn("The '$defaultHandle' global set does not exist in Statamic.");

                    // Inform user that global set needs to be created
                    $this->info("Please create and configure the '$defaultHandle' global set before importing '$contentType' content.");

                    // Record the abandonment so the exit code reflects it (#291)
                    $skippedAtGate[] = "$contentType (needs the '$defaultHandle' global set)";

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }

                // Check if global set is not enabled for the site
                if (
                    ! $this->isGlobalEnabledForSite(
                        $site,
                        $defaultHandle
                    )
                ) {
                    // Enable global set for the site
                    $this->enableGlobalForSite(
                        $site,
                        $defaultHandle
                    );

                    // Confirm to user that global set was enabled
                    $this->info("Enabled '$site' for global set '$defaultHandle'.");
                }
            }
        } else {
            // Report a content type with no default mapping, and end the run (#213)
            $this->error("'$contentType' content has no default mapping to a Statamic collection or global set.");

            // Exit with error status code
            return ImportGate::Abort;
        }

        // The destination exists and is enabled for the site
        return ImportGate::Proceed;
    }

    /**
     * Gate a content type on the taxonomies its destination needs being enabled.
     *
     * @param  string  $destinationType  The destination type, `collection` or `global`
     * @param  string  $contentType  The content type this pass selected
     * @param  string  $site  The site the type is written to
     * @param  list<string>  $skippedAtGate  The types abandoned at a gate, added to when this one is
     */
    private function gateTaxonomies(string $destinationType, string $contentType, string $site, array &$skippedAtGate): ImportGate
    {
        // Check and enable relevant taxonomies
        if (
            $destinationType === 'collection'
            && $contentType === 'page'
        ) {
            // Check logos_item_categories only if wp:acf/logo-list blocks are present
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'logo-list'
                )
            ) {
                // Check if taxonomy enabling was successful
                if (
                    ! $this->enableTaxonomyIfNeeded(
                        $site,
                        'logos_item_categories',
                        $contentType
                    )
                ) {
                    // Inform user that import is being skipped
                    $this->info("Skipping import of '$contentType' as 'logos_item_categories' is not enabled for '$site'.");

                    // Record the abandonment so the exit code reflects it.
                    $skippedAtGate[] = "$contentType (needs 'logos_item_categories')";

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }
            }

            // ---
            // Check region only if wp:acf/fad-providers or wp:acf/fad-locations blocks are
            // present
            // ---
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'fad-providers'
                )
                || $this->hasAcfBlockType(
                    $contentType,
                    'fad-locations'
                )
            ) {
                // Check if taxonomy enabling was successful
                if (
                    ! $this->enableTaxonomyIfNeeded(
                        $site,
                        'regions',
                        $contentType
                    )
                ) {
                    // Inform user that import is being skipped
                    $this->info("Skipping import of '$contentType' as 'regions' is not enabled for '$site'.");

                    // Record the abandonment so the exit code reflects it.
                    $skippedAtGate[] = "$contentType (needs 'regions')";

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }
            }

            // Check location_type only if wp:acf/fad-locations blocks are present
            if (
                $this->hasAcfBlockType(
                    $contentType,
                    'fad-locations'
                )
            ) {
                // Check if taxonomy enabling was successful
                if (
                    ! $this->enableTaxonomyIfNeeded(
                        $site,
                        'location_types',
                        $contentType
                    )
                ) {
                    // Inform user that import is being skipped
                    $this->info("Skipping import of '$contentType' as 'location_types' is not enabled for '$site'.");

                    // Record the abandonment so the exit code reflects it.
                    $skippedAtGate[] = "$contentType (needs 'location_types')";

                    // Skip to next iteration of loop
                    return ImportGate::Skip;
                }
            }
        }

        // ---
        // Check people_groups for uamspeople and tshowcase. Pages with show-people
        // shortcodes need no check here: EntryCreator::createEntries() enables
        // people and people_groups for them once they are imported.
        // ---
        if (
            $destinationType === 'collection'
            && (
                $contentType === 'uamspeople'
                || $contentType === 'tshowcase'
            )
        ) {
            // Check if taxonomy enabling was successful
            if (
                ! $this->enableTaxonomyIfNeeded(
                    $site,
                    'people_groups',
                    $contentType
                )
            ) {
                // Inform user that import is being skipped
                $this->info("Skipping import of '$contentType' as 'people_groups' is not enabled for '$site'.");

                // Record the abandonment so the exit code reflects it.
                $skippedAtGate[] = "$contentType (needs 'people_groups')";

                // Skip to next iteration of loop
                return ImportGate::Skip;
            }
        }

        // Check classified_categories for WP Adverts listings
        if (
            $destinationType === 'collection'
            && $contentType === 'advert'
        ) {
            // Check if taxonomy enabling was successful
            if (
                ! $this->enableTaxonomyIfNeeded(
                    $site,
                    'classified_categories',
                    $contentType
                )
            ) {
                // Inform user that import is being skipped
                $this->info("Skipping import of '$contentType' as 'classified_categories' is not enabled for '$site'.");

                // Record the abandonment so the exit code reflects it.
                $skippedAtGate[] = "$contentType (needs 'classified_categories')";

                // Skip to next iteration of loop
                return ImportGate::Skip;
            }
        }

        // Every taxonomy the destination needs is enabled
        return ImportGate::Proceed;
    }
}
