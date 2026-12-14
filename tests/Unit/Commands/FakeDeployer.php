<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Commands;

use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Deploy\AppStatus;
use Multiapi\Arco\Deploy\Deployer;
use Multiapi\Arco\Deploy\DeployResult;
use Multiapi\Arco\Deploy\PreparedDeploy;
use Multiapi\Arco\Package\ConsoleArtifacts;
use Multiapi\Arco\Package\Package;

final class FakeDeployer implements Deployer
{
    /** @var list<string> */
    public array $calls = [];
    /** @var array<string, string> */
    public array $variables = [];
    public ?Package $package = null;
    /** the configuration prepare() was given */
    public ?AppConfig $preparedConfig = null;
    public ?ConsoleArtifacts $console = null;
    /** @var (\Closure(Package): void)|null runs in prepare(), while the package file still exists */
    public ?\Closure $onPrepare = null;
    /** step reported by prune(), as AwsDeployer does when AWS refuses the cleanup */
    public ?string $pruneWarning = null;
    /** thrown by release(), e.g. AWS refusing the traffic shift */
    public ?\Throwable $releaseError = null;
    /** thrown by activateConsole(), e.g. AWS refusing lambda:UpdateAlias */
    public ?\Throwable $activateError = null;
    /** thrown by attachDomains(), e.g. the DNS profile's credentials expiring mid-deploy */
    public ?\Throwable $domainsError = null;
    /** @var list<array{0: string, 1: array<string, string|int>}> steps reported by attachDomains(), as AwsDeployer does */
    public array $domainSteps = [];
    /** thrown by describe(), e.g. expired credentials */
    public ?\Throwable $describeError = null;
    /** answer of consoleExists() */
    public bool $consoleExists = false;
    /** how many times consoleExists() was asked */
    public int $consoleLookups = 0;
    /** thrown by removeConsole(), e.g. AWS refusing lambda:DeleteFunction */
    public ?\Throwable $removeConsoleError = null;
    /** whether the scheduler rule exists, for syncScheduler() with the scheduler off */
    public bool $schedulerRuleExists = false;
    /** thrown by syncScheduler(), e.g. AWS refusing events:PutRule */
    public ?\Throwable $syncSchedulerError = null;
    /** thrown by applyLogRetention(), e.g. AWS refusing logs:PutRetentionPolicy */
    public ?\Throwable $logRetentionError = null;
    /** whether the resources stack exists: deployResources() then acts even without queues */
    public bool $resourcesStack = false;
    /** thrown by deployResources(), e.g. a queue name retained in AWS */
    public ?\Throwable $resourcesError = null;
    /** thrown by syncWorkers(), e.g. AWS refusing lambda:ListFunctions */
    public ?\Throwable $workersError = null;
    /** whether workers of removed queues are left: syncWorkers() then acts even without queues */
    public bool $workersLeft = false;
    /** @var array<string, array{version: string, previous: ?string}> returned by prepare() as the workers' versions */
    public array $workerVersions = [];
    /** @var array<string, array{version: string, previous: ?string}> returned by prepare() as the HTTP functions' versions */
    public array $httpVersions = [];
    /** @var array<string, array{function: string, url: string}> what syncHttp() returns */
    public array $httpUrls = [];
    /** how many times syncHttp() ran */
    public int $httpSyncs = 0;
    /** thrown by syncHttp() */
    public ?\Throwable $httpError = null;
    /** thrown by checkOwnership(), e.g. a web function tagged for another app */
    public ?\Throwable $ownershipError = null;
    /** how many times checkOwnership() ran */
    public int $ownershipChecks = 0;
    /** @var list<array{layers: list<string>, bytes: int, ownershipChecks: int}> checkLayers() calls, with how many ownership checks had run before */
    public array $layerChecks = [];
    /** thrown by checkLayers(), e.g. an x86_64-only layer */
    public ?\Throwable $layersError = null;
    /** thrown by checkAdoptions(), e.g. a retained queue tagged for another environment */
    public ?\Throwable $adoptionsError = null;
    /** how many times checkAdoptions() ran */
    public int $adoptionChecks = 0;
    /** @var list<array{type: string, name: string, arn: string, retained: bool, relations: list<array{type: string, target: string}>, source: ?string, options: ?array<string, mixed>}> returned by resources() */
    public array $tagged = [];
    /** thrown by resources(), e.g. AWS refusing tag:GetResources */
    public ?\Throwable $taggedError = null;
    /** @var list<list<string>> the calls made before each syncGroup() (kept out of $calls) */
    public array $groupSyncs = [];
    /** thrown by syncGroup() */
    public ?\Throwable $groupError = null;
    /** @var list<array{0: string, 1: array<string, string|int>}> steps reported by remove() */
    public array $removeSteps = [];
    /** thrown by remove() after its steps, e.g. AWS refusing a deletion */
    public ?\Throwable $removeError = null;
    /** remove()'s $forceTenants, once called */
    public ?bool $removeForcedTenants = null;
    /** @var array{distribution: string, connectionGroup: string, target: string, endpoint: string, tenants: int|null, error: \Throwable|null}|null what tenantDomainsStatus() returns */
    public ?array $tenantStatus = null;
    /** remove()'s $waitInterfaces, once called */
    public ?bool $removeWaitedInterfaces = null;

