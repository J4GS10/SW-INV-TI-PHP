<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Dominio\ErrorDominio;
use App\Dominio\NationalId;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class NationalIdTest extends TestCase
{
    public function testTheSameDocumentHasOneFormAndAHintThatDoesNotRevealIt(): void
    {
        // 1·2+2·3+3·4+4·5+5·6+6·7+7·8+8·9 = 240; 240 mod 11 = 9.
        $id = NationalId::of('gt', '1234 56789 0101');
        self::assertSame(['GT', '1234567890101', 'documento:GT:1234567890101', '•••• 5678'], [$id->country, $id->number, $id->key(), $id->hint()]);
        self::assertSame('•••• 678', NationalId::of('PE', '12345678')->hint());
        self::assertSame('AB12345', NationalId::of('CH', 'ab-123.45')->number);
    }

    #[DataProvider('invalid')]
    public function testRejectsWhatIsNotADocumentOfThatCountry(string $country, string $number): void
    {
        $this->expectException(ErrorDominio::class);
        NationalId::of($country, $number);
    }

    /** @return iterable<string, array{string, string}> */
    public static function invalid(): iterable
    {
        yield 'dígito verificador' => ['GT', '1234567880101'];
        yield 'departamento inexistente' => ['GT', '1234567892301'];
        yield 'DPI corto' => ['GT', '12345678'];
        yield 'DNI con letras' => ['PE', '1234567A'];
        yield 'país mal escrito' => ['GTM', '1234567890101'];
        yield 'otro país, muy corto' => ['CH', 'A1'];
    }
}
