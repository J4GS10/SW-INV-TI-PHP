<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Crud\Operaciones;
use App\Db\Transaccion;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Dominio\NationalId;
use App\Dominio\Origen;
use App\Dominio\Telefono;
use App\Organizacion\Entidades as E;
use App\Organizacion\Infrastructure\CuentasStore;
use App\Organizacion\Infrastructure\OrganizacionStore;
use App\Seguridad\Alcance;
use App\Seguridad\CifradoCampos;

/**
 * Padrón de personas. Cada usuario ve y administra las de las sedes de su alcance; el correo corporativo es
 * único en toda la empresa, nadie es su propio jefe y quien tiene cuenta de usuario no se da de baja.
 *
 * A ese correo llega el enlace para restablecer la clave y con él se entra por SSO: el de quien tiene cuenta es parte de la
 * cuenta y solo lo cambia quien administra cuentas (Identidades). El de Active Directory se cambia allá.
 */
final readonly class Personas
{
    public const string CORREO_DE_CUENTA = 'account';
    public const string CORREO_DE_DIRECTORIO = 'directory';

    public function __construct(
        private OrganizacionStore $datos,
        private CuentasStore $cuentas,
        private Operaciones $crud,
        private Alcance $alcance,
        private Transaccion $transaccion,
        private CifradoCampos $cifrado,
        private AccountMailbox $mailbox,
    ) {
    }

    /** @return list<array<string, mixed>> las personas de las sedes del alcance; con `$sinCuenta`, solo las que no tienen usuario */
    public function listar(bool $sinCuenta = false): array
    {
        return $this->datos->personasDelAlcance($sinCuenta);
    }

    /** Resultados como máximo por búsqueda: lo que cabe en una lista desplegable sin desplazarse mucho. */
    public const int MAX_RESULTADOS = 20;

    /**
     * Búsqueda en el servidor (nombre, correo o código; sin distinguir mayúsculas ni tildes). Con menos de 2 letras
     * no busca: devolvería a medio padrón.
     *
     * @return list<array<string, mixed>>
     */
    public function buscar(string $q, bool $soloActivas = true, int $limite = self::MAX_RESULTADOS): array
    {
        $palabras = OrganizacionStore::normalizarBusqueda($q);
        if (mb_strlen(implode('', $palabras)) < 2) {
            return [];
        }

        return $this->datos->buscarPersonas(\array_slice($palabras, 0, 5), $soloActivas, max(1, min($limite, self::MAX_RESULTADOS)));
    }

    /** @return array<string, mixed> la persona, si el usuario puede verla (también por el historial de un activo) */
    public function visible(string $id): array
    {
        return $this->datos->personaVisible($id) ?? throw ErrorDominio::noEncontrado('PERSON_NOT_FOUND');
    }

    /**
     * @param array<string, mixed> $d
     *
     * @return array<string, mixed> la persona creada, activa
     */
    public function crear(array $d, Origen $origen, ?NationalId $document = null): array
    {
        $d = self::conCodigoNormalizado($d);
        $d['PER_Email_Corporativo'] = mb_strtolower((string) $d['PER_Email_Corporativo']);
        $d = Telefono::normalizarCampos($d, 'PER');
        $d['SED_Sede'] = $this->alcance->exigirSede($d['SED_Sede'], false);
        $this->exigirJefeVisible($d['PER_Jefe']);

        return $this->transaccion->ejecutar(function () use ($d, $origen, $document): array {
            $this->mailbox->handOver($d['PER_Email_Corporativo']);
            // El correo es único en toda la empresa, no solo en el alcance.
            if ($this->alcance->elevado(fn (): bool => $this->datos->existeCorreo($d['PER_Email_Corporativo']))) {
                throw ErrorDominio::invalido('EMAIL_ALREADY_EXISTS');
            }
            $persona = $this->crud->crear(E::persona(), [...$d, 'PER_Estado' => 1], $origen, [
                'email' => $d['PER_Email_Corporativo'], 'nombre' => "{$d['PER_Primer_Nombre']} {$d['PER_Primer_Apellido']}", 'sede' => $d['SED_Sede'],
            ], $d['SED_Sede']);

            return null === $document ? $persona : $this->guardarDocumento((string) $persona['PER_Persona'], $document, $origen, $d['SED_Sede']);
        });
    }

    /**
     * Cambio parcial. Solo personas de las sedes del alcance (no las que se ven solo por el historial de un activo).
     *
     * @param array<string, mixed>  $cambios
     * @param NationalId|false|null $document documento nuevo, null para quitarlo, false si no cambia
     *
     * @return array<string, mixed>
     */
    public function cambiar(string $id, array $cambios, Origen $origen, NationalId|false|null $document = false): array
    {
        $cambios = self::conCodigoNormalizado($cambios);
        $persona = $this->visible($id);
        $this->alcance->exigirPropio($persona['SED_Sede']);
        if (null !== $persona['PER_Merged_Into']) {
            throw ErrorDominio::conflicto('PERSON_MERGED');
        }
        if (\array_key_exists('SED_Sede', $cambios)) {
            $cambios['SED_Sede'] = $this->alcance->exigirSede($cambios['SED_Sede'], false);
        }
        $cambios = Telefono::normalizarCampos($cambios, 'PER');
        if (isset($cambios['PER_Email_Corporativo'])) {
            $cambios['PER_Email_Corporativo'] = mb_strtolower((string) $cambios['PER_Email_Corporativo']);
        }
        if (isset($cambios['PER_Email_Corporativo']) && $cambios['PER_Email_Corporativo'] !== mb_strtolower((string) $persona['PER_Email_Corporativo'])) {
            match ($this->correoAdministradoPor($persona)) {
                self::CORREO_DE_CUENTA => throw ErrorDominio::prohibido('PERSON_EMAIL_BELONGS_TO_ACCOUNT'),
                self::CORREO_DE_DIRECTORIO => throw ErrorDominio::conflicto('PERSON_EMAIL_FROM_DIRECTORY'),
                default => null,
            };
        }
        if (null !== ($cambios['PER_Jefe'] ?? null) && $cambios['PER_Jefe'] === $id) {
            throw ErrorDominio::invalido('PERSON_CANNOT_BE_OWN_MANAGER');
        }
        $this->exigirJefeVisible($cambios['PER_Jefe'] ?? null);
        $sede = \array_key_exists('SED_Sede', $cambios) ? $cambios['SED_Sede'] : $persona['SED_Sede'];

        return $this->transaccion->ejecutar(function () use ($id, $cambios, $origen, $sede, $document): array {
            if (isset($cambios['PER_Email_Corporativo'])) {
                $this->mailbox->handOver($cambios['PER_Email_Corporativo']);
            }
            $actual = $this->crud->actualizar(E::persona(), $id, $cambios, $origen, ['id' => Ident::aTexto($id), 'cambios' => (object) $cambios], $sede);

            return false === $document ? $actual : $this->guardarDocumento($id, $document, $origen, $sede);
        });
    }

    /**
     * Quién administra el correo de esa persona, si no es quien lleva el padrón.
     *
     * @param array<string, mixed> $persona
     */
    public function correoAdministradoPor(array $persona): ?string
    {
        return match (true) {
            $this->cuentas->personaTieneCuenta(Ident::aHex((string) $persona['PER_Persona'])) => self::CORREO_DE_CUENTA,
            null !== $persona['PER_AD_GUID'] => self::CORREO_DE_DIRECTORIO,
            default => null,
        };
    }

    /**
     * El documento de identidad completo. Cada consulta queda en la auditoría.
     *
     * @return array{country: string, number: string}|null
     */
    public function nationalId(string $id, Origen $origen): ?array
    {
        $persona = $this->visible($id);
        $this->alcance->exigirPropio($persona['SED_Sede']);

        return $this->transaccion->ejecutar(function () use ($id, $persona, $origen): ?array {
            $fila = $this->datos->documento($id);
            if (null === $fila) {
                return null;
            }
            $this->crud->auditar('VIEW_NATIONAL_ID', 'INV_PERSONA', ['id' => Ident::aTexto($id), 'nombre' => "{$persona['PER_Primer_Nombre']} {$persona['PER_Primer_Apellido']}"],
                $origen, $persona['SED_Sede']);

            return ['country' => $fila['country'], 'number' => (string) $this->cifrado->descifrar($fila['encrypted'])];
        });
    }

    /** @return array<string, mixed> la persona con su documento; el número nunca entra en la auditoría */
    private function guardarDocumento(string $id, ?NationalId $document, Origen $origen, ?int $sede): array
    {
        $huella = null === $document ? null : $this->cifrado->huella($document->key());
        // El índice único cubre los documentos vigentes; aquí, los de quien ya trabajó en otro país.
        if (null !== $huella && $this->alcance->elevado(fn (): bool => $this->datos->documentoAnteriorDeOtra($huella, Ident::aHex($id)))) {
            throw ErrorDominio::conflicto('NATIONAL_ID_ALREADY_EXISTS');
        }
        $this->datos->guardarDocumento(Ident::aHex($id), null === $document ? null : [
            'country' => $document->country, 'encrypted' => (string) $this->cifrado->cifrar($document->number),
            'hash' => (string) $huella, 'hint' => $document->hint(),
        ]);
        $this->crud->auditar('UPDATE', 'INV_PERSONA', ['id' => Ident::aTexto($id), 'documento' => null === $document ? 'quitado' : 'registrado'], $origen, $sede);

        return $this->crud->obtenerO404(E::persona(), $id, 'PERSON_NOT_FOUND');
    }

    /**
     * @param array<string, mixed> $d
     *
     * @return array<string, mixed>
     */
    private static function conCodigoNormalizado(array $d): array
    {
        if (\is_string($d['PER_Employee_Code'] ?? null)) {
            $d['PER_Employee_Code'] = mb_strtoupper(trim($d['PER_Employee_Code'])) ?: null;
        }

        return $d;
    }

    /** Baja lógica: la persona queda inactiva y su historial se conserva. */
    public function eliminar(string $id, Origen $origen): void
    {
        $persona = $this->visible($id);
        $this->alcance->exigirPropio($persona['SED_Sede']);
        if ($this->cuentas->personaTieneCuenta($id)) {
            throw ErrorDominio::conflicto('CANNOT_DELETE_PERSON_HAS_USER_ACCOUNT');
        }
        $this->transaccion->ejecutar(function () use ($id, $persona, $origen): void {
            $this->crud->repositorio->actualizar(E::persona(), $id, ['PER_Estado' => 0]);
            $this->crud->auditar('DELETE_LOGIC', 'INV_PERSONA', ['id' => Ident::aTexto($id), 'email' => $persona['PER_Email_Corporativo']], $origen, $persona['SED_Sede']);
        });
    }

    private function exigirJefeVisible(?string $jefe): void
    {
        if (null !== $jefe && null === $this->datos->personaVisible(Ident::aHex($jefe))) {
            throw ErrorDominio::noEncontrado('MANAGER_NOT_FOUND');
        }
    }
}
