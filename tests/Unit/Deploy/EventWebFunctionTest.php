<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\EventWebFunction;
use PHPUnit\Framework\TestCase;

final class EventWebFunctionTest extends TestCase
{
    private AwsMocks $aws;

    protected function setUp(): void
    {
        $this->aws = new AwsMocks();
    }

    public function test_environment_variables(): void
    {
        $config = $this->config(requestsPerProcess: 200, timeout: 25);

        self::assertSame(
            ['APP_ENV' => 'x', 'ARCO_WEB_MODE' => 'event', 'ARCO_TIMEOUT' => '25', 'ARCO_ORIGIN_SECRET' => 's3cret', 'ARCO_REQUESTS_PER_PROCESS' => '200'],
            EventWebFunction::environment($config, ['APP_ENV' => 'x'], 's3cret'),
        );
        self::assertSame(
            ['ARCO_WEB_MODE' => 'event', 'ARCO_TIMEOUT' => '28'],
            EventWebFunction::environment($this->config(), [], null),
        );
    }

    public function test_user_variables_never_override_the_ones_arco_sets(): void
    {
        $environment = EventWebFunction::environment($this->config(timeout: 25), ['ARCO_WEB_MODE' => 'function', 'ARCO_ORIGIN_SECRET' => 'mine', 'ARCO_TIMEOUT' => '1', 'APP_ENV' => 'x'], 's3cret');

        self::assertSame('event', $environment['ARCO_WEB_MODE']);
        self::assertSame('s3cret', $environment['ARCO_ORIGIN_SECRET']);
        self::assertSame('25', $environment['ARCO_TIMEOUT']);
        self::assertSame('x', $environment['APP_ENV']);
    }

    public function test_origin_secret_kept_across_deploys(): void
    {
        $this->aws->handler->append(new Result(['Environment' => ['Variables' => ['ARCO_ORIGIN_SECRET' => 'kept', 'A' => '1']]]));

        self::assertSame('kept', $this->web()->originSecret($this->config(domain: true)));
        self::assertSame(['GetFunctionConfiguration'], $this->aws->calls);
        self::assertSame('shop-production-web', $this->aws->params[0]['FunctionName']);
    }

    public function test_no_secret_without_domain(): void
    {
        self::assertNull($this->web()->originSecret($this->config()));
        self::assertSame([], $this->aws->calls);
    }

    public function test_new_secret_is_64_hex(): void
    {
        $this->aws->handler->append(
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404),
            new Result(['Environment' => ['Variables' => ['A' => '1']]]),
        );

        $first = $this->web()->originSecret($this->config(domain: true));
        $second = $this->web()->originSecret($this->config(domain: true));

        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $first);
        self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', (string) $second, 'a function without a secret gets one');
        self::assertNotSame($first, $second);
    }

    public function test_request_settings_use_web_memory_and_timeout(): void
    {
        $config = $this->config(memory: 2048, timeout: 20);

        $deploy = $this->web()->request($config, 'bucket', 'key.zip', 'v1', 'arn:role', ['A' => '1', 'EMPTY' => ''], 's3cret', ['arco:app' => 'shop']);

        self::assertSame('shop-production-web', $deploy->name);
        self::assertSame('arco.web', $deploy->handler);
        self::assertSame(['S3Bucket' => 'bucket', 'S3Key' => 'key.zip', 'S3ObjectVersion' => 'v1'], $deploy->code);
        self::assertSame(2048, $deploy->settings['MemorySize']);
        self::assertSame(20, $deploy->settings['Timeout']);
        self::assertSame('arn:role', $deploy->settings['Role']);
        self::assertStringStartsWith('Arco web function (Arco ', (string) $deploy->settings['Description']);
        self::assertSame('event', $deploy->settings['Environment']['Variables']['ARCO_WEB_MODE']);
        self::assertSame('s3cret', $deploy->settings['Environment']['Variables']['ARCO_ORIGIN_SECRET']);
        self::assertArrayNotHasKey('EMPTY', $deploy->settings['Environment']['Variables']);
        self::assertSame(['arco:app' => 'shop'], $deploy->tags);
        self::assertArrayNotHasKey('Layers', $deploy->settings);
    }

    public function test_the_event_web_function_gets_the_layers(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->web('event')->layers(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'])->environment('production')->toArray(), 'production');

        $deploy = $this->web()->request($config, 'bucket', 'key.zip', null, 'arn:role', [], null, []);

        self::assertSame(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'], $deploy->settings['Layers']);
    }

    public function test_remove_deletes_the_function_and_tolerates_a_missing_one(): void
    {
        $this->aws->handler->append(AwsMocks::error(LambdaException::class, 'DeleteFunction', 'ResourceNotFoundException', 404));

        $this->web()->remove($this->config());

        self::assertSame(['DeleteFunction'], $this->aws->calls);
        self::assertSame('shop-production-web', $this->aws->params[0]['FunctionName']);
    }

    private function web(): EventWebFunction
    {
        return new EventWebFunction($this->aws->clients('us-east-1', ['retries' => 0])->lambda(), AwsMocks::noSleep());
    }

    private function config(?int $memory = null, ?int $timeout = null, ?int $requestsPerProcess = null, bool $domain = false): AppConfig
    {
        $app = App::make('shop')->region('us-east-1')->web('event', memory: $memory, requestsPerProcess: $requestsPerProcess);
        if ($timeout !== null) {
            $app = $app->timeout($timeout);
        }
        if ($domain) {
            $app = $app->domain('shop.example.com');
        }
        return ConfigResolver::resolve($app->environment('production')->toArray(), 'production');
    }
}
