<?php

declare(strict_types=1);

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderMembershipRows;

/**
 * A provider's memberships as the rows of the `member_of` grid (#1331).
 *
 * @command  php vendor/bin/pest tests/Unit/Providers/ProviderMembershipRowsTest.php
 */
it('makes one row for each organization, in order, with the same id in every run', function (): void {
    expect(ProviderMembershipRows::make(['ama', 'acs', 'ama'], null))->toBe([
        ['id' => substr(hash('sha256', 'member_of:ama'), 0, 8), 'organization' => 'ama', 'membership_level' => 'member'],
        ['id' => substr(hash('sha256', 'member_of:acs'), 0, 8), 'organization' => 'acs', 'membership_level' => 'member'],
    ]);
});

it('keeps the row an entry holds for an organization, and writes only the organizations named', function (): void {
    $fellow = ['id' => 'own', 'organization' => 'acs', 'membership_level' => 'fellow'];

    $rows = ProviderMembershipRows::make(['ama', 'acs'], [
        $fellow,
        ['id' => 'second', 'organization' => 'acs', 'membership_level' => 'member'],
        ['id' => 'other', 'organization' => 'gone', 'membership_level' => 'fellow'],
    ]);

    expect($rows)->toHaveCount(2)
        ->and($rows[0]['organization'] ?? null)->toBe('ama')
        ->and($rows[1] ?? null)->toBe($fellow);
});

it('makes a row where the entry holds no readable one', function (mixed $stored): void {
    expect(ProviderMembershipRows::make(['ama'], $stored))->toBe(ProviderMembershipRows::make(['ama'], null));
})->with([
    'the old list of slugs' => [['ama']],
    'one slug' => ['ama'],
    'a row with no organization' => [[['id' => 'own', 'membership_level' => 'fellow']]],
    'a row whose organization is a list' => [[['id' => 'own', 'organization' => ['ama']]]],
]);

it('turns only the plain slugs of a stored list into rows', function (): void {
    $row = ['id' => 'own', 'organization' => 'acs', 'membership_level' => 'fellow'];

    expect(ProviderMembershipRows::upgrade(['ama', $row]))->toBe([...ProviderMembershipRows::make(['ama'], null), $row])
        ->and(ProviderMembershipRows::upgrade('ama'))->toBe('ama')
        ->and(ProviderMembershipRows::upgrade(null))->toBeNull();
});
