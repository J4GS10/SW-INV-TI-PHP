<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Directorio\TelefonoDirectorio;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Phones as Active Directory delivers them, in the formats seen in practice. */
final class TelefonoDirectorioTest extends TestCase
{
    /** @return iterable<string, array{?string, array{pais: ?string, numero: ?string, revisar: bool}}> */
    public static function formatos(): iterable
    {
        yield 'local de 8' => ['22220000', ['pais' => '502', 'numero' => '22220000', 'revisar' => false]];
        yield 'local con guion' => ['2222-0000', ['pais' => '502', 'numero' => '22220000', 'revisar' => false]];
        yield 'internacional' => ['+502 2222 0000', ['pais' => '502', 'numero' => '22220000', 'revisar' => false]];
        yield 'con 00' => ['00502 22220000', ['pais' => '502', 'numero' => '22220000', 'revisar' => false]];
        yield 'otro país' => ['+1 (305) 555-0100', ['pais' => '1', 'numero' => '3055550100', 'revisar' => false]];
        yield 'extensión: se guarda entero y se avisa' => ['2222 0000 ext 15', ['pais' => '502', 'numero' => '2222000015', 'revisar' => true]];
        yield 'demasiado largo: no se guarda y se avisa' => ['+502 2222 0000 ext 123456789', ['pais' => null, 'numero' => null, 'revisar' => true]];
        yield 'texto sin cifras: se avisa' => ['recepción', ['pais' => null, 'numero' => null, 'revisar' => true]];
        yield 'vacío' => [null, ['pais' => null, 'numero' => null, 'revisar' => false]];
        yield 'espacios' => ['   ', ['pais' => null, 'numero' => null, 'revisar' => false]];
    }

    /** @param array{pais: ?string, numero: ?string, revisar: bool} $esperado */
    #[DataProvider('formatos')]
    public function testElTelefonoDeAdSeSeparaOSeAvisa(?string $texto, array $esperado): void
    {
        self::assertSame($esperado, TelefonoDirectorio::separar($texto));
    }
}
