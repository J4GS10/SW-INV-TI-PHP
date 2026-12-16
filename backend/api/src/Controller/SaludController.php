<?php

declare(strict_types=1);

namespace App\Controller;

use App\Adjuntos\Almacenes;
use App\Config\Ajustes;
use App\Correo\MetricasCorreo;
use App\Integracion\FuenteIntegracion;
use App\Seguridad\CacheAuth;
use App\Db\SondaBd;
use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Salud y métricas. /health/full y /metrics son internos: el Caddy del
 * despliegue los bloquea en el borde (@internal_only).
 */
final readonly class SaludController
{
    /**
     * Defensa en profundidad: además del cierre en el borde, solo se responde a quien llama desde el propio
     * contenedor (desplegar.sh las consulta con `exec … 127.0.0.1`) o desde la red interna de Docker sin pasar por
     * el proxy. Lo que llega por Caddy trae X-Forwarded-For: si el borde se configurara mal, igual no sale.
     */
    private static function interna(Request $request): bool
    {
        if ($request->headers->has('x-forwarded-for') || $request->headers->has('x-real-ip')) {
            return false;
        }
        $ip = (string) $request->server->get('REMOTE_ADDR', '');

        return '' !== $ip && \Symfony\Component\HttpFoundation\IpUtils::checkIp($ip, ['127.0.0.0/8', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    }

    public function __construct(
        private SondaBd $bd,
        private Ajustes $ajustes,
        private CacheAuth $redis,
        private Almacenes $almacenes,
        private MetricasCorreo $metricasCorreo,
        private FuenteIntegracion $fuente,
        private LoggerInterface $logger,
    ) {
    }

    #[Route('/', methods: ['GET'])]
    public function raiz(): JsonResponse
    {
        // En producción no se anuncia dónde está la documentación de la API.
        return new JsonResponse($this->ajustes->esProduccion() ? ['service' => $this->ajustes->nombreProyecto]
            : ['service' => $this->ajustes->nombreProyecto, 'docs' => $this->ajustes->prefijoApi.'/docs']);
    }

    /** Liveness + ping a Oracle, para el balanceador y el healthcheck del contenedor. */
    #[Route('/health', methods: ['GET'])]
    public function salud(): JsonResponse
    {
        $bdOk = $this->baseDisponible();

        // Es pública (la usan Caddy y los healthchecks): solo el estado. La versión y el entorno ayudarían a
        // quien busca qué atacar; están en /health/full, cerrada en el borde.
        return new JsonResponse([
            'status' => $bdOk ? 'ok' : 'degraded',
            'database' => $bdOk ? 'ok' : 'down',
        ], $bdOk ? 200 : 503);
    }

    /**
     * Salud extendida: base, Redis, almacenamiento y correo. Solo la base es
     * fatal (503); Redis, almacenamiento o correo caídos degradan con 200.
     */
    #[Route('/health/full', methods: ['GET'])]
    public function saludCompleta(Request $request): JsonResponse
    {
        if (!self::interna($request)) {
            return new JsonResponse(['detail' => 'FORBIDDEN'], 403);
        }
        $bdOk = $this->baseDisponible();
        $redis = $this->redis->disponible();
        if (false === $redis) {
            $this->logger->warning('health.redis_failed');
        }
        $almacenOk = $this->almacenes->actual()->disponible();
        if (!$almacenOk) {
            $this->logger->warning('health.storage_failed');
        }
        $correo = $this->metricasCorreo->resumen($this->fuente->obtener()->correo->lista());
        $degradado = false === $redis || !$almacenOk || 'down' === $correo['status'];

        return new JsonResponse([
            'status' => !$bdOk ? 'down' : ($degradado ? 'degraded' : 'ok'),
            'components' => [
                'database' => $bdOk ? 'ok' : 'down',
                'writer_database' => $bdOk ? 'ok' : 'down',
                'writer_probe_attempts' => 1,
                'redis' => match ($redis) { true => 'ok', null => 'disabled', false => 'down' },
                'storage' => $almacenOk ? 'ok' : 'down',
                'storage_backend' => $this->ajustes->almacenamiento,
                'smtp' => $correo['status'],
                'smtp_details' => $correo,
            ],
            'version' => Ajustes::version(),
            'environment' => $this->ajustes->entorno,
        ], $bdOk ? 200 : 503);
    }

    /** Métricas en formato de texto de Prometheus (sin librerías). */
    #[Route('/metrics', methods: ['GET'])]
    public function metricas(Request $request): Response
    {
        if (!self::interna($request)) {
            return new JsonResponse(['detail' => 'FORBIDDEN'], 403);
        }
        try {
            ['activos' => $activos, 'usuarios' => $usuarios, 'revocados' => $revocados, 'cola' => $cola] = $this->bd->conteos();
        } catch (\Throwable $e) {
            $this->logger->warning('metrics.query_failed', ['error' => mb_substr($e->getMessage(), 0, 300)]);

            return new JsonResponse(['status' => 'metrics_unavailable'], 503);
        }
        $correo = $this->metricasCorreo->resumen($this->fuente->obtener()->correo->lista());
        $lineas = [
            '# HELP inv_activos_total Total de activos registrados',
            '# TYPE inv_activos_total gauge',
            "inv_activos_total {$activos}",
            '# HELP inv_usuarios_activos Total de usuarios con USU_Estado=true',
            '# TYPE inv_usuarios_activos gauge',
            "inv_usuarios_activos {$usuarios}",
            '# HELP inv_tokens_revocados Filas en SYS_TOKEN_REVOCADO (pendientes de purga)',
            '# TYPE inv_tokens_revocados gauge',
            "inv_tokens_revocados {$revocados}",
            '# HELP inv_email_outbox Correos en la cola persistente por estado',
            '# TYPE inv_email_outbox gauge',
        ];
        foreach (['PENDIENTE', 'ENVIADO', 'FALLIDO'] as $estado) {
            $lineas[] = "inv_email_outbox{estado=\"{$estado}\"} ".(int) ($cola[$estado] ?? 0);
        }
        array_push($lineas,
            '# HELP inv_storage_available Disponibilidad del object storage',
            '# TYPE inv_storage_available gauge',
            'inv_storage_available '.($this->almacenes->actual()->disponible() ? 1 : 0),
            '# HELP inv_smtp_delivery_errors_total Errores de entrega SMTP',
            '# TYPE inv_smtp_delivery_errors_total counter',
            "inv_smtp_delivery_errors_total {$correo['failed_total']}",
            '# HELP inv_smtp_delivery_sent_total Correos entregados por SMTP',
            '# TYPE inv_smtp_delivery_sent_total counter',
            "inv_smtp_delivery_sent_total {$correo['sent_total']}",
        );

        return new Response(implode("\n", $lineas)."\n", 200, ['Content-Type' => 'text/plain; version=0.0.4; charset=utf-8']);
    }

    private function baseDisponible(): bool
    {
        $fallo = $this->bd->fallo();
        if (null !== $fallo) {
            $this->logger->warning('health.db_failed', ['error' => mb_substr($fallo, 0, 300)]);
        }

        return null === $fallo;
    }
}
