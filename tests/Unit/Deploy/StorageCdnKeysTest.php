<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Deploy;

use Aws\CloudFront\Exception\CloudFrontException;
use Aws\Result;
use Aws\Ssm\Exception\SsmException;
use DateTimeImmutable;
use DateTimeZone;
use Multiapi\Arco\Config\App;
use Multiapi\Arco\Config\AppConfig;
use Multiapi\Arco\Config\ConfigResolver;
use Multiapi\Arco\Deploy\DeployException;
use Multiapi\Arco\Deploy\StorageCdnKeys;
use PHPUnit\Framework\TestCase;

final class StorageCdnKeysTest extends TestCase
{
    private const GROUP = 'arco-shop-production-cdn';
    private const COMMENT = 'Arco shop/production';
    private const PARAMETER = '/arco/shop/production/cdn-key';

    private AwsMocks $aws;
    /** @var list<array{0: string, 1: array<string, string|int>}> */
    private array $steps = [];

    protected function setUp(): void
    {
        $this->aws = new AwsMocks();
    }

    protected function assertPostConditions(): void
    {
        self::assertCount(0, $this->aws->handler, 'every queued response is used');
        self::assertStringNotContainsString('PRIVATE KEY', (string) json_encode($this->steps), 'no step carries the private key');
    }

    private static function now(): DateTimeImmutable
    {
        return new DateTimeImmutable('2026-12-14 12:00:00', new DateTimeZone('UTC'));
    }

    private function keys(): StorageCdnKeys
    {
        $clients = $this->aws->clients();
        return new StorageCdnKeys($clients->cloudFront(), $clients->ssm(), static fn (): DateTimeImmutable => self::now());
    }

    private function step(): \Closure
    {
        return function (string $key, array $params): void { $this->steps[] = [$key, $params]; };
    }

    private static function config(): AppConfig
    {
        $raw = App::make('shop')->region('us-east-1')->domain('shop.example.com')
            ->storage('media', cdn: '/media')
            ->environment('production', fn ($e) => $e->account('111111111111'))
            ->toArray();
        return ConfigResolver::resolve($raw, 'production');
    }

    /** @param list<string>|null $items null: no group of ours (only another environment's) */
    private static function keyGroups(?array $items, string $comment = self::COMMENT): Result
    {
        $entries = [['KeyGroup' => ['Id' => 'GOTHER', 'KeyGroupConfig' => ['Name' => 'arco-shop-staging-cdn', 'Items' => ['KX'], 'Comment' => 'Arco shop/staging']]]];
        if ($items !== null) {
            $entries[] = ['KeyGroup' => ['Id' => 'G1', 'KeyGroupConfig' => ['Name' => self::GROUP, 'Items' => $items, 'Comment' => $comment]]];
        }
        return new Result(['KeyGroupList' => ['Quantity' => count($entries), 'Items' => $entries]]);
    }

    private static function parameter(?string $modified): Result
    {
        return new Result(['Parameters' => $modified === null ? [] : [['Name' => self::PARAMETER, 'Type' => 'SecureString', 'LastModifiedDate' => self::now()->modify($modified)]]]);
    }

    private static function createdKey(): Result
    {
        return new Result(['PublicKey' => ['Id' => 'KNEW'], 'ETag' => 'ENEW']);
    }

    /** @param list<string> $items */
    private static function group(array $items, string $etag = 'EG'): Result
    {
        return new Result(['KeyGroup' => ['Id' => 'G1', 'KeyGroupConfig' => ['Name' => self::GROUP, 'Items' => $items, 'Comment' => self::COMMENT]], 'ETag' => $etag]);
    }

    /** @param array<string, string> $created id => relative time */
    private static function publicKeys(array $created): Result
    {
        $items = [];
        foreach ($created as $id => $when) {
            $items[] = ['Id' => $id, 'Name' => "arco-shop-production-cdn-$id", 'CreatedTime' => self::now()->modify($when)];
        }
        return new Result(['PublicKeyList' => ['Items' => $items]]);
    }

