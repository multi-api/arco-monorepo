<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\ApiGatewayV2\ApiGatewayV2Client;
use Aws\ApiGatewayV2\Exception\ApiGatewayV2Exception;
use Aws\Lambda\Exception\LambdaException;
use Aws\Lambda\LambdaClient;
use Multiapi\Arco\Config\AppConfig;

/**
 * The front door of event web mode: an API Gateway HTTP API named like the app and environment, with one
 * AWS_PROXY integration (payload 2.0) on the web function's live alias, a $default route and a $default
 * stage that deploys automatically.
 */
final class WebGateway
{
    public const STATEMENT_ID = 'arco-web-gateway';
    private const ROUTE = '$default';

    public function __construct(
        private readonly ApiGatewayV2Client $api,
        private readonly LambdaClient $lambda,
        private readonly string $region,
        private readonly string $account,
    ) {
    }

    /** The endpoint without a trailing slash. */
    public static function url(string $endpoint): string
    {
        return rtrim($endpoint, '/');
    }

    /** @return array{id: string, endpoint: string, tags: array<string, string>}|null */
    public function find(AppConfig $config): ?array
    {
        $token = null;
        do {
            $page = $this->api->getApis($token === null ? [] : ['NextToken' => $token]);
            $items = $page['Items'] ?? [];
            foreach (is_array($items) ? $items : [] as $item) {
                if (! is_array($item) || ($item['Name'] ?? null) !== $config->functionName()) {
                    continue;
                }
                $id = $item['ApiId'] ?? null;
                if (! is_string($id) || $id === '') {
                    continue;
                }
                $endpoint = $item['ApiEndpoint'] ?? '';
                return ['id' => $id, 'endpoint' => is_string($endpoint) ? $endpoint : '', 'tags' => self::stringMap($item['Tags'] ?? [])];
            }
            $next = $page['NextToken'] ?? null;
            $token = is_string($next) && $next !== '' ? $next : null;
        } while ($token !== null);
        return null;
    }

    /**
     * Creates or updates the API, its integration, route, stage and the permission letting API Gateway invoke
     * the alias. An API that exists keeps its tags (callers check ownership before calling).
     *
     * @param array<string, string> $tags
     * @return array{id: string, endpoint: string, created: bool}
     */
    public function ensure(AppConfig $config, string $aliasArn, array $tags): array
    {
        $found = $this->find($config);
        $created = $found === null;
        if ($found === null) {
            $made = $this->api->createApi(['Name' => $config->functionName(), 'ProtocolType' => 'HTTP', 'Tags' => $tags]);
            $id = $made['ApiId'] ?? null;
            if (! is_string($id) || $id === '') {
                throw new \UnexpectedValueException('API Gateway returned no API id.');
            }
            $endpoint = $made['ApiEndpoint'] ?? '';
            $found = ['id' => $id, 'endpoint' => is_string($endpoint) ? $endpoint : '', 'tags' => $tags];
        }
        $id = $found['id'];

        $integrationId = $this->ensureIntegration($config, $id, $aliasArn);
        $this->ensureRoute($id, $integrationId);
        $this->ensureStage($config, $id);
        $this->allowInvoke($config, $id);

        return ['id' => $id, 'endpoint' => $found['endpoint'], 'created' => $created];
    }

    /** Deletes the API and the alias statement; pieces already gone are fine. */
    public function delete(AppConfig $config): void
    {
        $found = $this->find($config);
        if ($found !== null) {
            try {
                $this->api->deleteApi(['ApiId' => $found['id']]);
            } catch (ApiGatewayV2Exception $e) {
                if ($e->getAwsErrorCode() !== 'NotFoundException') {
                    throw $e;
                }
            }
        }
        try {
            $this->lambda->removePermission([
                'FunctionName' => $config->webFunctionName(),
                'Qualifier' => LambdaFunction::ALIAS,
                'StatementId' => self::STATEMENT_ID,
            ]);
        } catch (LambdaException $e) {
            if ($e->getAwsErrorCode() !== 'ResourceNotFoundException') {
                throw $e;
            }
        }
    }