    public function __construct(
        public ?string $previousRevision = null,
        public ?AppStatus $status = null,
        public bool $domainResources = false,
        public ?string $consoleVersion = null,
        public ?string $previousConsoleVersion = null,
    ) {
    }

    public function prepare(AppConfig $config, Package $package, ?ConsoleArtifacts $console, array $variables, ?callable $onStep = null): PreparedDeploy
    {
        $this->calls[] = 'prepare';
        $this->preparedConfig = $config;
        $this->variables = $variables;
        $this->package = $package;
        $this->console = $console;
        if (! is_file($package->path)) {
            throw new \LogicException("Package $package->path does not exist during deploy");
        }
        if ($this->onPrepare !== null) {
            ($this->onPrepare)($package);
        }
        return new PreparedDeploy('rev-2', $this->previousRevision, 'bucket', 'key', $this->consoleVersion, $this->previousConsoleVersion, null, null, $this->workerVersions, httpVersions: $this->httpVersions);
    }

    public function release(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): DeployResult
    {
        $this->calls[] = 'release';
        if ($this->releaseError !== null) {
            throw $this->releaseError;
        }
        if ($config->web->isEvent()) {
            // Event mode: the HTTP API serves the classic web function.
            return new DeployResult('a1b2c3.execute-api.us-east-1.amazonaws.com', $prepared->revisionId, $prepared->previousRevisionId, $prepared->bucket, $prepared->key, [], $prepared->consoleVersion, $prepared->previousConsoleVersion, $prepared->workerVersions, $prepared->httpVersions,
                web: ['mode' => 'event', 'function' => $config->webFunctionName(), 'url' => 'https://a1b2c3.execute-api.us-east-1.amazonaws.com']);
        }
        return new DeployResult('abc.on.aws', $prepared->revisionId, $prepared->previousRevisionId, $prepared->bucket, $prepared->key, [], $prepared->consoleVersion, $prepared->previousConsoleVersion, $prepared->workerVersions, $prepared->httpVersions);
    }

    public function activateConsole(AppConfig $config, string $version): void
    {
        $this->calls[] = "live:$version";
        if ($this->activateError !== null) {
            throw $this->activateError;
        }
    }

    /** what prune() was given */
    public ?PreparedDeploy $pruned = null;

    public function prune(AppConfig $config, PreparedDeploy $prepared, ?callable $onStep = null): void
    {
        $this->calls[] = 'prune';
        $this->pruned = $prepared;
        if ($this->pruneWarning !== null && $onStep !== null) {
            $onStep($this->pruneWarning, ['function' => 'f', 'error' => 'AccessDenied']);
        }
    }

    /** event mode: whether rollback() without a previous version finds an API this deploy created (and deletes it) */
    public bool $apiCreated = true;

    public ?\Throwable $rollbackError = null;

    public function rollback(AppConfig $config, ?string $revisionId, ?string $consoleVersion = null, array $workerVersions = [], ?callable $onStep = null): void
    {
        $this->calls[] = 'rollback:' . ($revisionId ?? 'none') . ($consoleVersion === null ? '' : ":console=$consoleVersion");
        if ($this->rollbackError !== null) {
            throw $this->rollbackError;
        }
        // Like AwsDeployer: the step only when the API was deleted.
        if ($revisionId === null && $config->web->isEvent() && $this->apiCreated && $onStep !== null) {
            $onStep('deploy.web_api_removed', ['function' => $config->webFunctionName()]);
        }
    }

    public function syncWorkers(AppConfig $config, array $workerVersions, \Closure $onStep): void
    {
        // Like AwsDeployer: nothing happens without queues or workers left from earlier ones.
        if ($config->queues === [] && ! $this->workersLeft) {
            return;
        }
        $this->calls[] = 'workers:' . implode(',', array_map(fn ($queue) => $queue->name, $config->queues));
        if ($this->workersError !== null) {
            throw $this->workersError;
        }
        foreach ($config->queues as $queue) {
            if (isset($workerVersions[$queue->name])) {
                $onStep('deploy.worker_ready', ['queue' => $queue->name, 'function' => $config->workerFunctionName($queue->name), 'version' => $workerVersions[$queue->name]['version']]);
            }
        }
    }

