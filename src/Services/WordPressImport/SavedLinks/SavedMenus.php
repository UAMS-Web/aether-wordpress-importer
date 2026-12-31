<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\SavedLinks;

use Illuminate\Support\Collection;
use Statamic\Facades\Data;
use Statamic\Facades\Nav as NavFacade;
use Statamic\Facades\URL;
use Statamic\Structures\Nav;
use Statamic\Structures\NavTree;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\EntryQueryHelper;

/**
 * Corrects the custom links of the menus that are already saved (#1307).
 *
 * It reads `primary_navigation`, the menu an import writes, on every site that has imported pages, and gives each
 * link what {@see MenuLinks} gives it during an import.
 */
final class SavedMenus
{
    /**
     * How many links were changed.
     */
    private int $changed;

    /**
     * The links typed from the root that were left, because the root site has a page there.
     *
     * @var list<string>
     */
    private array $left = [];

    /**
     * Correct the menu of every site.
     *
     * @param  bool  $dryRun  Whether to count without saving
     * @return array{changed: int, left: list<string>} How many links were changed, and the links left because they open a page
     */
    public function run(
        bool $dryRun
    ): array {
        $this->changed = 0;
        $this->left = [];
        $addresses = ImportedAddresses::read();
        $menu = NavFacade::findByHandle('primary_navigation');
        /** @var iterable<NavTree> $trees */
        $trees = $menu instanceof Nav ? $menu->trees() : [];

        foreach ($trees as $tree) {
            /** @var string $site */
            $site = $tree->locale();
            $source = self::source($site);

            // The menu of a site without imported pages is not from an import
            if ($source === null) {
                continue;
            }

            /** @var array<int|string, mixed> $items */
            $items = $tree->tree();
            $before = $this->changed;
            $corrected = $this->items($items, new MenuLinks($addresses, $source, MenuLinks::sitePath($site)));

            if ($this->changed > $before && ! $dryRun) {
                $tree->tree($corrected);
                $tree->saveQuietly();
            }
        }

        return ['changed' => $this->changed, 'left' => $this->left];
    }

    /**
     * Correct a list of menu items, and the items under them.
     *
     * @param  array<int|string, mixed>  $items  The items
     * @param  MenuLinks  $links  Gives each link its place
     * @return array<int|string, mixed> The items, corrected
     */
    private function items(
        array $items,
        MenuLinks $links
    ): array {
        foreach ($items as $position => $item) {
            if (\is_array($item) && \is_string($item['url'] ?? null)) {
                $item = $this->item($item, $item['url'], $links);
            }

            if (\is_array($item) && \is_array($item['children'] ?? null)) {
                $item['children'] = $this->items($item['children'], $links);
            }

            $items[$position] = $item;
        }

        return $items;
    }

    /**
     * Correct one menu item that holds an address.
     *
     * @param  array<int|string, mixed>  $item  The item
     * @param  string  $url  Its address
     * @param  MenuLinks  $links  Gives the link its place
     * @return array<int|string, mixed> The item, corrected
     */
    private function item(
        array $item,
        string $url,
        MenuLinks $links
    ): array {
        $target = $links->item($url);

        if ($target === ['url' => $url]) {
            return $item;
        }

        // An editor may have typed the address of a page on the root site, so a link that opens one is not changed
        if (MenuLinks::isFromRoot($url) && Data::findByRequestUrl(URL::makeAbsolute($url)) !== null) {
            $this->left[] = $url;

            return $item;
        }

        unset($item['url']);
        $this->changed++;

        return [...$item, ...$target];
    }

    /**
     * The address of the WordPress site that a Statamic site's pages came from.
     *
     * @param  string  $site  The handle of the Statamic site
     * @return ?string The address, an empty string when they came from more than one site, or null when none was imported
     */
    private static function source(
        string $site
    ): ?string {
        $query = EntryQueryHelper::query();
        $query->where('collection', 'pages');
        $query->where('site', $site);
        /** @var Collection<int|string, mixed> $sources */
        $sources = $query->pluck('wordpress_source->site');
        $keys = $sources->filter()->unique();
        $key = $keys->first();

        if (! \is_string($key)) {
            return null;
        }

        // Any text that is no address is read the same as an empty one
        // owner: @joshdaugherty, review: 2027-03-30
        // @pest-mutate-ignore: EmptyStringToNotEmpty
        return $keys->count() === 1 ? 'https://'.$key : '';
    }
}
