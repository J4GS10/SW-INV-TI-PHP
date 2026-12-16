<?php

declare(strict_types=1);

/*
 * Datos de qa/carga.sh, dentro de la instalación aislada y como dueño del esquema: 500 cuentas en cuatro sedes,
 * 10.000 equipos y un consumible por sede. Imprime el catálogo que usa carga.js. Con «verificar» compara la base
 * con lo que la API confirmó (/salida/resumen.json).
 */

use App\Db\SesionOracleMiddleware;
use App\Dominio\Ident;
use App\Seguridad\Contrasenas;
use Doctrine\DBAL\DriverManager;

require '/app/vendor/autoload.php';

const EXISTENCIAS = 100000;
$e = static fn (string $k): string => (string) (getenv($k) ?: '');
$servicio = $e('ORACLE_SERVICE_NAME') ?: 'XEPDB1';
$c = DriverManager::getConnection([
    'driver' => 'oci8', 'host' => $e('ORACLE_HOST'), 'port' => 1521, 'dbname' => $servicio, 'servicename' => $servicio, 'service' => true,
    'user' => $e('ORACLE_SCHEMA_OWNER'), 'password' => $e('ORACLE_PASSWORD'), 'charset' => 'AL32UTF8', 'driverOptions' => ['exclusive' => true],
]);
foreach (SesionOracleMiddleware::sentencias('', '') as $sql) {
    $c->executeStatement($sql);
}
$uno = static fn (string $sql, array $p = []): int => (int) $c->fetchOne($sql, $p);

if ('verificar' === ($argv[1] ?? '')) {
    $r = json_decode((string) file_get_contents('/salida/resumen.json'), true, 512, \JSON_THROW_ON_ERROR)['confirmado'];
    $pruebas = [
        'Altas confirmadas y activos creados' => [$r['altas'], $uno('SELECT COUNT(*) FROM "INV_ACTIVO" WHERE "ACT_Serie_Fabricante" LIKE \'K6-%\'')],
        'Entregas confirmadas y movimientos' => [$r['entregas'], $uno('SELECT COUNT(*) FROM "INV_MOVIMIENTO"')],
        'Salidas confirmadas y registradas' => [$r['salidas'], $uno('SELECT COUNT(*) FROM "INV_MOVIMIENTO_CONSUMIBLE" WHERE "MOC_Motivo" = \'K6\'')],
        'Existencias del consumible' => [4 * EXISTENCIAS - $r['salidas'], $uno('SELECT SUM("CON_Stock_Actual") FROM "INV_CONSUMIBLE" WHERE "CON_Nombre" LIKE \'K6 %\'')],
        'Códigos internos repetidos' => [0, $uno('SELECT COUNT(*) FROM (SELECT 1 FROM "INV_ACTIVO" GROUP BY "ACT_Codigo_Interno" HAVING COUNT(*) > 1)')],
        'Equipos entregados a dos personas' => [0, $uno('SELECT COUNT(*) FROM (SELECT 1 FROM "INV_MOVIMIENTO" WHERE "MOV_Fecha_Devolucion" IS NULL GROUP BY "ACT_Activo" HAVING COUNT(*) > 1)')],
        'Huecos en la secuencia del kardex' => [0, $uno('SELECT NVL(MAX("KDX_Secuencia") - MIN("KDX_Secuencia") + 1 - COUNT(*), 0) FROM "INV_KARDEX" WHERE "KDX_Secuencia" IS NOT NULL')],
    ];
    $mal = 0;
    foreach ($pruebas as $nombre => [$esperado, $real]) {
        printf("  [%s] %s: %d / %d\n", $esperado === $real ? 'ok' : 'XX', $nombre, $esperado, $real);
        $mal += $esperado === $real ? 0 : 1;
    }
    printf("  Kardex: %d líneas.\n", $uno('SELECT COUNT(*) FROM "INV_KARDEX"'));
    exit($mal > 0 ? 1 : 0);
}

