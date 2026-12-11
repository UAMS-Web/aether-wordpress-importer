<?php

declare(strict_types=1);

/**
 * The live entries of the Formidable Forms configuration manager's confirmation and email
 * content tables (#697).
 *
 * The shared engine reads `FORM_CONFIGURATION_ACTION_MAPPING_CONFIRMATION_CONTENT` and
 * `FORM_CONFIGURATION_ACTION_MAPPING_EMAIL_CONTENT` entry by entry, so an entry dropped from
 * either table, or a flag switched off in it, loses one setting from every imported
 * confirmation or email action without an error. Each case here sets the source key an
 * entry reads and asserts the value that entry writes. Together with
 * `FormidableFormsFormConfigurationManagerTest`, which covers `email_to` and
 * `email_subject`, removing a live entry or switching off one of its flags fails a case.
 *
 * Three kinds of item are not asserted, because no output depends on them: an entry that
 * maps to no Statamic attribute, which the engine skips before reading anything in it; a
 * null item in a `based_on_other_attribute_value` map, which resolves exactly as a missing
 * one; and a value translation that maps a value to itself.
 *
 * @command  php vendor/bin/pest tests/Integration/FormidableFormsConfigurationMappingTest.php
 */

use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Assets\AssetImporter;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Forms\Utilities\FormidableForms\FormConfigurationManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ImportWarningManager;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Utilities\ProcessingContext;
use UAMSWeb\Aether\WordPressImporter\Tests\StatamicTestCase;

uses(StatamicTestCase::class);

/**
 * A form's fields: an email field and a select.
 *
 * @return list<array<string, mixed>> The fields
 */
function ffmapFields(): array
{
    return [
        ['id' => '3', 'field_key' => 'contact_email', 'name' => 'Email Address', 'type' => 'email'],
        ['id' => '4', 'field_key' => 'department', 'name' => 'Department', 'type' => 'select'],
    ];
}

/**
 * Map one default confirmation view by its content, as the manager does.
 *
 * @param  FormConfigurationManager  $manager  The manager
 * @param  array<string, mixed>  $view  The confirmation's settings
 * @param  ?AssetImporter  $importer  The asset importer, which Bard conversion needs
 * @return array<int|string, mixed> The mapped confirmation
 */
function ffmapConfirmation(FormConfigurationManager $manager, array $view, ?AssetImporter $importer = null): array
{
    $mapped = (new ReflectionMethod($manager, 'processSingleConfirmationView'))
        ->invoke($manager, $view, ['fields' => ffmapFields()], 'default', $importer);

    if (! \is_array($mapped)) {
        throw new LogicException('No confirmation was mapped.');
    }

    return $mapped;
}

/**
 * Map one email action, as the API serves it, to its Statamic email configuration.
 *
 * @param  FormConfigurationManager  $manager  The manager
 * @param  array<string, mixed>  $content  The action's settings
 * @param  ?AssetImporter  $importer  The asset importer, which Bard conversion needs
 * @return array<int|string, mixed> The email configuration
 */
function ffmapEmail(FormConfigurationManager $manager, array $content, ?AssetImporter $importer = null): array
{
    $view = ['excerpt' => 'email', 'title' => 'Notify the office', 'post_name' => 'notify-office', 'status' => 'publish', 'content' => \json_encode($content)];

    $configs = (new ReflectionMethod($manager, 'mapNotificationsToEmailConfigurations'))
        ->invoke($manager, ['id' => '57', 'fields' => ffmapFields(), 'views' => [$view]], 'default', $importer);

    if (! \is_array($configs) || ! \is_array($configs[0] ?? null)) {
        throw new LogicException('No email configuration was mapped.');
    }

    return $configs[0];
}

beforeEach(function (): void {
    $this->manager = new FormConfigurationManager;
    $this->importer = $this::createStub(AssetImporter::class);
    ImportWarningManager::clearWarnings();
});

