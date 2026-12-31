<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Statamic\Facades\Site;
use Statamic\Sites\Site as StatamicSite;

/**
 * Gives a custom menu link its place on the Statamic site (#1307).
 *
 * The root of the WordPress site stands for the root of the Statamic site it is imported into, so on a site at
 * `/health/` a link typed as `/provider/` becomes `/health/provider/`.
 */
final readonly class MenuLinks
{
    /**
     * @param  ImportedAddresses  $addresses  The addresses the imported entries came from
     * @param  string  $source  The address of the WordPress site the menu is from, or an empty string when it is not known
     * @param  string  $path  The path of the Statamic site, as {@see self::sitePath()} gives it
     */
    public function __construct(
        private ImportedAddresses $addresses,
        private string $source,
        private string $path
    ) {}

    /**
     * The path a Statamic site lives under, read from its own configuration.
     *
     * @param  string  $site  The site's handle
     * @return string The path without a trailing slash, or an empty string for a site at the root of its domain
     */
    public static function sitePath(
        string $site
    ): string {
        $found = Site::get($site);
        $url = $found instanceof StatamicSite ? $found->url() : null;
        $path = \is_string($url) ? \parse_url($url, \PHP_URL_PATH) : null;

        return \is_string($path) ? \rtrim($path, '/') : '';
    }

    /**
     * Whether a link was typed from the root of its server.
     *
     * @param  string  $url  The link
     * @return bool True when it was, and not for `//example.com`, which names a server
     */
    public static function isFromRoot(
        string $url
    ): bool {
        return \preg_match('~\A/(?!/)~', $url) === 1;
    }

    /**
     * What a menu item holds for a link: the entry imported from its address, or the address on the Statamic site.
     *
     * A link to another site, to a file, or to a screen of WordPress itself is left as typed.
     *
     * @param  string  $url  The link as typed
     * @return array{entry: string}|array{url: string} The part of the menu item that says where it leads
     */
    public function item(
        string $url
    ): array {
        $source = ImportedAddresses::split($this->source);
        $address = self::isFromRoot($url) && $source !== null ? 'https://'.$source[1].$url : $url;
        $parts = ImportedAddresses::split($address);

        // A menu item that links to an entry cannot also hold a query or a fragment
        $entry = $parts !== null && $parts[2] === '' ? $this->addresses->find($address) : null;

        if ($entry !== null) {
            return ['entry' => $entry];
        }

        $isOnSource = $source !== null && $parts !== null && self::isUnder($parts[0], $source[0]);

        if (
            $this->path === ''
            || (! self::isFromRoot($url) && ! $isOnSource)
            || \preg_match('~/wp-(?:admin|content|login\.php)~', $url) === 1
        ) {
            return ['url' => $url];
        }

        $path = \preg_replace('~\Ahttps?://[^/?#]+~i', '', $url) ?? $url;

        if (self::isUnder($path, $this->path)) {
            return ['url' => $path];
        }

        // The path of a WordPress site that has one is not part of the address on the Statamic site
        $below = $isOnSource ? \substr($path, \strlen($source[0]) - \strlen($source[1])) : $path;

        return ['url' => $this->path.(\str_starts_with($below, '/') ? '' : '/').$below];
    }

    /**
     * Whether an address is a site's own, or that of a page under it.
     *
     * @param  string  $address  The address, or a path
     * @param  string  $site  The site's address given the same way, without a trailing slash
     * @return bool True when it is, and not for `/healthy` on a site at `/health`
     */
    private static function isUnder(
        string $address,
        string $site
    ): bool {
        return \preg_match('~\A'.\preg_quote($site, '~').'(?:[/?#]|\z)~i', $address) === 1;
    }
}
