<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception;
use Aws\CloudFormation\Exception\CloudFormationException;
use Aws\CommandInterface;
use Aws\EventBridge\Exception\EventBridgeException;
use Aws\Exception\AwsException;
use Aws\Iam\Exception\IamException;
use Aws\Lambda\Exception\LambdaException;
use Aws\LambdaWeb\Exception\LambdaWebException;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use GuzzleHttp\Promise\Create;
use GuzzleHttp\Promise\PromiseInterface;
use Multiapi\Arco\Aws\AwsClients;
use Psr\Http\Message\RequestInterface;

/**
 * A small stateful AWS for the event web mode deploy: answers by operation (not by call order), keeps the
 * classic functions, their versions and aliases, the HTTP APIs and the EventBridge rules it was asked to make,
 * and records every call. Unknown operations answer an empty result.
 */
final class FakeEventAws
{
    public const ACCOUNT = '111111111111';

    /** @var list<string> */
    public array $calls = [];
    /** @var list<array<string, mixed>> */
    public array $params = [];

    /** @var array<string, array{tags: array<string, string>, description: string, versions: int, alias: ?string, environment: array<string, string>, concurrency: ?int}> classic functions by name */
    public array $functions = [];
    /** @var array<string, array{tags: array<string, string>}> Web Functions by name */
    public array $webFunctions = [];
    /** @var array<string, array{id: string, tags: array<string, string>}> HTTP APIs by name */
    public array $apis = [];
    /** @var array<string, array{description: string, tags: array<string, string>}> EventBridge rules by name */
    public array $rules = [];
    /** @var array<string, string> role name => description; tags are shop/production */
    public array $roles = ['arco-shop-production' => 'Execution role managed by Arco'];

    /** the precheck answer: the runtime's 404 + not-served by default */
    public array $invokePayload = ['statusCode' => 404, 'headers' => ['x-arco-http' => 'not-served'], 'body' => ''];
    public ?string $invokeError = null;
    /** @var array<string, AwsException> thrown by these operations instead of answering */
    public array $failures = [];

    public function clients(): AwsClients
    {
        return new AwsClients(null, 'us-east-1', [
            'handler' => function (CommandInterface $command, RequestInterface $request): PromiseInterface {
                $name = $command->getName();
                $params = $command->toArray();
                $this->calls[] = $name;
                $this->params[] = $params;
                if (isset($this->failures[$name])) {
                    return Create::rejectionFor($this->failures[$name]);
                }
                try {
                    return Create::promiseFor($this->answer($name, $params, $request->getUri()->getHost()));
                } catch (AwsException $e) {
                    return Create::rejectionFor($e);
                }
            },
            'credentials' => false,
            'validate' => false,
            'retries' => 0,
        ]);
    }

    /** @return list<string> the calls that change something or run code (not Get, List, Describe, Head) */
    public function writes(): array
    {
        return array_values(array_filter($this->calls, fn (string $call) => ! preg_match('/^(Get|List|Describe|Head)/', $call)));
    }

    /** @return list<array<string, mixed>> the parameters of every call of $operation */
    public function paramsOf(string $operation): array
    {
        $out = [];
        foreach ($this->calls as $i => $call) {
            if ($call === $operation) {
                $out[] = $this->params[$i];
            }
        }
        return $out;
    }

    /** @param array<string, mixed> $params */
    private function answer(string $op, array $params, string $host): Result
    {
        // Lambda Web shares Lambda's host: its parameters are camelCase.
        $lambdaWeb = array_key_exists('functionName', $params) || array_key_exists('resource', $params);
        switch ($op) {
            case 'GetCallerIdentity':
                return new Result(['Account' => self::ACCOUNT]);
            case 'HeadObject':
                return new Result(['VersionId' => 'v1', 'ContentLength' => 3]);
            case 'PutObject':
                return new Result(['VersionId' => 'v1']);
            case 'ListObjectsV2':
                return new Result(['Contents' => []]);
            case 'GetResources':
                return new Result(['ResourceTagMappingList' => []]);
            case 'DescribeStacks':
                throw AwsMocks::error(CloudFormationException::class, $op, 'ValidationError', 400, 'Stack does not exist');
            case 'GetRole':
                $role = (string) $params['RoleName'];
                if (! isset($this->roles[$role])) {
                    throw AwsMocks::error(IamException::class, $op, 'NoSuchEntity', 404);
                }
                return new Result(['Role' => ['Arn' => "arn:aws:iam::111111111111:role/$role", 'Description' => $this->roles[$role], 'Tags' => [
                    ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production'], ['Key' => 'arco:region', 'Value' => 'us-east-1'],
                ]]]);
        }

        if ($lambdaWeb) {
            return $this->lambdaWeb($op, $params);
        }
        if (str_starts_with($host, 'events.')) {
            return $this->events($op, $params);
        }
        if (str_starts_with($host, 'apigateway.')) {
            return $this->api($op, $params);
        }
        if (str_starts_with($host, 'lambda.')) {
            return $this->lambda($op, $params);
        }
        return $this->empty($op);
    }

