<?php

declare(strict_types=1);

use Illuminate\Console\Command;
use Illuminate\Console\OutputStyle;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Http;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Output\BufferedOutput;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\MigrationApi\Client;
use UAMSWeb\Aether\WordPressImporter\Services\WordPressImport\Prompts\Loaders\MigrationApiFormLoader;

/*
 * Shared fixtures-directory resolution for the notification-audit dumps
 * (GravityFormsNotificationAuditTest, FormidableNotificationAuditTest) and for
 * the Ninja Forms per-form import tests, and the reader that serves a fixture
 * through the plugin's migration API loader.
 *
 * The fixtures are in the shape the migration API serves, a JSON list of forms
 * per plugin endpoint, not the plugins' own export formats (#690): the import
 * reads only the API since #77.
 *
 * Both audits ship with a minimal synthetic corpus committed under
 * tests/Fixtures/form-audit/, which is what they run against by default. That
 * default is package-relative, so the audits carry their own fixtures wherever
 * the package is installed and the host app needs no wiring to run them.
 *
 * The host app may still repoint either audit at a different corpus through
 * config testing.gf_audit_fixtures_dir / testing.frm_audit_fixtures_dir (backed
 * by the GF_AUDIT_FIXTURES_DIR / FRM_AUDIT_FIXTURES_DIR env vars in the host's
 * .env). That knob is host-side by construction — this package has no .env of
 * its own — and it is read through config() rather than env() so it survives a
 * cached config. An unset or non-string value falls back to the committed set.
 * A repointed directory must hold pages in the same API shape: the reader
 * refuses an export, naming the file.
 */

/**
 * Resolve the directory holding the Gravity Forms fixtures, each a `/forms/gravity` page.
 *
 * @return string Absolute path to the Gravity Forms fixtures directory.
 */
function formAuditGravityFormsFixturesDir(): string
{
    return formAuditFixturesDir(
        'testing.gf_audit_fixtures_dir',
        'gravity-forms'
    );
}

/**
 * Resolve the directory holding the Formidable Forms fixtures, each a `/forms/formidable` page.
 *
 * The committed `contact.json` is synthetic: one form (id 1) with one `email` action and
 * one `on_submit` (confirmation) action, minimal but in the shape the endpoint serves, so
 * the loader's action-to-view translation is exercised; it holds no real recipient data.
 * #690 rewrote it from the export it replaced, `contact.xml`, keeping each value.
 *
 * @return string Absolute path to the Formidable Forms fixtures directory.
 */
function formAuditFormidableFixturesDir(): string
{
    return formAuditFixturesDir(
        'testing.frm_audit_fixtures_dir',
        'formidable'
    );
}

/**
 * Resolve the directory holding the Ninja Forms fixtures, each a `/forms/ninja` page.
 *
 * The committed Ninja corpus is derived from the production exports rather than
 * hand-written: each fixture is a real export with its eight staff email addresses
 * replaced, its per-option `settingModel` scaffolding dropped from all but the first
 * option of each list, and any list longer than eight entries truncated. Structure —
 * fieldtypes, keys, repeater nesting, action wiring — is untouched, so the fixtures
 * exercise the real shapes at a fraction of the 716 KB the originals occupy.
 *
 * #690 put each in the shape the endpoint serves (`uamswp-migration-api`'s
 * `NinjaPayload`): the export's `settings`, `fields` and `actions` unchanged, with the
 * form's `id`, and its `key` and `title` lifted out of `settings`, at the top level, and
 * an `id` on each field and action. The form ids are the real ones (1, 2 and 3, from the
 * production file names); the field and action ids are their positions, from 1, because
 * an export carries no row ids to copy.
 *
 * The first option keeps its `settingModel` deliberately. That blob holds Ninja's
 * default template choice list (`One` / `Two` / `Three`), and sourcing choices from it
 * yields a blueprint of plausible placeholder options with no error raised — so the
 * corpus has to carry the trap for these tests to prove anything about surviving it.
 *
 * NF_AUDIT_FIXTURES_DIR repoints the tests at another directory of pages in this shape.
 * The private exports corpus holds `.nff` exports, which the API-only import never reads,
 * so it is no longer a directory to point this at.
 *
 * @return string Absolute path to the Ninja Forms fixtures directory.
 */
function formAuditNinjaFormsFixturesDir(): string
{
    return formAuditFixturesDir(
        'testing.nf_audit_fixtures_dir',
        'ninja-forms'
    );
}

/**
 * Resolve a form-audit fixtures directory, preferring the host-side override.
 *
 * @param  string  $configKey  Dotted config key carrying the host-side override.
 * @param  string  $committedSubdirectory  Sub-directory of the committed corpus.
 * @return string Absolute path to the resolved fixtures directory.
 */
function formAuditFixturesDir(string $configKey, string $committedSubdirectory): string
{
    // Read the host-side override, which is absent unless a developer sets it
    $configured = config($configKey);

    // Prefer the override whenever the host actually supplies one
    if (\is_string($configured) && $configured !== '') {
        return $configured;
    }

    // Fall back to the synthetic corpus committed alongside these tests
    return \dirname(__DIR__).'/Fixtures/form-audit/'.$committedSubdirectory;
}

/**
 * Read the forms an API-shaped fixture holds, through the loader the import runs.
 *
 * Each fixture is a page of the plugin's `/forms/<plugin>` endpoint: a JSON list of forms,
 * with no envelope (#690). Serving it through the loader rather than decoding it here keeps
 * the tests on the importer's own read path, including the per-plugin translation
 * `MigrationApiFormLoader::translateApiForm()` applies, so a fixture that the loader would
 * reshape is asserted on in the shape the mapping actually receives.
 *
 * Needs a booted container for `Http::fake()`, which every caller of this file has.
 *
 * @param  MigrationApiFormLoader  $loader  A fresh loader for the plugin the fixture belongs to
 * @param  string  $path  Absolute path to the fixture
 * @return list<array<array-key, mixed>> The forms, as the loader hands them to the mapping
 */
function formAuditApiForms(MigrationApiFormLoader $loader, string $path): array
{
    // Decode the page, failing loudly on malformed JSON or a page that is not a list
    $page = \json_decode(File::get($path), true, 512, JSON_THROW_ON_ERROR);

    if (! \is_array($page) || ! \array_is_list($page)) {
        throw new RuntimeException("Form fixture {$path} is not a list of forms, the shape the migration API serves.");
    }

    // Serve the page as the endpoint would, with the total the client paginates by. Each
    // fixture gets a host of its own: Laravel answers from the first fake whose pattern
    // matches, so a second fixture faked on a shared host would be served the first one's page
    $host = 'https://form-audit-'.\md5($path).'.test';
    Http::fake([
        $host.'/*' => Http::response($page, 200, ['X-WP-Total' => (string) \count($page)]),
    ]);
    $loader->setMigrationApiSource(new Client($host, 'form-audit'));

    // Run the load with a command whose output is discarded
    $command = new class extends Command
    {
        /**
         * The signature of this throwaway command.
         *
         * @var string
         */
        protected $signature = 'test:form-audit-api-forms';
    };
    $command->setOutput(new OutputStyle(new ArrayInput([]), new BufferedOutput));
    $forms = $loader->load($command);

    // A null read means the loader refused the page, which no fixture should provoke
    if ($forms === null) {
        throw new RuntimeException("The loader read nothing from {$path}.");
    }

    /** @var list<array<array-key, mixed>> $forms */
    return $forms;
}
