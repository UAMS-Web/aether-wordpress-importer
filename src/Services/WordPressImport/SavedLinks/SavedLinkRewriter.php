<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Closure;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryReference;

/**
 * Points the links in one entry's saved data at the entries imported from their addresses (#1282).
 *
 * It changes only what the site resolves as a link: a link in Bard text, a Link field, and a link in a table cell.
 * An address in any other field, or written out in text, stays as it is.
 *
 * A link typed from the root, such as `/provider/`, is relative to the WordPress site it was typed on (#1308): it
 * becomes a link to the imported entry, or gets the path of the Statamic site in front.
 *
 * A link to a condition or a service, or to an entry that is one, gets the old address the site redirects (#1386).
 *
 * A Link field holding `statamic://entry::<id>`, which it cannot resolve, is corrected too (#1284).
 */
final class SavedLinkRewriter
{
    /**
     * How many links were changed.
     */
    private int $changed;

    /**
     * The links still holding a WordPress address on a host entries were imported from.
     *
     * @var list<string>
     */
    private array $left = [];

    /**
     * The links typed from the root that were left, because the root site has a page there.
     *
     * @var list<string>
     */
    private array $rootPages = [];

    /**
     * Gives a link typed from the root in the current entry its place, or null when the entry's site is not known.
     */
    private ?SiteLinks $links = null;

    /**
     * @param  ImportedAddresses  $addresses  The addresses the imported entries came from
     * @param  array<string, true>  $typed  The links typed from the root that this run read from WordPress, which no editor typed
     */
    public function __construct(
        private readonly ImportedAddresses $addresses,
        private readonly array $typed = []
    ) {}

    /**
     * Rewrite an entry's data.
     *
     * @param  array<int|string, mixed>  $data  The entry's data, by field
     * @param  ?SiteLinks  $links  Gives a link typed from the root its place, or null to leave those
     * @return array{data: array<int|string, mixed>, changed: int, left: list<string>, rootPages: list<string>} The data, how many links changed, the addresses left, and the links left because they open a page of the root site
     */
    public function rewrite(
        array $data,
        ?SiteLinks $links = null
    ): array {
        $this->changed = 0;
        $this->left = [];
        $this->rootPages = [];
        $this->links = $links;

        foreach ($data as $field => $value) {
            // `url` is a Link field only in the page builder's sets, which Bard text can hold as well
            $data[$field] = $this->value($value, $field, $field === 'page_builder' || $field === 'content');
        }

        return ['data' => $data, 'changed' => $this->changed, 'left' => $this->left, 'rootPages' => $this->rootPages];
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
        }

        // A link mark in Bard text
        if (($value['type'] ?? null) === 'link' && \is_array($value['attrs'] ?? null) && \is_string($value['attrs']['href'] ?? null)) {
            $value['attrs']['href'] = $this->text($value['attrs']['href']);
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
        if (SiteLinks::isFromRoot($address)) {
            return $this->fromRoot($address, static fn (string $id, string $suffix): string => EntryReference::TEXT.$id.$suffix);
        }

        $retired = $this->addresses->retired($address);

        if ($retired !== null) {
            $this->changed++;

            return $retired;
        }

        $id = $this->addresses->find($address);

        if ($id === null) {
            $this->leave($address);

            return $address;
        }

        $this->changed++;

        return EntryReference::TEXT.$id.\substr($address, \strcspn($address, '?#'));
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
        if (SiteLinks::isFromRoot($value)) {
            return $this->fromRoot($value, EntryReference::inLinkField(...));
        }

        $retired = $this->addresses->retired($value);

        if ($retired !== null) {
            $this->changed++;

            return $retired;
        }

        $id = $this->addresses->find($value);
        $end = \strcspn($value, '?#');
        $suffix = \substr($value, $end);

        // An entry link in the form for text, which the field cannot resolve
        if (\str_starts_with($value, EntryReference::TEXT)) {
            $id = \substr($value, \strlen(EntryReference::TEXT), $end - \strlen(EntryReference::TEXT));
        }

        if ($id === null) {
            $this->leave($value);

            return $value;
        }

        $new = EntryReference::inLinkField($id, $suffix);

        // A field that cannot hold a query or fragment beside an entry holds the address with them
        if ($new === null) {
            // An address already there stays as it is written, and an entry without one leaves nothing to put back
            $address = $this->addresses->of($id);
            $new = $address === null || ! \str_starts_with($value, EntryReference::TEXT) ? $value : $address.$suffix;
            $this->left[] = $new;
        }

        if ($new !== $value) {
            $this->changed++;
        }

        return $new;
    }

    /**
     * Rewrite a link typed from the root.
     *
     * @param  string  $link  The link
     * @param  Closure(string, string): ?string  $reference  Makes a link to an entry from its id and the link's query and fragment, or null when the field cannot hold it
     * @return string The link to the imported entry, or the address on the Statamic site
     */
    private function fromRoot(
        string $link,
        Closure $reference
    ): string {
        $links = $this->links;

        if (! $links instanceof SiteLinks || self::isFile($link)) {
            return $link;
        }

        $id = $this->addresses->find($links->address($link));
        $new = $id === null ? null : $reference($id, \substr($link, \strcspn($link, '?#')));
        $new ??= $links->place($link);

        if ($new === $link) {
            return $link;
        }

        if (! isset($this->typed[$link]) && SiteLinks::opensRootPage($link)) {
            $this->rootPages[] = $link;

            return $link;
        }

        $this->changed++;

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
            '~(\shref=)(["\'])((?:(?:https?|statamic):/)?/.*?)\2~i',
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
        if (! self::isFile($address) && $this->addresses->isOnImportedHost($address)) {
            $this->left[] = $address;
        }
    }

    /**
     * Whether an address names a file rather than a page.
     *
     * @param  string  $address  The address, in full or from the root
     * @return bool True when it does
     */
    private static function isFile(
        string $address
    ): bool {
        $path = \substr($address, 0, \strcspn($address, '?#'));

        return \preg_match('~\A(?:https?://[^/]+)?/(?:.*/)?[^/]+\.(?!html?\z|php\z)[a-z0-9]{2,5}\z~i', $path) === 1;
    }
}
