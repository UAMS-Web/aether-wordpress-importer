<?php

declare(strict_types=1);

/**
 * Tests that `formAuditApiForms()` serves each fixture it is given (#690): two fixtures read in
 * one test each come back as their own forms, rather than the second being answered with the
 * first one's page, which a fake shared between them would do.
 *
 * @command  php vendor/bin/pest tests/Integration/FormAuditApiFormsTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

require_once __DIR__.'/../Support/form-audit-test-support.php';

uses(StatamicTestCase::class);

/**
 * The id and title of each form a Gravity Forms fixture page serves.
 *
 * @param  string  $fixture  The fixture file name, without its extension
 * @return list<array{0: mixed, 1: mixed}>
 */
function formAuditApiFormsIdentity(string $fixture): array
{
    $forms = formAuditApiForms(new GravityFormsLoader, __DIR__.'/../Fixtures/form-audit/gravity-forms/'.$fixture.'.json');

    return array_map(static fn (array $form): array => [$form['id'] ?? null, $form['title'] ?? null], $forms);
}

it('serves each of two fixtures read in one test as its own page', function (): void {
    expect(formAuditApiFormsIdentity('simple-contact'))->toBe([['1', 'Simple Contact']])
        ->and(formAuditApiFormsIdentity('multi-notification'))->toBe([['2', 'Multi Notification']]);
});

it('serves a fixture read again after another as its own page', function (): void {
    formAuditApiFormsIdentity('multi-notification');

    expect(formAuditApiFormsIdentity('simple-contact'))->toBe([['1', 'Simple Contact']]);
});
