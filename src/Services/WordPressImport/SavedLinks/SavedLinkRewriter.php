<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;

/**
 * Points the links in one entry's saved data at the entries imported from their addresses (#1282).
 *
 * It changes only what the site resolves as a link: a link in Bard text, a Link field, and a link in a table cell.
 * An address in any other field, or written out in text, stays as it is.
 *
 * A Link field holding `statamic://entry::<id>`, which it cannot resolve, is corrected too (#1284).
 */
final class SavedLinkRewriter
{
    /**
     * How many links were changed.
     */
    private int $changed = 0;

    /**
     * The links still holding a WordPress address on a host entries were imported from.
     *
     * @var list<string>
     */
    private array $left = [];

    /**
     * @param  ImportedAddresses  $addresses  The addresses the imported entries came from
     */
    public function __construct(
        private readonly ImportedAddresses $addresses
    ) {}

    /**
     * Rewrite an entry's data.
     *
     * @param  array<int|string, mixed>  $data  The entry's data, by field
     * @return array{data: array<int|string, mixed>, changed: int, left: list<string>} The data, how many links changed, and the addresses left
     */
    public function rewrite(
        array $data
    ): array {
        $this->changed = 0;
        $this->left = [];

        foreach ($data as $field => $value) {
            // `url` is a Link field only in the page builder's sets, which Bard text can hold as well
            $data[$field] = $this->value($value, $field, \in_array($field, ['page_builder', 'content'], true));
        }

        return ['data' => $data, 'changed' => $this->changed, 'left' => $this->left];
    }

    /**
     * Rewrite one value, and everything in it.
     *
     * @param  mixed  $value  The value
     * @param  int|string  $key  Its handle or position
     * @param  bool  $inBuilder  Whether it is in a field that holds page builder sets
     * @return mixed The value, rewritten
     */
    private function value(
        mixed $value,
        int|string $key,
        bool $inBuilder
    ): mixed {
        if (\is_string($value)) {
            return EntryReference::isLinkField($key) && ($key !== 'url' || $inBuilder)
                ? $this->linkField($value)
                : $value;
        }

        if (! \is_array($value)) {
            return $value;
        }

        if ($key === 'table_data') {
            \array_walk_recursive($value, function (mixed &$cell): void {
                $cell = \is_string($cell) ? $this->cell($cell) : $cell;
            });

            return $value;
        }

        // A link mark in Bard text
        if (($value['type'] ?? null) === 'link' && \is_array($value['attrs'] ?? null) && \is_string($value['attrs']['href'] ?? null)) {
            $value['attrs']['href'] = $this->text($value['attrs']['href']);

            return $value;
        }

        foreach ($value as $childKey => $child) {
            $value[$childKey] = $this->value($child, $childKey, $inBuilder);
        }

        return $value;
    }

    /**
     * Rewrite the address of a link in text.
     *
     * @param  string  $address  The address
     * @return string The entry link, or the address when no entry came from it
     */
    private function text(
        string $address
    ): string {
        $id = $this->addresses->find($address);

        if ($id === null) {
            $this->leave($address);

            return $address;
        }

        $this->changed++;

        return EntryReference::TEXT.$id.(ImportedAddresses::split($address)[2] ?? '');
    }

    /**
     * Rewrite the value of a Link field.
     *
     * @param  string  $value  The value
     * @return string The entry link, or an address the field can hold
     */
    private function linkField(
        string $value
    ): string {
        $id = $this->addresses->find($value);
        $suffix = ImportedAddresses::split($value)[2] ?? '';

        // An entry link in the form for text, which the field cannot resolve
        if (\str_starts_with($value, EntryReference::TEXT)) {
            $reference = \substr($value, \strlen(EntryReference::TEXT));
            $id = \substr($reference, 0, \strcspn($reference, '?#'));
            $suffix = \substr($reference, \strlen($id));
        }

        if ($id === null) {
            $this->leave($value);

            return $value;
        }

        // The field cannot hold a query or fragment beside an entry, so it holds the address with them
        $address = $this->addresses->of($id);
        $new = $suffix === '' ? EntryReference::LINK_FIELD.$id : $address.$suffix;

        if ($suffix !== '') {
            // An address already there stays as it is written, and an entry without one leaves nothing to put back
            $new = $address === null || ! \str_starts_with($value, EntryReference::TEXT) ? $value : $new;
            $this->left[] = $new;
        }

        if ($new !== $value) {
            $this->changed++;
        }

        return $new;
    }

    /**
     * Rewrite the links in a table cell's HTML.
     *
     * @param  string  $html  The cell
     * @return string The cell, rewritten
     */
    private function cell(
        string $html
    ): string {
        return \preg_replace_callback(
            '~(\shref=)(["\'])(https?://.*?)\2~i',
            fn (array $matches): string => $matches[1].$matches[2].\htmlspecialchars(
                $this->text(\html_entity_decode($matches[3], ENT_QUOTES | ENT_HTML5)),
                ENT_QUOTES | ENT_HTML5
            ).$matches[2],
            $html
        ) ?? $html;
    }

    /**
     * Note an address that stays, when it names a page of a site that was imported.
     *
     * @param  string  $address  The address
     */
    private function leave(
        string $address
    ): void {
        $path = ImportedAddresses::split($address)[0] ?? '';

        if ($this->addresses->isOnImportedHost($address) && \preg_match('~/[^/]+\.(?!html?\z|php\z)[a-z0-9]{2,5}\z~i', $path) !== 1) {
            $this->left[] = $address;
        }
    }
}
