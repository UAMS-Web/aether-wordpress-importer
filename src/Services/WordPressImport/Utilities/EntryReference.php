<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Fields\Fieldtype;
use Statamic\Fields\FieldtypeRepository;

/**
 * The two forms an entry link is saved in (#1284).
 *
 * Bard text and table cells take `statamic://entry::<id>`, with any query and fragment after it. A Statamic Link
 * field looks up an entry only when its value starts with `entry::`, and takes everything after that as the id, so
 * it prints the first form as it is and finds no entry for an id with a fragment.
 *
 * The Link field of `uams-web/aether-fieldtypes` replaces Statamic's and also holds a query and a fragment after the
 * id (#1288). Statamic's own would leave the button without an address, so the field is asked first.
 */
final class EntryReference
{
    /**
     * How an entry link in text starts, before the id.
     */
    public const string TEXT = 'statamic://entry::';

    /**
     * How an entry link in a Link field starts, before the id.
     */
    public const string LINK_FIELD = 'entry::';

    /**
     * Whether a field is one of the Link fields the importer writes an address to.
     *
     * @param  int|string  $handle  The field's handle, or its position in a list
     * @return bool True for a Link field
     */
    public static function isLinkField(
        int|string $handle
    ): bool {
        return match ($handle) {
            'button_url', 'more_button_url', 'url', 'logo_link', 'link_url' => true,
            default => false,
        };
    }

    /**
     * What a Link field holds for a converted address.
     *
     * A link with a query or a fragment that the field cannot hold leaves the WordPress address, which is reported.
     *
     * @param  string  $converted  The converted address, which may be an entry or file link in the form for text
     * @param  string  $address  The WordPress address it was converted from
     * @return string The value for the field
     */
    public static function forLinkField(
        string $converted,
        string $address
    ): string {
        if (\str_starts_with($converted, FileReference::TEXT)) {
            $held = FileReference::inLinkField($converted);
        } elseif (\str_starts_with($converted, self::TEXT)) {
            $end = \strcspn($converted, '?#');
            $held = self::inLinkField(\substr($converted, \strlen(self::TEXT), $end - \strlen(self::TEXT)), \substr($converted, $end));
        } else {
            return $converted;
        }

        if ($held === null) {
            ImportWarningManager::addWarning('content', 'link_field_address_kept', [
                'page_url' => ProcessingContext::getWordPressPageLink(),
                'url' => $address,
                'consequence' => 'the page is imported, but a button cannot link to an entry or file with a query or fragment, so it keeps the WordPress address',
            ]);

            return $address;
        }

        return $held;
    }

    /**
     * An entry link in the form for a Link field.
     *
     * @param  string  $id  The entry's id
     * @param  string  $ending  The query and fragment after it, or an empty string
     * @return ?string The value, or null when the site's Link field cannot hold the ending
     */
    public static function inLinkField(
        string $id,
        string $ending
    ): ?string {
        if ($ending === '') {
            return self::LINK_FIELD.$id;
        }

        $field = \app(FieldtypeRepository::class)->find('link');

        // Statamic always has a Link field, and throws for one it lacks, so the first check only narrows the type
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: InstanceOfToTrue
        if (! $field instanceof Fieldtype || $field->component() !== 'aether_link') {
            return null;
        }

        [$query, $fragment] = \explode('#', $ending, 2) + [1 => ''];
        $query = self::encode(\substr($query, 1));

        return self::LINK_FIELD.$id.($query === '' ? '' : '?'.$query).($fragment === '' ? '' : '#'.self::encode($fragment));
    }

    /**
     * Percent-encode what the Link field refuses in a query or a fragment.
     *
     * Those are spaces, controls, `<>{}|\\^` and the backtick, a second `#`, and a `%` that starts no encoded byte.
     *
     * @param  string  $part  The query or the fragment, without its first character
     * @return string The part, encoded where needed
     */
    private static function encode(
        string $part
    ): string {
        return \preg_replace_callback(
            '/%(?![0-9A-Fa-f]{2})|[<>{}|\\\\^`#\p{C}\p{Z}]/u',
            static fn (array $matches): string => \rawurlencode($matches[0]),
            $part
        ) ?? $part;
    }
}
