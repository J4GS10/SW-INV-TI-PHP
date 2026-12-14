<?php

declare(strict_types=1);

namespace App\Organizacion;

use App\Crud\Campo;
use App\Crud\Entidad;

/** Departamentos, cargos y personas. */
final class Entidades
{
    public static function departamento(): Entidad
    {
        return new Entidad('INV_DEPARTAMENTO', 'DEP_Departamento', [
            Campo::texto('DEP_Nombre', true, 3, 100),
            Campo::texto('DEP_Codigo_Costos', max: 50),
            Campo::texto('DEP_Descripcion', max: 255),
            Campo::logico('DEP_Activo', defecto: true),
        ], orden: 't."DEP_Departamento"');
    }

    public static function cargo(): Entidad
    {
        return new Entidad('INV_CARGO', 'CAR_Cargo', [
            Campo::texto('CAR_Nombre', true, 3, 100),
            Campo::logico('CAR_Es_Jefatura', defecto: false),
            Campo::texto('CAR_Descripcion', max: 255),
        ]);
    }

    public static function persona(): Entidad
    {
        return new Entidad('INV_PERSONA', 'PER_Persona', [
            Campo::nombrePersona('PER_Primer_Nombre', true, 2, 50),
            Campo::nombrePersona('PER_Segundo_Nombre', max: 50),
            Campo::nombrePersona('PER_Primer_Apellido', true, 2, 50),
            Campo::nombrePersona('PER_Segundo_Apellido', max: 50),
            new Campo('PER_Email_Corporativo', Campo::CORREO, true),
            // Teléfono atómico: país y número entran juntos (App\Dominio\Telefono); el E.164 lo calcula la base.
            Campo::texto('PER_Telefono_Pais', max: 4),
            Campo::texto('PER_Telefono_Numero', max: 20),
            Campo::salida('PER_Telefono_E164'),
            // Único dentro del país de su sede.
            Campo::identificador('PER_Employee_Code', max: 30),
            // El documento completo no sale por aquí: se escribe y se consulta aparte (Personas::nationalId).
            Campo::salida('PER_National_Id_Country'),
            Campo::salida('PER_National_Id_Hint'),
            Campo::entero('DEP_Departamento', true),
            Campo::entero('CAR_Cargo', true),
            new Campo('PER_Jefe', Campo::UUID),
            Campo::entero('SED_Sede'),
            // Dónde trabaja dentro de su sede (oficina, casa o ambas): la sede no cambia por trabajar en casa.
            new Campo('PER_Modalidad', opciones: WorkMode::values(), defecto: WorkMode::Office->value),
            Campo::logico('PER_Estado', defecto: true),
            // La persona en la que quedó unido un duplicado (App\Organizacion\PersonMerge).
            Campo::salida('PER_Merged_Into', Campo::UUID),
            Campo::salida('PER_AD_GUID'),
            Campo::salida('PER_AD_Sincronizado_En', Campo::FECHAHORA),
            Campo::salida('created_at', Campo::FECHAHORA, 'CREATED_AT'),
        ], claveUuid: true);
    }
}
