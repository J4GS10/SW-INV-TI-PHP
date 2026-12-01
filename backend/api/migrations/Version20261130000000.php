<?php

declare(strict_types=1);

namespace Migraciones;

use App\Dominio\Telefono;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;

/**
 * Teléfono atómico (plan de mejoras, punto 3): el código de país y el número van en columnas separadas y la
 * forma completa E.164 (+50255551234) la calcula la base (columna virtual, con índice para buscar).
 * Los teléfonos que ya había se separan con las reglas del dominio (App\Dominio\Telefono); uno que no se
 * pueda separar detiene la migración antes de cambiar nada, para no perderlo. La columna vieja se retira.
 */
final class Version20261130000000 extends AbstractMigration
{
    /** Tabla => prefijo de sus columnas, su clave como texto (RAW o número) y el largo de la columna vieja (para la reversa). */
    private const array TABLAS = [
        'INV_PERSONA' => ['PER', 'RAWTOHEX("PER_Persona")', 20],
        'INV_PROVEEDOR' => ['PRV', 'TO_CHAR("PRV_Proveedor")', 30],
    ];

    public function getDescription(): string
    {
        return 'Teléfono de personas y proveedores con código de país y número separados, y su forma E.164';
    }

    public function isTransactional(): bool
    {
        // El DDL de Oracle confirma implícitamente cada sentencia.
        return false;
    }

    public function up(Schema $schema): void
    {
        // Primero se leen y separan todos: si alguno no encaja, nada ha cambiado todavía.
        $separados = [];
        foreach (self::TABLAS as $tabla => [$p, $clave]) {
            $filas = $this->connection->fetchAllAssociative(
                "SELECT {$clave} CLAVE_HEX, \"{$p}_Telefono\" TEL FROM \"{$tabla}\" WHERE TRIM(\"{$p}_Telefono\") IS NOT NULL");
            foreach ($filas as $f) {
                $telefono = Telefono::desdeTexto((string) $f['TEL']);
                $this->abortIf(null === $telefono, "{$tabla}: el teléfono «{$f['TEL']}» no se puede separar en país y número; corríjalo antes de migrar.");
                \assert(null !== $telefono);
                $separados[$tabla][] = ['clave' => (string) $f['CLAVE_HEX'], 'pais' => $telefono->pais, 'numero' => $telefono->numero];
            }
        }

        foreach (self::TABLAS as $tabla => [$p, $clave]) {
            $corta = substr($tabla, 4);
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD (\"{$p}_Telefono_Pais\" VARCHAR2(3 CHAR), \"{$p}_Telefono_Numero\" VARCHAR2(15 CHAR))");
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD CONSTRAINT \"CK_{$corta}_TELEFONO_PAIS\" CHECK (REGEXP_LIKE(\"{$p}_Telefono_Pais\", '^[1-9][0-9]{0,2}$'))");
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD CONSTRAINT \"CK_{$corta}_TELEFONO_NUMERO\" CHECK (REGEXP_LIKE(\"{$p}_Telefono_Numero\", '^[0-9]{4,15}$'))");
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD CONSTRAINT \"CK_{$corta}_TELEFONO_COMPLETO\" CHECK "
                ."((\"{$p}_Telefono_Pais\" IS NULL AND \"{$p}_Telefono_Numero\" IS NULL) OR (\"{$p}_Telefono_Pais\" IS NOT NULL AND \"{$p}_Telefono_Numero\" IS NOT NULL))");
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD (\"{$p}_Telefono_E164\" VARCHAR2(19 CHAR) GENERATED ALWAYS AS "
                ."(CASE WHEN \"{$p}_Telefono_Numero\" IS NOT NULL THEN '+' || \"{$p}_Telefono_Pais\" || \"{$p}_Telefono_Numero\" END) VIRTUAL)");
            $this->addSql("CREATE INDEX \"IX_{$corta}_TELEFONO_E164\" ON \"{$tabla}\" (\"{$p}_Telefono_E164\")");
            $this->addSql("COMMENT ON COLUMN \"{$tabla}\".\"{$p}_Telefono_Pais\" IS 'Código de marcación del país, sin el signo + (502 = Guatemala)'");
            $this->addSql("COMMENT ON COLUMN \"{$tabla}\".\"{$p}_Telefono_Numero\" IS 'Número nacional, solo dígitos; su largo lo valida el dominio según el país'");
            $this->addSql("COMMENT ON COLUMN \"{$tabla}\".\"{$p}_Telefono_E164\" IS 'Teléfono completo en formato E.164 (+50255551234), calculado: para buscar y exportar'");
            foreach ($separados[$tabla] ?? [] as $s) {
                $this->addSql("UPDATE \"{$tabla}\" SET \"{$p}_Telefono_Pais\" = :pais, \"{$p}_Telefono_Numero\" = :numero WHERE {$clave} = :clave",
                    ['pais' => $s['pais'], 'numero' => $s['numero'], 'clave' => $s['clave']]);
            }
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP (\"{$p}_Telefono\")");
        }
    }

    public function down(Schema $schema): void
    {
        foreach (self::TABLAS as $tabla => [$p, , $largo]) {
            $corta = substr($tabla, 4);
            $this->addSql("ALTER TABLE \"{$tabla}\" ADD (\"{$p}_Telefono\" VARCHAR2({$largo} CHAR))");
            $this->addSql("UPDATE \"{$tabla}\" SET \"{$p}_Telefono\" = \"{$p}_Telefono_E164\" WHERE \"{$p}_Telefono_E164\" IS NOT NULL");
            $this->addSql("DROP INDEX \"IX_{$corta}_TELEFONO_E164\"");
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP (\"{$p}_Telefono_E164\")");
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP CONSTRAINT \"CK_{$corta}_TELEFONO_COMPLETO\"");
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP CONSTRAINT \"CK_{$corta}_TELEFONO_NUMERO\"");
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP CONSTRAINT \"CK_{$corta}_TELEFONO_PAIS\"");
            $this->addSql("ALTER TABLE \"{$tabla}\" DROP (\"{$p}_Telefono_Pais\", \"{$p}_Telefono_Numero\")");
        }
    }
}
