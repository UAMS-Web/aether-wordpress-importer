<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderCertificationMapper;

/**
 * A mapper over two certifications, one a board certification, with numbered row ids.
 *
 * @return ProviderCertificationMapper The mapper
 */
function providerCertificationMapper(): ProviderCertificationMapper
{
    $row = 0;

    return new ProviderCertificationMapper(
        new LocationTermMatcher(
            static fn (string $taxonomy): ?array => $taxonomy === 'certifications' ? [
                'american-board-of-pediatrics-general-pediatrics' => "American Board of Pediatrics\u{00A0}\u{2014} General Pediatrics",
                'american-red-cross-basic-life-support' => "American Red Cross\u{00A0}\u{2014} Basic Life Support",
            ] : null,
            ['board' => ['field' => 'certifications', 'taxonomy' => 'certifications', 'single' => false]]
        ),
        static fn (): array => ['american-board-of-pediatrics-general-pediatrics' => true, 'american-red-cross-basic-life-support' => false],
        static function () use (&$row): string {
            return 'row-'.++$row;
        }
    );
}

/**
 * The export's `board` terms.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerBoardTerms(): Closure
{
    return static fn (string $taxonomy): array => $taxonomy === 'board' ? [
        '1' => ['slug' => 'american-board-of-pediatrics', 'name' => "American Board of Pediatrics\u{00A0}\u{2014} General Pediatrics"],
        '2' => ['slug' => 'basic-life-support-bls', 'name' => "American Red Cross\u{00A0}\u{2014} Basic Life Support"],
        '3' => ['slug' => 'american-board-of-urology', 'name' => "American Board of Urology\u{00A0}\u{2014} Urology"],
    ] : [];
}

it('makes each matched board a row of the set its board flag calls for, in stored order', function (): void {
    expect(providerCertificationMapper()->map(['physician_boards' => serialize(['2', '1'])], providerBoardTerms()))->toBe([
        'data' => ['certifications' => [
            ['id' => 'row-1', 'type' => 'other_certification', 'enabled' => true, 'activity' => 'american-red-cross-basic-life-support'],
            ['id' => 'row-2', 'type' => 'board_certification', 'enabled' => true, 'activity' => 'american-board-of-pediatrics-general-pediatrics'],
        ]],
        'unreadable' => [],
    ]);
});

it('reports a board with no certification and an id the export does not define', function (): void {
    expect(providerCertificationMapper()->map(['physician_boards' => serialize(['3', '9'])], providerBoardTerms()))->toBe([
        'data' => [],
        'unreadable' => [
            'physician_boards: term 9 is not in the export',
            "board 'american-board-of-urology' (American Board of Urology\u{00A0}\u{2014} Urology) has no matching term in certifications",
        ],
    ]);
});

it('writes nothing without boards', function (): void {
    expect(providerCertificationMapper()->map([], providerBoardTerms()))->toBe(['data' => [], 'unreadable' => []]);
});

it('reads the board flags once, makes a certification with no flag another certification, and an 8-character id by default', function (): void {
    $reads = 0;
    $mapper = new ProviderCertificationMapper(
        new LocationTermMatcher(
            static fn (string $taxonomy): ?array => $taxonomy === 'certifications' ? ['american-red-cross-basic-life-support' => "American Red Cross\u{00A0}\u{2014} Basic Life Support"] : null,
            ['board' => ['field' => 'certifications', 'taxonomy' => 'certifications', 'single' => false]]
        ),
        static function () use (&$reads): array {
            $reads++;

            return [];
        }
    );

    $mapper->map(['physician_boards' => '2'], providerBoardTerms());

    $mapped = $mapper->map(['physician_boards' => '2'], providerBoardTerms());
    /** @var list<array<string, mixed>> $rows */
    $rows = $mapped['data']['certifications'] ?? [];
    $row = $rows[0] ?? [];

    expect($row['type'] ?? null)->toBe('other_certification')
        ->and($row['id'] ?? null)->toBeString()->toHaveLength(8)
        ->and($reads)->toBe(1);
});
