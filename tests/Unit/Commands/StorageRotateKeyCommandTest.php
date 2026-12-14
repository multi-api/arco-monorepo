<?php declare(strict_types=1);

namespace Multiapi\Arco\Tests\Unit\Commands;

use Aws\MockHandler;
use Aws\Result;
use Multiapi\Arco\Aws\AwsClients;
use Multiapi\Arco\Commands\StorageRotateKeyCommand;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;

final class StorageRotateKeyCommandTest extends TestCase
{
    private const GROUP = 'arco-shop-production-cdn';
    private const COMMENT = 'Arco shop/production';

    /** @var list<string> */
    private array $calls = [];

    private static function config(bool $cdn = true): string
    {
        return str_replace('->environment(\'staging\')', ($cdn ? "->domain('shop.example.com')->storage('media', cdn: '/media')\n    " : '') . '->environment(\'staging\')', ProjectFixture::standardConfig());
    }

    /** @param list<Result> $results after the STS account lookup */
    private function tester(ProjectFixture $project, array $results): CommandTester
    {
        $mock = new MockHandler([new Result(['Account' => '111111111111']), ...$results]);
        $handler = function (\Aws\CommandInterface $c, \Psr\Http\Message\RequestInterface $r) use ($mock) {
            $this->calls[] = $c->getName();
            return $mock($c, $r);
        };
        return $project->tester(new StorageRotateKeyCommand(
            fn (?string $profile, string $region) => new AwsClients($profile, $region, ['handler' => $handler, 'credentials' => false, 'validate' => false]),
        ));
    }

    /** @return list<Result> the calls of a rotation whose current key KCUR is old enough */
    private static function rotation(string $modified = '-10 days', bool $force = false): array
    {
        $now = new \DateTimeImmutable();
        $group = static fn (array $items): Result => new Result(['KeyGroup' => ['Id' => 'G1', 'KeyGroupConfig' => ['Name' => self::GROUP, 'Items' => $items, 'Comment' => self::COMMENT]], 'ETag' => 'E']);
        $calls = [
            new Result(['Parameters' => [['Name' => '/arco/shop/production/cdn-key', 'LastModifiedDate' => $now->modify($modified)]]]),
            new Result(['KeyGroupList' => ['Items' => [['KeyGroup' => $group(['KCUR'])['KeyGroup']]]]]),
            new Result(['PublicKeyList' => ['Items' => [['Id' => 'KCUR', 'CreatedTime' => $now->modify('-10 days -1 minute')]]]]),
            new Result(['PublicKey' => ['Id' => 'KNEW'], 'ETag' => 'EN']),
            $group(['KCUR']), new Result([]),
            new Result([]), new Result([]),
            $group(['KCUR', 'KNEW']), new Result([]),
        ];
        // --force does not look for the current key: it leaves the group.
        if ($force) {
            unset($calls[2]);
        }
        return array_values($calls);
    }

    public function test_rotates_and_prints_the_new_key(): void
    {
        $project = new ProjectFixture(self::config());
        $tester = $this->tester($project, self::rotation());

        $tester->execute(['--env' => 'production', '--profile' => 'p'], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('KNEW', $tester->getDisplay());
        self::assertStringNotContainsString('arco deploy', $tester->getDisplay());
        self::assertContains('PutParameter', $this->calls);
        $project->restore();
    }

    public function test_json_document(): void
    {
        $project = new ProjectFixture(self::config());
        $tester = $this->tester($project, self::rotation());

        $tester->execute(['--env' => 'production', '--profile' => 'p', '--json' => true]);

        $tester->assertCommandIsSuccessful();
        self::assertSame(['schema' => 1, 'keyPairId' => 'KNEW', 'removed' => [], 'forced' => false], json_decode($tester->getDisplay(), true));
        $project->restore();
    }

    public function test_force_rotates_young_keys_and_warns_to_deploy(): void
    {
        $project = new ProjectFixture(self::config());
        $results = self::rotation('-1 day', true);
        // --force: the group becomes {new}: KCUR leaves and is deleted.
        $results[] = new Result(['PublicKey' => ['Id' => 'KCUR'], 'ETag' => 'EK']);
        $results[] = new Result([]);
        $tester = $this->tester($project, $results);

        $tester->execute(['--env' => 'production', '--profile' => 'p', '--force' => true], ['interactive' => false]);

        $tester->assertCommandIsSuccessful();
        self::assertStringContainsString('arco deploy --env=production', $tester->getDisplay());

        $json = $this->tester($project, [...self::rotation('-1 day', true), new Result(['PublicKey' => ['Id' => 'KCUR'], 'ETag' => 'EK']), new Result([])]);
        $json->execute(['--env' => 'production', '--profile' => 'p', '--force' => true, '--json' => true]);
        self::assertSame(['schema' => 1, 'keyPairId' => 'KNEW', 'removed' => ['KCUR'], 'forced' => true], json_decode($json->getDisplay(), true));
        $project->restore();
    }

    public function test_too_soon_is_refused_before_any_change(): void
    {
        $project = new ProjectFixture(self::config());
        $tester = $this->tester($project, array_slice(self::rotation('-1 day'), 0, 1));

        $tester->execute(['--env' => 'production', '--profile' => 'p'], ['interactive' => false]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertStringContainsString('--force', $tester->getDisplay());
        self::assertSame(['GetCallerIdentity', 'DescribeParameters'], $this->calls);

        $json = $this->tester($project, array_slice(self::rotation('-1 day'), 0, 1));
        $json->execute(['--env' => 'production', '--profile' => 'p', '--json' => true]);
        self::assertSame(1, $json->getStatusCode());
        $document = json_decode($json->getDisplay(), true);
        self::assertSame(1, $document['schema']);
        self::assertSame('storage.rotate_key_too_soon', $document['error']['key']);
        $project->restore();
    }

    public function test_an_environment_without_cdn_storage_is_refused(): void
    {
        $project = new ProjectFixture(self::config(false));
        $tester = $this->tester($project, []);

        $tester->execute(['--env' => 'production', '--profile' => 'p', '--json' => true]);

        self::assertSame(1, $tester->getStatusCode());
        self::assertSame('storage.rotate_key_no_cdn', json_decode($tester->getDisplay(), true)['error']['key']);
        self::assertSame([], $this->calls, 'nothing is called in AWS');

        $plain = $this->tester($project, []);
        $plain->execute(['--env' => 'production', '--profile' => 'p'], ['interactive' => false]);
        self::assertSame(1, $plain->getStatusCode());
        self::assertStringContainsString('production', $plain->getDisplay());
        $project->restore();
    }
}