    /** @return array{keyPairId: string, privateKey: string, createdAt: string} */
    private function value(int $call): array
    {
        self::assertSame('PutParameter', $this->aws->calls[$call]);
        self::assertSame(self::PARAMETER, $this->aws->params[$call]['Name']);
        self::assertSame('SecureString', $this->aws->params[$call]['Type']);
        self::assertTrue($this->aws->params[$call]['Overwrite']);
        $value = json_decode((string) $this->aws->params[$call]['Value'], true);
        self::assertIsArray($value);
        return $value;
    }

    private function assertTagged(int $call): void
    {
        self::assertSame('AddTagsToResource', $this->aws->calls[$call]);
        self::assertSame(['ResourceType' => 'Parameter', 'ResourceId' => self::PARAMETER, 'Tags' => [
            ['Key' => 'arco:app', 'Value' => 'shop'], ['Key' => 'arco:environment', 'Value' => 'production'],
        ]], array_intersect_key($this->aws->params[$call], ['ResourceType' => 1, 'ResourceId' => 1, 'Tags' => 1]));
    }

    public function test_ensure_creates_key_group_and_parameter(): void
    {
        $this->aws->handler->append(self::keyGroups(null), self::parameter(null), self::createdKey(),
            new Result(['KeyGroup' => ['Id' => 'G1'], 'ETag' => 'EG']), new Result([]), new Result([]));

        $id = $this->keys()->ensure(self::config(), $this->step());

        self::assertSame('G1', $id);
        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'CreatePublicKey', 'CreateKeyGroup', 'PutParameter', 'AddTagsToResource'], $this->aws->calls);
        self::assertSame([['Key' => 'Name', 'Option' => 'Equals', 'Values' => [self::PARAMETER]]], $this->aws->params[1]['ParameterFilters']);
        $public = $this->aws->params[2]['PublicKeyConfig'];
        self::assertSame('arco-shop-production-cdn-20261214120000', $public['Name']);
        self::assertSame($public['Name'], $public['CallerReference']);
        self::assertSame(self::COMMENT, $public['Comment']);
        self::assertStringStartsWith('-----BEGIN PUBLIC KEY-----', $public['EncodedKey']);
        self::assertSame(['Name' => self::GROUP, 'Items' => ['KNEW'], 'Comment' => self::COMMENT], $this->aws->params[3]['KeyGroupConfig']);

        $value = $this->value(4);
        self::assertSame('KNEW', $value['keyPairId']);
        self::assertStringStartsWith('-----BEGIN PRIVATE KEY-----', $value['privateKey']);
        self::assertSame('2026-12-14T12:00:00+00:00', $value['createdAt']);
        $private = openssl_pkey_get_private($value['privateKey']);
        self::assertNotFalse($private);
        $details = openssl_pkey_get_details($private);
        self::assertIsArray($details);
        self::assertSame(2048, $details['bits']);
        self::assertSame($public['EncodedKey'], $details['key'], 'the parameter holds the private half of the key CloudFront trusts');
        $this->assertTagged(5);

        self::assertSame([['deploy.cdn_key_created', ['group' => self::GROUP, 'keyPairId' => 'KNEW']]], $this->steps);
    }

    public function test_ensure_reuses(): void
    {
        $this->aws->handler->append(self::keyGroups(['KCUR']), self::parameter('-20 days'), self::publicKeys(['KCUR' => '-20 days -1 minute']));

        self::assertSame('G1', $this->keys()->ensure(self::config(), $this->step()));

        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'ListPublicKeys'], $this->aws->calls, 'metadata only: the parameter value is never read');
        self::assertSame([['deploy.cdn_key_reused', ['group' => self::GROUP]]], $this->steps);
        self::assertSame('G1', $this->keyGroupIdAfterReuse());
    }

    private function keyGroupIdAfterReuse(): ?string
    {
        $this->aws->handler->append(self::keyGroups(['KCUR']));
        return $this->keys()->keyGroupId(self::config());
    }

    public function test_key_group_id_is_null_without_a_group(): void
    {
        $this->aws->handler->append(self::keyGroups(null));

        self::assertNull($this->keys()->keyGroupId(self::config()));
    }

    public function test_ensure_repairs_group_without_parameter(): void
    {
        $this->aws->handler->append(self::keyGroups(['KOLD']), self::parameter(null), self::createdKey(),
            self::group(['KOLD']), new Result([]), new Result([]), new Result([]));

        self::assertSame('G1', $this->keys()->ensure(self::config(), $this->step()));

        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'CreatePublicKey', 'GetKeyGroup', 'UpdateKeyGroup', 'PutParameter', 'AddTagsToResource'], $this->aws->calls);
        self::assertSame('EG', $this->aws->params[4]['IfMatch']);
        self::assertSame(['Name' => self::GROUP, 'Items' => ['KOLD', 'KNEW'], 'Comment' => self::COMMENT], $this->aws->params[4]['KeyGroupConfig'], 'the old key stays trusted');
        self::assertSame('KNEW', $this->value(5)['keyPairId']);
        $this->assertTagged(6);
        self::assertSame([['deploy.cdn_key_repaired', ['group' => self::GROUP, 'keyPairId' => 'KNEW']]], $this->steps);
    }

    public function test_ensure_repairs_parameter_without_group(): void
    {
        $this->aws->handler->append(self::keyGroups(null), self::parameter('-20 days'), self::createdKey(),
            new Result(['KeyGroup' => ['Id' => 'G1']]), new Result([]), new Result([]));

        self::assertSame('G1', $this->keys()->ensure(self::config(), $this->step()));

        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'CreatePublicKey', 'CreateKeyGroup', 'PutParameter', 'AddTagsToResource'], $this->aws->calls);
        self::assertSame('deploy.cdn_key_repaired', $this->steps[0][0]);
    }

    public function test_ensure_refuses_foreign_group(): void
    {
        $this->aws->handler->append(self::keyGroups(['KX'], 'made by hand'));

        try {
            $this->keys()->ensure(self::config(), $this->step());
            self::fail('a group with our name and another comment is not ours');
        } catch (DeployException $e) {
            self::assertSame('deploy.cdn_key_group_foreign', $e->key);
            self::assertSame(['group' => self::GROUP, 'comment' => 'made by hand', 'expected' => self::COMMENT], $e->params);
        }
        self::assertSame(['ListKeyGroups'], $this->aws->calls, 'refused before any change');
        self::assertSame([], $this->steps);
    }

    public function test_quota_error(): void
    {
        $this->aws->handler->append(self::keyGroups(null), self::parameter(null),
            AwsMocks::error(CloudFrontException::class, 'CreatePublicKey', 'TooManyPublicKeys', 400));
        try {
            $this->keys()->ensure(self::config(), $this->step());
            self::fail('quota');
        } catch (DeployException $e) {
            self::assertSame('deploy.cdn_key_quota', $e->key);
            self::assertSame(['code' => 'TooManyPublicKeys'], $e->params);
        }

        $this->aws = new AwsMocks();
        $this->aws->handler->append(self::keyGroups(null), self::parameter(null), self::createdKey(),
            AwsMocks::error(CloudFrontException::class, 'CreateKeyGroup', 'TooManyKeyGroups', 400), new Result([]));
        try {
            $this->keys()->ensure(self::config(), $this->step());
            self::fail('quota');
        } catch (DeployException $e) {
            self::assertSame('deploy.cdn_key_quota', $e->key);
            self::assertSame(['code' => 'TooManyKeyGroups'], $e->params);
        }
        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'CreatePublicKey', 'CreateKeyGroup', 'DeletePublicKey'], $this->aws->calls, 'the key made for the refused group is not left behind; no parameter');
        self::assertSame(['Id' => 'KNEW', 'IfMatch' => 'ENEW'], array_intersect_key($this->aws->params[4], ['Id' => 1, 'IfMatch' => 1]));
        self::assertSame([], $this->steps);
    }

    public function test_rotate_keeps_previous(): void
    {
        $this->aws->handler->append(
            self::parameter('-10 days'),
            self::keyGroups(['KOLDEST', 'KCUR']),
            self::publicKeys(['KOTHER' => '-1 day', 'KOLDEST' => '-20 days', 'KCUR' => '-10 days -1 minute']),
            self::createdKey(),
            self::group(['KOLDEST', 'KCUR'], 'E1'), new Result(['ETag' => 'E2']),
            new Result([]), new Result([]),
            self::group(['KOLDEST', 'KCUR', 'KNEW'], 'E2'), new Result([]),
            new Result(['PublicKey' => ['Id' => 'KOLDEST'], 'ETag' => 'EK']), new Result([]),
        );

        $result = $this->keys()->rotate(self::config(), false, $this->step());

        self::assertSame(['keyPairId' => 'KNEW', 'removed' => ['KOLDEST']], $result);
        self::assertSame(['DescribeParameters', 'ListKeyGroups', 'ListPublicKeys', 'CreatePublicKey', 'GetKeyGroup', 'UpdateKeyGroup',
            'PutParameter', 'AddTagsToResource', 'GetKeyGroup', 'UpdateKeyGroup', 'GetPublicKey', 'DeletePublicKey'], $this->aws->calls);
        self::assertSame(['KOLDEST', 'KCUR', 'KNEW'], $this->aws->params[5]['KeyGroupConfig']['Items'], 'the new key is trusted before anything signs with it');
        self::assertSame('E1', $this->aws->params[5]['IfMatch']);
        self::assertSame('KNEW', $this->value(6)['keyPairId']);
        $this->assertTagged(7);
        self::assertSame(['KCUR', 'KNEW'], $this->aws->params[9]['KeyGroupConfig']['Items'], 'the previous key stays for warm containers');
        self::assertSame('E2', $this->aws->params[9]['IfMatch']);
        self::assertSame(['Id' => 'KOLDEST', 'IfMatch' => 'EK'], array_intersect_key($this->aws->params[11], ['Id' => 1, 'IfMatch' => 1]));
        self::assertSame([['storage.rotate_key_done', ['keyPairId' => 'KNEW', 'removed' => 'KOLDEST', 'forced' => 0]]], $this->steps);
    }

    public function test_rotate_does_not_take_a_key_newer_than_the_parameter_for_the_current_one(): void
    {
        // KFAILED was added by a rotation whose PutParameter failed: the parameter still holds KCUR.
        $this->aws->handler->append(
            self::parameter('-10 days'),
            self::keyGroups(['KCUR', 'KFAILED']),
            self::publicKeys(['KCUR' => '-10 days -1 minute', 'KFAILED' => '-2 days']),
            self::createdKey(),
            self::group(['KCUR', 'KFAILED']), new Result([]),
            new Result([]), new Result([]),
            self::group(['KCUR', 'KFAILED', 'KNEW']), new Result([]),
            new Result(['ETag' => 'EK']), new Result([]),
        );

        $result = $this->keys()->rotate(self::config(), false, $this->step());

        self::assertSame(['keyPairId' => 'KNEW', 'removed' => ['KFAILED']], $result);
        self::assertSame(['KCUR', 'KNEW'], $this->aws->params[9]['KeyGroupConfig']['Items']);
    }

    public function test_rotate_too_soon(): void
    {
        $this->aws->handler->append(self::parameter('-3 days'));
        try {
            $this->keys()->rotate(self::config(), false, $this->step());
            self::fail('a key younger than 8 days is not rotated without --force');
        } catch (DeployException $e) {
            self::assertSame('storage.rotate_key_too_soon', $e->key);
            self::assertSame(['days' => 5], $e->params);
        }
        self::assertSame(['DescribeParameters'], $this->aws->calls, 'nothing read or changed past the parameter metadata');

        $this->aws->handler->append(self::parameter('-7 days -12 hours'));
        try {
            $this->keys()->rotate(self::config(), false, $this->step());
            self::fail('half a day left');
        } catch (DeployException $e) {
            self::assertSame('storage.rotate_key_too_soon_one_day', $e->key);
            self::assertSame([], $e->params);
        }
        self::assertSame([], $this->steps);
    }

    public function test_rotate_force(): void
    {
        $this->aws->handler->append(
            self::parameter('-3 days'),
            self::keyGroups(['KA', 'KB']),
            self::createdKey(),
            self::group(['KA', 'KB']), new Result([]),
            new Result([]), new Result([]),
            self::group(['KA', 'KB', 'KNEW'], 'E2'), new Result([]),
            new Result(['ETag' => 'EA']), new Result([]),
            new Result(['ETag' => 'EB']), new Result([]),
        );

        $result = $this->keys()->rotate(self::config(), true, $this->step());

        self::assertSame(['keyPairId' => 'KNEW', 'removed' => ['KA', 'KB']], $result);
        self::assertSame(['DescribeParameters', 'ListKeyGroups', 'CreatePublicKey', 'GetKeyGroup', 'UpdateKeyGroup', 'PutParameter', 'AddTagsToResource',
            'GetKeyGroup', 'UpdateKeyGroup', 'GetPublicKey', 'DeletePublicKey', 'GetPublicKey', 'DeletePublicKey'], $this->aws->calls);
        self::assertSame(['KNEW'], $this->aws->params[8]['KeyGroupConfig']['Items'], 'only the new key stays trusted');
        self::assertSame('EA', $this->aws->params[10]['IfMatch']);
        self::assertSame('KB', $this->aws->params[12]['Id']);
        self::assertSame([['storage.rotate_key_done', ['keyPairId' => 'KNEW', 'removed' => 'KA, KB', 'forced' => 1]]], $this->steps);
    }

    public function test_rotate_refuses_foreign_group(): void
    {
        $this->aws->handler->append(self::parameter('-10 days'), self::keyGroups(['KX'], 'Arco shop-production/x'));

        $this->expectExceptionObject(DeployException::make('deploy.cdn_key_group_foreign', ['group' => self::GROUP, 'comment' => 'Arco shop-production/x', 'expected' => self::COMMENT]));
        try {
            $this->keys()->rotate(self::config(), false, $this->step());
        } finally {
            self::assertSame(['DescribeParameters', 'ListKeyGroups'], $this->aws->calls);
        }
    }

    public function test_remove_deletes_group_keys_parameter(): void
    {
        $this->aws->handler->append(
            self::keyGroups(['KA', 'KB']),
            self::group(['KA', 'KB'], 'EG'), new Result([]),
            AwsMocks::error(CloudFrontException::class, 'GetPublicKey', 'NoSuchPublicKey', 404),
            new Result(['ETag' => 'EB']), new Result([]),
            AwsMocks::error(SsmException::class, 'DeleteParameter', 'ParameterNotFound', 400),
        );

        $this->keys()->remove(self::config(), $this->step());

        self::assertSame(['ListKeyGroups', 'GetKeyGroup', 'DeleteKeyGroup', 'GetPublicKey', 'GetPublicKey', 'DeletePublicKey', 'DeleteParameter'], $this->aws->calls,
            'the group goes before its keys (a key in a group cannot be deleted)');
        self::assertSame(['Id' => 'G1', 'IfMatch' => 'EG'], array_intersect_key($this->aws->params[2], ['Id' => 1, 'IfMatch' => 1]));
        self::assertSame(['Id' => 'KB', 'IfMatch' => 'EB'], array_intersect_key($this->aws->params[5], ['Id' => 1, 'IfMatch' => 1]));
        self::assertSame(self::PARAMETER, $this->aws->params[6]['Name']);
        self::assertSame([['remove.cdn_keys', ['group' => self::GROUP, 'parameter' => self::PARAMETER]]], $this->steps);
    }

    public function test_remove_skips_a_group_deleted_meanwhile_and_needs_nothing_to_exist(): void
    {
        $this->aws->handler->append(
            self::keyGroups(['KA']),
            AwsMocks::error(CloudFrontException::class, 'GetKeyGroup', 'NoSuchResource', 404),
            new Result(['ETag' => 'EA']), new Result([]),
            new Result([]),
        );
        $this->keys()->remove(self::config(), $this->step());
        self::assertSame(['ListKeyGroups', 'GetKeyGroup', 'GetPublicKey', 'DeletePublicKey', 'DeleteParameter'], $this->aws->calls);
        self::assertSame('remove.cdn_keys', $this->steps[0][0]);

        $this->aws = new AwsMocks();
        $this->steps = [];
        $this->aws->handler->append(self::keyGroups(null), AwsMocks::error(SsmException::class, 'DeleteParameter', 'ParameterNotFound', 400));
        $this->keys()->remove(self::config(), $this->step());
        self::assertSame(['ListKeyGroups', 'DeleteParameter'], $this->aws->calls);
        self::assertSame([], $this->steps, 'nothing was there to delete');
    }

    public function test_ensure_repairs_when_no_group_key_predates_the_parameter(): void
    {
        // An interrupted repair: the parameter holds a key that is no longer (or never was) in the group.
        $this->aws->handler->append(self::keyGroups(['KOLD']), self::parameter('-20 days'), self::publicKeys(['KOLD' => '-1 day']),
            self::createdKey(), self::group(['KOLD']), new Result([]), new Result([]), new Result([]));

        self::assertSame('G1', $this->keys()->ensure(self::config(), $this->step()));

        self::assertSame(['ListKeyGroups', 'DescribeParameters', 'ListPublicKeys', 'CreatePublicKey', 'GetKeyGroup', 'UpdateKeyGroup', 'PutParameter', 'AddTagsToResource'], $this->aws->calls);
        self::assertSame(['KOLD', 'KNEW'], $this->aws->params[5]['KeyGroupConfig']['Items']);
        self::assertSame('KNEW', $this->value(6)['keyPairId']);
        self::assertSame([['deploy.cdn_key_repaired', ['group' => self::GROUP, 'keyPairId' => 'KNEW']]], $this->steps);
    }

    /** ensure() up to a PutParameter that AWS refuses with $code; its message, AWS message, command and body quote the Value. */
    private function refusedPutParameter(string $code, int $status): \Aws\Exception\AwsException
    {
        $this->aws->handler->append(self::keyGroups(null), self::parameter(null), self::createdKey(), new Result(['KeyGroup' => ['Id' => 'G1']]),
            static fn (\Aws\CommandInterface $command): SsmException => new SsmException('Error executing PutParameter: ' . $command['Value'], $command,
                ['code' => $code, 'message' => "Value '" . $command['Value'] . "' failed to satisfy constraint", 'response' => new \GuzzleHttp\Psr7\Response($status, [], (string) $command['Value'])]));

        $previous = ini_get('zend.exception_ignore_args');
        ini_set('zend.exception_ignore_args', '0'); // trace frames keep their arguments, as on a developer's PHP
        try {
            $this->keys()->ensure(self::config(), $this->step());
            self::fail('PutParameter was refused');
        } catch (\Aws\Exception\AwsException $e) {
            return $e;
        } finally {
            ini_set('zend.exception_ignore_args', (string) $previous);
        }
    }

    public function test_a_refused_put_parameter_carries_no_private_key(): void
    {
        $e = $this->refusedPutParameter('ValidationException', 400);

        self::assertSame('ValidationException', $e->getAwsErrorCode());
        self::assertSame(400, $e->getStatusCode());
        for ($error = $e; $error !== null; $error = $error->getPrevious()) {
            self::assertStringNotContainsString('PRIVATE KEY', $error->getMessage());
            self::assertStringNotContainsString('failed to satisfy', $error->getMessage(), 'the AWS message is dropped, not filtered');
            self::assertNotSame([], array_filter(array_column($error->getTrace(), 'args')), 'the trace keeps arguments in this test');
            foreach (array_column($error->getTrace(), 'args') as $args) {
                foreach ($args as $arg) {
                    self::assertFalse(self::carriesKey($arg), 'no trace frame argument carries the key: ' . get_debug_type($arg));
                }
            }
            if ($error instanceof \Aws\Exception\AwsException) {
                self::assertStringNotContainsString('PRIVATE KEY', (string) $error->getAwsErrorMessage());
                self::assertStringNotContainsString('PRIVATE KEY', (string) json_encode($error->getCommand()->toArray()));
                self::assertStringNotContainsString('PRIVATE KEY', (string) $error->getResponse()?->getBody());
            }
        }
    }

    /** Strings, exceptions (message, command, body) and AWS commands that quote the key; a SensitiveParameterValue hides it. */
    private static function carriesKey(mixed $arg): bool
    {
        return match (true) {
            is_string($arg) => str_contains($arg, 'PRIVATE KEY'),
            is_array($arg) => str_contains((string) json_encode($arg, JSON_PARTIAL_OUTPUT_ON_ERROR), 'PRIVATE KEY'),
            $arg instanceof \Aws\CommandInterface => self::carriesKey($arg->toArray()),
            $arg instanceof \Aws\Exception\AwsException => self::carriesKey($arg->getMessage()) || self::carriesKey($arg->getCommand())
                || self::carriesKey((string) $arg->getResponse()?->getBody()) || ($arg->getPrevious() !== null && self::carriesKey($arg->getPrevious())),
            $arg instanceof \Throwable => self::carriesKey($arg->getMessage()) || ($arg->getPrevious() !== null && self::carriesKey($arg->getPrevious())),
            default => false,
        };
    }

    public function test_a_refused_put_parameter_keeps_its_error_code(): void
    {
        $e = $this->refusedPutParameter('AccessDeniedException', 403);

        self::assertSame('AccessDeniedException', $e->getAwsErrorCode());
        self::assertSame(403, $e->getStatusCode());
        self::assertStringContainsString('AccessDeniedException', $e->getMessage());
        self::assertStringContainsString('PutParameter', $e->getMessage());
    }

    public function test_rotate_refuses_without_key_group(): void
    {
        $this->aws->handler->append(self::parameter('-10 days'), self::keyGroups(null));

        try {
            $this->keys()->rotate(self::config(), true, $this->step());
            self::fail('nothing to rotate in an environment without keys');
        } catch (DeployException $e) {
            self::assertSame('storage.rotate_key_not_deployed', $e->key);
            self::assertSame(['env' => 'production'], $e->params);
        }
        self::assertSame(['DescribeParameters', 'ListKeyGroups'], $this->aws->calls, 'refused before any change');
    }

    public function test_rotate_refuses_a_parameter_without_last_modified_date(): void
    {
        $this->aws->handler->append(new Result(['Parameters' => [['Name' => self::PARAMETER, 'Type' => 'SecureString']]]));

        try {
            $this->keys()->rotate(self::config(), false, $this->step());
            self::fail('an unknown age is not old enough');
        } catch (DeployException $e) {
            self::assertSame('storage.rotate_key_too_soon', $e->key);
            self::assertSame(['days' => 8], $e->params);
        }
        self::assertSame(['DescribeParameters'], $this->aws->calls);
    }

    public function test_parameter_name(): void
    {
        $this->aws->handler->append();
        self::assertSame(self::PARAMETER, $this->keys()->parameterName(self::config()));
    }
}
