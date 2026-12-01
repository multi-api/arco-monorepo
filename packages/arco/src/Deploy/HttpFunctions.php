<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Aws\ResourceGroupsTaggingAPI\ResourceGroupsTaggingAPIClient;
use Closure;
use GuzzleHttp\ClientInterface;
use GuzzleHttp\Exception\GuzzleException;
use Multiapi\Arco\Arco;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\HttpConfig;
use Multiapi\Arco\Deploy\Domains\Aws;

/**
 * The HTTP functions: one <app>-<env>-http-<name> classic Lambda function per http() entry, running the
 * console zip through the HTTP runtime (ARCO_HTTP_FUNCTION, ARCO_HTTP_ROUTES), behind a public Function
 * URL on its live alias. A new version only takes traffic after the URL answers the runtime's check.
 */
final class HttpFunctions
{
    public const EPHEMERAL_STORAGE_MB = ConsoleFunction::EPHEMERAL_STORAGE_MB;
    public const HANDLER = 'arco.http';
    public const SID_URL = 'ArcoHttpUrl';
    public const SID_INVOKE = 'ArcoHttpInvoke';
    private const CHECK_TRIES = 10;
    private const CHECK_PAUSE_SECONDS = 3;
    private const CHECK_TIMEOUT_SECONDS = 10;

    private readonly LambdaFunction $function;

    public function __construct(private readonly LambdaClient $lambda, private readonly Sleeper $sleeper, private readonly ResourceGroupsTaggingAPIClient $tagging, private readonly ClientInterface $http)
    {
        $this->function = new LambdaFunction($lambda, $sleeper, 'deploy.http_missing', 'deploy.http_update_failed');
    }

    public function function(): LambdaFunction
    {
        return $this->function;
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, string>
     */
    public static function environment(HttpConfig $http, array $variables): array
    {
        return [...$variables, 'ARCO_HTTP_FUNCTION' => $http->name, 'ARCO_HTTP_ROUTES' => json_encode($http->routes, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)];
    }

    /**
     * @param array<string, string> $variables
     * @return array<string, mixed>
     */
    public static function settings(AppConfig $config, HttpConfig $http, string $roleArn, array $variables, bool $detachVpc = false): array
    {
        $settings = [
            'Role' => $roleArn,
            'Description' => "Arco HTTP function $http->name (Arco " . Arco::version() . ')',
            'MemorySize' => $http->memory,
            'EphemeralStorage' => ['Size' => self::EPHEMERAL_STORAGE_MB],
            'Timeout' => $http->timeout,
            'Environment' => ['Variables' => array_filter($variables, fn (string $value) => $value !== '')],
        ];
        if ($config->kmsKey !== null) {
            $settings['KMSKeyArn'] = $config->kmsKey;
        }
        if (RevisionFactory::usesVpc($config) && $config->vpc !== null) {
            $settings['VpcConfig'] = ['SubnetIds' => $config->vpc->subnets, 'SecurityGroupIds' => $config->vpc->securityGroups];
        } elseif ($detachVpc) {
            $settings['VpcConfig'] = ['SubnetIds' => [], 'SecurityGroupIds' => []];
        }
        return $settings;
    }

    /**
     * @param array<string, string> $variables deploy variables plus ARCO_BINARY_*
     * @param array<string, string> $tags
     */
    public function request(AppConfig $config, HttpConfig $http, string $bucket, string $key, ?string $versionId, string $roleArn, array $variables, array $tags, bool $roleJustCreated = false, bool $detachVpc = false): FunctionDeploy
    {
        $code = ['S3Bucket' => $bucket, 'S3Key' => $key];
        if ($versionId !== null) {
            $code['S3ObjectVersion'] = $versionId;
        }
        return $this->function->request(
            $config->httpFunctionName($http->name),
            self::HANDLER,
            $code,
            self::settings($config, $http, $roleArn, self::environment($http, $variables), $detachVpc),
            $tags,
            $roleJustCreated,
        );
    }

    /**
     * Points the live alias at $version, makes sure the public Function URL and its two permission
     * statements exist, and checks that the URL reaches the new code. A failed check puts the alias back
     * on $previous (or, for a function that never had a version, removes the URL and statements it just
     * made) and returns null. Reserved concurrency is only touched after the check passes.
     *
     * @param Closure(string, array<string, string|int>): void $onStep
     * @return string|null the Function URL (ends in /), null when the check failed
     */
    public function activate(AppConfig $config, HttpConfig $http, string $version, ?string $previous, Closure $onStep): ?string
    {
        $name = $config->httpFunctionName($http->name);
        $this->function->point($name, $version);
        $url = $this->ensureUrl($name);
        $this->ensureStatements($name);

        $error = $this->check($url);
        if ($error !== null) {
            if ($previous !== null) {
                $this->function->point($name, $previous);
            } else {
                $this->removeUrl($name);
            }
            $onStep('deploy.http_failed', ['name' => $http->name, 'function' => $name, 'error' => $error]);
            return null;
        }

        $this->concurrency($name, $http);
        $onStep('deploy.http_ready', ['name' => $http->name, 'function' => $name, 'version' => $version, 'url' => $url]);
        return $url;
    }

    /** Creates the URL on the live alias, or corrects its auth type; a URL that is right is not written. */
    private function ensureUrl(string $function): string
    {
        $args = ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS];
        try {
            $current = Aws::call($this->lambda, 'GetFunctionUrlConfig', $args);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
            $current = null;
        }
        if ($current === null) {
            $created = Aws::call($this->lambda, 'CreateFunctionUrlConfig', $args + ['AuthType' => 'NONE']);
            return Aws::string($created['FunctionUrl'] ?? null) ?? throw DeployException::make('deploy.http_missing', ['function' => $function]);
        }
        if (($current['AuthType'] ?? null) !== 'NONE') {
            $current = Aws::call($this->lambda, 'UpdateFunctionUrlConfig', $args + ['AuthType' => 'NONE']);
        }
        return Aws::string($current['FunctionUrl'] ?? null) ?? throw DeployException::make('deploy.http_missing', ['function' => $function]);
    }

