<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\EventBridge\Exception\EventBridgeException;
use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\WarmRule;
use PHPUnit\Framework\TestCase;

final class WarmRuleTest extends TestCase
{
    private const ALIAS = 'arn:aws:lambda:us-east-1:123456789012:function:shop-production-web:live';
    private const RULE_ARN = 'arn:aws:events:us-east-1:123456789012:rule/arco-shop-production-web-warm';
    private const TAGS = ['arco:app' => 'shop', 'arco:environment' => 'production'];

    private function config(string $app = 'shop'): AppConfig
    {
        return ConfigResolver::resolve(App::make($app)->region('us-east-1')->environment('production')->toArray(), 'production');
    }

    private static function rule(AwsMocks $mocks): WarmRule
    {
        $clients = $mocks->clients();
        return new WarmRule($clients->eventBridge(), $clients->lambda());
    }

    public function test_put_creates_rule_target_and_permission(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['RuleArn' => self::RULE_ARN]),
            new Result(['FailedEntryCount' => 0, 'FailedEntries' => []]),
            new Result(['Statement' => '{}']),
        );

        self::rule($mocks)->put($this->config(), self::ALIAS, 5, self::TAGS);

        self::assertSame(['PutRule', 'PutTargets', 'AddPermission'], $mocks->calls);
        self::assertSame('arco-shop-production-web-warm', $mocks->params[0]['Name']);
        self::assertSame('rate(5 minutes)', $mocks->params[0]['ScheduleExpression']);
        self::assertSame('Arco: web warm-up', $mocks->params[0]['Description']);
        self::assertSame('ENABLED', $mocks->params[0]['State']);
        self::assertSame([['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']], $mocks->params[0]['Tags']);
        self::assertSame([['Id' => 'arco-web', 'Arn' => self::ALIAS, 'Input' => '{"arco":"warm"}']], $mocks->params[1]['Targets']);
        self::assertSame('{"arco":"warm"}', WarmRule::INPUT);
        self::assertSame('shop-production-web', $mocks->params[2]['FunctionName']);
        self::assertSame('live', $mocks->params[2]['Qualifier']);
        self::assertSame('arco-web-warm', $mocks->params[2]['StatementId']);
        self::assertSame('events.amazonaws.com', $mocks->params[2]['Principal']);
        self::assertSame(self::RULE_ARN, $mocks->params[2]['SourceArn']);
    }

    public function test_one_minute_is_singular(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['RuleArn' => self::RULE_ARN]), new Result(['FailedEntries' => []]), new Result([]));

        self::rule($mocks)->put($this->config(), self::ALIAS, 1, self::TAGS);

        self::assertSame('rate(1 minute)', $mocks->params[0]['ScheduleExpression']);
    }

    public function test_put_is_idempotent_on_permission_conflict(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['RuleArn' => self::RULE_ARN]),
            new Result(['FailedEntries' => []]),
            AwsMocks::error(LambdaException::class, 'AddPermission', 'ResourceConflictException', 409),
            new Result(['Policy' => json_encode(['Statement' => [['Sid' => 'arco-web-warm', 'Condition' => ['ArnLike' => ['AWS:SourceArn' => self::RULE_ARN]]]]])]),
        );

        self::rule($mocks)->put($this->config(), self::ALIAS, 5, self::TAGS);

        self::assertSame(['PutRule', 'PutTargets', 'AddPermission', 'GetPolicy'], $mocks->calls);
    }

    public function test_a_conflict_without_the_statement_is_an_error(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['RuleArn' => self::RULE_ARN]),
            new Result(['FailedEntries' => []]),
            AwsMocks::error(LambdaException::class, 'AddPermission', 'ResourceConflictException', 409),
            new Result(['Policy' => '{"Statement":[]}']),
        );

        $this->expectException(LambdaException::class);
        self::rule($mocks)->put($this->config(), self::ALIAS, 5, self::TAGS);
    }

    public function test_delete_removes_target_rule_and_permission(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result([]), new Result([]), new Result([]));

        self::rule($mocks)->delete($this->config());

        self::assertSame(['RemoveTargets', 'DeleteRule', 'RemovePermission'], $mocks->calls);
        self::assertSame(['arco-web'], $mocks->params[0]['Ids']);
        self::assertSame('arco-web-warm', $mocks->params[2]['StatementId']);
    }

    public function test_delete_tolerates_missing(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            AwsMocks::error(EventBridgeException::class, 'RemoveTargets', 'ResourceNotFoundException', 400),
            AwsMocks::error(EventBridgeException::class, 'DeleteRule', 'ResourceNotFoundException', 400),
            AwsMocks::error(LambdaException::class, 'RemovePermission', 'ResourceNotFoundException', 404),
        );

        self::rule($mocks)->delete($this->config());

        self::assertSame(['RemoveTargets', 'DeleteRule', 'RemovePermission'], $mocks->calls);
    }

    public function test_name_is_trimmed_to_64(): void
    {
        self::assertSame('arco-shop-production-web-warm', WarmRule::name($this->config()));
        $name = WarmRule::name($this->config(str_repeat('x', 50)));
        self::assertSame(64, strlen($name));
        self::assertNotSame($name, WarmRule::name($this->config(str_repeat('x', 49) . 'y')));
    }

    public function test_find_returns_arn_and_tags(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(['Arn' => self::RULE_ARN, 'Description' => 'Arco: web warm-up']),
            new Result(['Tags' => [['Key' => 'arco:app', 'Value' => 'shop']]]),
        );

        self::assertSame(['arn' => self::RULE_ARN, 'tags' => ['arco:app' => 'shop']], self::rule($mocks)->find($this->config()));
        self::assertSame(self::RULE_ARN, $mocks->params[1]['ResourceARN']);
    }

    public function test_find_returns_null_without_the_rule(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(EventBridgeException::class, 'DescribeRule', 'ResourceNotFoundException', 400));

        self::assertNull(self::rule($mocks)->find($this->config()));
    }
}
