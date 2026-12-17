<?php

declare(strict_types=1);

namespace App\DataQuality\Infrastructure;

use App\DataQuality\Domain\DuplicateKind;
use App\DataQuality\Domain\QualityCheck;
use App\DataQuality\Domain\QualityRecord;
use App\Dominio\Ident;
use App\Dominio\Persona;
use App\Dominio\Reloj;
use App\Seguridad\Alcance;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/** What the data quality screen reads, within the scope of the current user, and the pairs set aside: all their SQL. */
final readonly class QualityStore
{
    private const array PROVISIONAL_DOMAINS = ['%example.com', '%.example', '%.local', '%.test', '%.invalid'];
    private const string FULL_NAME = 'TRIM(REGEXP_REPLACE(p."PER_Primer_Nombre" || \' \' || p."PER_Segundo_Nombre" || \' \' || p."PER_Primer_Apellido" || \' \' || p."PER_Segundo_Apellido", \' +\', \' \'))';

    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    /** @return array{total: int, items: list<array{type: string, id: string, title: string, detail: ?string}>} */
    public function found(QualityCheck $check, int $limit): array
    {
        [$type, $sql, $params] = $this->query($check);
        $total = (int) $this->connection->fetchOne("SELECT COUNT(*) FROM ({$sql})", $params);
        $rows = 0 === $total ? [] : $this->connection->fetchAllAssociative("SELECT * FROM ({$sql}) ORDER BY TITLE FETCH FIRST {$limit} ROWS ONLY", $params);

        return ['total' => $total, 'items' => array_map(static fn (array $r): array => ['type' => $type,
            'id' => \in_array($type, ['asset', 'person'], true) ? Ident::aTexto((string) $r['ID']) : (string) (int) $r['ID'],
            'title' => (string) $r['TITLE'], 'detail' => null === $r['DETAIL'] ? null : (string) $r['DETAIL']], $rows)];
    }

    /** @return list<array{site: ?int, total: int}> */
    public function countBySite(QualityCheck $check): array
    {
        [, $sql, $params] = $this->query($check);

        return array_map(static fn (array $r): array => ['site' => null === $r[0] ? null : (int) $r[0], 'total' => (int) $r[1]],
            $this->connection->fetchAllNumeric("SELECT SITE, COUNT(*) FROM ({$sql}) GROUP BY SITE", $params));
    }

    /** @return list<array{asset: string, code: string, ip: string, site: ?int}> the addresses of the devices in service */
    public function addresses(): array
    {
        [$where, $params] = $this->scope->lectura('NET_INTERFACE', 'n');

        return array_map(static fn (array $r): array => ['asset' => Ident::aTexto((string) $r['ID']), 'code' => (string) $r['CODE'], 'ip' => (string) $r['IP'],
            'site' => null === $r['SITE'] ? null : (int) $r['SITE']], $this->connection->fetchAllAssociative(
                'SELECT a."ACT_Activo" ID, a."ACT_Codigo_Interno" CODE, n.NIC_IP IP, n.NIC_SED_SITE SITE FROM NET_INTERFACE n '
                .'JOIN "INV_ACTIVO" a ON a."ACT_Activo" = n.NIC_ACT_ASSET WHERE n.NIC_IN_SERVICE = 1 AND n.NIC_IP IS NOT NULL AND '.$where
                .' ORDER BY a."ACT_Codigo_Interno", n.NIC_INTERFACE', $params));
    }

    /** @return list<QualityRecord> everything of a kind, without what was already merged into another */
    public function records(DuplicateKind $kind): array
    {
        $rows = $this->connection->fetchAllAssociative(match ($kind) {
            DuplicateKind::Supplier => 'SELECT "PRV_Proveedor" ID, "PRV_Nombre" NAME, "PRV_Identificacion_Fiscal" DETAIL, "PRV_Activo" ACTIVE, NULL GRP, NULL KIND '
                .'FROM "INV_PROVEEDOR" WHERE "PRV_Merged_Into" IS NULL',
            DuplicateKind::Brand => 'SELECT "MAR_Marca" ID, "MAR_Nombre" NAME, NULL DETAIL, "MAR_Activo" ACTIVE, NULL GRP, NULL KIND FROM "INV_MARCA" WHERE "MAR_Fusionado_En" IS NULL',
            DuplicateKind::Model => 'SELECT m."MOD_Modelo" ID, m."MOD_Nombre" NAME, b."MAR_Nombre" DETAIL, 1 ACTIVE, m."MAR_Marca" GRP, m."TAC_Tipo_Activo" KIND '
                .'FROM "INV_MODELO" m JOIN "INV_MARCA" b ON b."MAR_Marca" = m."MAR_Marca" WHERE m."MOD_Merged_Into" IS NULL',
            DuplicateKind::Component => 'SELECT c.CMP_COMPONENT ID, c.CMP_NAME NAME, t."TES_Nombre" DETAIL, c.CMP_ACTIVE ACTIVE, c.CMP_TES_SPECIFICATION_TYPE GRP, NULL KIND '
                .'FROM CAT_COMPONENT c JOIN "INV_TIPO_ESPECIFICACION" t ON t."TES_Tipo_Especificacion" = c.CMP_TES_SPECIFICATION_TYPE WHERE c.CMP_MERGED_INTO IS NULL',
            DuplicateKind::Person => 'SELECT p."PER_Persona" ID, '.self::FULL_NAME.' NAME, p."PER_Email_Corporativo" DETAIL, p."PER_Estado" ACTIVE, NULL GRP, NULL KIND, '
                .'p."PER_Primer_Nombre" N1, p."PER_Primer_Apellido" N2, p."PER_Segundo_Apellido" N3 FROM "INV_PERSONA" p WHERE p."PER_Merged_Into" IS NULL',
        });

        return array_map(static fn (array $r): QualityRecord => new QualityRecord(
            DuplicateKind::Person === $kind ? Ident::aTexto((string) $r['ID']) : (string) (int) $r['ID'],
            (string) $r['NAME'], null === $r['DETAIL'] ? null : (string) $r['DETAIL'], 1 === (int) $r['ACTIVE'], (string) $r['GRP'],
            null === $r['KIND'] ? null : (int) $r['KIND'],
            DuplicateKind::Person === $kind ? [(string) $r['N1'], (string) $r['N2'], (string) $r['N3']] : null), $rows);
    }

    // ---- Pairs that are not the same record ------------------------------------------------------

    /** @return array<string, array{digest: string, by: string, at: ?string}> by «first|second» */
    public function setAside(DuplicateKind $kind): array
    {
        $pairs = [];
        foreach ($this->connection->fetchAllAssociative('SELECT d.DPR_FIRST, d.DPR_SECOND, d.DPR_NAMES_DIGEST, d.DPR_CREATED_AT, u."USU_Username" FROM CAT_DISTINCT_PAIR d '
            .'JOIN "INV_USUARIO" u ON u."USU_Usuario" = d.DPR_USU_CREATED_BY WHERE d.DPR_KIND = :k', ['k' => $kind->value]) as $r) {
            $pairs[$r['DPR_FIRST'].'|'.$r['DPR_SECOND']] = ['digest' => (string) $r['DPR_NAMES_DIGEST'], 'by' => (string) $r['USU_Username'],
                'at' => Reloj::iso(Reloj::desdeBd((string) $r['DPR_CREATED_AT']))];
        }

        return $pairs;
    }

    /** Must run inside the caller's transaction. */
    public function saveDistinct(DuplicateKind $kind, string $first, string $second, string $digest, string $user): void
    {
        $this->deleteDistinct($kind, $first, $second);
        try {
            $this->connection->executeStatement('INSERT INTO CAT_DISTINCT_PAIR (DPR_KIND, DPR_FIRST, DPR_SECOND, DPR_NAMES_DIGEST, DPR_USU_CREATED_BY) '
                .'VALUES (:k, :a, :b, :d, :u)', ['k' => $kind->value, 'a' => $first, 'b' => $second, 'd' => $digest, 'u' => $user]);
        } catch (UniqueConstraintViolationException) {
            // Somebody else said the same at the same moment.
        }
    }

    public function deleteDistinct(DuplicateKind $kind, string $first, string $second): bool
    {
        return 0 < (int) $this->connection->executeStatement('DELETE FROM CAT_DISTINCT_PAIR WHERE DPR_KIND = :k AND DPR_FIRST = :a AND DPR_SECOND = :b',
            ['k' => $kind->value, 'a' => $first, 'b' => $second]);
    }

    // ---- Checks ----------------------------------------------------------------------------------

    /** @return array{0: string, 1: string, 2: array<string, mixed>} what it lists, its query (ID, TITLE, DETAIL, SITE) and its parameters */
    private function query(QualityCheck $check): array
    {
        $asset = static fn (string $detail): string => 'SELECT a."ACT_Activo" ID, a."ACT_Codigo_Interno" TITLE, '.$detail.' DETAIL, a."SED_Sede" SITE FROM "INV_ACTIVO" a '
            .'JOIN "INV_ESTADO_OPERATIVO" e ON e."EOP_Estado_Operativo" = a."EOP_Estado_Operativo" ';
        $open = 'SELECT "ACT_Activo" FROM "INV_MOVIMIENTO" WHERE "MOV_Fecha_Devolucion" IS NULL';
        $person = 'SELECT p."PER_Persona" ID, '.self::FULL_NAME.' TITLE, p."PER_Email_Corporativo" DETAIL, p."SED_Sede" SITE FROM "INV_PERSONA" p ';
        [$type, $table, $alias, $sql] = match ($check) {
            QualityCheck::CustodyInactivePerson => ['asset', 'INV_ACTIVO', 'a', $asset(self::FULL_NAME)
                .'JOIN "INV_MOVIMIENTO" m ON m."ACT_Activo" = a."ACT_Activo" AND m."MOV_Fecha_Devolucion" IS NULL JOIN "INV_PERSONA" p ON p."PER_Persona" = m."PER_Persona" WHERE p."PER_Estado" = 0'],
            QualityCheck::StatusMismatch => ['asset', 'INV_ACTIVO', 'a', $asset('e."EOP_Nombre"')
                ."WHERE ((e.\"EOP_Nombre\" = 'Asignado' AND a.\"ACT_Activo\" NOT IN ({$open})) OR (e.\"EOP_Nombre\" = 'En Bodega' AND a.\"ACT_Activo\" IN ({$open})))"],
            QualityCheck::AssetsWithoutSerial => ['asset', 'INV_ACTIVO', 'a', $asset('a."ACT_Serie_Fabricante"')
                ."WHERE e.\"EOP_Nombre\" <> 'Baja' AND (a.\"ACT_Serie_Fabricante\" = a.\"ACT_Codigo_Interno\" OR a.\"ACT_Serie_Fabricante\" LIKE '%(' || a.\"ACT_Codigo_Interno\" || ')')"],
            QualityCheck::AssetsWithoutCost => ['asset', 'INV_ACTIVO', 'a', $asset('a."ACT_Serie_Fabricante"')."WHERE e.\"EOP_Nombre\" <> 'Baja' AND a.\"ACT_Costo\" IS NULL"],
            QualityCheck::MissingSpecifications => ['asset', 'INV_ACTIVO', 'a', $asset('f.MISSING')
                .'JOIN (SELECT a2."ACT_Activo" ASSET, LISTAGG(te."TES_Nombre", \', \' ON OVERFLOW TRUNCATE) WITHIN GROUP (ORDER BY te."TES_Nombre") MISSING FROM "INV_ACTIVO" a2 '
                .'JOIN "INV_ESPECIFICACION_TIPO_ACTIVO" eta ON eta."TAC_Tipo_Activo" = a2."TAC_Tipo_Activo" AND eta."ETA_Obligatoria" = 1 '
                .'JOIN "INV_TIPO_ESPECIFICACION" te ON te."TES_Tipo_Especificacion" = eta."TES_Tipo_Especificacion" '
                .'WHERE NOT EXISTS (SELECT 1 FROM "INV_ESPECIFICACION" es WHERE es."ACT_Activo" = a2."ACT_Activo" AND es."TES_Tipo_Especificacion" = eta."TES_Tipo_Especificacion") '
                .'GROUP BY a2."ACT_Activo") f ON f.ASSET = a."ACT_Activo" WHERE e."EOP_Nombre" <> \'Baja\''],
            QualityCheck::ExtensionsWithoutDevice => ['extension', 'TEL_EXTENSION', 'x', 'SELECT x.EXT_EXTENSION ID, x.EXT_NUMBER TITLE, s."SED_Nombre" || NVL2(x.EXT_POSITION, \' · \' || x.EXT_POSITION, NULL) DETAIL, '
                .'x.EXT_SED_SITE SITE FROM TEL_EXTENSION x JOIN "INV_SEDE" s ON s."SED_Sede" = x.EXT_SED_SITE WHERE x.EXT_ACTIVE = 1 AND x.EXT_ACT_ASSET IS NULL'],
            QualityCheck::PeopleUnclassified => ['person', 'INV_PERSONA', 'p', $person.'JOIN "INV_DEPARTAMENTO" d ON d."DEP_Departamento" = p."DEP_Departamento" '
                ."WHERE LOWER(d.\"DEP_Nombre\") IN ('por clasificar', 'sin departamento', 'sin asignar') AND p.\"PER_Estado\" = 1"],
            QualityCheck::ProvisionalEmails => ['person', 'INV_PERSONA', 'p', $person.'WHERE p."PER_Estado" = 1 AND ('
                .implode(' OR ', array_map(static fn (string $d): string => "LOWER(p.\"PER_Email_Corporativo\") LIKE '{$d}'", self::PROVISIONAL_DOMAINS)).') AND LOWER(p."PER_Email_Corporativo") NOT LIKE \'%@'.Persona::INTERNAL_DOMAIN.'\''],
            QualityCheck::ModelsWithoutType => ['model', null, '', 'SELECT m."MOD_Modelo" ID, m."MOD_Nombre" TITLE, b."MAR_Nombre" DETAIL, NULL SITE FROM "INV_MODELO" m '
                .'JOIN "INV_MARCA" b ON b."MAR_Marca" = m."MAR_Marca" WHERE m."TAC_Tipo_Activo" IS NULL'],
            QualityCheck::IpOutOfRange => throw new \LogicException('The ranges are compared in App\Network, not in Oracle.'),
        };
        [$visible, $params] = null === $table ? ['1 = 1', []] : $this->scope->lectura($table, $alias);

        return [$type, "{$sql} AND {$visible}", $params];
    }
}
