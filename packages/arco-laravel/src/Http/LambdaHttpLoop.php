<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Closure;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Contracts\Events\Dispatcher;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Events\RequestReceived;
use Laravel\Octane\Events\RequestTerminated;
use Laravel\Octane\Events\WorkerErrorOccurred;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\OctaneServiceProvider;
use Laravel\Octane\RequestContext;
use Laravel\Octane\Worker;
use Multiapi\Arco\ConsoleRuntime\Telemetry;
use Multiapi\Arco\Laravel\Database\DatabaseConnections;
use Multiapi\Arco\Laravel\Log\LogContext;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;
use Throwable;

/**
 * The loop of an HTTP function: Laravel boots once per execution environment (in web mode, as public/index.php
 * does, not through artisan) and every invocation, an API Gateway payload 2.0 event (a Lambda Function URL's has the
 * same shape), runs through Octane's Worker, as in a web function: each request gets a sandbox (a clone) of the
 * booted app, Octane's listeners reset what a request may leave behind and RequestReceived / RequestTerminated reach
 * the app's listeners. In http mode only the listed routes reach the app, except behind CloudFront (`$trustedProxy`:
 * a function only CloudFront reaches, `ARCO_HTTP_BEHIND_CLOUDFRONT=1`), where its behaviors decide what arrives. In
 * event mode every path does, after the loop answered warm-ups, checked the origin secret CloudFront adds and served
 * public files. Behind CloudFront the viewer's host and address come from the headers CloudFront sets, see
 * FunctionUrlEvent. Arco's http runtime starts it (runtime/http-loop.php).
 *
 * An API Gateway REST API event (payload format 1.0, what event web mode uses in regions without HTTP APIs, such as
 * sa-west-1) is served the same way and answered in 1.0 shape (RestApiEvent, RestApiResponse), early answers included.
 *
 * @phpstan-import-type RestAnswer from RestApiResponse
 */
final class LambdaHttpLoop
{
    /** Answered by the loop itself, never by the app: `arco deploy` calls it to prove the function boots. */
    public const CHECK_PATH = '/.arco-http-check';

    /** Where a request's sandbox finds the loop serving it (listen()). */
    private const BINDING = 'arco.http-loop';

    private readonly LoopOptions $options;

    private readonly ResponseWriter $writer;

    private readonly OctaneClient $client;

    private readonly Worker $worker;

    /** releaseDatabaseConnections() (ARCO_RELEASE_DB_CONNECTIONS=1): the connections close after each request. */
    private readonly bool $releasesConnections;

    /** @var array{requestId: string, traceId: string|null}|null the log context of the request in the Worker */
    private ?array $context = null;

    /** serve()'s invocation, which deliver() answers. */
    private ?string $invocationId = null;

    /** @var 'warm'|'request'|null what deliver() sent for serve()'s invocation */
    private ?string $answered = null;

    /** The Runtime API failed while deliver() sent the answer: serve() throws it once the request is done. */
    private ?Throwable $failure = null;

    /** The request's time limit is armed (event mode with a timeout) until disarm(). */
    private bool $armed = false;

    /** Above this many bytes of headers API Gateway may refuse the answer. */
    private const HEADERS_WARNING_BYTES = 9500;

    /**
     * @param Application $app booted (runtime/http-loop.php); with laravel/octane installed, which Arco's Laravel preset requires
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
        $this->releasesConnections = DatabaseConnections::releaseEnabled();
        if (! $app->providerIsLoaded(OctaneServiceProvider::class)) {
            // Package discovery registers it; an app that opted out of discovery still gets Octane's listeners.
            $app->register(OctaneServiceProvider::class);
        }
        if (! $app->bound('request')) {
            // The Worker keeps the request the app booted with, to put back between requests.
            $app->instance('request', Request::create('http://localhost/'));
        }
        $this->listen();
        $this->client = new OctaneClient();
        $this->worker = new Worker(new BootedApplicationFactory($app), $this->client);
        $this->worker->boot();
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
            // The answer goes out as soon as there is one; terminate callbacks and defer() run after it, inside
            // Octane's Worker, before the next invocation is asked for, as fastcgi_finish_request() does under PHP-FPM.
            $this->invocationId = $requestId;
            $this->answered = null;
            $this->failure = null;
            try {
                try {
                    $event = json_decode($invocation['body'], true, flags: JSON_THROW_ON_ERROR);
                    if (! is_array($event)) {
                        throw new \InvalidArgumentException('The event is not a JSON object.');
                    }
                    $this->answer($event, $requestId, $traceId, $this->deliver(...));
                } catch (Throwable $e) {
                    $this->report($e);
                    if ($this->answered === null) {
                        // Not a Function URL event: nothing an HTTP client sent.
                        $this->api->invocationError($requestId, $e::class, $e->getMessage());
                        $this->count();
                        continue;
                    }
                }
                if ($this->failure !== null) {
                    throw $this->failure;
                }
                if ($this->answered === 'request' && $this->options->requestsPerProcess !== null && ++$served >= $this->options->requestsPerProcess) {
                    return $served;
                }
            } finally {
                $this->disarm();
                $this->invocationId = null;
            }
        }
    }

    /**
     * Sends the answer of serve()'s invocation. A Runtime API failure is kept for serve() to throw once the request
     * is done, rather than thrown into Octane's Worker, which would take it for the app's and try to answer again.
     *
     * @param array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|RestAnswer|array{arco: string} $response
     */
    private function deliver(array $response): void
    {
        $requestId = $this->invocationId;
        if ($requestId === null) {
            return;
        }
        try {
            if (isset($response['arco'])) {
                // A warm-up: answered, not a request.
                $this->answered = 'warm';
                $this->api->respond($requestId, json_encode($response, JSON_THROW_ON_ERROR));
                return;
            }
            $this->answered = 'request';
            $this->warnAboutHeaders($response, $requestId);
            $this->writer->write($requestId, isset($response['multiValueHeaders']) ? $response : $response + ['cookies' => []]);
            $this->count();
        } catch (Throwable $e) {
            $this->failure = $e;
        }
    }

