<?php

declare(strict_types=1);

namespace App\Repositorio;

use App\Seguridad\Alcance;
use Doctrine\DBAL\ArrayParameterType;
use Doctrine\DBAL\Connection;

/** Where to write to the people who hold a role: their notices mailbox or, if none, their corporate address. */
final readonly class RoleMailboxes
{
    public function __construct(private Connection $connection, private Alcance $scope)
    {
    }

    /**
     * Active accounts of those roles that reach the site (null: every site), without `$except`.
     *
     * @param list<string> $roles
     *
     * @return list<string>
     */
    public function of(array $roles, ?int $site, string $except): array
    {
        return $this->scope->elevado(fn (): array => array_map(strval(...), $this->connection->fetchFirstColumn(
            'SELECT DISTINCT LOWER(COALESCE(u."USU_Notification_Email", p."PER_Email_Corporativo")) FROM "INV_USUARIO" u JOIN "INV_PERSONA" p ON p."PER_Persona" = u."PER_Persona" '
            .'WHERE u."USU_Estado" = 1 AND u."USU_Rol" IN (:roles) AND u."USU_Usuario" <> :except AND COALESCE(u."USU_Notification_Email", p."PER_Email_Corporativo") IS NOT NULL '
            .'AND (:site = 0 OR u."USU_Alcance_Global" = 1 OR EXISTS (SELECT 1 FROM "INV_USUARIO_SEDE" us WHERE us."USU_Usuario" = u."USU_Usuario" AND us."SED_Sede" = :same_site))',
            ['roles' => $roles, 'except' => $except, 'site' => $site ?? 0, 'same_site' => $site ?? 0], ['roles' => ArrayParameterType::STRING])));
    }
}
