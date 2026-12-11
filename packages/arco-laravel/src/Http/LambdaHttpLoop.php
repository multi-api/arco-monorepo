<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Contracts\Routing\ResponseFactory;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Facade;
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Database\DatabaseConnections;
use Multiapi\Arco\Laravel\Log\LogContext;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Throwable;

/**
 * The loop of an HTTP function: Laravel boots once per execution environment (in web mode, as public/index.php
 * does, not through artisan) and every invocation, an API Gateway payload 2.0 event (a Lambda Function URL's has the
 * same shape), runs through the app's HTTP kernel. In http mode only the listed routes reach the app, except behind
 * CloudFront (`$trustedProxy`: a function only CloudFront reaches, `ARCO_HTTP_BEHIND_CLOUDFRONT=1`), where its
 * behaviors decide what arrives. In event mode every path does, after the loop answered warm-ups, checked the origin
 * secret CloudFront adds and served public files. Behind CloudFront the viewer's host and address come from the
 * headers CloudFront sets, see FunctionUrlEvent. Arco's http runtime starts it (runtime/http-loop.php).
 */
final class LambdaHttpLoop
{
    /** Answered by the loop itself, never by the app: `arco deploy` calls it to prove the function boots. */
    public const CHECK_PATH = '/.arco-http-check';

    /** The locale the app booted with, put back after every request. */
    private readonly ?string $locale;

    private readonly LoopOptions $options;

    private readonly ResponseWriter $writer;

    /** releaseDatabaseConnections() (ARCO_RELEASE_DB_CONNECTIONS=1): the connections close after each request. */
    private readonly bool $releasesConnections;

    /**
     * What is left of the request once its answer is out: terminate callbacks (defer(), app()->terminating()), the
     * uploaded files and the per-request state. Run by finish().
     */
    private ?\Closure $pending = null;

    /** The request's time limit is armed (event mode with a timeout) until finish() disarms it. */
    private bool $armed = false;

    /** Above this many bytes of headers API Gateway may refuse the answer. */
    private const HEADERS_WARNING_BYTES = 9500;

    /**
     * @param list<string>|LoopOptions $options a list is http mode with those routes
     */
    public function __construct(
        private readonly Application $app,
        private readonly RuntimeApiClient $api,
        array|LoopOptions $options,
        private readonly ?Telemetry $telemetry = null,
        private readonly bool $trustedProxy = false,
        ?ResponseWriter $writer = null,
    ) {
        $this->options = $options instanceof LoopOptions ? $options : new LoopOptions(LoopOptions::HTTP, $options);
        $this->writer = $writer ?? BufferedResponseWriter::forApi($api);
        $locale = $app->getLocale();
        $this->locale = $locale !== '' ? $locale : null;
        $this->releasesConnections = DatabaseConnections::releaseEnabled();
    }

    /** Serves invocations until the Runtime API fails; the exception ends the process and Lambda starts a new one. */
    public function run(): never
    {
        $this->serve();
        exit(0);
    }

    /**
     * Serves invocations until `requestsPerProcess` answers were written (warm-ups and invalid events do not count)
     * and returns that count, or until the Runtime API fails (the exception ends the process).
     */
    public function serve(): int
    {
        $served = 0;
        for (;;) {
            $invocation = $this->api->next();
            $requestId = $invocation['requestId'];
            if ($invocation['traceId'] !== null) {
                putenv("_X_AMZN_TRACE_ID={$invocation['traceId']}");
            }
            $traceId = LogContext::traceId($invocation['traceId']);
            // The answer goes out first; terminate callbacks and defer() run after it (finish()), before the next
            // invocation is asked for, as fastcgi_finish_request() does under PHP-FPM.
            try {
                try {
                    $event = json_decode($invocation['body'], true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($event)) {
                        throw new \InvalidArgumentException('The event is not a JSON object.');
                    }
                    $response = $this->answer($event, $requestId, $traceId);
                } catch (Throwable $e) {
                    // Not a Function URL event: nothing an HTTP client sent.
                    $this->report($e);
                    $this->api->invocationError($requestId, $e::class, $e->getMessage());
                    $this->count();
                    continue;
                }
                if (! isset($response['statusCode'])) {
                    // A warm-up: answered, not a request.
                    $this->api->respond($requestId, json_encode($response, JSON_THROW_ON_ERROR));
                    continue;
                }
                $this->warnAboutHeaders($response, $requestId);
                $this->writer->write($requestId, $response + ['cookies' => []]);
                $this->count();
                if ($this->options->requestsPerProcess !== null && ++$served >= $this->options->requestsPerProcess) {
                    return $served;
                }
            } finally {
                $this->finish();
            }
        }
    }

