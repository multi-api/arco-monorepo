<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Log\LogContext;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Throwable;

/**
 * The loop of an HTTP function: Laravel boots once per execution environment (in web mode, as public/index.php
 * does, not through artisan) and every invocation, a Lambda Function URL event, runs through the app's HTTP kernel.
 * Only the listed routes reach the app, except behind CloudFront, where its behaviors decide what arrives. `$trustedProxy` (a function only CloudFront reaches) reads the viewer's host
 * and address from the headers CloudFront sets, see FunctionUrlEvent. Arco's http runtime starts it (runtime/http-loop.php).
 */
final class LambdaHttpLoop
{
    /** Answered by the loop itself, never by the app: `arco deploy` calls it to prove the function boots. */
    public const CHECK_PATH = '/.arco-http-check';

    /** The locale the app booted with, put back after every request. */
    private readonly ?string $locale;

    /**
     * @param list<string> $routes
     */
    public function __construct(
        private readonly Application $app,
        private readonly RuntimeApiClient $api,
        private readonly array $routes,
        private readonly ?Telemetry $telemetry = null,
        private readonly bool $trustedProxy = false,
    ) {
        $locale = $app->getLocale();
        $this->locale = $locale !== '' ? $locale : null;
    }

    /** Serves invocations until the Runtime API fails; the exception ends the process and Lambda starts a new one. */
    public function run(): never
    {
        for (;;) {
            $invocation = $this->api->next();
            $requestId = $invocation['requestId'];
            if ($invocation['traceId'] !== null) {
                putenv("_X_AMZN_TRACE_ID={$invocation['traceId']}");
            }
            $traceId = LogContext::traceId($invocation['traceId']);
            try {
                $event = json_decode($invocation['body'], true, flags: JSON_THROW_ON_ERROR);
                if (! is_array($event)) {
                    throw new \InvalidArgumentException('The event is not a JSON object.');
                }
                $response = $this->handle($event, $requestId, $traceId);
            } catch (Throwable $e) {
                // Not a Function URL event: nothing an HTTP client sent.
                $this->report($e);
                $this->api->invocationError($requestId, $e::class, $e->getMessage());
                $this->count();
                continue;
            }
            $this->api->respond($requestId, json_encode($response, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES));
            $this->count();
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}
     */
    public function handle(array $event, string $requestId, ?string $traceId): array
    {
        LogContext::replace($this->app, ['requestId' => $requestId, 'traceId' => $traceId]);
        $path = rawurldecode(FunctionUrlEvent::path($event));
        // Behind CloudFront (`$trustedProxy`) its behaviors are the route gate: whatever arrives through the domain goes to the app.
        if (RouteMatcher::matches([self::CHECK_PATH], $path) || (! $this->trustedProxy && ! RouteMatcher::matches($this->routes, $path))) {
            return ['statusCode' => 404, 'headers' => ['x-arco-http' => 'not-served'], 'body' => '', 'isBase64Encoded' => false];
        }

        $kernel = $this->app->make(Kernel::class);
        $request = null;
        try {
            try {
                $request = FunctionUrlEvent::toRequest($event, $this->trustedProxy);
                $response = $kernel->handle($request);
                $payload = FunctionUrlResponse::fromResponse($response);
            } catch (Throwable $e) {
                // The client gets HTTP, not a Lambda error page.
                $this->report($e);
                return ['statusCode' => 500, 'headers' => ['content-type' => 'text/plain; charset=UTF-8'], 'body' => 'Server Error', 'isBase64Encoded' => false];
            }
            try {
                $kernel->terminate($request, $response);
            } catch (Throwable $e) {
                $this->report($e);
            }
            return $payload;
        } finally {
            if ($request !== null) {
                FunctionUrlEvent::cleanUp($request);
            }
            $this->resetState();
        }
    }

    /**
     * What the app must forget between two requests, like Octane does, so nothing one caller did reaches the next.
     * Reset: scoped container instances, resolved facades, the auth guards (a guard caches its user), the session
     * manager and store (a store keeps its attributes), the redirector, response factory and StartSession middleware (they
     * hold the store or the manager), the cookies queued for the response, the log context and the
     * uploaded files' temporary copies, the locale (back to the boot-time one) and any database transaction a
     * request left open (rolled back to level 0 on every connection resolved so far, so the next request
     * never runs inside it). Kept on purpose: every other singleton (config, routes, the database
     * connections themselves, the cache, the container itself) and the `request` instance until the kernel replaces it with
     * the next one, which also moves the URL generator over (forgetting it would leave the generator on the old request).
     */
    private function resetState(): void
    {
        $this->app->forgetScopedInstances();
        if ($this->app->resolved('auth')) {
            $auth = $this->app->make('auth');
            if (is_object($auth) && method_exists($auth, 'forgetGuards')) {
                $auth->forgetGuards();
            }
        }
        // `redirect` captured the old session store when it was built, the response factory holds the redirector and
        // the StartSession middleware is a singleton holding the session manager: all follow the new store.
        foreach (['auth.driver', 'session', 'session.store', 'redirect', ResponseFactory::class, 'Illuminate\\Session\\Middleware\\StartSession'] as $abstract) {
            $this->app->forgetInstance($abstract);
        }
        if ($this->app->resolved('cookie')) {
            $cookies = $this->app->make('cookie');
            if (is_object($cookies) && method_exists($cookies, 'flushQueuedCookies')) {
                $cookies->flushQueuedCookies();
            }
        }
        Facade::clearResolvedInstances();
        $this->restoreLocale();
        $this->rollBackTransactions();
    }

    private function restoreLocale(): void
    {
        if ($this->locale === null) {
            return;
        }
        try {
            if ($this->app->getLocale() !== $this->locale) {
                $this->app->setLocale($this->locale);
            }
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    /** A request that threw or returned inside DB::beginTransaction() would leave the next one in its transaction. */
    private function rollBackTransactions(): void
    {
        if (! $this->app->resolved('db')) {
            return;
        }
        try {
            $manager = $this->app->make('db');
            $connections = is_object($manager) && method_exists($manager, 'getConnections') ? $manager->getConnections() : [];
            foreach (is_iterable($connections) ? $connections : [] as $connection) {
                if (is_object($connection) && method_exists($connection, 'transactionLevel') && method_exists($connection, 'rollBack') && $connection->transactionLevel() > 0) {
                    $connection->rollBack(0);
                }
            }
        } catch (Throwable $e) {
            $this->report($e);
        }
    }

    /** One `web` invocation, after its answer: outside the request's latency. */
    private function count(): void
    {
        $this->telemetry?->count('web');
        $this->telemetry?->tick();
    }

    private function report(Throwable $e): void
    {
        try {
            $this->app->make(ExceptionHandler::class)->report($e);
        } catch (Throwable) {
            // Reporting must never stop the loop.
        }
    }
}
