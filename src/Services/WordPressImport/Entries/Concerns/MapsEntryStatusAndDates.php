<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use DateTime;
use DateTimeImmutable;
use DateTimeZone;
use Exception;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use SimpleXMLElement;
use Statamic\Entries\Collection as EntryCollection;
use Statamic\Entries\Entry;
use Statamic\Facades\Collection as CollectionFacade;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\BaseEntryCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\LogContextHelper;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\SlugGenerator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressTime;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Maps a WordPress item's status, visibility, WP-Members gate and dates onto an entry.
 *
 * Split out of {@see BaseEntryCreator} so that each file's mutation run fits
 * the CI limit (#550). The methods run on the creator and use its properties
 * and static caches, which stay declared on that class.
 */
trait MapsEntryStatusAndDates
{
    /**
     * Read an item's WP-Members `_wpmem_block` postmeta, or '' when it has none (wordpress-importer-archive#1240).
     *
     * @param  SimpleXMLElement  $item  The WordPress `<item>` element
     * @return string The raw meta value, trimmed
     */
    protected function readWpMembersBlock(
        SimpleXMLElement $item
    ): string {
        return \trim(XpathHelper::getStringValue(
            $item,
            "wp:postmeta[wp:meta_key='_wpmem_block']/wp:meta_value"
        ));
    }

    /**
     * Whether a `_wpmem_block` value gates the item: `1` blocks it for logged-out
     * visitors and `2` hides it (wordpress-importer-archive#1240). `0`, '' and anything else leave it open.
     *
     * @param  string  $wpmemBlock  The `_wpmem_block` postmeta value
     * @return bool True when WP-Members blocks or hides the item
     */
    protected static function isWpMembersGated(
        string $wpmemBlock
    ): bool {
        // WP-Members writes only '1' and '2', so a loose match differs only on numeric
        // variants it never produces.
        // @pest-mutate-ignore: TrueToFalse
        return \in_array(\trim($wpmemBlock), ['1', '2'], true);
    }

    /**
     * Decide whether an item a creator publishes from `wp:status` alone imports published (wordpress-importer-archive#1241).
     *
     * Knowledge-base articles, adverts and reusable blocks set the published flag
     * straight from `wp:status`, and none of their blueprints carries the
     * `editors_only` switch `mapStatusAndVisibility()` uses for a gated item. So a published item that
     * WP-Members blocks (`_wpmem_block` `1`) or hides (`2`) imports unpublished instead.
     * That keeps it out of public view until its owner decides how it migrates, which
     * is the same fail-closed rule, and the import names it the same way.
     *
     * @param  bool  $published  Whether the item would import published from its status alone
     * @param  string  $wpmemBlock  The item's `_wpmem_block` postmeta value, or '' when absent
     * @param  string  $caller  The creator method deciding, used in the log message
     * @param  OutputInterface  $output  Console output interface
     * @return bool False for a published item WP-Members gates, otherwise $published unchanged
     */
    protected function publishUnlessWpMembersGated(
        bool $published,
        string $wpmemBlock,
        string $caller,
        OutputInterface $output
    ): bool {
        // Leave an unpublished item, or one WP-Members leaves open, as it is
        if (! $published || ! self::isWpMembersGated($wpmemBlock)) {
            return $published;
        }

        // Name the item, so its owner can decide how it migrates
        $this->reportWpMembersGate($caller, $wpmemBlock, 'unpublished', $output);

        return false;
    }

    /**
     * Report a published item that WP-Members gates, by URL, in the log and the console.
     *
     * @param  string  $caller  The method deciding, used as the log message prefix
     * @param  string  $wpmemBlock  The `_wpmem_block` postmeta value
     * @param  string  $importedAs  What the item imports as instead: `Editors Only` or `unpublished`
     * @param  OutputInterface  $output  Console output interface
     */
    private function reportWpMembersGate(
        string $caller,
        string $wpmemBlock,
        string $importedAs,
        OutputInterface $output
    ): void {
        // Enhance log context with entry information
        $logData = LogContextHelper::enhanceWithEntryContext(
            ['wpmem_block' => $wpmemBlock]
        );

        Log::warning(
            LogContextHelper::formatMessageWithEntry(
                "{$caller}: WP-Members gates this item (_wpmem_block='{$wpmemBlock}'), importing it as {$importedAs} rather than published",
                $logData['page_url']
            ),
            $logData['context']
        );

        $pageUrl = $logData['page_url'];

        $output->writeln(\sprintf(
            '<comment>Imported as %s: WP-Members gates %s (_wpmem_block=%s).</comment>',
            $importedAs,
            $pageUrl !== null && $pageUrl !== '' ? $pageUrl : 'this item',
            $wpmemBlock
        ));
    }

    /**
     * Map WordPress status and visibility fields to Statamic fields.
     *
     * An entry's state is two switches (#744): Statamic's own published flag, and
     * `editors_only`, which keeps a published entry visible to signed-in editors and
     * site admins only. The status maps to them as follows, and the published flag is
     * written to `$data['published']`, which `saveEntry()` reads:
     *
     *   - `publish`: published, not Editors Only.
     *   - `private`: published and Editors Only.
     *   - `draft`, `pending` and any unsupported status: unpublished.
     *
     * `editors_only` is written only where the blueprint has the field. Where it does
     * not, an item that would be Editors Only imports unpublished instead, so the
     * import does not make public what WordPress kept from the public, and the import
     * names it.
     *
     * Also maps wp:post_password to `password_protected` and a hashed
     * `visibility_password`, writing `password_protected` false when there is no
     * password, so every content type gives the same output.
     *
     * A `future` post is held back until its WordPress time in one of two ways, and
     * never with a `scheduled` status, which the host app no longer has
     * (UAMS-Web/uams-statamic#2037). A blueprint with a `publish_at` field schedules
     * through that field, as the host app's undated `people` collection does
     * (wordpress-importer-archive#1233): the entry imports unpublished with
     * `publish_at` set, and the host's scheduled job publishes it. Otherwise, in a
     * dated collection that keeps future-dated entries private, the entry imports
     * published with its post date as the entry date, and Statamic keeps it hidden
     * until that date. Anywhere else nothing can hold it back, so it imports
     * unpublished and the import reports it, for an editor to publish at its time.
     *
     * A published item that WP-Members holds behind login (`_wpmem_block` `1`) or hides
     * (`2`) imports as Editors Only instead, so the import does not make public what
     * WordPress gated before its owner has decided how it migrates
     * (wordpress-importer-archive#1240). A `future` item scheduled through `publish_at`
     * is held to the same rule, since the host's scheduled job will publish it (#786).
     * Where the blueprint has no `editors_only`, such an item imports unpublished with
     * `publish_at` empty, so nothing publishes it, and the import names it.
     *
     * Where the blueprint has `publish_at`, every call writes it: the time when the item
     * is scheduled, null otherwise, so an overwrite clears a schedule WordPress has
     * withdrawn (#1217). Where it has `date` and no `publish_at`, `date` is written the
     * same way: the post date of a `future` item, null otherwise (#1251).
     *
     * @param  string  $status  The wp:status value (e.g., 'draft', 'pending', 'private', 'future', 'publish')
     * @param  string  $postPassword  The wp:post_password value
     * @param  string  $postDate  The wp:post_date value
     * @param  array<int|string, mixed>  &$data  The entry data array to populate
     * @param  string  $collectionHandle  The collection handle
     * @param  OutputInterface  $output  Console output interface
     * @param  string  $postDateGmt  The wp:post_date_gmt value, used for `publish_at`
     * @param  string  $wpmemBlock  The item's `_wpmem_block` postmeta value, or '' when absent
     * @return bool True if date should be used as filename prefix (for wp:status=future)
     */
    protected function mapStatusAndVisibility(
        string $status,
        string $postPassword,
        string $postDate,
        array &$data,
        string $collectionHandle,
        OutputInterface $output,
        string $postDateGmt = '',
        // A missing block value gates nothing, and neither does any other a mutant gives
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        string $wpmemBlock = ''
    ): bool {
        $collection = CollectionFacade::findByHandle($collectionHandle);
        $blueprint = $collection?->entryBlueprint();
        $isScheduledPost = false;
        $scheduledByPublishAt = false;
        $publishAt = null;

        if (\is_object($blueprint) && \method_exists($blueprint, 'hasField')) {
            $published = false;
            $editorsOnly = false;

            // Map wp:status to the published flag and Editors Only
            switch ($status) {
                case 'draft':
                case 'pending':
                    break;
                case 'private':
                    $published = true;
                    $editorsOnly = true;
                    break;
                case 'future':
                    // Schedule through publish_at where the blueprint has it, since no status holds such an entry back
                    if ($blueprint->hasField('publish_at') === true) {
                        $scheduledByPublishAt = true;

                        // No time when no date can be read, so the entry stays unpublished
                        $publishAt = $this->resolveScheduledPublishAt($postDateGmt, $postDate);
                        break;
                    }

                    // Hide it by its entry date where the collection keeps future-dated entries private
                    if ($this->holdsFutureEntriesPrivate($collection, $postDate)) {
                        $published = true;
                        $isScheduledPost = true;
                        break;
                    }

                    // Nothing else holds it back, so keep it unpublished and name it for an editor
                    $this->reportUnscheduledFuturePost($collectionHandle, $postDate, $output);
                    break;
                case 'publish':
                    $published = true;
                    break;
                default:
                    // Enhance log context with entry information
                    $logData = LogContextHelper::enhanceWithEntryContext(
                        ['status' => $status]
                    );

                    // Log warning for unsupported status
                    Log::warning(
                        LogContextHelper::formatMessageWithEntry(
                            "BaseEntryCreator::mapStatusAndVisibility: Unsupported wp:status='$status', importing it unpublished",
                            $logData['page_url']
                        ),
                        $logData['context']
                    );
            }

            $hasEditorsOnly = $blueprint->hasField('editors_only') === true;

            // Fail closed on an item WP-Members gates that is published now, or will be by
            // its schedule, rather than make it public
            if (($published || $scheduledByPublishAt) && ! $editorsOnly && self::isWpMembersGated($wpmemBlock)) {
                $editorsOnly = true;

                // Name the item, so its owner can decide how it migrates
                $this->reportWpMembersGate(
                    'BaseEntryCreator::mapStatusAndVisibility',
                    $wpmemBlock,
                    $hasEditorsOnly ? 'Editors Only' : ($scheduledByPublishAt ? 'unpublished and unscheduled' : 'unpublished'),
                    $output
                );

                // Without the switch it imports unpublished, so record it for the run's summary too
                if (! $hasEditorsOnly) {
                    // Nothing may publish it later either, so it carries no schedule
                    $publishAt = null;

                    $pageUrl = ProcessingContext::getWordPressPageLink();

                    ImportWarningManager::addWarning('content', 'gated_without_editors_only', [
                        'collection' => $collectionHandle,
                        'item' => $pageUrl !== null && $pageUrl !== '' ? $pageUrl : 'this item',
                        'wpmem_block' => \trim($wpmemBlock),
                    ]);
                }
            } elseif ($editorsOnly && ! $hasEditorsOnly) {
                // A private item has nowhere to be Editors Only, so name it as it imports unpublished
                $this->reportPrivateWithoutEditorsOnly($collectionHandle, $output);
            }

            // A blueprint without the switch cannot keep an entry from the public, so leave it unpublished
            if ($editorsOnly && ! $hasEditorsOnly) {
                $published = false;
            }

            // Write the schedule even when there is none, so an overwrite clears a stored one (#1217)
            if ($blueprint->hasField('publish_at') === true) {
                $data['publish_at'] = $publishAt;
            }

            $data['published'] = $published;

            if ($hasEditorsOnly) {
                $data['editors_only'] = $editorsOnly;
            }

            // Map wp:post_password to password_protected and visibility_password
            if ($blueprint->hasField('password_protected') === true) {
                if ($postPassword !== '') {
                    $data['password_protected'] = true;
                    if ($blueprint->hasField('visibility_password') === true) {
                        $hashedPassword = Hash::make($postPassword);
                        $data['visibility_password'] = $hashedPassword;
                        $data['is_password_hashed'] = true;
                    }
                } else {
                    $data['password_protected'] = false;
                }
            }

            // Map wp:post_date to date for a post scheduled by status rather than by publish_at, and
            // write it empty for any other, so an overwrite clears a stored schedule (#1251)
            if ($blueprint->hasField('publish_at') !== true && $blueprint->hasField('date') === true) {
                $data['date'] = $status === 'future' && $postDate !== '' ? $this->localDateInUtc($postDate) : null;
            }
        } else {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                ['collection_handle' => $collectionHandle]
            );

            // Log warning for missing blueprint
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    "BaseEntryCreator::mapStatusAndVisibility: No blueprint found for collection '$collectionHandle'",
                    $logData['page_url']
                ),
                $logData['context']
            );
        }

        return $isScheduledPost;
    }

    /**
     * Whether a `future` post in this collection is kept hidden by its entry date.
     *
     * Statamic hides a published entry dated in the future only in a dated collection
     * whose future date behavior is `private`, and only once the entry has a date,
     * so a post date that cannot be read does not qualify.
     *
     * @param  ?EntryCollection  $collection  The collection, or null when it was not found
     * @param  string  $postDate  The wp:post_date value
     * @return bool True when a published entry with this post date stays hidden until then
     */
    private function holdsFutureEntriesPrivate(
        ?EntryCollection $collection,
        string $postDate
    ): bool {
        // ---
        // Only a found collection has the blueprint that leads here, so the guard is
        // for the type the lookup declares and never reads a missing collection
        // ---
        // @pest-mutate-ignore: InstanceOfToTrue
        return $collection instanceof EntryCollection
            && $collection->dated() === true
            && $collection->futureDateBehavior() === 'private'
            && $this->formatPublishAt($postDate, new DateTimeZone('UTC')) !== null;
    }

    /**
     * Report a `future` post imported as a draft because nothing can schedule it.
     *
     * The entry's blueprint has no `publish_at` field, and its collection does not
     * keep future-dated entries private, so the import cannot hold it back until its
     * WordPress time. The report names the item and that time, so an editor can
     * publish it then, and the run's summary lists it with the others.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $postDate  The wp:post_date value
     * @param  OutputInterface  $output  Console output interface
     */
    private function reportUnscheduledFuturePost(
        string $collectionHandle,
        string $postDate,
        OutputInterface $output
    ): void {
        // Enhance log context with entry information
        $logData = LogContextHelper::enhanceWithEntryContext(
            [
                'collection_handle' => $collectionHandle,
                'post_date' => $postDate,
            ]
        );

        Log::warning(
            LogContextHelper::formatMessageWithEntry(
                "BaseEntryCreator::mapStatusAndVisibility: Scheduled for '{$postDate}', but the '{$collectionHandle}' blueprint has no publish_at and the collection does not hide future-dated entries, so it imports as a draft",
                $logData['page_url']
            ),
            $logData['context']
        );

        $pageUrl = $logData['page_url'];
        $item = $pageUrl !== null && $pageUrl !== '' ? $pageUrl : 'this item';

        // Record it for the run's summary
        ImportWarningManager::addWarning('content', 'unscheduled_future_post', [
            'collection' => $collectionHandle,
            'item' => $item,
            'post_date' => $postDate,
        ]);

        $output->writeln(\sprintf(
            '<comment>Imported as draft: %s was scheduled for %s, and %s cannot schedule it; publish it then.</comment>',
            $item,
            $postDate !== '' ? $postDate : 'an unreadable time',
            $collectionHandle
        ));
    }

    /**
     * Report a `private` item imported unpublished because its blueprint has no `editors_only`.
     *
     * WordPress showed the item only to signed-in editors. Without the switch the
     * entry can only be public or unpublished, so it imports unpublished, and the
     * report names it so its owner can decide how it migrates. The run's summary
     * lists it with the others.
     *
     * @param  string  $collectionHandle  The collection handle
     * @param  OutputInterface  $output  Console output interface
     */
    private function reportPrivateWithoutEditorsOnly(
        string $collectionHandle,
        OutputInterface $output
    ): void {
        // Enhance log context with entry information
        $logData = LogContextHelper::enhanceWithEntryContext(
            ['collection_handle' => $collectionHandle]
        );

        Log::warning(
            LogContextHelper::formatMessageWithEntry(
                "BaseEntryCreator::mapStatusAndVisibility: WordPress keeps this item private, and the '{$collectionHandle}' blueprint has no editors_only, so it imports unpublished",
                $logData['page_url']
            ),
            $logData['context']
        );

        $pageUrl = $logData['page_url'];
        $item = $pageUrl !== null && $pageUrl !== '' ? $pageUrl : 'this item';

        // Record it for the run's summary
        ImportWarningManager::addWarning('content', 'private_without_editors_only', [
            'collection' => $collectionHandle,
            'item' => $item,
        ]);

        $output->writeln(\sprintf(
            '<comment>Imported as unpublished: WordPress keeps %s private, and %s has no Editors Only switch.</comment>',
            $item,
            $collectionHandle
        ));
    }

    /**
     * Resolve the `publish_at` value for a `future` post.
     *
     * Returns the time in UTC, in the Date fieldtype's `Y-m-d H:i` save format. The
     * host app runs with `app.timezone` UTC, and the fieldtype reads a saved string
     * in that zone, so `wp:post_date_gmt` is the right source. WordPress writes an
     * all-zero GMT date for a post it never scheduled, and the export records no
     * site timezone, so the fallback reads `wp:post_date` in the zone the UAMS sites keep,
     * `WordPressTime::SITE_TIMEZONE`, and logs that it did. A date before year 1000, which is what
     * WordPress's all-zero placeholder parses to, counts as unreadable, so it can
     * never produce a publish time that is already due.
     *
     * @param  string  $postDateGmt  The wp:post_date_gmt value
     * @param  string  $postDate  The wp:post_date value
     * @return ?string The publish time, or null when neither date can be read
     */
    protected function resolveScheduledPublishAt(
        string $postDateGmt,
        string $postDate
    ): ?string {
        $utc = new DateTimeZone('UTC');

        // Prefer the GMT date
        $publishAt = $this->formatPublishAt($postDateGmt, $utc);
        if ($publishAt !== null) {
            return $publishAt;
        }

        // Fall back to the local date, read in the site's zone (#1177)
        $publishAt = $this->formatPublishAt($postDate, $utc, new DateTimeZone(WordPressTime::SITE_TIMEZONE));

        // Enhance log context with entry information
        $logData = LogContextHelper::enhanceWithEntryContext(
            [
                'post_date_gmt' => $postDateGmt,
                'post_date' => $postDate,
                'publish_at' => $publishAt,
            ]
        );

        // Log that the scheduled time is approximate, or missing
        Log::warning(
            LogContextHelper::formatMessageWithEntry(
                $publishAt !== null
                    ? 'BaseEntryCreator::resolveScheduledPublishAt: No usable wp:post_date_gmt, so publish_at reads wp:post_date as Central time'
                    : 'BaseEntryCreator::resolveScheduledPublishAt: No readable post date, so publish_at is empty and the entry stays a draft',
                $logData['page_url']
            ),
            $logData['context']
        );

        return $publishAt;
    }

    /**
     * Format a WordPress date string as a UTC `publish_at` value.
     *
     * @param  string  $date  The date string
     * @param  DateTimeZone  $utc  The UTC zone
     * @param  DateTimeZone|null  $readIn  The zone the string is in, UTC when null
     * @return ?string The `Y-m-d H:i` value, or null when the string is empty, unparsable or before year 1000
     */
    private function formatPublishAt(string $date, DateTimeZone $utc, ?DateTimeZone $readIn = null): ?string
    {
        // An empty string would parse as now, and so would one of NUL bytes, which trim() strips
        if (\trim($date) === '') {
            return null;
        }

        try {
            $time = new DateTimeImmutable($date, $readIn ?? $utc)->setTimezone($utc);
        } catch (Exception) {
            return null;
        }

        // ---
        // WordPress's all-zero placeholder parses to a year before 1. A year string
        // compares as a number either way.
        // ---
        // @pest-mutate-ignore: RemoveIntegerCast
        if ((int) $time->format('Y') < 1000) {
            return null;
        }

        return $time->format('Y-m-d H:i');
    }

    /**
     * Extract the post's GMT date string from WordPress XML.
     *
     * @param  SimpleXMLElement  $xmlElement  The WordPress XML element (post, page, etc.)
     * @return string The wp:post_date_gmt value, or an empty string if not found
     */
    protected function extractPostDateGmtString(
        SimpleXMLElement $xmlElement
    ): string {
        // Extract wp:post_date_gmt using XpathHelper for consistency
        return XpathHelper::getStringValue(
            $xmlElement,
            'wp:post_date_gmt'
        );
    }

    /**
     * Generate a slug and ID for entries.
     *
     * @param  string  $baseSlug  The base slug from WordPress
     * @param  string  $postId  The WordPress post ID
     * @param  ?string  $title  The post title to use for slug generation when baseSlug is empty
     * @return list{string, string} Entry slug and unique entry ID
     */
    protected function generateSlugAndId(
        string $baseSlug,
        string $postId,
        ?string $title = null
    ): array {
        return SlugGenerator::generateSlugAndId(
            $baseSlug,
            $postId,
            $title
        );
    }

    /**
     * Extract post date string from WordPress XML with fallback to pubDate.
     *
     * Extracts the wp:post_date value from the XML element and falls back to
     * the pubDate element if post_date is empty. This ensures consistent date
     * handling across all entry creators.
     *
     * @param  SimpleXMLElement  $xmlElement  The WordPress XML element (post, page, etc.)
     * @return string The post date string or empty string if not found
     */
    protected function extractPostDateString(
        SimpleXMLElement $xmlElement
    ): string {
        // Extract wp:post_date using XpathHelper for consistency
        $postDate = XpathHelper::getStringValue(
            $xmlElement,
            'wp:post_date'
        );

        // Check if post_date is empty
        if ($postDate === '') {
            // Fall back to pubDate
            return (string) ($xmlElement->pubDate ?? '');
        }

        // Return the post date string
        return $postDate;
    }

    /**
     * Extract post modified date string from WordPress XML.
     *
     * Extracts the wp:post_modified value from the XML element. This ensures
     * consistent date handling across all entry creators, matching the logic
     * used for wp:post_date.
     *
     * @param  SimpleXMLElement  $xmlElement  The WordPress XML element (post, page, etc.)
     * @return string The post modified date string or empty string if not found
     */
    protected function extractPostModifiedDateString(
        SimpleXMLElement $xmlElement
    ): string {
        // Extract wp:post_modified using XpathHelper for consistency
        $postModified = XpathHelper::getStringValue(
            $xmlElement,
            'wp:post_modified'
        );

        // Return the post modified date string
        return $postModified;
    }

    /**
     * Add updated_at field to entry data from WordPress XML element.
     *
     * Extracts the wp:post_modified value from the WordPress XML element,
     * converts it to a UNIX timestamp, and adds it to the entry data array as
     * the updated_at field. An item with no modified date, or one that cannot be
     * parsed, gets a null, so an overwrite clears the time an earlier import stored
     * (#1251); Statamic then reads the time from the entry's file. Logs a date it
     * cannot parse.
     *
     * @param  array<int|string, mixed>  &$data  The entry data array (passed by reference)
     * @param  SimpleXMLElement  $xmlElement  The WordPress XML element (post, page, etc.)
     * @param  string  $methodName  The name of the calling method for logging
     *                              (e.g., 'PostEntryCreator::createEntries')
     */
    protected function addUpdatedAtField(
        array &$data,
        SimpleXMLElement $xmlElement,
        string $methodName
    ): void {
        // Start from an empty value, which clears a stored one where no date can be read
        $data['updated_at'] = null;

        // Extract post modified date string from WordPress XML
        $postModifiedDate = $this->extractPostModifiedDateString($xmlElement);

        // Check if post modified date is available
        if ($postModifiedDate === '') {
            // Return early if no modified date available
            return;
        }

        try {
            // Convert the local modified time, read in the site's zone, to a UNIX timestamp (#1177)
            $modifiedDateTime = WordPressTime::fromLocal($postModifiedDate);
            $data['updated_at'] = $modifiedDateTime->getTimestamp();
        } catch (Exception $exception) {
            // Enhance log context with entry information
            $logData = LogContextHelper::enhanceWithEntryContext(
                [
                    'post_modified_date' => $postModifiedDate,
                    'error' => $exception->getMessage(),
                ]
            );

            // Log warning for failed date parsing
            Log::warning(
                LogContextHelper::formatMessageWithEntry(
                    "{$methodName}: Failed to parse post modified date string for updated_at field",
                    $logData['page_url']
                ),
                $logData['context']
            );
        }
    }

    /**
     * Read a WordPress local time in the site's zone and return it in UTC (#1177).
     *
     * @param  string  $local  The local time
     * @return string The time in UTC, as `Y-m-d H:i:s`, or the string unchanged when it cannot be read
     */
    protected function localDateInUtc(string $local): string
    {
        try {
            return WordPressTime::fromLocal($local)->format('Y-m-d H:i:s');
        } catch (Exception) {
            return $local;
        }
    }

    /**
     * Create a DateTime object for scheduled posts.
     *
     * @param  string  $dateStr  The date string from WordPress
     * @param  bool  $isScheduledPost  Whether to create a date object (e.g., for wp:status=future)
     * @return ?DateTime The DateTime object or null if not needed
     */
    protected function createEntryDate(
        string $dateStr,
        bool $isScheduledPost
    ): ?DateTime {
        if ($isScheduledPost && $dateStr !== '') {
            return WordPressTime::fromLocal($dateStr);
        }

        return null;
    }
}