$c->executeStatement('UPDATE "SYS_CONFIGURACION" SET "SYS_Mfa_Required" = 0');
$c->executeStatement('INSERT INTO "INV_PAIS" ("PAI_Nombre", "PAI_Codigo_ISO") SELECT \'Guatemala\', \'GT\' FROM DUAL WHERE NOT EXISTS (SELECT 1 FROM "INV_PAIS" WHERE "PAI_Codigo_ISO" = \'GT\')');
$c->executeStatement('INSERT INTO "INV_ESTADO" ("EST_Nombre", "PAI_Pais") SELECT \'K6 Estado\', MAX("PAI_Pais") FROM "INV_PAIS"');
$c->executeStatement('INSERT INTO "INV_MUNICIPIO" ("MUN_Nombre", "EST_Estado") SELECT \'K6 Municipio\', MAX("EST_Estado") FROM "INV_ESTADO"');
$sedes = [];
for ($n = 1; $n <= 4; ++$n) {
    $c->executeStatement('INSERT INTO "INV_SEDE" ("SED_Nombre", "MUN_Municipio") SELECT :n, MAX("MUN_Municipio") FROM "INV_MUNICIPIO"', ['n' => "K6 Sede {$n}"]);
    $id = $uno('SELECT "SED_Sede" FROM "INV_SEDE" WHERE "SED_Nombre" = :n', ['n' => "K6 Sede {$n}"]);
    $c->executeStatement('INSERT INTO "INV_EDIFICIO" ("EDI_Nombre", "SED_Sede") VALUES (:n, :s)', ['n' => "K6 Edificio {$n}", 's' => $id]);
    $c->executeStatement('INSERT INTO "INV_NIVEL" ("NIV_Numero_Piso", "EDI_Edificio") SELECT :n, MAX("EDI_Edificio") FROM "INV_EDIFICIO"', ['n' => "K6 N{$n}"]);
    $c->executeStatement('INSERT INTO "INV_AREA" ("ARE_Nombre", "ARE_Tipo_Acceso", "NIV_Nivel") SELECT :n, \'PUBLICO\', MAX("NIV_Nivel") FROM "INV_NIVEL"', ['n' => "K6 Área {$n}"]);
    $c->executeStatement('INSERT INTO "INV_CONSUMIBLE" ("CON_Nombre", "CON_Unidad", "CON_Stock_Actual", "CON_Stock_Minimo", "CON_Activo", "SED_Sede") VALUES (:n, \'unidad\', :x, 5, 1, :s)',
        ['n' => "K6 Tóner {$n}", 'x' => EXISTENCIAS, 's' => $id]);
    $sedes[] = ['sede' => $id, 'area' => $uno('SELECT "ARE_Area" FROM "INV_AREA" WHERE "ARE_Nombre" = :n', ['n' => "K6 Área {$n}"]),
        'consumible' => $uno('SELECT "CON_Consumible" FROM "INV_CONSUMIBLE" WHERE "CON_Nombre" = :n', ['n' => "K6 Tóner {$n}"])];
}
if (0 === $uno('SELECT COUNT(*) FROM "INV_CARGO"')) {
    $c->executeStatement('INSERT INTO "INV_CARGO" ("CAR_Nombre", "CAR_Es_Jefatura") VALUES (\'Colaborador\', 0)');
}
foreach (['K6 Nuevo' => 'KSIX', 'K6 Base' => 'KBAS'] as $tipo => $prefijo) {
    $c->executeStatement('INSERT INTO "INV_TIPO_ACTIVO" ("TAC_Nombre", "TAC_Prefijo", "TAC_Clase", "TAC_Aplica_Depreciacion") VALUES (:n, :p, \'COMPUTO\', 1)', ['n' => $tipo, 'p' => $prefijo]);
    $c->executeStatement('INSERT INTO "INV_MARCA" ("MAR_Nombre") VALUES (:n)', ['n' => $tipo]);
    $c->executeStatement('INSERT INTO "INV_MODELO" ("MOD_Nombre", "MAR_Marca", "TAC_Tipo_Activo") SELECT :n, m."MAR_Marca", t."TAC_Tipo_Activo" FROM "INV_MARCA" m, "INV_TIPO_ACTIVO" t '
        .'WHERE m."MAR_Nombre" = :n AND t."TAC_Nombre" = :n', ['n' => $tipo]);
}
$estado = $uno('SELECT MIN("EOP_Estado_Operativo") FROM "INV_ESTADO_OPERATIVO" WHERE "EOP_Nombre" = \'En Bodega\'');
foreach ($sedes as $n => $s) {
    $c->executeStatement(
        'INSERT INTO "INV_ACTIVO" ("ACT_Activo", "ACT_Codigo_Interno", "ACT_Serie_Fabricante", "ACT_Hostname", "ACT_Fecha_Compra", "ACT_Costo", '
        .'"MOD_Modelo", "TAC_Tipo_Activo", "EOP_Estado_Operativo", "SED_Sede", "ACT_MAR_Brand") '
        .'SELECT LOWER(RAWTOHEX(SYS_GUID())), \'KBAS\'||LPAD(d.n, 5, \'0\'), \'BASE-\'||d.n, \'HOST-\'||d.n, DATE \'2025-01-01\' + MOD(d.n, 600), 500 + MOD(d.n, 900), '
        .'mo."MOD_Modelo", mo."TAC_Tipo_Activo", :e, :s, mo."MAR_Marca" FROM (SELECT :desde + LEVEL n FROM DUAL CONNECT BY LEVEL <= 2500) d, "INV_MODELO" mo WHERE mo."MOD_Nombre" = \'K6 Base\'',
        ['e' => $estado, 's' => $s['sede'], 'desde' => 2500 * $n], ['e' => Doctrine\DBAL\ParameterType::INTEGER, 's' => Doctrine\DBAL\ParameterType::INTEGER, 'desde' => Doctrine\DBAL\ParameterType::INTEGER],
    );
}

