<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Http\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Facade;
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Log\LogContext;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Throwable;

/**
 * The loop of an HTTP function: Laravel boots once per execution environment (in web mode, as public/index.php
 * does, not through artisan) and every invocation, a Lambda Function URL event, runs through the app's HTTP kernel.
 * Only the listed routes reach the app. Arco's http runtime starts it (runtime/http-loop.php).
 */
final class LambdaHttpLoop
{
    /** Answered by the loop itself, never by the app: `arco deploy` calls it to prove the function boots. */
    public const CHECK_PATH = '/.arco-http-check';

    /**
     * @param list<string> $routes
     */
    public function __construct(
        private readonly Application $app,
        private readonly RuntimeApiClient $api,
        private readonly array $routes,
        private readonly ?Telemetry $telemetry = null,
    ) {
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
        $path = rawurldecode(is_string($event['rawPath'] ?? null) ? $event['rawPath'] : '/');
        if (RouteMatcher::matches([self::CHECK_PATH], $path) || ! RouteMatcher::matches($this->routes, $path)) {
            return ['statusCode' => 404, 'headers' => ['x-arco-http' => 'not-served'], 'body' => '', 'isBase64Encoded' => false];
        }

        $kernel = $this->app->make(Kernel::class);
        try {
            $request = FunctionUrlEvent::toRequest($event);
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
        $this->resetScope();
        return $payload;
    }

    /** What an app needs forgotten between requests, as the queue loop does between jobs. */
    private function resetScope(): void
    {
        $this->app->forgetScopedInstances();
        Facade::clearResolvedInstances();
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
