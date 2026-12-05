<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception;
use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\WebGateway;
use PHPUnit\Framework\TestCase;

final class WebGatewayTest extends TestCase
{
    private const ALIAS = 'arn:aws:lambda:us-east-1:123456789012:function:shop-production-web:live';
    private const TAGS = ['arco:app' => 'shop', 'arco:environment' => 'production'];

    private function config(?int $rateLimit = null): AppConfig
    {
        $app = App::make('shop')->region('us-east-1')->web('event')->timeout(28)->environment('production');
        if ($rateLimit !== null) {
            $app = $app->rateLimit($rateLimit);
        }
        return ConfigResolver::resolve($app->toArray(), 'production');
    }

    private static function gateway(AwsMocks $mocks): WebGateway
    {
        $clients = $mocks->clients();
        return new WebGateway($clients->apiGatewayV2(), $clients->lambda(), 'us-east-1', '123456789012');
    }

    private static function api(): Result
    {
        return new Result(['Items' => [['ApiId' => 'abc123', 'Name' => 'shop-production', 'ApiEndpoint' => 'https://abc123.execute-api.us-east-1.amazonaws.com', 'Tags' => ['arco:app' => 'shop']]]]);
    }

    /**
     * The answers of an API that exists, in call order; an update call answers right after the read that triggers it.
     *
     * @param array<string, mixed> $settings
     */
    private static function existing(AwsMocks $mocks, string $uri = self::ALIAS, array $settings = [], bool $updatesIntegration = false, bool $updatesStage = false): void
    {
        $mocks->handler->append(self::api());
        $mocks->handler->append(new Result(['Items' => [['IntegrationId' => 'int1', 'IntegrationType' => 'AWS_PROXY', 'IntegrationUri' => $uri, 'PayloadFormatVersion' => '2.0', 'TimeoutInMillis' => 29000]]]));
        if ($updatesIntegration) {
            $mocks->handler->append(new Result([]));
        }
        $mocks->handler->append(new Result(['Items' => [['RouteId' => 'r1', 'RouteKey' => '$default', 'Target' => 'integrations/int1']]]));
        $mocks->handler->append(new Result(['AutoDeploy' => true, 'DefaultRouteSettings' => $settings]));
        if ($updatesStage) {
            $mocks->handler->append(new Result([]));
        }
        $mocks->handler->append(new Result([]));
    }

