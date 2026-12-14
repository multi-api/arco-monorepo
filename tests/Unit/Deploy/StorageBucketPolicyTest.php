<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\Result;
use GuzzleHttp\Psr7\Utils;
use Aws\S3\Exception\S3Exception;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\StorageBucketPolicy;
use PHPUnit\Framework\TestCase;

final class StorageBucketPolicyTest extends TestCase
{
    private const ARN = 'arn:aws:cloudfront::111111111111:distribution/EABC';
    private const BUCKET = 'shop-production-media-111111111111';

    private function config(string $region = 'us-east-1'): AppConfig
    {
        $raw = App::make('shop')->region($region)->domain('shop.test')
            ->storage('media', public: ['public/'], cdn: '/media')
            ->environment('production', fn ($e) => $e->account('111111111111'))
            ->toArray();
        return ConfigResolver::resolve($raw, 'production');
    }

    /** @return list<array<string, mixed>> */
    private function cdn(): array
    {
        $config = $this->config();
        return StorageBucketPolicy::statements($config, $config->storage[0], self::ARN, false);
    }

    public function test_statements_in_the_stack_form(): void
    {
        $config = $this->config();
        $statements = StorageBucketPolicy::statements($config, $config->storage[0], self::ARN, true);

        self::assertSame(['ArcoPublicRead1', 'ArcoCdnRead'], array_column($statements, 'Sid'));
        self::assertSame(['Fn::Join' => ['', ['arn:', ['Ref' => 'AWS::Partition'], ':s3:::' . self::BUCKET . '/*']]], $statements[1]['Resource']);
        self::assertSame(['Service' => 'cloudfront.amazonaws.com'], $statements[1]['Principal']);
        self::assertSame(['StringEquals' => ['AWS:SourceArn' => self::ARN]], $statements[1]['Condition']);
    }

    public function test_statements_in_the_direct_form_use_the_region_partition(): void
    {
        $statements = $this->cdn();
        self::assertSame('arn:aws:s3:::' . self::BUCKET . '/public/*', $statements[0]['Resource']);
        self::assertSame('arn:aws:s3:::' . self::BUCKET . '/*', $statements[1]['Resource']);

        $cn = $this->config('cn-north-1');
        $statements = StorageBucketPolicy::statements($cn, $cn->storage[0], self::ARN, false);
        self::assertSame('arn:aws-cn:s3:::' . self::BUCKET . '/*', $statements[1]['Resource']);
    }

    public function test_no_cdn_statement_without_the_arn(): void
    {
        $config = $this->config();
        self::assertSame(['ArcoPublicRead1'], array_column(StorageBucketPolicy::statements($config, $config->storage[0], null, false), 'Sid'));
    }

    public function test_reconcile_puts_when_different(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Policy' => Utils::streamFor(json_encode(['Version' => '2012-10-17', 'Statement' => [$this->cdn()[0]]]))]), new Result([]));

        $wrote = StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, $this->cdn());

        self::assertTrue($wrote);
        self::assertSame(['GetBucketPolicy', 'PutBucketPolicy'], $mocks->calls);
        $put = json_decode($mocks->params[1]['Policy'], true);
        self::assertSame(['ArcoPublicRead1', 'ArcoCdnRead'], array_column($put['Statement'], 'Sid'));
    }

    public function test_reconcile_does_nothing_when_equal_in_any_order(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Policy' => Utils::streamFor(json_encode(['Version' => '2012-10-17', 'Statement' => array_reverse($this->cdn())]))]));

        self::assertFalse(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, $this->cdn()));
        self::assertSame(['GetBucketPolicy'], $mocks->calls);
    }

    public function test_reconcile_puts_when_there_is_no_policy(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'GetBucketPolicy', 'NoSuchBucketPolicy', 404), new Result([]));

        self::assertTrue(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, $this->cdn()));
        self::assertSame(['GetBucketPolicy', 'PutBucketPolicy'], $mocks->calls);
    }

    public function test_reconcile_deletes_when_nothing_is_left(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Policy' => Utils::streamFor(json_encode(['Version' => '2012-10-17', 'Statement' => $this->cdn()]))]), new Result([]));

        self::assertTrue(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, []));
        self::assertSame(['GetBucketPolicy', 'DeleteBucketPolicy'], $mocks->calls);
    }

    public function test_reconcile_with_nothing_and_no_policy_does_nothing(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'GetBucketPolicy', 'NoSuchBucketPolicy', 404));

        self::assertFalse(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, []));
        self::assertSame(['GetBucketPolicy'], $mocks->calls);
    }

    public function test_reconcile_keeps_statements_arco_did_not_write(): void
    {
        $foreign = ['Sid' => 'Mine', 'Effect' => 'Allow', 'Principal' => ['AWS' => 'arn:aws:iam::222222222222:root'], 'Action' => 's3:ListBucket', 'Resource' => 'arn:aws:s3:::' . self::BUCKET];
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Policy' => Utils::streamFor(json_encode(['Version' => '2012-10-17', 'Statement' => [$foreign, $this->cdn()[1]]]))]), new Result([]));

        self::assertTrue(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, [$this->cdn()[0]]));
        $put = json_decode($mocks->params[1]['Policy'], true);
        self::assertSame(['Mine', 'ArcoPublicRead1'], array_column($put['Statement'], 'Sid'));
    }

    public function test_reconcile_with_only_foreign_statements_left_puts_them_instead_of_deleting(): void
    {
        $foreign = ['Sid' => 'Mine', 'Effect' => 'Allow', 'Principal' => '*', 'Action' => 's3:ListBucket', 'Resource' => 'x'];
        $mocks = new AwsMocks();
        $mocks->handler->append(new Result(['Policy' => Utils::streamFor(json_encode(['Version' => '2012-10-17', 'Statement' => [$foreign, $this->cdn()[1]]]))]), new Result([]));

        self::assertTrue(StorageBucketPolicy::reconcile($mocks->clients()->s3(), self::BUCKET, []));
        self::assertSame(['GetBucketPolicy', 'PutBucketPolicy'], $mocks->calls);
    }

    public function test_reconcile_rethrows_other_errors(): void
    {
        $mocks = new AwsMocks();
        $mocks->handler->append(AwsMocks::error(S3Exception::class, 'GetBucketPolicy', 'AccessDenied', 403));

        $this->expectException(S3Exception::class);
        StorageBucketPolicy::reconcile($mocks->clients('us-east-1', ['retries' => 0])->s3(), self::BUCKET, []);
    }
}
