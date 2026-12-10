<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderRecognitionMapper;

/**
 * A mapper over three recognition lists, two of them sharing a title.
 *
 * @return ProviderRecognitionMapper The mapper
 */
function providerRecognitionMapper(): ProviderRecognitionMapper
{
    return new ProviderRecognitionMapper(static fn (): array => [
        'titles' => ['soiree-top-docs-2022' => 'Soirée Top Docs 2022', 'ortho-2022' => 'Orthopedic Surgeon', 'ortho-2023' => 'Orthopedic Surgeon'],
        'ids' => ['soiree-top-docs-2022' => 'list-1', 'ortho-2022' => 'list-2', 'ortho-2023' => 'list-3'],
    ]);
}

/**
 * The export's `recognition` terms.
 *
 * @return Closure(string): array<array-key, array{slug: string, name: string}> The lookup
 */
function providerRecognitionTerms(): Closure
{
    return static fn (string $taxonomy): array => $taxonomy === 'recognition' ? [
        '1' => ['slug' => 'top-doctors-2022', 'name' => 'Soirée Top Docs 2022'],
        '2' => ['slug' => 'ortho-2023', 'name' => 'Orthopedic Surgeon'],
        '3' => ['slug' => 'orthopedic-surgeon', 'name' => 'Orthopedic Surgeon'],
        '4' => ['slug' => 'best-doctors-2018', 'name' => 'Best Doctors 2018'],
    ] : [];
}

it('matches each recognition to a list by slug or title, as entry ids in stored order', function (): void {
    expect(providerRecognitionMapper()->map(['physician_recognitions' => serialize(['2', '1'])], providerRecognitionTerms()))->toBe([
        'data' => ['recognition_lists' => ['list-3', 'list-1']],
        'unreadable' => [],
    ]);
});

it('reports a recognition with no list or more than one', function (): void {
    expect(providerRecognitionMapper()->map(['physician_recognitions' => serialize(['4', '3'])], providerRecognitionTerms()))->toBe([
        'data' => [],
        'unreadable' => [
            "recognition 'best-doctors-2018' (Best Doctors 2018) has no matching term in recognition_lists",
            "recognition 'orthopedic-surgeon' (Orthopedic Surgeon) matches more than one term ('ortho-2022', 'ortho-2023') in recognition_lists",
        ],
    ]);
});