    /** Operations whose answer nothing reads: anything else is a call this fake does not know, and fails the test. */
    private const EMPTY_ANSWERS = [
        'HeadBucket', 'PutPublicAccessBlock', 'PutBucketPolicy', 'PutBucketVersioning', 'PutBucketLifecycleConfiguration', 'CopyObject', 'DeleteObjects',
        'CreateRole', 'PutRolePolicy', 'TagRole',
        'UpdateFunctionCode', 'TagResource', 'AddPermission', 'PutFunctionEventInvokeConfig', 'DeleteFunctionConcurrency', 'DeleteFunction',
        'RemoveTargets', 'CreateRoute', 'UpdateRoute', 'UpdateIntegration', 'CreateStage', 'UpdateStage', 'DeleteStage',
    ];

    private function empty(string $op): Result
    {
        if (! in_array($op, self::EMPTY_ANSWERS, true)) {
            throw new \LogicException("FakeEventAws does not answer $op.");
        }
        return new Result([]);
    }

    /** @param array<string, mixed> $params */
    private function lambdaWeb(string $op, array $params): Result
    {
        $name = (string) ($params['functionName'] ?? '');
        if ($op === 'ListTags') {
            $name = basename(str_replace(':', '/', (string) $params['resource']));
            return new Result(['tags' => $this->webFunctions[$name]['tags'] ?? []]);
        }
        if (! isset($this->webFunctions[$name])) {
            throw AwsMocks::error(LambdaWebException::class, $op, 'ResourceNotFoundException', 404);
        }
        return match ($op) {
            'GetWebFunction' => new Result(['functionName' => $name, 'functionArn' => "arn:aws:lambda:us-east-1:111111111111:web-function:$name", 'state' => 'Active']),
            default => throw AwsMocks::error(LambdaWebException::class, $op, 'ResourceNotFoundException', 404),
        };
    }

