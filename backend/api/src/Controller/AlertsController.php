<?php

declare(strict_types=1);

namespace App\Controller;

use App\Alerts\Application\AlertInbox;
use App\Alerts\Application\AlertPreferences;
use App\Alerts\Application\AlertThresholdsAdmin;
use App\Alerts\Application\Cartridges;
use App\Alerts\Domain\AlertKind;
use App\Alerts\Domain\CartridgeRules;
use App\Alerts\Domain\ThresholdKey;
use App\Crud\Campo;
use App\Dominio\ExtraFunction;
use App\Dominio\Roles;
use App\Http\ClienteHttp;
use App\Http\Limite;
use App\Http\Peticion;
use App\Seguridad\Autenticado;
use App\Seguridad\ConCodigoOperador;
use App\Seguridad\UsuarioActual;
use App\Validacion\Entrada;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Avisos y umbrales (mejora 11): la campana y las preferencias de cada persona, los umbrales que
 * fijan TI y los técnicos, y el nivel de los cartuchos de las impresoras.
 */
#[Route('/api/v1', requirements: ['id' => '\d+'])]
final readonly class AlertsController
{
    /** Roles que pueden recibir algún aviso. */
    private const array RECEPTORES = [Roles::ADMIN_TI, Roles::TECNICO, Roles::COMPRAS, Roles::AUDITOR, Roles::CONSULTA];

    public function __construct(
        private AlertInbox $inbox,
        private AlertPreferences $preferences,
        private AlertThresholdsAdmin $thresholds,
        private Cartridges $cartridges,
        private UsuarioActual $actual,
    ) {
    }

    #[Route('/me/notificaciones', methods: ['GET'])]
    #[Autenticado(roles: self::RECEPTORES)]
    public function notificaciones(): JsonResponse
    {
        return new JsonResponse($this->inbox->of($this->actual->usuario()->id));
    }

    #[Route('/me/notificaciones/{id}/leida', methods: ['POST'])]
    #[Autenticado(roles: self::RECEPTORES)]
    #[Limite('120/minute')]
    public function leida(int $id): JsonResponse
    {
        return new JsonResponse($this->inbox->markRead($this->actual->usuario()->id, $id));
    }

    #[Route('/me/notificaciones/leidas', methods: ['POST'])]
    #[Autenticado(roles: self::RECEPTORES)]
    #[Limite('30/minute')]
    public function todasLeidas(): JsonResponse
    {
        return new JsonResponse($this->inbox->markRead($this->actual->usuario()->id, null));
    }

    #[Route('/me/avisos', methods: ['GET'])]
    #[Autenticado(roles: self::RECEPTORES)]
    public function preferencias(): JsonResponse
    {
        $u = $this->actual->usuario();

        return new JsonResponse($this->preferences->list($u->id, $u->rol));
    }

    #[Route('/me/avisos', methods: ['PUT'])]
    #[Autenticado(roles: self::RECEPTORES)]
    #[Limite('30/minute')]
    public function guardarPreferencias(Request $request): JsonResponse
    {
        $e = Peticion::json($request);
        $crudos = $e->lista('items', \count(AlertKind::cases())) ?? [];
        $items = [];
        $tipos = array_map(static fn (AlertKind $k): string => $k->value, AlertKind::cases());
        foreach ($crudos as $i => $crudo) {
            $f = Entrada::de(\is_array($crudo) ? $crudo : [], "body.items.{$i}");
            $kind = $f->opcion('kind', $tipos);
            $enabled = $f->logico('enabled');
            $email = $f->logico('email');
            $inApp = $f->logico('in_app');
            [, $lead] = $f->campo(Campo::entero('lead', minimo: 1, maximo: 120), false);
            $reset = $f->logico('reset') ?? false;
            if (null === $kind) {
                $f->errorDeValor('kind', 'ALERT_KIND_NOT_ALLOWED', \is_array($crudo) ? ($crudo['kind'] ?? null) : null);
            }
            $e->absorber($f);
            $items[] = ['kind' => (string) $kind, 'enabled' => $enabled ?? false, 'email' => $email ?? false, 'in_app' => $inApp ?? false,
                'lead' => null === $lead ? null : (int) $lead, 'reset' => $reset];
        }
        $e->validar();
        $u = $this->actual->usuario();

        return new JsonResponse($this->preferences->save($u->id, $u->rol, $items, ClienteHttp::ip($request)));
    }

    #[Route('/avisos/umbrales', methods: ['GET'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    public function umbrales(): JsonResponse
    {
        return new JsonResponse($this->thresholds->list($this->actual->usuario()->rol));
    }

    /** Fija un umbral; `value: null` lo quita y vuelve a regir el de arriba (sede → global → por defecto). */
    #[Route('/avisos/umbrales', methods: ['PUT'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[Limite('60/minute')]
    public function guardarUmbral(Request $request): JsonResponse
    {
        $e = Peticion::json($request);
        $key = $e->opcion('key', array_map(static fn (ThresholdKey $k): string => $k->value, ThresholdKey::cases()));
        [, $site] = $e->campo(Campo::entero('site', minimo: 1), false);
        [, $subject] = $e->campo(Campo::entero('subject', minimo: 1), false);
        [, $value] = $e->campo(Campo::entero('value', minimo: 0, maximo: 100000), false);
        if (null === $key) {
            $e->errorDeValor('key', 'THRESHOLD_TARGET_INVALID', $e->crudo('key'));
        }
        $e->validar();
        $u = $this->actual->usuario();

        return new JsonResponse($this->thresholds->save($u->rol, $u->id, (string) $key, null === $site ? null : (int) $site,
            null === $subject ? null : (int) $subject, null === $value ? null : (int) $value, ClienteHttp::ip($request)));
    }

    /** Consumibles que admite una impresora y sus cartuchos (instalados y retirados), con lecturas. */
    #[Route('/cartuchos/activo/{activo}', methods: ['GET'])]
    #[Autenticado(roles: Roles::LECTURA_INVENTARIO, functions: [ExtraFunction::ViewInventory])]
    public function deActivo(Request $request): JsonResponse
    {
        return new JsonResponse($this->cartridges->ofAsset(Peticion::uuidDeRuta($request, 'activo')));
    }

    #[Route('/cartuchos/{id}/lectura', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[ConCodigoOperador]
    #[Limite('60/minute')]
    public function lectura(int $id, Request $request): JsonResponse
    {
        [$nivel, $nota] = $this->nivel($request);

        return new JsonResponse($this->cartridges->reading($id, $nivel, $nota, $this->actual->usuario()->id, ClienteHttp::ip($request)), 201);
    }

    #[Route('/cartuchos/{id}/recarga', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[ConCodigoOperador]
    #[Limite('30/minute')]
    public function recarga(int $id, Request $request): JsonResponse
    {
        [$nivel, $nota] = $this->nivel($request);

        return new JsonResponse($this->cartridges->refill($id, $nivel, $nota, $this->actual->usuario()->id, ClienteHttp::ip($request)), 201);
    }

    #[Route('/cartuchos/{id}/retiro', methods: ['POST'])]
    #[Autenticado(roles: Roles::OPERATIVO)]
    #[ConCodigoOperador]
    #[Limite('30/minute')]
    public function retiro(int $id, Request $request): JsonResponse
    {
        $e = Peticion::json($request);
        $motivo = $e->opcion('motivo', CartridgeRules::REMOVAL_REASONS);
        [, $nota] = $e->campo(Campo::texto('nota', max: 255), false);
        if (null === $motivo) {
            $e->errorDeValor('motivo', 'CARTRIDGE_REASON_INVALID', $e->crudo('motivo'));
        }
        $e->validar();

        return new JsonResponse($this->cartridges->remove($id, (string) $motivo, null === $nota || '' === $nota ? null : (string) $nota,
            $this->actual->usuario()->id, ClienteHttp::ip($request)));
    }

    /** @return array{0: int, 1: ?string} */
    private function nivel(Request $request): array
    {
        $e = Peticion::json($request);
        [, $nivel] = $e->campo(Campo::entero('nivel', true, minimo: 0, maximo: 100), true);
        [, $nota] = $e->campo(Campo::texto('nota', max: 255), false);
        $e->validar();

        return [(int) $nivel, null === $nota || '' === $nota ? null : (string) $nota];
    }
}
