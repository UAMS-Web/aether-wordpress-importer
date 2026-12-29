<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing;

use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\DefaultSiteCollections;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;

/**
 * Reports the Find-a-Doc links no entry resolved, once every collection has been imported (#816).
 *
 * A Find-a-Doc link field holds WordPress post ids. An id whose post the run carried but
 * did not import as an entry is a failure someone should look at, so it is reported one
 * link at a time, naming the item. An id that names no post the run carried of the target
 * type at all points at a post deleted since, or at a revision ACF saved into the field:
 * on uamshealth.com there are about 4,000 of these. They are reported once per field per
 * source collection, with the count, and the ids in the warning's detail.
 *
 * Telling the two apart needs the whole run, so each Find-a-Doc creator records every post
 * it reads with `recordPost()`, each unresolved link is held with `add()`, and the final
 * deferred pass reports them with `resolve()`. Neither kind of link is written.
 */
class UnresolvedFindADocLinks
{
    /**
     * The posts the run read, as `collection::site::post id` keys.
     *
     * @var array<string, true>
     */
    private static array $posts = [];

    /**
     * The unresolved links, each with the item that holds them.
     *
     * @var list<array{type: string, source: string, label: string, site: string, post_id: string, title: string, key: string, collection: string, posts: non-empty-list<string>, field?: string, slots?: list<array{entry: string}|array{post: string}>}>
     */
    private static array $links = [];

    /**
     * Note a post the run read, whether or not it imports.
     *
     * @param  string  $collection  The collection the post is imported into
     * @param  string  $site  The handle of the site its entry is written to
     * @param  string  $postId  The WordPress post id
     */
    public static function recordPost(
        string $collection,
        string $site,
        string $postId
    ): void {
        // Only isset() reads the map, and it is true for a stored false as well
        // @pest-mutate-ignore: TrueToFalse
        self::$posts["{$collection}::{$site}::{$postId}"] = true;
    }

    /**
     * Hold the links of one item that no entry resolved.
     *
     * @param  string  $type  The warning type the item's values are reported under
     * @param  string  $source  The collection the item is imported into
     * @param  string  $label  What the item is called in a console line
     * @param  string  $site  The site handle
     * @param  string  $postId  The item's WordPress post id
     * @param  string  $title  The item's title
     * @param  list<array{key: string, collection: string, posts: non-empty-list<string>, field?: string, slots?: list<array{entry: string}|array{post: string}>}>  $missing  Each field's unresolved posts, in WordPress order, with the entry field and its whole order when they can be kept (#955)
     */
    public static function add(
        string $type,
        string $source,
        string $label,
        string $site,
        string $postId,
        string $title,
        array $missing
    ): void {
        foreach ($missing as $link) {
            self::$links[] = [
                'type' => $type,
                'source' => $source,
                'label' => $label,
                'site' => $site,
                'post_id' => $postId,
                'title' => $title,
                ...$link,
            ];
        }
    }

    /**
     * Return the held links (for tests and inspection).
     *
     * @return list<array{type: string, source: string, label: string, site: string, post_id: string, title: string, key: string, collection: string, posts: non-empty-list<string>, field?: string, slots?: list<array{entry: string}|array{post: string}>}>
     */
    public static function all(): array
    {
        return self::$links;
    }

    /**
     * Drop the posts that were linked after all from the held links, so they are not reported (#1247).
     *
     * @param  list<array{source: string, post_id: string, field: string, posts: non-empty-list<string>}>  $linked  The posts linked, by the item and field that name them
     * @param  string  $site  The site handle the links are held under
     */
    public static function settle(
        array $linked,
        string $site
    ): void {
        $done = [];

        foreach ($linked as $link) {
            $done["{$link['source']}::{$link['post_id']}::{$link['field']}"] = $link['posts'];
        }

        $remaining = [];

        foreach (self::$links as $link) {
            // Another site's links, and those with no field to write to, were not tried
            $posts = $link['site'] === $site && isset($link['field'])
                ? $done["{$link['source']}::{$link['post_id']}::{$link['field']}"] ?? []
                : [];
            $left = \array_values(\array_diff($link['posts'], $posts));

            if ($left !== []) {
                $remaining[] = [...$link, 'posts' => $left];
            }
        }

        self::$links = $remaining;
    }

    /**
     * Forget the posts read and the links held, at the start of a run.
     */
    public static function clear(): void
    {
        self::$posts = [];
        self::$links = [];
    }

    /**
     * Report the held links of the given site.
     *
     * Another site's links are kept for its own final pass.
     *
     * @param  string  $site  The site handle
     * @param  OutputInterface  $output  Console output interface
     */
    public static function resolve(
        string $site,
        OutputInterface $output
    ): void {
        $remaining = [];
        $groups = [];

        foreach (self::$links as $link) {
            // Keep another site's links for its own pass
            if ($link['site'] !== $site) {
                $remaining[] = $link;

                continue;
            }

            // Split the posts the run carried from those it never read. A provider is read on the
            // default site, whatever site the run targets (#986)
            $readOn = DefaultSiteCollections::for($link['collection'], $site);
            $carried = [];

            foreach ($link['posts'] as $post) {
                if (isset(self::$posts["{$link['collection']}::{$readOn}::{$post}"])) {
                    $carried[] = $post;
                } else {
                    $group = "{$link['type']}::{$link['source']}::{$link['key']}::{$link['collection']}";
                    $groups[$group] ??= ['link' => $link, 'links' => 0];
                    $groups[$group]['links']++;
                    // Only the keys are read, so the value does not matter
                    // @pest-mutate-ignore: TrueToFalse
                    $groups[$group]['posts'][$post] = true;
                }
            }

            // A post the run carried but did not import is reported against the item
            if ($carried !== []) {
                $detail = self::missingNote($link['key'], $link['collection'], $carried);
                ImportWarningManager::addWarning('content', $link['type'], [
                    'site' => $site,
                    'post_id' => $link['post_id'],
                    'title' => $link['title'],
                    'detail' => $detail,
                ]);
                $output->writeln("<comment>{$link['label']} {$link['post_id']} '{$link['title']}': {$detail}; not imported.</comment>");
            }
        }

        // A post the run never read is reported once per field per source collection
        foreach ($groups as ['link' => $link, 'links' => $count, 'posts' => $posts]) {
            $ids = array_map('strval', array_keys($posts));
            sort($ids, SORT_NUMERIC);
            $detail = "{$link['key']}: {$count} ".($count === 1 ? 'link' : 'links')." to posts that are not {$link['collection']} posts in this run";
            ImportWarningManager::addWarning('content', $link['type'], [
                'site' => $site,
                'collection' => $link['source'],
                'field' => $link['key'],
                'target_collection' => $link['collection'],
                'links' => $count,
                'detail' => $detail,
                'post_ids' => $ids,
            ]);
            $output->writeln("<comment>{$link['source']} {$detail}; not imported.</comment>");
        }

        self::$links = $remaining;
    }

    /**
     * Describe the posts of one link that no entry carries.
     *
     * @param  string  $key  The meta key
     * @param  string  $collection  The target collection
     * @param  non-empty-list<string>  $missing  The post ids, in WordPress order
     * @return string The description
     */
    public static function missingNote(
        string $key,
        string $collection,
        array $missing
    ): string {
        return "{$key}: ".(\count($missing) === 1 ? 'post '.$missing[0].' has' : 'posts '.implode(', ', $missing).' have')." no {$collection} entry";
    }
}
