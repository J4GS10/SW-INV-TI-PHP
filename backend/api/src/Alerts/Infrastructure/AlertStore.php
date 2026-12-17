<?php

declare(strict_types=1);

namespace App\Alerts\Infrastructure;

use App\Dominio\Reloj;
use App\Dominio\Roles;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\Exception\UniqueConstraintViolationException;

/**
 * Persistence of the alerts: what is watched (read in system mode by the worker: the evaluation sees
 * every site and each recipient is filtered by their own scope afterwards), the open alerts, the
 * deliveries (bell and email) and the weekly digest claims.
 */
final readonly class AlertStore
{
    public function __construct(private Connection $connection)
    {
    }

    // ---- What is watched -------------------------------------------------------------------------

    /** @return list<array{id: int, name: string, unit: ?string, stock: int, minimum: int, site: ?int}> active consumables with a minimum */
    public function consumables(?int $only = null): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT c."CON_Consumible" "ID", c."CON_Nombre" "NAME", c."CON_Unidad" "UNIT", c."CON_Stock_Actual" "STOCK", '
            .StockSql::minimum('c').' "MINIMUM", c."SED_Sede" "SITE" FROM "INV_CONSUMIBLE" c WHERE c."CON_Activo" = 1'
            .(null === $only ? '' : ' AND c."CON_Consumible" = :id'), null === $only ? [] : ['id' => $only]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'name' => (string) $r['NAME'], 'unit' => $r['UNIT'],
            'stock' => (int) $r['STOCK'], 'minimum' => (int) $r['MINIMUM'], 'site' => null === $r['SITE'] ? null : (int) $r['SITE']], $rows);
    }

    /** @return list<array{id: int, asset: string, consumable: string, level: int, alert: ?int, site: ?int}> installed cartridges */
    public function installedCartridges(?int $only = null): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT x.CRT_CARTRIDGE "ID", a."ACT_Codigo_Interno" "ASSET", c."CON_Nombre" "CONSUMABLE", x.CRT_LEVEL "LVL", '
            .'c."CON_Aviso_Nivel" "ALERT", a."SED_Sede" "SITE" FROM CNS_CARTRIDGE x JOIN "INV_ACTIVO" a ON a."ACT_Activo" = x.CRT_ACT_ASSET '
            .'JOIN "INV_CONSUMIBLE" c ON c."CON_Consumible" = x.CRT_CON_CONSUMABLE WHERE x.CRT_REMOVED_AT IS NULL'
            .(null === $only ? '' : ' AND x.CRT_CARTRIDGE = :id'), null === $only ? [] : ['id' => $only]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'asset' => (string) $r['ASSET'], 'consumable' => (string) $r['CONSUMABLE'],
            'level' => (int) $r['LVL'], 'alert' => null === $r['ALERT'] ? null : (int) $r['ALERT'], 'site' => null === $r['SITE'] ? null : (int) $r['SITE']], $rows);
    }

    /** @return list<array{id: int, name: string, used: int, total: int, expires_on: ?string}> */
    public function licenses(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT l."LIC_Licencia" "ID", NVL(s."SOF_Nombre", \'—\') "NAME", l."LIC_Cantidad_Usada" "USED", '
            .'l."LIC_Cantidad_Total" "TOTAL", TO_CHAR(l."LIC_Fecha_Vencimiento", \'YYYY-MM-DD\') "EXPIRES" FROM "INV_LICENCIA" l '
            .'LEFT JOIN "INV_SOFTWARE" s ON s."SOF_Software" = l."SOF_Software"');

        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'name' => (string) $r['NAME'], 'used' => (int) $r['USED'],
            'total' => (int) $r['TOTAL'], 'expires_on' => $r['EXPIRES']], $rows);
    }

    /** @return list<array{code: string, site: ?int, ends_on: string}> assets in service whose warranty ends between today and today + days */
    public function warrantiesEnding(string $today, int $days): array
    {
        [$notDisposed, $p] = $this->notDisposed();
        $rows = $this->connection->fetchAllAssociative('SELECT a."ACT_Codigo_Interno" "CODE", a."SED_Sede" "SITE", TO_CHAR(a."ACT_Fin_Garantia", \'YYYY-MM-DD\') "ENDS" '
            ."FROM \"INV_ACTIVO\" a WHERE a.\"ACT_Fin_Garantia\" >= TO_DATE(:hoy, 'YYYY-MM-DD') AND a.\"ACT_Fin_Garantia\" <= TO_DATE(:hoy, 'YYYY-MM-DD') + :dias "
            ."AND {$notDisposed}", [...$p, 'hoy' => $today, 'dias' => $days]);

        return array_map(static fn (array $r): array => ['code' => (string) $r['CODE'], 'site' => null === $r['SITE'] ? null : (int) $r['SITE'],
            'ends_on' => (string) $r['ENDS']], $rows);
    }

    /** @return list<array{id: string, code: string, site: ?int, due_on: string}> open loans with an expected return date before today */
    public function overdueLoans(string $today): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT m."MOV_Movimiento" "ID", a."ACT_Codigo_Interno" "CODE", a."SED_Sede" "SITE", '
            .'TO_CHAR(m."MOV_Fecha_Prevista_Devolucion", \'YYYY-MM-DD\') "DUE" FROM "INV_MOVIMIENTO" m JOIN "INV_ACTIVO" a ON a."ACT_Activo" = m."ACT_Activo" '
            ."WHERE m.\"MOV_Fecha_Devolucion\" IS NULL AND m.\"MOV_Fecha_Prevista_Devolucion\" < TO_DATE(:hoy, 'YYYY-MM-DD')", ['hoy' => $today]);

        return array_map(static fn (array $r): array => ['id' => (string) $r['ID'], 'code' => (string) $r['CODE'],
            'site' => null === $r['SITE'] ? null : (int) $r['SITE'], 'due_on' => (string) $r['DUE']], $rows);
    }

    /** @return list<array{id: string, code: string, site: ?int, opened_on: string}> open maintenance tickets */
    public function openTickets(): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT m."MAN_Mantenimiento" "ID", a."ACT_Codigo_Interno" "CODE", a."SED_Sede" "SITE", '
            .'TO_CHAR(m."MAN_Fecha_Ingreso", \'YYYY-MM-DD\') "OPENED" FROM "INV_MANTENIMIENTO" m JOIN "INV_ACTIVO" a ON a."ACT_Activo" = m."ACT_Activo" '
            .'WHERE m."MAN_Fecha_Cierre" IS NULL');

        return array_map(static fn (array $r): array => ['id' => (string) $r['ID'], 'code' => (string) $r['CODE'],
            'site' => null === $r['SITE'] ? null : (int) $r['SITE'], 'opened_on' => (string) $r['OPENED']], $rows);
    }

    /** @return list<array{model: int, name: string, ends_on: string, site: ?int, assets: int}> models with an end of support, per site with assets in service */
    public function modelsWithEndOfSupport(): array
    {
        [$notDisposed, $p] = $this->notDisposed();
        $rows = $this->connection->fetchAllAssociative('SELECT m."MOD_Modelo" "MODEL", TRIM(ma."MAR_Nombre" || \' \' || m."MOD_Nombre") "NAME", '
            .'TO_CHAR(m."MOD_Fin_Soporte", \'YYYY-MM-DD\') "ENDS", a."SED_Sede" "SITE", COUNT(*) "ASSETS" FROM "INV_MODELO" m '
            .'JOIN "INV_MARCA" ma ON ma."MAR_Marca" = m."MAR_Marca" JOIN "INV_ACTIVO" a ON a."MOD_Modelo" = m."MOD_Modelo" '
            ."WHERE m.\"MOD_Fin_Soporte\" IS NOT NULL AND {$notDisposed} GROUP BY m.\"MOD_Modelo\", ma.\"MAR_Nombre\", m.\"MOD_Nombre\", m.\"MOD_Fin_Soporte\", a.\"SED_Sede\"", $p);

        return array_map(static fn (array $r): array => ['model' => (int) $r['MODEL'], 'name' => (string) $r['NAME'], 'ends_on' => (string) $r['ENDS'],
            'site' => null === $r['SITE'] ? null : (int) $r['SITE'], 'assets' => (int) $r['ASSETS']], $rows);
    }

    /**
     * Assets in service of a type bought on or before a date, per site.
     *
     * @return list<array{site: ?int, assets: int}>
     */
    public function oldAssets(int $type, string $boughtBy): array
    {
        [$notDisposed, $p] = $this->notDisposed();
        $rows = $this->connection->fetchAllAssociative('SELECT a."SED_Sede" "SITE", COUNT(*) "ASSETS" FROM "INV_ACTIVO" a WHERE a."TAC_Tipo_Activo" = :tipo '
            ."AND a.\"ACT_Fecha_Compra\" <= TO_DATE(:fecha, 'YYYY-MM-DD') AND {$notDisposed} GROUP BY a.\"SED_Sede\"", [...$p, 'tipo' => $type, 'fecha' => $boughtBy]);

        return array_map(static fn (array $r): array => ['site' => null === $r['SITE'] ? null : (int) $r['SITE'], 'assets' => (int) $r['ASSETS']], $rows);
    }

    /** @return array<int, string> asset type names by id */
    public function assetTypeNames(): array
    {
        $names = [];
        foreach ($this->connection->fetchAllNumeric('SELECT "TAC_Tipo_Activo", "TAC_Nombre" FROM "INV_TIPO_ACTIVO"') as [$id, $name]) {
            $names[(int) $id] = (string) $name;
        }

        return $names;
    }

    /** @return array<int, string> licence labels ("Software · id") by id */
    public function licenseNames(): array
    {
        $names = [];
        foreach ($this->connection->fetchAllNumeric('SELECT l."LIC_Licencia", NVL(s."SOF_Nombre", \'—\') FROM "INV_LICENCIA" l '
            .'LEFT JOIN "INV_SOFTWARE" s ON s."SOF_Software" = l."SOF_Software" ORDER BY s."SOF_Nombre", l."LIC_Licencia"') as [$id, $name]) {
            $names[(int) $id] = $name.' · #'.$id;
        }

        return $names;
    }

    /** @return array<int, string> site names by id */
    public function siteNames(): array
    {
        $names = [];
        foreach ($this->connection->fetchAllNumeric('SELECT "SED_Sede", "SED_Nombre" FROM "INV_SEDE"') as [$id, $name]) {
            $names[(int) $id] = (string) $name;
        }

        return $names;
    }

    // ---- Thresholds ------------------------------------------------------------------------------

    /**
     * @param array{0: string, 1: array<string, mixed>}|null $scope site filter of the reader (layer 1); null in system mode
     *
     * @return list<array{key: string, site: ?int, subject: ?int, value: int, updated_at: ?string}>
     */
    public function thresholds(?array $scope = null): array
    {
        [$where, $p] = $scope ?? ['1 = 1', []];
        $rows = $this->connection->fetchAllAssociative('SELECT t.THR_KEY "KEY", t.THR_SED_SITE "SITE", t.THR_SUBJECT "SUBJECT", t.THR_VALUE "VAL", '
            ."t.THR_UPDATED_AT \"UPDATED\" FROM ALR_THRESHOLD t WHERE {$where} ORDER BY t.THR_KEY, t.THR_SED_SITE NULLS FIRST, t.THR_SUBJECT NULLS FIRST", $p);

        return array_map(static fn (array $r): array => ['key' => (string) $r['KEY'], 'site' => null === $r['SITE'] ? null : (int) $r['SITE'],
            'subject' => null === $r['SUBJECT'] ? null : (int) $r['SUBJECT'], 'value' => (int) $r['VAL'],
            'updated_at' => Reloj::iso(Reloj::desdeBd(null === $r['UPDATED'] ? null : (string) $r['UPDATED']))], $rows);
    }

    public function threshold(string $key, ?int $site, ?int $subject): ?int
    {
        $v = $this->connection->fetchOne('SELECT THR_VALUE FROM ALR_THRESHOLD WHERE THR_KEY = :k AND NVL(THR_SED_SITE, 0) = :s AND NVL(THR_SUBJECT, 0) = :o',
            ['k' => $key, 's' => $site ?? 0, 'o' => $subject ?? 0]);

        return false === $v || null === $v ? null : (int) $v;
    }

    public function saveThreshold(string $key, ?int $site, ?int $subject, int $value, string $user): void
    {
        $this->connection->executeStatement('MERGE INTO ALR_THRESHOLD t USING (SELECT :k k, :s s, :o o FROM DUAL) n '
            .'ON (t.THR_KEY = n.k AND NVL(t.THR_SED_SITE, 0) = NVL(n.s, 0) AND NVL(t.THR_SUBJECT, 0) = NVL(n.o, 0)) '
            .'WHEN MATCHED THEN UPDATE SET t.THR_VALUE = :v, t.THR_USU_UPDATED_BY = :u, t.THR_UPDATED_AT = SYSTIMESTAMP '
            .'WHEN NOT MATCHED THEN INSERT (THR_KEY, THR_SED_SITE, THR_SUBJECT, THR_VALUE, THR_USU_UPDATED_BY) VALUES (n.k, n.s, n.o, :v, :u)',
            ['k' => $key, 's' => $site, 'o' => $subject, 'v' => $value, 'u' => $user]);
    }

    public function deleteThreshold(string $key, ?int $site, ?int $subject): int
    {
        return (int) $this->connection->executeStatement('DELETE FROM ALR_THRESHOLD WHERE THR_KEY = :k AND NVL(THR_SED_SITE, 0) = :s AND NVL(THR_SUBJECT, 0) = :o',
            ['k' => $key, 's' => $site ?? 0, 'o' => $subject ?? 0]);
    }

    public function licenseExists(int $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM "INV_LICENCIA" WHERE "LIC_Licencia" = :id', ['id' => $id]);
    }

    public function assetTypeExists(int $id): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM "INV_TIPO_ACTIVO" WHERE "TAC_Tipo_Activo" = :id', ['id' => $id]);
    }

    // ---- Preferences -----------------------------------------------------------------------------

    /** @return array<string, array{enabled: bool, email: bool, in_app: bool, lead: ?int}> by kind */
    public function preferences(string $user): array
    {
        return $this->preferencesOf([$user])[$user] ?? [];
    }

    public function savePreference(string $user, string $kind, bool $enabled, bool $email, bool $inApp, ?int $lead): void
    {
        $this->connection->executeStatement('MERGE INTO ALR_PREFERENCE p USING (SELECT :u u, :k k FROM DUAL) n ON (p.PRF_USU_USER = n.u AND p.PRF_KIND = n.k) '
            .'WHEN MATCHED THEN UPDATE SET p.PRF_ENABLED = :e, p.PRF_EMAIL = :m, p.PRF_IN_APP = :a, p.PRF_LEAD = :l, p.PRF_UPDATED_AT = SYSTIMESTAMP '
            .'WHEN NOT MATCHED THEN INSERT (PRF_USU_USER, PRF_KIND, PRF_ENABLED, PRF_EMAIL, PRF_IN_APP, PRF_LEAD) VALUES (n.u, n.k, :e, :m, :a, :l)',
            ['u' => $user, 'k' => $kind, 'e' => (int) $enabled, 'm' => (int) $email, 'a' => (int) $inApp, 'l' => $lead]);
    }

    public function deletePreference(string $user, string $kind): void
    {
        $this->connection->executeStatement('DELETE FROM ALR_PREFERENCE WHERE PRF_USU_USER = :u AND PRF_KIND = :k', ['u' => $user, 'k' => $kind]);
    }

    /**
     * Active business users who may receive alerts, with their email, sites and preferences.
     *
     * @return list<array{user: string, role: string, email: ?string, sites: list<int>|null, preferences: array<string, array{enabled: bool, email: bool, in_app: bool, lead: ?int}>}>
     */
    public function recipients(): array
    {
        $roles = [Roles::ADMIN_TI, Roles::TECNICO, Roles::COMPRAS, Roles::AUDITOR, Roles::CONSULTA];
        $rows = $this->connection->fetchAllAssociative('SELECT u."USU_Usuario" "ID", u."USU_Rol" "ROLE", u."USU_Alcance_Global" "GLOBAL", COALESCE(u."USU_Notification_Email", p."PER_Email_Corporativo") "EMAIL" '
            .'FROM "INV_USUARIO" u LEFT JOIN "INV_PERSONA" p ON p."PER_Persona" = u."PER_Persona" WHERE u."USU_Estado" = 1 AND u."USU_Rol" IN (:roles)',
            ['roles' => $roles], ['roles' => ArrayParameterType::STRING]);
        if ([] === $rows) {
            return [];
        }
        $ids = array_map(static fn (array $r): string => (string) $r['ID'], $rows);
        $sites = [];
        foreach ($this->connection->fetchAllNumeric('SELECT "USU_Usuario", "SED_Sede" FROM "INV_USUARIO_SEDE" WHERE "USU_Usuario" IN (:ids)',
            ['ids' => $ids], ['ids' => ArrayParameterType::STRING]) as [$u, $s]) {
            $sites[(string) $u][] = (int) $s;
        }
        $preferences = $this->preferencesOf($ids);

        return array_map(static fn (array $r): array => [
            'user' => (string) $r['ID'], 'role' => (string) $r['ROLE'],
            'email' => null === $r['EMAIL'] || '' === trim((string) $r['EMAIL']) ? null : strtolower(trim((string) $r['EMAIL'])),
            'sites' => 1 === (int) $r['GLOBAL'] ? null : ($sites[(string) $r['ID']] ?? []),
            'preferences' => $preferences[(string) $r['ID']] ?? [],
        ], $rows);
    }

    // ---- Open alerts -----------------------------------------------------------------------------

    /** @return list<array{id: int, kind: string, subject: string, site: ?int, title: string, detail: ?string, due_on: ?string}> */
    public function openStates(?string $kind = null, ?string $subjectPrefix = null): array
    {
        $where = 'STA_RESOLVED_AT IS NULL';
        $p = [];
        if (null !== $kind) {
            $where .= ' AND STA_KIND = :k';
            $p['k'] = $kind;
        }
        if (null !== $subjectPrefix) {
            $where .= ' AND STA_SUBJECT LIKE :s';
            $p['s'] = $subjectPrefix.'%';
        }
        $rows = $this->connection->fetchAllAssociative('SELECT STA_STATE "ID", STA_KIND "KIND", STA_SUBJECT "SUBJECT", STA_SED_SITE "SITE", STA_TITLE "TITLE", '
            ."STA_DETAIL \"DETAIL\", TO_CHAR(STA_DUE_ON, 'YYYY-MM-DD') \"DUE\" FROM ALR_STATE WHERE {$where} ORDER BY STA_STATE", $p);

        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'kind' => (string) $r['KIND'], 'subject' => (string) $r['SUBJECT'],
            'site' => null === $r['SITE'] ? null : (int) $r['SITE'], 'title' => (string) $r['TITLE'], 'detail' => $r['DETAIL'], 'due_on' => $r['DUE']], $rows);
    }

    public function openState(string $kind, string $subject, ?int $site, string $title, ?string $detail, ?string $dueOn): int
    {
        $this->connection->executeStatement('INSERT INTO ALR_STATE (STA_KIND, STA_SUBJECT, STA_SED_SITE, STA_TITLE, STA_DETAIL, STA_DUE_ON) '
            ."VALUES (:k, :s, :site, :t, :d, TO_DATE(:due, 'YYYY-MM-DD'))",
            ['k' => $kind, 's' => $subject, 'site' => $site, 't' => mb_substr($title, 0, 200), 'd' => null === $detail ? null : mb_substr($detail, 0, 2000), 'due' => $dueOn]);

        return (int) $this->connection->fetchOne('SELECT STA_STATE FROM ALR_STATE WHERE STA_KIND = :k AND STA_SUBJECT = :s AND STA_RESOLVED_AT IS NULL',
            ['k' => $kind, 's' => $subject]);
    }

    public function refreshState(int $id, string $title, ?string $detail): void
    {
        $this->connection->executeStatement('UPDATE ALR_STATE SET STA_TITLE = :t, STA_DETAIL = :d WHERE STA_STATE = :id AND (STA_TITLE <> :t OR NVL(STA_DETAIL, \'-\') <> NVL(:d, \'-\'))',
            ['id' => $id, 't' => mb_substr($title, 0, 200), 'd' => null === $detail ? null : mb_substr($detail, 0, 2000)]);
    }

    /** @param list<int> $ids */
    public function resolveStates(array $ids): void
    {
        if ([] !== $ids) {
            $this->connection->executeStatement('UPDATE ALR_STATE SET STA_RESOLVED_AT = SYSTIMESTAMP WHERE STA_STATE IN (:ids) AND STA_RESOLVED_AT IS NULL',
                ['ids' => $ids], ['ids' => ArrayParameterType::INTEGER]);
        }
    }

    /**
     * @param list<int> $states
     *
     * @return array<string, true> "user|state" already delivered
     */
    public function delivered(array $states): array
    {
        if ([] === $states) {
            return [];
        }
        $set = [];
        foreach ($this->connection->fetchAllNumeric('SELECT NTF_USU_USER, NTF_STA_STATE FROM ALR_NOTIFICATION WHERE NTF_STA_STATE IN (:ids)',
            ['ids' => $states], ['ids' => ArrayParameterType::INTEGER]) as [$u, $s]) {
            $set[$u.'|'.$s] = true;
        }

        return $set;
    }

    public function deliver(string $user, ?int $state, string $kind, string $title, ?string $detail, bool $inApp, bool $email): void
    {
        $this->connection->executeStatement('INSERT INTO ALR_NOTIFICATION (NTF_USU_USER, NTF_STA_STATE, NTF_KIND, NTF_TITLE, NTF_DETAIL, NTF_IN_APP, NTF_EMAIL) '
            .'VALUES (:u, :s, :k, :t, :d, :a, :m)', ['u' => $user, 's' => $state, 'k' => $kind, 't' => mb_substr($title, 0, 200),
                'd' => null === $detail ? null : mb_substr($detail, 0, 2000), 'a' => (int) $inApp, 'm' => (int) $email]);
    }

    // ---- Bell ------------------------------------------------------------------------------------

    /** @return list<array{id: int, kind: string, title: string, detail: ?string, created_at: ?string, read: bool, open: bool}> */
    public function notificationsOf(string $user, int $limit): array
    {
        $rows = $this->connection->fetchAllAssociative('SELECT n.NTF_NOTIFICATION "ID", n.NTF_KIND "KIND", n.NTF_TITLE "TITLE", n.NTF_DETAIL "DETAIL", n.NTF_CREATED_AT "CREATED", '
            .'n.NTF_READ_AT "READ_AT", CASE WHEN n.NTF_STA_STATE IS NULL OR s.STA_RESOLVED_AT IS NULL THEN 1 ELSE 0 END "OPEN" '
            .'FROM ALR_NOTIFICATION n LEFT JOIN ALR_STATE s ON s.STA_STATE = n.NTF_STA_STATE WHERE n.NTF_USU_USER = :u AND n.NTF_IN_APP = 1 '
            .'ORDER BY n.NTF_NOTIFICATION DESC FETCH FIRST '.max(1, min(100, $limit)).' ROWS ONLY', ['u' => $user]);

        return array_map(static fn (array $r): array => ['id' => (int) $r['ID'], 'kind' => (string) $r['KIND'], 'title' => (string) $r['TITLE'],
            'detail' => null === $r['DETAIL'] ? null : (string) $r['DETAIL'], 'created_at' => Reloj::iso(Reloj::desdeBd(null === $r['CREATED'] ? null : (string) $r['CREATED'])), 'read' => null !== $r['READ_AT'], 'open' => 1 === (int) $r['OPEN']], $rows);
    }

    public function unreadCount(string $user): int
    {
        return (int) $this->connection->fetchOne('SELECT COUNT(*) FROM ALR_NOTIFICATION WHERE NTF_USU_USER = :u AND NTF_IN_APP = 1 AND NTF_READ_AT IS NULL', ['u' => $user]);
    }

    /** Marks one notification (or all of them) as read; returns how many changed. */
    public function markRead(string $user, ?int $id): int
    {
        return (int) $this->connection->executeStatement('UPDATE ALR_NOTIFICATION SET NTF_READ_AT = SYSTIMESTAMP WHERE NTF_USU_USER = :u AND NTF_READ_AT IS NULL'
            .(null === $id ? '' : ' AND NTF_NOTIFICATION = :id'), ['u' => $user, ...(null === $id ? [] : ['id' => $id])]);
    }

    // ---- Digest ----------------------------------------------------------------------------------

    /** Claims a period (ISO week, or BASELINE): true only for the first caller. */
    public function claimPeriod(string $period): bool
    {
        try {
            $this->connection->executeStatement('INSERT INTO ALR_DIGEST (DIG_PERIOD) VALUES (:p)', ['p' => $period]);

            return true;
        } catch (UniqueConstraintViolationException) {
            return false;
        }
    }

    public function periodClaimed(string $period): bool
    {
        return false !== $this->connection->fetchOne('SELECT 1 FROM ALR_DIGEST WHERE DIG_PERIOD = :p', ['p' => $period]);
    }

    // ---- Helpers ---------------------------------------------------------------------------------

    /**
     * @param list<string> $users
     *
     * @return array<string, array<string, array{enabled: bool, email: bool, in_app: bool, lead: ?int}>>
     */
    private function preferencesOf(array $users): array
    {
        if ([] === $users) {
            return [];
        }
        $out = [];
        foreach ($this->connection->fetchAllAssociative('SELECT PRF_USU_USER "U", PRF_KIND "K", PRF_ENABLED "E", PRF_EMAIL "M", PRF_IN_APP "A", PRF_LEAD "L" '
            .'FROM ALR_PREFERENCE WHERE PRF_USU_USER IN (:u)', ['u' => $users], ['u' => ArrayParameterType::STRING]) as $r) {
            $out[(string) $r['U']][(string) $r['K']] = ['enabled' => 1 === (int) $r['E'], 'email' => 1 === (int) $r['M'], 'in_app' => 1 === (int) $r['A'],
                'lead' => null === $r['L'] ? null : (int) $r['L']];
        }

        return $out;
    }

    /** @return array{0: string, 1: array<string, int>} assets not disposed of */
    private function notDisposed(): array
    {
        $baja = $this->connection->fetchOne('SELECT "EOP_Estado_Operativo" FROM "INV_ESTADO_OPERATIVO" WHERE LOWER("EOP_Nombre") = \'baja\' FETCH FIRST 1 ROWS ONLY');

        return false === $baja || null === $baja ? ['1 = 1', []] : ['a."EOP_Estado_Operativo" <> :baja', ['baja' => (int) $baja]];
    }
}
