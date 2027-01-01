<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities;

use Statamic\Facades\AssetContainer;

/**
 * The forms a link to an imported file is saved in (#1356).
 *
 * None of them names a host, so the content prints the right address on whichever installation serves it. Bard text
 * takes `statamic://asset::files::<path>`, with any query and fragment after it, and a Link field takes
 * `asset::files::<path>`. A Link field reads everything after the prefix as the path, so a link with a query or a
 * fragment is held there as the address the container serves the file at, as is the target of a redirect. A table cell
 * is HTML in which the site resolves only entry links, so a cell holds that address too.
 */
final class FileReference
{
    /**
     * The container linked files are imported into.
     */
    public const string CONTAINER = 'files';

    /**
     * How a file link in a Link field starts, before the path.
     */
    public const string LINK_FIELD = 'asset::'.self::CONTAINER.'::';

    /**
     * How a file link in text starts, before the path.
     */
    public const string TEXT = 'statamic://'.self::LINK_FIELD;

    /**
     * Separate an address from the query and fragment after it.
     *
     * @param  string  $address  The address
     * @return array{string, string} The address without its ending, and the ending or an empty string
     */
    public static function split(
        string $address
    ): array {
        $end = \strcspn($address, '?#');

        return [\substr($address, 0, $end), \substr($address, $end)];
    }

    /**
     * Undo the encoding libxml gives an `href`, which the path of a file must not keep.
     *
     * It writes a space or an accent as `%20` or `%C3%A9`, and Statamic looks the file up by the path as written.
     *
     * @param  string  $reference  An address
     * @return string The address, with the path as the file is stored when it is a file link in the form for text
     */
    public static function decode(
        string $reference
    ): string {
        if (! \str_starts_with($reference, self::TEXT)) {
            return $reference;
        }

        [$file, $ending] = self::split($reference);

        // The uppercase digits are libxml's own. A file name that holds an escape is stored in lowercase.
        return \preg_replace_callback('/(?:%[0-9A-F]{2})+/', static fn (array $escape): string => \rawurldecode($escape[0]), $file).$ending;
    }

    /**
     * Undo that encoding in every link of a Bard document.
     *
     * @param  array<int|string, mixed>  $nodes  The nodes or marks
     * @return array<int|string, mixed> The same, with the path of each file link as the file is stored
     */
    public static function decodeLinks(
        array $nodes
    ): array {
        foreach ($nodes as $key => $node) {
            if (! \is_array($node)) {
                continue;
            }

            if (($node['type'] ?? null) === 'link' && \is_array($node['attrs'] ?? null) && \is_string($node['attrs']['href'] ?? null)) {
                $node['attrs']['href'] = self::decode($node['attrs']['href']);
            }

            foreach (['content', 'marks'] as $children) {
                if (\is_array($node[$children] ?? null)) {
                    $node[$children] = self::decodeLinks($node[$children]);
                }
            }

            $nodes[$key] = $node;
        }

        return $nodes;
    }

    /**
     * Point the file links of a piece of HTML at the address the container serves the files at.
     *
     * @param  string  $html  HTML as libxml writes it, such as a table cell
     * @return string The HTML, unchanged when the container has no address
     */
    public static function inMarkup(
        string $html
    ): string {
        if (! \str_contains($html, self::TEXT)) {
            return $html;
        }

        $base = self::base();

        return $base === null
            ? $html
            : \str_replace(['href="'.self::TEXT, "href='".self::TEXT], ['href="'.$base, "href='".$base], $html);
    }

    /**
     * What a Link field holds for a file link in the form for text.
     *
     * @param  string  $reference  The link, which starts with `self::TEXT`
     * @return ?string The value, or null when the container has no address to write a query or fragment after
     */
    public static function inLinkField(
        string $reference
    ): ?string {
        $reference = self::decode($reference);
        [$file, $ending] = self::split($reference);

        return $ending === ''
            ? self::LINK_FIELD.\substr($file, \strlen(self::TEXT))
            : self::address($reference);
    }

    /**
     * The address the container serves a file at, with any query and fragment of the link.
     *
     * @param  string  $reference  The link, which starts with `self::TEXT`
     * @return ?string The address, or null when the container is missing or not public
     */
    public static function address(
        string $reference
    ): ?string {
        $base = self::base();

        if ($base === null) {
            return null;
        }

        [$file, $ending] = self::split(self::decode($reference));
        $path = \implode('/', \array_map(\rawurlencode(...), \explode('/', \substr($file, \strlen(self::TEXT)))));

        return $base.$path.$ending;
    }

    /**
     * The address of the container, with the slash the path of a file goes after.
     *
     * @return ?string The address, or null when the container is missing or not public
     */
    private static function base(): ?string
    {
        $url = AssetContainer::find(self::CONTAINER)?->url();

        return \is_string($url) ? \rtrim($url, '/').'/' : null;
    }
}