    /**
     * Answers one event and finishes the request (terminate callbacks included) before returning. serve() sends the
     * answer in between.
     *
     * @param array<array-key, mixed> $event
     * @return array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|RestAnswer|array{arco: string}
     *         a warm-up (event mode) answers `{"arco": "warm"}`; a REST API (1.0) event gets a 1.0 answer
     */
    public function handle(array $event, string $requestId, ?string $traceId): array
    {
        $answer = null;
        try {
            $this->answer($event, $requestId, $traceId, static function (array $response) use (&$answer): void {
                $answer = $response;
            });
        } finally {
            $this->disarm();
        }
        if ($answer === null) {
            throw new \LogicException('The request ended without an answer.');
        }
        return $answer;
    }

    /**
     * Hands the event's answer to $deliver, then finishes the request.
     *
     * @param array<array-key, mixed> $event
     * @param Closure(array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|RestAnswer|array{arco: string}): void $deliver
     */
    private function answer(array $event, string $requestId, ?string $traceId, Closure $deliver): void
    {
        if ($this->options->mode === LoopOptions::EVENT) {
            if (($event['arco'] ?? null) === 'warm') {
                $deliver(['arco' => 'warm']);
                return;
            }
            if ($this->options->timeout !== null) {
                // Per request, work after the answer included: a CLI limit would otherwise count the whole process.
                // disarm() runs on every way out: under FrankenPHP (ZTS) the limit runs on the wall clock, so left
                // armed the wait for the next invocation (or a frozen sandbox) used it up and the next request died
                // at once with "Maximum execution time".
                set_time_limit($this->options->timeout);
                $this->armed = true;
            }
        }

        $this->handleRequest($event, $requestId, $traceId, $deliver);
    }

    /** Disarms the request's time limit once the request is done. */
    private function disarm(): void
    {
        if ($this->armed) {
            set_time_limit(0);
            $this->armed = false;
        }
    }

    /**
     * @param array<array-key, mixed> $event
     * @param Closure(array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|RestAnswer): void $deliver
     */
    private function handleRequest(array $event, string $requestId, ?string $traceId, Closure $deliver): void
    {
        LogContext::replace($this->app, ['requestId' => $requestId, 'traceId' => $traceId]);
        // A REST API event (1.0) is read as the 2.0 event of the same request and every answer goes back in 1.0 shape.
        $rest = RestApiEvent::matches($event);
        $source = $rest ? RestApiEvent::toFunctionUrlEvent($event) : $event;
        $path = rawurldecode(FunctionUrlEvent::path($source));
        // Event mode trusts the viewer headers only on proof (the origin secret), whatever the constructor was told.
        $trusted = $this->options->mode === LoopOptions::EVENT ? false : $this->trustedProxy;
        if ($this->options->mode === LoopOptions::EVENT) {
            $secret = $this->options->originSecret;
            if ($secret !== null) {
                if (! hash_equals($secret, self::header($source, 'x-arco-origin'))) {
                    self::reply($deliver, $rest, ['statusCode' => 403, 'headers' => ['x-arco-web' => 'origin-denied'], 'body' => '', 'isBase64Encoded' => false]);
                    return;
                }
                $trusted = true;
            }
            if (RouteMatcher::matches([self::CHECK_PATH], $path)) {
                self::reply($deliver, $rest, self::notServed());
                return;
            }
            $static = $this->staticFile($source, $path);
            if ($static !== null) {
                self::reply($deliver, $rest, $static);
                return;
            }
        } elseif (RouteMatcher::matches([self::CHECK_PATH], $path) || (! $this->trustedProxy && ! RouteMatcher::matches($this->options->routes, $path))) {
            // Behind CloudFront its behaviors are the route gate: whatever arrives through the domain goes to the app.
            self::reply($deliver, $rest, self::notServed());
            return;
        }

        try {
            $request = $rest ? RestApiEvent::toRequest($event, $trusted) : FunctionUrlEvent::toRequest($event, $trusted);
        } catch (Throwable $e) {
            $this->report($e);
            self::reply($deliver, $rest, self::serverError());
            return;
        }
        $acceptEncoding = $this->options->mode === LoopOptions::EVENT ? self::header($source, 'accept-encoding') : null;
        $this->client->expect(
            static function (OctaneResponse $response) use ($deliver, $rest, $acceptEncoding): void {
                if (is_string($response->outputBuffer) && $response->outputBuffer !== '') {
                    // What the app echoed outside the response goes where it went before Octane: the function's log.
                    fwrite(\STDOUT, $response->outputBuffer);
                }
                self::reply($deliver, $rest, FunctionUrlResponse::fromResponse($response->response, $acceptEncoding));
            },
            // The client gets HTTP, not a Lambda error page; Octane reports the exception (WorkerErrorOccurred).
            static function () use ($deliver, $rest): void {
                self::reply($deliver, $rest, self::serverError());
            },
        );
        $this->context = ['requestId' => $requestId, 'traceId' => $traceId];
        $level = ob_get_level();
        try {
            // Octane's Worker: a sandbox (clone) of the booted app, RequestReceived (Octane's listeners reset the
            // state a request may have left), the HTTP kernel, the answer (OctaneClient), then terminate callbacks
            // and RequestTerminated.
            $this->worker->handle($request, new RequestContext());
        } finally {
            // Octane leaves its output buffer open when the kernel throws.
            while (ob_get_level() > $level) {
                ob_end_clean();
            }
            $this->client->forget();
            $this->context = null;
            FunctionUrlEvent::cleanUp($request);
        }
    }

