<?php

declare(strict_types=1);

namespace App\HighAvailability\Infrastructure;

use App\HighAvailability\HaAgentReport;
use App\HighAvailability\HaPlan;
use App\HighAvailability\HaStateStore;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Files shared with the ha_agente container through the ha_estado volume (deploy/ha/agente.sh):
 * `deseado` is written here, `aplicado` and `estado` by the agent.
 */
final readonly class FileHaStateStore implements HaStateStore
{
    private string $dir;

    public function __construct(
        #[Autowire(env: 'default::HA_STATE_DIR')] ?string $dir,
        #[Autowire('%kernel.project_dir%/var/ha')] string $defaultDir,
    ) {
        $this->dir = rtrim($dir ?? $defaultDir, '/');
    }

    public function writeDesired(HaPlan $plan): void
    {
        if (!is_dir($this->dir) && !@mkdir($this->dir, 0o755, true) && !is_dir($this->dir)) {
            throw new \RuntimeException("HA state directory not available: {$this->dir}");
        }
        $tmp = "{$this->dir}/.deseado.".bin2hex(random_bytes(4));
        if (false === @file_put_contents($tmp, $plan->toAgentLine()."\n") || !@rename($tmp, "{$this->dir}/deseado")) {
            @unlink($tmp);
            throw new \RuntimeException("HA plan could not be written in {$this->dir}");
        }
    }

    public function readDesired(): ?HaPlan
    {
        $text = $this->read('deseado');

        return null === $text ? null : HaPlan::fromAgentLine($text);
    }

    public function readApplied(): ?array
    {
        $text = $this->read('aplicado');
        if (null === $text || 1 !== preg_match('/^pedido=(\S+) resultado=(OK|ERROR) copias=(\d) fecha=(\d+) mensaje=(.*)$/s', trim($text), $m)) {
            return null;
        }

        return ['requestId' => $m[1], 'ok' => 'OK' === $m[2], 'copies' => (int) $m[3], 'at' => (int) $m[4], 'message' => trim($m[5])];
    }

    public function readReport(): ?HaAgentReport
    {
        $text = $this->read('estado');

        return null === $text ? null : HaAgentReport::parse($text);
    }

    private function read(string $name): ?string
    {
        $path = "{$this->dir}/{$name}";
        if (!is_file($path)) {
            return null;
        }
        $text = @file_get_contents($path, length: 65536);

        return false === $text ? null : $text;
    }
}
