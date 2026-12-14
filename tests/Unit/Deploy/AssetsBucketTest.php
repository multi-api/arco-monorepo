<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\CommandInterface;
use Aws\Result;
use Aws\S3\Exception\S3Exception;
use Aws\S3\S3Client;
use GuzzleHttp\Promise\Create;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Config\StorageConfig;
use Multiapi\Arco\Deploy\AssetsBucket;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Tests\Support\TempPaths;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\RequestInterface;

final class AssetsBucketTest extends TestCase
{
    private const TAGS = ['arco:app' => 'shop', 'arco:environment' => 'production'];

    /** @param array<string, string> $files zip entry => contents */
    private static function zip(array $files): string
    {
        $path = TempPaths::path('assets-', '.zip');
        $zip = new \ZipArchive();
        $zip->open($path, \ZipArchive::CREATE);
        foreach ($files as $name => $contents) {
            $zip->addFromString($name, $contents);
        }
        $zip->close();
        return $path;
    }

    private static function config(string $app): \Multiapi\Arco\Config\AppConfig
    {
        return ConfigResolver::resolve(App::make($app)->region('us-east-1')->environment('production')->toArray(), 'production');
    }

    /**
     * An in-memory S3: objects by key, and every command name in order.
     *
     * @param array<string, string> $objects
     * @param list<string> $log
     */
    private static function memory(array &$objects, array &$log): S3Client
    {
        return new S3Client([
            'region' => 'us-east-1', 'version' => 'latest', 'credentials' => false, 'validate' => false,
            'handler' => function (CommandInterface $command, RequestInterface $request) use (&$objects, &$log) {
                $log[] = $command->getName() . ($command['Key'] ?? '' ? ':' . $command['Key'] : '');
                $key = (string) ($command['Key'] ?? '');
                switch ($command->getName()) {
                    case 'HeadObject':
                        if (! isset($objects[$key])) {
                            return Create::rejectionFor(AwsMocks::error(S3Exception::class, 'HeadObject', 'NotFound', 404));
                        }
                        return Create::promiseFor(new Result(['ETag' => '"' . md5($objects[$key]) . '"']));
                    case 'PutObject':
                        $objects[$key] = (string) $command['Body'];
                        return Create::promiseFor(new Result([]));
                    case 'GetObject':
                        if (! isset($objects[$key])) {
                            return Create::rejectionFor(AwsMocks::error(S3Exception::class, 'GetObject', 'NoSuchKey', 404));
                        }
                        return Create::promiseFor(new Result(['Body' => \GuzzleHttp\Psr7\Utils::streamFor($objects[$key])]));
                    case 'ListObjectsV2':
                        return Create::promiseFor(new Result(['Contents' => array_map(fn (string $k) => ['Key' => $k, 'ETag' => '"' . md5($objects[$k]) . '"'], array_map('strval', array_keys($objects))), 'IsTruncated' => false]));
                    case 'DeleteObjects':
                        foreach ($command['Delete']['Objects'] as $object) {
                            unset($objects[$object['Key']]);
                        }
                        return Create::promiseFor(new Result([]));
                }
                return Create::promiseFor(new Result([]));
            },
        ]);
    }

    public function test_entries_exclude_php_dotfiles_storage_and_hot(): void
    {
        $zip = self::zip([
            'app/public/index.php' => '<?php', 'app/public/.htaccess' => 'x', 'app/public/.well-known/a.txt' => 'x',
            'app/public/storage/a.png' => 'x', 'app/public/hot' => 'x', 'app/public/build/app.js' => 'x',
            'app/public/robots.txt' => 'x', 'app/public/img/storage/keep.png' => 'x', 'app/app/Models/User.php' => 'x',
        ]);

        self::assertSame(['build/app.js', 'img/storage/keep.png', 'robots.txt'], self::sorted(AssetsBucket::entries($zip)));
    }