    /**
     * Hands $deliver a 2.0 answer, in 1.0 shape for a REST API event.
     *
     * @param Closure(array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool}|RestAnswer): void $deliver
     * @param array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool} $answer
     */
    private static function reply(Closure $deliver, bool $rest, array $answer): void
    {
        $deliver($rest ? RestApiResponse::fromFunctionUrlAnswer($answer) : $answer);
    }

    /** @return array{statusCode: int, headers: array<string, string>, body: string, isBase64Encoded: bool} */
    private static function serverError(): array
    {
        return ['statusCode' => 500, 'headers' => ['content-type' => 'text/plain; charset=UTF-8'], 'body' => 'Server Error', 'isBase64Encoded' => false];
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
     * Octane's listeners reset the app's state on RequestReceived; these run after them. RequestReceived: the request's
     * ids go to the log context (Octane's FlushLogContext just emptied it). RequestTerminated, or WorkerErrorOccurred
     * when the request threw: what Octane leaves alone is put back (operationEnded()).
     */
    private function listen(): void
    {
        $registered = $this->app->bound(self::BINDING);
        // The sandbox of each request is a clone of the app: it finds the loop serving it here.
        $this->app->instance(self::BINDING, $this);
        $events = $this->app->make('events');
        if ($registered || ! $events instanceof Dispatcher) {
            return;
        }
        $events->listen(RequestReceived::class, static function (RequestReceived $event): void {
            self::of($event->sandbox)?->requestReceived($event->sandbox);
        });
        $events->listen(RequestTerminated::class, static function (RequestTerminated $event): void {
            self::of($event->sandbox)?->operationEnded($event->sandbox);
        });
        $events->listen(WorkerErrorOccurred::class, static function (WorkerErrorOccurred $event): void {
            self::of($event->sandbox)?->operationEnded($event->sandbox);
        });
    }

    private static function of(Application $sandbox): ?self
    {
        $loop = $sandbox->bound(self::BINDING) ? $sandbox->make(self::BINDING) : null;
        return $loop instanceof self ? $loop : null;
    }

    private function requestReceived(Application $sandbox): void
    {
        if ($this->context !== null) {
            LogContext::replace($sandbox, $this->context);
        }
    }

    /**
     * After every request: any database transaction it left open is rolled back (to level 0, on every connection
     * resolved so far), so the next request never runs inside it; with releaseDatabaseConnections() the connections
     * close. Octane does neither.
     */
    private function operationEnded(Application $sandbox): void
    {
        $this->rollBackTransactions($sandbox);
        if ($this->releasesConnections) {
            try {
                // releaseDatabaseConnections(): an idle database (Aurora Serverless v2 at 0 ACU) can pause while this
                // function stays warm.
                DatabaseConnections::release($sandbox);
            } catch (Throwable $e) {
                $this->report($e);
            }
        }
    }

    /** A request that threw or returned inside DB::beginTransaction() would leave the next one in its transaction. */
    private function rollBackTransactions(Application $sandbox): void
    {
        if (! $sandbox->resolved('db')) {
            return;
        }
        try {
            $manager = $sandbox->make('db');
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
