<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class AulaDestino
{
    /**
     * @param Comision[] $comisiones
     * @param Materia[] $materiasOrigen
     * @param array<int, array{id:string, nombre:string, comision_ids:string[], moodle_group_id:?int}> $gruposUnificados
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
        public readonly ?int $moodleCourseId = null,
        public readonly ?int $moodleCategoryId = null,
        public readonly string $destinoModo = 'find_or_create', // existing | create | find_or_create
        public readonly string $courseMatchStrategy = 'find_by_name_or_create', // find_by_name_or_create | idnumber_only
        public readonly ?string $ruleId = null,
        public readonly array $gruposUnificados = [],
    ) {
    }
}
