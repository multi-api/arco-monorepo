<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

/**
 * How a LambdaHttpLoop serves: `http` (a Function URL, only the listed routes reach the app) or `event` (the whole
 * web of an environment behind API Gateway, optionally behind CloudFront).
 */
final readonly class LoopOptions
{
    public const HTTP = 'http';
    public const EVENT = 'event';

    /**
     * @param list<string> $routes http mode: the paths the app serves
     * @param string|null $originSecret event mode: the `x-arco-origin` value CloudFront adds; null when there is no CloudFront
     * @param int|null $requestsPerProcess responses after which the loop ends and Lambda starts a fresh process
     * @param string|null $publicDir event mode: the app's public directory, whose files are served before the app
     * @param int|null $timeout seconds PHP may spend on one request (max_execution_time)
     */
    public function __construct(
        public string $mode = self::HTTP,
        public array $routes = [],
        public ?string $originSecret = null,
        public ?int $requestsPerProcess = null,
        public ?string $publicDir = null,
        public ?int $timeout = null,
    ) {
    }

    /**
     * @param array<array-key, mixed> $env the function's environment
     * @throws \InvalidArgumentException http mode without a valid list of routes
     */
    public static function fromEnvironment(array $env, string $root): self
    {
        $mode = ($env['ARCO_WEB_MODE'] ?? null) === self::EVENT ? self::EVENT : self::HTTP;
        $routes = [];
        if ($mode === self::HTTP) {
            $decoded = json_decode(is_string($env['ARCO_HTTP_ROUTES'] ?? null) ? $env['ARCO_HTTP_ROUTES'] : '', true);
            if (! is_array($decoded) || $decoded === [] || array_filter($decoded, static fn (mixed $route): bool => ! is_string($route)) !== []) {
                throw new \InvalidArgumentException('ARCO_HTTP_ROUTES is not a JSON list of paths (deploy again with arco deploy).');
            }
            /** @var list<string> $routes */
            $routes = array_values($decoded);
        }
        $secret = $env['ARCO_ORIGIN_SECRET'] ?? null;

        return new self(
            $mode,
            $routes,
            is_string($secret) && $secret !== '' ? $secret : null,
            self::positive($env['ARCO_REQUESTS_PER_PROCESS'] ?? null),
            rtrim($root, '/') . '/app/public',
            self::positive($env['ARCO_TIMEOUT'] ?? null),
        );
    }

    private static function positive(mixed $value): ?int
    {
        if (! is_string($value) && ! is_int($value)) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        return is_int($number) && $number > 0 ? $number : null;
    }
}
