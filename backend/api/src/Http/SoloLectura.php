<?php

declare(strict_types=1);

namespace App\Http;

/**
 * La ruta usa POST solo para recibir un cuerpo (búsqueda, PDF, vista previa, prueba de conexión) y no cambia
 * datos: no se anuncia a los demás navegadores (App\EventListener\PublishChangesListener). Sin esta marca, cada
 * búsqueda de una persona recargaría las pantallas de todos los demás.
 */
#[\Attribute(\Attribute::TARGET_METHOD)]
final readonly class SoloLectura
{
}
