<?php

declare(strict_types=1);

namespace App\Domain\Mapping;

use App\Domain\Models\AulaDestino;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;

final class MappingResolver
{
    public function __construct(private readonly AgrupacionRepository $repository)
    {
    }

    /**
     * Resuelve todas las aulas destino para un ciclo lectivo aplicando:
     * 1) Reglas de materias_inter_carrera (N materias de distintas carreras -> 1 aula)
     * 2) Reglas de comisiones_como_grupos (N comisiones de una materia -> 1 aula con grupos)
     * 3) Resto de comisiones no cubiertas -> 1 aula individual por comisión
     *
     * @param Materia[] $materias
     * @param Comision[] $comisiones
     * @return AulaDestino[]
     */
    public function resolve(CicloLectivo $ciclo, array $materias, array $comisiones): array
    {
        $rules = $this->repository->load();

        $materiasById = [];
        $materiasByCodigo = [];
        foreach ($materias as $m) {
            $materiasById[$m->id] = $m;
            $materiasByCodigo[$m->codigo] = $m;
        }

        $aulas = [];
        $comisionesConsumidas = [];

        // 1. Materias de diferentes carreras agrupadas en una única aula
        foreach ($rules['materias_inter_carrera'] as $rule) {
            $codigos = $rule['materias_codigos'] ?? [];
            $materiasGrupo = [];
            $materiaIds = [];
            foreach ($codigos as $codigo) {
                if (isset($materiasByCodigo[$codigo])) {
                    $materiasGrupo[] = $materiasByCodigo[$codigo];
                    $materiaIds[$materiasByCodigo[$codigo]->id] = true;
                }
            }

            $comisionesGrupo = [];
            foreach ($comisiones as $com) {
                if (isset($materiaIds[$com->materiaId]) && !isset($comisionesConsumidas[$com->id])) {
                    $comisionesGrupo[] = $com;
                    $comisionesConsumidas[$com->id] = true;
                }
            }

            if ($comisionesGrupo === []) {
                continue;
            }

            $suffix = $ciclo->anio . '-' . strtoupper($ciclo->periodo);
            $aulas[] = new AulaDestino(
                idnumber: $rule['aula_idnumber'] . ':' . $suffix,
                shortname: $rule['aula_shortname'] . '-' . $suffix,
                fullname: $rule['aula_fullname'] . ' (' . $ciclo->nombre . ')',
                categoriaIdnumber: $ciclo->idnumber(),
                categoriaNombre: $ciclo->nombre,
                comisiones: $comisionesGrupo,
                materiasOrigen: $materiasGrupo,
                usarGrupos: (bool) ($rule['crear_grupos_por_comision'] ?? true),
                tipoRegla: 'materias_inter_carrera',
            );
        }

        // 2. Varias comisiones de una misma materia como grupos en 1 aula
        foreach ($rules['comisiones_como_grupos'] as $rule) {
            $materiaCodigo = $rule['materia_codigo'] ?? '';
            if (!isset($materiasByCodigo[$materiaCodigo])) {
                continue;
            }
            $materia = $materiasByCodigo[$materiaCodigo];
            $filtroComisiones = $rule['comision_codigos'] ?? null;

            $comisionesGrupo = [];
            foreach ($comisiones as $com) {
                if ($com->materiaId !== $materia->id || isset($comisionesConsumidas[$com->id])) {
                    continue;
                }
                if (is_array($filtroComisiones) && $filtroComisiones !== [] && !in_array($com->codigo, $filtroComisiones, true)) {
                    continue;
                }
                $comisionesGrupo[] = $com;
                $comisionesConsumidas[$com->id] = true;
            }

            if ($comisionesGrupo === []) {
                continue;
            }

            $suffix = $ciclo->anio . '-' . strtoupper($ciclo->periodo);
            $aulas[] = new AulaDestino(
                idnumber: $rule['aula_idnumber'] . ':' . $suffix,
                shortname: $rule['aula_shortname'] . '-' . $suffix,
                fullname: $rule['aula_fullname'] . ' (' . $ciclo->nombre . ')',
                categoriaIdnumber: $ciclo->idnumber(),
                categoriaNombre: $ciclo->nombre,
                comisiones: $comisionesGrupo,
                materiasOrigen: [$materia],
                usarGrupos: true,
                tipoRegla: 'comisiones_como_grupos',
            );
        }

        // 3. Comisiones restantes -> 1 aula individual por comisión
        foreach ($comisiones as $com) {
            if (isset($comisionesConsumidas[$com->id])) {
                continue;
            }
            $materia = $materiasById[$com->materiaId] ?? null;
            $materiaNombre = $materia?->nombre ?? ('Materia ' . $com->materiaId);
            $materiaCodigo = $materia?->codigo ?? $com->materiaId;
            $suffix = $ciclo->anio . '-' . strtoupper($ciclo->periodo);

            $aulas[] = new AulaDestino(
                idnumber: sprintf('aula:%s:%s:%s', $materiaCodigo, $com->codigo, $suffix),
                shortname: sprintf('%s-%s-%s', $materiaCodigo, $com->codigo, $suffix),
                fullname: sprintf('%s - %s (%s)', $materiaNombre, $com->nombre, $ciclo->nombre),
                categoriaIdnumber: $ciclo->idnumber(),
                categoriaNombre: $ciclo->nombre,
                comisiones: [$com],
                materiasOrigen: $materia !== null ? [$materia] : [],
                usarGrupos: false,
                tipoRegla: 'individual',
            );
        }

        return $aulas;
    }
}
