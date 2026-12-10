<?php

declare(strict_types=1);

namespace App\Http;

use App\Duplicates\DuplicateCheck;
use App\Duplicates\Domain\DuplicateFound;
use App\Repositorio\GobiernoRepositorio;
use App\Seguridad\UsuarioActual;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ControllerEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Actions with #[ChecksDuplicates] answer 409 instead of creating a probable duplicate:
 *   INACTIVE_DUPLICATE   the same record is deactivated; `duplicate.reactivate` says how to bring it back;
 *   SIMILAR_NAME_EXISTS  it looks like others; sent again with X-Confirm-Similar: 1 it is created and
 *                        the confirmation stays in the audit log.
 *
 * It runs after IdempotencyListener (which replaces the action of a repeated request, so a retry does not ask again).
 */
final readonly class DuplicateGuardListener
{
    public const string HEADER = 'X-Confirm-Similar';
    private const string CONFIRMED = '_confirmed_similar';

    public function __construct(private DuplicateCheck $check, private UsuarioActual $current, private GobiernoRepositorio $audit)
    {
    }

    #[AsEventListener(event: KernelEvents::CONTROLLER, priority: -24)]
    public function onController(ControllerEvent $event): void
    {
        $rule = $event->getAttributes(ChecksDuplicates::class)[0] ?? null;
        $request = $event->getRequest();
        $body = null === $rule ? null : json_decode($request->getContent(), true);
        // A body that is not an object is answered by the validation of the action.
        if (!$rule instanceof ChecksDuplicates || !\is_array($body)) {
            return;
        }
        $catalog = $request->attributes->get('clave');
        $found = $this->check->check($rule->kind, $body, \is_string($catalog) ? $catalog : null, $this->current->usuario()->rol);
        if (null === $found) {
            return;
        }
        if (DuplicateFound::SIMILAR === $found->code && '1' === $request->headers->get(self::HEADER)) {
            $request->attributes->set(self::CONFIRMED, $found);

            return;
        }
        $answer = new JsonResponse(['detail' => $found->code, 'duplicate' => ['name' => $found->name, 'matches' => $found->matches, 'reactivate' => $found->reactivate]], 409);
        $event->setController(static fn (): JsonResponse => $answer);
    }

    /** The record was created knowing it looks like others: who decided it and which ones were shown. */
    #[AsEventListener(event: KernelEvents::RESPONSE, priority: -16)]
    public function onResponse(ResponseEvent $event): void
    {
        $request = $event->getRequest();
        $found = $request->attributes->get(self::CONFIRMED);
        if (!$found instanceof DuplicateFound || 201 !== $event->getResponse()->getStatusCode()) {
            return;
        }
        $this->audit->registrarAuditoria('CONFIRM_SIMILAR', $found->table, ['nombre' => $found->name, 'parecidos' => array_column($found->matches, 'name')],
            $this->current->usuario()->id, ClienteHttp::ip($request), ClienteHttp::userAgent($request));
    }
}