    private function ensureIntegration(AppConfig $config, string $apiId, string $aliasArn): string
    {
        $timeout = min($config->timeout + 1, 30) * 1000;
        $existing = $this->api->getIntegrations(['ApiId' => $apiId])['Items'] ?? [];
        foreach (is_array($existing) ? $existing : [] as $integration) {
            if (! is_array($integration) || ! is_string($integration['IntegrationId'] ?? null)) {
                continue;
            }
            $integrationId = $integration['IntegrationId'];
            if (($integration['IntegrationUri'] ?? null) !== $aliasArn
                || ($integration['PayloadFormatVersion'] ?? null) !== '2.0'
                || ! is_numeric($integration['TimeoutInMillis'] ?? null)
                || (int) $integration['TimeoutInMillis'] !== $timeout) {
                $this->api->updateIntegration([
                    'ApiId' => $apiId,
                    'IntegrationId' => $integrationId,
                    'IntegrationType' => 'AWS_PROXY',
                    'IntegrationUri' => $aliasArn,
                    'PayloadFormatVersion' => '2.0',
                    'TimeoutInMillis' => $timeout,
                ]);
            }
            return $integrationId;
        }

        $made = $this->api->createIntegration([
            'ApiId' => $apiId,
            'IntegrationType' => 'AWS_PROXY',
            'IntegrationUri' => $aliasArn,
            'PayloadFormatVersion' => '2.0',
            'TimeoutInMillis' => $timeout,
        ]);
        $integrationId = $made['IntegrationId'] ?? null;
        if (! is_string($integrationId) || $integrationId === '') {
            throw new \UnexpectedValueException('API Gateway returned no integration id.');
        }
        return $integrationId;
    }

    private function ensureRoute(string $apiId, string $integrationId): void
    {
        $target = 'integrations/' . $integrationId;
        $existing = $this->api->getRoutes(['ApiId' => $apiId])['Items'] ?? [];
        foreach (is_array($existing) ? $existing : [] as $route) {
            if (! is_array($route) || ($route['RouteKey'] ?? null) !== self::ROUTE) {
                continue;
            }
            if (($route['Target'] ?? null) !== $target && is_string($route['RouteId'] ?? null)) {
                $this->api->updateRoute(['ApiId' => $apiId, 'RouteId' => $route['RouteId'], 'Target' => $target]);
            }
            return;
        }
        $this->api->createRoute(['ApiId' => $apiId, 'RouteKey' => self::ROUTE, 'Target' => $target]);
    }

    private function ensureStage(AppConfig $config, string $apiId): void
    {
        $limit = $config->rateLimit;
        $settings = $limit === null ? [] : ['ThrottlingBurstLimit' => $limit, 'ThrottlingRateLimit' => $limit];

        try {
            $stage = $this->api->getStage(['ApiId' => $apiId, 'StageName' => self::ROUTE]);
        } catch (ApiGatewayV2Exception $e) {
            if ($e->getAwsErrorCode() !== 'NotFoundException' && $e->getStatusCode() !== 404) {
                throw $e;
            }
            $args = ['ApiId' => $apiId, 'StageName' => self::ROUTE, 'AutoDeploy' => true];
            if ($settings !== []) {
                $args['DefaultRouteSettings'] = $settings;
            }
            $this->api->createStage($args);
            return;
        }

        $current = $stage['DefaultRouteSettings'] ?? [];
        $current = is_array($current) ? $current : [];
        $currentLimits = [];
        foreach (['ThrottlingBurstLimit', 'ThrottlingRateLimit'] as $key) {
            if (isset($current[$key]) && is_numeric($current[$key])) {
                $currentLimits[$key] = (int) $current[$key];
            }
        }
        if (($stage['AutoDeploy'] ?? false) !== true || $currentLimits !== $settings) {
            $this->api->updateStage(['ApiId' => $apiId, 'StageName' => self::ROUTE, 'AutoDeploy' => true, 'DefaultRouteSettings' => $settings]);
        }
    }

    private function allowInvoke(AppConfig $config, string $apiId): void
    {
        try {
            $this->lambda->addPermission([
                'FunctionName' => $config->webFunctionName(),
                'Qualifier' => LambdaFunction::ALIAS,
                'StatementId' => self::STATEMENT_ID,
                'Action' => 'lambda:InvokeFunction',
                'Principal' => 'apigateway.amazonaws.com',
                'SourceArn' => "arn:aws:execute-api:{$this->region}:{$this->account}:$apiId/*/*",
            ]);
        } catch (LambdaException $e) {
            // The statement is already there: the API id, and so the statement, never changes.
            if ($e->getAwsErrorCode() !== 'ResourceConflictException') {
                throw $e;
            }
        }
    }

    /** @return array<string, string> */
    private static function stringMap(mixed $value): array
    {
        $out = [];
        foreach (is_array($value) ? $value : [] as $key => $item) {
            if (is_string($item)) {
                $out[(string) $key] = $item;
            }
        }
        return $out;
    }
}
