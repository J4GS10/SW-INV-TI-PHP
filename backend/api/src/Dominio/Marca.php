<?php

declare(strict_types=1);

namespace App\Dominio;

/**
 * How the system introduces itself to people outside its screens: email footers and subjects, the authenticator
 * app entry and the sender name. Both parts come from *Configuración* (SYS_Nombre_Sistema, SYS_Nombre_Empresa),
 * set by the SUPER_ADMIN; nothing about a particular customer is written in the code.
 */
final readonly class Marca
{
    public const string SISTEMA_POR_DEFECTO = 'Inventario TI';

    public string $sistema;

    public ?string $empresa;

    public function __construct(?string $sistema = null, ?string $empresa = null)
    {
        $this->sistema = self::limpio($sistema) ?? self::SISTEMA_POR_DEFECTO;
        $this->empresa = self::limpio($empresa);
    }

    /** "Inventario TI · Empresa S.A.", or just the system's name while the company has none. */
    public function firma(): string
    {
        return null === $this->empresa ? $this->sistema : "{$this->sistema} · {$this->empresa}";
    }

    /** "[Inventario TI]": the start of every email subject. */
    public function prefijoAsunto(): string
    {
        return "[{$this->sistema}]";
    }

    /**
     * The label of the entry in the authenticator app. A colon separates issuer and account in an otpauth URI,
     * so it never appears here.
     */
    public function emisorMfa(): string
    {
        $base = null === $this->empresa ? $this->sistema : "{$this->sistema} {$this->empresa}";

        return trim((string) preg_replace('/\s+/u', ' ', str_replace(':', ' ', $base)));
    }

    /**
     * The words of both names, lowercase and at least 4 letters long: a password that contains the name of the
     * company or of the system is easy to guess.
     *
     * @return list<string>
     */
    public function palabras(): array
    {
        $partes = preg_split('/[^\p{L}\p{N}]+/u', mb_strtolower($this->sistema.' '.($this->empresa ?? ''))) ?: [];

        return array_values(array_unique(array_filter($partes, static fn (string $p): bool => mb_strlen($p) >= 4)));
    }

    private static function limpio(?string $texto): ?string
    {
        // A header or a subject is one line: line breaks and control characters never reach them.
        $texto = trim((string) preg_replace('/[\p{Cc}\s]+/u', ' ', (string) $texto));

        return '' === $texto ? null : $texto;
    }
}
