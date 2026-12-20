<?php

declare(strict_types=1);

namespace UAMSWeb\Aether\WordPressImporter\Tests\Support;

use Closure;
use Illuminate\Http\Client\StrayRequestException;
use Illuminate\Support\Facades\Http;
use PHPUnit\Framework\Assert;
use Psr\Http\Message\RequestInterface;

/**
 * Refuses every HTTP request no `Http::fake()` answers, and remembers each one
 * it refused, so that a refusal the code under test catches still fails the
 * test (#882).
 *
 * Laravel's `preventStrayRequests()` throws at the request. The redirect walk
 * and the asset download retries let that through (#881), but an import also
 * runs through broad `catch (Exception)` blocks that log and carry on, and there
 * the refusal would only appear as a missing asset. The recording does not
 * depend on what any of them catches.
 */
final class StrayRequestGuard
{
    /**
     * The URL of each refused request, in the order they were made.
     *
     * @var list<string>
     */
    private array $refused = [];

    /**
     * Refuse stray requests from here on, and record each refusal.
     */
    public function arm(): void
    {
        Http::preventStrayRequests();

        // Global middleware wraps the handler that throws, so it sees every refusal
        Http::globalMiddleware(
            fn (callable $handler): Closure => function (RequestInterface $request, array $options) use ($handler): mixed {
                try {
                    return $handler($request, $options);
                } catch (StrayRequestException $strayRequest) {
                    $this->refused[] = (string) $request->getUri();

                    throw $strayRequest;
                }
            }
        );
    }

    /**
     * Return the refused URLs and forget them, for a test that expects a refusal.
     *
     * @return list<string> The URL of each refused request, in order
     */
    public function takeRefused(): array
    {
        $refused = $this->refused;
        $this->refused = [];

        return $refused;
    }

    /**
     * Fail the test when a request was refused, naming each URL.
     */
    public function failOnRefused(): void
    {
        $refused = $this->takeRefused();

        if ($refused !== []) {
            Assert::fail(
                'The test sent requests that no Http::fake() answers, and something caught the refusal: '
                .implode(', ', array_unique($refused))
            );
        }
    }
}
