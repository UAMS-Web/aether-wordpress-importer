<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Locations\LocationTermMatcher;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderCertifyingBodyReport;

/**
 * A report over four certification organizations, two of them sharing a title.
 *
 * @param  bool  $exists  Whether the `certification_organizations` taxonomy exists
 * @return ProviderCertifyingBodyReport The report
 */
function providerCertifyingBodyReport(bool $exists = true): ProviderCertifyingBodyReport
{
    return new ProviderCertifyingBodyReport(new LocationTermMatcher(
        static fn (string $taxonomy): ?array => $exists && $taxonomy === 'certification_organizations' ? [
            'abms' => 'American Board of Medical Specialties',
            'aoa-1' => 'American Osteopathic Association',
            'aoa-2' => 'American Osteopathic Association',
            'nccpa' => 'National Commission on Certification of Physician Assistants',
        ] : null,
        ProviderCertifyingBodyReport::TAXONOMIES
    ));
}

it('reports nothing for certifying bodies matched by slug or title', function (): void {
    expect(providerCertifyingBodyReport()->unmatched([
        '1' => ['slug' => 'abms', 'name' => 'ABMS'],
        '2' => ['slug' => 'american-board-of-medical-specialties', 'name' => 'American Board of Medical Specialties'],
    ]))->toBe([]);
});

it('reports nothing for several certifying bodies that each match a different organization', function (): void {
    expect(providerCertifyingBodyReport()->unmatched([
        '1' => ['slug' => 'abms', 'name' => 'ABMS'],
        '2' => ['slug' => 'nccpa', 'name' => 'NCCPA'],
    ]))->toBe([]);
});

it('reports a certifying body with no organization or more than one, in export order', function (): void {
    expect(providerCertifyingBodyReport()->unmatched([
        '1' => ['slug' => 'ncca', 'name' => 'National Commission for Certifying Agencies'],
        '2' => ['slug' => 'aoa', 'name' => 'American Osteopathic Association'],
    ]))->toBe([
        "certifying_body 'ncca' (National Commission for Certifying Agencies) has no matching term in certification_organizations",
        "certifying_body 'aoa' (American Osteopathic Association) matches more than one term ('aoa-1', 'aoa-2') in certification_organizations",
    ]);
});

it('reports every certifying body when the host has no certification_organizations taxonomy', function (): void {
    expect(providerCertifyingBodyReport(exists: false)->unmatched([
        '1' => ['slug' => 'abms', 'name' => 'American Board of Medical Specialties'],
    ]))->toBe([
        "certifying_body 'abms' (American Board of Medical Specialties): the certification_organizations taxonomy does not exist",
    ]);
});

it('reports nothing for an export with no certifying bodies', function (): void {
    expect(providerCertifyingBodyReport()->unmatched([]))->toBe([]);
});
