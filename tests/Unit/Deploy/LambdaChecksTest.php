<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Deploy\LambdaChecks;
use PHPUnit\Framework\TestCase;

final class LambdaChecksTest extends TestCase
{
    private const FUNCTION = 'shop-production-web';

    private AwsMocks $aws;
    private object $sleeper;

    protected function setUp(): void
    {
        $this->aws = new AwsMocks();
        $this->sleeper = AwsMocks::noSleep();
    }

    public function test_precheck_passes_on_the_runtimes_not_served_answer(): void
    {
        $this->aws->handler->append(self::invoked(404, ['x-arco-http' => 'not-served']));

        self::assertNull($this->checks()->precheck(self::FUNCTION, '8'));

        self::assertSame(['Invoke'], $this->aws->calls);
        $params = $this->params(0);
        self::assertSame(self::FUNCTION, $params['FunctionName']);
        self::assertSame('8', $params['Qualifier']);
        self::assertSame('RequestResponse', $params['InvocationType']);
        $event = json_decode((string) $params['Payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('/.arco-http-check', $event['rawPath']);
        self::assertSame('GET', $event['requestContext']['http']['method']);
    }

    public function test_precheck_sends_headers(): void
    {
        $this->aws->handler->append(self::invoked(404, ['x-arco-http' => 'not-served']));

        self::assertNull($this->checks()->precheck(self::FUNCTION, '8', ['x-arco-origin' => 'secret']));

        $event = json_decode((string) $this->params(0)['Payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('secret', $event['headers']['x-arco-origin']);
        self::assertArrayHasKey('host', $event['headers']);
    }

    public function test_precheck_fails_on_another_status(): void
    {
        $this->aws->handler->append(self::invoked(404, []), self::invoked(500, ['x-arco-http' => 'not-served']));

        self::assertSame('HTTP 404', $this->checks()->precheck(self::FUNCTION, '8'));
        self::assertSame('HTTP 500', $this->checks()->precheck(self::FUNCTION, '8'));
    }

    public function test_precheck_reports_a_function_error(): void
    {
        $this->aws->handler->append(new Result(['StatusCode' => 200, 'FunctionError' => 'Unhandled', 'Payload' => '{"errorMessage":"boot failed"}']));

        self::assertSame('Unhandled: boot failed', $this->checks()->precheck(self::FUNCTION, '8'));
    }

    public function test_precheck_retries_a_version_that_is_not_ready(): void
    {
        $this->aws->handler->append(
            AwsMocks::error(LambdaException::class, 'Invoke', 'ResourceNotReadyException', 502, 'still pending'),
            AwsMocks::error(LambdaException::class, 'Invoke', 'TooManyRequestsException', 429, 'slow down'),
            self::invoked(404, ['x-arco-http' => 'not-served']),
        );

        self::assertNull($this->checks()->precheck(self::FUNCTION, '8'));

        self::assertSame(['Invoke', 'Invoke', 'Invoke'], $this->aws->calls);
        self::assertSame(6, $this->sleeper->slept);
    }

    public function test_precheck_does_not_retry_other_errors(): void
    {
        $this->aws->handler->append(AwsMocks::error(LambdaException::class, 'Invoke', 'AccessDeniedException', 403, 'not allowed'));

        $this->expectException(LambdaException::class);
        $this->checks()->precheck(self::FUNCTION, '8');
    }

    public function test_concurrency_puts_the_reserved_limit(): void
    {
        $this->aws->handler->append(new Result());

        $this->checks()->concurrency(self::FUNCTION, 10);

        self::assertSame(['PutFunctionConcurrency'], $this->aws->calls);
        self::assertSame(['FunctionName' => self::FUNCTION, 'ReservedConcurrentExecutions' => 10], $this->params(0));
    }

    public function test_concurrency_lifts_a_limit_that_is_no_longer_wanted(): void
    {
        $this->aws->handler->append(new Result(['ReservedConcurrentExecutions' => 10]), new Result());

        $this->checks()->concurrency(self::FUNCTION, null);

        self::assertSame(['GetFunctionConcurrency', 'DeleteFunctionConcurrency'], $this->aws->calls);
    }

    public function test_concurrency_writes_nothing_when_none_is_set(): void
    {
        $this->aws->handler->append(new Result());

        $this->checks()->concurrency(self::FUNCTION, null);

        self::assertSame(['GetFunctionConcurrency'], $this->aws->calls);
    }

    private function checks(): LambdaChecks
    {
        return new LambdaChecks($this->aws->clients('us-east-1', ['retries' => 0])->lambda(), $this->sleeper);
    }

    /** @param array<string, string> $headers */
    private static function invoked(int $status, array $headers): Result
    {
        return new Result(['StatusCode' => 200, 'Payload' => json_encode(['statusCode' => $status, 'headers' => $headers, 'body' => ''], JSON_THROW_ON_ERROR)]);
    }

    /** @return array<string, mixed> */
    private function params(int $index): array
    {
        return array_filter($this->aws->params[$index], fn (string|int $key) => ! str_starts_with((string) $key, '@'), ARRAY_FILTER_USE_KEY);
    }
}
