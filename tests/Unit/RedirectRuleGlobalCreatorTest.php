<?php

declare(strict_types=1);

/**
 * Unit tests for the URL helpers on
 * {@see RedirectRuleGlobalCreator}.
 *
 * These cover the logic that bridges the WordPress redirect target to the
 * Statamic redirect schema:
 *  - `looksLikeTargetPattern()` — regex/wildcard guard that suppresses
 *    entry lookups for pattern-style targets (for example `/news/$1`).
 *  - `parseEntryReferenceId()` — extracts the entry ID out of a
 *    `statamic://entry::{id}` reference returned by
 *    `LinkProcessor::processUrlString()`.
 *
 * `resolveTarget()` is driven through its four branches in
 * `tests/Integration/RedirectRuleTargetResolutionTest.php`, which reads its rules
 * from the migration API fixtures and so needs the booted container.
 *
 * @command  php vendor/bin/pest tests/Unit/RedirectRuleGlobalCreatorTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\RedirectRuleGlobalCreator;

it('detects regex and wildcard pattern tokens so pattern targets skip entry resolution', function (string $target, bool $expected): void {
    // Resolve the private static helper via reflection for direct invocation
    $method = new ReflectionMethod(
        RedirectRuleGlobalCreator::class,
        'looksLikeTargetPattern'
    );

    expect($method->invoke(null, $target))->toBe($expected);
})->with([
    'plain path' => [
        '/about/contact',
        false,
    ],
    'absolute url' => [
        'https://example.uams.edu/about',
        false,
    ],
    'backreference $1' => [
        '/news/$1',
        true,
    ],
    'backreference $9' => [
        '/news/$9/archive',
        true,
    ],
    'glob wildcard' => [
        '/news/announcement/*',
        true,
    ],
    'regex anchor' => [
        '^/legacy/path',
        true,
    ],
    'regex group' => [
        '/news/(.+)',
        true,
    ],
    'character class' => [
        '/news/[abc]',
        true,
    ],
    'escape sequence' => [
        '/news/\\d+',
        true,
    ],
    'alternation' => [
        '/news|/blog',
        true,
    ],
    'plain url with hyphens and dots' => [
        'https://example.uams.edu/news/some-page-title.html',
        false,
    ],
]);

it('parses the entry id from a statamic entry reference, stripping fragment and query', function (string $url, ?string $expectedId): void {
    // Resolve the private static helper via reflection for direct invocation
    $method = new ReflectionMethod(
        RedirectRuleGlobalCreator::class,
        'parseEntryReferenceId'
    );

    expect($method->invoke(null, $url))->toBe($expectedId);
})->with([
    'plain entry reference' => [
        'statamic://entry::abc-123',
        'abc-123',
    ],
    'reference with fragment' => [
        'statamic://entry::abc-123#staff',
        'abc-123',
    ],
    'reference with query' => [
        'statamic://entry::abc-123?utm=foo',
        'abc-123',
    ],
    'reference with fragment and query' => [
        'statamic://entry::abc-123?utm=foo#staff',
        'abc-123',
    ],
    'uuid-style id' => [
        'statamic://entry::550e8400-e29b-41d4-a716-446655440000',
        '550e8400-e29b-41d4-a716-446655440000',
    ],
    'absolute url is not a reference' => [
        'https://example.uams.edu/about',
        null,
    ],
    'relative path is not a reference' => [
        '/about',
        null,
    ],
    'rewritten file url is not a reference' => [
        'https://example.uams.edu/files/_documents/handbook.pdf',
        null,
    ],
    'empty reference returns null' => [
        'statamic://entry::',
        null,
    ],
]);
