<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Closure;
use Multiapi\Arco\Laravel\Queue\RuntimeApiClient;

/**
 * Sends the whole answer as one JSON document. Lambda refuses a response above 6 MB, which the caller would see as
 * an opaque 502, so an answer that would not fit becomes a clear 500 and a log line.
 */
final class BufferedResponseWriter implements ResponseWriter
{
    /** @var Closure(string, string): void */
    private readonly Closure $send;

    /** @var Closure(string): void */
    private readonly Closure $log;

    /**
     * @param Closure(string, string): void $send takes the request id and the JSON document
     * @param Closure(string): void|null $log takes one log line; stdout by default
     */
    public function __construct(Closure $send, private readonly int $limit = 6_291_456, ?Closure $log = null)
    {
        $this->send = $send;
        $this->log = $log ?? static function (string $line): void {
            fwrite(\STDOUT, $line . "\n");
        };
    }

    public static function forApi(RuntimeApiClient $api, int $limit = 6_291_456): self
    {
        return new self($api->respond(...), $limit);
    }

    public function write(string $requestId, array $answer): void
    {
        $json = json_encode($answer, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
        $bytes = strlen($json);
        if ($bytes > $this->limit) {
            ($this->log)(json_encode(['arco' => 'error', 'type' => 'response_too_large', 'bytes' => $bytes, 'requestId' => $requestId], JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES));
            $json = json_encode([
                'statusCode' => 500,
                'headers' => ['content-type' => 'text/plain', 'x-arco-error' => 'response-too-large'],
                'body' => 'Response too large',
                'isBase64Encoded' => false,
                'cookies' => [],
            ], JSON_THROW_ON_ERROR);
        }
        ($this->send)($requestId, $json);
    }

    /**
     * The bytes of the names and values of the headers and cookies (API Gateway refuses a response whose headers
     * are too large).
     *
     * @param array<array-key, mixed> $answer
     */
    public static function headerBytes(array $answer): int
    {
        $bytes = 0;
        $headers = $answer['headers'] ?? [];
        foreach (is_array($headers) ? $headers : [] as $name => $value) {
            $bytes += strlen((string) $name) + (is_scalar($value) ? strlen((string) $value) : 0);
        }
        $cookies = $answer['cookies'] ?? [];
        foreach (is_array($cookies) ? $cookies : [] as $cookie) {
            $bytes += is_scalar($cookie) ? strlen((string) $cookie) : 0;
        }
        return $bytes;
    }
}
