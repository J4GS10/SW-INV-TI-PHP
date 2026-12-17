<?php

declare(strict_types=1);

// Signs out with the given refresh token from another process (SessionKeyTest).
use App\Autenticacion\CierreDeSesion;
use App\Kernel;

require_once dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/bootstrap.php';

$kernel = new Kernel('test', false);
$kernel->boot();
$container = $kernel->getContainer()->get('test.service_container');
assert($container instanceof Psr\Container\ContainerInterface);
$signOut = $container->get(CierreDeSesion::class);
assert($signOut instanceof CierreDeSesion);
$signOut->actual([[(string) getenv('REFRESH_TOKEN'), 'refresh']], null, null);
echo 'ok';
