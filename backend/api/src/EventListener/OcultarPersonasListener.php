<?php

declare(strict_types=1);

namespace App\EventListener;

use App\Dominio\Roles;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * CONSULTA y COMPRAS leen el inventario, no a las personas: quién tiene un equipo, quién lo pidió o quién responde por
 * él sale vacío en TODA respuesta JSON del inventario (así ninguna ruta nueva puede filtrarlo por olvido). Se conserva
 * la llave, en null, para que la pantalla sepa que hay una custodia sin saber de quién.
 * Fuera de estas rutas no aplica: registrar empleados o recibir compras tienen sus propios permisos.
 */
#[AsEventListener(event: KernelEvents::RESPONSE, priority: -127)]
final class OcultarPersonasListener
{
    private const string RUTAS = '#^/api/v1/(core|inventario|trazabilidad|mantenimiento|productividad)(/|$)#';
    /** Llaves que nombran a un empleado o lo identifican. */
    public const array LLAVES = ['persona', 'persona_nombre', 'persona_solicita', 'persona_id', 'custodio', 'responsable', 'solicitante',
        'origen_persona', 'destino_persona', 'KDX_Origen_Persona', 'KDX_Destino_Persona', 'PER_Persona', 'PER_Responsable', 'ACT_Responsable',
        'PER_Persona_Solicita', 'PER_Email_Corporativo', 'PER_Primer_Nombre', 'PER_Primer_Apellido'];

    public static function ocultaPersonas(?string $rol): bool
    {
        return null !== $rol && \in_array($rol, Roles::SIN_PERSONAS, true);
    }

    public static function quitarPersonas(mixed $dato): mixed
    {
        if ($dato instanceof \stdClass) {
            $limpio = new \stdClass();
            foreach (get_object_vars($dato) as $clave => $valor) {
                $limpio->{$clave} = \in_array((string) $clave, self::LLAVES, true) ? null : self::quitarPersonas($valor);
            }

            return $limpio;
        }

        return \is_array($dato) ? array_map(self::quitarPersonas(...), $dato) : $dato;
    }

    public function __invoke(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $respuesta = $event->getResponse();
        if (!$event->isMainRequest() || $respuesta->getStatusCode() >= 400 || 1 !== preg_match(self::RUTAS, $request->getPathInfo())
            || !self::ocultaPersonas($request->attributes->get('_rol'))
            || !str_starts_with((string) $respuesta->headers->get('Content-Type'), 'application/json')) {
            return;
        }
        try {
            $datos = json_decode((string) $respuesta->getContent(), false, 512, \JSON_THROW_ON_ERROR);
        } catch (\JsonException) {
            return;
        }
        $respuesta->setContent((string) json_encode(self::quitarPersonas($datos), \JSON_UNESCAPED_UNICODE | \JSON_UNESCAPED_SLASHES | \JSON_PRESERVE_ZERO_FRACTION));
    }
}
