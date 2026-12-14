<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Closure;
use Illuminate\Foundation\Application;
use Illuminate\Http\Request;
use Laravel\Octane\Contracts\Client;
use Laravel\Octane\OctaneResponse;
use Laravel\Octane\RequestContext;
use Throwable;

/**
 * The Octane client of LambdaHttpLoop: Octane's Worker hands it the answer of each request, which the loop sends to
 * Lambda at once, before the Worker runs the terminate callbacks (as fastcgi_finish_request() does under PHP-FPM).
 * The loop sets what to do with the answer before each request (expect()).
 *
 * @internal
 */
final class OctaneClient implements Client
{
    /** @var (Closure(OctaneResponse): void)|null */
    private ?Closure $onResponse = null;

    /** @var (Closure(Throwable): void)|null */
    private ?Closure $onError = null;

    /**
     * @param Closure(OctaneResponse): void $onResponse the app answered
     * @param Closure(Throwable): void $onError the app threw before answering (Octane reports it: WorkerErrorOccurred)
     */
    public function expect(Closure $onResponse, Closure $onError): void
    {
        $this->onResponse = $onResponse;
        $this->onError = $onError;
    }

    public function forget(): void
    {
        $this->onResponse = null;
        $this->onError = null;
    }

    /** @return array<array-key, mixed> */
    public function marshalRequest(RequestContext $context): array
    {
        // The loop builds the request itself (FunctionUrlEvent).
        return [];
    }

    public function respond(RequestContext $context, OctaneResponse $response): void
    {
        if ($this->onResponse !== null) {
            ($this->onResponse)($response);
        }
    }

    public function error(Throwable $e, Application $app, Request $request, RequestContext $context): void
    {
        if ($this->onError !== null) {
            ($this->onError)($e);
        }
    }
}
