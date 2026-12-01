<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Illuminate\Http\Request;

/**
 * A Lambda Function URL event (API Gateway payload format 2.0) as the request the app would have got from
 * public/index.php. The caller's X-Forwarded-* and Forwarded headers are dropped: a Function URL is public, so
 * the client address, scheme, port and host come from what Lambda saw (the event), never from what the caller claims.
 */
final class FunctionUrlEvent
{
    /** @param array<array-key, mixed> $event */
    public static function toRequest(array $event): Request
    {
        $context = self::array($event['requestContext'] ?? null);
        $http = self::array($context['http'] ?? null);
        $headers = [];
        foreach (self::array($event['headers'] ?? null) as $name => $value) {
            if (is_string($name) && is_scalar($value)) {
                $headers[strtolower($name)] = (string) $value;
            }
        }
        $method = strtoupper(self::string($http['method'] ?? null, 'GET'));
        $path = self::string($event['rawPath'] ?? null, self::string($http['path'] ?? null, '/'));
        $path = str_starts_with($path, '/') ? $path : "/$path";
        $query = self::string($event['rawQueryString'] ?? null, '');
        $host = $headers['host'] ?? self::string($context['domainName'] ?? null, 'localhost');
        $sourceIp = self::string($http['sourceIp'] ?? null, '127.0.0.1');

        $body = self::string($event['body'] ?? null, '');
        if (($event['isBase64Encoded'] ?? false) === true) {
            $decoded = base64_decode($body, true);
            $body = $decoded === false ? '' : $decoded;
        }

        $server = [
            'HTTPS' => 'on',
            'SERVER_PORT' => 443,
            'SERVER_NAME' => $host,
            'REMOTE_ADDR' => $sourceIp,
            'HTTP_HOST' => $host,
            'HTTP_X_FORWARDED_FOR' => $sourceIp,
            'HTTP_X_FORWARDED_PROTO' => 'https',
            'HTTP_X_FORWARDED_PORT' => '443',
            'HTTP_X_FORWARDED_HOST' => $host,
        ];
        foreach ($headers as $name => $value) {
            if ($name === 'host' || $name === 'forwarded' || str_starts_with($name, 'x-forwarded-') || $name === 'content-length' || preg_match('/^[a-z0-9-]+$/D', $name) !== 1) {
                continue;
            }
            $key = strtoupper(str_replace('-', '_', $name));
            $server[$name === 'content-type' ? 'CONTENT_TYPE' : "HTTP_$key"] = $value;
        }
        $server['CONTENT_LENGTH'] = (string) strlen($body);

        $cookies = [];
        $cookieLines = [];
        foreach (self::array($event['cookies'] ?? null) as $line) {
            if (! is_string($line)) {
                continue;
            }
            $cookieLines[] = $line;
            foreach (explode(';', $line) as $pair) {
                $parts = explode('=', $pair, 2);
                $name = urldecode(trim($parts[0]));
                if (count($parts) === 2 && $name !== '') {
                    $cookies[$name] = urldecode(trim($parts[1]));
                }
            }
        }
        if ($cookieLines !== []) {
            $server['HTTP_COOKIE'] = implode('; ', $cookieLines);
        }

        return Request::create("https://$host$path" . ($query === '' ? '' : "?$query"), $method, [], $cookies, [], $server, $body);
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
