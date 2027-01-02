<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Statamic\Facades\Data;
use Statamic\Facades\Site;
use Statamic\Facades\URL;
use Statamic\Sites\Site as StatamicSite;

/**
 * Gives a link its place on the Statamic site: a custom menu link (#1307), or one typed from the root in content (#1308).
 *
 * The root of the WordPress site stands for the root of the Statamic site it is imported into, so on a site at
 * `/health/` a link typed as `/provider/` becomes `/health/provider/`.
 */
final readonly class SiteLinks
{
    /**
     * @param  ImportedAddresses  $addresses  The addresses the imported entries came from
     * @param  string  $source  The address of the WordPress site the link is from, or an empty string when it is not known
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
        $address = $this->address($url);
        $parts = ImportedAddresses::split($address);

        // A menu item that links to an entry cannot also hold a query or a fragment
        $entry = $parts !== null && $parts[2] === '' ? $this->addresses->find($address) : null;

        return $entry === null ? ['url' => $this->place($url)] : ['entry' => $entry];
    }

    /**
     * The WordPress address a link leads to.
     *
     * @param  string  $url  The link as typed
     * @return string The address in full, or the link when it was not typed from the root or its site is not known
     */
    public function address(
        string $url
    ): string {
        $source = ImportedAddresses::split($this->source);

        return self::isFromRoot($url) && $source !== null ? 'https://'.$source[1].$url : $url;
    }

    /**
     * The address of a link on the Statamic site.
     *
     * A link to another site, to a file, or to a screen of WordPress itself is left as typed.
     *
     * @param  string  $url  The link as typed
     * @return string The address
     */
    public function place(
        string $url
    ): string {
        $retired = RetiredClinicalAddress::stored($url) ?? RetiredClinicalAddress::stored($this->address($url));

        // The redirect of an old address is on the site of the clinical entries, whichever site the link is on
        if ($retired !== null) {
            return $retired;
        }

        $source = ImportedAddresses::split($this->source);
        $parts = ImportedAddresses::split($this->address($url));
        $isOnSource = $source !== null && $parts !== null && self::isUnder($parts[0], $source[0]);

        if (
            $this->path === ''
            || (! self::isFromRoot($url) && ! $isOnSource)
            || \preg_match('~/wp-(?:admin|content|login\.php)~', $url) === 1
        ) {
            return $url;
        }

        $path = \preg_replace('~\Ahttps?://[^/?#]+~i', '', $url) ?? $url;

        if (self::isUnder($path, $this->path)) {
            return $path;
        }

        // The path of a WordPress site that has one is not part of the address on the Statamic site
        $below = $isOnSource ? \substr($path, \strlen($source[0]) - \strlen($source[1])) : $path;

        return $this->path.(\str_starts_with($below, '/') ? '' : '/').$below;
    }

    /**
     * Whether the Statamic root site has a page at a link typed from the root, which an editor may have meant.
     *
     * @param  string  $url  The link
     * @return bool True when it has
     */
    public static function opensRootPage(
        string $url
    ): bool {
        return self::isFromRoot($url) && Data::findByRequestUrl(URL::makeAbsolute($url)) !== null;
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
