<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi;

/**
 * Reads the WordPress page a site shows its posts on, from the migration API's `/options`.
 *
 * WordPress records a site's posts page in two `wp_options` rows: `page_for_posts` holds the
 * page's post id, and `show_on_front` says whether the site uses a static front page at all.
 * WordPress honors `page_for_posts` only when `show_on_front` is `page`. With `posts`, the
 * front page is the posts listing and the page `page_for_posts` names renders as an ordinary
 * page, so a value left behind from an earlier setting names no posts page. This class
 * applies the same rule.
 *
 * Neither row reaches a WXR export, so the API is the only source (#68). `/options` is not
 * paginated and serves the whole table in one response, so it is read with `get()`.
 */
final class PostsPageOption
{
    /**
     * The row holding the posts page's post id.
     */
    public const string PAGE_FOR_POSTS = 'page_for_posts';

    /**
     * The row saying whether the site shows a static front page.
     */
    public const string SHOW_ON_FRONT = 'show_on_front';

    /**
     * The `show_on_front` value under which WordPress honors `page_for_posts`.
     */
    public const string STATIC_FRONT_PAGE = 'page';

    /**
     * Read the posts page id for a site from the migration API.
     *
     * @param  Client  $client  The migration API client
     * @param  int|null  $site  The network site id, or null for the API's default site
     * @return string|null The WordPress post id of the posts page, or null when the site has none
     *
     * @throws MigrationApiException When the options endpoint cannot be read
     */
    public static function read(
        Client $client,
        ?int $site
    ): ?string {
        return self::fromPayload($client->get('options', $site));
    }

    /**
     * The posts page id an `/options` payload records, or null when it records none.
     *
     * @param  array<int|string, mixed>  $payload  The decoded options-endpoint payload
     * @return string|null The WordPress post id of the posts page, or null
     */
    public static function fromPayload(
        array $payload
    ): ?string {
        $options = $payload['options'] ?? null;

        // Reading a row out of anything but an array yields null below as well, so the return
        // only types the reads that follow
        // @pest-mutate-ignore: RemoveEarlyReturn
        if (! \is_array($options)) {
            return null;
        }

        // WordPress honors the posts page only on a site with a static front page
        if (($options[self::SHOW_ON_FRONT] ?? null) !== self::STATIC_FRONT_PAGE) {
            return null;
        }

        $pageForPosts = $options[self::PAGE_FOR_POSTS] ?? null;

        // WordPress stores the id as a string and an unset posts page as '0'; an integer is
        // accepted as the same id
        if (\is_int($pageForPosts)) {
            $pageForPosts = (string) $pageForPosts;
        }

        if (! \is_string($pageForPosts) || \preg_match('/^[1-9][0-9]*$/', $pageForPosts) !== 1) {
            return null;
        }

        return $pageForPosts;
    }
}
