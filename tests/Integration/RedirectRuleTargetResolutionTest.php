<?php

declare(strict_types=1);

/**
 * `RedirectRuleGlobalCreator::resolveTarget()`, driven through each of its four
 * branches with `redirect_rule` items read from the migration API fixtures.
 *
 * The rules are the `posts/redirect_rule` fixture record with the target and the
 * regex flag each branch needs, materialized to WXR by the production
 * `WxrMaterializer` and read back with `XmlParser`, so the targets reach
 * `resolveTarget()` through the same XPath queries `createGlobals()` applies.
 * The `LinkProcessor` seam is stubbed so the host-app-bound `createGlobals()`
 * flow need not run. Building the WXR fakes the API with `Http::fake()`, which is
 * why this is in the Integration band rather than beside the URL helper tests in
 * `tests/Unit/RedirectRuleGlobalCreatorTest.php` (#70).
 *
 * @command  php vendor/bin/pest tests/Integration/RedirectRuleTargetResolutionTest.php
 */

use Symfony\Component\Console\Output\OutputInterface;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Globals\Creators\RedirectRuleGlobalCreator;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Parsers\XmlParser;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\XpathHelper;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

uses(StatamicTestCase::class);

/**
 * One `redirect_rule` record from the API fixture, with its target and regex flag.
 *
 * @param  int  $id  The post id the test reaches the rule by
 * @param  string  $target  The `_redirect_rule_to` value
 * @param  bool  $regex  Whether the rule carries `_redirect_rule_from_regex`
 * @return array<string, mixed> The record
 */
function redirectRuleRecord(int $id, string $target, bool $regex = false): array
{
    $record = MigrationApiFixtures::record('posts/redirect_rule');
    $meta = is_array($record['meta'] ?? null) ? $record['meta'] : [];

    // Replace the target, and add the regex flag only where the branch needs it
    $meta['_redirect_rule_to'] = [$target];
    if ($regex) {
        $meta['_redirect_rule_from_regex'] = ['1'];
    }

    return array_replace($record, [
        'id' => $id,
        'slug' => "redirect-rule-{$id}",
        'meta' => $meta,
    ]);
}

/**
 * Materialize the four rules this file asserts on and return them keyed by
 * `wp:post_id`, so each branch reaches its rule by id.
 *
 * - 1110: a regex rule whose target carries a `$1` backreference.
 * - 1111: a plain target the stub returns unchanged, as for an external URL.
 * - 1112: a target the stub resolves to an entry reference.
 * - 1115: a target the stub rewrites to an imported file URL.
 *
 * @return array<int, SimpleXMLElement> Map of post-id to redirect-rule node
 */
function loadRedirectRules(): array
{
    $path = MigrationApiFixtures::wxr(['redirect_rule' => [
        redirectRuleRecord(1110, '/wp-content/uploads/sites/52/2022/10/$1', true),
        redirectRuleRecord(1111, '/news/example-award/*'),
        redirectRuleRecord(1112, '/news/example-classroom/*'),
        redirectRuleRecord(1115, '/category/news/*'),
    ]]);

    // Parse the materialized WXR with the production XmlParser
    $xmlParser = new XmlParser;
    $xmlParser->parse($path);

    // Index the rules by their WordPress post id for direct lookup
    $rulesById = [];
    foreach ($xmlParser->getItems('redirect_rule') as $rule) {
        $postId = (int) XpathHelper::getStringValue(
            $rule,
            'wp:post_id'
        );

        $rulesById[$postId] = $rule;
    }

    // All four must have survived the round trip, or a branch below would read nothing
    expect(array_keys($rulesById))->toEqualCanonicalizing([1110, 1111, 1112, 1115]);

    return $rulesById;
}

/**
 * Extract `[rawTarget, useRegex]` from a `redirect_rule` SimpleXMLElement using
 * the same XPath queries the production `createGlobals()` applies.
 *
 * @param  SimpleXMLElement  $rule  The `redirect_rule` item node
 * @return array{0: string, 1: bool} Tuple of raw `_redirect_rule_to` value and
 *                                   the `_redirect_rule_from_regex` boolean
 */
function extractTargetFields(SimpleXMLElement $rule): array
{
    // Extract the raw redirect target URL from the rule
    $rawTarget = XpathHelper::getStringValue(
        $rule,
        'wp:postmeta[wp:meta_key="_redirect_rule_to"]/wp:meta_value'
    );

    // Extract the regex match flag from the rule
    $useRegex = XpathHelper::getBoolValue(
        $rule,
        'wp:postmeta[wp:meta_key="_redirect_rule_from_regex"]/wp:meta_value',
        false
    );

    return [
        $rawTarget,
        $useRegex,
    ];
}

/**
 * Test double that swaps the static {@see LinkProcessor::processUrlString()}
 * dependency for a deterministic, programmable map.
 *
 * Tests populate {@see $urlMap} with `rawTarget => processedReturn` entries
 * and read {@see callCountForTarget()} to assert the seam fired (or didn't,
 * in the regex-guard case).
 */
class StubbedRedirectRuleGlobalCreator extends RedirectRuleGlobalCreator
{
    /**
     * Canned `processTargetUrl()` return values, keyed by raw target string.
     *
     * @var array<string, string>
     */
    public array $urlMap = [];

    /**
     * Per-target invocation counter populated by {@see processTargetUrl()}.
     *
     * @var array<string, int>
     */
    private array $callCounts = [];

