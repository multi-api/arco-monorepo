<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\ApiGateway\Exception\ApiGatewayException;
use Aws\Result;
use Multiapi\Arco\Arco;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\RestWebGateway;
use PHPUnit\Framework\TestCase;

final class RestWebGatewayTest extends TestCase
{
    private const ALIAS = 'arn:aws:lambda:sa-west-1:123456789012:function:shop-production-web:live';
    private const URI = 'arn:aws:apigateway:sa-west-1:lambda:path/2015-03-31/functions/' . self::ALIAS . '/invocations';
    private const TAGS = ['arco:app' => 'shop', 'arco:environment' => 'production'];

    private function config(?int $rateLimit = null, int $timeout = 28): AppConfig
    {
        $app = App::make('shop')->region('sa-west-1')->web('event', api: 'rest')->timeout($timeout)->environment('production');
        if ($rateLimit !== null) {
            $app = $app->rateLimit($rateLimit);
        }
        return ConfigResolver::resolve($app->toArray(), 'production');
    }

    private static function gateway(AwsMocks $mocks): RestWebGateway
    {
        $clients = $mocks->clients('sa-west-1');
        return new RestWebGateway($clients->apiGateway(), $clients->lambda(), 'sa-west-1', '123456789012');
    }

    private static function apis(): Result
    {
        return new Result(['items' => [['id' => 'other', 'name' => 'shop-staging'], ['id' => 'abc123', 'name' => 'shop-production', 'tags' => ['arco:app' => 'shop']]]]);
    }

    private static function method(string $uri = self::URI, int $timeout = 29000): Result
    {
        return new Result(['authorizationType' => 'NONE', 'methodIntegration' => ['type' => 'AWS_PROXY', 'uri' => $uri, 'timeoutInMillis' => $timeout]]);
    }

    public function test_sa_west_1_has_no_http_apis(): void
    {
        self::assertFalse(Arco::hasHttpApis('sa-west-1'));
        self::assertTrue(Arco::hasHttpApis('us-east-1'));
    }

    public function test_creates_a_regional_rest_api_with_proxy_methods_stage_and_permission(): void
    {
        $mocks = new AwsMocks();
        $notFound = static fn (string $op) => AwsMocks::error(ApiGatewayException::class, $op, 'NotFoundException', 404);
        $mocks->handler->append(
            new Result(['items' => []]),
            new Result(['id' => 'abc123']),
            new Result(['items' => [['id' => 'root1', 'path' => '/']]]),
            new Result(['id' => 'proxy1']),
            $notFound('GetMethod'),
            new Result([]),
            new Result([]),
            $notFound('GetMethod'),
            new Result([]),
            new Result([]),
            new Result(['id' => 'dep1']),
            new Result(['methodSettings' => []]),
            new Result([]),
        );

        $result = self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetRestApis', 'CreateRestApi', 'GetResources', 'CreateResource', 'GetMethod', 'PutMethod', 'PutIntegration', 'GetMethod', 'PutMethod', 'PutIntegration', 'CreateDeployment', 'GetStage', 'AddPermission'], $mocks->calls);
        self::assertSame(['id' => 'abc123', 'endpoint' => 'https://abc123.execute-api.sa-west-1.amazonaws.com/live', 'created' => true], $result);
        self::assertSame('shop-production', $mocks->params[1]['name']);
        self::assertSame(['types' => ['REGIONAL']], $mocks->params[1]['endpointConfiguration']);
        self::assertSame(self::TAGS, $mocks->params[1]['tags']);
        self::assertSame(['*/*'], $mocks->params[1]['binaryMediaTypes']);
        self::assertSame(['root1', '{proxy+}'], [$mocks->params[3]['parentId'], $mocks->params[3]['pathPart']]);
        self::assertSame(['root1', 'ANY', 'NONE'], [$mocks->params[5]['resourceId'], $mocks->params[5]['httpMethod'], $mocks->params[5]['authorizationType']]);
        self::assertSame('proxy1', $mocks->params[8]['resourceId']);
        foreach ([6, 9] as $put) {
            self::assertSame('AWS_PROXY', $mocks->params[$put]['type']);
            self::assertSame('POST', $mocks->params[$put]['integrationHttpMethod']);
            self::assertSame(self::URI, $mocks->params[$put]['uri']);
            self::assertSame(29000, $mocks->params[$put]['timeoutInMillis']);
        }
        self::assertSame('live', $mocks->params[10]['stageName']);
        self::assertSame('arco-web-gateway', $mocks->params[12]['StatementId']);
        self::assertSame('shop-production-web', $mocks->params[12]['FunctionName']);
        self::assertSame('arn:aws:execute-api:sa-west-1:123456789012:abc123/*', $mocks->params[12]['SourceArn']);
    }

    public function test_an_existing_api_in_shape_gets_only_a_deployment(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::apis(),
            new Result(['binaryMediaTypes' => ['*/*']]),
            new Result(['items' => [['id' => 'root1', 'path' => '/'], ['id' => 'proxy1', 'path' => '/{proxy+}']]]),
            self::method(),
            self::method(),
            new Result(['id' => 'dep2']),
            new Result(['methodSettings' => []]),
            new Result([]),
        );

