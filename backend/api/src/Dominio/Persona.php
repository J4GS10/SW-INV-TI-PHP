<?php

declare(strict_types=1);

namespace App\Dominio;

/** Datos de la persona titular de una cuenta que usan los flujos de seguridad. */
final readonly class Persona
{
    /** Address of the records behind administration accounts that belong to no employee: nothing is ever sent to it. */
    public const string INTERNAL_DOMAIN = 'interna.invalid';

    public function __construct(
        public string $primerNombre,
        public ?string $segundoNombre,
        public string $primerApellido,
        public ?string $segundoApellido,
        public ?string $correo,
        public bool $activa = true,
        /** The account belongs to no employee: the root account and other administration ones. */
        public bool $sinEmpleado = false,
    ) {
    }

    /**
     * @param array<string, mixed> $fila
     * @param string|null          $avisos the mailbox of the account, when it is not the employee's
     */
    public static function desdeFila(array $fila, ?string $avisos = null): self
    {
        $correo = $fila['PER_Email_Corporativo'] ?? null;

        return new self(
            (string) $fila['PER_Primer_Nombre'],
            $fila['PER_Segundo_Nombre'] ?? null,
            (string) $fila['PER_Primer_Apellido'],
            $fila['PER_Segundo_Apellido'] ?? null,
            null !== $avisos && '' !== $avisos ? $avisos : (self::esInterno($correo) ? null : $correo),
            1 === (int) ($fila['PER_Estado'] ?? 1),
            self::cuentaSinEmpleado($correo, $avisos),
        );
    }

    public static function esInterno(?string $correo): bool
    {
        return str_ends_with(mb_strtolower((string) $correo), '@'.self::INTERNAL_DOMAIN);
    }

    /** With its own internal address, or still holding the real one because no employee has claimed it (App\Organizacion\AccountMailbox). */
    public static function cuentaSinEmpleado(?string $correo, ?string $avisos): bool
    {
        return self::esInterno($correo) || (null !== $avisos && '' !== $avisos && mb_strtolower($avisos) === mb_strtolower(trim((string) $correo)));
    }

    public function nombreCorto(): string
    {
        return "{$this->primerNombre} {$this->primerApellido}";
    }

    /**
     * Datos que la contraseña no puede contener: nombres, apellidos y la parte
     * local del correo, también separada por punto, guion o guion bajo.
     *
     * @return list<string>
     */
    public function datosPersonales(): array
    {
        $local = explode('@', (string) $this->correo)[0];
        $partes = [$this->primerNombre, $this->segundoNombre, $this->primerApellido, $this->segundoApellido, $local];
        foreach (['.', '_', '-'] as $separador) {
            $partes = [...$partes, ...explode($separador, $local)];
        }

        return array_values(array_filter($partes, static fn (?string $p): bool => null !== $p && '' !== $p));
    }
}
