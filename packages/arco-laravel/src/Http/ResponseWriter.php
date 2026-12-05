<?php declare(strict_types=1);

namespace Multiapi\Arco\Laravel\Http;

/** Sends the answer of an HTTP invocation (payload format 2.0) back to the Lambda Runtime API. */
interface ResponseWriter
{
    /** @param array{statusCode: int, headers: array<string, string>, cookies: list<string>, body: string, isBase64Encoded: bool} $answer */
    public function write(string $requestId, array $answer): void;
}
