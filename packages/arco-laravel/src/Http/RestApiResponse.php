<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

use Symfony\Component\HttpFoundation\Response;

/**
 * A response as an API Gateway REST API answer (Lambda proxy integration, payload format 1.0): the body, gzip and
 * base64 rules of FunctionUrlResponse, with every header also in `multiValueHeaders` and each Set-Cookie as its own
 * entry there (1.0 has no `cookies` list). API Gateway takes a header found in both maps from `multiValueHeaders`.
 *
 * @phpstan-type RestAnswer array{statusCode: int, headers: array<string, string>, multiValueHeaders: array<string, list<string>>, body: string, isBase64Encoded: bool}
 */
final class RestApiResponse
{
    /** @return RestAnswer */
    public static function fromResponse(Response $response, ?string $acceptEncoding = null): array
    {
        return self::fromFunctionUrlAnswer(FunctionUrlResponse::fromResponse($response, $acceptEncoding));
    }

    /**
     * A payload 2.0 answer (FunctionUrlResponse's, or one the loop wrote itself) in 1.0 shape.
     *
     * @param array{statusCode: int, headers: array<string, string>, cookies?: list<string>, body: string, isBase64Encoded: bool} $answer
     * @return RestAnswer
     */
    public static function fromFunctionUrlAnswer(array $answer): array
    {
        $multi = [];
        foreach ($answer['headers'] as $name => $value) {
            $multi[$name] = [$value];
        }
        $cookies = $answer['cookies'] ?? [];
        if ($cookies !== []) {
            $multi['set-cookie'] = $cookies;
        }

        return [
            'statusCode' => $answer['statusCode'],
            'headers' => $answer['headers'],
            'multiValueHeaders' => $multi,
            'body' => $answer['body'],
            'isBase64Encoded' => $answer['isBase64Encoded'],
        ];
    }
}
