<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class AulaDestino
{
    /**
     * @param Comision[] $comisiones
     * @param Materia[] $materiasOrigen
     */
    public function __construct(
        public readonly string $idnumber,
        public readonly string $shortname,
        public readonly string $fullname,
        public readonly string $categoriaIdnumber,
        public readonly string $categoriaNombre,
        public readonly array $comisiones,
        public readonly array $materiasOrigen,
        public readonly bool $usarGrupos,
        public readonly string $tipoRegla, // individual | comisiones_como_grupos | materias_inter_carrera
    ) {
    }
}
