<?php

declare(strict_types=1);

namespace App\Esquema;

use Doctrine\DBAL\Connection;

/**
 * Permisos de la cuenta de consulta (INVENTARIO_LECTURA): solo SELECT, para reportes y revisión con
 * SQL Developer o DBeaver por un túnel SSH.
 *
 * - Ve todas las sedes: no puede fijar el contexto de la aplicación (no recibe EXECUTE sobre INV_CTX),
 *   y sin contexto las políticas VPD no filtran.
 * - No ve secretos: una tabla con columnas de secreto (hash, contraseña, secreto, cifrado, clave, token,
 *   JTI) se le muestra como la vista LEC_<tabla> sin esas columnas. Ante la duda se oculta: una columna
 *   nueva con forma de secreto queda fuera sola; solo las de {@see self::NO_SON_SECRETO} se muestran.
 * - Nada de DML, paquetes, el centinela del kardex ni el registro de migraciones.
 *
 * Convergente, como {@see PermisosEjecucion}: crea o rehace las vistas que cambian, concede lo que
 * falta y revoca lo que sobra.
 */
final readonly class PermisosLectura
{
    public const string PREFIJO_VISTA = 'LEC_';
    /** Con forma de secreto (en mayúsculas). */
    private const string PATRON_SECRETO = '/(HASH|PASSWORD|SECRET|_ENC$|CLAVE|TOKEN|JTI)/';
    /** Coinciden con el patrón pero no guardan un secreto: sellos públicos del kardex, etiquetas, banderas y fechas. */
    public const array NO_SON_SECRETO = [
        'KDX_HASH', 'KDX_HASH_ANTERIOR', 'SEL_HASH',
        'MAC_ETIQUETA_CLAVE', 'MAC_ETIQUETA_SECRETO', 'MAC_PIDE_CLAVE', 'MAC_PIDE_SECRETO',
        'LCL_ULTIMO_CAMBIO_SECRETO', 'USU_DEBE_CAMBIAR_PASSWORD', 'USU_PASSWORD_CAMBIADA_EN',
    ];

    public function __construct(private Connection $conexion)
    {
    }

    public static function esSecreta(string $columna): bool
    {
        $c = strtoupper($columna);

        return 1 === preg_match(self::PATRON_SECRETO, $c) && !\in_array($c, self::NO_SON_SECRETO, true);
    }

    public static function vista(string $tabla): string
    {
        return mb_substr(self::PREFIJO_VISTA.$tabla, 0, 128);
    }

    public function existe(string $usuario): bool
    {
        return false !== $this->conexion->fetchOne('SELECT 1 FROM all_users WHERE username = :u', ['u' => strtoupper($usuario)]);
    }

    /** @return list<string> cambios (vacía si ya estaban) */
    public function conceder(string $usuario): array
    {
        $usuario = strtoupper($usuario);
        if (1 !== preg_match('/^[A-Z][A-Z0-9_$#]{0,127}$/', $usuario)) {
            throw new \InvalidArgumentException("Usuario de consulta inválido: {$usuario}");
        }
        if (!$this->existe($usuario)) {
            throw new \RuntimeException("No existe el usuario de consulta {$usuario}.");
        }
        $plan = $this->plan();
        $cambios = $this->vistas($plan['vistas']);
        $esperados = $plan['objetos'];
        $actuales = [];
        foreach ($this->conexion->fetchAllAssociative('SELECT table_name, privilege FROM user_tab_privs_made WHERE grantee = :u', ['u' => $usuario]) as $f) {
            $actuales[(string) $f['TABLE_NAME']][] = (string) $f['PRIVILEGE'];
        }
        foreach ($esperados as $objeto) {
            if (!\in_array('SELECT', $actuales[$objeto] ?? [], true)) {
                $this->conexion->executeStatement("GRANT SELECT ON \"{$objeto}\" TO \"{$usuario}\"");
                $cambios[] = "concedido SELECT sobre {$objeto}";
            }
        }
        foreach ($actuales as $objeto => $privilegios) {
            $sobran = \in_array($objeto, $esperados, true) ? array_values(array_diff($privilegios, ['SELECT'])) : $privilegios;
            if ([] !== $sobran) {
                $this->conexion->executeStatement('REVOKE '.implode(', ', $sobran)." ON \"{$objeto}\" FROM \"{$usuario}\"");
                $cambios[] = 'revocado '.implode(', ', $sobran)." sobre {$objeto}";
            }
        }

        return $cambios;
    }

    /**
     * Qué puede leer: cada tabla sin secretos tal cual; la que tiene secretos, por su vista LEC_.
     * Una tabla en la que todo es secreto no se expone.
     *
     * @return array{objetos: list<string>, vistas: array<string, array{tabla: string, columnas: list<string>}>}
     */
    public function plan(): array
    {
        $objetos = [];
        $vistas = [];
        foreach ($this->columnasPorTabla() as $tabla => $columnas) {
            $visibles = array_values(array_filter($columnas, static fn (string $c): bool => !self::esSecreta($c)));
            if ([] === $visibles) {
                continue;
            }
            if (\count($visibles) === \count($columnas)) {
                $objetos[] = $tabla;
                continue;
            }
            $vista = self::vista($tabla);
            $vistas[$vista] = ['tabla' => $tabla, 'columnas' => $visibles];
            $objetos[] = $vista;
        }

        return ['objetos' => $objetos, 'vistas' => $vistas];
    }

    /** @return array<string, list<string>> tabla => columnas en su orden; solo las tablas de la aplicación */
    private function columnasPorTabla(): array
    {
        $tablas = [];
        foreach ($this->conexion->fetchAllAssociative(
            'SELECT c.table_name, c.column_name FROM user_tab_columns c JOIN user_tables t ON t.table_name = c.table_name ORDER BY c.table_name, c.column_id') as $f) {
            $tabla = (string) $f['TABLE_NAME'];
            if (\in_array($tabla, PermisosEjecucion::TABLAS_PROTEGIDAS, true) || 1 === preg_match('/^SYS_(EXPORT|IMPORT|SQL_FILE)_/', $tabla)) {
                continue;
            }
            $tablas[$tabla][] = (string) $f['COLUMN_NAME'];
        }

        return $tablas;
    }

    /**
     * @param array<string, array{tabla: string, columnas: list<string>}> $esperadas
     *
     * @return list<string> vistas creadas, rehechas o borradas
     */
    private function vistas(array $esperadas): array
    {
        $actuales = [];
        foreach ($this->conexion->fetchAllAssociative(
            'SELECT c.table_name, c.column_name FROM user_tab_columns c JOIN user_views v ON v.view_name = c.table_name WHERE c.table_name LIKE :p ORDER BY c.table_name, c.column_id',
            ['p' => self::PREFIJO_VISTA.'%']) as $f) {
            $actuales[(string) $f['TABLE_NAME']][] = (string) $f['COLUMN_NAME'];
        }
        $cambios = [];
        foreach ($esperadas as $vista => ['tabla' => $tabla, 'columnas' => $columnas]) {
            if (($actuales[$vista] ?? null) === $columnas) {
                continue;
            }
            $lista = implode(', ', array_map(static fn (string $c): string => "\"{$c}\"", $columnas));
            $this->conexion->executeStatement("CREATE OR REPLACE VIEW \"{$vista}\" AS SELECT {$lista} FROM \"{$tabla}\"");
            $cambios[] = (isset($actuales[$vista]) ? 'rehecha' : 'creada')." la vista {$vista}";
        }
        foreach (array_diff(array_keys($actuales), array_keys($esperadas)) as $vista) {
            $this->conexion->executeStatement("DROP VIEW \"{$vista}\"");
            $cambios[] = "borrada la vista {$vista}";
        }

        return $cambios;
    }
}
