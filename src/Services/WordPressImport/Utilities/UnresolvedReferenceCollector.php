<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

/**
 * Notes what each reference field of one block resolved to while the block is parsed, in WordPress order (#998).
 *
 * The parser tells it every reference it read, found or not, and {@see self::hold()} passes the fields with one
 * still open to {@see UnresolvedReferenceMarkers}, so a later invocation can fill them in.
 *
 * @phpstan-import-type Slot from UnresolvedReferenceMarkers
 */
final class UnresolvedReferenceCollector
{
    /**
     * Each field's references, in WordPress order.
     *
     * @var array<string, non-empty-list<Slot>>
     */
    private array $order = [];

    /**
     * The WordPress type each field with an open reference names.
     *
     * @var array<string, string>
     */
    private array $open = [];

    /**
     * Note a reference that resolved.
     *
     * @param  string  $field  The block's field
     * @param  string  $value  The entry id or term slug written to it
     */
    public function found(
        string $field,
        string $value
    ): void {
        $this->add($field, ['value' => $value]);
    }

    /**
     * Note a reference nothing answers yet.
     *
     * @param  string  $field  The block's field
     * @param  string  $type  {@see WordPressSource::POST} or {@see WordPressSource::TERM}
     * @param  string  $wordPressType  The WordPress post type or taxonomy
     * @param  string  $id  The WordPress id
     * @param  ?string  $placeholder  What the field holds meanwhile, or null when it holds nothing
     * @return bool False when no later import can answer it, because the id is not one or the run names no source site
     */
    public function missing(
        string $field,
        string $type,
        string $wordPressType,
        string $id,
        ?string $placeholder = null
    ): bool {
        $site = ProcessingContext::getSourceSite();

        if ($site === null || ! NewsArticleResolver::isWellFormedId($id)) {
            return false;
        }

        $source = WordPressSource::make($site, (int) $id, $type);

        $this->add($field, $placeholder === null ? ['source' => $source] : ['value' => $placeholder, 'source' => $source]);
        $this->open[$field] = $wordPressType;

        return true;
    }

    /**
     * Hold the fields with an open reference until the block's entry is saved.
     *
     * @param  array<string, mixed>  $block  The parsed block
     */
    public function hold(
        array $block
    ): void {
        $set = $block['id'] ?? null;
        $records = [];

        // A parsed block always has a row id; the check only narrows the type
        if (! \is_string($set)) {
            return;
        }

        foreach ($this->open as $field => $wordPressType) {
            $records[] = [
                'set' => $set,
                'field' => $field,
                'wordpress_type' => $wordPressType,
                'order' => $this->order[$field],
            ];
        }

        UnresolvedReferenceMarkers::hold($set, $records);
    }

    /**
     * Add a reference to its field, once however many times the block names it.
     *
     * @param  string  $field  The block's field
     * @param  Slot  $slot  The reference
     */
    private function add(
        string $field,
        array $slot
    ): void {
        $order = $this->order[$field] ?? [];

        if (! \in_array($slot, $order, true)) {
            $this->order[$field] = [...$order, $slot];
        }
    }
}
