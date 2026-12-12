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
use Aws\Credentials\Credentials;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\EndpointSigner;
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
        self::assertArrayNotHasKey('Layers', $settings);

        $layered = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->layers(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'])->environment('production')->toArray(), 'production');
        self::assertSame(['arn:aws:lambda:us-east-1:464622532012:layer:Datadog-Extension-ARM:65'], HttpFunctions::settings($layered, new HttpConfig('reports', ['/a']), 'arn:role', [])['Layers']);
    }

    public function test_activate_creates_the_url_on_the_live_alias_and_both_statements(): void
    {
        $this->aws->handler->append(
            self::pass(),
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
        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame(['FunctionName' => self::FUNCTION, 'Qualifier' => 'live', 'AuthType' => 'NONE'], $this->params(3));
        $base = ['FunctionName' => self::FUNCTION, 'Qualifier' => 'live', 'Principal' => '*'];
        self::assertSame($base + ['StatementId' => 'ArcoHttpUrl', 'Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'NONE'], $this->params(5));
        self::assertSame($base + ['StatementId' => 'ArcoHttpInvoke', 'Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true], $this->params(6));
        self::assertSame(self::URL . '.arco-http-check', (string) $this->http->getLastRequest()?->getUri());
        self::assertSame(['deploy.http_ready', ['name' => 'reports', 'function' => self::FUNCTION, 'version' => '8', 'url' => self::URL]], $this->steps[0]);
    }

    public function test_activate_keeps_existing_statements_and_adds_none_twice(): void
    {
        $policy = json_encode(['Statement' => [['Sid' => 'Foreign'], ['Sid' => 'ArcoHttpUrl'], ['Sid' => 'ArcoHttpInvoke']]], JSON_THROW_ON_ERROR);
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => $policy]),
            new Result(),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        self::assertSame(self::URL, $this->activate(new HttpConfig('reports', ['/a']), '8', '7'));
        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
    }

    public function test_a_url_with_another_auth_type_is_updated(): void
    {
        $this->aws->handler->append(self::pass(), new Result(), new Result(['FunctionUrl' => self::URL, 'AuthType' => 'AWS_IAM']), new Result(['FunctionUrl' => self::URL]), new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']), new Result());
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $this->activate(new HttpConfig('reports', ['/a']), '8', '7');

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'UpdateFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame('NONE', $this->aws->params[3]['AuthType']);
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

    public function test_the_version_is_invoked_with_the_check_event_before_anything_moves(): void
    {
        $this->existingUrlAndStatements(true);
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $this->activate(new HttpConfig('reports', ['/a']), '8', '7');

        $params = $this->params(0);
        self::assertSame('Invoke', $this->aws->calls[0]);
        self::assertSame(self::FUNCTION, $params['FunctionName']);
        self::assertSame('8', $params['Qualifier']);
        self::assertSame('RequestResponse', $params['InvocationType']);
        $event = json_decode((string) $params['Payload'], true, flags: JSON_THROW_ON_ERROR);
        self::assertSame('2.0', $event['version']);
        self::assertSame('/.arco-http-check', $event['rawPath']);
        self::assertSame('GET', $event['requestContext']['http']['method']);
        self::assertSame('127.0.0.1', $event['requestContext']['http']['sourceIp']);
        self::assertArrayHasKey('host', $event['headers']);
    }

    public function test_a_failed_precheck_moves_nothing_and_creates_nothing_public(): void
    {
        $this->aws->handler->append(self::invoked(500, []));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '1', null));

        self::assertSame(['Invoke'], $this->aws->calls, 'no UpdateAlias, no URL, no permission');
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'HTTP 500']], $this->steps[0]);
        self::assertCount(1, $this->steps);
        self::assertCount(0, $this->http, 'the URL was never called');
    }

    public function test_a_404_without_the_header_fails_the_precheck(): void
    {
        $this->aws->handler->append(self::invoked(404, []));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke'], $this->aws->calls);
        self::assertSame('HTTP 404', $this->steps[0][1]['error']);
    }

    public function test_a_function_error_fails_the_precheck(): void
    {
        $this->aws->handler->append(new Result(['StatusCode' => 200, 'FunctionError' => 'Unhandled', 'Payload' => '{"errorType":"Arco.HttpInit","errorMessage":"boot failed"}']));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke'], $this->aws->calls);
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'Unhandled: boot failed']], $this->steps[0]);
    }

    public function test_the_precheck_retries_a_version_that_is_not_ready(): void
    {
        $this->aws->handler->append(
            AwsMocks::error(LambdaException::class, 'Invoke', 'ResourceNotReadyException', 502, 'still pending'),
            AwsMocks::error(LambdaException::class, 'Invoke', 'TooManyRequestsException', 429, 'slow down'),
            self::pass(),
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        self::assertSame(self::URL, $this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke', 'Invoke', 'Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame(6, $this->sleeper->slept);
    }

    public function test_other_invoke_errors_fail_the_precheck_at_once(): void
    {
        $this->aws->handler->append(AwsMocks::error(LambdaException::class, 'Invoke', 'AccessDeniedException', 403, 'not allowed to invoke'));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke'], $this->aws->calls);
        self::assertSame('not allowed to invoke', $this->steps[0][1]['error']);
        self::assertSame(0, $this->sleeper->slept);
    }

    public function test_a_refused_first_alias_move_is_a_failed_deploy_with_nothing_to_undo(): void
    {
        $this->aws->handler->append(self::pass(), AwsMocks::error(LambdaException::class, 'UpdateAlias', 'AccessDeniedException', 403, 'no alias'));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke', 'UpdateAlias'], $this->aws->calls, 'the alias never moved, so it is not moved back');
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'no alias']], $this->steps[0]);
        self::assertCount(1, $this->steps);
    }

    public function test_a_non_aws_exception_still_undoes_what_the_call_did(): void
    {
        $this->aws->handler->append(self::pass(), new Result(), new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']), new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']), new Result());
        $this->http->append(new \RuntimeException('socket exploded'));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('7', $this->params(4)['FunctionVersion']);
        self::assertSame('socket exploded', $this->steps[0][1]['error']);
    }

    public function test_a_failed_check_moves_the_alias_back(): void
    {
        $this->existingUrlAndStatements();
        $this->http->append(...array_fill(0, 10, new Response(500)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('7', $this->aws->params[4]['FunctionVersion']);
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
            self::pass(),
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(), new Result(), // AddPermission
            new Result(), new Result(), new Result(), // DeleteFunctionUrlConfig, RemovePermission x2
        );
        $this->http->append(...array_fill(0, 10, new Response(403)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a'], maxInstances: 5), '1', null));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission', 'RemovePermission'], $this->aws->calls);
        self::assertSame('ArcoHttpUrl', $this->aws->params[8]['StatementId']);
        self::assertSame('ArcoHttpInvoke', $this->aws->params[9]['StatementId']);
        self::assertSame('live', $this->aws->params[8]['Qualifier']);
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
    }

    public function test_a_second_failed_deploy_still_removes_the_url_it_recreated(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"}]}']),
            new Result(), // AddPermission ArcoHttpInvoke
            new Result(), new Result(), new Result(), new Result(), // Delete URL, RemovePermission x2, UpdateAlias
        );
        $this->http->append(...array_fill(0, 10, new Response(500)));

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '2', '1'));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('ArcoHttpInvoke', $this->params(7)['StatementId']);
        self::assertSame('1', $this->params(8)['FunctionVersion']);
    }

    public function test_an_aws_error_after_the_alias_moved_rolls_back_and_reports(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'AccessDeniedException', 403, 'not allowed'),
            new Result(),
        );

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '8', '7'));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'UpdateAlias'], $this->aws->calls);
        self::assertSame('7', $this->params(4)['FunctionVersion']);
        self::assertSame(['deploy.http_failed', ['name' => 'reports', 'function' => self::FUNCTION, 'error' => 'not allowed']], $this->steps[0]);
    }

    public function test_an_error_halfway_through_a_new_function_removes_what_was_made(): void
    {
        $this->aws->handler->append(
            self::pass(),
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
        } catch (LambdaException $e) {
            self::assertSame('AccessDeniedException', $e->getAwsErrorCode());
        }

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'DeleteFunctionUrlConfig', 'RemovePermission'], $this->aws->calls);
        self::assertSame('ArcoHttpUrl', $this->params(8)['StatementId']);
        self::assertSame('slow down', $this->steps[0][1]['error'], 'the report keeps the original failure');
    }

    public function test_the_failure_is_reported_even_when_the_rollback_throws(): void
    {
        $this->aws->handler->append(
            self::pass(),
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

    public function test_a_failed_clean_up_is_not_lost_when_the_rollback_fails_too(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(['FunctionUrl' => self::URL]),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            AwsMocks::error(LambdaException::class, 'DeleteFunctionUrlConfig', 'AccessDeniedException', 403, 'no delete'),
            AwsMocks::error(LambdaException::class, 'UpdateAlias', 'ThrottlingException', 400, 'no alias'),
        );
        $this->http->append(...array_fill(0, 10, new Response(500)));

        try {
            $this->activate(new HttpConfig('reports', ['/a']), '8', '7');
            self::fail('expected both failures');
        } catch (DeployException $e) {
            self::assertSame('deploy.http_cleanup_and_rollback_failed', $e->key);
            self::assertSame(['name' => 'reports', 'function' => self::FUNCTION, 'previous' => '7', 'cleanup' => 'no delete', 'rollback' => 'no alias'], $e->params);
            self::assertInstanceOf(LambdaException::class, $e->getPrevious());
            self::assertSame('ThrottlingException', $e->getPrevious()->getAwsErrorCode());
        }
        self::assertSame('deploy.http_failed', $this->steps[0][0], 'the failure is still reported first');
        self::assertSame(['DeleteFunctionUrlConfig', 'UpdateAlias'], array_slice($this->aws->calls, -2), 'the alias is still put back after the failed deletion');
    }

    public function test_a_failed_url_deletion_is_surfaced_after_the_failure_is_reported(): void
    {
        $this->aws->handler->append(
            self::pass(),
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
            self::pass(),
            new Result(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(),
            new Result(),
        );

        self::assertNull($this->activate(new HttpConfig('reports', ['/a']), '1', null));

        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'CreateFunctionUrlConfig', 'DeleteFunctionUrlConfig'], $this->aws->calls);
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
    }

    public function test_max_instances_sets_and_lifts_reserved_concurrency(): void
    {
        $this->existingUrlAndStatements(true);
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));
        $this->activate(new HttpConfig('reports', ['/a'], maxInstances: 10), '8', '7');
        self::assertSame('PutFunctionConcurrency', $this->aws->calls[4]);
        self::assertSame(['FunctionName' => self::FUNCTION, 'ReservedConcurrentExecutions' => 10], $this->params(4));

        $this->aws = new AwsMocks();
        $this->aws->handler->append(self::pass(), new Result(), new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']), new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']), new Result(['ReservedConcurrentExecutions' => 10]), new Result());
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));
        $this->activate(new HttpConfig('reports', ['/a']), '9', '8');
        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency', 'DeleteFunctionConcurrency'], $this->aws->calls);
    }

    public function test_a_concurrency_error_after_a_passing_check_keeps_the_function_live(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            AwsMocks::error(LambdaException::class, 'GetFunctionConcurrency', 'AccessDeniedException', 403, 'not allowed'),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $url = $this->activate(new HttpConfig('reports', ['/a']), '8', '7');

        self::assertSame(self::URL, $url);
        self::assertSame(['Invoke', 'UpdateAlias', 'GetFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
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

    private const ARN_A = 'arn:aws:cloudfront::111111111111:distribution/EDFDVBD6EXAMPLE';
    private const ARN_B = 'arn:aws:cloudfront::111111111111:distribution/E2TENANT';

    private static function domain(): HttpConfig
    {
        return new HttpConfig('reports', ['/a'], via: 'domain');
    }

    public function test_the_environment_marks_via_domain_functions_only(): void
    {
        self::assertSame('1', HttpFunctions::environment(self::domain(), [])['ARCO_HTTP_BEHIND_CLOUDFRONT']);
        self::assertArrayNotHasKey('ARCO_HTTP_BEHIND_CLOUDFRONT', HttpFunctions::environment(new HttpConfig('reports', ['/a']), []));
    }

    public function test_a_new_via_domain_function_gets_an_iam_url_cloudfront_statements_and_a_signed_check(): void
    {
        $this->aws->handler->append(
            self::pass(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(), // UpdateAlias: a new URL needs the alias first
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(), new Result(), new Result(), new Result(), // AddPermission x4
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(), // GetFunctionConcurrency
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        self::assertSame(self::URL, $this->activate(self::domain(), '8', null, [self::ARN_A, self::ARN_B]));

        self::assertSame(['Invoke', 'GetFunctionUrlConfig', 'UpdateAlias', 'CreateFunctionUrlConfig', 'GetPolicy', 'AddPermission', 'AddPermission', 'AddPermission', 'AddPermission', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame('AWS_IAM', $this->params(3)['AuthType']);
        $base = ['FunctionName' => self::FUNCTION, 'Qualifier' => 'live', 'Principal' => 'cloudfront.amazonaws.com', 'SourceArn' => self::ARN_A];
        self::assertSame($base + ['StatementId' => 'ArcoHttpCloudFrontUrl-EDFDVBD6EXAMPLE', 'Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'AWS_IAM'], $this->params(5));
        self::assertSame($base + ['StatementId' => 'ArcoHttpCloudFrontInvoke-EDFDVBD6EXAMPLE', 'Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true], $this->params(6));
        self::assertSame(self::ARN_B, $this->params(7)['SourceArn']);
        $request = $this->http->getLastRequest();
        self::assertNotNull($request);
        self::assertStringContainsString('/lambda/aws4_request', $request->getHeaderLine('Authorization'));
        self::assertSame(self::URL . '.arco-http-check', (string) $request->getUri());
        self::assertSame(['deploy.http_linked', ['name' => 'reports', 'function' => self::FUNCTION]], $this->steps[0]);
        self::assertSame('deploy.http_ready', $this->steps[1][0]);
    }

    public function test_a_public_function_switched_to_via_domain_loses_its_public_statements_after_the_check(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['FunctionUrl' => self::URL]), // UpdateFunctionUrlConfig: before the alias moves
            new Result(), // UpdateAlias
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(), new Result(), // AddPermission x2
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"},{"Sid":"Foreign"}]}']),
            new Result(), new Result(), // RemovePermission x2
            new Result(),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $this->activate(self::domain(), '8', '7', [self::ARN_A]);

        self::assertSame(['Invoke', 'GetFunctionUrlConfig', 'UpdateFunctionUrlConfig', 'UpdateAlias', 'GetPolicy', 'AddPermission', 'AddPermission', 'GetPolicy', 'RemovePermission', 'RemovePermission', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame('AWS_IAM', $this->params(2)['AuthType']);
        self::assertSame('ArcoHttpUrl', $this->params(8)['StatementId']);
        self::assertSame('ArcoHttpInvoke', $this->params(9)['StatementId']);
    }

    public function test_a_via_domain_function_without_distributions_gets_an_iam_url_and_no_cloudfront_statements(): void
    {
        $this->aws->handler->append(
            self::pass(),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
            new Result(),
            new Result(['FunctionUrl' => self::URL]),
            AwsMocks::error(LambdaException::class, 'GetPolicy', 'ResourceNotFoundException', 404),
            new Result(),
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        $this->activate(self::domain(), '8', null);

        self::assertSame(['Invoke', 'GetFunctionUrlConfig', 'UpdateAlias', 'CreateFunctionUrlConfig', 'GetPolicy', 'GetFunctionConcurrency'], $this->aws->calls);
        self::assertSame('deploy.http_ready', $this->steps[0][0]);
    }

    public function test_a_failed_via_domain_check_undoes_the_flip_and_the_statements_it_made(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['FunctionUrl' => self::URL]),
            new Result(), // UpdateAlias
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(), new Result(), // AddPermission x2
            new Result(), // rollback UpdateAlias: before the URL goes back to NONE
            new Result(), new Result(), new Result(), // undo: UpdateFunctionUrlConfig, RemovePermission x2
        );
        for ($i = 0; $i < 10; $i++) {
            $this->http->append(new Response(403));
        }

        self::assertNull($this->activate(self::domain(), '8', '7', [self::ARN_A]));

        $calls = $this->aws->calls;
        self::assertSame(['Invoke', 'GetFunctionUrlConfig', 'UpdateFunctionUrlConfig', 'UpdateAlias', 'GetPolicy', 'AddPermission', 'AddPermission', 'UpdateAlias', 'UpdateFunctionUrlConfig', 'RemovePermission', 'RemovePermission'], $calls);
        self::assertSame('AWS_IAM', $this->params(2)['AuthType']);
        self::assertSame('8', $this->params(3)['FunctionVersion']);
        self::assertSame('7', $this->params(7)['FunctionVersion']);
        self::assertSame('NONE', $this->params(8)['AuthType']);
        self::assertSame('deploy.http_failed', $this->steps[0][0]);
        self::assertCount(1, $this->steps);
    }

    public function test_a_failed_rollback_keeps_the_via_domain_url_iam_only(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['FunctionUrl' => self::URL]), // UpdateFunctionUrlConfig to AWS_IAM
            new Result(), // UpdateAlias
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(), new Result(), // AddPermission x2
            AwsMocks::error(LambdaException::class, 'UpdateAlias', 'ThrottlingException', 400, 'no alias'), // rollback
            new Result(), new Result(), // undo: RemovePermission x2
        );
        for ($i = 0; $i < 10; $i++) {
            $this->http->append(new Response(403));
        }

        try {
            $this->activate(self::domain(), '8', '7', [self::ARN_A]);
            self::fail('expected the rollback failure');
        } catch (LambdaException $e) {
            self::assertSame('ThrottlingException', $e->getAwsErrorCode());
        }

        self::assertSame('deploy.http_failed', $this->steps[0][0]);
        foreach ($this->aws->calls as $index => $call) {
            if ($call === 'UpdateFunctionUrlConfig') {
                self::assertSame('AWS_IAM', $this->params($index)['AuthType'], 'never flipped back to NONE while the alias is on the new version');
            }
        }
        self::assertSame(['RemovePermission', 'RemovePermission'], array_slice($this->aws->calls, -2));
    }

    public function test_a_failed_removal_of_public_statements_restores_what_was_removed(): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'AWS_IAM']),
            new Result(),
            new Result(['Policy' => '{"Statement":[]}']),
            new Result(), new Result(), // AddPermission x2
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(), // RemovePermission ArcoHttpUrl
            AwsMocks::error(LambdaException::class, 'RemovePermission', 'AccessDeniedException', 403),
            new Result(), new Result(), // undo: RemovePermission of the two CloudFront statements
            new Result(), // undo: AddPermission ArcoHttpUrl again
        );
        $this->http->append(new Response(404, ['x-arco-http' => 'not-served']));

        self::assertNull($this->activate(self::domain(), '8', null, [self::ARN_A]));

        self::assertContains('AddPermission', array_slice($this->aws->calls, 9));
        self::assertSame('ArcoHttpUrl', $this->params(count($this->aws->calls) - 1)['StatementId']);
    }

    public function test_link_cloudfront_adds_only_the_missing_statements(): void
    {
        $this->aws->handler->append(
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpCloudFrontUrl-EDFDVBD6EXAMPLE"},{"Sid":"ArcoHttpCloudFrontInvoke-EDFDVBD6EXAMPLE"}]}']),
            new Result(), new Result(),
        );

        $this->functions()->linkCloudFront($this->config(), self::domain(), [self::ARN_A, self::ARN_B]);

        self::assertSame(['GetPolicy', 'AddPermission', 'AddPermission'], $this->aws->calls);
        self::assertSame(self::ARN_B, $this->params(1)['SourceArn']);
    }

    public function test_unlink_cloudfront_removes_only_arcos_cloudfront_statements(): void
    {
        $this->aws->handler->append(
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpCloudFrontUrl-E1"},{"Sid":"ArcoHttpUrl"},{"Sid":"Foreign"},{"Sid":"ArcoHttpCloudFrontInvoke-E1"}]}']),
            new Result(), AwsMocks::error(LambdaException::class, 'RemovePermission', 'ResourceNotFoundException', 404),
        );

        $this->functions()->unlinkCloudFront($this->config(), 'reports');

        self::assertSame(['GetPolicy', 'RemovePermission', 'RemovePermission'], $this->aws->calls);
        self::assertSame('ArcoHttpCloudFrontUrl-E1', $this->params(1)['StatementId']);
        self::assertSame('ArcoHttpCloudFrontInvoke-E1', $this->params(2)['StatementId']);
    }

    public function test_reconcile_drops_the_statements_of_a_distribution_that_is_gone_and_keeps_the_rest(): void
    {
        $this->aws->handler->append(
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpCloudFrontUrl-EOLD"},{"Sid":"ArcoHttpCloudFrontInvoke-EOLD"},{"Sid":"ArcoHttpCloudFrontUrl-EDFDVBD6EXAMPLE"},{"Sid":"ArcoHttpCloudFrontInvoke-EDFDVBD6EXAMPLE"},{"Sid":"Foreign"},{"Sid":"ArcoHttpUrl"}]}']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpCloudFrontUrl-EOLD"},{"Sid":"ArcoHttpCloudFrontInvoke-EOLD"},{"Sid":"ArcoHttpCloudFrontUrl-EDFDVBD6EXAMPLE"},{"Sid":"ArcoHttpCloudFrontInvoke-EDFDVBD6EXAMPLE"},{"Sid":"Foreign"},{"Sid":"ArcoHttpUrl"}]}']),
            new Result(), new Result(),
        );

        $this->functions()->reconcileCloudFront($this->config(), self::domain(), [self::ARN_A]);

        self::assertSame(['GetPolicy', 'GetPolicy', 'RemovePermission', 'RemovePermission'], $this->aws->calls, 'nothing missing to add; only the old distribution goes');
        self::assertSame(['ArcoHttpCloudFrontUrl-EOLD', 'ArcoHttpCloudFrontInvoke-EOLD'], [$this->params(2)['StatementId'], $this->params(3)['StatementId']]);
    }

    public function test_reconcile_adds_what_is_missing_for_the_current_distributions(): void
    {
        $this->aws->handler->append(
            new Result(['Policy' => '{"Statement":[]}']), new Result(), new Result(),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpCloudFrontUrl-EDFDVBD6EXAMPLE"},{"Sid":"ArcoHttpCloudFrontInvoke-EDFDVBD6EXAMPLE"}]}']),
        );

        $this->functions()->reconcileCloudFront($this->config(), self::domain(), [self::ARN_A]);

        self::assertSame(['GetPolicy', 'AddPermission', 'AddPermission', 'GetPolicy'], $this->aws->calls);
    }

    public function test_a_malformed_distribution_arn_is_refused_before_any_change(): void
    {
        try {
            $this->functions()->reconcileCloudFront($this->config(), self::domain(), [self::ARN_A, 'arn:aws:cloudfront::1:distribution']);
            self::fail('expected a LogicException');
        } catch (\LogicException $e) {
            self::assertSame('Not a CloudFront distribution ARN: arn:aws:cloudfront::1:distribution', $e->getMessage());
        }
        self::assertSame([], $this->aws->calls, 'no read, no permission added or removed');
    }

    public function test_url_auth_reads_the_url_and_its_auth_type(): void
    {
        $this->aws->handler->append(
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'AWS_IAM']),
            AwsMocks::error(LambdaException::class, 'GetFunctionUrlConfig', 'ResourceNotFoundException', 404),
        );

        self::assertSame(['url' => self::URL, 'auth' => 'AWS_IAM'], $this->functions()->urlAuth(self::FUNCTION));
        self::assertNull($this->functions()->urlAuth(self::FUNCTION));
    }

    /** What `lambda:Invoke` returns for the version's check event: the runtime's answer for GET /.arco-http-check. */
    private static function pass(): Result
    {
        return self::invoked(404, ['x-arco-http' => 'not-served']);
    }

    /** @param array<string, string> $headers */
    private static function invoked(int $status, array $headers = [], ?string $functionError = null): Result
    {
        return new Result(['StatusCode' => 200, 'FunctionError' => $functionError, 'Payload' => json_encode(['statusCode' => $status, 'headers' => $headers, 'body' => ''], JSON_THROW_ON_ERROR)]);
    }

    /** @return array<string, mixed> the recorded parameters of call $index without the SDK's own '@' keys */
    private function params(int $index): array
    {
        return array_filter($this->aws->params[$index], fn (string|int $key) => ! str_starts_with((string) $key, '@'), ARRAY_FILTER_USE_KEY);
    }

    private function existingUrlAndStatements(bool $unused = false): void
    {
        $this->aws->handler->append(
            self::pass(),
            new Result(),
            new Result(['FunctionUrl' => self::URL, 'AuthType' => 'NONE']),
            new Result(['Policy' => '{"Statement":[{"Sid":"ArcoHttpUrl"},{"Sid":"ArcoHttpInvoke"}]}']),
            new Result(),
        );
    }

    /** @param list<string> $arns */
    private function activate(HttpConfig $http, string $version, ?string $previous, array $arns = []): ?string
    {
        return $this->functions()->activate($this->config(), $http, $version, $previous, function (string $key, array $params): void {
            $this->steps[] = [$key, $params];
        }, $arns);
    }

    private function functions(): HttpFunctions
    {
        $clients = $this->aws->clients('us-east-1', ['retries' => 0]);
        return new HttpFunctions($clients->lambda(), $this->sleeper, $clients->taggingApi(), new Client(['handler' => HandlerStack::create($this->http)]), new EndpointSigner(fn () => new Credentials('AKIDEXAMPLE', 'secret')));
    }

    private function config(): AppConfig
    {
        return ConfigResolver::resolve(App::make('shop')->region('us-east-1')->environment('production', fn (Environment $e) => $e->account('111111111111'))->toArray(), 'production');
    }
}
