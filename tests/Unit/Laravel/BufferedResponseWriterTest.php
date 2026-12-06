<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Laravel;

use Multiapi\Arco\Laravel\Http\BufferedResponseWriter;
use PHPUnit\Framework\TestCase;

final class BufferedResponseWriterTest extends TestCase
{
    /** @return array{statusCode: int, headers: array<string, string>, cookies: list<string>, body: string, isBase64Encoded: bool} */
    private static function answer(string $body): array
    {
        return ['statusCode' => 200, 'headers' => ['content-type' => 'text/plain'], 'cookies' => [], 'body' => $body, 'isBase64Encoded' => false];
    }

    public function test_sends_the_answer_as_json(): void
    {
        $sent = [];
        $writer = new BufferedResponseWriter(static function (string $id, string $json) use (&$sent): void {
            $sent[] = [$id, $json];
        });
        $writer->write('r1', self::answer('hi'));

        self::assertCount(1, $sent);
        self::assertSame('r1', $sent[0][0]);
        self::assertSame(self::answer('hi'), json_decode($sent[0][1], true));
    }

    public function test_non_ascii_text_is_not_escaped(): void
    {
        $sent = [];
        $writer = new BufferedResponseWriter(static function (string $id, string $json) use (&$sent): void {
            $sent[] = $json;
        });
        $writer->write('r1', self::answer('café 日本'));

        self::assertStringContainsString('café 日本', $sent[0]);
        self::assertSame('café 日本', json_decode($sent[0], true)['body']);
    }

    public function test_too_large_answer_becomes_500(): void
    {
        $sent = [];
        $logs = [];
        $writer = new BufferedResponseWriter(
            static function (string $id, string $json) use (&$sent): void {
                $sent[] = $json;
            },
            100,
            static function (string $line) use (&$logs): void {
                $logs[] = $line;
            },
        );
        $writer->write('r2', self::answer(str_repeat('x', 200)));

        self::assertCount(1, $sent);
        $answer = json_decode($sent[0], true);
        self::assertIsArray($answer);
        self::assertSame(500, $answer['statusCode']);
        self::assertSame('response-too-large', $answer['headers']['x-arco-error']);
        self::assertSame('text/plain', $answer['headers']['content-type']);
        self::assertSame('Response too large', $answer['body']);
        self::assertFalse($answer['isBase64Encoded']);
        self::assertSame([], $answer['cookies']);

        self::assertCount(1, $logs);
        $log = json_decode($logs[0], true);
        self::assertIsArray($log);
        self::assertSame('error', $log['arco']);
        self::assertSame('response_too_large', $log['type']);
        self::assertGreaterThan(200, $log['bytes']);
        self::assertSame('r2', $log['requestId']);
    }

    public function test_header_bytes(): void
    {
        $answer = self::answer('ignored body');
        $answer['headers'] = ['a' => 'bb', 'ccc' => 'd'];
        $answer['cookies'] = ['k=v'];

        self::assertSame(1 + 2 + 3 + 1 + 3, BufferedResponseWriter::headerBytes($answer));
    }
}
