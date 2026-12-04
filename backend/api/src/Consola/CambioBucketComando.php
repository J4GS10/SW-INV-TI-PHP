<?php

declare(strict_types=1);

namespace App\Consola;

use App\Adjuntos\CambioDeBucket;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Points the attachments of an old bucket to the configured one (S3_BUCKET) after their binaries were copied.
 * Run by herramientas/migrar_bucket.sh; without --aplicar it only verifies.
 *
 *   php bin/console app:adjuntos:cambiar-bucket --desde=<bucket anterior> [--aplicar --operador="<quién>"]
 */
#[AsCommand('app:adjuntos:cambiar-bucket', 'Verifica que cada adjunto esté copiado en el bucket configurado y, con --aplicar, lo apunta a él (auditado).')]
final readonly class CambioBucketComando
{
    public function __construct(private CambioDeBucket $cambio)
    {
    }

    public function __invoke(
        OutputInterface $salida,
        #[Option('Bucket donde están hoy los adjuntos')] string $desde = '',
        #[Option('Cambia los registros si todos los archivos están copiados y son idénticos')] bool $aplicar = false,
        #[Option('Quién lo ejecuta (queda en la auditoría)')] string $operador = '',
    ): int {
        if ($aplicar && mb_strlen(trim($operador)) < 3) {
            $salida->writeln('<error>Indique quién lo ejecuta en --operador.</error>');

            return Command::INVALID;
        }
        try {
            $r = $aplicar ? $this->cambio->aplicar($desde, trim($operador)) : [...$this->cambio->verificar($desde), 'cambiados' => 0];
        } catch (\InvalidArgumentException $e) {
            $salida->writeln("<error>{$e->getMessage()}</error>");

            return Command::INVALID;
        }

        $salida->writeln("Adjuntos en {$desde}: {$r['total']}; verificados en {$this->cambio->destino()}: {$r['verificados']}.");
        foreach ($r['problemas'] as $problema) {
            $salida->writeln("  - {$problema}");
        }
        if ([] !== $r['problemas']) {
            $salida->writeln('<error>No se cambió nada: faltan archivos o no coinciden.</error>');

            return Command::FAILURE;
        }
        $salida->writeln($aplicar ? "Registros apuntados a {$this->cambio->destino()}: {$r['cambiados']} (auditado)." : 'Todo copiado. Use --aplicar para cambiar los registros.');

        return Command::SUCCESS;
    }
}
