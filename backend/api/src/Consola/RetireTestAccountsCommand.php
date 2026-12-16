<?php

declare(strict_types=1);

namespace App\Consola;

use App\Dominio\ErrorDominio;
use App\Organizacion\TestAccountsRetirement;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Attribute\Option;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** Runs from herramientas/desplegar.sh retirar-pruebas, the last step before giving people access. */
#[AsCommand('app:test-accounts:retire', 'Desactiva las cuentas de prueba y cierra sus sesiones antes del uso real (queda auditado).')]
final readonly class RetireTestAccountsCommand
{
    private const array EXPLANATIONS = [
        'NO_OTHER_SUPER_ADMIN' => 'No queda otro administrador del sistema que ya haya puesto su propia contraseña. Entre con la cuenta raíz, cámbiela y repita. No se cambió nada.',
        'OPERATOR_REQUIRED' => 'Indique quién lo ejecuta con --operador="…".',
    ];

    public function __construct(private TestAccountsRetirement $retirement)
    {
    }

    public function __invoke(OutputInterface $output, #[Option('Quién lo ejecuta (queda en la auditoría)')] string $operador = ''): int
    {
        try {
            $result = $this->retirement->retire($operador);
        } catch (ErrorDominio $e) {
            $output->writeln('<error>'.(self::EXPLANATIONS[$e->detalle] ?? $e->detalle).'</error>');

            return Command::FAILURE;
        }
        $output->writeln([] === $result['retired'] ? 'No hay cuentas de prueba activas.' : 'Cuentas de prueba desactivadas: '.implode(', ', $result['retired']).'.');
        if ($result['it_administrators'] < 2) {
            $output->writeln("Falta: hay {$result['it_administrators']} administradores de TI activos con su propia contraseña y hacen falta dos, porque nadie aprueba lo que pide él mismo.");
        }

        return Command::SUCCESS;
    }
}
