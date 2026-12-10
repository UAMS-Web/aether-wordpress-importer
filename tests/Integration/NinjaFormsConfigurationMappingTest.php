<?php

declare(strict_types=1);

/**
 * Each entry of the Ninja Forms configuration manager's two mapping tables (#697).
 *
 * The shared engine reads `FORM_CONFIGURATION_MAPPING` and
 * `FORM_CONFIGURATION_ACTION_MAPPING_EMAIL` entry by entry, so an entry dropped from either
 * table, or a flag switched off in it, loses one setting from every imported form without an
 * error. Each case here sets the source key an entry reads, and asserts the value that entry
 * writes, so removing any entry or flag fails a named case.
 *
 * The `translate_field_references` flags are the exception, and are not asserted: for Ninja
 * Forms the engine's own merge-tag pass, which runs on every mapped string, resolves the same
 * `{field:…}` and `{wp:…}` tags, so the flag changes no output.
 *
 * @command  php vendor/bin/pest tests/Integration/NinjaFormsConfigurationMappingTest.php
 */

use Statamic\Facades\Form as FormFacade;
use Statamic\Forms\Form;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\NinjaForms\FormConfigurationManager;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * Call a protected or private method on a fresh Ninja Forms configuration manager.
 *
 * @param  string  $method  The method name
 * @param  mixed  ...$args  The method's arguments
 * @return mixed What the method returned
 */
function nfmapCall(string $method, mixed ...$args): mixed
{
    $manager = new FormConfigurationManager;

    return (new ReflectionMethod($manager, $method))->invoke($manager, ...$args);
}

/**
 * Map one email action, as the API serves it, to its Statamic email configuration.
 *
 * @param  array<string, mixed>  $action  The action's keys, merged over a minimal email action
 * @return array<int|string, mixed> The email configuration
 */
function nfmapEmail(array $action): array
{
    $definition = [
        'fields' => [
            ['key' => 'email_1623450939394', 'type' => 'email', 'label' => 'Email'],
        ],
        'actions' => [$action + ['type' => 'email', 'active' => '1']],
    ];

    $configs = nfmapCall('mapNotificationsToEmailConfigurations', $definition, 'default');

    if (! \is_array($configs) || ! \is_array($configs[0] ?? null)) {
        throw new LogicException('No email configuration was mapped.');
    }

    return $configs[0];
}

it('maps each form setting the table names onto the form', function (): void {
    $form = FormFacade::make('ninja_mapping_settings');

    if (! $form instanceof Form) {
        throw new LogicException('FormFacade::make() returned no Statamic form.');
    }

    nfmapCall('mapFormConfigurationFields', $form, [
        'settings' => [
            'title' => 'Love Lights',
            'sub_limit_msg' => 'This form is full.',
            'not_logged_in_msg' => 'Log in to use this form.',
        ],
    ], 'default');

    expect($form->get('heading'))->toBe('Love Lights')
        ->and($form->get('limit_entries_message'))->toBe('This form is full.')
        ->and($form->get('not_logged_in_message'))->toBe('Log in to use this form.');
});

it('maps the action key to the email ID and its label to the email name', function (): void {
    $config = nfmapEmail(['key' => 'admin_notice', 'label' => 'Admin notice']);

    expect($config['id'] ?? null)->toBe('admin_notice')
        ->and($config['name'] ?? null)->toBe('Admin notice');
});

it('maps each recipient list, with the spaces around its commas removed', function (string $ninjaKey, string $statamicKey): void {
    $config = nfmapEmail([$ninjaKey => ' first@example.com , {field:email_1623450939394} ,, {wp:admin_email} ']);

    expect($config[$statamicKey] ?? null)->toBe('first@example.com,{{ email_1623450939394 }},{{ config:mail:from:address }}');
})->with([
    'to' => ['to', 'to'],
    'cc' => ['cc', 'cc'],
    'bcc' => ['bcc', 'bcc'],
    'from_address' => ['from_address', 'from'],
    'reply_to' => ['reply_to', 'reply_to'],
]);

it('maps the sender name, and falls back to the site name when it is empty', function (): void {
    expect(nfmapEmail(['from_name' => 'UAMS Web'])['from_name'] ?? null)->toBe('UAMS Web')
        ->and(nfmapEmail(['from_name' => ''])['from_name'] ?? null)->toBe('{{ site:name }}')
        ->and(nfmapEmail([])['from_name'] ?? null)->toBe('{{ site:name }}');
});

it('maps whether the action is switched on, as the flag Ninja Forms wrote', function (): void {
    // Without the entry, the engine's default would enable every action.
    expect(nfmapEmail(['active' => '0'])['enabled'] ?? null)->toBe('0')
        ->and(nfmapEmail(['active' => '1'])['enabled'] ?? null)->toBe('1');
});

it('maps the subject and the message with their field references resolved', function (): void {
    $config = nfmapEmail([
        'email_subject' => 'From {field:email_1623450939394}',
        'email_message' => '<p>{fields_table}</p>',
    ]);

    expect($config['subject'] ?? null)->toBe('From {{ email_1623450939394 }}')
        ->and($config['message'] ?? null)->toBe('<p>{{ all_fields }}</p>');
});