    public function test_entries_exclude_names_cloudfront_cannot_take_in_a_path_pattern(): void
    {
        $zip = self::zip([
            'app/public/my file.txt' => 'x', 'app/public/a*b.js' => 'x', 'app/public/q?.js' => 'x', 'app/public/100%.png' => 'x',
            'app/public/dir (1)/a.png' => 'x', 'app/public/page.phtml' => 'x', 'app/public/tool.phar' => 'x',
            'app/public/img/my photo.png' => 'x', 'app/public/ok-name_1.txt' => 'x',
        ]);

        self::assertSame(['img/my photo.png', 'ok-name_1.txt'], self::sorted(AssetsBucket::entries($zip)));
    }

    /** @param list<string> $keys @return list<string> */
    private static function sorted(array $keys): array
    {
        sort($keys);
        return $keys;
    }

    public function test_paths_group_top_level_entries(): void
    {
        self::assertSame(['/build/*', '/favicon.ico', '/robots.txt'], AssetsBucket::paths(['robots.txt', 'build/a.js', 'build/b.css', 'favicon.ico']));
    }

    public function test_upload_skips_unchanged_and_sets_headers(): void
    {
        $zip = self::zip(['app/public/build/x.js' => 'js', 'app/public/robots.txt' => 'same', 'app/public/a.bin' => 'b']);
        $objects = ['robots.txt' => 'same'];
        $log = [];
        $s3 = self::memory($objects, $log);
        $puts = [];
        $s3->getHandlerList()->appendSign(function (callable $handler) use (&$puts) {
            return function (CommandInterface $command, ?RequestInterface $request = null) use ($handler, &$puts) {
                if ($command->getName() === 'PutObject') {
                    $puts[(string) $command['Key']] = $command->toArray();
                }
                return $handler($command, $request);
            };
        });

        $keys = (new AssetsBucket($s3))->upload('b', $zip);

        self::assertSame(['a.bin', 'build/x.js', 'robots.txt'], self::sorted($keys));
        self::assertNotContains('PutObject:robots.txt', $log);
        self::assertSame('public, max-age=31536000, immutable', $puts['build/x.js']['CacheControl']);
        self::assertSame('text/javascript', $puts['build/x.js']['ContentType']);
        self::assertSame('public, max-age=300', $puts['a.bin']['CacheControl']);
        self::assertSame('application/octet-stream', $puts['a.bin']['ContentType']);
        self::assertSame('bucket-owner-full-control', $puts['build/x.js']['ACL']);
    }

    public function test_upload_compares_with_one_listing_and_no_head_per_file(): void
    {
        $files = [];
        for ($i = 0; $i < 60; $i++) {
            $files["app/public/build/f$i.js"] = "body $i";
        }
        $zip = self::zip($files + ['app/public/changed.css' => 'new']);
        $objects = ['build/f0.js' => 'body 0', 'build/f1.js' => 'body 1', 'changed.css' => 'old'];
        $log = [];

        (new AssetsBucket(self::memory($objects, $log)))->upload('b', $zip);

        self::assertSame(['ListObjectsV2'], array_values(array_filter($log, fn (string $l) => ! str_starts_with($l, 'PutObject'))), 'no HeadObject');
        $puts = array_values(array_filter($log, fn (string $l) => str_starts_with($l, 'PutObject')));
        self::assertCount(59, $puts, '58 new files and the changed one');
        self::assertNotContains('PutObject:build/f0.js', $puts);
        self::assertSame('new', $objects['changed.css']);
        self::assertSame('body 59', $objects['build/f59.js']);
    }

    public function test_a_failed_put_fails_the_upload(): void
    {
        $zip = self::zip(['app/public/a.css' => 'a', 'app/public/b.css' => 'b']);
        $s3 = new S3Client([
            'region' => 'us-east-1', 'version' => 'latest', 'credentials' => false, 'validate' => false,
            'handler' => fn (CommandInterface $command) => $command->getName() === 'PutObject' && $command['Key'] === 'b.css'
                ? Create::rejectionFor(AwsMocks::error(S3Exception::class, 'PutObject', 'AccessDenied', 403))
                : Create::promiseFor(new Result(['Contents' => []])),
        ]);

        $this->expectException(S3Exception::class);
        (new AssetsBucket($s3))->upload('b', $zip);
    }

