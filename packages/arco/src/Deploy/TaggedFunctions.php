<?php declare(strict_types=1);

namespace Multiapi\Arco\Deploy;

use Aws\ResourceGroupsTaggingAPI\ResourceGroupsTaggingAPIClient;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Deploy\Domains\Aws;

/** What the queue workers and the HTTP functions (classic functions running the console zip) share. */
final class TaggedFunctions
{
    /**
     * The function settings both kinds send: role, size, timeout, variables (empty ones dropped), KMS key and VPC.
     *
     * @param array<string, string> $variables
     * @return array<string, mixed>
     */
    public static function settings(AppConfig $config, string $description, int $memory, int $timeout, string $roleArn, array $variables, bool $detachVpc): array
    {
        $settings = [
            'Role' => $roleArn,
            'Description' => $description,
            'MemorySize' => $memory,
            'EphemeralStorage' => ['Size' => ConsoleFunction::EPHEMERAL_STORAGE_MB],
            'Timeout' => $timeout,
            'Environment' => ['Variables' => array_filter($variables, fn (string $value) => $value !== '')],
        ];
        if ($config->kmsKey !== null) {
            $settings['KMSKeyArn'] = $config->kmsKey;
        }
        if (RevisionFactory::usesVpc($config) && $config->vpc !== null) {
            $settings['VpcConfig'] = ['SubnetIds' => $config->vpc->subnets, 'SecurityGroupIds' => $config->vpc->securityGroups];
        } elseif ($detachVpc) {
            // Empty lists take a function out of the VPC; an update without the key would leave it there.
            $settings['VpcConfig'] = ['SubnetIds' => [], 'SecurityGroupIds' => []];
        }
        return $settings;
    }

    /**
     * What follows $prefix in the names of the Lambda functions carrying all of $tags (Resource Groups Tagging
     * API; needs tag:GetResources). Names of other apps or environments never match the prefix. The tag index
     * can lag a few seconds behind a new function.
     *
     * @param array<string, string> $tags
     * @return list<string>
     */
    public static function suffixes(ResourceGroupsTaggingAPIClient $tagging, array $tags, string $prefix): array
    {
        $filters = [];
        foreach ($tags as $key => $value) {
            $filters[] = ['Key' => $key, 'Values' => [$value]];
        }
        $names = [];
        $token = null;
        do {
            $page = Aws::call($tagging, 'GetResources', [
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
