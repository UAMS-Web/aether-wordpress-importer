<?php

declare(strict_types=1);

use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Clinical\FindADocSiteGuard;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\TemporaryFileRegistry;

uses(StatamicTestCase::class);

beforeEach(function (): void {
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
});

/**
 * A parsed WXR export with a location, a provider and a page.
 *
 * @param  string  $baseBlogUrl  The site's `wp:base_blog_url`
 * @param  ?string  $baseSiteUrl  The network root's `wp:base_site_url`, or null to leave it out
 * @return XmlParser The parser
 */
function findADocSiteGuardWxr(string $baseBlogUrl, ?string $baseSiteUrl): XmlParser
{
    $items = '';

    foreach ([['446', 'location', 'Child Diagnostic Unit'], ['447', 'location', 'Second Clinic'], ['500', 'provider', 'Leonard McCoy'], ['600', 'page', 'About']] as [$id, $type, $title]) {
        $items .= "<item><title><![CDATA[{$title}]]></title><wp:post_id>{$id}</wp:post_id><wp:status>draft</wp:status><wp:post_type>{$type}</wp:post_type></item>";
    }

    $siteUrl = $baseSiteUrl === null ? '' : "<wp:base_site_url>{$baseSiteUrl}</wp:base_site_url>";
    $path = TemporaryFileRegistry::create('find-a-doc-site-guard');
    file_put_contents($path, <<<XML
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:wp="http://wordpress.org/export/1.2/">
<channel>
<title>Export</title>
{$siteUrl}
<wp:base_blog_url>{$baseBlogUrl}</wp:base_blog_url>
{$items}
</channel>
</rss>
XML);

    $parser = new XmlParser;
    $parser->parse($path);

    return $parser;
}

it('tells the root site from a subsite by its channel URLs', function (string $blog, string $site, bool $root): void {
    expect(FindADocSiteGuard::isRootSite($blog, $site))->toBe($root);
})->with([
    'the root' => ['https://uamshealth.com', 'https://uamshealth.com', true],
    'the root, written differently' => ['HTTPS://UAMSHealth.com/', 'http://uamshealth.com', true],
    'the root, one URL with no scheme' => ['uamshealth.com', 'https://uamshealth.com/', true],
    'a subsite' => ['https://uamshealth.com/ar-connectnow', 'https://uamshealth.com', false],
    'a subsite, with a trailing slash' => ['https://uamshealth.com/stroke-program/', 'https://uamshealth.com/', false],
    'a subdomain site' => ['https://news.uams.edu', 'https://uams.edu', false],
    'no base site URL' => ['https://uamshealth.com/ar-connectnow', '  ', true],
]);

it('skips and reports each Find-a-Doc post in a subsite WXR export', function (): void {
    $output = new BufferedOutput;

    expect(FindADocSiteGuard::skips('location', 'health', findADocSiteGuardWxr('https://uamshealth.com/ar-connectnow', 'https://uamshealth.com'), $output))->toBeTrue()
        ->and(ImportWarningManager::getWarnings('content', FindADocSiteGuard::WARNING))->toBe([
            ['site' => 'health', 'source' => 'https://uamshealth.com/ar-connectnow', 'post_type' => 'location', 'post_id' => '446', 'title' => 'Child Diagnostic Unit'],
            ['site' => 'health', 'source' => 'https://uamshealth.com/ar-connectnow', 'post_type' => 'location', 'post_id' => '447', 'title' => 'Second Clinic'],
        ])
        ->and($output->fetch())->toBe(
            "Skipping 'location' posts: Find-a-Doc content is imported only from the network's root site, and https://uamshealth.com/ar-connectnow is a subsite.".PHP_EOL
            ."location 446 'Child Diagnostic Unit' on https://uamshealth.com/ar-connectnow: not imported, as it is on a subsite.".PHP_EOL
            ."location 447 'Second Clinic' on https://uamshealth.com/ar-connectnow: not imported, as it is on a subsite.".PHP_EOL
        );
});

it('imports every post type from the root, and other post types from a subsite', function (string $type, string $blog, ?string $site): void {
    $output = new BufferedOutput;

    expect(FindADocSiteGuard::skips($type, 'health', findADocSiteGuardWxr($blog, $site), $output))->toBeFalse()
        ->and(ImportWarningManager::getWarnings('content', FindADocSiteGuard::WARNING))->toBe([])
        ->and($output->fetch())->toBe('');
})->with([
    'a location from the root' => ['location', 'https://uamshealth.com', 'https://uamshealth.com'],
    'a provider from the root' => ['provider', 'https://uamshealth.com/', 'https://uamshealth.com'],
    'a page from a subsite' => ['page', 'https://uamshealth.com/ar-connectnow', 'https://uamshealth.com'],
    'a location from an export naming no root' => ['location', 'https://uamshealth.com/ar-connectnow', null],
]);

it('guards every Find-a-Doc post type, and only those', function (): void {
    expect(FindADocSiteGuard::POST_TYPES)->toBe(['location', 'provider', 'condition', 'treatment', 'expertise', 'clinical-resource']);

    foreach (FindADocSiteGuard::POST_TYPES as $type) {
        expect(FindADocSiteGuard::skips($type, 'health', findADocSiteGuardWxr('https://uamshealth.com/ar-connectnow', 'https://uamshealth.com'), new BufferedOutput))->toBeTrue();
    }
});

it('tells the root from a subsite for the migration API source', function (?string $baseSiteUrl, bool $skipped): void {
    $parser = new XmlParser;
    $parser->parse(MigrationApiFixtures::wxr(['condition' => [MigrationApiFixtures::record('posts/condition')]], [], 'https://uamshealth.com/ar-connectnow/', $baseSiteUrl));

    expect(FindADocSiteGuard::skips('condition', 'health', $parser, new BufferedOutput))->toBe($skipped)
        ->and(array_column(ImportWarningManager::getWarnings('content', FindADocSiteGuard::WARNING), 'post_type'))->toBe($skipped ? ['condition'] : []);
})->with([
    'a subsite' => ['https://uamshealth.com/', true],
    'the root' => [null, false],
]);
