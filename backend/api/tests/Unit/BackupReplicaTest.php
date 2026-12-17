<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\BackupReplica\Domain\NetworkDestination;
use App\BackupReplica\Domain\ReplicaReport;
use App\BackupReplica\Infrastructure\FileReplicaStore;
use App\BackupReplica\ReplicaOverview;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** The destination of the second copy and the files shared with deploy/backup/replicar.sh, against a temporary folder. */
final class BackupReplicaTest extends TestCase
{
    private const array SFTP = ['host' => 'nas.empresa.local', 'port' => 2222, 'user' => 'respaldo', 'secret' => "cl'ave \"ñ\" \$x", 'path' => 'inventario/copias de seguridad'];
    private const array SMB = ['host' => '192.168.1.20', 'user' => 'respaldo', 'secret' => 'x', 'container' => 'Respaldos$', 'path' => '', 'domain' => 'EMPRESA'];
    private const array S3 = ['endpoint' => 'https://s3.empresa.com:9000', 'region' => 'us-east-1', 'user' => 'AKIAPRUEBA', 'secret' => 'abcdefgh/+=', 'container' => 'mis-respaldos', 'path' => 'inventario'];
    private const array VALID = ['sftp' => self::SFTP, 'smb' => self::SMB, 's3' => self::S3];
    private const string REQUEST = '00000000-0000-4000-8000-000000000001';

