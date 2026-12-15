<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical;

use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\ContentStreamFactory;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Keeps Find-a-Doc posts from a subsite out of the import (wordpress-importer#813).
 *
 * Find-a-Doc content lives only on the uamshealth.com root site. A Find-a-Doc post on any
 * other site is a stray: imported, it would share the root's collections, and its post
 * id, unique only per site, could collide with a root post's in the lookups the
 * Find-a-Doc imports make for each other. So an export from a subsite imports none of
 * the Find-a-Doc post types, and each post it skips is reported.
 *
 * The root is told apart by the export's channel: `wp:base_blog_url` is the site's own
 * URL and `wp:base_site_url` the network root's, and the two are equal on the root site
 * and on a single-site install. A migration API source names both in its `/sites` record,
 * and its materialized WXR carries them the same way. An export that names no base site
 * URL is treated as the root, as WordPress writes one into every export.
 */
final class FindADocSiteGuard
{
    /**
     * The content warning type each skipped post is reported under.
     */
    public const string WARNING = 'find_a_doc_posts_on_subsite';

    /**
     * The Find-a-Doc post types, which only the root site may supply.
     *
     * @var list<string>
     */
    public const array POST_TYPES = ['location', 'provider', 'condition', 'treatment', 'expertise', 'clinical-resource'];

    /**
     * Whether an export with these channel URLs comes from the network's root site.
     *
     * Scheme, case and a trailing slash are ignored.
     *
     * @param  string  $baseBlogUrl  The export's `wp:base_blog_url`
     * @param  string  $baseSiteUrl  The export's `wp:base_site_url`
     */
    public static function isRootSite(string $baseBlogUrl, string $baseSiteUrl): bool
    {
        $siteUrl = self::normalize($baseSiteUrl);

        return $siteUrl === '' || self::normalize($baseBlogUrl) === $siteUrl;
    }

    /**
     * Skip a Find-a-Doc post type in an export from a subsite, reporting each post.
     *
     * @param  string  $contentType  The WordPress post type being imported
     * @param  string  $site  The Statamic site handle
     * @param  XmlParser  $xmlParser  The parsed export
     * @param  OutputInterface  $output  Console output
     * @return bool True when the post type is skipped
     */
    public static function skips(string $contentType, string $site, XmlParser $xmlParser, OutputInterface $output): bool
    {
        // Every post type is a non-numeric string, which PHP compares the same loosely as strictly
        // @pest-mutate-ignore: TrueToFalse
        if (! \in_array($contentType, self::POST_TYPES, true)) {
            return false;
        }

        $baseBlogUrl = $xmlParser->getBaseBlogUrl();

        if (self::isRootSite($baseBlogUrl, $xmlParser->getBaseSiteUrl())) {
            return false;
        }

        $output->writeln("<comment>Skipping '{$contentType}' posts: Find-a-Doc content is imported only from the network's root site, and {$baseBlogUrl} is a subsite.</comment>");

        // Report each post, so the run's summary names every one left out
        $stream = ContentStreamFactory::open($xmlParser, 'FindADocSiteGuard::skips');

        foreach ($stream->streamItems($contentType) as $item) {
            $postId = XpathHelper::getStringValue($item, 'wp:post_id');
            $title = XpathHelper::getStringValue($item, 'title');

            ImportWarningManager::addWarning('content', self::WARNING, [
                'site' => $site,
                'source' => $baseBlogUrl,
                'post_type' => $contentType,
                'post_id' => $postId,
                'title' => $title,
            ]);
            $output->writeln("<comment>{$contentType} {$postId} '{$title}' on {$baseBlogUrl}: not imported, as it is on a subsite.</comment>");

            // Release the item before the next one in this loop
            unset($item);
        }

        return true;
    }

    /**
     * A URL without its scheme, case or trailing slash.
     *
     * @param  string  $url  The URL
     * @return string The normalized URL, or '' for a blank one
     */
    private static function normalize(string $url): string
    {
        // preg_replace() returns null only for a broken pattern, and this one is fixed
        // @pest-mutate-ignore: RemoveStringCast
        return rtrim(strtolower((string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', trim($url))), '/');
    }
}