    /** @param array<string, mixed> $params */
    private function lambda(string $op, array $params): Result
    {
        $name = (string) ($params['FunctionName'] ?? '');
        if ($op === 'ListTags') {
            $name = basename(str_replace(':', '/', (string) $params['Resource']));
            return new Result(['Tags' => $this->functions[$name]['tags'] ?? []]);
        }
        if ($op === 'CreateFunction') {
            $this->functions[$name] = [
                'tags' => is_array($params['Tags'] ?? null) ? $params['Tags'] : [],
                'description' => (string) ($params['Description'] ?? ''),
                'versions' => 0,
                'alias' => null,
                'environment' => $params['Environment']['Variables'] ?? [],
                'concurrency' => null,
            ];
            return new Result(['State' => 'Pending']);
        }
        if (! isset($this->functions[$name])) {
            if (in_array($op, ['RemovePermission', 'GetPolicy', 'DeleteFunction', 'GetFunctionConcurrency', 'GetAlias', 'UpdateAlias', 'GetFunctionConfiguration'], true)) {
                throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
            }
            throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404, "no function $name");
        }
        $function = &$this->functions[$name];
        switch ($op) {
            case 'GetFunctionConfiguration':
                return new Result([
                    'FunctionName' => $name,
                    'FunctionArn' => "arn:aws:lambda:us-east-1:111111111111:function:$name",
                    'Description' => $function['description'],
                    'Runtime' => 'provided.al2023',
                    'State' => 'Active',
                    'LastUpdateStatus' => 'Successful',
                    'Environment' => ['Variables' => $function['environment']],
                ]);
            case 'UpdateFunctionConfiguration':
                if (isset($params['Environment']['Variables'])) {
                    $function['environment'] = $params['Environment']['Variables'];
                }
                return new Result([]);
            case 'PublishVersion':
                $function['versions']++;
                return new Result(['Version' => (string) $function['versions']]);
            case 'GetAlias':
                if ($function['alias'] === null) {
                    throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
                }
                return new Result(['FunctionVersion' => $function['alias']]);
            case 'UpdateAlias':
                if ($function['alias'] === null) {
                    throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
                }
                $function['alias'] = (string) $params['FunctionVersion'];
                return new Result([]);
            case 'DeleteAlias':
                if ($function['alias'] === null) {
                    throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
                }
                $function['alias'] = null;
                return new Result([]);
            case 'CreateAlias':
                $function['alias'] = (string) $params['FunctionVersion'];
                return new Result([]);
            case 'Invoke':
                if ($this->invokeError !== null) {
                    return new Result(['FunctionError' => 'Unhandled', 'Payload' => json_encode(['errorMessage' => $this->invokeError])]);
                }
                return new Result(['Payload' => json_encode($this->invokePayload)]);
            case 'GetPolicy':
                throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
            case 'RemovePermission':
                throw AwsMocks::error(LambdaException::class, $op, 'ResourceNotFoundException', 404);
            case 'PutFunctionConcurrency':
                $function['concurrency'] = (int) $params['ReservedConcurrentExecutions'];
                return new Result([]);
            case 'GetFunctionConcurrency':
                return new Result($function['concurrency'] === null ? [] : ['ReservedConcurrentExecutions' => $function['concurrency']]);
            case 'ListVersionsByFunction':
                return new Result(['Versions' => [['Version' => '$LATEST']]]);
        }
        return $this->empty($op);
    }

    /** @param array<string, mixed> $params */
    private function events(string $op, array $params): Result
    {
        $name = (string) ($params['Name'] ?? $params['Rule'] ?? '');
        switch ($op) {
            case 'DescribeRule':
                if (! isset($this->rules[$name])) {
                    throw AwsMocks::error(EventBridgeException::class, $op, 'ResourceNotFoundException', 400);
                }
                return new Result(['Name' => $name, 'Arn' => "arn:aws:events:us-east-1:111111111111:rule/$name", 'Description' => $this->rules[$name]['description']]);
            case 'ListTagsForResource':
                $name = basename((string) $params['ResourceARN']);
                $tags = $this->rules[$name]['tags'] ?? [];
                return new Result(['Tags' => array_map(fn (string $k, string $v) => ['Key' => $k, 'Value' => $v], array_keys($tags), array_values($tags))]);
            case 'PutRule':
                $tags = [];
                foreach ($params['Tags'] ?? [] as $tag) {
                    $tags[$tag['Key']] = $tag['Value'];
                }
                $this->rules[$name] ??= ['description' => (string) $params['Description'], 'tags' => $tags];
                return new Result(['RuleArn' => "arn:aws:events:us-east-1:111111111111:rule/$name"]);
            case 'PutTargets':
                return new Result(['FailedEntryCount' => 0, 'FailedEntries' => []]);
            case 'DeleteRule':
                unset($this->rules[$name]);
                return new Result([]);
        }
        return $this->empty($op);
    }

    /** @param array<string, mixed> $params */
    private function api(string $op, array $params): Result
    {
        switch ($op) {
            case 'GetApis':
                $items = [];
                foreach ($this->apis as $name => $api) {
                    $items[] = ['Name' => $name, 'ApiId' => $api['id'], 'ApiEndpoint' => "https://{$api['id']}.execute-api.us-east-1.amazonaws.com", 'Tags' => $api['tags']];
                }
                return new Result(['Items' => $items]);
            case 'CreateApi':
                $id = 'api' . (count($this->apis) + 1);
                $this->apis[(string) $params['Name']] = ['id' => $id, 'tags' => is_array($params['Tags'] ?? null) ? $params['Tags'] : []];
                return new Result(['ApiId' => $id, 'ApiEndpoint' => "https://$id.execute-api.us-east-1.amazonaws.com"]);
            case 'GetIntegrations':
            case 'GetRoutes':
                return new Result(['Items' => []]);
            case 'CreateIntegration':
                return new Result(['IntegrationId' => 'int1']);
            case 'GetStage':
                throw AwsMocks::error(ApiGatewayV2Exception::class, $op, 'NotFoundException', 404);
            case 'DeleteApi':
                foreach ($this->apis as $name => $api) {
                    if ($api['id'] === $params['ApiId']) {
                        unset($this->apis[$name]);
                    }
                }
                return new Result([]);
        }
        return $this->empty($op);
    }
}
