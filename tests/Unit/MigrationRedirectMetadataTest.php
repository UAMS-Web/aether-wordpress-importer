<?php

declare(strict_types=1);

/**
 * Tests the WordPress metadata stamped for the migration redirect generator.
 *
 * `UAMS-Web/uams-statamic-archive#1641` synthesizes `/author/<nicename>/` archive
 * redirects from the author the importer stamps (wordpress-importer-archive#446). It
 * builds the `?p=<id>` redirects from `wordpress_source`, so no bare post id is
 * stamped here (#990).
 *
 * It is a loose data key, not a blueprint field: no host blueprint declares
 * `wordpress_author_login`, as none declares `original_wordpress_url`.
 *
 * The author key is deliberately `wordpress_author_login`, not a nicename:
 * `dc:creator` carries the WordPress `user_login` (`Ashley`), while an author
 * archive URL uses the `user_nicename` slug (`ashley`). WXR exports no
 * `wp:author_nicename` anywhere in the corpus, so the importer cannot resolve
 * one and must not claim to.
 *
 * @command  php vendor/bin/pest tests/Unit/MigrationRedirectMetadataTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;

/**
 * Build a WXR `<item>` carrying the given post id and author nicename.
 */
function migrationRedirectItem(
    ?string $postId = '4207',
    ?string $creator = 'jane-doe'
): SimpleXMLElement {
    $postIdNode = $postId === null ? '' : "<wp:post_id>{$postId}</wp:post_id>";
    $creatorNode = $creator === null ? '' : "<dc:creator><![CDATA[{$creator}]]></dc:creator>";

    $xml = <<<XML
    <rss version="2.0"
         xmlns:dc="http://purl.org/dc/elements/1.1/"
         xmlns:wp="http://wordpress.org/export/1.2/">
        <channel>
            <item>
                <title>A post</title>
                {$creatorNode}
                {$postIdNode}
            </item>
        </channel>
    </rss>
    XML;

    $rss = simplexml_load_string($xml);

    // The fixture is authored here, so a parse failure is a test bug, not a data case
    if (! $rss instanceof SimpleXMLElement) {
        throw new RuntimeException('Test fixture XML failed to parse');
    }

    return $rss->channel->item[0];
}

it('stamps the author login', function (): void {
    $metadata = XpathHelper::extractMigrationRedirectMetadata(migrationRedirectItem());

    expect($metadata['wordpress_author_login'] ?? null)->toBe('jane-doe');
});

it('stamps no bare post id, with an author or without one (#990)', function (): void {
    expect(XpathHelper::extractMigrationRedirectMetadata(migrationRedirectItem()))->toBe(['wordpress_author_login' => 'jane-doe'])
        ->and(XpathHelper::extractMigrationRedirectMetadata(migrationRedirectItem('4207', null)))->toBe([]);
});

it('omits a blank author login', function (string $creator): void {
    expect(XpathHelper::extractMigrationRedirectMetadata(migrationRedirectItem('4207', $creator)))
        ->not->toHaveKey('wordpress_author_login');
})->with([
    'empty' => [''],
    'whitespace' => ['   '],
]);

it('trims the author login', function (): void {
    $metadata = XpathHelper::extractMigrationRedirectMetadata(
        migrationRedirectItem('4207', '  jane-doe  ')
    );

    expect($metadata['wordpress_author_login'])->toBe('jane-doe');
});

it('returns nothing for an item carrying neither', function (): void {
    expect(XpathHelper::extractMigrationRedirectMetadata(migrationRedirectItem(null, null)))
        ->toBe([]);
});
