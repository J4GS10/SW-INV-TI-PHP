<?php

declare(strict_types=1);

namespace App\Operations\Infrastructure;

use App\Operations\Ports\ResourceReadingStore;
use App\Operations\ResourceReading;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/** A file in the ha_estado volume, next to the agent's report: the worker writes it and every copy of the API reads it. */
final readonly class FileResourceReadingStore implements ResourceReadingStore
{
    private string $file;

    public function __construct(
        #[Autowire(env: 'default::HA_STATE_DIR')] ?string $dir,
        #[Autowire('%kernel.project_dir%/var/ha')] string $defaultDir,
    ) {
        $this->file = rtrim($dir ?? $defaultDir, '/').'/recursos.json';
    }

    public function save(ResourceReading $reading): void
    {
        $dir = \dirname($this->file);
        if (!is_dir($dir) && !@mkdir($dir, 0o755, true) && !is_dir($dir)) {
            throw new \RuntimeException("Resource reading directory not available: {$dir}");
        }
        // Atomic replacement: nobody reads half a file.
        $tmp = $this->file.'.'.bin2hex(random_bytes(4));
        if (false === @file_put_contents($tmp, json_encode($reading->toArray(), \JSON_THROW_ON_ERROR)) || !@rename($tmp, $this->file)) {
            @unlink($tmp);
            throw new \RuntimeException("Resource reading could not be written in {$dir}");
        }
    }

    public function last(): ?ResourceReading
    {
        $text = is_file($this->file) ? @file_get_contents($this->file, length: 8192) : false;
        $data = false === $text ? null : json_decode($text, true);

        return \is_array($data) ? ResourceReading::fromArray($data) : null;
    }
}
