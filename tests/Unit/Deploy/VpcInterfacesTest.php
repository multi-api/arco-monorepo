<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Result;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\VpcInterfaces;
use PHPUnit\Framework\TestCase;

final class VpcInterfacesTest extends TestCase
{
    private function config(): AppConfig
    {
        return ConfigResolver::resolve(App::make('shop')->region('us-east-1')->http('usage', routes: ['/u'])->environment('production')->toArray(), 'production');
    }

    public function test_named_looks_for_the_console_workers_and_http_functions(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['NetworkInterfaces' => [['NetworkInterfaceId' => 'eni-2'], ['NetworkInterfaceId' => 'eni-1']]]));
        $clients = $mocks->clients();

        $ids = (new VpcInterfaces($clients->ec2(), $clients->lambda(), AwsMocks::noSleep()))->named($this->config());

        self::assertSame(['eni-1', 'eni-2'], $ids);
        self::assertSame(
            [['Name' => 'description', 'Values' => ['AWS Lambda VPC ENI-shop-production-console*', 'AWS Lambda VPC ENI-shop-production-queue-*', 'AWS Lambda VPC ENI-shop-production-http-*']]],
            $mocks->params[0]['Filters'],
        );
        self::assertSame('shop-production-console, shop-production-queue-*, shop-production-http-*', VpcInterfaces::functions($this->config()));
    }

    public function test_an_interface_only_this_environments_http_function_uses_is_waited_for(): void
    {
        $mocks = new AwsMocks();
        $net = ['subnets' => ['subnet-1'], 'groups' => ['sg-1']];
        $mocks->handler->append(
            new Result(['NetworkInterfaces' => [['NetworkInterfaceId' => 'eni-1', 'SubnetId' => 'subnet-1', 'Groups' => [['GroupId' => 'sg-1']]]]]),
            new Result(['Functions' => [
                ['FunctionName' => 'shop-production-http-usage', 'VpcConfig' => ['SubnetIds' => ['subnet-1'], 'SecurityGroupIds' => ['sg-1']]],
                ['FunctionName' => 'shop-production-console', 'VpcConfig' => ['SubnetIds' => ['subnet-1'], 'SecurityGroupIds' => ['sg-1']]],
                ['FunctionName' => 'other-function', 'VpcConfig' => ['SubnetIds' => ['subnet-9'], 'SecurityGroupIds' => ['sg-1']]],
            ]]),
            new Result(['NetworkInterfaces' => []]),
        );
        $clients = $mocks->clients();

        $left = (new VpcInterfaces($clients->ec2(), $clients->lambda(), AwsMocks::noSleep()))->waitGone($this->config(), [$net]);

        // Its own HTTP function and console do not count as "others": the interface is waited for (a third lookup), not dropped.
        self::assertSame([], $left);
        self::assertSame(['DescribeNetworkInterfaces', 'ListFunctions', 'DescribeNetworkInterfaces'], $mocks->calls);
    }

    public function test_event_mode_counts_the_web_function_as_the_environments(): void
    {
        $config = ConfigResolver::resolve(App::make('shop')->region('us-east-1')->web('event')->environment('production')->toArray(), 'production');
        $mocks = new AwsMocks();
        $net = ['subnets' => ['subnet-1'], 'groups' => ['sg-1']];
        $mocks->handler->append(
            new Result(['NetworkInterfaces' => []]),
            new Result(['NetworkInterfaces' => [['NetworkInterfaceId' => 'eni-1', 'SubnetId' => 'subnet-1', 'Groups' => [['GroupId' => 'sg-1']]]]]),
            new Result(['Functions' => [['FunctionName' => 'shop-production-web', 'VpcConfig' => ['SubnetIds' => ['subnet-1'], 'SecurityGroupIds' => ['sg-1']]]]]),
            new Result(['NetworkInterfaces' => []]),
        );
        $clients = $mocks->clients();
        $interfaces = new VpcInterfaces($clients->ec2(), $clients->lambda(), AwsMocks::noSleep());

        $interfaces->named($config);
        self::assertContains('AWS Lambda VPC ENI-shop-production-web*', $mocks->params[0]['Filters'][0]['Values']);
        self::assertStringEndsWith(', shop-production-web', VpcInterfaces::functions($config));
        // Its own web function is not one of the "others": the interface is waited for.
        self::assertSame([], $interfaces->waitGone($config, [$net]));
        self::assertSame(['DescribeNetworkInterfaces', 'DescribeNetworkInterfaces', 'ListFunctions', 'DescribeNetworkInterfaces'], $mocks->calls);
    }
}
