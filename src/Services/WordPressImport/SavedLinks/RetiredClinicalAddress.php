<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Illuminate\Support\Collection as SupportCollection;
use Statamic\Entries\Collection;
use Statamic\Facades\Collection as CollectionFacade;

/**
 * Keeps the old address in a link to a condition or a service, or to the list of either (#1386).
 *
 * Their entries have no page, so a link to one leads nowhere and a button with it is left out. The site redirects the
 * address WordPress had for each, `/condition/<slug>/` or `/treatment/<slug>/`, and it does so on the Statamic site the
 * entries are on. A link therefore holds the old address with the path of that site in front, such as
 * `/health/condition/stroke/`, and the redirect decides where a visitor goes.
 */
final class RetiredClinicalAddress
{
    /**
     * The address of the one WordPress site that has conditions and services. Another site can have a page at
     * `/treatment/` that is an ordinary page.
     */
    public const string SITE = 'https://uamshealth.com';

    /**
     * The collection the entries are in now, by the first part of their old address.
     *
     * @var array<string, string>
     */
    public const array COLLECTIONS = [
        'condition' => 'clinical_conditions',
        'treatment' => 'clinical_services',
    ];

    /**
     * What a link to an old address holds.
     *
     * @param  string  $address  The link: a WordPress address in full, or one already in the form this gives
     * @return ?string The old address on the Statamic site, or null for any other link and for a site without the collection
     */
    public static function stored(
        string $address
    ): ?string {
        if (\preg_match('~\A(https?://(?:www\.)?uamshealth\.com)?(/.*?)?(/(condition|treatment)(?:/[^/?#]+)?/?(?:[?#].*)?)\z~is', $address, $matches) !== 1) {
            return null;
        }

        [, $host, $before, $path, $type] = $matches;
        $collection = CollectionFacade::findByHandle(self::COLLECTIONS[\strtolower($type)]);

        if (! $collection instanceof Collection) {
            return null;
        }

        /** @var SupportCollection<int, string> $sites */
        $sites = $collection->sites();
        $prefix = SiteLinks::sitePath((string) $sites->first());

        // Without a host, only the path of the site says that this is not a link typed on some other WordPress site
        $isOldAddress = $before === '' ? $host !== '' : $before === $prefix;

        return $isOldAddress ? $prefix.$path : null;
    }
}
