<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Esquema\PermisosLectura;
use PHPUnit\Framework\TestCase;

/** La cuenta de consulta nunca ve un secreto: ante la duda, la columna se oculta. */
final class PermisosLecturaTest extends TestCase
{
    public function testOcultaLasColumnasConSecretos(): void
    {
        foreach (['USU_Password_Hash', 'USU_2FA_Secret', 'USU_Codigo_Operador_Hash', 'PWH_Hash', 'PRT_Token_Hash',
            'TFC_Code_Hash', 'TRC_Code_Hash', 'SES_Refresh_Jti', 'TRV_Jti', 'LCL_Clave_Hash', 'LCL_Licencia_Clave',
            'LCL_Clave_Activacion', 'LIC_Clave_Activacion', 'LCL_Secreto_Enc', 'INT_AD_Bind_Password_Enc',
            'INT_Cuenta_Password_Enc', 'INT_Graph_Secret_Enc', 'IDK_Request_Hash'] as $columna) {
            self::assertTrue(PermisosLectura::esSecreta($columna), $columna);
        }
    }

    public function testUnaColumnaNuevaConFormaDeSecretoQuedaOcultaSinTocarNada(): void
    {
        self::assertTrue(PermisosLectura::esSecreta('XYZ_Api_Token'));
        self::assertTrue(PermisosLectura::esSecreta('xyz_clave_wifi'));
        self::assertTrue(PermisosLectura::esSecreta('XYZ_DATO_ENC'));
    }

    public function testMuestraLoQueNoEsSecreto(): void
    {
        // Sellos públicos del kardex (para verificar la cadena), etiquetas, banderas y fechas.
        foreach (['KDX_Hash', 'KDX_Hash_Anterior', 'SEL_Hash', 'MAC_Etiqueta_Clave', 'MAC_Pide_Secreto',
            'LCL_Ultimo_Cambio_Secreto', 'USU_Debe_Cambiar_Password', 'USU_Password_Cambiada_En',
            'ACT_Codigo_Interno', 'USU_Username', 'ADJ_Object_Key', 'IDK_Key'] as $columna) {
            self::assertFalse(PermisosLectura::esSecreta($columna), $columna);
        }
    }

    public function testNombreDeLaVistaDentroDelLimiteDeOracle(): void
    {
        self::assertSame('LEC_INV_USUARIO', PermisosLectura::vista('INV_USUARIO'));
        self::assertSame(128, mb_strlen(PermisosLectura::vista(str_repeat('T', 200))));
    }
}