    public function syncHttp(AppConfig $config, array $httpVersions, \Closure $onStep): array
    {
        // Like AwsDeployer, it always runs on a verified deploy (stale functions go); `calls` only shows it with entries.
        $this->httpSyncs++;
        if ($config->http === []) {
            return [];
        }
        $this->calls[] = 'http:' . implode(',', array_map(fn ($http) => $http->name, $config->http));
        if ($this->httpError !== null) {
            throw $this->httpError;
        }
        return $this->httpUrls;
    }

    public function attachDomains(AppConfig $config, DeployResult $result, array $cachedPaths, ?callable $onStep = null, string $healthPath = '/up'): DeployResult
    {
        $this->calls[] = 'domains:' . implode(',', $cachedPaths);
        foreach ($this->domainSteps as [$key, $params]) {
            $onStep !== null && $onStep($key, $params);
        }
        if ($this->domainsError !== null) {
            throw $this->domainsError;
        }
        return $result->withDomains($config->domains);
    }

    /** thrown by uploadAssets() */
    public ?\Throwable $assetsError = null;
    /** the console package uploadAssets() got */
    public ?ConsoleArtifacts $assetsConsole = null;
    public function uploadAssets(AppConfig $config, ?ConsoleArtifacts $console, \Closure $onStep): void
    {
        $this->calls[] = 'assets';
        $this->assetsConsole = $console;
        if ($this->assetsError !== null) {
            throw $this->assetsError;
        }
    }

    /** thrown by switchWeb() */
    public ?\Throwable $switchError = null;
    /** how many times switchWeb() ran (recorded in $calls in event mode only, like warm()) */
    public int $switchLookups = 0;
    public function switchWeb(AppConfig $config, DeployResult $result, \Closure $onStep): void
    {
        $this->switchLookups++;
        if ($config->web->isEvent()) {
            $this->calls[] = 'switch';
        }
        if ($this->switchError !== null) {
            throw $this->switchError;
        }
    }

    /** thrown by warm(), e.g. AWS refusing events:PutRule */
    public ?\Throwable $warmError = null;
    public function warm(AppConfig $config, DeployResult $result, \Closure $onStep): void
    {
        // Like AwsDeployer: nothing happens in function mode.
        if (! $config->web->isEvent()) {
            return;
        }
        $this->calls[] = 'warm';
        if ($this->warmError !== null) {
            throw $this->warmError;
        }
    }

    public bool $removeEventWebSeen = false;