// La misma contraseña al azar para todas: se guarda una sola huella, pero cada inicio de sesión la calcula completa.
$hash = Contrasenas::hashear($e('CLAVE'));
$cuentas = [];
for ($i = 1; $i <= 500; ++$i) {
    $rol = 1 === $i ? 'AUDITOR' : (0 === $i % 10 ? 'ADMIN_TI' : (0 === $i % 2 ? 'TECNICO' : 'CONSULTA'));
    $s = $sedes[intdiv($i, 2) % 4];
    $persona = Ident::nuevo();
    $usuario = Ident::nuevo();
    $c->executeStatement('INSERT INTO "INV_PERSONA" ("PER_Persona", "PER_Primer_Nombre", "PER_Primer_Apellido", "PER_Email_Corporativo", "PER_Estado", "DEP_Departamento", "CAR_Cargo", "SED_Sede") '
        .'SELECT :id, \'Carga\', :a, :correo, 1, (SELECT MIN("DEP_Departamento") FROM "INV_DEPARTAMENTO" WHERE "DEP_Activo" = 1), (SELECT MIN("CAR_Cargo") FROM "INV_CARGO"), :s FROM DUAL',
        ['id' => $persona, 'a' => "Persona {$i}", 'correo' => "carga{$i}@carga.inventario.local", 's' => $s['sede']]);
    $c->executeStatement('INSERT INTO "INV_USUARIO" ("USU_Usuario", "USU_Username", "USU_Password_Hash", "USU_Rol", "USU_Estado", "USU_SSO_Habilitado", "USU_Intentos_Fallidos", '
        .'"USU_Bloqueos_Consecutivos", "USU_Debe_Cambiar_Password", "USU_2FA_Habilitado", "USU_Alcance_Global", "PER_Persona") VALUES (:id, :u, :h, :rol, 1, 0, 0, 0, 0, 0, :g, :p)',
        ['id' => $usuario, 'u' => "carga{$i}", 'h' => $hash, 'rol' => $rol, 'g' => 'AUDITOR' === $rol ? 1 : 0, 'p' => $persona]);
    if ('AUDITOR' !== $rol) {
        $c->executeStatement('INSERT INTO "INV_USUARIO_SEDE" ("USU_Usuario", "SED_Sede") VALUES (:u, :s)', ['u' => $usuario, 's' => $s['sede']]);
    }
    $cuentas[] = ['usuario' => "carga{$i}", 'rol' => $rol, 'persona' => $persona, ...$s];
}
$c->executeStatement('BEGIN DBMS_STATS.GATHER_SCHEMA_STATS(USER); END;');

echo json_encode([
    'cuentas' => $cuentas, 'estado' => $estado,
    'tipo' => $uno('SELECT "TAC_Tipo_Activo" FROM "INV_TIPO_ACTIVO" WHERE "TAC_Nombre" = \'K6 Nuevo\''),
    'modelo' => $uno('SELECT "MOD_Modelo" FROM "INV_MODELO" WHERE "MOD_Nombre" = \'K6 Nuevo\''),
    'asignacion' => $uno('SELECT MIN("TMO_Tipo_Movimiento") FROM "INV_TIPO_MOVIMIENTO" WHERE "TMO_Nombre" = \'Asignación\''),
]);