    private string $dir;
    private FileReplicaStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/replica_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->store = new FileReplicaStore($this->dir, '/nonexistent');
    }

    protected function tearDown(): void
    {
        foreach (scandir($this->dir) ?: [] as $f) {
            if ('.' !== $f && '..' !== $f) {
                unlink("{$this->dir}/{$f}");
            }
        }
        rmdir($this->dir);
    }

    public function testEachKindIsAcceptedAndNeverShowsItsSecret(): void
    {
        foreach (self::VALID as $type => $data) {
            self::assertSame([], NetworkDestination::problems($type, $data), $type);
            $destination = NetworkDestination::from($type, $data);
            self::assertArrayNotHasKey('secret', $destination->visible());
            self::assertSame($data['secret'], $destination->withSecret()['secret']);
        }
        self::assertSame(445, NetworkDestination::from('smb', self::SMB)->visible()['port'], 'The usual port when none is given.');
        self::assertSame('nas.empresa.local:2222', NetworkDestination::from('sftp', self::SFTP)->server());
    }

    /** @param array<string, int|string|null> $change */
    #[DataProvider('badFields')]
    public function testWhatCouldChangeTheMeaningOfTheConfigurationIsRefused(string $type, array $change, string $field): void
    {
        self::assertSame([$field], NetworkDestination::problems($type, [...self::VALID[$type] ?? [], ...$change]));
    }

    /** @return iterable<string, array{string, array<string, int|string|null>, string}> */
    public static function badFields(): iterable
    {
        yield 'option of ssh as host' => ['sftp', ['host' => '-oProxyCommand=x'], 'host'];
        yield 'new line in the host' => ['sftp', ['host' => "nas\ntype = local"], 'host'];
        yield 'trailing new line' => ['sftp', ['host' => "nas\n"], 'host'];
        yield 'host with port' => ['sftp', ['host' => 'nas:22'], 'host'];
        yield 'new line in the password' => ['sftp', ['secret' => "a\nb"], 'secret'];
        yield 'no password' => ['sftp', ['secret' => null], 'secret'];
        yield 'port out of range' => ['sftp', ['port' => 70000], 'port'];
        yield 'climbs folders' => ['sftp', ['path' => 'a/../../etc'], 'path'];
        yield 'no folder' => ['sftp', ['path' => ''], 'path'];
        yield 'quote in the folder' => ['sftp', ['path' => 'a"b'], 'path'];
        yield 'colon in the folder' => ['smb', ['path' => 'a:b'], 'path'];
        yield 'folder too long' => ['smb', ['path' => str_repeat('a', 256)], 'path'];
        yield 'share with folders' => ['smb', ['container' => 'a/b'], 'container'];
        yield 'no share' => ['smb', ['container' => ''], 'container'];
        yield 'endpoint with user' => ['s3', ['endpoint' => 'https://u:p@s3.empresa.com'], 'endpoint'];
        yield 'endpoint of another scheme' => ['s3', ['endpoint' => 'file:///etc'], 'endpoint'];
        yield 'new line in the secret of S3' => ['s3', ['secret' => "abcdefgh\nendpoint = x"], 'secret'];
    }

    public function testTheRequestIsPrivateAndIsReadBack(): void
    {
        self::assertNull($this->store->pending());
        $this->request('sftp');
        self::assertSame(0o600, fileperms($this->dir.'/pendiente') & 0o777);
        $pending = $this->store->pending() ?? self::fail('The request is not read back.');
        self::assertSame(self::REQUEST, $pending['id']);
        self::assertEquals(['type' => 'sftp', ...self::SFTP, 'port' => '2222'], $pending['destination']->withSecret());
        self::assertNull($this->store->current(), 'It is not in use until the service accepts it.');

        $this->accept();
        self::assertNotNull($this->store->current());
        $this->store->remove();
        self::assertNull($this->store->current());
        self::assertSame([], glob($this->dir.'/*'));
    }

    public function testTheOverviewSaysWhatIsHappening(): void
    {
        $view = new ReplicaOverview($this->store);
        self::assertSame('unknown', $view->build(1000)['state'], 'The service never spoke.');
        $this->write('estado', "latido\t1000");
        self::assertSame('missing', $view->build(1010)['state']);
        self::assertSame('unknown', $view->build(2000)['state'], 'It stopped speaking.');

        $this->request('smb');
        self::assertSame([true, null], array_values(array_diff_key((array) $view->build(1010)['request'], ['destination' => 1])));
        unlink($this->dir.'/pendiente');
        $this->write('resultado', 'pedido='.self::REQUEST.' resultado=ERROR error=ACCESS_DENIED fecha=1005');
        self::assertSame(['pending' => false, 'destination' => null, 'error' => 'ACCESS_DENIED'], $view->build(1010)['request']);

        $this->request('smb');
        $this->accept();
        $this->write('resultado', 'pedido='.self::REQUEST.' resultado=OK error=- fecha=1006');
        self::assertSame(['starting', null], [$view->build(1010)['state'], $view->build(1010)['request']]);

        $this->write('estado', "latido\t1000\ncarpeta\tok\t990\t-\npantalla\tfalla\t900\tUNREACHABLE");
        $built = $view->build(1010);
        self::assertSame('failing', $built['state'], 'One good copy does not hide that the other fails.');
        $json = (string) json_encode($built);
        self::assertStringContainsString('"copy":{"state":"failing","last_ok":900,"error":"UNREACHABLE"}', $json);
        self::assertStringNotContainsString('secret', $json);

        $this->write('estado', "latido\t1000\ncarpeta\tok\t990\t-\npantalla\tok\t995\t-");
        self::assertSame('ok', $view->build(1010)['state']);
    }

    public function testAReportThatDoesNotParseIsIgnored(): void
    {
        self::assertNull(ReplicaReport::parse('anything'));
        self::assertSame([], ReplicaReport::parse("latido\t5\nraro\tok\t1\t-\ncarpeta\tx\t1\t-")?->targets);
    }

    private function request(string $type): void
    {
        $this->store->request(NetworkDestination::from($type, self::VALID[$type] ?? []), self::REQUEST);
    }

    private function accept(): void
    {
        rename($this->dir.'/pendiente', $this->dir.'/destino');
    }

    private function write(string $name, string $text): void
    {
        file_put_contents($this->dir.'/'.$name, $text."\n");
    }
}
