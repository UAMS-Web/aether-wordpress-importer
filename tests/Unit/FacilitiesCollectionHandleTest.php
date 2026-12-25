<?php

declare(strict_types=1);

use Symfony\Component\Finder\Finder;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Facilities\FacilityEntryWriter;

/**
 * Tests that no source file names the old `facilities` collection handle (#1139).
 *
 * `uams-web/aether-campus` renamed the collection to `points_of_interest` in v0.7.0, and the
 * importer names the handle only through `FacilityEntryWriter::COLLECTION`. A string literal
 * of the old handle anywhere under `src/` would write to, or look up, a collection the host
 * keeps only for one release.
 */

/**
 * The string literals in PHP source that name the old handle as a collection.
 *
 * @param  string  $source  The PHP source
 * @return list<string>
 */
function oldFacilitiesHandleLiterals(string $source): array
{
    $found = [];

    // Only string literals count, so a comment or a class name never matches
    foreach (token_get_all($source) as $token) {
        if (! is_array($token) || $token[0] !== T_CONSTANT_ENCAPSED_STRING) {
            continue;
        }

        $value = substr($token[1], 1, -1);

        // The handle alone, in a dotted or slashed path, or named as a collection or tree
        if (preg_match('/(?:^|[.\/])facilities(?:$|[.\/])|\bfacilities (?:collection|tree)\b/', $value) === 1) {
            $found[] = $token[1];
        }
    }

    return $found;
}

it('finds the old handle in a literal and nowhere else', function (): void {
    $source = <<<'PHP'
        <?php
        // the facilities collection
        $a = 'facilities';
        $b = "collections.facilities.building";
        $c = 'parking_facilities_not_imported';
        $d = 'points_of_interest';
        $e = 'collections.facilities';
        $f = 'content/collections/facilities/default/deck.md';
        $g = 'The facilities collection was not found';
        $h = 'Building facilities: 1 created';
        PHP;

    expect(oldFacilitiesHandleLiterals($source))->toBe([
        "'facilities'",
        '"collections.facilities.building"',
        "'collections.facilities'",
        "'content/collections/facilities/default/deck.md'",
        "'The facilities collection was not found'",
    ]);
});

it('names the collection points_of_interest', function (): void {
    expect(FacilityEntryWriter::COLLECTION)->toBe('points_of_interest');
});

it('leaves no source file naming the old handle', function (): void {
    $files = Finder::create()->files()->in(dirname(__DIR__, 2).'/src')->name('*.php');
    $hits = [];
    $read = 0;

    // Read every source file, so a count of zero hits is over the whole tree
    foreach ($files as $file) {
        $read++;

        foreach (oldFacilitiesHandleLiterals($file->getContents()) as $literal) {
            $hits[] = $file->getRelativePathname().': '.$literal;
        }
    }

    expect($read)->toBeGreaterThan(100)
        ->and($hits)->toBe([]);
});
