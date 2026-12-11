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

    public function getRepository(): AgrupacionRepository
    {
        return $this->repository;
    }

    /**
     * Resuelve todas las aulas destino para un ciclo lectivo aplicando:
     * 1) Reglas de materias_inter_carrera (N materias de distintas carreras -> 1 aula nueva o existente)
     * 2) Reglas explícitas de comisiones_como_grupos (N comisiones de una materia -> 1 aula con grupos)
     * 3) Resto de materias: si tiene >1 comisión y auto_groups_if_multiple_comisiones=true -> 1 aula con grupos;
     *    si tiene 1 comisión -> 1 aula individual.
     *
     * @param Materia[] $materias
     * @param Comision[] $comisiones
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool}|null $globalOverride
     * @return AulaDestino[]
     */
    public function resolve(
        CicloLectivo $ciclo,
        array $materias,
        array $comisiones,
        ?array $globalOverride = null
    ): array {
        $rules = $this->repository->load();
        $global = array_merge($rules['global_config'], $globalOverride ?? []);
        $defaultCategoryId = isset($global['target_category_id']) && is_numeric($global['target_category_id']) && (int) $global['target_category_id'] > 0
            ? (int) $global['target_category_id']
            : null;
        $matchStrategy = (string) ($global['course_match_strategy'] ?? 'find_by_name_or_create');
        $autoGroups = (bool) ($global['auto_groups_if_multiple_comisiones'] ?? true);

        $materiasById = [];
        $materiasByCodigo = [];
        foreach ($materias as $m) {
            $materiasById[$m->id] = $m;
            $materiasByCodigo[$m->codigo] = $m;
        }

        $aulas = [];
        $comisionesConsumidas = [];
        $suffix = $ciclo->anio . '-' . strtoupper($ciclo->periodo);

        // 1. Materias de diferentes carreras agrupadas en una única aula (nueva o existente)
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

            $destinoModo = (string) ($rule['destino_modo'] ?? 'find_or_create');
            $moodleCourseId = isset($rule['moodle_course_id']) && is_numeric($rule['moodle_course_id'])
                ? (int) $rule['moodle_course_id']
                : null;
            $moodleCategoryId = isset($rule['moodle_category_id']) && is_numeric($rule['moodle_category_id'])
                ? (int) $rule['moodle_category_id']
                : $defaultCategoryId;

            $gruposCiclo = [];
            if (isset($rule['grupos_comisiones'][$ciclo->id]) && is_array($rule['grupos_comisiones'][$ciclo->id])) {
                foreach ($rule['grupos_comisiones'][$ciclo->id] as $g) {
                    if (!is_array($g) || empty($g['comision_ids']) || empty($g['nombre'])) {
                        continue;
                    }
                    $gruposCiclo[] = [
                        'id' => (string) ($g['id'] ?? ''),
                        'nombre' => (string) $g['nombre'],
                        'comision_ids' => array_values(array_map('strval', $g['comision_ids'])),
                        'moodle_group_id' => isset($g['moodle_group_id']) && is_numeric($g['moodle_group_id']) && (int) $g['moodle_group_id'] > 0
                            ? (int) $g['moodle_group_id']
                            : null,
                    ];
                }
            }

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
                moodleCourseId: $moodleCourseId,
                moodleCategoryId: $moodleCategoryId,
                destinoModo: $destinoModo,
                courseMatchStrategy: $matchStrategy,
                ruleId: (string) ($rule['id'] ?? ''),
                gruposUnificados: $gruposCiclo,
            );
        }

        // 2. Varias comisiones de una misma materia como grupos en 1 aula (reglas explícitas)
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
                moodleCourseId: null,
                moodleCategoryId: $defaultCategoryId,
                destinoModo: 'find_or_create',
                courseMatchStrategy: $matchStrategy,
            );
        }

        // 3. Resto de comisiones agrupadas por materia
        $restantesPorMateria = [];
        foreach ($comisiones as $com) {
            if (isset($comisionesConsumidas[$com->id])) {
                continue;
            }
            $restantesPorMateria[$com->materiaId][] = $com;
        }

        foreach ($restantesPorMateria as $materiaId => $coms) {
            $materia = $materiasById[$materiaId] ?? null;
            $materiaNombre = $materia?->nombre ?? ('Materia ' . $materiaId);
            $materiaCodigo = $materia?->codigo ?? (string) $materiaId;

            if ($autoGroups && count($coms) > 1) {
                $aulas[] = new AulaDestino(
                    idnumber: sprintf('aula:%s:%s', $materiaCodigo, $suffix),
                    shortname: sprintf('%s-%s', $materiaCodigo, $suffix),
                    fullname: sprintf('%s (%s)', $materiaNombre, $ciclo->nombre),
                    categoriaIdnumber: $ciclo->idnumber(),
                    categoriaNombre: $ciclo->nombre,
                    comisiones: $coms,
                    materiasOrigen: $materia !== null ? [$materia] : [],
                    usarGrupos: true,
                    tipoRegla: 'comisiones_como_grupos',
                    moodleCourseId: null,
                    moodleCategoryId: $defaultCategoryId,
                    destinoModo: 'find_or_create',
                    courseMatchStrategy: $matchStrategy,
                );
                continue;
            }

            foreach ($coms as $com) {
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
                    moodleCourseId: null,
                    moodleCategoryId: $defaultCategoryId,
                    destinoModo: 'find_or_create',
                    courseMatchStrategy: $matchStrategy,
                );
            }
        }

        return $aulas;
    }
}
