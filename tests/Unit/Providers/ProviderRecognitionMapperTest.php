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

it('reports an id the export does not define before a recognition with no list, and reads the lists once', function (): void {
    $reads = 0;
    $mapper = new ProviderRecognitionMapper(static function () use (&$reads): array {
        $reads++;

        return ['titles' => ['soiree-top-docs-2022' => 'Soirée Top Docs 2022'], 'ids' => ['soiree-top-docs-2022' => 'list-1']];
    });

    $mapper->map(['physician_recognitions' => '1'], providerRecognitionTerms());

    $mapped = $mapper->map(['physician_recognitions' => serialize(['9', '4', '1'])], providerRecognitionTerms());

    expect($mapped)->toBe([
        'data' => ['recognition_lists' => ['list-1']],
        'unreadable' => [
            'physician_recognitions: term 9 is not in the export',
            "recognition 'best-doctors-2018' (Best Doctors 2018) has no matching term in recognition_lists",
        ],
    ])->and($reads)->toBe(1);
});

it('matches the renamed Best Doctors 2020 recognition to its list by alias (#1069)', function (): void {
    $mapper = new ProviderRecognitionMapper(static fn (): array => [
        'titles' => ['best-doctors-in-america-2020' => 'Arkansas Times Best Doctors in America 2020'],
        'ids' => ['best-doctors-in-america-2020' => 'list-2020'],
    ]);
    $terms = static fn (string $taxonomy): array => $taxonomy === 'recognition' ? [
        '5672' => ['slug' => 'best-doctors-in-arkansas-2020', 'name' => 'Best Doctors in America 2020'],
        '4' => ['slug' => 'best-doctors-2018', 'name' => 'Best Doctors 2018'],
    ] : [];

    expect($mapper->map(['physician_recognitions' => serialize(['5672', '4'])], $terms))->toBe([
        'data' => ['recognition_lists' => ['list-2020']],
        'unreadable' => ["recognition 'best-doctors-2018' (Best Doctors 2018) has no matching term in recognition_lists"],
    ]);
});

it('reports the renamed Best Doctors 2020 recognition where the host lacks its list (#1069)', function (): void {
    $mapper = new ProviderRecognitionMapper(static fn (): array => [
        'titles' => ['soiree-top-docs-2022' => 'Soirée Top Docs 2022'],
        'ids' => ['soiree-top-docs-2022' => 'list-1'],
    ]);
    $terms = static fn (string $taxonomy): array => $taxonomy === 'recognition'
        ? ['5672' => ['slug' => 'best-doctors-in-arkansas-2020', 'name' => 'Best Doctors in America 2020']]
        : [];

    expect($mapper->map(['physician_recognitions' => '5672'], $terms))->toBe([
        'data' => [],
        'unreadable' => ["recognition 'best-doctors-in-arkansas-2020' (Best Doctors in America 2020) has no matching term in recognition_lists"],
    ]);
});
