<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Entries\Concerns;

use Illuminate\Support\Str;
use SimpleXMLElement;
use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\DeferredProcessing\UnresolvedFindADocLinks;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\Utilities\VideoSetType;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ClassicQuotes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ContentProcessor;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\RichTextFieldSets;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\VideoIframes;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Reads a Find-a-Doc item's terms and postmeta, converts its rich text to Bard, and
 * reports the values its mappers left out (wordpress-importer#7, #8).
 *
 * The using creator names what its items are called with an `ITEM_LABEL` constant,
 * which heads each console line and titles an untitled item.
 */
trait ReadsFindADocItems
{
    /**
     * Check if content is empty or the default empty message.
     *
     * @param  array<int|string, mixed>  $content  The parsed content
     * @return bool True if empty or default message, false otherwise
     */
    abstract protected function isEmptyContent(array $content): bool;

    /**
     * The export's terms, by parser, taxonomy and term id, so each list is read once.
     *
     * @var array<int, array<string, array<array-key, array{slug: string, name: string}>>>
     */
    private array $exportTerms = [];

    /**
     * The export's term meta values, by parser, taxonomy, meta key and term id, so each is read once.
     *
     * @var array<int, array<string, array<string, array<array-key, string>>>>
     */
    private array $exportTermMeta = [];

    /**
     * The export's terms in one taxonomy, read once per parser.
     *
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  string  $taxonomy  The WordPress taxonomy
     * @return array<array-key, array{slug: string, name: string}> The terms, by term id
     */
    protected function exportTerms(
        XmlParser $xmlParser,
        string $taxonomy
    ): array {
        $key = spl_object_id($xmlParser);

        // A new parser is a new export, so the terms read from the last one are dropped
        if (! isset($this->exportTerms[$key])) {
            $this->exportTerms = [];
        }

        if (isset($this->exportTerms[$key][$taxonomy])) {
            return $this->exportTerms[$key][$taxonomy];
        }

        $terms = [];

        foreach ($xmlParser->getTerms() as $term) {
            if (! $term instanceof SimpleXMLElement || XpathHelper::getStringValue($term, 'wp:term_taxonomy') !== $taxonomy) {
                continue;
            }

            $terms[XpathHelper::getStringValue($term, 'wp:term_id')] = [
                'slug' => XpathHelper::getStringValue($term, 'wp:term_slug'),
                'name' => XpathHelper::getStringValue($term, 'wp:term_name'),
            ];
        }

        $this->exportTerms[$key][$taxonomy] = $terms;

        return $terms;
    }

    /**
     * One `<wp:termmeta>` value of the export's terms in a taxonomy, read once per parser.
     *
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  string  $taxonomy  The WordPress taxonomy
     * @param  string  $metaKey  The term meta key
     * @return array<array-key, string> The value, by term id; a term without the key is left out
     */
    protected function exportTermMeta(
        XmlParser $xmlParser,
        string $taxonomy,
        string $metaKey
    ): array {
        $key = spl_object_id($xmlParser);

        // A new parser is a new export, so the values read from the last one are dropped
        if (! isset($this->exportTermMeta[$key])) {
            $this->exportTermMeta = [];
        }

        if (isset($this->exportTermMeta[$key][$taxonomy][$metaKey])) {
            return $this->exportTermMeta[$key][$taxonomy][$metaKey];
        }

        $values = [];

        foreach ($xmlParser->getTerms() as $term) {
            if (! $term instanceof SimpleXMLElement || XpathHelper::getStringValue($term, 'wp:term_taxonomy') !== $taxonomy) {
                continue;
            }

            // Each meta entry is a key and a value; the first entry with the key is the term's
            foreach (XpathHelper::xpathElements($term, 'wp:termmeta') as $meta) {
                if (XpathHelper::getStringValue($meta, 'wp:meta_key') === $metaKey) {
                    $values[XpathHelper::getStringValue($term, 'wp:term_id')] = XpathHelper::getStringValue($meta, 'wp:meta_value');

                    break;
                }
            }
        }

        $this->exportTermMeta[$key][$taxonomy][$metaKey] = $values;

        return $values;
    }

    /**
     * Read an item's `<category>` elements.
     *
     * @param  SimpleXMLElement  $item  The item's `<item>` element
     * @return list<array{taxonomy: string, slug: string, name: string}> Each term's taxonomy, slug and name
     */
    protected function categories(
        SimpleXMLElement $item
    ): array {
        $categories = [];

        foreach (XpathHelper::xpathElements($item, 'category[@domain]') as $category) {
            $categories[] = [
                'taxonomy' => (string) $category['domain'],
                'slug' => (string) $category['nicename'],
                'name' => trim((string) $category),
            ];
        }

        return $categories;
    }

    /**
     * Read an item's postmeta, keeping the first value of each key.
     *
     * @param  SimpleXMLElement  $item  The item's `<item>` element
     * @return array<string, string> The values, by meta key
     */
    protected function postMeta(
        SimpleXMLElement $item
    ): array {
        $meta = [];

        foreach (XpathHelper::xpathElements($item, 'wp:postmeta') as $row) {
            $key = XpathHelper::getStringValue($row, 'wp:meta_key');

            if ($key !== '' && ! \array_key_exists($key, $meta)) {
                $value = XpathHelper::getStringValue($row, 'wp:meta_value');
                $meta[$key] = Str::trim($value) === '' ? '' : $value;
            }
        }

        return $meta;
    }

    /**
     * Convert a rich-text value to Bard, with only the sets its field declares.
     *
     * A set in a field that allows none ends its page in a server error. Where the
     * field declares no `table` set, a table's text is kept as paragraphs and lists.
     * An image, or any other set, the field does not declare is left out. Each is
     * reported, naming the field and the item (#1342).
     *
     * @param  string  $html  The HTML
     * @param  string  $field  The field the value goes into, for the report
     * @param  string  $warnings  What the item's content warning types start with, such as `provider`
     * @param  string  $site  The Statamic site handle
     * @param  AssetImporter  $assetImporter  Service for importing assets
     * @param  OutputInterface  $output  Console output
     * @param  XmlParser  $xmlParser  Parser instance for accessing WordPress XML data
     * @param  string  $title  The item's title
     * @param  string  $postId  The WordPress post id
     * @param  string  $link  The item's URL
     * @param  array<string, mixed>  $data  The entry data so far
     * @param  string  $collectionHandle  The collection handle
     * @param  string  $entrySlug  The entry slug
     * @param  string  $entryId  The entry id
     * @param  ContentProcessor  $contentProcessor  Converts rich text to Bard
     * @return ?array<int|string, mixed> The Bard document, or null when the value converts to nothing
     */
    protected function toBard(
        string $html,
        string $field,
        string $warnings,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output,
        XmlParser $xmlParser,
        string $title,
        string $postId,
        string $link,
        array $data,
        string $collectionHandle,
        string $entrySlug,
        string $entryId,
        ContentProcessor $contentProcessor
    ): ?array {
        // Empty editor formatting is no update. Keep media and WordPress block markup
        // available to the converter, even when there is no plain text.
        $body = preg_replace('~</?(?:p|br|span|div|strong|em|b|i|u|s|a|ol|ul|li|blockquote|h[1-6])\b[^>]*>~i', '', $html);
        if (Str::trim(html_entity_decode($body ?? $html, ENT_QUOTES | ENT_HTML5, 'UTF-8')) === '') {
            return null;
        }

        // Keep a table as text, unless the field declares a set for it
        $blueprint = $data['blueprint'] ?? null;
        $declared = RichTextFieldSets::declaredBy($collectionHandle, \is_string($blueprint) ? $blueprint : '', $field);
        // Only the handle itself equals it, loosely as well
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: TrueToFalse
        $holdsTables = \in_array('table', $declared, true);
        // Any number below one means that no table was rewritten
        // owner: @joshdaugherty, review: 2027-06-30
        // @pest-mutate-ignore: DecrementInteger
        $tables = $holdsTables ? 0 : RichTextFieldSets::countTables($html);

        $convert = fn (): array => $contentProcessor->process(
            $tables > 0 ? RichTextFieldSets::withoutTables($html) : $html,
            $site,
            $assetImporter,
            $output,
            $xmlParser,
            $title !== '' ? $title : 'Untitled '.static::ITEM_LABEL,
            $postId,
            $link,
            [],
            $xmlParser->getTerms(),
            [],
            $data,
            $collectionHandle,
            $entrySlug,
            $entryId
        );
        $convertQuotes = fn (): array => \array_intersect(['pull_quote'], $declared) === []
            ? ClassicQuotes::withoutSets($convert)
            : $convert();
        $parsed = \array_intersect([VideoSetType::YOUTUBE, VideoSetType::VIMEO], $declared) === []
            ? VideoIframes::withoutSets($convertQuotes)
            : $convertQuotes();
        $content = $parsed['content'] ?? [];

        if (! \is_array($content) || $this->isEmptyContent($content)) {
            return null;
        }

        // Leave out each set the field does not declare, and tell an editor about it and about a table kept as text
        ['content' => $content, 'removed' => $removed] = RichTextFieldSets::withoutOtherSets($content, $declared);
        $page = $link === '' ? '' : " (page: {$link})";

        $this->report(
            "{$warnings}_values_not_imported",
            '; not imported',
            array_map(static fn (string $set): string => "{$field}: {$set}, which the field cannot hold{$page}", $removed),
            $site,
            $postId,
            $title,
            $output
        );

        if ($tables > 0) {
            $this->report(
                "{$warnings}_values_to_check",
                '',
                ["{$field}: ".($tables === 1 ? 'a table is' : "{$tables} tables are")." kept as text, one paragraph per cell{$page}"],
                $site,
                $postId,
                $title,
                $output
            );
        }

        return $content === [] ? null : $content;
    }

    /**
     * Record each value a mapper reported, for the run's summary.
     *
     * @param  string  $type  The content warning type
     * @param  string  $suffix  What the console line adds after the description
     * @param  list<string>  $details  A description of each value
     * @param  string  $site  The Statamic site handle
     * @param  string  $postId  The WordPress post id
     * @param  string  $title  The item's title
     * @param  OutputInterface  $output  Console output
     */
    protected function report(
        string $type,
        string $suffix,
        array $details,
        string $site,
        string $postId,
        string $title,
        OutputInterface $output
    ): void {
        foreach ($details as $detail) {
            ImportWarningManager::addWarning(
                'content',
                $type,
                [
                    'site' => $site,
                    'post_id' => $postId,
                    'title' => $title,
                    'detail' => $detail,
                ]
            );
            $output->writeln('<comment>'.static::ITEM_LABEL." {$postId} '{$title}': {$detail}{$suffix}.</comment>");
        }
    }

    /**
     * Note an item the run read, so a link to it is not reported as a link to nothing (#816).
     *
     * @param  string  $collection  The collection the item is imported into
     * @param  string  $site  The Statamic site handle
     * @param  string  $postId  The WordPress post id
     */
    protected function recordRunPost(
        string $collection,
        string $site,
        string $postId
    ): void {
        UnresolvedFindADocLinks::recordPost($collection, $site, $postId);
    }

    /**
     * Hold an item's links no entry resolved, for the final pass to report (#816).
     *
     * @param  string  $type  The content warning type the item's values are reported under
     * @param  string  $collection  The collection the item is imported into
     * @param  string  $site  The Statamic site handle
     * @param  string  $postId  The WordPress post id
     * @param  string  $title  The item's title
     * @param  list<array{key: string, collection: string, posts: non-empty-list<string>, field?: string, slots?: list<array{entry: string}|array{post: string}>}>  $missing  Each field's posts no entry carries
     */
    protected function holdUnresolvedLinks(
        string $type,
        string $collection,
        string $site,
        string $postId,
        string $title,
        array $missing
    ): void {
        UnresolvedFindADocLinks::add($type, $collection, static::ITEM_LABEL, $site, $postId, $title, $missing);
    }
}
