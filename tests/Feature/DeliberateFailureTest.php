<?php

declare(strict_types=1);

uses(Tests\TestCase::class);

it('fails on purpose to show the check reports a failed host run', function (): void {
    expect(app()->bound('config'))->toBeFalse();
});
