<?php

declare(strict_types=1);

namespace App\BackupReplica;

use App\BackupReplica\Domain\NetworkDestination;
use App\Dominio\ErrorDominio;
use App\Dominio\Ident;
use App\Integracion\DestinoPermitido;

/** Asks the replica service to try a destination and, if it can write and read there, to start using it. */
final readonly class RequestNetworkDestination
{
    public function __construct(private ReplicaStore $store)
    {
    }

    /** @return string the identifier of the request, to recognise its answer */
    public function execute(NetworkDestination $destination, int $now): string
    {
        if (true !== $this->store->report()?->alive($now)) {
            throw ErrorDominio::conflicto('REPLICA_SERVICE_UNAVAILABLE'); // nobody would try it and the screen would wait for ever
        }
        if (null !== DestinoPermitido::prohibido($destination->server())) {
            throw ErrorDominio::invalido('INTEGRATION_HOST_NOT_ALLOWED');
        }
        $id = Ident::aTexto(Ident::nuevo());
        $this->store->request($destination, $id);

        return $id;
    }
}
