<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\ErrorDominio;
use App\Dominio\Telefono;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TelefonoTest extends TestCase
{
    /** @return iterable<string, array{string, string, string}> */
    public static function validos(): iterable
    {
        yield 'Guatemala' => ['502', '55551234', '+50255551234'];
        yield 'Estados Unidos' => ['1', '2125551234', '+12125551234'];
        yield 'México' => ['52', '5512345678', '+525512345678'];
        yield 'Panamá con 7' => ['507', '2123456', '+5072123456'];
        yield 'Panamá con 8' => ['507', '61234567', '+50761234567'];
        yield 'Italia' => ['39', '0612345678', '+390612345678'];
        yield 'Suiza' => ['41', '441234567', '+41441234567'];
        yield 'con signo y espacios' => ['+502', '5555 12-34', '+50255551234'];
    }

    #[DataProvider('validos')]
    public function testUnTelefonoValidoTieneSuFormaE164(string $pais, string $numero, string $e164): void
    {
        self::assertSame($e164, Telefono::de($pais, $numero)->e164());
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalidos(): iterable
    {
        yield 'Guatemala corto' => ['502', '5555123'];
        yield 'Guatemala largo' => ['502', '555512345'];
        yield 'Estados Unidos corto' => ['1', '212555123'];
        yield 'país inexistente' => ['999', '55551234'];
        yield 'país vacío' => ['', '55551234'];
        yield 'número vacío' => ['502', ''];
        yield 'letras' => ['502', 'ABCDEFGH'];
    }

    #[DataProvider('invalidos')]
    public function testUnTelefonoInvalidoSeRechazaConPhoneInvalid(string $pais, string $numero): void
    {
        try {
            Telefono::de($pais, $numero);
            self::fail('Debió rechazarse');
        } catch (ErrorDominio $e) {
            self::assertSame('PHONE_INVALID', $e->getMessage());
        }
    }

    /** @return iterable<string, array{string, ?string}> */
    public static function textos(): iterable
    {
        yield 'internacional con guion' => ['+502 5555-1234', '+50255551234'];
        yield 'sin país (se asume Guatemala)' => ['5555 1234', '+50255551234'];
        yield 'con 00' => ['0050255551234', '+50255551234'];
        yield 'país sin signo' => ['50255551234', '+50255551234'];
        yield 'paréntesis' => ['(502) 5555 1234', '+50255551234'];
        yield 'Estados Unidos' => ['+1 (212) 555-1234', '+12125551234'];
        yield 'España' => ['+34 912 345 678', '+34912345678'];
        yield 'con extensión' => ['5555 1234 ext 99', null];
        yield 'texto sin número' => ['llamar a recepción', null];
        yield 'vacío' => ['', null];
    }

    #[DataProvider('textos')]
    public function testElTextoLibreSeSeparaEnPaisYNumero(string $texto, ?string $e164): void
    {
        self::assertSame($e164, Telefono::desdeTexto($texto)?->e164());
    }

    public function testLosCamposDeUnaEntradaSeNormalizanJuntos(): void
    {
        self::assertSame(['PER_Telefono_Pais' => '502', 'PER_Telefono_Numero' => '55551234', 'x' => 1],
            Telefono::normalizarCampos(['PER_Telefono_Pais' => '+502', 'PER_Telefono_Numero' => '5555-1234', 'x' => 1], 'PER'));
        self::assertSame(['PRV_Telefono_Pais' => null, 'PRV_Telefono_Numero' => null],
            Telefono::normalizarCampos(['PRV_Telefono_Pais' => '502', 'PRV_Telefono_Numero' => ' '], 'PRV'));
        self::assertSame(['PER_Nombre' => 'Ana'], Telefono::normalizarCampos(['PER_Nombre' => 'Ana'], 'PER'));
        $this->expectExceptionMessage('PHONE_INVALID');
        Telefono::normalizarCampos(['PER_Telefono_Numero' => '55551234'], 'PER');
    }

    public function testFormaLegible(): void
    {
        self::assertSame('+502 5555 1234', Telefono::de('502', '55551234')->internacional());
        self::assertSame('+1 2125 5512 34', Telefono::de('1', '2125551234')->internacional());
        self::assertSame('+502 5555 1234', Telefono::legible('+50255551234'));
        self::assertSame('', Telefono::legible(null));
    }
}