    public function test_prune_keeps_previous_deploy_files(): void
    {
        $objects = ['a' => 'a', 'b' => 'b'];
        $log = [];
        $bucket = new AssetsBucket(self::memory($objects, $log));

        // Deploy N-1 published {a, b}.
        self::assertSame(0, $bucket->prune('b', ['a', 'b']));
        // Deploy N publishes {a, c}: b belongs to the previous deploy, so it stays.
        $objects['c'] = 'c';
        self::assertSame(0, $bucket->prune('b', ['a', 'c']));
        self::assertArrayHasKey('b', $objects);
        // Deploy N+1 publishes {a, d}: b is two deploys old, c is still protected.
        $objects['d'] = 'd';
        self::assertSame(1, $bucket->prune('b', ['a', 'd']));
        self::assertArrayNotHasKey('b', $objects);
        self::assertArrayHasKey('c', $objects);
        self::assertSame(['current' => ['a', 'd'], 'previous' => ['a', 'c']], json_decode($objects[AssetsBucket::MANIFEST], true));
    }

    public function test_failed_deploy_prunes_nothing(): void
    {
        $zip = self::zip(['app/public/new.css' => 'x']);
        $manifest = json_encode(['current' => ['old.css'], 'previous' => []], JSON_THROW_ON_ERROR);
        $objects = ['old.css' => 'o', 'stale.css' => 's', AssetsBucket::MANIFEST => $manifest];
        $log = [];

        (new AssetsBucket(self::memory($objects, $log)))->upload('b', $zip);

        self::assertSame($manifest, $objects[AssetsBucket::MANIFEST]);
        self::assertArrayHasKey('stale.css', $objects);
        self::assertNotContains('DeleteObjects', $log);
    }