    /**
     * Answers one event and finishes the request (terminate callbacks included) before returning. serve() sends the
     * answer in between.
     *
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|array{arco: string}
     *         a warm-up (event mode) answers `{"arco": "warm"}`
     */
    public function handle(array $event, string $requestId, ?string $traceId): array
    {
        try {
            return $this->answer($event, $requestId, $traceId);
        } finally {
            $this->finish();
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|array{arco: string}
     */
    private function answer(array $event, string $requestId, ?string $traceId): array
    {
        if ($this->options->mode === LoopOptions::EVENT) {
            if (($event['arco'] ?? null) === 'warm') {
                return ['arco' => 'warm'];
            }
            if ($this->options->timeout !== null) {
                // Per request, work after the answer included: a CLI limit would otherwise count the whole process.
                // finish() disarms it on every way out: under FrankenPHP (ZTS) the limit runs on the wall clock, so
                // left armed the wait for the next invocation (or a frozen sandbox) used it up and the next request
                // died at once with "Maximum execution time".
                set_time_limit($this->options->timeout);
                $this->armed = true;
            }
        }

        return $this->handleRequest($event, $requestId, $traceId);
    }

    /** Runs what is left of the request once its answer is out, then disarms its time limit. */
    private function finish(): void
    {
        $pending = $this->pending;
        $this->pending = null;
        try {
            if ($pending !== null) {
                $pending();
            }
        } finally {
            if ($this->armed) {
                set_time_limit(0);
                $this->armed = false;
            }
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}
     */
    private function handleRequest(array $event, string $requestId, ?string $traceId): array
    {
        LogContext::replace($this->app, ['requestId' => $requestId, 'traceId' => $traceId]);
        $path = rawurldecode(FunctionUrlEvent::path($event));
        // Event mode trusts the viewer headers only on proof (the origin secret), whatever the constructor was told.
        $trusted = $this->options->mode === LoopOptions::EVENT ? false : $this->trustedProxy;
        if ($this->options->mode === LoopOptions::EVENT) {
            $secret = $this->options->originSecret;
            if ($secret !== null) {
                if (! hash_equals($secret, self::header($event, 'x-arco-origin'))) {
                    return ['statusCode' => 403, 'headers' => ['x-arco-web' => 'origin-denied'], 'body' => '', 'isBase64Encoded' => false];
                }
                $trusted = true;
            }
            if (RouteMatcher::matches([self::CHECK_PATH], $path)) {
                return self::notServed();
            }
            $static = $this->staticFile($event, $path);
            if ($static !== null) {
                return $static;
            }
        } elseif (RouteMatcher::matches([self::CHECK_PATH], $path) || (! $this->trustedProxy && ! RouteMatcher::matches($this->options->routes, $path))) {
            // Behind CloudFront its behaviors are the route gate: whatever arrives through the domain goes to the app.
            return self::notServed();
        }

        $kernel = $this->app->make(Kernel::class);
        $request = null;
        try {
            $request = FunctionUrlEvent::toRequest($event, $trusted);
            $response = $kernel->handle($request);
            $payload = FunctionUrlResponse::fromResponse(
                $response,
                $this->options->mode === LoopOptions::EVENT ? self::header($event, 'accept-encoding') : null,
            );
        } catch (Throwable $e) {
            // The client gets HTTP, not a Lambda error page.
            $this->report($e);
            $this->pending = fn () => $this->endRequest($request);
            return ['statusCode' => 500, 'headers' => ['content-type' => 'text/plain; charset=UTF-8'], 'body' => 'Server Error', 'isBase64Encoded' => false];
        }
        // Runs after the answer is sent (finish()).
        $this->pending = function () use ($kernel, $request, $response): void {
            try {
                $kernel->terminate($request, $response);
            } catch (Throwable $e) {
                $this->report($e);
            } finally {
                $this->endRequest($request);
            }
        };
        return $payload;
    }

    /** The uploaded files go and the per-request state is put back. */
    private function endRequest(?Request $request): void
    {
        if ($request !== null) {
            FunctionUrlEvent::cleanUp($request);
        }
        $this->resetState();
    }

    /** @return array{statusCode: int, headers: array<string, string>, body: string, isBase64Encoded: bool} */
    private static function notServed(): array
    {
        return ['statusCode' => 404, 'headers' => ['x-arco-http' => 'not-served'], 'body' => '', 'isBase64Encoded' => false];
    }

    /** @param array<array-key, mixed> $event */
    private static function header(array $event, string $name): string
    {
        $headers = $event['headers'] ?? null;
        foreach (is_array($headers) ? $headers : [] as $key => $value) {
            if (is_string($key) && strtolower($key) === $name && is_string($value)) {
                return $value;
            }
        }
        return '';
    }

    /**
     * A file of the public directory for a GET or HEAD request, as an answer; null when the request is for the app.
     *
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies: list<string>, body: string, isBase64Encoded: bool}|null
     */
    private function staticFile(array $event, string $path): ?array
    {
        $publicDir = $this->options->publicDir;
        $context = is_array($event['requestContext'] ?? null) ? $event['requestContext'] : [];
        $http = is_array($context['http'] ?? null) ? $context['http'] : [];
        $method = is_string($http['method'] ?? null) ? strtoupper($http['method']) : 'GET';
        if ($publicDir === null || ($method !== 'GET' && $method !== 'HEAD')) {
            return null;
        }
        try {
            $response = StaticFiles::response($publicDir, $path);
            if ($response === null) {
                return null;
            }
            $answer = FunctionUrlResponse::fromResponse($response, self::header($event, 'accept-encoding'));
        } catch (Throwable $e) {
            $this->report($e);
            return null;
        }
        if ($method === 'HEAD') {
            $answer['body'] = '';
            $answer['isBase64Encoded'] = false;
        }
        return $answer;
    }

    /** @param array<array-key, mixed> $answer */
    private function warnAboutHeaders(array $answer, string $requestId): void
    {
        $bytes = BufferedResponseWriter::headerBytes($answer);
        if ($bytes > self::HEADERS_WARNING_BYTES) {
            fwrite(\STDOUT, json_encode(['arco' => 'warning', 'type' => 'headers_too_large', 'bytes' => $bytes, 'requestId' => $requestId], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n");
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
        if ($this->releasesConnections) {
            $this->releaseConnections();
        }
    }

    /** releaseDatabaseConnections(): an idle database (Aurora Serverless v2 at 0 ACU) can pause while this function stays warm. */
    private function releaseConnections(): void
    {
        try {
            DatabaseConnections::release($this->app);
        } catch (Throwable $e) {
            $this->report($e);
        }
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
