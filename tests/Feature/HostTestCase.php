<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Feature;

use Tests\TestCase;
use UAMSWeb\Aether\WordPressImporter\Tests\Support\StrayRequestGuard;

/**
 * Base class for every `tests/Feature` file.
 *
 * `Tests\TestCase` is the host app's own base class, so this runs only inside
 * the booted `uams-statamic` app (see `tests/CLAUDE.md`). It adds one thing: no
 * test reaches the network (#882). A request no `Http::fake()` answers is
 * refused before it is sent, and the test fails even when the code under test
 * catches the refusal.
 */
abstract class HostTestCase extends TestCase
{
    /**
     * Refuses and records the requests this test does not fake.
     */
    protected StrayRequestGuard $strayRequests;

    /**
     * Boot the host app, then refuse stray requests.
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->strayRequests = new StrayRequestGuard;
        $this->strayRequests->arm();
    }

    /**
     * Fail a test that passed only because something caught a refused request.
     */
    protected function assertPostConditions(): void
    {
        parent::assertPostConditions();

        $this->strayRequests->failOnRefused();
    }
}