    public function test_ensure_creates_a_private_tagged_encrypted_bucket(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'HeadBucket', 'NotFound', 404), new Result([]), new Result([]), new Result([]), new Result([]));

        (new AssetsBucket($mocks->clients('eu-west-1')->s3()))->ensure('shop-production-assets-1', 'eu-west-1', self::TAGS);

        self::assertSame(['HeadBucket', 'CreateBucket', 'PutBucketTagging', 'PutPublicAccessBlock', 'PutBucketEncryption'], $mocks->calls);
        self::assertSame(['LocationConstraint' => 'eu-west-1'], $mocks->params[1]['CreateBucketConfiguration']);
        self::assertContains(['Key' => 'arco:managed', 'Value' => 'web-assets'], $mocks->params[2]['Tagging']['TagSet']);
        self::assertContains(['Key' => 'arco:app', 'Value' => 'shop'], $mocks->params[2]['Tagging']['TagSet']);
        self::assertTrue($mocks->params[3]['PublicAccessBlockConfiguration']['BlockPublicPolicy']);
        self::assertSame('AES256', $mocks->params[4]['ServerSideEncryptionConfiguration']['Rules'][0]['ApplyServerSideEncryptionByDefault']['SSEAlgorithm']);
    }

    public function test_ensure_accepts_an_owned_bucket(): void
    {
        $mocks = new AwsMocks();
        $tagSet = [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']];
        $mocks->handler->append(new Result([]), new Result(['TagSet' => $tagSet]), new Result([]), new Result([]), new Result([]));

        (new AssetsBucket($mocks->clients()->s3()))->ensure('b', 'us-east-1', self::TAGS);

        self::assertSame(['HeadBucket', 'GetBucketTagging', 'PutBucketTagging', 'PutPublicAccessBlock', 'PutBucketEncryption'], $mocks->calls);
    }

    /** @return iterable<string, array{list<object>}> */
    public static function foreignBuckets(): iterable
    {
        yield 'other environment' => [[new Result([]), new Result(['TagSet' => [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'staging']]])]];
        yield 'other managed kind' => [[new Result([]), new Result(['TagSet' => [['Key' => 'arco:managed', 'Value' => 'storage'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']]])]];
        yield 'no tags' => [[new Result([]), AwsMocks::error(S3Exception::class, 'GetBucketTagging', 'NoSuchTagSet', 404)]];
        yield 'another account' => [[AwsMocks::error(S3Exception::class, 'HeadBucket', 'Forbidden', 403)]];
    }

    /** @param list<object> $responses */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignBuckets')]
    public function test_ensure_refuses_foreign_bucket(array $responses): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(...$responses);

        try {
            (new AssetsBucket($mocks->clients()->s3()))->ensure('taken', 'us-east-1', self::TAGS);
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
            self::assertSame(['bucket' => 'taken'], $e->params);
        }
        self::assertNotContains('PutBucketTagging', $mocks->calls);
        self::assertNotContains('CreateBucket', $mocks->calls);
    }

    /** @param list<object> $responses */
    #[\PHPUnit\Framework\Attributes\DataProvider('foreignBuckets')]
    public function test_check_refuses_a_foreign_bucket_read_only(array $responses): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(...$responses);

        try {
            (new AssetsBucket($mocks->clients()->s3()))->check('taken', self::TAGS);
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
            self::assertSame(['bucket' => 'taken'], $e->params);
        }
        self::assertSame([], array_values(array_diff($mocks->calls, ['HeadBucket', 'GetBucketTagging'])), 'reads only');
    }

    public function test_check_accepts_a_missing_or_owned_bucket(): void
    {
        $mocks = new AwsMocks();
        $tagSet = [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']];
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'HeadBucket', 'NotFound', 404), new Result([]), new Result(['TagSet' => $tagSet]));
        $bucket = new AssetsBucket($mocks->clients()->s3());

        $bucket->check('new', self::TAGS);
        $bucket->check('ours', self::TAGS);

        self::assertSame(['HeadBucket', 'HeadBucket', 'GetBucketTagging'], $mocks->calls);
    }

    public function test_allow_writes_the_oac_policy(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result([]));

        (new AssetsBucket($mocks->clients()->s3()))->allow('b', 'arn:aws:cloudfront::1:distribution/E1');

        $policy = json_decode($mocks->params[0]['Policy'], true);
        self::assertSame('cloudfront.amazonaws.com', $policy['Statement'][1]['Principal']['Service']);
        self::assertSame('s3:GetObject', $policy['Statement'][1]['Action']);
        self::assertSame('arn:aws:s3:::b/*', $policy['Statement'][1]['Resource']);
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => 'arn:aws:cloudfront::1:distribution/E1']], $policy['Statement'][1]['Condition']);
        self::assertSame('false', $policy['Statement'][0]['Condition']['Bool']['aws:SecureTransport']);
    }

    public function test_remove_empties_then_deletes(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(
            new Result([]),
            new Result(['TagSet' => [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']]]),
            new Result(['Versions' => [['Key' => 'a', 'VersionId' => 'v1']], 'DeleteMarkers' => [['Key' => 'b', 'VersionId' => 'v2']], 'IsTruncated' => false]),
            new Result([]),
            new Result(['IsTruncated' => false]),
            new Result([]),
        );

        (new AssetsBucket($mocks->clients()->s3()))->remove('b', self::TAGS);

        self::assertSame(['HeadBucket', 'GetBucketTagging', 'ListObjectVersions', 'DeleteObjects', 'ListObjectVersions', 'DeleteBucket'], $mocks->calls);
        self::assertSame([['Key' => 'a', 'VersionId' => 'v1'], ['Key' => 'b', 'VersionId' => 'v2']], $mocks->params[3]['Delete']['Objects']);
    }

    public function test_remove_tolerates_a_missing_bucket_and_refuses_a_foreign_one(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'HeadBucket', 'NotFound', 404));
        (new AssetsBucket($mocks->clients()->s3()))->remove('gone', self::TAGS);
        self::assertSame(['HeadBucket'], $mocks->calls);

        $mocks = new AwsMocks();
        $mocks->handler->append(new Result([]), new Result(['TagSet' => [['Key' => 'other', 'Value' => 'x']]]));
        try {
            (new AssetsBucket($mocks->clients()->s3()))->remove('foreign', self::TAGS);
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
        }
    }

    public function test_remove_refuses_the_bucket_of_another_environment(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result([]), new Result(['TagSet' => [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'staging']]]));

        try {
            (new AssetsBucket($mocks->clients()->s3()))->remove('b', self::TAGS);
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
        }
        self::assertSame(['HeadBucket', 'GetBucketTagging'], $mocks->calls);
    }

    public function test_remove_fails_with_a_key_when_objects_cannot_be_deleted(): void
    {
        $mocks = new AwsMocks();
        $page = new Result(['Versions' => [['Key' => 'a', 'VersionId' => 'v1']]]);
        $mocks->handler->append(new Result([]), new Result(['TagSet' => [['Key' => 'arco:managed', 'Value' => 'web-assets'], ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production']]]), $page, new Result([]), $page);

        try {
            (new AssetsBucket($mocks->clients()->s3()))->remove('b', self::TAGS);
            self::fail('expected a failure');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_remove_stuck', $e->key);
        }
        self::assertNotContains('DeleteBucket', $mocks->calls);
    }

    public function test_malformed_manifest_prunes_nothing_and_is_rewritten(): void
    {
        $objects = ['a' => 'a', 'old' => 'o', AssetsBucket::MANIFEST => '{not json'];
        $log = [];

        self::assertSame(0, (new AssetsBucket(self::memory($objects, $log)))->prune('b', ['a']));

        self::assertArrayHasKey('old', $objects);
        self::assertSame(['current' => ['a'], 'previous' => []], json_decode($objects[AssetsBucket::MANIFEST], true));
    }

    public function test_create_conflict_in_another_account_is_not_owned(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'HeadBucket', 'NotFound', 404), AwsMocks::error(S3Exception::class, 'CreateBucket', 'BucketAlreadyExists', 409));

        try {
            (new AssetsBucket($mocks->clients()->s3()))->ensure('taken', 'us-east-1', self::TAGS);
            self::fail('expected a refusal');
        } catch (DeployException $e) {
            self::assertSame('deploy.web_assets_not_owned', $e->key);
        }
        self::assertNotContains('PutBucketTagging', $mocks->calls);
    }

    public function test_a_storage_named_assets_never_gets_the_assets_bucket(): void
    {
        $config = self::config('shop');
        $storage = StorageConfig::managedBucketName('shop', 'production', 'assets', '123456789012');

        self::assertSame('shop-production-assets-123456789012', $storage);
        self::assertNotSame($storage, AssetsBucket::name($config, '123456789012'));
        self::assertStringStartsNotWith(AssetsBucket::NAME_PREFIX, $storage);
    }

    public function test_name_shortened_to_63(): void
    {
        self::assertSame('arco-web-assets-shop-production-123456789012', AssetsBucket::name(self::config('shop'), '123456789012'));

        $long = AssetsBucket::name(self::config(str_repeat('x', 40)), '123456789012');
        self::assertLessThanOrEqual(63, strlen($long));
        self::assertTrue(StorageConfig::isBucketName($long));
        self::assertStringStartsWith('arco-web-assets-', $long);
        self::assertStringEndsWith('-123456789012', $long);
        self::assertSame($long, AssetsBucket::name(self::config(str_repeat('x', 40)), '123456789012'));
        self::assertNotSame($long, AssetsBucket::name(self::config(str_repeat('x', 39) . 'y'), '123456789012'));
    }
}
