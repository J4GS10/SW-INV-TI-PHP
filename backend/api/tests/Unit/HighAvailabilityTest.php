<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\HighAvailability\ChangeHaPlan;
use App\HighAvailability\HaAgentReport;
use App\HighAvailability\HaAgentUnavailable;
use App\HighAvailability\HaNotEnoughResources;
use App\HighAvailability\HaOverview;
use App\HighAvailability\HaPlan;
use App\HighAvailability\Infrastructure\FileHaStateStore;
use PHPUnit\Framework\TestCase;

/** The plan, the agent's files (deploy/ha/agente.sh) and the capacity check, against a temporary folder. */
final class HighAvailabilityTest extends TestCase
{
    private string $dir;
    private FileHaStateStore $store;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir().'/ha_'.bin2hex(random_bytes(4));
        mkdir($this->dir);
        $this->store = new FileHaStateStore($this->dir, '/nonexistent');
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

    public function testThePlanLineHasTheExactShapeTheAgentAccepts(): void
    {
        $plan = HaPlan::request(3);
        self::assertMatchesRegularExpression(
            '/^copias=[1-4] pedido=[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/', $plan->toAgentLine());
        self::assertEquals($plan, HaPlan::fromAgentLine($plan->toAgentLine()."\n"));
        self::assertNull(HaPlan::fromAgentLine('copias=5 pedido=00000000-0000-4000-8000-000000000000'));
        self::assertNull(HaPlan::fromAgentLine('copias=2 pedido=x; rm -rf /'));
    }

    public function testCopiesOutOfRangeAreRejected(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        HaPlan::request(5);
    }

    public function testWithoutAnAgentNothingIsWritten(): void
    {
        try {
            (new ChangeHaPlan($this->store))->execute(2, time());
            self::fail('Expected HaAgentUnavailable');
        } catch (HaAgentUnavailable) {
            self::assertFileDoesNotExist($this->dir.'/deseado');
        }

        $this->agentReport(time() - 120, 16);
        $this->expectException(HaAgentUnavailable::class);
        (new ChangeHaPlan($this->store))->execute(2, time());
    }

    public function testTheServerMemoryCapsTheCopies(): void
    {
        self::assertSame(1, ChangeHaPlan::maxCopiesFor(4 * 1_073_741_824));
        self::assertSame(2, ChangeHaPlan::maxCopiesFor(8 * 1_073_741_824));
        self::assertSame(4, ChangeHaPlan::maxCopiesFor(32 * 1_073_741_824));
        self::assertSame(4, ChangeHaPlan::maxCopiesFor(0));

        $this->agentReport(time(), 8);
        try {
            (new ChangeHaPlan($this->store))->execute(3, time());
            self::fail('Expected HaNotEnoughResources');
        } catch (HaNotEnoughResources $e) {
            self::assertSame(2, $e->maxCopies);
        }
    }

    public function testTheOverviewFollowsThePlanAndTheAgentAnswer(): void
    {
        $this->agentReport(time(), 16, "api_php\tinventario-api_php-1\trunning\tUp 2 hours (healthy)\n"
            ."api_php\tinventario-api_php-2\trunning\tUp 3 seconds (health: starting)\n"
            ."oracle\tinventario-oracle-1\trunning\tUp 2 hours (healthy)");
        $plan = (new ChangeHaPlan($this->store))->execute(2, time());

        $view = (new HaOverview($this->store))->build(time());
        self::assertTrue($view['agent']['alive']);
        self::assertSame(2, $view['copies']);
        self::assertTrue($view['pending']);
        $api = $view['services'][0];
        self::assertSame(['api_php', 2, 1], [$api['service'], $api['expected'], $api['healthy']]);
        self::assertSame(1, $view['services'][5]['expected']);

        file_put_contents($this->dir.'/aplicado', "pedido={$plan->requestId} resultado=OK copias=2 fecha=".time()." mensaje=Container started\n");
        $view = (new HaOverview($this->store))->build(time());
        self::assertFalse($view['pending']);
        self::assertSame(['ok' => true, 'copies' => 2, 'at' => $view['applied']['at'], 'message' => null, 'current' => true], $view['applied']);
    }

    public function testTheEngineSaysWhetherClientAddressesReachTheSystem(): void
    {
        self::assertNull((new HaOverview($this->store))->build(time())['host']['client_ip_visible'], 'Sin agente no se sabe.');

        file_put_contents($this->dir.'/estado', "latido\t".time()."\nequipo\t8\t1024\tDocker Desktop\n");
        $host = (new HaOverview($this->store))->build(time())['host'];
        self::assertSame(['Docker Desktop', false], [$host['engine'], $host['client_ip_visible']]);

        file_put_contents($this->dir.'/estado', "latido\t".time()."\nequipo\t8\t1024\tUbuntu 24.04.3 LTS\n");
        self::assertTrue((new HaOverview($this->store))->build(time())['host']['client_ip_visible']);

        // Un agente anterior (sin el motor) no permite afirmar nada.
        file_put_contents($this->dir.'/estado', "latido\t".time()."\nequipo\t8\t1024\n");
        self::assertNull((new HaOverview($this->store))->build(time())['host']['client_ip_visible']);
    }

    public function testTheReportCarriesWhatEachContainerUses(): void
    {
        $this->agentReport(time(), 16, "oracle\tinventario-oracle-1\trunning\tUp 2 hours (healthy)\n"
            ."backup_db\tinventario-backup_db-1\trunning\tUp 2 minutes (health: starting)\n"
            ."uso\tinventario-oracle-1\t120.50%\t1.5GiB\t3GiB\nuso\tinventario-redis-1\t0.30%\t512KiB\t256MiB");
        $view = (new HaOverview($this->store))->build(time());
        $byName = array_column($view['services'], null, 'service');

        self::assertSame(['cpu_percent' => 120.5, 'memory_bytes' => 1_610_612_736, 'memory_limit_bytes' => 3_221_225_472], $byName['oracle']['containers'][0]['usage']);
        self::assertTrue($byName['backup_db']['containers'][0]['starting']);
        self::assertSame(0, $byName['backup_replica']['healthy'], 'Every installation has it: without a container it is down.');
        // 120.8 % of one processor over the 8 of the server.
        self::assertSame([15.1, 1_610_612_736 + 524_288], [$view['host']['cpu_used_percent'], $view['host']['memory_used_bytes']]);
    }

    public function testAnUnreadableReportMeansNoAgent(): void
    {
        self::assertNull(HaAgentReport::parse("basura\n"));
        self::assertFalse((new HaOverview($this->store))->build(time())['agent']['alive']);
    }

    private function agentReport(int $heartbeat, int $memoryGib, string $containers = ''): void
    {
        file_put_contents($this->dir.'/estado', "latido\t{$heartbeat}\nequipo\t8\t".($memoryGib * 1_073_741_824)."\n{$containers}\n");
    }
}
