<?php

declare(strict_types=1);

use PHPUnit\Framework\Assert;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Providers\ProviderTitleMapper;
use UAMSWeb\Aether\WordPressImporter\Tests\Feature\HostTestCase;

uses(HostTestCase::class);

/**
 * Tests that the title mapper's copy of the people package's academic leadership unit
 * table matches the package the host app installs (#1107).
 *
 * The importer does not require `uams-web/aether-people`, so it cannot read
 * `AcademicLeadershipUnitRoles` itself and keeps a copy. The host app installs the
 * package, so this host-bound test is where the two can be compared: a change to the
 * people package's table fails it here rather than letting the importer write a unit the
 * package's save-time rule refuses. The class arrived in aether-people#412, so a host
 * on an older release skips, naming what it needs.
 *
 * @command  php artisan test vendor/uams-web/aether-wordpress-importer/tests/Feature/ProviderTitleUnitRolesParityTest.php
 */
it('keeps the leadership unit roles the people package limits each title object to (#1107)', function (): void {
    $class = 'UAMSWeb\Aether\People\Support\AcademicLeadershipUnitRoles';

    if (! class_exists($class)) {
        Assert::markTestSkipped("The installed uams-web/aether-people has no {$class}; it needs a release with aether-people#412.");
    }

    expect(ProviderTitleMapper::LEADERSHIP_UNIT_ROLE_BY_OBJECT)->toBe(constant("{$class}::ROLE_BY_OBJECT"))
        ->and(ProviderTitleMapper::LEADERSHIP_FALLBACK_UNIT_ROLES)->toBe(constant("{$class}::FALLBACK_ROLES"))
        ->and(ProviderTitleMapper::ACADEMIC_LEADERSHIP_UNIT_ROLES)->toBe(constant("{$class}::OFFERED_ROLES"));
});