afterEach(function (): void {
    ImportWarningManager::clearWarnings();
    ProcessingContext::clearFormConfigContext();
});

it('maps each success action to its Statamic confirmation type', function (string $action, string $type): void {
    expect(ffmapConfirmation($this->manager, ['success_action' => $action])['confirmation_type'] ?? null)->toBe($type);
})->with([
    'a message' => ['message', 'message'],
    'a redirect' => ['redirect', 'redirect'],
    'a page' => ['page', 'replace'],
]);

it('maps a message confirmation to Bard, with its field references resolved', function (): void {
    $message = ffmapConfirmation($this->manager, ['success_action' => 'message', 'success_msg' => 'Thanks, [3].'], $this->importer)['confirmation_message'] ?? null;

    expect($message)->toBeArray()->not->toBeEmpty()
        ->and(\json_encode($message))->toContain('submission:email_address_3')->not->toContain('[3]');
});

it('maps every setting of a redirect confirmation', function (): void {
    $mapped = ffmapConfirmation($this->manager, [
        'success_action' => 'redirect',
        'success_url' => 'https://www.uams.edu/',
        'open_in_new_tab' => '1',
        'redirect_delay' => '1',
        'redirect_delay_time' => '8',
        'redirect_delay_msg' => 'Taking [3] to the next page.',
    ], $this->importer);

    $message = $mapped['confirmation_redirect_message'] ?? null;

    expect(\array_diff_key($mapped, ['confirmation_redirect_message' => true]))->toBe([
        'confirmation_type' => 'redirect',
        'confirmation_redirect_url' => 'https://www.uams.edu/',
        'confirmation_redirect_target' => '1',
        'confirmation_redirect_delay_query' => true,
        'confirmation_redirect_delay_time' => '8',
    ])
        ->and($message)->toBeArray()->not->toBeEmpty()
        ->and(\json_encode($message))->toContain('submission:email_address_3')->not->toContain('[3]');
});

it('maps a page confirmation to the entry the WordPress page was imported as', function (): void {
    $this->manager->setPageDataMapping(['42' => ['entry' => 'imported-entry-id']]);

    expect(ffmapConfirmation($this->manager, ['success_action' => 'page', 'success_page_id' => '42']))->toBe([
        'confirmation_type' => 'replace',
        'confirmation_replace_entry' => 'imported-entry-id',
    ]);
});

it('maps each copy and reply recipient list, with field references resolved and the spaces around its commas removed', function (string $key): void {
    $config = ffmapEmail($this->manager, ['email_to' => 'a@uams.edu', $key => ' [3], office@uams.edu ']);

    expect($config[$key] ?? null)->toBe('{{ submission:email_address_3 }},office@uams.edu')
        ->and($config[$key.'_type'] ?? null)->toBe('email');
})->with(['cc', 'bcc', 'reply_to']);

it('maps the email message to Bard, with its field references resolved', function (): void {
    $message = ffmapEmail($this->manager, ['email_to' => 'a@uams.edu', 'email_message' => 'From [3].'], $this->importer)['message'] ?? null;

    expect($message)->toBeArray()->not->toBeEmpty()
        ->and(\json_encode($message))->toContain('submission:email_address_3')->not->toContain('[3]');
});

it('splits the sender into its addresses and names, resolving field references in each', function (): void {
    $config = ffmapEmail($this->manager, ['email_to' => 'a@uams.edu', 'from' => '[Department] <[3]>']);

    expect($config['from'] ?? null)->toBe('{{ submission:email_address_3 }}')
        ->and($config['from_name'] ?? null)->toBe('{{ submission:department_4 }}');
});

it('removes the spaces around the commas between sender addresses', function (): void {
    expect(ffmapEmail($this->manager, ['email_to' => 'a@uams.edu', 'from' => 'Office <office@uams.edu> , Desk <desk@uams.edu>'])['from'] ?? null)
        ->toBe('office@uams.edu,desk@uams.edu');
});