    public function test_creates_api_integration_route_stage_and_permission(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['Items' => []]),
            new Result(['ApiId' => 'abc123', 'ApiEndpoint' => 'https://abc123.execute-api.us-east-1.amazonaws.com']),
            new Result(['Items' => []]),
            new Result(['IntegrationId' => 'int1']),
            new Result(['Items' => []]),
            new Result(['RouteId' => 'r1']),
            AwsMocks::error(ApiGatewayV2Exception::class, 'GetStage', 'NotFoundException', 404),
            new Result([]),
            new Result([]),
        );

        $result = self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'CreateApi', 'GetIntegrations', 'CreateIntegration', 'GetRoutes', 'CreateRoute', 'GetStage', 'CreateStage', 'AddPermission'], $mocks->calls);
        self::assertSame(['id' => 'abc123', 'endpoint' => 'https://abc123.execute-api.us-east-1.amazonaws.com', 'created' => true], $result);
        self::assertSame('HTTP', $mocks->params[1]['ProtocolType']);
        self::assertSame('shop-production', $mocks->params[1]['Name']);
        self::assertSame(self::TAGS, $mocks->params[1]['Tags']);
        self::assertSame('AWS_PROXY', $mocks->params[3]['IntegrationType']);
        self::assertSame('2.0', $mocks->params[3]['PayloadFormatVersion']);
        self::assertSame(self::ALIAS, $mocks->params[3]['IntegrationUri']);
        self::assertSame(29000, $mocks->params[3]['TimeoutInMillis']);
        self::assertSame('$default', $mocks->params[5]['RouteKey']);
        self::assertSame('integrations/int1', $mocks->params[5]['Target']);
        self::assertSame('$default', $mocks->params[7]['StageName']);
        self::assertTrue($mocks->params[7]['AutoDeploy']);
        self::assertArrayNotHasKey('DefaultRouteSettings', $mocks->params[7]);
        self::assertSame('arco-web-gateway', $mocks->params[8]['StatementId']);
        self::assertSame('live', $mocks->params[8]['Qualifier']);
        self::assertSame('shop-production-web', $mocks->params[8]['FunctionName']);
        self::assertSame('apigateway.amazonaws.com', $mocks->params[8]['Principal']);
        self::assertSame('arn:aws:execute-api:us-east-1:123456789012:abc123/*/*', $mocks->params[8]['SourceArn']);
    }

    public function test_second_ensure_only_reads(): void
    {
        $mocks = new AwsMocks();
        self::existing($mocks);

        $result = self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'GetIntegrations', 'GetRoutes', 'GetStage', 'AddPermission'], $mocks->calls);
        self::assertFalse($result['created']);
    }

    public function test_rate_limit_sets_stage_throttling(): void
    {
        $mocks = new AwsMocks();
        self::existing($mocks, updatesStage: true);

        self::gateway($mocks)->ensure($this->config(50), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'GetIntegrations', 'GetRoutes', 'GetStage', 'UpdateStage', 'AddPermission'], $mocks->calls);
        self::assertSame(['ThrottlingBurstLimit' => 50, 'ThrottlingRateLimit' => 50], $mocks->params[4]['DefaultRouteSettings']);
    }

    public function test_no_rate_limit_clears_throttling(): void
    {
        $mocks = new AwsMocks();
        self::existing($mocks, settings: ['ThrottlingBurstLimit' => 50, 'ThrottlingRateLimit' => 50.0], updatesStage: true);

        self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'GetIntegrations', 'GetRoutes', 'GetStage', 'UpdateStage', 'AddPermission'], $mocks->calls);
        self::assertSame([], $mocks->params[4]['DefaultRouteSettings']);
    }

    public function test_alias_change_updates_integration_uri(): void
    {
        $mocks = new AwsMocks();
        self::existing($mocks, uri: 'arn:aws:lambda:us-east-1:123456789012:function:old:live', updatesIntegration: true);

        self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'GetIntegrations', 'UpdateIntegration', 'GetRoutes', 'GetStage', 'AddPermission'], $mocks->calls);
        self::assertSame('int1', $mocks->params[2]['IntegrationId']);
        self::assertSame(self::ALIAS, $mocks->params[2]['IntegrationUri']);
    }

    public function test_an_existing_statement_is_not_an_error(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::api(), new Result(['Items' => [['IntegrationId' => 'int1', 'IntegrationUri' => self::ALIAS, 'PayloadFormatVersion' => '2.0', 'TimeoutInMillis' => 29000]]]));
        $mocks->handler->append(new Result(['Items' => [['RouteId' => 'r1', 'RouteKey' => '$default', 'Target' => 'integrations/int1']]]), new Result(['AutoDeploy' => true]));
        $mocks->handler->append(AwsMocks::error(LambdaException::class, 'AddPermission', 'ResourceConflictException', 409));

        self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetApis', 'GetIntegrations', 'GetRoutes', 'GetStage', 'AddPermission'], $mocks->calls);
    }

    public function test_find_pages_and_returns_tags(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['Items' => [['ApiId' => 'x', 'Name' => 'other']], 'NextToken' => 't']),
            self::api(),
        );

        $found = self::gateway($mocks)->find($this->config());

        self::assertSame(['id' => 'abc123', 'endpoint' => 'https://abc123.execute-api.us-east-1.amazonaws.com', 'tags' => ['arco:app' => 'shop']], $found);
        self::assertSame('t', $mocks->params[1]['NextToken']);
    }

    public function test_find_returns_null_without_the_api(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Items' => []]));

        self::assertNull(self::gateway($mocks)->find($this->config()));
    }

    public function test_url_drops_the_trailing_slash(): void
    {
        self::assertSame('https://a.example', WebGateway::url('https://a.example/'));
        self::assertSame('https://a.example', WebGateway::url('https://a.example'));
    }

    public function test_delete_removes_the_api_and_the_statement(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::api(), new Result([]), new Result([]));

        self::gateway($mocks)->delete($this->config());

        self::assertSame(['GetApis', 'DeleteApi', 'RemovePermission'], $mocks->calls);
        self::assertSame('abc123', $mocks->params[1]['ApiId']);
        self::assertSame('arco-web-gateway', $mocks->params[2]['StatementId']);
    }

    public function test_delete_tolerates_missing(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::api(),
            AwsMocks::error(ApiGatewayV2Exception::class, 'DeleteApi', 'NotFoundException', 404),
            AwsMocks::error(LambdaException::class, 'RemovePermission', 'ResourceNotFoundException', 404),
        );
        self::gateway($mocks)->delete($this->config());

        $none = new AwsMocks();
        $none->handler->append(new Result(['Items' => []]), AwsMocks::error(LambdaException::class, 'RemovePermission', 'ResourceNotFoundException', 404));
        self::gateway($none)->delete($this->config());

        self::assertSame(['GetApis', 'DeleteApi', 'RemovePermission'], $mocks->calls);
        self::assertSame(['GetApis', 'RemovePermission'], $none->calls);
    }
}
