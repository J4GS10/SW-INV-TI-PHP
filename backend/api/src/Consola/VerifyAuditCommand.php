<?php

declare(strict_types=1);

namespace App\Consola;

use App\Security\AuditSeal;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Output\OutputInterface;

/** For an external audit: checks every block of the audit against its seal. */
#[AsCommand('app:audit:verify', 'Comprueba toda la auditoría contra su sello encadenado.')]
final readonly class VerifyAuditCommand
{
    public function __construct(private AuditSeal $seal)
    {
    }

    public function __invoke(OutputInterface $output): int
    {
        $result = $this->seal->verify(null);
        if ([] !== $result['broken']) {
            $output->writeln('<error>No coinciden con su sello los bloques: '.implode(', ', $result['broken']).'.</error>');

            return Command::FAILURE;
        }
        $output->writeln("Auditoría íntegra: {$result['checked']} bloques comprobados.");

        return Command::SUCCESS;
    }
}