    public function hasDomainResources(AppConfig $config): bool { return $this->domainResources; }
    public function remove(AppConfig $config, ?callable $onStep = null, bool $waitInterfaces = true, bool $forceTenants = false, bool $eventWebSeen = false): void
    {
        $this->calls[] = 'remove';
        $this->removeWaitedInterfaces = $waitInterfaces;
        $this->removeForcedTenants = $forceTenants;
        $this->removeEventWebSeen = $eventWebSeen;
        foreach ($this->removeSteps as [$key, $params]) {
            $onStep !== null && $onStep($key, $params);
        }
        if ($this->removeError !== null) {
            throw $this->removeError;
        }
    }
    public function tenantDomainsStatus(AppConfig $config): ?array { $this->calls[] = 'tenantDomainsStatus'; return $this->tenantStatus; }
    public function consoleExists(AppConfig $config): bool { $this->consoleLookups++; return $this->consoleExists; }
    public function removeConsole(AppConfig $config, \Closure $onStep): void { $this->calls[] = 'removeConsole'; if ($this->removeConsoleError !== null) { throw $this->removeConsoleError; } }
    public function removeScheduler(AppConfig $config, \Closure $onStep): void
    {
        $this->calls[] = 'scheduler:remove';
        if ($this->schedulerRuleExists) {
            $onStep('deploy.scheduler_removed', []);
        }
    }
    public function syncScheduler(AppConfig $config, \Closure $onStep): void
    {
        $this->calls[] = 'scheduler:' . ($config->scheduler ?? 'off');
        if ($this->syncSchedulerError !== null) {
            throw $this->syncSchedulerError;
        }
        if ($config->scheduler !== null) {
            $onStep('deploy.scheduler_set', ['every' => $config->scheduler]);
        } elseif ($this->schedulerRuleExists) {
            $onStep('deploy.scheduler_removed', []);
        }
    }
    public function applyLogRetention(AppConfig $config, \Closure $onStep): void
    {
        if ($config->logRetention === null) {
            return;
        }
        $this->calls[] = 'retention:' . ($config->logRetention === false ? 'never' : $config->logRetention);
        if ($this->logRetentionError !== null) {
            throw $this->logRetentionError;
        }
        $onStep(...\Multiapi\Arco\Deploy\AwsDeployer::logRetentionStep($config->logRetention, \Multiapi\Arco\Deploy\AwsDeployer::logRetentionScope($config)));
    }
    public function checkOwnership(AppConfig $config, \Closure $onStep): void
    {
        $this->ownershipChecks++;
        if ($this->ownershipError !== null) {
            throw $this->ownershipError;
        }
    }
    public function checkLayers(AppConfig $config, int $packageBytes, \Closure $onStep): void
    {
        $this->layerChecks[] = ['layers' => $config->layers, 'bytes' => $packageBytes, 'ownershipChecks' => $this->ownershipChecks];
        if ($this->layersError !== null) {
            throw $this->layersError;
        }
    }
    public function checkAdoptions(AppConfig $config, \Closure $onStep): void
    {
        $this->adoptionChecks++;
        if ($this->adoptionsError !== null) {
            throw $this->adoptionsError;
        }
    }
    public function deployResources(AppConfig $config, \Closure $onStep): void
    {
        // Like AwsDeployer: nothing happens without created resources or a stack left from earlier ones.
        if (\Multiapi\Arco\Deploy\ResourcesStack::template($config)['Resources'] === [] && ! $this->resourcesStack) {
            return;
        }
        $this->calls[] = 'resources';
        if ($this->resourcesError !== null) {
            throw $this->resourcesError;
        }
        foreach ($config->queues as $queue) {
            if ($queue->existing === null) {
                $onStep('deploy.queue_created', ['queue' => $queue->name, 'name' => $queue->physicalName($config)]);
            }
        }
        foreach (\Multiapi\Arco\Deploy\ResourcesStack::createdStorage($config) as $storage) {
            $onStep('deploy.storage_created', ['storage' => $storage->name, 'bucket' => $storage->bucketName($config)]);
        }
        foreach (\Multiapi\Arco\Deploy\ResourcesStack::createdTables($config) as $table) {
            $onStep('deploy.table_created', ['kind' => $table->kind, 'name' => $table->tableName($config)]);
        }
    }
    public function syncGroup(AppConfig $config, \Closure $onStep): void
    {
        $this->groupSyncs[] = $this->calls;
        if ($this->groupError !== null) {
            throw $this->groupError;
        }
    }
    /** @var array<string, bool> what schedulePauses() returns */
    public array $schedulePauses = [];
    public ?\Throwable $schedulePausesError = null;
    public function schedulePauses(AppConfig $config): array
    {
        $this->calls[] = 'schedulePauses';
        return $this->schedulePausesError !== null ? throw $this->schedulePausesError : $this->schedulePauses;
    }
    /** what schedulerPaused() returns */
    public ?bool $schedulerPaused = null;
    public ?\Throwable $schedulerPausedError = null;
    public function schedulerPaused(AppConfig $config): ?bool
    {
        $this->calls[] = 'schedulerPaused';
        return $this->schedulerPausedError !== null ? throw $this->schedulerPausedError : $this->schedulerPaused;
    }
    /** @var array<string, array{url: ?string, error: ?string}> what httpStatus() returns */
    public array $httpStatus = [];
    public ?\Throwable $httpStatusError = null;
    public function httpStatus(AppConfig $config): array
    {
        $this->calls[] = 'httpStatus';
        return $this->httpStatusError !== null ? throw $this->httpStatusError : $this->httpStatus;
    }
    public ?bool $resourcesConfirmed = null;
    public function resources(AppConfig $config, bool $confirmed = false): array
    {
        $this->resourcesConfirmed = $confirmed;
        return $this->taggedError !== null ? throw $this->taggedError : $this->tagged;
    }
    /** what webUrl() returns */
    public ?string $webUrl = null;
    /** thrown by webUrl() */
    public ?\Throwable $webUrlError = null;
    public function webUrl(AppConfig $config): ?string
    {
        $this->calls[] = 'webUrl';
        return $this->webUrlError !== null ? throw $this->webUrlError : $this->webUrl;
    }
    public function describe(AppConfig $config): ?AppStatus { $this->calls[] = 'describe'; return $this->describeError !== null ? throw $this->describeError : $this->status; }
}
