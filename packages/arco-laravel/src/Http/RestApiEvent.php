<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Http\Request;

/**
 * An API Gateway REST API event (Lambda proxy integration, payload format 1.0) as the request the app would have got
 * from public/index.php. Event web mode fronts the function with a REST API in regions without HTTP APIs
 * (sa-west-1). The event is rewritten as the 2.0 event of the same request and built by FunctionUrlEvent, so the
 * same rules apply: the caller's X-Forwarded-* and Forwarded headers are dropped, `CloudFront-*` too unless the proxy
 * is trusted, the host is `requestContext.domainName` (or a trusted `X-Forwarded-Host`) and the client address is
 * `requestContext.identity.sourceIp` (or a trusted `CloudFront-Viewer-Address`).
 *
 * On the execute-api URL the stage is part of the public path (`https://<id>.execute-api.<region>.amazonaws.com/live/foo`)
 * while the event's `path` is `/foo`: the request then has `/<stage>` as its base URL, so the app routes `/foo` and
 * builds links (url(), redirects, assets) under `/<stage>`. Not when the host came from a trusted `X-Forwarded-Host`
 * (CloudFront in front: the viewer URL has no stage) or the stage is empty or `$default`.
 */
final class RestApiEvent
{
    /**
     * Whether the event is payload format 1.0: `version` "1.0", or no `version` and an `httpMethod`.
     *
     * @param array<array-key, mixed> $event
     */
    public static function matches(array $event): bool
    {
        $version = $event['version'] ?? null;
        return $version === '1.0' || (! array_key_exists('version', $event) && is_string($event['httpMethod'] ?? null));
    }

    /** @param array<array-key, mixed> $event */
    public static function toRequest(array $event, bool $trustedProxy = false): Request
    {
        $normalized = self::toFunctionUrlEvent($event);
        $request = FunctionUrlEvent::toRequest($normalized, $trustedProxy);
        $context = self::array($event['requestContext'] ?? null);
        $request->attributes->set('arco.request_context', $context);

        $stage = self::stage($event, $request->server->get('HTTP_HOST'));
        if ($stage !== null) {
            $path = self::string($normalized['rawPath'] ?? null, '/');
            $query = self::string($normalized['rawQueryString'] ?? null, '');
            $script = "/$stage/index.php";
            $request->server->add([
                'SCRIPT_NAME' => $script,
                'SCRIPT_FILENAME' => $script,
                'PHP_SELF' => $script,
                'REQUEST_URI' => "/$stage$path" . ($query === '' ? '' : "?$query"),
            ]);
        }

        return $request;
    }

    /**
     * The stage to use as base path, or null: only for a request on the execute-api URL itself.
     *
     * @param array<array-key, mixed> $event
     */
    private static function stage(array $event, mixed $host): ?string
    {
        $context = self::array($event['requestContext'] ?? null);
        $stage = self::string($context['stage'] ?? null, '');
        if ($stage === '' || $stage === '$default' || preg_match('/^[A-Za-z0-9_\-]+$/D', $stage) !== 1) {
            return null;
        }
        // A trusted X-Forwarded-Host (CloudFront in front) replaced the domain API Gateway received the request on.
        $domain = self::string($context['domainName'] ?? null, '');
        if ($domain !== '' && $host !== $domain) {
            return null;
        }
        // requestContext.path is the path the client called: it starts with the stage on the execute-api URL, not on
        // a custom domain (base path mapping).
        $calledPath = $context['path'] ?? null;
        if (is_string($calledPath) && $calledPath !== "/$stage" && ! str_starts_with($calledPath, "/$stage/")) {
            return null;
        }
        return $stage;
    }

    /**
     * The request path (undecoded, with a leading slash, without the stage), the one the route gate uses.
     *
     * @param array<array-key, mixed> $event
     */
    public static function path(array $event): string
    {
        $path = self::string($event['path'] ?? null, '/');
        $path = str_starts_with($path, '/') ? $path : "/$path";
        // API Gateway may hand the path decoded: encode what cannot stand in a URI, keep what is already encoded.
        return (string) preg_replace_callback(
            "/[^A-Za-z0-9\\-._~!$&'()*+,;=:@\\/%]/",
            static fn (array $match): string => rawurlencode($match[0]),
            $path,
        );
    }

