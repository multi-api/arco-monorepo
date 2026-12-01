<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler as HttpMock;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Response;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\Environment;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Deploy\HttpFunctions;
use PHPUnit\Framework\TestCase;

final class HttpFunctionsTest extends TestCase
{
    private const URL = 'https://abc.lambda-url.us-east-1.on.aws/';
    private const FUNCTION = 'shop-production-http-reports';

    private AwsMocks $aws;
    private HttpMock $http;
    private object $sleeper;
    /** @var list<array{string, array<string, string|int>}> */
    private array $steps = [];

    protected function setUp(): void
    {
        $this->aws = new AwsMocks();
        $this->http = new HttpMock([]);
        $this->sleeper = AwsMocks::noSleep();
    }

    public function test_the_environment_carries_the_name_and_routes(): void
    {
        self::assertSame(
            ['APP_ENV' => 'x', 'ARCO_HTTP_FUNCTION' => 'reports', 'ARCO_HTTP_ROUTES' => '["/api/v1/websockets/usage"]'],
            HttpFunctions::environment(new HttpConfig('reports', ['/api/v1/websockets/usage']), ['APP_ENV' => 'x']),
        );
    }

    public function test_settings_come_from_the_entry(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->kmsKey('arn:kms')->environment('production')->toArray(), 'production');
        $settings = HttpFunctions::settings($config, new HttpConfig('reports', ['/a'], timeout: 45, memory: 512), 'arn:role', ['A' => '1', 'EMPTY' => '']);

