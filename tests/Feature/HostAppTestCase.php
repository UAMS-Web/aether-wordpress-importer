<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Feature;

use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Base class for every `tests/Feature` file: the host app's `Tests\TestCase`, with
 * outbound HTTP refused.
 *
 * A file binds it with `uses(HostAppTestCase::class)`, or through
 * {@see WordPressImportTestCase} when it needs the import helpers. Like everything
 * in `tests/Feature` it runs only inside the booted `uams-statamic` app (see
 * `tests/CLAUDE.md`), which loads its own `tests/Pest.php` rather than this
 * package's, so a guard declared there would never reach these files.
 *
 * **Why the guard is here (#881).** The exports these tests build name a site, and
 * importer code reaches URLs built from it. Without the guard a test that forgets an
 * `Http::fake()` sends a real request to that site on every host-app run, silently.
 * With it the request throws, naming the URL, before anything is sent.
 */
abstract class HostAppTestCase extends TestCase
{
    /**
     * Boot the host app, then refuse any request no fake answers.
     */
    protected function setUp(): void
    {
        parent::setUp();

        // A request with no matching `Http::fake()` throws instead of reaching the network
        Http::preventStrayRequests();
    }
}
