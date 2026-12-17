<?php

declare(strict_types=1);

namespace App\Tests\Integracion;

use App\Tests\Soporte\DatosPrueba as D;
use App\Tests\Soporte\PruebaApi;

/** The cost centre code is accounting data: who does not see costs does not receive it on any department route. */
final class CostCentreVisibilityTest extends PruebaApi
{
    public function testTheCostCentreOfADepartmentOnlyReachesWhoSeesCosts(): void
    {
        $code = 'CC'.D::sufijo();
        $id = (int) $this->ok(201, 'POST', '/api/v1/org/departamentos', ['DEP_Nombre' => 'Departamento '.D::sufijo(), 'DEP_Codigo_Costos' => $code],
            $this->tokenDe(D::crearUsuario(['rol' => 'ADMIN_TI', 'global' => true])))['DEP_Departamento'];
        $seen = [];
        foreach (['ADMIN_TI', 'TECNICO', 'ESCANER', 'CONSULTA'] as $role) {
            $token = $this->tokenDe(D::crearUsuario(['rol' => $role, 'global' => true]));
            $seen[$role] = false;
            foreach (['', '/resumen', "/{$id}", "/{$id}/detalle"] as $path) {
                $answer = $this->pedir('GET', '/api/v1/org/departamentos'.$path, token: $token);
                $seen[$role] = $seen[$role] || str_contains((string) json_encode($answer), $code);
            }
        }
        self::assertSame(['ADMIN_TI' => true, 'TECNICO' => false, 'ESCANER' => false, 'CONSULTA' => false], $seen);
    }
}
