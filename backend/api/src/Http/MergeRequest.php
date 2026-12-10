<?php

declare(strict_types=1);

namespace App\Http;

use App\Catalogo\RecordMerge;
use App\Crud\Campo;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

/** The preview of a merge and its confirmation: the versions the preview showed and the fields taken from the absorbed record. */
final readonly class MergeRequest
{
    public function __construct(private RecordMerge $merge)
    {
    }

    public function preview(string $subject, int $from, int $into): JsonResponse
    {
        return new JsonResponse($this->merge->preview($subject, $from, $into));
    }

    public function merge(string $subject, int $from, int $into, Request $request): JsonResponse
    {
        $input = Peticion::json($request);
        [, $fromVersion] = $input->campo(Campo::entero('from_version', true, minimo: 1), true);
        [, $intoVersion] = $input->campo(Campo::entero('into_version', true, minimo: 1), true);
        $take = $input->textos('take', 10) ?? [];
        $input->validar();

        return new JsonResponse($this->merge->merge($subject, $from, $into, $take, (int) $fromVersion, (int) $intoVersion, ClienteHttp::origen($request)));
    }
}