        self::assertSame(45, $settings['Timeout']);
        self::assertSame(512, $settings['MemorySize']);
        self::assertSame(['Size' => 1024], $settings['EphemeralStorage']);
        self::assertSame(['Variables' => ['A' => '1']], $settings['Environment']);
        self::assertSame('arn:kms', $settings['KMSKeyArn']);
        self::assertSame('arn:role', $settings['Role']);
    }

    public function test_activate_creates_the_url_on_the_live_alias_and_both_statements(): void
    {
        $this->aws->handler->append(
            new Result(), // UpdateAlias
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(), new Result(), // AddPermission x2
            new Result(), // GetFunctionConcurrency
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $url = $this->activate(new HttpConfig('reports', ['/a']), '8', null);

        self::assertSame(self::URL, $url);
        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame(['FunctionName' => self::FUNCTION, 'Qualifier' => 'live', 'AuthType' => 'NONE'], $this->params(2));
        $base = ['FunctionName' => self::FUNCTION, 'Qualifier' => 'live', 'Principal' => '*'];
        self::assertSame($base + ['StatementId' => 'ArcoHttpUrl', 'Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'NONE'], $this->params(4));
        self::assertSame($base + ['StatementId' => 'ArcoHttpInvoke', 'Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true], $this->params(5));
        self::assertSame(self::URL . '.arco-http-check', (string) $this->http->getLastRequest()?->getUri());
        self::assertSame(['deploy.http_ready', ['name' => 'reports', 'function' => self::FUNCTION, 'version' => '8', 'url' => self::URL]], $this->steps[0]);
    }

    public function test_activate_keeps_existing_statements_and_adds_none_twice(): void
    {
        $policy = json_encode(['Statement' => [['Sid' => 'Foreign'], ['Sid' => 'ArcoHttpUrl'], ['Sid' => 'ArcoHttpInvoke']]], JSON_THROW_ON_ERROR);
        $this->aws->handler->append(
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => $policy]),
            new Result(),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        self::assertSame(self::URL, $this->activate(new HttpConfig('reports', ['/a']), '8', '7'));
        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
    }

    public function test_a_url_with_another_auth_type_is_updated(): void
    {
        $this->aws->handler->append(new Result(), new Result(['FunctionUrl' => self::URL, 'AuthType' => 'AWS_IAM']), new Result(['FunctionUrl' => self::URL]), new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']), new Result());
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $this->activate(new HttpConfig('reports', ['/a']), '8', '7');

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'UpdateFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame('NONE', $this->aws->params[2]['AuthType']);
    }

    public function test_url_reads_the_live_aliass_url_and_a_missing_one_is_null(): void
    {
        $this->aws->handler->append(new Result(['FunctionUrl' => self::URL]), AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404));

        $functions = $this->functions();
        self::assertSame(self::URL, $functions->url(self::FUNCTION));
        self::assertNull($functions->url(self::FUNCTION));
        self::assertSame(['GetFunctionUrlConfig', 'GetFunctionUrlConfig'], $this->aws->calls);
        self::assertSame(['FunctionName' => self::FUNCTION, 'Qualifier' => 'live'], array_intersect_key($this->aws->params[0], ['FunctionName' => 1, 'Qualifier' => 1]));
    }

    public function test_a_failed_check_moves_the_alias_back(): void
    {
        $this->existingUrlAndStatements();
        $this->http->append(...array_fill(0, 10, new Response(500)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('7', $this->aws->params[3]['FunctionVersion']);
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'HTTP 500']], $this->steps[0]);
        self::assertSame(27, $this->sleeper->slept, '10 tries, 3 s apart');
        self::assertCount(0, $this->http, 'every answer was read');
    }

    public function test_a_check_that_passes_after_the_url_propagates_succeeds(): void
    {
        $this->existingUrlAndStatements(true);
        $this->http->append(new Response(403), new Response(403), new Response(404, ['x-arco-http' => 'not-served']));

        self::assertSame(self::URL, $this->activate(new HttpConfig('reports', ['/a']), '8', '7'));
        self::assertSame(6, $this->sleeper->slept);
    }

    public function test_a_404_without_the_header_is_not_the_function(): void
    {
        $this->existingUrlAndStatements();
        $this->http->append(...array_fill(0, 10, new Response(404)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));
        self::assertSame('HTTP 404', $this->steps[0][1]['error']);
    }

    public function test_a_new_function_that_fails_its_check_loses_its_url(): void
    {
        $this->aws->handler->append(
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(), new Result(), // AddPermission
            new Result(), new Result(), new Result(), // DeleteFunctionUrlConfig, RemovePermission x2
        );
        $this->http->append(...array_fill(0, 10, new Response(403)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a'], maxInstances: 5), '1', null));

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission', 'RemovePermission'], $this->aws->calls);
        self::assertSame('ArcoHttpUrl', $this->aws->params[7]['StatementId']);
        self::assertSame('ArcoHttpInvoke', $this->aws->params[8]['StatementId']);
        self::assertSame('live', $this->aws->params[7]['Qualifier']);
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
    }

    public function test_a_second_failed_deploy_still_removes_the_url_it_recreated(): void
    {
        $this->aws->handler->append(
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"}]}']),
            new Result(), // AddPermission ArcoHttpInvoke
            new Result(), new Result(), new Result(), new Result(), // Delete URL, RemovePermission x2, UpdateAlias
        );
        $this->http->append(...array_fill(0, 10, new Response(500)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '2', '1'));

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('ArcoHttpInvoke', $this->params(6)['StatementId']);
        self::assertSame('1', $this->params(7)['FunctionVersion']);
    }

    public function test_an_aws_error_after_the_alias_moved_rolls_back_and_reports(): void
    {
        $this->aws->handler->append(
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'AccessDeniedException', 403, 'not allowed'),
            new Result(),
        );

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('7', $this->params(3)['FunctionVersion']);
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'not allowed']], $this->steps[0]);
    }

    public function test_an_error_halfway_through_a_new_function_removes_what_was_made(): void
    {
        $this->aws->handler->append(
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(),
            AwsMocks::error(LambdaException::class, 'AddPermission', 'TooManyRequestsException', 429, 'slow down'),
            new Result(), AwsMocks::error(LambdaException::class, 'RemovePermission', 'AccessDeniedException', 403),
        );

        try {
            $this->activate(new HttpConfig('reports', ['/a']), '1', null);
            self::fail('expected the clean-up failure');
        } catch (LambdaException) {
        }

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission'], $this->aws->calls);
        self::assertSame('ArcoHttpUrl', $this->params(7)['StatementId']);
        self::assertSame('slow down', $this->steps[0][1]['error'], 'the report keeps the original failure');
    }

    public function test_the_failure_is_reported_even_when_the_rollback_throws(): void
    {
        $this->aws->handler->append(
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            AwsMocks::error(LambdaException::class, 'UpdateAlias', 'AccessDeniedException', 403),
        );
        $this->http->append(...array_fill(0, 10, new Response(500)));

        try {
            $this->activate(new HttpConfig('reports', ['/a']), '8', '7');
            self::fail('expected the rollback error');
        } catch (LambdaException) {
        }
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
    }

    public function test_a_failed_url_deletion_is_surfaced_after_the_failure_is_reported(): void
    {
        $this->aws->handler->append(
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            AwsMocks::error(LambdaException::class, 'DeleteFunctionUrlConfig', 'AccessDeniedException', 403, 'no delete'),
        );
        $this->http->append(...array_fill(0, 10, new Response(500)));

        try {
            $this->activate(new HttpConfig('reports', ['/a']), '1', null);
            self::fail('expected the delete failure');
        } catch (LambdaException $e) {
            self::assertSame('AccessDeniedException', $e->getAwsErrorCode());
        }
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'HTTP 500']], $this->steps[0]);
    }

    public function test_a_url_response_without_the_url_is_a_failed_deploy(): void
    {
        $this->aws->handler->append(
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(),
            new Result(),
        );

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '1', null));

        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'DeleteFunctionUrlConfig'], $this->aws->calls);
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
    }

    public function test_max_instances_sets_and_lifts_reserved_concurrency(): void
    {
        $this->existingUrlAndStatements(true);
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));
        $this->activate(new HttpConfig('reports', ['/a'], maxInstances: 10), '8', '7');
        self::assertSame('PutFunctionConcurrency', $this->aws->calls[3]);
        self::assertSame(['FunctionName' => self::FUNCTION, 'ReservedConcurrentExecutions' => 10], $this->params(3));

        $this->aws = new AwsMocks();
        $this->aws->handler->append(new Result(), new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']), new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']), new Result(['ReservedConcurrentExecutions' => 10]), new Result());
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));
        $this->activate(new HttpConfig('reports', ['/a']), '9', '8');
        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency', 'DeleteFunctionConcurrency'], $this->aws->calls);
    }

    public function test_a_concurrency_error_after_a_passing_check_keeps_the_function_live(): void
    {
        $this->aws->handler->append(
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            AwsMocks::error(LambdaException::class, 'GetFunctionConcurrency', 'AccessDeniedException', 403, 'not allowed'),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $url = $this->activate(new HttpConfig('reports', ['/a']), '8', '7');

        self::assertSame(self::URL, $url);
        self::assertSame(['UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame(['deploy.http_concurrency_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'not allowed']], $this->steps[0]);
        self::assertSame('deploy.http_ready', $this->steps[1][0]);
        self::assertCount(2, $this->steps);
    }

    public function test_existing_lists_only_this_environments_http_functions(): void
    {
        $arn = fn (string $name) => ['ResourceARN' => "arn:aws:lambda:us-east-1:111111111111:function:$name"];
        $this->aws->handler->append(new Result(['ResourceTagMappingList' => [
            $arn('shop-production-http-reports'),
            $arn('shop-production-queue-emails'),
            $arn('shop-production-http-'),
            $arn('shop-production-http-hooks'),
        ], 'PaginationToken' => 'next']), new Result(['ResourceTagMappingList' => [$arn('other-production-http-x')]]));

        $names = $this->functions()->existing($this->config(), ['arco:app' => 'shop', 'arco:environment' => 'production']);

        self::assertSame(['reports', 'hooks'], $names);
        self::assertSame(['GetResources', 'GetResources'], $this->aws->calls);
        self::assertSame('next', $this->aws->params[1]['PaginationToken']);
    }

    public function test_remove_deletes_the_url_then_the_function(): void
    {
        $this->aws->handler->append(
            AwsMocks::error(LambdaException::class, 'DeleteFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(),
        );

        $this->functions()->remove($this->config(), 'reports');

        self::assertSame(['DeleteFunctionUrlConfig', 'DeleteFunction'], $this->aws->calls);
        self::assertSame(['FunctionName' => self::FUNCTION, 'Qualifier' => 'live'], $this->params(0));
        self::assertSame(['FunctionName' => self::FUNCTION], $this->params(1));
    }

    /** @return array<string, mixed> the recorded parameters of call $index without the SDK's own '@' keys */
    private function params(int $index): array
    {
        return array_filter($this->aws->params[$index], fn (string|int $key) => ! str_starts_with((string) $key, '@'), ARRAY_FILTER_USE_KEY);
    }

    private function existingUrlAndStatements(bool $unused = false): void
    {
        $this->aws->handler->append(
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(),
        );
    }

    private function activate(HttpConfig $http, string $version, ?string $previous): ?string
    {
        return $this->functions()->activate($this->config(), $http, $version, $previous, function (string $key, array $params): void {
            $this->steps[] = [$key, $params];
        });
    }

    private function functions(): HttpFunctions
    {
        $clients = $this->aws->clients('us-east-1', ['retries' => 0]);
        return new HttpFunctions($clients->lambda(), $this->sleeper, $clients->taggingApi(), new Client(['handler' => HandlerStack::create($this->http)]));
    }

    private function config(): AppConfig
    {
        return ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn (Environment $e) => $e->account('111111111111'))->toArray(), 'production');
    }
}
