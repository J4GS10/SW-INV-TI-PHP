<?php

declare(strict_types=1);

// A worker that only claims, as fast as it can, until the queue is empty (TareasTest): prints the ids it was given.
use App\Correo\Infrastructure\ColaCorreos;
use App\Tests\Soporte\DatosPrueba;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/bootstrap.php';

$queue = new ColaCorreos(DatosPrueba::conexion());
$claimed = [];
// The empty turns cover the batches that another worker holds at that instant.
for ($empty = 0; $empty < 5;) {
    $ids = $queue->reclamar(5, 600);
    $empty = [] === $ids ? $empty + 1 : 0;
    array_push($claimed, ...$ids);
}
echo json_encode($claimed, \JSON_THROW_ON_ERROR);