    /**
     * Returns the canned value for $rawTarget, falling back to $rawTarget
     * itself when no entry has been programmed (mirroring LinkProcessor's
     * pass-through behaviour for unrecognised URLs).
     *
     * @param  string  $rawTarget  The raw `_redirect_rule_to` value
     * @param  string  $site  The Statamic site handle (unused in the stub)
     * @param  AssetImporter  $assetImporter  Unused in the stub
     * @param  OutputInterface  $output  Unused in the stub
     * @return string The programmed return value, or the raw target if none
     */
    protected function processTargetUrl(
        string $rawTarget,
        string $site,
        AssetImporter $assetImporter,
        OutputInterface $output
    ): string {
        // Record the invocation so tests can assert call counts per target
        $this->callCounts[$rawTarget] = ($this->callCounts[$rawTarget] ?? 0) + 1;

        // Return the canned mapping, or the raw target as a no-op fallback
        return $this->urlMap[$rawTarget] ?? $rawTarget;
    }

    /**
     * Returns how many times {@see processTargetUrl()} was called with
     * $rawTarget — used by tests to assert the regex-guard short-circuit.
     *
     * @param  string  $rawTarget  The raw `_redirect_rule_to` value queried
     * @return int Number of times the seam fired for this target
     */
    public function callCountForTarget(
        string $rawTarget
    ): int {
        return $this->callCounts[$rawTarget] ?? 0;
    }
}

it('resolves each branch of resolveTarget against rules from the API fixtures', function (): void {
    // Materialize the rules from the API fixtures and index them by post id
    $rulesById = loadRedirectRules();

    // Build the stub subclass with a map of canned processTargetUrl returns
    $stub = new StubbedRedirectRuleGlobalCreator;

    // Reach the private resolveTarget via reflection
    $resolveTarget = new ReflectionMethod(
        RedirectRuleGlobalCreator::class,
        'resolveTarget'
    );

    // Build minimal dependencies for the resolveTarget signature
    $assetImporter = $this::createStub(AssetImporter::class);
    $output = $this::createStub(OutputInterface::class);
    $site = 'academicsenate';

    // ---
    // regex-target branch: post 1110 carries use_regex=true and a $1
    // backreference, so resolveTarget must short-circuit before calling the
    // stub and preserve the raw target verbatim.
    // ---
    [$rawTarget1110, $useRegex1110] = extractTargetFields($rulesById[1110]);

    // Sanity-check the fixture matches the branch under test
    expect($useRegex1110)->toBeTrue()
        ->and($rawTarget1110)->toContain('$1');

    $result1110 = $resolveTarget->invoke(
        $stub,
        $rawTarget1110,
        $useRegex1110,
        $site,
        $assetImporter,
        $output
    );

    // The regex-target branch preserves the raw URL and never consults the stub
    expect($result1110)->toBe([
        'target_type' => 'url',
        'target_url' => $rawTarget1110,
    ])->and($stub->callCountForTarget($rawTarget1110))->toBe(0);

    // ---
    // external-URL branch: post 1111. The stub returns the URL unchanged,
    // mirroring LinkProcessor when the target points outside any entry.
    // ---
    [$rawTarget1111, $useRegex1111] = extractTargetFields($rulesById[1111]);
    $stub->urlMap[$rawTarget1111] = $rawTarget1111;

    $result1111 = $resolveTarget->invoke(
        $stub,
        $rawTarget1111,
        $useRegex1111,
        $site,
        $assetImporter,
        $output
    );

    // The URL fall-through keeps the stub-returned value and fires the seam once
    expect($result1111)->toBe([
        'target_type' => 'url',
        'target_url' => $rawTarget1111,
    ])->and($stub->callCountForTarget($rawTarget1111))->toBe(1);

    // ---
    // resolved-entry branch: post 1112. The stub returns a fabricated
    // statamic://entry::… reference, simulating a recognised imported page.
    // ---
    [$rawTarget1112, $useRegex1112] = extractTargetFields($rulesById[1112]);
    $entryId = 'ent-1112-uams-head-start-classroom';
    $stub->urlMap[$rawTarget1112] = "statamic://entry::{$entryId}";

    $result1112 = $resolveTarget->invoke(
        $stub,
        $rawTarget1112,
        $useRegex1112,
        $site,
        $assetImporter,
        $output
    );

    // The resolved-entry branch switches the shape to entry/id and drops the URL
    expect($result1112)->toBe([
        'target_type' => 'entry',
        'target_entry' => $entryId,
    ])->and($result1112)->not->toHaveKey('target_url');

    // ---
    // file-asset-URL branch: post 1115. The stub returns a rewritten /files/…
    // URL, simulating LinkProcessor importing the linked asset and handing back
    // its new Statamic URL.
    // ---
    [$rawTarget1115, $useRegex1115] = extractTargetFields($rulesById[1115]);
    $rewrittenAssetUrl = 'https://academicsenate.uams.test/files/_documents/handbook.pdf';
    $stub->urlMap[$rawTarget1115] = $rewrittenAssetUrl;

    $result1115 = $resolveTarget->invoke(
        $stub,
        $rawTarget1115,
        $useRegex1115,
        $site,
        $assetImporter,
        $output
    );

    // The file-asset branch keeps target_type=url but stores the rewritten value
    expect($result1115)->toBe([
        'target_type' => 'url',
        'target_url' => $rewrittenAssetUrl,
    ]);

    // The stored URL must be the rewritten value, not the raw WordPress target
    $resolvedUrl1115 = is_array($result1115) ? ($result1115['target_url'] ?? null) : null;
    expect($resolvedUrl1115)->not->toBe($rawTarget1115);
});