        $result = self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame(['GetRestApis', 'GetRestApi', 'GetResources', 'GetMethod', 'GetMethod', 'CreateDeployment', 'GetStage', 'AddPermission'], $mocks->calls);
        self::assertFalse($result['created']);
    }

    public function test_a_changed_timeout_rewrites_the_integrations(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::apis(),
            new Result(['binaryMediaTypes' => ['*/*']]),
            new Result(['items' => [['id' => 'root1', 'path' => '/'], ['id' => 'proxy1', 'path' => '/{proxy+}']]]),
            self::method(),
            new Result([]),
            self::method(),
            new Result([]),
            new Result(['id' => 'dep2']),
            new Result(['methodSettings' => []]),
            new Result([]),
        );

        self::gateway($mocks)->ensure($this->config(timeout: 10), self::ALIAS, self::TAGS);

        self::assertSame(['GetRestApis', 'GetRestApi', 'GetResources', 'GetMethod', 'PutIntegration', 'GetMethod', 'PutIntegration', 'CreateDeployment', 'GetStage', 'AddPermission'], $mocks->calls);
        self::assertSame(11000, $mocks->params[4]['timeoutInMillis']);
    }

    public function test_rate_limit_sets_and_removing_it_clears_stage_throttling(): void
    {
        $mocks = new AwsMocks();
        $shape = [
            new Result(['items' => [['id' => 'root1', 'path' => '/'], ['id' => 'proxy1', 'path' => '/{proxy+}']]]),
            self::method(),
            self::method(),
            new Result(['id' => 'dep'])];
        $mocks->handler->append(self::apis(), new Result(['binaryMediaTypes' => ['*/*']]), ...$shape);
        $mocks->handler->append(new Result(['methodSettings' => []]), new Result([]), new Result([]));
        self::gateway($mocks)->ensure($this->config(50), self::ALIAS, self::TAGS);
        self::assertSame('UpdateStage', $mocks->calls[7]);
        self::assertSame([
            ['op' => 'replace', 'path' => '/*/*/throttling/rateLimit', 'value' => '50'],
            ['op' => 'replace', 'path' => '/*/*/throttling/burstLimit', 'value' => '50'],
        ], $mocks->params[7]['patchOperations']);

        $mocks = new AwsMocks();
        $mocks->handler->append(self::apis(), new Result(['binaryMediaTypes' => ['*/*']]), ...$shape);
        $mocks->handler->append(new Result(['methodSettings' => ['*/*' => ['throttlingRateLimit' => 50.0, 'throttlingBurstLimit' => 50]]]), new Result([]));
        self::gateway($mocks)->ensure($this->config(50), self::ALIAS, self::TAGS);
        self::assertNotContains('UpdateStage', $mocks->calls);

        $mocks = new AwsMocks();
        $mocks->handler->append(self::apis(), new Result(['binaryMediaTypes' => ['*/*']]), ...$shape);
        $mocks->handler->append(new Result(['methodSettings' => ['*/*' => ['throttlingRateLimit' => 50.0, 'throttlingBurstLimit' => 50]]]), new Result([]), new Result([]));
        self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);
        self::assertSame([['op' => 'remove', 'path' => '/*/*']], $mocks->params[7]['patchOperations']);
    }

    public function test_an_api_without_binary_media_types_gets_them(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::apis(),
            new Result([]),
            new Result([]),
            new Result(['items' => [['id' => 'root1', 'path' => '/'], ['id' => 'proxy1', 'path' => '/{proxy+}']]]),
            self::method(),
            self::method(),
            new Result(['id' => 'dep2']),
            new Result(['methodSettings' => []]),
            new Result([]),
        );

        self::gateway($mocks)->ensure($this->config(), self::ALIAS, self::TAGS);

        self::assertSame('UpdateRestApi', $mocks->calls[2]);
        self::assertSame([['op' => 'add', 'path' => '/binaryMediaTypes/*~1*']], $mocks->params[2]['patchOperations']);
    }

    public function test_find_returns_the_endpoint_with_its_stage_and_the_tags(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::apis());

        self::assertSame(
            ['id' => 'abc123', 'endpoint' => 'https://abc123.execute-api.sa-west-1.amazonaws.com/live', 'tags' => ['arco:app' => 'shop']],
            self::gateway($mocks)->find($this->config()),
        );
    }

    public function test_delete_removes_the_api_and_the_statement_and_tolerates_both_gone(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::apis(),
            AwsMocks::error(ApiGatewayException::class, 'DeleteRestApi', 'NotFoundException', 404),
            AwsMocks::error(\Aws\Lambda\Exception\LambdaException::class, 'RemovePermission', 'ResourceNotFoundException', 404),
        );

        self::gateway($mocks)->delete($this->config());

        self::assertSame(['GetRestApis', 'DeleteRestApi', 'RemovePermission'], $mocks->calls);
        self::assertSame('abc123', $mocks->params[1]['restApiId']);
    }

    public function test_tag_uses_the_restapis_arn(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result([]));

        self::gateway($mocks)->tag('abc123', self::TAGS);

        self::assertSame('arn:aws:apigateway:sa-west-1::/restapis/abc123', $mocks->params[0]['resourceArn']);
    }
}
