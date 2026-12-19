<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Backfill;

use Illuminate\Support\Facades\File;
use Statamic\Entries\Entry;
use Statamic\Facades\YAML;
use Throwable;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\RedirectRuleGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\WordPressSource;

/**
 * Writes `wordpress_source` on an entry imported before the key existed (#930).
 *
 * Such an entry holds the bare `wordpress_post_id` and the page's `original_wordpress_url`. The id is copied, and
 * the source site is the one the entry's URL belongs to among the sites the caller names. The URL alone cannot say
 * where a subdirectory site's address ends and the page's path begins, so the sites are asked for, not guessed.
 *
 * The bare id is removed only when asked, and only after the key has been read back from the entry's file.
 *
 * @phpstan-import-type Source from WordPressSource
 */
final readonly class WordPressSourceBackfill
{
    /**
     * The collections whose bare id stays, because a later import still finds their entries by it.
     *
     * A location is matched on it, so without it a re-import would create a second entry. A redirect domain entry
     * is taken for an imported one only while it holds it, so without it a rule deleted at the source stays enabled.
     *
     * @var list<string>
     */
    public const array KEEPS_POST_ID = [
        'clinical_locations',
        RedirectRuleGlobalCreator::DOMAIN_COLLECTION,
    ];

    /**
     * Create a backfill.
     *
     * @param  list<string>  $siteKeys  The source sites, as {@see WordPressSource::siteKey()} gives them
     * @param  bool  $dropPostId  Whether to remove `wordpress_post_id` once the key is on the entry
     * @param  bool  $dryRun  Whether to report without writing
     */
    public function __construct(
        private array $siteKeys,
        private bool $dropPostId,
        private bool $dryRun
    ) {}

    /**
     * Stamp one entry, and drop its bare id when asked.
     *
     * @param  Entry  $entry  The entry
     * @return ?WordPressSourceBackfillResult What was done, or null for an entry no import wrote
     */
    public function backfill(
        Entry $entry
    ): ?WordPressSourceBackfillResult {
        $stored = $entry->get(WordPressSource::KEY);
        $postId = $entry->get('wordpress_post_id');

        // An entry authored in the Control Panel holds none of the three
        if ($stored === null && $postId === null && $entry->get('original_wordpress_url') === null) {
            return null;
        }

        $source = WordPressSource::read($stored);
        $stamp = $source === null;

        // Build the key from the bare id and the site the entry came from
        if ($source === null) {
            $id = self::positiveId($postId);

            if ($id === null) {
                return WordPressSourceBackfillResult::reported($postId === null
                    ? 'it has no wordpress_post_id; import it again to stamp it'
                    : 'its wordpress_post_id is not a WordPress post id');
            }

            $site = $this->siteOf($entry);

            if ($site === null) {
                return WordPressSourceBackfillResult::reported("post {$id}: its original_wordpress_url is on none of the sites given");
            }

            $source = WordPressSource::make($site, $id, WordPressSource::POST);
        }

        // Both sides are collection handles, so a loose match accepts the same ones
        // @pest-mutate-ignore: TrueToFalse
        $drop = $this->dropPostId && $postId !== null && ! \in_array($entry->collectionHandle(), self::KEEPS_POST_ID, true);

        // A bare id the key does not carry would be lost
        if ($drop && ($source['type'] !== WordPressSource::POST || $source['id'] !== self::positiveId($postId))) {
            return WordPressSourceBackfillResult::reported("its wordpress_source names {$source['type']} {$source['id']}, which its wordpress_post_id does not match; both were kept");
        }

        if ($this->dryRun || (! $stamp && ! $drop)) {
            return WordPressSourceBackfillResult::done($stamp, $drop);
        }

        return $this->write($entry, $source, $stamp, $drop);
    }

    /**
     * Write the key, read it back from the file, then remove the bare id.
     *
     * The saves raise no events, so nothing but these keys changes on the entry.
     *
     * @param  Entry  $entry  The entry
     * @param  Source  $source  The value the entry should hold
     * @param  bool  $stamp  Whether the value is still to be written
     * @param  bool  $drop  Whether to remove the bare id
     * @return WordPressSourceBackfillResult What was done
     */
    private function write(
        Entry $entry,
        array $source,
        bool $stamp,
        bool $drop
    ): WordPressSourceBackfillResult {
        $stamped = false;

        try {
            if ($stamp) {
                $entry->set(WordPressSource::KEY, $source);
                $entry->saveQuietly();
            }

            // The file is what the next process reads, so it decides whether the bare id can go
            if (self::storedSource($entry) !== $source) {
                return WordPressSourceBackfillResult::failed(false, 'its file does not hold the wordpress_source written to it');
            }

            $stamped = $stamp;

            if ($drop) {
                $entry->remove('wordpress_post_id');
                $entry->saveQuietly();
            }
        } catch (Throwable $throwable) {
            // One entry that cannot be written must not stop the rest, and its message names the cause
            return WordPressSourceBackfillResult::failed($stamped, "it could not be written: {$throwable->getMessage()}");
        }

        return WordPressSourceBackfillResult::done($stamped, $drop);
    }

    /**
     * The `wordpress_source` an entry's file holds.
     *
     * @param  Entry  $entry  The entry
     * @return ?Source The value, or null when the file holds none
     */
    private static function storedSource(
        Entry $entry
    ): ?array {
        $path = $entry->path();

        if (! \is_string($path)) {
            return null;
        }

        return WordPressSource::read(YAML::parse(File::get($path))[WordPressSource::KEY] ?? null);
    }

    /**
     * The source site an entry came from.
     *
     * A location stores it already. Any other entry's is the longest given site its URL is on, so a page of
     * `uamshealth.com/northwest` is not taken for one of `uamshealth.com`.
     *
     * @param  Entry  $entry  The entry
     * @return ?string The site key, or null when no given site matches
     */
    private function siteOf(
        Entry $entry
    ): ?string {
        $storedSite = $entry->get('wordpress_source_site');

        if (\is_string($storedSite) && $storedSite !== '') {
            return $storedSite;
        }

        $url = $entry->get('original_wordpress_url');
        $page = \is_string($url) ? WordPressSource::siteKey($url) : null;
        $match = null;

        foreach ($this->siteKeys as $siteKey) {
            // The slash keeps `/northwest` from matching `/northwest-clinic`, and an entry with no usable URL
            // from matching any site. Two given sites of one length that both match are the same site
            // @pest-mutate-ignore: GreaterToGreaterOrEqual
            if (\str_starts_with("{$page}/", "{$siteKey}/") && ($match === null || \strlen($siteKey) > \strlen($match))) {
                $match = $siteKey;
            }
        }

        return $match;
    }

    /**
     * Read a stored post id.
     *
     * @param  mixed  $value  The stored value, an integer or a string of digits
     * @return ?int The id, or null when the value names no post
     */
    private static function positiveId(
        mixed $value
    ): ?int {
        if (\is_string($value) && \ctype_digit($value)) {
            $value = (int) $value;
        }

        return \is_int($value) && $value > 0 ? $value : null;
    }
}
