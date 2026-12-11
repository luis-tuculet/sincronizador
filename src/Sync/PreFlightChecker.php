<?php

declare(strict_types=1);

namespace App\Sync;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Domain\Models\AulaDestino;

/**
 * Semáforo Pre-vuelo (Pre-flight Check) para la Migración Global:
 * - ROJO (blockers): colisiones de shortname en el mismo lote o cursos existentes inexistentes -> bloquea migración.
 * - AMARILLO (warnings): materias de distintas carreras con igual nombre sin unificar o cursos encontrados
 *   en otra categoría -> requiere confirmación explícita de revisión por el operador antes de migrar.
 * - VERDE: sin conflictos ni advertencias -> habilita "Migrar todo ahora" en 1 clic.
 */
final class PreFlightChecker
{
    public function __construct(private readonly MoodleAdapterInterface $moodle)
    {
    }

    /**
     * @param AulaDestino[] $aulas
     * @return array{
     *   status: string,
     *   blockers: array<int, array{id:string, tipo:string, mensaje:string}>,
     *   warnings: array<int, array{id:string, tipo:string, mensaje:string, materias_codigos?:string[], nombre_sugerido?:string}>
     * }
     */
    public function check(array $aulas): array
    {
        $blockers = [];
        $warnings = [];

        if ($aulas === []) {
            $blockers[] = [
                'id' => 'empty-selection',
                'tipo' => 'lote_vacio',
                'mensaje' => 'No hay ninguna materia o aula seleccionada para migrar. Volvé al Paso 2 y seleccioná al menos una.',
            ];
            return ['status' => 'red', 'blockers' => $blockers, 'warnings' => $warnings];
        }

        // 1. Verificar colisiones de shortname dentro del mismo lote y validez de cursos existentes
        $shortnamesSeen = [];
        foreach ($aulas as $aula) {
            if ($aula->destinoModo === 'existing' && $aula->moodleCourseId !== null) {
                $existing = $this->moodle->findCourseById($aula->moodleCourseId);
                if ($existing === null) {
                    $blockers[] = [
                        'id' => 'missing-course-' . $aula->moodleCourseId,
                        'tipo' => 'curso_inexistente',
                        'mensaje' => "El aula '{$aula->fullname}' apunta al curso existente #{$aula->moodleCourseId}, pero ese curso ya no existe en Moodle.",
                    ];
                }
                continue;
            }

            $shortKey = mb_strtolower(trim($aula->shortname));
            if ($shortKey !== '' && isset($shortnamesSeen[$shortKey])) {
                $blockers[] = [
                    'id' => 'dup-short-' . md5($shortKey),
                    'tipo' => 'shortname_duplicado',
                    'mensaje' => "Colisión de nombre corto '{$aula->shortname}' entre '{$shortnamesSeen[$shortKey]}' y '{$aula->fullname}'.",
                ];
            }
            $shortnamesSeen[$shortKey] = $aula->fullname;

            // Verificar si existe un curso con el mismo nombre en otra categoría distinta
            if ($aula->destinoModo !== 'create' && $aula->courseMatchStrategy === 'find_by_name_or_create') {
                $byIdnum = $this->moodle->findCourseByIdnumber($aula->idnumber);
                if ($byIdnum === null) {
                    $byName = $this->moodle->findCourseByName($aula->fullname, null)
                        ?? $this->moodle->findCourseByName($aula->shortname, null);
                    if ($byName !== null && $aula->moodleCategoryId !== null && (int) $byName['categoryid'] !== $aula->moodleCategoryId) {
                        $warnings[] = [
                            'id' => 'cross-cat-' . $byName['id'],
                            'tipo' => 'curso_otra_categoria',
                            'mensaje' => "El aula '{$aula->fullname}' coincidió por nombre con el curso existente #{$byName['id']} ('{$byName['fullname']}') que está en otra categoría (#{$byName['categoryid']}). Se reutilizará ese curso en lugar de crear uno nuevo.",
                        ];
                    }
                }
            }
        }

        // 2. Detectar posibles materias transversales SIN unificar (mismo nombre base en distintas carreras)
        $porNombreBase = [];
        foreach ($aulas as $aula) {
            if ($aula->tipoRegla === 'materias_inter_carrera') {
                continue;
            }
            foreach ($aula->materiasOrigen as $mat) {
                $base = $this->normalizeMateriaBaseName($mat->nombre);
                if ($base === '') {
                    continue;
                }
                $porNombreBase[$base][$mat->codigo] = $mat;
            }
        }

        foreach ($porNombreBase as $base => $matsByCode) {
            if (count($matsByCode) < 2) {
                continue;
            }
            $carreras = [];
            $labels = [];
            $codigos = [];
            $primerNombre = '';
            foreach ($matsByCode as $m) {
                $carreras[$m->carreraCodigo] = $m->carreraNombre;
                $labels[] = "{$m->nombre} ({$m->carreraNombre} · {$m->codigo})";
                $codigos[] = $m->codigo;
                if ($primerNombre === '') {
                    $primerNombre = $m->nombre;
                }
            }
            if (count($carreras) >= 2) {
                $warnings[] = [
                    'id' => 'possible-transversal-' . md5($base),
                    'tipo' => 'posible_transversal',
                    'mensaje' => 'Posible materia transversal sin unificar: ' . implode(' + ', $labels) . '. Si comparten aula en Moodle, unificalas antes de migrar para no crear cursos duplicados.',
                    'materias_codigos' => $codigos,
                    'nombre_sugerido' => $primerNombre . ' - Aula Común',
                ];
            }
        }

        $status = $blockers !== [] ? 'red' : ($warnings !== [] ? 'yellow' : 'green');
        return [
            'status' => $status,
            'blockers' => $blockers,
            'warnings' => $warnings,
        ];
    }

    private function normalizeMateriaBaseName(string $name): string
    {
        $s = mb_strtolower(trim($name));
        $s = strtr($s, ['á' => 'a', 'é' => 'e', 'í' => 'i', 'ó' => 'o', 'ú' => 'u', 'ü' => 'u', 'ñ' => 'n']);
        $s = (string) preg_replace('/\b(i|ii|iii|iv|1|2|3|4)\b/u', '', $s);
        $s = (string) preg_replace('/[^a-z0-9]+/', ' ', $s);
        return trim($s);
    }
}