    /** Adds the two statements a public Function URL needs when missing; statements of others are never touched. */
    private function ensureStatements(string $function): void
    {
        $have = $this->statementIds($function);
        $base = ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'Principal' => '*'];
        if (! in_array(self::SID_URL, $have, true)) {
            Aws::call($this->lambda, 'AddPermission', $base + ['StatementId' => self::SID_URL, 'Action' => 'lambda:InvokeFunctionUrl', 'FunctionUrlAuthType' => 'NONE']);
        }
        if (! in_array(self::SID_INVOKE, $have, true)) {
            Aws::call($this->lambda, 'AddPermission', $base + ['StatementId' => self::SID_INVOKE, 'Action' => 'lambda:InvokeFunction', 'InvokedViaFunctionUrl' => true]);
        }
    }

    /** @return list<string> */
    private function statementIds(string $function): array
    {
        try {
            $policy = Aws::string(Aws::call($this->lambda, 'GetPolicy', ['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS])['Policy'] ?? null);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
            return [];
        }
        $document = $policy === null ? null : json_decode($policy, true);
        $ids = [];
        foreach (Aws::maps(is_array($document) ? ($document['Statement'] ?? null) : null) as $statement) {
            $sid = Aws::string($statement['Sid'] ?? null);
            if ($sid !== null) {
                $ids[] = $sid;
            }
        }
        return $ids;
    }

    /**
     * Asks the function's own check route. A new URL and its permissions take a few seconds to
     * propagate (403 at first), so it is retried. Passes only on the runtime's 404 + x-arco-http: not-served.
     *
     * @return string|null why it failed, null when it passed
     */
    private function check(string $url): ?string
    {
        $error = '';
        for ($try = 1; $try <= self::CHECK_TRIES; $try++) {
            try {
                $response = $this->http->request('GET', $url . '.arco-http-check', ['http_errors' => false, 'allow_redirects' => false, 'timeout' => self::CHECK_TIMEOUT_SECONDS]);
                if ($response->getStatusCode() === 404 && $response->getHeaderLine('x-arco-http') === 'not-served') {
                    return null;
                }
                $error = 'HTTP ' . $response->getStatusCode();
            } catch (GuzzleException $e) {
                $error = $e->getMessage();
            }
            if ($try < self::CHECK_TRIES) {
                $this->sleeper->sleep(self::CHECK_PAUSE_SECONDS);
            }
        }
        return $error;
    }

    /** Reserved concurrency from maxInstances; a limit removed from arco.php is lifted, and no write is made when none is set. */
    private function concurrency(string $function, HttpConfig $http): void
    {
        if ($http->maxInstances !== null) {
            Aws::call($this->lambda, 'PutFunctionConcurrency', ['FunctionName' => $function, 'ReservedConcurrentExecutions' => $http->maxInstances]);
            return;
        }
        $current = Aws::call($this->lambda, 'GetFunctionConcurrency', ['FunctionName' => $function]);
        if (isset($current['ReservedConcurrentExecutions'])) {
            Aws::call($this->lambda, 'DeleteFunctionConcurrency', ['FunctionName' => $function]);
        }
    }

    /** Deletes the URL and Arco's two statements of the live alias (each missing one is fine). */
    private function removeUrl(string $function): void
    {
        $this->tolerateMissing(fn () => $this->lambda->deleteFunctionUrlConfig(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]));
        foreach ([self::SID_URL, self::SID_INVOKE] as $sid) {
            $this->tolerateMissing(fn () => $this->lambda->removePermission(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS, 'StatementId' => $sid]));
        }
    }

    /** @param Closure(): mixed $call */
    private function tolerateMissing(Closure $call): void
    {
        try {
            $call();
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    /** Deletes the function's URL, then the function itself (a missing one is fine). */
    public function remove(AppConfig $config, string $name): void
    {
        $function = $config->httpFunctionName($name);
        $this->tolerateMissing(fn () => $this->lambda->deleteFunctionUrlConfig(['FunctionName' => $function, 'Qualifier' => LambdaFunction::ALIAS]));
        $this->function->delete($function);
    }

    /**
     * The names of this environment's HTTP functions that exist in AWS, from one tag-filtered lookup and
     * the name prefix, so a similar name of another app or environment is never matched.
     *
     * @param array<string, string> $tags
     * @return list<string>
     */
    public function existing(AppConfig $config, array $tags): array
    {
        $prefix = $config->httpFunctionPrefix();
        $filters = [];
        foreach ($tags as $key => $value) {
            $filters[] = ['Key' => $key, 'Values' => [$value]];
        }
        $names = [];
        $token = null;
        do {
            $page = Aws::call($this->tagging, 'GetResources', [
                'ResourceTypeFilters' => ['lambda:function'],
                'TagFilters' => $filters,
                ...($token === null ? [] : ['PaginationToken' => $token]),
            ]);
            foreach (Aws::maps($page['ResourceTagMappingList'] ?? []) as $resource) {
                $arn = Aws::string($resource['ResourceARN'] ?? null);
                $name = $arn === null ? null : (explode(':', $arn)[6] ?? null);
                if ($name !== null && str_starts_with($name, $prefix) && strlen($name) > strlen($prefix)) {
                    $names[] = substr($name, strlen($prefix));
                }
            }
            $token = Aws::string($page['PaginationToken'] ?? null);
        } while ($token !== null);
        return $names;
    }
}