    /**
     * The same request as a payload 2.0 event: method, path, a raw query string, the headers (repeated values
     * joined), the cookies, the body and a requestContext with `http` (method, path, sourceIp) and `domainName`.
     *
     * @param array<array-key, mixed> $event
     * @return array<string, mixed>
     */
    public static function toFunctionUrlEvent(array $event): array
    {
        $context = self::array($event['requestContext'] ?? null);
        $identity = self::array($context['identity'] ?? null);
        $method = strtoupper(self::string($event['httpMethod'] ?? null, self::string($context['httpMethod'] ?? null, 'GET')));
        $path = self::path($event);

        $headers = self::headers($event);
        $cookies = [];
        if (isset($headers['cookie'])) {
            $cookies[] = $headers['cookie'];
            unset($headers['cookie']);
        }

        return [
            'version' => '2.0',
            'rawPath' => $path,
            'rawQueryString' => self::query($event),
            'headers' => $headers,
            'cookies' => $cookies,
            'body' => $event['body'] ?? null,
            'isBase64Encoded' => ($event['isBase64Encoded'] ?? false) === true,
            'requestContext' => $context + [
                'http' => [
                    'method' => $method,
                    'path' => $path,
                    'sourceIp' => self::string($identity['sourceIp'] ?? null, '127.0.0.1'),
                ],
            ],
        ];
    }

    /**
     * A header of the event by its lowercase name ('' when absent), repeated values joined as toFunctionUrlEvent() does.
     *
     * @param array<array-key, mixed> $event
     */
    public static function header(array $event, string $name): string
    {
        return self::headers($event)[$name] ?? '';
    }

    /**
     * The headers by lowercase name: multiValueHeaders (repeated values joined with ", ", cookies with "; ") or headers.
     *
     * @param array<array-key, mixed> $event
     * @return array<string, string>
     */
    private static function headers(array $event): array
    {
        /** @var array<string, list<string>> $values */
        $values = [];
        $multi = self::array($event['multiValueHeaders'] ?? null);
        if ($multi !== []) {
            foreach ($multi as $name => $list) {
                if (! is_string($name)) {
                    continue;
                }
                foreach (is_array($list) ? $list : [$list] as $value) {
                    if (is_scalar($value)) {
                        $values[strtolower($name)][] = (string) $value;
                    }
                }
            }
        } else {
            foreach (self::array($event['headers'] ?? null) as $name => $value) {
                if (is_string($name) && is_scalar($value)) {
                    $values[strtolower($name)][] = (string) $value;
                }
            }
        }
        $headers = [];
        foreach ($values as $name => $list) {
            $headers[$name] = implode($name === 'cookie' ? '; ' : ', ', $list);
        }
        return $headers;
    }

    /**
     * The query as a raw query string, so PHP parses it as it parses 2.0's rawQueryString (`a[]=1&a[]=2` included):
     * multiValueQueryStringParameters (repeated keys), else queryStringParameters.
     *
     * @param array<array-key, mixed> $event
     */
    private static function query(array $event): string
    {
        $pairs = [];
        $multi = self::array($event['multiValueQueryStringParameters'] ?? null);
        $source = $multi !== [] ? $multi : self::array($event['queryStringParameters'] ?? null);
        foreach ($source as $name => $list) {
            foreach (is_array($list) ? $list : [$list] as $value) {
                if (is_scalar($value)) {
                    $pairs[] = rawurlencode((string) $name) . '=' . rawurlencode((string) $value);
                }
            }
        }
        return implode('&', $pairs);
    }

    /** @return array<array-key, mixed> */
    private static function array(mixed $value): array
    {
        return is_array($value) ? $value : [];
    }

    private static function string(mixed $value, string $default): string
    {
        return is_string($value) && $value !== '' ? $value : $default;
    }
}
