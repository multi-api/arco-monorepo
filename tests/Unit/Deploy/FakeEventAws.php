<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\ApiGateway\Exception\ApiGatewayException;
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
    /**
     * @var array<string, array{tags: array<string, string>, policy?: list<array<string, mixed>>|null}> Web Functions by name; `policy`
     *      the statements of its resource-based policy (none when missing or null)
     */
    public array $webFunctions = [];
    /** @var array<string, array{tags: array<string, string>, objects: array<string, string>, policy: ?string}> assets buckets (names with -assets-) */
    public array $buckets = [];
    /** @var array<string, array{status: string, tags: array<string, string>, template: ?string}> CloudFormation stacks by name */
    public array $stacks = [];
    /** @var array<string, array{template: string, executed: bool}> the change set of each stack */
    public array $changeSets = [];
    /** the status GetDistribution answers */
    public string $distributionStatus = 'Deployed';
    /** @var array<string, array{id: string, tags: array<string, string>}> HTTP APIs by name */
    public array $apis = [];
    /** @var array<string, array{id: string, tags: array<string, string>}> REST APIs by name */
    public array $restApis = [];
    /** @var array<string, array{description: string, tags: array<string, string>}> EventBridge rules by name */
    public array $rules = [];
    /** @var array<string, string> role name => description; tags are shop/production */
    public array $roles = ['arco-shop-production' => 'Execution role managed by Arco'];

    /** the precheck answer: the runtime's 404 + not-served by default */
    public array $invokePayload = ['statusCode' => 404, 'headers' => ['x-arco-http' => 'not-served'], 'body' => ''];
    public ?string $invokeError = null;
    /** DeleteObjects on an assets bucket deletes nothing (an object lock, say) */
    public bool $stuckObjects = false;
    /** @var array<string, AwsException> thrown by these operations instead of answering */
    public array $failures = [];

    /** @var array<string, array{name: string, items: list<string>, comment: string}> CloudFront key groups by id */
    public array $keyGroups = [];
    /** @var array<string, string> CloudFront public keys: id => CreatedTime */
    public array $publicKeys = [];
    /** @var array<string, string> SSM parameters: name => LastModifiedDate */
    public array $parameters = [];
    /** @var array<string, array{exists: bool, policy: ?string}> storage buckets this fake answers for (HeadBucket, the bucket policy) */
    public array $storage = [];

    /** Web Function ARNs as AWS writes them (web-function/<name>), which CloudFrontAccess checks; this fake's default is web-function:<name> */
    public bool $slashWebArns = false;

    /** the ApiEndpoint the fake API Gateway hands out (sprintf with the API id and the region); an emulator's has a port */
    public string $apiEndpointFormat = 'https://%s.execute-api.%s.amazonaws.com';

    /** the deploy region; sa-west-1 has no Lambda Web Functions */
    public string $region = 'us-east-1';

    public function clients(): AwsClients
    {
        return new AwsClients(null, $this->region, [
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
        $lambdaWeb = array_key_exists('functionName', $params) || array_key_exists('resource', $params) || array_key_exists('resourceArn', $params);
        // Before the generic GetResources (tagging): a REST API's resources share the operation name.
        if (str_starts_with($host, 'apigateway.') && array_key_exists('restApiId', $params)) {
            return $this->restApi($op, $params);
        }
        if (is_string($params['Bucket'] ?? null) && str_contains($params['Bucket'], '-assets-')) {
            return $this->assets($op, $params);
        }
        if (is_string($params['Bucket'] ?? null) && isset($this->storage[$params['Bucket']])) {
            return $this->storageBucket($op, $params);
        }
        if (str_starts_with($host, 'cloudfront.') && $op !== 'GetDistribution') {
            return $this->cloudFrontKeys($op, $params);
        }
        if (str_starts_with($host, 'ssm.')) {
            return $this->ssm($op, $params);
        }
        if (str_starts_with($host, 'cloudformation.')) {
            return $this->cloudFormation($op, $params);
        }
        if (str_starts_with($host, 'acm.') && $op === 'ListCertificates') {
            return new Result(['CertificateSummaryList' => []]);
        }
        if (str_starts_with($host, 'acm.') && $op === 'DescribeCertificate') {
            return new Result(['Certificate' => ['CertificateArn' => (string) $params['CertificateArn'], 'DomainName' => 'shop.example.com', 'SubjectAlternativeNames' => ['shop.example.com'], 'Status' => 'ISSUED', 'Type' => 'AMAZON_ISSUED', 'KeyAlgorithm' => 'RSA-2048']]);
        }
        if (str_starts_with($host, 'cloudfront.') && $op === 'GetDistribution') {
            return new Result(['Distribution' => ['Id' => (string) $params['Id'], 'Status' => $this->distributionStatus]]);
        }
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
                // The functions lookup (TaggedFunctions::names()) sees the classic functions tagged as asked; the
                // whole-environment listing sees nothing.
                if (($params['ResourceTypeFilters'] ?? null) !== ['lambda:function']) {
                    return new Result(['ResourceTagMappingList' => []]);
                }
                $mappings = [];
                foreach ($this->functions as $name => $function) {
                    $matches = true;
                    foreach ($params['TagFilters'] ?? [] as $filter) {
                        $value = $function['tags'][$filter['Key']] ?? null;
                        $matches = $matches && $value !== null && (! isset($filter['Values']) || in_array($value, $filter['Values'], true));
                    }
                    if ($matches) {
                        $mappings[] = ['ResourceARN' => "arn:aws:lambda:{$this->region}:111111111111:function:$name", 'Tags' => []];
                    }
                }
                return new Result(['ResourceTagMappingList' => $mappings]);
            case 'DeleteRole':
                unset($this->roles[(string) $params['RoleName']]);
                return new Result([]);
            case 'GetGroupQuery':
                throw AwsMocks::error(\Aws\ResourceGroups\Exception\ResourceGroupsException::class, $op, 'NotFoundException', 404);
            case 'DescribeVpcEndpoints':
                return new Result(['VpcEndpoints' => []]);
            case 'CreateRole':
                return new Result(['Role' => ['Arn' => 'arn:aws:iam::111111111111:role/' . (string) $params['RoleName']]]);
            case 'GetRole':
                $role = (string) $params['RoleName'];
                if (! isset($this->roles[$role])) {
                    throw AwsMocks::error(IamException::class, $op, 'NoSuchEntity', 404);
                }
                return new Result(['Role' => ['Arn' => "arn:aws:iam::111111111111:role/$role", 'Description' => $this->roles[$role], 'Tags' => [
                    ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production'], ['Key' => 'arco:region', 'Value' => $this->region],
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
        'PutRolePolicy', 'TagRole', 'DeleteRolePolicy',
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
        if (isset($params['resourceArn'])) {
            $name = basename(str_replace(':', '/', (string) $params['resourceArn']));
        }
        if (! isset($this->webFunctions[$name])) {
            throw AwsMocks::error(LambdaWebException::class, $op, 'ResourceNotFoundException', 404);
        }
        $arn = 'arn:aws:lambda:us-east-1:111111111111:web-function' . ($this->slashWebArns ? '/' : ':') . $name;
        switch ($op) {
            case 'GetWebFunction':
                return new Result(['functionName' => $name, 'functionArn' => $arn, 'state' => 'Active']);
            case 'GetWebFunctionEndpoint':
                return new Result([
                    'functionArn' => $arn, 'endpointArn' => "$arn/endpoint/default", 'authType' => 'IamAuth', 'state' => 'Active', 'updateStatus' => 'Successful',
                    'domainName' => 'abc.lambda-web.us-east-1.on.aws', 'revisionWeights' => [['revisionId' => 'rev-1', 'weight' => 100]],
                ]);
            case 'GetWebFunctionRevision':
                return new Result(['revisionId' => (string) $params['revisionId'], 'description' => 'Deployed by Arco', 'serviceConfig' => []]);
            case 'GetResourcePolicy':
                $policy = $this->webFunctions[$name]['policy'] ?? null;
                if ($policy === null) {
                    throw AwsMocks::error(LambdaWebException::class, $op, 'ResourceNotFoundException', 404);
                }
                return new Result(['policy' => json_encode(['Version' => '2012-10-17', 'Statement' => $policy]), 'revisionId' => '0a1b2c3d-1111-2222-3333-444455556666']);
            case 'PutResourcePolicy':
                $this->webFunctions[$name]['policy'] = json_decode((string) $params['policy'], true)['Statement'];
                return new Result([]);
            case 'DeleteResourcePolicy':
                $this->webFunctions[$name]['policy'] = null;
                return new Result([]);
            case 'DeleteWebFunction':
                unset($this->webFunctions[$name]);
                return new Result([]);
        }
        throw AwsMocks::error(LambdaWebException::class, $op, 'ResourceNotFoundException', 404);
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
                    'FunctionArn' => "arn:aws:lambda:{$this->region}:111111111111:function:$name",
                    'Description' => $function['description'],
                    'Runtime' => 'provided.al2023',
                    'State' => 'Active',
                    'LastUpdateStatus' => 'Successful',
                    'Environment' => ['Variables' => $function['environment']],
                    'VpcConfig' => ['SubnetIds' => $function['subnets'] ?? [], 'SecurityGroupIds' => []],
                ]);
            case 'UpdateFunctionConfiguration':
                if (isset($params['Environment']['Variables'])) {
                    $function['environment'] = $params['Environment']['Variables'];
                }
                if (isset($params['VpcConfig'])) {
                    $function['subnets'] = $params['VpcConfig']['SubnetIds'];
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
            case 'DeleteFunction':
                if (! isset($params['Qualifier'])) {
                    unset($this->functions[$name]);
                }
                return new Result([]);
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
                return new Result(['Name' => $name, 'Arn' => "arn:aws:events:{$this->region}:111111111111:rule/$name", 'Description' => $this->rules[$name]['description']]);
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
                return new Result(['RuleArn' => "arn:aws:events:{$this->region}:111111111111:rule/$name"]);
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
        if (array_key_exists('restApiId', $params) || in_array($op, ['GetRestApis', 'CreateRestApi'], true)) {
            return $this->restApi($op, $params);
        }
        switch ($op) {
            case 'GetApis':
                $items = [];
                foreach ($this->apis as $name => $api) {
                    $items[] = ['Name' => $name, 'ApiId' => $api['id'], 'ApiEndpoint' => sprintf($this->apiEndpointFormat, $api['id'], $this->region), 'Tags' => $api['tags']];
                }
                return new Result(['Items' => $items]);
            case 'CreateApi':
                $id = 'api' . (count($this->apis) + 1);
                $this->apis[(string) $params['Name']] = ['id' => $id, 'tags' => is_array($params['Tags'] ?? null) ? $params['Tags'] : []];
                return new Result(['ApiId' => $id, 'ApiEndpoint' => sprintf($this->apiEndpointFormat, $id, $this->region)]);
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

    /**
     * API Gateway REST APIs (v1, `api: 'rest'`): kept in $restApis by name; resources, methods and stages answer as for
     * a new API (root only, no methods, the stage without settings).
     *
     * @param array<string, mixed> $params
     */
    private function restApi(string $op, array $params): Result
    {
        switch ($op) {
            case 'GetRestApis':
                $items = [];
                foreach ($this->restApis as $name => $api) {
                    $items[] = ['name' => $name, 'id' => $api['id'], 'tags' => $api['tags']];
                }
                return new Result(['items' => $items]);
            case 'CreateRestApi':
                $id = 'rest' . (count($this->restApis) + 1);
                $this->restApis[(string) $params['name']] = ['id' => $id, 'tags' => is_array($params['tags'] ?? null) ? $params['tags'] : []];
                return new Result(['id' => $id, 'binaryMediaTypes' => $params['binaryMediaTypes'] ?? []]);
            case 'GetRestApi':
                return new Result(['id' => $params['restApiId'], 'binaryMediaTypes' => ['*/*']]);
            case 'GetResources':
                return new Result(['items' => [['id' => 'root', 'path' => '/']]]);
            case 'CreateResource':
                return new Result(['id' => 'proxy', 'path' => '/{proxy+}']);
            case 'GetMethod':
                throw AwsMocks::error(ApiGatewayException::class, $op, 'NotFoundException', 404);
            case 'GetStage':
                return new Result(['stageName' => 'live', 'methodSettings' => []]);
            case 'PutMethod':
            case 'PutIntegration':
            case 'CreateDeployment':
            case 'UpdateStage':
            case 'UpdateRestApi':
            case 'TagResource':
                return new Result([]);
            case 'DeleteRestApi':
                foreach ($this->restApis as $name => $api) {
                    if ($api['id'] === $params['restApiId']) {
                        unset($this->restApis[$name]);
                    }
                }
                return new Result([]);
        }
        return $this->empty($op);
    }

    /** @param array<string, mixed> $params */
    private function assets(string $op, array $params): Result
    {
        $name = (string) $params['Bucket'];
        $key = (string) ($params['Key'] ?? '');
        if ($op === 'CreateBucket') {
            $this->buckets[$name] = ['tags' => [], 'objects' => [], 'policy' => null];
            return new Result([]);
        }
        if (! isset($this->buckets[$name])) {
            throw AwsMocks::error(S3Exception::class, $op, 'NotFound', 404);
        }
        $bucket = &$this->buckets[$name];
        switch ($op) {
            case 'HeadBucket':
            case 'PutPublicAccessBlock':
            case 'PutBucketEncryption':
                return new Result([]);
            case 'GetBucketTagging':
                if ($bucket['tags'] === []) {
                    throw AwsMocks::error(S3Exception::class, $op, 'NoSuchTagSet', 404);
                }
                return new Result(['TagSet' => array_map(fn (string $k, string $v) => ['Key' => $k, 'Value' => $v], array_keys($bucket['tags']), array_values($bucket['tags']))]);
            case 'PutBucketTagging':
                $bucket['tags'] = [];
                foreach ($params['Tagging']['TagSet'] as $tag) {
                    $bucket['tags'][$tag['Key']] = $tag['Value'];
                }
                return new Result([]);
            case 'PutBucketPolicy':
                $bucket['policy'] = (string) $params['Policy'];
                return new Result([]);
            case 'HeadObject':
                if (! isset($bucket['objects'][$key])) {
                    throw AwsMocks::error(S3Exception::class, $op, 'NotFound', 404);
                }
                return new Result(['ETag' => '"' . md5($bucket['objects'][$key]) . '"']);
            case 'PutObject':
                $bucket['objects'][$key] = (string) $params['Body'];
                return new Result([]);
            case 'GetObject':
                if (! isset($bucket['objects'][$key])) {
                    throw AwsMocks::error(S3Exception::class, $op, 'NoSuchKey', 404);
                }
                return new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor($bucket['objects'][$key])]);
            case 'ListObjectsV2':
                return new Result(['Contents' => array_map(fn (string $k) => ['Key' => $k, 'ETag' => '"' . md5($bucket['objects'][$k]) . '"'], array_map('strval', array_keys($bucket['objects']))), 'IsTruncated' => false]);
            case 'ListObjectVersions':
                return new Result(['Versions' => array_map(fn (string $k) => ['Key' => $k, 'VersionId' => 'null'], array_map('strval', array_keys($bucket['objects']))), 'IsTruncated' => false]);
            case 'DeleteObjects':
                foreach ($this->stuckObjects ? [] : $params['Delete']['Objects'] as $object) {
                    unset($bucket['objects'][$object['Key']]);
                }
                return new Result([]);
            case 'DeleteBucket':
                unset($this->buckets[$name]);
                return new Result([]);
        }
        throw new \LogicException("FakeEventAws does not answer $op on an assets bucket.");
    }

    /** @param array<string, mixed> $params */
    private function storageBucket(string $op, array $params): Result
    {
        $name = (string) $params['Bucket'];
        $bucket = &$this->storage[$name];
        switch ($op) {
            case 'HeadBucket':
                if (! $bucket['exists']) {
                    throw AwsMocks::error(S3Exception::class, $op, 'NotFound', 404);
                }
                return new Result([]);
            case 'GetBucketPolicy':
                if ($bucket['policy'] === null) {
                    throw AwsMocks::error(S3Exception::class, $op, 'NoSuchBucketPolicy', 404);
                }
                // A blob in the real SDK: a stream, not a string.
                return new Result(['Policy' => \GuzzleHttp\Psr7\Utils::streamFor($bucket['policy'])]);
            case 'PutBucketPolicy':
                $bucket['policy'] = (string) $params['Policy'];
                return new Result([]);
            case 'DeleteBucketPolicy':
                $bucket['policy'] = null;
                return new Result([]);
        }
        throw new \LogicException("FakeEventAws does not answer $op on a storage bucket.");
    }

    /** @param array<string, mixed> $params */
    private function cloudFrontKeys(string $op, array $params): Result
    {
        $missing = static fn () => AwsMocks::error(\Aws\CloudFront\Exception\CloudFrontException::class, $op, 'NoSuchResource', 404);
        switch ($op) {
            case 'ListKeyGroups':
                $items = [];
                foreach ($this->keyGroups as $id => $group) {
                    $items[] = ['KeyGroup' => ['Id' => $id, 'KeyGroupConfig' => ['Name' => $group['name'], 'Items' => $group['items'], 'Comment' => $group['comment']]]];
                }
                return new Result(['KeyGroupList' => ['Quantity' => count($items), 'Items' => $items]]);
            case 'GetKeyGroup':
                $group = $this->keyGroups[(string) $params['Id']] ?? throw $missing();
                return new Result(['KeyGroup' => ['Id' => (string) $params['Id'], 'KeyGroupConfig' => ['Name' => $group['name'], 'Items' => $group['items'], 'Comment' => $group['comment']]], 'ETag' => 'EG']);
            case 'ListPublicKeys':
                $items = [];
                foreach ($this->publicKeys as $id => $created) {
                    $items[] = ['Id' => $id, 'Name' => "key-$id", 'CreatedTime' => new \DateTimeImmutable($created)];
                }
                return new Result(['PublicKeyList' => ['Quantity' => count($items), 'Items' => $items]]);
            case 'CreatePublicKey':
                $id = 'K' . (count($this->publicKeys) + 1);
                $this->publicKeys[$id] = '2026-12-14T12:00:00Z';
                return new Result(['PublicKey' => ['Id' => $id], 'ETag' => 'EK']);
            case 'CreateKeyGroup':
                $id = 'G' . (count($this->keyGroups) + 1);
                $config = $params['KeyGroupConfig'];
                $this->keyGroups[$id] = ['name' => (string) $config['Name'], 'items' => array_values($config['Items']), 'comment' => (string) ($config['Comment'] ?? '')];
                return new Result(['KeyGroup' => ['Id' => $id], 'ETag' => 'EG']);
            case 'DeleteKeyGroup':
                if (! isset($this->keyGroups[(string) $params['Id']])) {
                    throw $missing();
                }
                unset($this->keyGroups[(string) $params['Id']]);
                return new Result([]);
            case 'GetPublicKey':
                if (! isset($this->publicKeys[(string) $params['Id']])) {
                    throw $missing();
                }
                return new Result(['PublicKey' => ['Id' => (string) $params['Id']], 'ETag' => 'EK']);
            case 'DeletePublicKey':
                if (! isset($this->publicKeys[(string) $params['Id']])) {
                    throw $missing();
                }
                unset($this->publicKeys[(string) $params['Id']]);
                return new Result([]);
        }
        throw new \LogicException("FakeEventAws does not answer CloudFront $op.");
    }

    /** @param array<string, mixed> $params */
    private function ssm(string $op, array $params): Result
    {
        switch ($op) {
            case 'DescribeParameters':
                $name = (string) $params['ParameterFilters'][0]['Values'][0];
                return new Result(['Parameters' => isset($this->parameters[$name]) ? [['Name' => $name, 'Type' => 'SecureString', 'LastModifiedDate' => new \DateTimeImmutable($this->parameters[$name])]] : []]);
            case 'PutParameter':
                $this->parameters[(string) $params['Name']] = '2026-12-14T12:00:01Z';
                return new Result(['Version' => 1]);
            case 'AddTagsToResource':
                return new Result([]);
            case 'DeleteParameter':
                if (! isset($this->parameters[(string) $params['Name']])) {
                    throw AwsMocks::error(\Aws\Ssm\Exception\SsmException::class, $op, 'ParameterNotFound', 400);
                }
                unset($this->parameters[(string) $params['Name']]);
                return new Result([]);
        }
        throw new \LogicException("FakeEventAws does not answer SSM $op.");
    }

    /** @param array<string, mixed> $params */
    private function cloudFormation(string $op, array $params): Result
    {
        $name = (string) ($params['StackName'] ?? '');
        switch ($op) {
            case 'DescribeStacks':
                if (! isset($this->stacks[$name])) {
                    throw AwsMocks::error(CloudFormationException::class, $op, 'ValidationError', 400, 'Stack does not exist');
                }
                $stack = $this->stacks[$name];
                $outputs = [['OutputKey' => 'DistributionId', 'OutputValue' => 'E123'], ['OutputKey' => 'DistributionDomain', 'OutputValue' => 'd111.cloudfront.net'], ['OutputKey' => 'Aliases', 'OutputValue' => 'shop.example.com']];
                if (str_ends_with($name, '-tenants')) {
                    // The tenant stack: its distribution, connection group and the target its template names.
                    $template = json_decode((string) $stack['template'], true);
                    $outputs = [
                        ['OutputKey' => 'DistributionId', 'OutputValue' => 'ETENANT'], ['OutputKey' => 'ConnectionGroupId', 'OutputValue' => 'cg_1'],
                        ['OutputKey' => 'RoutingEndpoint', 'OutputValue' => 'd222.cloudfront.net'],
                        ['OutputKey' => 'Target', 'OutputValue' => (string) ($template['Outputs']['Target']['Value'] ?? '')],
                    ];
                }
                return new Result(['Stacks' => [[
                    'StackName' => $name, 'StackStatus' => $stack['status'],
                    'Tags' => array_map(fn (string $k, string $v) => ['Key' => $k, 'Value' => $v], array_keys($stack['tags']), array_values($stack['tags'])),
                    'Outputs' => $outputs,
                ]]]);
            case 'CreateChangeSet':
                // Only updates of protected stacks: every change keeps its resource.
                $this->changeSets[$name] = ['template' => (string) $params['TemplateBody'], 'executed' => false];
                return new Result([]);
            case 'DescribeChangeSet':
                $set = $this->changeSets[$name] ?? throw AwsMocks::error(CloudFormationException::class, $op, 'ChangeSetNotFound', 404);
                return new Result([
                    'Status' => 'CREATE_COMPLETE', 'ExecutionStatus' => $set['executed'] ? 'EXECUTE_COMPLETE' : 'AVAILABLE',
                    'Changes' => [['ResourceChange' => ['LogicalResourceId' => 'Distribution', 'Action' => 'Modify', 'Replacement' => 'False']]],
                ]);
            case 'ExecuteChangeSet':
                $this->changeSets[$name]['executed'] = true;
                $this->stacks[$name] = ['status' => 'UPDATE_COMPLETE', 'tags' => $this->stacks[$name]['tags'] ?? [], 'template' => $this->changeSets[$name]['template']];
                return new Result([]);
            case 'DeleteChangeSet':
                unset($this->changeSets[$name]);
                return new Result([]);
            case 'CreateStack':
            case 'UpdateStack':
                $tags = [];
                foreach ($params['Tags'] ?? [] as $tag) {
                    $tags[$tag['Key']] = $tag['Value'];
                }
                $this->stacks[$name] = ['status' => $op === 'CreateStack' ? 'CREATE_COMPLETE' : 'UPDATE_COMPLETE', 'tags' => $tags, 'template' => (string) $params['TemplateBody']];
                return new Result([]);
            case 'DeleteStack':
                unset($this->stacks[$name]);
                return new Result([]);
        }
        throw new \LogicException("FakeEventAws does not answer $op.");
    }
}
