<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Result;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\FunctionDeploy;
use Multiapi\Arco\Deploy\LambdaFunction;
use Multiapi\Arco\Deploy\Sleeper;
use PHPUnit\Framework\TestCase;

final class LambdaFunctionTest extends TestCase
{
    private const CONSOLE = 'shop-production-console';
    private const WORKER = 'shop-production-queue-emails';
    private const LAYER_A = 'arn:aws:lambda:us-east-1:123456789012:layer:a:1';
    private const LAYER_B = 'arn:aws:lambda:us-east-1:123456789012:layer:b:1';

    private static function ready(): Result
    {
        return new Result(['State' => 'Active', 'LastUpdateStatus' => 'Successful']);
    }

    private static function busy(): Result
    {
        return new Result(['State' => 'Active', 'LastUpdateStatus' => 'InProgress']);
    }

    /** @return list<FunctionDeploy> the console and one worker, as AwsDeployer::prepare() hands them over */
    private static function requests(AwsMocks $mocks, Sleeper $sleeper): array
    {
        $lambda = $mocks->clients()->lambda();
        $console = new LambdaFunction($lambda, $sleeper);
        $worker = new LambdaFunction($lambda, $sleeper, 'deploy.worker_missing', 'deploy.worker_update_failed');
        $code = ['S3Bucket' => 'bucket', 'S3Key' => 'console.zip'];
        return [
            $console->request(self::CONSOLE, 'arco.console', $code, ['Timeout' => 900], []),
            $worker->request(self::WORKER, 'arco.worker', $code, ['Timeout' => 60], []),
        ];
    }

    /** @return list<string> "Operation FunctionName" per call */
    private static function trace(AwsMocks $mocks): array
    {
        return array_map(fn (string $operation, array $params) => $operation . ' ' . ($params['FunctionName'] ?? ''), $mocks->calls, $mocks->params);
    }

    public function test_functions_are_updated_together_phase_by_phase(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::ready(), self::ready(),                   // both exist
            self::ready(), self::busy(),                    // the worker is still busy before its code update
            self::ready(),                                  // ... then idle
            new Result([]), new Result([]),                 // UpdateFunctionCode console, worker
            self::busy(), self::busy(),                     // both apply their code together
            self::busy(), self::ready(),
            self::ready(),
            new Result([]), new Result([]),                 // UpdateFunctionConfiguration console, worker
            self::ready(), self::ready(),
            new Result(['Version' => '7']), new Result(['Version' => '3']),
        );
        $sleeper = AwsMocks::noSleep();

        $versions = LambdaFunction::deployAll($sleeper, self::requests($mocks, $sleeper));

