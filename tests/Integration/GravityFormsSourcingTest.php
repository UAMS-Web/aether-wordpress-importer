<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\GravityFormsLoader;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\MigrationApiFixtures;

/**
 * The form-plugin sourcing seam (wordpress-importer-archive#809).
 *
 * The migration API serves `GFAPI::get_form()` output, the native form array the mapping
 * consumes, so the loader hands it on as a plain list of forms. Since #77 it is the only
 * source: with none configured the loader reads nothing.
 *
 * @command  php vendor/bin/pest tests/Integration/GravityFormsSourcingTest.php
 */
uses(StatamicTestCase::class);

/**
 * One real-shaped Gravity Forms definition.
 *
 * @return array<string, mixed>
 */
function gravitySampleForm(): array
{
    return MigrationApiFixtures::form('gravity', [
        'id' => '12',
        'title' => 'Request an Appointment',
        'description' => 'Tell us how to reach you.',
        'labelPlacement' => 'top_label',
        'fields' => [
            [
                'id' => 1,
                'type' => 'text',
                'label' => 'Full name',
                'isRequired' => true,
            ],
            [
                'id' => 2,
                'type' => 'email',
                'label' => 'Email',
                'isRequired' => true,
            ],
        ],
        'notifications' => [
            '5e8c' => [
                'id' => '5e8c',
                'name' => 'Admin Notification',
                'to' => '{admin_email}',
                'subject' => 'New appointment request',
            ],
        ],
    ]);
}

/**
 * A Gravity Forms loader with no API source configured yet.
 */
function gravityLoader(): GravityFormsLoader
{
    return new GravityFormsLoader;
}

/**
 * A command with output attached, which the loader writes its count line to.
 *
 * A container-resolved `Command` has no output style and raises the moment anything calls
 * `info()` — which is a test-harness gap rather than anything about the loader.
 */
function loaderCommand(): Command
{
    $command = new class extends Command
    {
        protected $signature = 'test:loader-host';
    };

    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));

    return $command;
}

it('reads the form definitions the API serves, as a plain list', function (): void {
    $form = gravitySampleForm();

    Http::fake([
        '*/forms/gravity*' => Http::response([$form], 200, ['X-WP-Total' => '1']),
    ]);

    $loader = gravityLoader();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));
    $fromApi = $loader->load(loaderCommand());

    // The native `GFAPI::get_form()` arrays, untranslated
    expect($fromApi)->toBe([$form]);

    /** @var array<string, mixed> $first */
    $first = ((array) $fromApi)[0];

    expect($first['id'])->toBe('12')
        ->and($first['title'])->toBe('Request an Appointment')
        ->and($first['fields'])->toHaveCount(2)
        ->and($first['notifications'])->toHaveKey('5e8c');
});

it('reads nothing when no API source is configured', function (): void {
    // The control for the arm above: a loader that read the API with no source configured
    // would satisfy it too. With the file path gone (#77) there is nothing else to read.
    Http::fake([
        '*' => Http::response('should not be called', 500),
    ]);

    $loader = gravityLoader();

    expect($loader->hasMigrationApiSource())->toBeFalse()
        ->and($loader->load(loaderCommand()))->toBeNull();

    Http::assertNothingSent();
});

it('reads nothing once the API source is cleared', function (): void {
    Http::fake([
        '*' => Http::response('should not be called', 500),
    ]);

    $loader = gravityLoader();

    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));
    expect($loader->hasMigrationApiSource())->toBeTrue();

    // The singleton hazard the MinervaKB precedent records: this object outlives the run
    // that configured it, so a second import in one process would inherit the first run's
    // source unless the command clears it on both branches.
    $loader->clearMigrationApiSource();

    expect($loader->hasMigrationApiSource())->toBeFalse()
        ->and($loader->load(loaderCommand()))->toBeNull();

    Http::assertNothingSent();
});

it('keeps only form definitions when the API response carries a scalar alongside them', function (): void {
    // The filter in `loadFromApi()` exists so the returned shape is a list of forms whichever
    // source produced it, rather than depending on the server never sending anything else.
    // Without this arm that filter is unverified: a fake returning a clean list passes just
    // as happily with the filter deleted — measured, the mutant survived until this existed.
    Http::fake([
        '*/forms/gravity*' => Http::response(
            [gravitySampleForm(), '2.7.4', gravitySampleForm()],
            200,
            ['X-WP-Total' => '3']
        ),
    ]);

    $loader = gravityLoader();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $forms = $loader->load(loaderCommand());

    expect($forms)->not->toBeNull()
        ->and($forms)->toHaveCount(2)
        // Re-keyed from zero, so a consumer indexing the list does not meet a hole where the
        // scalar was.
        ->and(\array_keys((array) $forms))->toBe([0, 1]);

    /** @var array<string, mixed> $kept */
    $kept = ((array) $forms)[0];

    expect($kept['title'])->toBe('Request an Appointment');
});

it('sends the site id the run was scoped to, so definitions come from that site', function (): void {
    // The defect this pins shipped to the gate: the site was stored and never sent, so a run
    // scoped to site N materialized that site's content and read its form definitions from
    // whatever the addressed root serves by default. Nothing on screen distinguishes the two,
    // and the definitions drive blueprint and field mapping.
    //
    // No earlier test could catch it — every `setMigrationApiSource()` call above passes no
    // site, and the `forms/gravity` fake matches with or without the parameter.
    Http::fake([
        '*/forms/gravity*' => Http::response([gravitySampleForm()], 200, ['X-WP-Total' => '1']),
    ]);

    $loader = gravityLoader();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'), 7);

    $loader->load(loaderCommand());

    $urls = [];

    Http::assertSent(function (Request $request) use (&$urls): bool {
        $urls[] = $request->url();

        return true;
    });

    expect($urls)->not->toBeEmpty()
        ->and($urls[0])->toContain('site=7');
});

it('sends no site parameter when the run was not scoped to one', function (): void {
    // The control. Without it, a loader that hardcoded any site would satisfy the arm above
    // while breaking every unscoped run — and `site=` on a single-site install is the shape
    // wordpress-importer-archive#671 refuses on two endpoints.
    Http::fake([
        '*/forms/gravity*' => Http::response([gravitySampleForm()], 200, ['X-WP-Total' => '1']),
    ]);

    $loader = gravityLoader();
    $loader->setMigrationApiSource(new Client('https://example.test', 'shhh'));

    $loader->load(loaderCommand());

    $urls = [];

    Http::assertSent(function (Request $request) use (&$urls): bool {
        $urls[] = $request->url();

        return true;
    });

    expect($urls)->not->toBeEmpty()
        ->and($urls[0])->not->toContain('site=');
});
