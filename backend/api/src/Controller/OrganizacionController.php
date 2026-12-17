<?php

declare(strict_types=1);

namespace App\Controller;

use App\Http\Versioned;
use App\Http\Peticion;
use App\Crud\Campo;
use App\Crud\Esquema;
use App\Accounting\Application\AssetTransfers;
use App\Crud\Operaciones;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Validacion\Entrada;
use App\Http\ErrorApi;
use App\Http\Limite;
use App\Http\MergeRequest;
use App\Inventario\CountryChange;
use App\Organizacion\Entidades as E;
use App\Organizacion\Identidades;
use App\Organizacion\Infrastructure\Sugerencias;
use App\Seguridad\Autenticado;
use App\Seguridad\CodigosOperador;
use App\Seguridad\UsuarioActual;
use App\Organizacion\Infrastructure\OrganizacionStore;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Organización: departamentos, cargos, personas y cuentas de usuario.
 * Personas y su información: inventario con personas e identidades (nunca
 * Consulta ni Administración). Cuentas: las modifica SUPER_ADMIN; ADMIN_SEGURIDAD las consulta y cierra sesiones.
 */
#[Route('/api/v1/org')]
#[Autenticado]
final readonly class OrganizacionController
{
    private const array PERSONAS = [...Roles::LECTURA_PERSONAS, ...Roles::IAM];

    public function __construct(
        private Operaciones $crud,
        private Identidades $identidades,
        private Sugerencias $sugerencias,
        private OrganizacionStore $datos,
        private UsuarioActual $actual,
        private \App\Organizacion\Departamentos $departamentos,
        private \App\Organizacion\Personas $padron,
        private \App\Organizacion\PersonMerge $uniones,
        private CountryChange $cambioDePais,
        private \App\Documentos\FormatoLocal $formato,
        private \App\Ubicacion\SiteSetup $altaDeSede,
        private \App\Ubicacion\Infrastructure\ConsultasUbicacion $lugares,
        private \App\Organizacion\InitialSetup $puestaEnMarcha,
    ) {
    }

    /** Sedes que el usuario puede ver (todas si su alcance es global), con su ubicación. */
    #[Route('/sedes', methods: ['GET'])]
    public function sedes(): JsonResponse
    {
        $filas = $this->datos->sedesVisibles();

        return new JsonResponse(array_map(static fn (array $f): array => ['SED_Sede' => (int) $f['SED_Sede'], 'SED_Nombre' => $f['SED_Nombre'],
            'ubicacion' => implode(', ', array_filter([$f['MUN_Nombre'], $f['PAI_Nombre']])),
            // País de la sede (ISO): el teléfono de quien trabaja ahí se propone con su código de marcación.
            'pais_iso' => null === $f['PAI_Codigo_ISO'] ? null : strtoupper((string) $f['PAI_Codigo_ISO']),
            // Moneda local de su país: el ingreso a bodega la propone y admite además USD y CHF.
            'moneda' => $f['PAI_Moneda'] ?? null], $filas));
    }

    /** Países, regiones y ciudades ya registrados: se eligen al crear una sede en vez de escribirlos otra vez. */
    #[Route('/lugares', methods: ['GET'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function lugares(): JsonResponse
    {
        return new JsonResponse($this->lugares->knownPlaces());
    }

    /** Alta de una sede en un paso: país, región, ciudad y nombre (App\Ubicacion\SiteSetup). */
    #[Route('/sedes', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function crearSede(Request $r): JsonResponse
    {
        $e = Peticion::json($r);
        [, $country] = $e->campo(Campo::texto('country', true, 2, 2), true);
        [, $countryName] = $e->campo(Campo::texto('country_name', true, 2, 100), true);
        [, $currency] = $e->campo(new Campo('currency', opciones: \App\Dominio\Moneda::ADMITIDAS), true);
        [, $region] = $e->campo(Campo::texto('region', true, 2, 100), true);
        [, $city] = $e->campo(Campo::texto('city', true, 2, 100), true);
        [, $name] = $e->campo(Campo::texto('name', true, 3, 150), true);
        [, $street] = $e->campo(Campo::texto('street', max: 200), true);
        $e->validar();

        return new JsonResponse($this->altaDeSede->create(['country' => strtoupper((string) $country), 'country_name' => (string) $countryName,
            'currency' => null === $currency ? null : (string) $currency, 'region' => (string) $region, 'city' => (string) $city, 'name' => (string) $name,
            'street' => null === $street ? null : (string) $street], ClienteHttp::origen($r)), 201);
    }

    // ================= PUESTA EN MARCHA =================

    /** ¿Falta designar al responsable de TI? Solo en una instalación que nunca tuvo un ADMIN_TI. */
    #[Route('/setup/it-lead', methods: ['GET'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function faltaResponsableDeTi(): JsonResponse
    {
        return new JsonResponse(['pending' => $this->puestaEnMarcha->needsItLead()]);
    }

    /** Designa al responsable de TI: persona y cuenta de ADMIN_TI juntas. La contraseña temporal sale una sola vez. */
    #[Route('/setup/it-lead', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    #[Limite('10/minute')]
    public function designarResponsableDeTi(Request $r): JsonResponse
    {
        $e = Peticion::json($r);
        [, $first] = $e->campo(Campo::nombrePersona('first_name', true, 2, 50), true);
        [, $last] = $e->campo(Campo::nombrePersona('last_name', true, 2, 50), true);
        [, $email] = $e->campo(new Campo('email', Campo::CORREO, true), true);
        [, $username] = $e->campo(new Campo('username', requerido: true, min: 4, max: 50), true);
        [, $language] = $e->campo(new Campo('language', opciones: ['es', 'en', 'it']), true);
        $e->validar();
        $temporal = $this->puestaEnMarcha->appointItLead(['first_name' => (string) $first, 'last_name' => (string) $last, 'email' => (string) $email,
            'username' => (string) $username, 'language' => (string) ($language ?? 'es')], $this->actual->usuario(), ClienteHttp::origen($r), $this->auditor($r));
        $respuesta = new JsonResponse(['username' => $username, 'temporary_password' => $temporal], 201);
        $respuesta->headers->set('Cache-Control', 'no-store');

        return $respuesta;
    }

    /** Qué le falta registrar a TI en una instalación nueva; null para quien solo administra algunas sedes. */
    #[Route('/setup/progress', methods: ['GET'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function avanceDePuestaEnMarcha(): JsonResponse
    {
        return new JsonResponse(['steps' => $this->puestaEnMarcha->progress()]);
    }

    // ================= DEPARTAMENTOS =================

    /** Departamentos con personas activas, activos asignados y desglose por tipo. */
    #[Route('/departamentos/resumen', methods: ['GET'], priority: 10)]
    #[Autenticado(roles: Roles::LECTURA_PERSONAS)]
    #[Limite('10/minute')]
    public function resumenDepartamentos(): JsonResponse
    {
        return new JsonResponse($this->departamentos->resumen());
    }

    /** Personas activas del departamento con los activos que tienen asignados. */
    #[Route('/departamentos/{id}/detalle', methods: ['GET'])]
    #[Autenticado(roles: Roles::LECTURA_PERSONAS)]
    #[Limite('10/minute')]
    public function detalleDepartamento(Request $r): JsonResponse
    {
        return new JsonResponse($this->departamentos->detalle(Peticion::enteroDeRuta($r)));
    }

    #[Route('/departamentos', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function listarDepartamentos(): JsonResponse
    {
        return new JsonResponse($this->crud->repositorio->listar(E::departamento()));
    }

    #[Route('/departamentos/{id}', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function obtenerDepartamento(Request $r): JsonResponse
    {
        return new JsonResponse($this->crud->obtenerO404(E::departamento(), Peticion::enteroDeRuta($r), 'DEPARTMENT_NOT_FOUND'));
    }

    #[Route('/departamentos', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    #[\App\Http\ChecksDuplicates(\App\Duplicates\DuplicateCheck::DEPARTMENT)]
    public function crearDepartamento(Request $r): JsonResponse
    {
        $d = $this->creacion(E::departamento(), $r, ['DEP_Nombre', 'DEP_Codigo_Costos', 'DEP_Descripcion']);

        return new JsonResponse($this->departamentos->crear($d, ClienteHttp::origen($r)), 201);
    }

    #[Route('/departamentos/{id}', methods: ['PATCH'])]
    #[Versioned('INV_DEPARTAMENTO', 'DEP_Departamento')]
    #[Autenticado(roles: Roles::ADMIN)]
    public function actualizarDepartamento(Request $r): JsonResponse
    {
        $id = Peticion::enteroDeRuta($r);
        $cambios = $this->cambios(E::departamento(), $r);

        return new JsonResponse($this->departamentos->cambiar($id, $cambios, ClienteHttp::origen($r)));
    }

    #[Route('/departamentos/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function eliminarDepartamento(Request $r): Response
    {
        $this->departamentos->eliminar(Peticion::enteroDeRuta($r), ClienteHttp::origen($r));

        return new Response(null, 204);
    }

    /** Cargo, jefe y área más probables para una persona nueva del departamento. */
    #[Route('/departamentos/{id}/contexto', methods: ['GET'])]
    #[Autenticado(roles: Roles::LECTURA_PERSONAS)]
    public function contextoDepartamento(Request $r): JsonResponse
    {
        return new JsonResponse($this->sugerencias->departamento(Peticion::enteroDeRuta($r)));
    }

    // ================= CARGOS =================

    #[Route('/cargos', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function listarCargos(): JsonResponse
    {
        return new JsonResponse($this->crud->repositorio->listar(E::cargo()));
    }

    #[Route('/cargos/{id}', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function obtenerCargo(Request $r): JsonResponse
    {
        return new JsonResponse($this->crud->obtenerO404(E::cargo(), Peticion::enteroDeRuta($r), 'POSITION_NOT_FOUND'));
    }

    #[Route('/cargos', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    #[\App\Http\ChecksDuplicates(\App\Duplicates\DuplicateCheck::POSITION)]
    public function crearCargo(Request $r): JsonResponse
    {
        $d = $this->creacion(E::cargo(), $r);

        return new JsonResponse($this->crud->crear(E::cargo(), $d, ClienteHttp::origen($r), ['nombre' => $d['CAR_Nombre']]), 201);
    }

    #[Route('/cargos/{id}', methods: ['PATCH'])]
    #[Versioned('INV_CARGO', 'CAR_Cargo')]
    #[Autenticado(roles: Roles::ADMIN)]
    public function actualizarCargo(Request $r): JsonResponse
    {
        $id = Peticion::enteroDeRuta($r);
        $cambios = $this->cambios(E::cargo(), $r);
        $this->crud->obtenerO404(E::cargo(), $id, 'POSITION_NOT_FOUND');

        return new JsonResponse($this->crud->actualizar(E::cargo(), $id, $cambios, ClienteHttp::origen($r)));
    }

    #[Route('/cargos/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function eliminarCargo(Request $r): Response
    {
        $id = Peticion::enteroDeRuta($r);
        $cargo = $this->crud->obtenerO404(E::cargo(), $id, 'POSITION_NOT_FOUND');
        $this->crud->sinHijos('INV_PERSONA', 'CAR_Cargo', $id, 'CANNOT_DELETE_POSITION_HAS_PERSONS');
        $this->crud->eliminar(E::cargo(), $id, ClienteHttp::origen($r), ['id' => $id, 'nombre' => $cargo['CAR_Nombre']]);

        return new Response(null, 204);
    }

    // ================= PERSONAS =================

    /** Padrón de personas de las sedes del alcance (datos personales: límite anti-scraping). */
    #[Route('/personas', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    #[Limite('20/minute')]
    public function listarPersonas(): JsonResponse
    {
        $people = $this->padron->listar();
        // A quien lleva el padrón no le sirven las cuentas de administración: no son empleados ni se les entrega equipo.
        if (!\in_array($this->actual->usuario()->rol, Roles::IAM, true)) {
            $people = array_values(array_filter($people, static fn (array $p): bool => !\App\Dominio\Persona::esInterno($p['PER_Email_Corporativo'])));
        }

        return new JsonResponse($people);
    }

    /**
     * Personas que coinciden con lo escrito (`q`, mínimo 2 letras), hasta 20: las pantallas buscan aquí en lugar de
     * descargar el padrón entero. `inactivas=1` incluye a las dadas de baja.
     */
    #[Route('/personas/buscar', methods: ['GET'], priority: 10)]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    #[Limite('60/minute')]
    public function buscarPersonas(Request $r): JsonResponse
    {
        $e = Peticion::consulta($r);
        [, $q] = $e->campo(Campo::texto('q', max: 64), true);
        [, $inactivas] = $e->campo(Campo::entero('inactivas', minimo: 0, maximo: 1), true);
        $e->validar();
        // Buscar a quien ya salió es de quien administra el padrón; los selectores de las operaciones solo ofrecen activas.
        if (1 === $inactivas && !\in_array($this->actual->usuario()->rol, [Roles::ADMIN_TI, ...Roles::IAM], true)) {
            throw ErrorDominio::prohibido('INACTIVE_PEOPLE_SEARCH_REQUIRES_ADMIN');
        }
        // Es la lista de un selector: nombre, correo, código, sede. El documento y el vínculo con el directorio se ven
        // en la ficha de la persona (GET /personas/{id}), no en cada búsqueda.
        $ocultos = ['PER_National_Id_Country' => true, 'PER_National_Id_Hint' => true, 'PER_AD_GUID' => true, 'PER_AD_Sincronizado_En' => true];

        return new JsonResponse(array_map(static fn (array $p): array => array_diff_key($p, $ocultos), $this->padron->buscar((string) $q, 1 !== $inactivas)));
    }

    /** Personas sin usuario asignado. */
    #[Route('/personas/disponibles', methods: ['GET'], priority: 10)]
    #[Autenticado(roles: self::PERSONAS)]
    #[Limite('20/minute')]
    public function personasDisponibles(): JsonResponse
    {
        return new JsonResponse($this->padron->listar(sinCuenta: true));
    }

    #[Route('/personas/{id}', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function obtenerPersona(Request $r): JsonResponse
    {
        return new JsonResponse($this->padron->visible(Peticion::uuidDeRuta($r)));
    }

    /**
     * Alta de persona: TI y, desde la creación de cuentas, IAM (el empleado puede no estar registrado aún;
     * mejora 15). Editarla o darla de baja sigue siendo solo de TI.
     */
    #[Route('/personas', methods: ['POST'])]
    #[Autenticado(roles: [...Roles::ADMIN, ...Roles::IAM], functions: [ExtraFunction::RegisterEmployees])]
    #[\App\Http\ChecksDuplicates(\App\Duplicates\DuplicateCheck::PERSON)]
    public function crearPersona(Request $r): JsonResponse
    {
        $d = $this->creacion(E::persona(), $r, array_values(array_diff(array_keys(E::persona()->campos), ['PER_Estado'])));

        $document = self::documento($r);
        // Los datos de identidad los maneja TI: quien crea cuentas (IAM) registra a la persona sin ellos.
        if (false !== $document && !\in_array($this->actual->usuario()->rol, Roles::ADMIN, true)) {
            throw new ErrorApi(403, 'NOT_ENOUGH_PERMISSIONS');
        }

        return new JsonResponse($this->padron->crear($d, ClienteHttp::origen($r), false === $document ? null : $document), 201);
    }

    /** El documento de identidad completo: solo ADMIN_TI, una persona a la vez y con registro en la auditoría. */
    #[Route('/personas/{id}/documento', methods: ['GET'])]
    #[Autenticado(roles: Roles::ADMIN)]
    #[Limite('20/minute')]
    public function documentoDePersona(Request $r): JsonResponse
    {
        $respuesta = new JsonResponse(['national_id' => $this->padron->nationalId(Peticion::uuidDeRuta($r), ClienteHttp::origen($r))]);
        $respuesta->headers->set('Cache-Control', 'no-store');

        return $respuesta;
    }

    /** `national_id`: {country, number}, null para quitarlo; false si no viene. */
    private static function documento(Request $r): \App\Dominio\NationalId|false|null
    {
        $cuerpo = $r->toArray();
        if (!\array_key_exists('national_id', $cuerpo)) {
            return false;
        }
        $valor = $cuerpo['national_id'];
        if (null === $valor) {
            return null;
        }
        if (!\is_array($valor) || !\is_string($valor['country'] ?? null) || !\is_string($valor['number'] ?? null)) {
            throw new ErrorApi(400, 'NATIONAL_ID_INVALID');
        }

        return \App\Dominio\NationalId::of($valor['country'], $valor['number']);
    }

    #[Route('/personas/{id}', methods: ['PATCH'])]
    #[Versioned('INV_PERSONA', 'PER_Persona', uuid: true)]
    #[Autenticado(roles: Roles::ADMIN, functions: [ExtraFunction::RegisterEmployees])]
    public function actualizarPersona(Request $r): JsonResponse
    {
        $id = Peticion::uuidDeRuta($r);
        $cambios = $this->cambios(E::persona(), $r);
        $documento = self::documento($r);
        // La función adicional corrige datos: la salida de una persona y su documento de identidad siguen siendo de TI.
        if (!$this->actual->usuario()->alcanza(Roles::ADMIN) && (false !== $documento || \array_key_exists('PER_Estado', $cambios))) {
            throw new ErrorApi(403, 'NOT_ENOUGH_PERMISSIONS');
        }

        return new JsonResponse($this->padron->cambiar($id, $cambios, ClienteHttp::origen($r), $documento));
    }

    /** Baja lógica (preserva el historial). */
    #[Route('/personas/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function eliminarPersona(Request $r): Response
    {
        $this->padron->eliminar(Peticion::uuidDeRuta($r), ClienteHttp::origen($r));

        return new Response(null, 204);
    }

    /** Qué pasaría al unir a una persona repetida con otra: lo que se mueve, los datos distintos y lo que lo impide. */
    #[Route('/personas/{id}/merge/{into}', methods: ['GET'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function previaUnionDePersonas(Request $r): JsonResponse
    {
        return new JsonResponse($this->uniones->preview(Peticion::uuidDeRuta($r), Peticion::uuidDeRuta($r, 'into'), $this->actual->usuario()));
    }

    /** Une a una persona repetida con otra. No se puede deshacer. */
    #[Route('/personas/{id}/merge/{into}', methods: ['POST'])]
    #[Autenticado(roles: Roles::ADMIN)]
    public function unirPersonas(Request $r): JsonResponse
    {
        [$take, $fromVersion, $intoVersion] = MergeRequest::confirmation($r);

        return new JsonResponse($this->uniones->merge(Peticion::uuidDeRuta($r), Peticion::uuidDeRuta($r, 'into'), $take, $fromVersion, $intoVersion,
            $this->actual->usuario(), ClienteHttp::origen($r)));
    }

    /** La persona deja de trabajar en un país y sigue en otro: una sola ficha, con la relación anterior y lo que decida de sus equipos. */
    #[Route('/personas/{id}/country-change', methods: ['PATCH'])]
    #[Versioned('INV_PERSONA', 'PER_Persona', uuid: true)]
    #[Autenticado(roles: Roles::ADMIN)]
    public function cambiarDePais(Request $r): JsonResponse
    {
        $e = Peticion::json($r);
        [, $sede] = $e->campo(Campo::entero('site', true, minimo: 1), true);
        [, $desde] = $e->campo(new Campo('started_on', Campo::FECHA, true), true);
        [, $codigo] = $e->campo(Campo::texto('employee_code', max: 30), false);
        [, $area] = $e->campo(Campo::entero('area', minimo: 1), false);
        $trasladar = [];
        foreach ($e->lista('transfer', 200) ?? [] as $i => $item) {
            $s = Entrada::de(\is_array($item) ? $item : [], "body.transfer.{$i}");
            [, $activo] = $s->campo(new Campo('asset', Campo::UUID, true), true);
            [, $base] = $s->campo(new Campo('basis', opciones: AssetTransfers::BASES), false);
            [, $monto] = $s->campo(new Campo('amount', Campo::DECIMAL, max: 14, escala: 2, minimo: 0), false);
            $trasladar[] = ['asset' => (string) $activo, 'basis' => null === $base ? null : (string) $base, 'amount' => null === $monto ? null : (string) $monto,
                'currency' => $s->moneda('currency')];
            $e->absorber($s);
        }
        $e->validar();
        $trasladar = array_map(static fn (array $t): array => [...$t, 'asset' => Ident::aHex($t['asset'])], $trasladar);

        return new JsonResponse($this->cambioDePais->change(Peticion::uuidDeRuta($r), ['site' => (int) $sede, 'started_on' => (string) $desde,
            'employee_code' => null === $codigo ? null : (string) $codigo, 'area' => null === $area ? null : (int) $area, 'transfer' => $trasladar],
            self::documento($r) ?: null, $this->formato->ahora()->format('Y-m-d'), $this->actual->usuario(), ClienteHttp::origen($r)));
    }

    /** Departamento, cargo, jefe, área habitual, activos en custodia y, para IAM, usuario y rol sugeridos. */
    #[Route('/personas/{id}/contexto', methods: ['GET'])]
    #[Autenticado(roles: self::PERSONAS, functions: [ExtraFunction::RegisterEmployees])]
    public function contextoPersona(Request $r): JsonResponse
    {
        $id = Peticion::uuidDeRuta($r);

        return new JsonResponse([...$this->sugerencias->persona($id), 'email_managed_by' => $this->padron->correoAdministradoPor($this->padron->visible($id))]);
    }

    // ================= USUARIOS (identidades y accesos) =================

    #[Route('/usuarios', methods: ['GET'])]
    #[Autenticado(roles: Roles::IAM)]
    #[Limite('30/minute')]
    public function listarUsuarios(): JsonResponse
    {
        return new JsonResponse($this->identidades->listar());
    }

    #[Route('/usuarios/seguridad/resumen', methods: ['GET'], priority: 10)]
    #[Autenticado(roles: Roles::IAM)]
    public function resumenSeguridad(): JsonResponse
    {
        return new JsonResponse($this->identidades->resumenSeguridad());
    }

    #[Route('/usuarios/seguridad/sesiones', methods: ['GET'], priority: 10)]
    #[Autenticado(roles: Roles::IAM)]
    public function sesionesActivas(): JsonResponse
    {
        return new JsonResponse($this->identidades->todasLasSesiones($this->actual->usuario()));
    }

    #[Route('/usuarios/{id}', methods: ['GET'])]
    #[Autenticado(roles: Roles::IAM)]
    public function obtenerUsuario(Request $r): JsonResponse
    {
        return new JsonResponse($this->identidades->respuesta(Peticion::uuidDeRuta($r)) ?? throw new ErrorApi(404, 'USER_NOT_FOUND'));
    }

    #[Route('/usuarios', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function crearUsuario(Request $r): JsonResponse
    {
        $e = Peticion::json($r);
        [, $username] = $e->campo(new Campo('USU_Username', requerido: true, min: 4, max: 50), true);
        [, $password] = $e->campo(new Campo('USU_Password', min: 8, max: 128), true);
        [, $rol] = $e->campo(new Campo('USU_Rol', requerido: true, opciones: Roles::TODOS), true);
        [, $sso] = $e->campo(Campo::logico('USU_SSO_Habilitado'), true);
        [, $proveedor] = $e->campo(new Campo('USU_SSO_Provider', opciones: ['microsoft', 'google']), true);
        // Sin empleado: cuenta de administración con su nombre y el correo al que llegan sus avisos.
        $sinEmpleado = true === ($r->toArray()['without_employee'] ?? null);
        [, $persona] = $e->campo(new Campo('PER_Persona', Campo::UUID, !$sinEmpleado), true);
        [, $nombreCuenta] = $e->campo(new Campo('account_name', min: 2, max: 50), true);
        [, $avisos] = $e->campo(new Campo('notification_email', Campo::CORREO, $sinEmpleado), true);
        [, $global] = $e->campo(Campo::logico('USU_Alcance_Global'), true);
        $sedes = $this->listaEnteros($e, 'sedes') ?? [];
        $functions = self::functionList($e) ?? [];
        if (null === $password && true !== $sso) {
            $e->errorDeValor('USU_Password', 'AUTH_METHOD_REQUIRED', null);
        } elseif (null !== $proveedor && true !== $sso) {
            $e->errorDeValor('USU_SSO_Provider', 'SSO_PROVIDER_REQUIRES_SSO_ENABLED', $proveedor);
        }
        $e->validar();
        // La entrada de usuario no se recorta (contraseñas): se usa tal cual llegó.
        $crudo = $r->toArray();

        return new JsonResponse($this->identidades->crear([
            'USU_Username' => (string) $crudo['USU_Username'], 'USU_Password' => isset($crudo['USU_Password']) ? (string) $crudo['USU_Password'] : null,
            'USU_Rol' => (string) $rol, 'USU_SSO_Habilitado' => (bool) $sso, 'USU_SSO_Provider' => $proveedor, 'PER_Persona' => $sinEmpleado ? null : (string) $persona,
            'USU_Alcance_Global' => (bool) $global, 'sedes' => $sedes, 'notification_email' => $avisos, 'account_name' => $nombreCuenta, 'functions' => $functions,
        ], $this->actual->usuario(), $this->auditor($r), ClienteHttp::origen($r)), 201);
    }

    #[Route('/usuarios/{id}', methods: ['PATCH'])]
    #[Versioned('INV_USUARIO', 'USU_Usuario', uuid: true)]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function actualizarUsuario(Request $r): JsonResponse
    {
        $id = Peticion::uuidDeRuta($r);

        return new JsonResponse($this->identidades->actualizar($id, $this->cambiosUsuario($r), $this->actual->usuario(), $this->auditor($r), ClienteHttp::ip($r), self::confirmed($r)));
    }

    /** `?confirm=true`: quien lo pide ya vio que deja el sistema sin un administrador de TI. */
    private static function confirmed(Request $r): bool
    {
        return 'true' === $r->query->get('confirm');
    }

    /** Desactivación lógica (preserva la auditoría). */
    #[Route('/usuarios/{id}', methods: ['DELETE'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function desactivarUsuario(Request $r): Response
    {
        $this->identidades->actualizar(Peticion::uuidDeRuta($r), ['USU_Estado' => false], $this->actual->usuario(), $this->auditor($r), ClienteHttp::ip($r), self::confirmed($r));

        return new Response(null, 204);
    }

    /** Contraseña temporal (se devuelve UNA sola vez), cambio obligatorio y sesiones cerradas. */
    #[Route('/usuarios/{id}/password/reset', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    #[Limite('10/minute')]
    public function restablecerContrasena(Request $r): JsonResponse
    {
        $temporal = $this->identidades->restablecerContrasena(Peticion::uuidDeRuta($r), $this->actual->usuario(), $this->auditor($r), ClienteHttp::ip($r));
        $respuesta = new JsonResponse(['temporary_password' => $temporal]);
        $respuesta->headers->set('Cache-Control', 'no-store');

        return $respuesta;
    }

    #[Route('/usuarios/{id}/2fa/reset', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function restablecer2fa(Request $r): JsonResponse
    {
        $this->identidades->restablecer2fa(Peticion::uuidDeRuta($r), $this->actual->usuario(), $this->auditor($r));

        return new JsonResponse(['status' => 'success', 'message' => '2FA_RESET']);
    }

    /** Borra el código de operador de la cuenta (olvidado o expuesto); su dueño define uno nuevo en su perfil. */
    #[Route('/usuarios/{id}/operator-code/reset', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function restablecerCodigoOperador(Request $r, CodigosOperador $codigos): JsonResponse
    {
        $codigos->restablecer($this->actual->usuario(), Peticion::uuidDeRuta($r), ClienteHttp::ip($r));

        return new JsonResponse(['status' => 'success', 'message' => 'OPERATOR_CODE_RESET']);
    }

    #[Route('/usuarios/{id}/unlock', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function desbloquear(Request $r): JsonResponse
    {
        $this->identidades->desbloquear(Peticion::uuidDeRuta($r), $this->actual->usuario(), $this->auditor($r));

        return new JsonResponse(['status' => 'success']);
    }

    /** Bloqueo administrativo con motivo y, si se da, hasta el final de `until` (AAAA-MM-DD); sin fecha, indefinido. */
    #[Route('/usuarios/{id}/lock', methods: ['POST'])]
    #[Autenticado(roles: [Roles::SUPER_ADMIN])]
    public function bloquear(Request $r): JsonResponse
    {
        $entrada = Peticion::json($r);
        $motivo = $entrada->texto('reason', 5, 500);
        $hasta = $entrada->patron('until', '^\d{4}-\d{2}-\d{2}$');
        $entrada->validar();
        $this->identidades->bloquear(Peticion::uuidDeRuta($r), $this->actual->usuario(), $this->auditor($r), (string) $motivo, $hasta, self::confirmed($r));

        return new JsonResponse(['status' => 'success']);
    }

    #[Route('/usuarios/{id}/sessions/revoke', methods: ['POST'])]
    #[Autenticado(roles: Roles::IAM)]
    public function revocarSesiones(Request $r): JsonResponse
    {
        $this->identidades->revocarSesiones(Peticion::uuidDeRuta($r), $this->actual->usuario(), $this->auditor($r));

        return new JsonResponse(['status' => 'success']);
    }

    #[Route('/usuarios/{id}/sessions', methods: ['GET'])]
    #[Autenticado(roles: Roles::IAM)]
    public function sesionesDeUsuario(Request $r): JsonResponse
    {
        return new JsonResponse($this->identidades->sesionesDe(Peticion::uuidDeRuta($r), $this->actual->usuario()));
    }

    #[Route('/usuarios/{id}/sessions/{sesion}', methods: ['DELETE'])]
    #[Autenticado(roles: Roles::IAM)]
    public function cerrarSesion(Request $r, string $sesion): Response
    {
        $this->identidades->cerrarSesion(Peticion::uuidDeRuta($r), $sesion, $this->actual->usuario(), $this->auditor($r));

        return new Response(null, 204);
    }

    // ================= apoyo =================

    /** @return array<string, mixed> */
    private function cambiosUsuario(Request $r): array
    {
        $e = Peticion::json($r);
        $cambios = [];
        foreach ([new Campo('USU_Password', min: 8, max: 128), new Campo('USU_Rol', opciones: Roles::TODOS), Campo::logico('USU_Estado'),
            Campo::logico('USU_SSO_Habilitado'), new Campo('USU_SSO_Provider', opciones: ['microsoft', 'google']), Campo::logico('USU_Alcance_Global'),
            new Campo('PER_Email_Corporativo', Campo::CORREO), new Campo('notification_email', Campo::CORREO)] as $campo) {
            [$presente, $valor] = $e->campo($campo, false);
            if ($presente) {
                $cambios[$campo->nombre] = $valor;
            }
        }
        if (\array_key_exists('sedes', $r->toArray())) {
            $cambios['sedes'] = $this->listaEnteros($e, 'sedes');
        }
        if (\array_key_exists('functions', $r->toArray())) {
            $cambios['functions'] = self::functionList($e) ?? [];
        }
        $e->validar();
        if (isset($cambios['USU_Password'])) {
            $cambios['USU_Password'] = (string) $r->toArray()['USU_Password'];
        }

        return $cambios;
    }

    /** @return list<string>|null additional functions, all from the closed list */
    private static function functionList(Entrada $e): ?array
    {
        $functions = $e->textos('functions', \count(ExtraFunction::cases()));
        foreach ($functions ?? [] as $i => $function) {
            if (null === ExtraFunction::tryFrom($function)) {
                $e->errorDeValor("functions.{$i}", 'FUNCTION_UNKNOWN', $function);
            }
        }

        return null === $functions ? null : array_values(array_unique($functions));
    }

    /** @return list<int>|null */
    private function listaEnteros(Entrada $e, string $campo): ?array
    {
        $lista = $e->lista($campo, 200);
        foreach ($lista ?? [] as $i => $valor) {
            if (!\is_int($valor)) {
                $e->errorDeValor("{$campo}.{$i}", 'INT_REQUIRED', $valor);
            }
        }

        return null === $lista ? null : array_values(array_filter($lista, 'is_int'));
    }

    private function auditor(Request $r): \Closure
    {
        return fn (string $accion, string $entidad, array $snapshot) => $this->crud->auditar($accion, $entidad, $snapshot, ClienteHttp::origen($r));
    }

    /**
     * @param list<string>|null $soloCampos
     *
     * @return array<string, mixed>
     */
    private function creacion(\App\Crud\Entidad $e, Request $r, ?array $soloCampos = null): array
    {
        $entrada = Peticion::json($r);
        $datos = Esquema::creacion($e, $entrada, $soloCampos);
        $entrada->validar();

        return $datos;
    }

    /** @return array<string, mixed> */
    private function cambios(\App\Crud\Entidad $e, Request $r): array
    {
        $entrada = Peticion::json($r);
        $datos = Esquema::actualizacion($e, $entrada);
        $entrada->validar();

        return $datos;
    }
}