        self::assertSame([self::CONSOLE => '7', self::WORKER => '3'], $versions);
        self::assertSame([
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::WORKER,
            'UpdateFunctionCode ' . self::CONSOLE, 'UpdateFunctionCode ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE,
            'UpdateFunctionConfiguration ' . self::CONSOLE, 'UpdateFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'PublishVersion ' . self::CONSOLE, 'PublishVersion ' . self::WORKER,
        ], self::trace($mocks), 'the second code update starts before the first one is ready');
        // One pause per round of polls, whatever the number of functions busy in it; each wait starts at 0.5 s.
        self::assertSame([500, 500, 500], $sleeper->naps);
        self::assertSame(0, $sleeper->slept);
        self::assertSame('', $mocks->params[12]['KMSKeyArn'], 'the configuration update still resets a removed KMS key');
        self::assertArrayNotHasKey('Layers', $mocks->params[12], 'a function without layers gets no Layers reset');
        self::assertSame(60, $mocks->params[13]['Timeout']);
    }

    public function test_a_new_function_is_created_alongside_an_updated_one(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404), // console missing
            self::ready(),                                  // the worker exists
            self::ready(),                                  // worker idle
            new Result(['State' => 'Pending']),             // CreateFunction console
            new Result([]),                                 // UpdateFunctionCode worker
            self::ready(), self::ready(),
            new Result([]),                                 // UpdateFunctionConfiguration worker only: the console was created with it
            self::ready(),
            new Result(['Version' => '1']), new Result(['Version' => '4']),
        );
        $sleeper = AwsMocks::noSleep();

        $versions = LambdaFunction::deployAll($sleeper, self::requests($mocks, $sleeper));

        self::assertSame([self::CONSOLE => '1', self::WORKER => '4'], $versions);
        self::assertSame([
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::WORKER,
            'CreateFunction ' . self::CONSOLE, 'UpdateFunctionCode ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'UpdateFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::WORKER,
            'PublishVersion ' . self::CONSOLE, 'PublishVersion ' . self::WORKER,
        ], self::trace($mocks));
        self::assertSame(0, $sleeper->slept);
    }

    public function test_a_failed_worker_is_named_and_nothing_is_published(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            self::ready(), self::ready(),
            self::ready(), self::ready(),
            new Result([]), new Result([]),                 // UpdateFunctionCode console, worker
            self::ready(),                                  // the console is fine
            new Result(['State' => 'Active', 'LastUpdateStatus' => 'Failed', 'LastUpdateStatusReason' => 'Unzipped size must be smaller than 262144000 bytes']),
        );
        $sleeper = AwsMocks::noSleep();

        try {
            LambdaFunction::deployAll($sleeper, self::requests($mocks, $sleeper));
            self::fail('A failed worker update must stop the deploy.');
        } catch (DeployException $e) {
            self::assertSame('deploy.worker_update_failed', $e->key);
            self::assertSame(self::WORKER, $e->params['function']);
            self::assertSame('Unzipped size must be smaller than 262144000 bytes', $e->params['reason']);
        }
        self::assertNotContains('UpdateFunctionConfiguration', $mocks->calls);
        self::assertNotContains('PublishVersion', $mocks->calls);
    }

    public function test_the_timeout_names_the_functions_still_busy(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(self::ready(), self::ready(), self::ready(), self::ready(), new Result([]), new Result([]));
        // 0.5 + 0.5 + 1 + 1 s, then 299 pauses of 2 s pass the 600 s deadline; the console is ready in the first round.
        $mocks->handler->append(self::ready(), self::busy());
        for ($round = 1; $round <= 303; $round++) {
            $mocks->handler->append(self::busy());
        }
        $sleeper = AwsMocks::noSleep();

        try {
            LambdaFunction::deployAll($sleeper, self::requests($mocks, $sleeper));
            self::fail('A function busy past the deadline must stop the deploy.');
        } catch (DeployException $e) {
            self::assertSame('deploy.timeout', $e->key);
            self::assertSame(['what' => self::WORKER], $e->params);
        }
        self::assertSame(601_000, $sleeper->sleptMs);
        self::assertSame([500, 500, 1000, 1000, 2000], array_slice($sleeper->naps, 0, 5), 'fast polls first, then every 2 s');
        self::assertCount(0, $mocks->handler);
    }

    /** @return array<string, mixed> what GetFunctionConfiguration returns for a function already set up with settings() */
    private static function configured(array $overrides = []): array
    {
        return [
            'State' => 'Active',
            'LastUpdateStatus' => 'Successful',
            'Role' => 'arn:aws:iam::123:role/shop-production',
            'Description' => 'Arco console function (Arco 1.2.3)',
            'MemorySize' => 1024,
            'EphemeralStorage' => ['Size' => 2048],
            'Timeout' => 900,
            'Environment' => ['Variables' => ['ARCO' => '1', 'ARCO_APP' => 'shop']],
            'VpcConfig' => ['SubnetIds' => [], 'SecurityGroupIds' => [], 'VpcId' => ''],
            'Layers' => [],
            ...$overrides,
        ];
    }

    /** @return array<string, mixed> the settings ConsoleFunction::settings() sends for that function */
    private static function settings(array $overrides = []): array
    {
        return [
            'Role' => 'arn:aws:iam::123:role/shop-production',
            'Description' => 'Arco console function (Arco 1.2.3)',
            'MemorySize' => 1024,
            'EphemeralStorage' => ['Size' => 2048],
            'Timeout' => 900,
            'Environment' => ['Variables' => ['ARCO_APP' => 'shop', 'ARCO' => '1']],
            ...$overrides,
        ];
    }

    public function test_a_configuration_already_in_place_is_not_sent_again(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(self::configured()),                 // the console already has these settings
            new Result(self::configured(['Timeout' => 30])), // the worker's timeout changed
            self::ready(), self::ready(),
            new Result([]), new Result([]),                 // UpdateFunctionCode console, worker
            self::ready(), self::ready(),
            new Result([]),                                 // UpdateFunctionConfiguration worker only
            self::ready(),                                  // only the worker is waited for
            new Result(['Version' => '8']), new Result(['Version' => '5']),
        );
        $sleeper = AwsMocks::noSleep();
        $lambda = $mocks->clients()->lambda();
        $code = ['S3Bucket' => 'bucket', 'S3Key' => 'console.zip'];
        $requests = [
            (new LambdaFunction($lambda, $sleeper))->request(self::CONSOLE, 'arco.console', $code, self::settings(), []),
            (new LambdaFunction($lambda, $sleeper))->request(self::WORKER, 'arco.worker', $code, self::settings(), []),
        ];

        $versions = LambdaFunction::deployAll($sleeper, $requests);

        self::assertSame([self::CONSOLE => '8', self::WORKER => '5'], $versions);
        self::assertSame([
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'UpdateFunctionCode ' . self::CONSOLE, 'UpdateFunctionCode ' . self::WORKER,
            'GetFunctionConfiguration ' . self::CONSOLE, 'GetFunctionConfiguration ' . self::WORKER,
            'UpdateFunctionConfiguration ' . self::WORKER,
            'GetFunctionConfiguration ' . self::WORKER,
            'PublishVersion ' . self::CONSOLE, 'PublishVersion ' . self::WORKER,
        ], self::trace($mocks));
    }

    public function test_layers_removed_from_arco_php_are_cleared_and_only_where_there_are_some(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(self::configured(['Layers' => [['Arn' => self::LAYER_A, 'CodeSize' => 10]]])), // the console still has a layer
            new Result(self::configured(['Timeout' => 30])),  // the worker has none, but its timeout changed
            self::ready(), self::ready(),
            new Result([]), new Result([]),                   // UpdateFunctionCode console, worker
            self::ready(), self::ready(),
            new Result([]), new Result([]),                   // UpdateFunctionConfiguration console, worker
            self::ready(), self::ready(),
            new Result(['Version' => '8']), new Result(['Version' => '5']),
        );
        $sleeper = AwsMocks::noSleep();
        $lambda = $mocks->clients()->lambda();
        $code = ['S3Bucket' => 'bucket', 'S3Key' => 'console.zip'];

        LambdaFunction::deployAll($sleeper, [
            (new LambdaFunction($lambda, $sleeper))->request(self::CONSOLE, 'arco.console', $code, self::settings(), []),
            (new LambdaFunction($lambda, $sleeper))->request(self::WORKER, 'arco.worker', $code, self::settings(), []),
        ]);

        self::assertSame(['UpdateFunctionConfiguration', 'UpdateFunctionConfiguration'], [$mocks->calls[8], $mocks->calls[9]]);
        self::assertSame([self::CONSOLE, []], [$mocks->params[8]['FunctionName'], $mocks->params[8]['Layers'] ?? null], 'an empty list takes the layers off');
        self::assertArrayNotHasKey('Layers', $mocks->params[9], 'a function without layers is not sent the reset');
    }

    public function test_layers_go_on_a_new_function(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404),
            new Result([]), self::ready(),                    // CreateFunction, then ready
            new Result(['Version' => '1']),
        );
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);

        LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], self::settings(['Layers' => [self::LAYER_A, self::LAYER_B]]), [])]);

        self::assertSame('CreateFunction', $mocks->calls[1]);
        self::assertSame([self::LAYER_A, self::LAYER_B], $mocks->params[1]['Layers']);
        self::assertSame(['arm64'], $mocks->params[1]['Architectures']);
    }

    private const RUNTIME_ARN = 'arn:aws:lambda:us-east-1:742779410713:runtime/arco-php-85';

    /** @return array<string, mixed> what ManagedRuntime::settings() adds */
    private static function managed(string $arn = self::RUNTIME_ARN, string $alias = 'c1'): array
    {
        return ['Runtime' => 'custom', 'RuntimeConfig' => ['RuntimeArn' => $arn, 'RuntimeAlias' => $alias]];
    }

    /**
     * Runs deployAll() for the console alone, whose configuration is $current.
     *
     * @param array<string, mixed> $current
     * @param array<string, mixed> $settings
     */
    private static function redeploy(array $current, array $settings, bool $updates): AwsMocks
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(...[
            new Result($current), self::ready(),
            new Result([]), self::ready(),
            ...($updates ? [new Result([]), self::ready()] : []),
            new Result(['Version' => '2']),
        ]);
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);
        LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], $settings, [])]);
        self::assertCount(0, $mocks->handler);
        return $mocks;
    }

    public function test_leaving_the_managed_runtime_puts_the_runtime_back(): void
    {
        $mocks = self::redeploy(self::configured(self::managed()), self::settings(), true);

        $update = $mocks->params[(int) array_search('UpdateFunctionConfiguration', $mocks->calls, true)];
        self::assertSame('provided.al2023', $update['Runtime']);
        self::assertArrayNotHasKey('RuntimeConfig', $update);
    }

    public function test_a_leftover_runtime_config_is_not_a_change(): void
    {
        // Lambda keeps (and ignores) RuntimeConfig on a function that went back to provided.al2023.
        $current = self::configured(['Runtime' => 'provided.al2023', 'RuntimeConfig' => self::managed()['RuntimeConfig']]);

        $mocks = self::redeploy($current, self::settings(), false);

        self::assertNotContains('UpdateFunctionConfiguration', $mocks->calls);
    }

    public function test_moving_to_the_managed_runtime_sends_it(): void
    {
        $mocks = self::redeploy(self::configured(['Runtime' => 'provided.al2023']), self::settings(self::managed()), true);

        $update = $mocks->params[(int) array_search('UpdateFunctionConfiguration', $mocks->calls, true)];
        self::assertSame('custom', $update['Runtime']);
        self::assertSame(self::managed()['RuntimeConfig'], $update['RuntimeConfig']);
    }

    public function test_a_new_managed_function_is_created_on_the_custom_runtime(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404),
            new Result([]), self::ready(),
            new Result(['Version' => '1']),
        );
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);

        LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], self::settings(self::managed()), [])]);

        self::assertSame('custom', $mocks->params[1]['Runtime']);
        self::assertSame(self::managed()['RuntimeConfig'], $mocks->params[1]['RuntimeConfig']);
        self::assertSame(['arm64'], $mocks->params[1]['Architectures']);
    }

    private const DENIED = 'User: arn:aws:sts::123:assumed-role/ci/x is not authorized to perform: lambda:AssociateRuntimeAlias on resource: arn:aws:lambda:us-east-1:742779410713:runtime/arco-php-85/alias/c1';

    /** @return iterable<string, array{list<mixed>}> */
    public static function deniedCalls(): iterable
    {
        yield 'CreateFunction' => [[
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404),
            AwsMocks::error(LambdaException::class, 'CreateFunction', 'AccessDeniedException', 403, self::DENIED),
        ]];
        yield 'UpdateFunctionConfiguration' => [[
            new Result(self::configured(['Runtime' => 'provided.al2023'])), self::ready(),
            new Result([]), self::ready(),
            AwsMocks::error(LambdaException::class, 'UpdateFunctionConfiguration', 'AccessDeniedException', 403, self::DENIED),
        ]];
    }

    /** @param list<mixed> $results */
    #[\PHPUnit\Framework\Attributes\DataProvider('deniedCalls')]
    public function test_a_denied_runtime_association_says_which_permission_is_missing(array $results): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(...$results);
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);

        try {
            LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], self::settings(self::managed()), [])]);
            self::fail('expected deploy.managed_runtime_denied');
        } catch (DeployException $e) {
            self::assertSame('deploy.managed_runtime_denied', $e->key);
            self::assertSame(['function' => self::CONSOLE, 'runtime' => self::RUNTIME_ARN . '/alias/c1'], $e->params);
            self::assertInstanceOf(LambdaException::class, $e->getPrevious());
        }
    }

    public function test_another_access_denied_is_left_as_it_is(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            AwsMocks::error(LambdaException::class, 'GetFunctionConfiguration', 'ResourceNotFoundException', 404),
            AwsMocks::error(LambdaException::class, 'CreateFunction', 'AccessDeniedException', 403, 'not authorized to perform: lambda:CreateFunction'),
        );
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);

        $this->expectException(LambdaException::class);
        LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], self::settings(self::managed()), [])]);
    }

    public function test_a_role_just_created_always_gets_the_configuration(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result(self::configured()), self::ready(),
            new Result([]), self::ready(),
            new Result([]), self::ready(),
            new Result(['Version' => '2']),
        );
        $sleeper = AwsMocks::noSleep();
        $function = new LambdaFunction($mocks->clients()->lambda(), $sleeper);

        $version = LambdaFunction::deployAll($sleeper, [$function->request(self::CONSOLE, 'arco.console', ['S3Bucket' => 'b', 'S3Key' => 'k'], self::settings(), [], roleJustCreated: true)]);

        self::assertSame([self::CONSOLE => '2'], $version);
        self::assertContains('UpdateFunctionConfiguration', $mocks->calls, 'a recreated role of the same name gets sent again');
    }

    /** @return iterable<string, array{array<string, mixed>, array<string, mixed>, bool}> */
    public static function configurations(): iterable
    {
        yield 'managed, in place' => [self::configured(self::managed()), self::settings(self::managed()), true];
        yield 'managed, on provided.al2023' => [self::configured(['Runtime' => 'provided.al2023']), self::settings(self::managed()), false];
        yield 'managed, another runtime ARN' => [self::configured(self::managed(self::RUNTIME_ARN . '0')), self::settings(self::managed()), false];
        yield 'managed, another alias' => [self::configured(self::managed(alias: 'c0')), self::settings(self::managed()), false];
        yield 'managed removed' => [self::configured(self::managed()), self::settings(), false];
        yield 'managed removed earlier, RuntimeConfig left behind' => [self::configured(['Runtime' => 'provided.al2023', 'RuntimeConfig' => self::managed()['RuntimeConfig']]), self::settings(), true];
        yield 'same settings, variables in another order' => [self::configured(), self::settings(), true];
        yield 'a variable changed' => [self::configured(), self::settings(['Environment' => ['Variables' => ['ARCO' => '1', 'ARCO_APP' => 'other']]]), false];
        yield 'a variable added' => [self::configured(), self::settings(['Environment' => ['Variables' => ['ARCO' => '1', 'ARCO_APP' => 'shop', 'NEW' => 'x']]]), false];
        yield 'a variable removed' => [self::configured(), self::settings(['Environment' => ['Variables' => ['ARCO' => '1']]]), false];
        yield 'no variables on either side' => [self::configured(['Environment' => null]), self::settings(['Environment' => ['Variables' => []]]), true];
        yield 'variables Lambda could not decrypt' => [self::configured(['Environment' => ['Error' => ['ErrorCode' => 'KMSAccessDeniedException']]]), self::settings(['Environment' => ['Variables' => []]]), false];
        yield 'memory' => [self::configured(), self::settings(['MemorySize' => 2048]), false];
        yield 'timeout' => [self::configured(), self::settings(['Timeout' => 60]), false];
        yield 'role' => [self::configured(), self::settings(['Role' => 'arn:aws:iam::123:role/other']), false];
        yield 'description (a new Arco version)' => [self::configured(), self::settings(['Description' => 'Arco console function (Arco 1.2.4)']), false];
        yield 'ephemeral storage' => [self::configured(), self::settings(['EphemeralStorage' => ['Size' => 4096]]), false];
        yield 'a KMS key removed from arco.php' => [self::configured(['KMSKeyArn' => 'arn:aws:kms:us-east-1:123:key/a']), self::settings(), false];
        yield 'the same KMS key' => [self::configured(['KMSKeyArn' => 'arn:aws:kms:us-east-1:123:key/a']), self::settings(['KMSKeyArn' => 'arn:aws:kms:us-east-1:123:key/a']), true];
        yield 'a KMS key added' => [self::configured(), self::settings(['KMSKeyArn' => 'arn:aws:kms:us-east-1:123:key/a']), false];
        yield 'the same VPC, listed in another order' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-b', 'subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1', 'Ipv6AllowedForDualStack' => false]]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a', 'subnet-b'], 'SecurityGroupIds' => ['sg-1']]]),
            true,
        ];
        yield 'the same VPC with ipv6 off, reported off' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1', 'Ipv6AllowedForDualStack' => false]]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'Ipv6AllowedForDualStack' => false]]),
            true,
        ];
        yield 'ipv6 off, a function that does not report the flag' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1']]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'Ipv6AllowedForDualStack' => false]]),
            true,
        ];
        yield 'ipv6 turned on' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1', 'Ipv6AllowedForDualStack' => false]]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'Ipv6AllowedForDualStack' => true]]),
            false,
        ];
        yield 'ipv6 turned off' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1', 'Ipv6AllowedForDualStack' => true]]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'Ipv6AllowedForDualStack' => false]]),
            false,
        ];
        yield 'ipv6 on, already on' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1', 'Ipv6AllowedForDualStack' => true]]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'Ipv6AllowedForDualStack' => true]]),
            true,
        ];
        yield 'another subnet' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1']]),
            self::settings(['VpcConfig' => ['SubnetIds' => ['subnet-a', 'subnet-b'], 'SecurityGroupIds' => ['sg-1']]]),
            false,
        ];
        yield 'leaving the VPC' => [
            self::configured(['VpcConfig' => ['SubnetIds' => ['subnet-a'], 'SecurityGroupIds' => ['sg-1'], 'VpcId' => 'vpc-1']]),
            self::settings(['VpcConfig' => ['SubnetIds' => [], 'SecurityGroupIds' => []]]),
            false,
        ];
        yield 'already out of the VPC' => [self::configured(['VpcConfig' => null]), self::settings(['VpcConfig' => ['SubnetIds' => [], 'SecurityGroupIds' => []]]), true];
        yield 'a setting the comparison does not know' => [self::configured(), self::settings(['TracingConfig' => ['Mode' => 'Active']]), false];
        yield 'the same layers' => [self::configured(['Layers' => [['Arn' => self::LAYER_A, 'CodeSize' => 10], ['Arn' => self::LAYER_B, 'CodeSize' => 20]]]), self::settings(['Layers' => [self::LAYER_A, self::LAYER_B]]), true];
        yield 'layers in another order' => [self::configured(['Layers' => [['Arn' => self::LAYER_B], ['Arn' => self::LAYER_A]]]), self::settings(['Layers' => [self::LAYER_A, self::LAYER_B]]), false];
        yield 'a layer added' => [self::configured(), self::settings(['Layers' => [self::LAYER_A]]), false];
        yield 'layers removed from arco.php' => [self::configured(['Layers' => [['Arn' => self::LAYER_A]]]), self::settings(), false];
        yield 'another version of a layer' => [self::configured(['Layers' => [['Arn' => self::LAYER_A]]]), self::settings(['Layers' => [substr(self::LAYER_A, 0, -1) . '2']]), false];
        yield 'a missing field' => [self::configured(['MemorySize' => null]), self::settings(), false];
    }

    /**
     * @param array<string, mixed> $current
     * @param array<string, mixed> $settings
     */
    #[\PHPUnit\Framework\Attributes\DataProvider('configurations')]
    public function test_which_configurations_are_already_in_place(array $current, array $settings, bool $matches): void
    {
        self::assertSame($matches, LambdaFunction::configured(array_filter($current, fn ($value) => $value !== null), $settings));
    }
}
