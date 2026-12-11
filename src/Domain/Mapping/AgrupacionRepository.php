<?php

declare(strict_types=1);

namespace App\Domain\Mapping;

final class AgrupacionRepository
{
    public function __construct(private readonly string $filePath)
    {
    }

    /**
     * @return array{
     *   global_config: array{
     *     target_category_id: ?int,
     *     course_match_strategy: string,
     *     auto_groups_if_multiple_comisiones: bool,
     *     organize_subcategories: string
     *   },
     *   comisiones_como_grupos: array<int, array<string, mixed>>,
     *   materias_inter_carrera: array<int, array<string, mixed>>
     * }
     */
    public function load(): array
    {
        $defaults = [
            'global_config' => [
                'target_category_id' => null,
                'course_match_strategy' => 'find_by_name_or_create',
                'auto_groups_if_multiple_comisiones' => true,
                'organize_subcategories' => 'none',
            ],
            'comisiones_como_grupos' => [],
            'materias_inter_carrera' => [],
        ];

        if (!is_file($this->filePath)) {
            return $defaults;
        }

        $raw = file_get_contents($this->filePath);
        if ($raw === false || trim($raw) === '') {
            return $defaults;
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("Archivo de agrupaciones JSON inválido: {$this->filePath}");
        }

        $rawGlobal = is_array($data['global_config'] ?? null) ? $data['global_config'] : [];
        $targetCat = $rawGlobal['target_category_id'] ?? null;

        $interRules = [];
        foreach (is_array($data['materias_inter_carrera'] ?? null) ? $data['materias_inter_carrera'] : [] as $idx => $rule) {
            if (!is_array($rule)) {
                continue;
            }
            $id = trim((string) ($rule['id'] ?? ''));
            if ($id === '') {
                $id = $this->slugify((string) ($rule['aula_shortname'] ?? ('regla-' . ($idx + 1))));
            }
            $rule['id'] = $id;
            $rule['destino_modo'] = in_array($rule['destino_modo'] ?? '', ['existing', 'create', 'find_or_create'], true)
                ? (string) $rule['destino_modo']
                : 'find_or_create';
            $rule['moodle_course_id'] = isset($rule['moodle_course_id']) && is_numeric($rule['moodle_course_id']) && (int) $rule['moodle_course_id'] > 0
                ? (int) $rule['moodle_course_id']
                : null;
            $rule['moodle_category_id'] = isset($rule['moodle_category_id']) && is_numeric($rule['moodle_category_id']) && (int) $rule['moodle_category_id'] > 0
                ? (int) $rule['moodle_category_id']
                : null;
            $rule['crear_grupos_por_comision'] = (bool) ($rule['crear_grupos_por_comision'] ?? true);
            $rule['grupos_comisiones'] = is_array($rule['grupos_comisiones'] ?? null) ? $rule['grupos_comisiones'] : [];
            $interRules[] = $rule;
        }

        $orgSub = (string) ($rawGlobal['organize_subcategories'] ?? 'none');
        if (!in_array($orgSub, ['none', 'departamento', 'departamento_carrera'], true)) {
            $orgSub = 'none';
        }

        return [
            'global_config' => [
                'target_category_id' => is_numeric($targetCat) && (int) $targetCat > 0 ? (int) $targetCat : null,
                'course_match_strategy' => in_array($rawGlobal['course_match_strategy'] ?? '', ['find_by_name_or_create', 'idnumber_only'], true)
                    ? (string) $rawGlobal['course_match_strategy']
                    : 'find_by_name_or_create',
                'auto_groups_if_multiple_comisiones' => (bool) ($rawGlobal['auto_groups_if_multiple_comisiones'] ?? true),
                'organize_subcategories' => $orgSub,
            ],
            'comisiones_como_grupos' => is_array($data['comisiones_como_grupos'] ?? null) ? $data['comisiones_como_grupos'] : [],
            'materias_inter_carrera' => $interRules,
        ];
    }

    /** @param array<string, mixed> $data */
    public function save(array $data): void
    {
        $dir = dirname($this->filePath);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }

        $json = json_encode($data, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new \RuntimeException('No se pudo serializar la configuración de agrupaciones a JSON.');
        }

        file_put_contents($this->filePath, $json . PHP_EOL, LOCK_EX);
    }

    /**
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool, organize_subcategories?:string} $globalConfig
     */
    public function saveGlobalConfig(array $globalConfig): void
    {
        $data = $this->load();
        $targetCat = $globalConfig['target_category_id'] ?? null;
        $strategy = (string) ($globalConfig['course_match_strategy'] ?? 'find_by_name_or_create');
        if (!in_array($strategy, ['find_by_name_or_create', 'idnumber_only'], true)) {
            $strategy = 'find_by_name_or_create';
        }
        $orgSub = (string) ($globalConfig['organize_subcategories'] ?? 'none');
        if (!in_array($orgSub, ['none', 'departamento', 'departamento_carrera'], true)) {
            $orgSub = 'none';
        }

        $data['global_config'] = [
            'target_category_id' => is_numeric($targetCat) && (int) $targetCat > 0 ? (int) $targetCat : null,
            'course_match_strategy' => $strategy,
            'auto_groups_if_multiple_comisiones' => (bool) ($globalConfig['auto_groups_if_multiple_comisiones'] ?? true),
            'organize_subcategories' => $orgSub,
        ];

        $this->save($data);
    }

    /**
     * Crea o actualiza una regla de unificación de materias inter-carrera.
     *
     * @param array{
     *   id?:string,
     *   aula_fullname:string,
     *   aula_shortname:string,
     *   aula_idnumber?:string,
     *   materias_codigos:string[],
     *   destino_modo:string,
     *   moodle_course_id?:?int,
     *   moodle_category_id?:?int,
     *   crear_grupos_por_comision?:bool
     * } $rule
     */
    public function upsertInterCarrera(array $rule): string
    {
        $codigos = array_values(array_unique(array_filter(
            array_map(static fn ($c): string => trim((string) $c), $rule['materias_codigos'] ?? []),
            static fn (string $c): bool => $c !== ''
        )));
        if (count($codigos) < 2) {
            throw new \InvalidArgumentException('Seleccioná al menos 2 materias (de distintas carreras) para unificar en un mismo curso.');
        }

        $destinoModo = in_array($rule['destino_modo'] ?? '', ['existing', 'create', 'find_or_create'], true)
            ? (string) $rule['destino_modo']
            : 'find_or_create';
        $courseId = isset($rule['moodle_course_id']) && is_numeric($rule['moodle_course_id']) && (int) $rule['moodle_course_id'] > 0
            ? (int) $rule['moodle_course_id']
            : null;
        $categoryId = isset($rule['moodle_category_id']) && is_numeric($rule['moodle_category_id']) && (int) $rule['moodle_category_id'] > 0
            ? (int) $rule['moodle_category_id']
            : null;

        if ($destinoModo === 'existing' && $courseId === null) {
            throw new \InvalidArgumentException('Si elegís "Curso existente en Moodle", debés seleccionar el curso destino.');
        }

        $fullname = trim((string) ($rule['aula_fullname'] ?? ''));
        $shortname = trim((string) ($rule['aula_shortname'] ?? ''));
        if ($destinoModo !== 'existing' && ($fullname === '' || $shortname === '')) {
            throw new \InvalidArgumentException('Indicá el nombre completo y el nombre corto del curso a crear/buscar.');
        }

        $id = trim((string) ($rule['id'] ?? ''));
        if ($id === '') {
            $id = $this->slugify($shortname !== '' ? $shortname : ($fullname !== '' ? $fullname : implode('-', $codigos)));
        }

        $idnumber = trim((string) ($rule['aula_idnumber'] ?? ''));
        if ($idnumber === '') {
            $idnumber = 'aula:' . strtoupper($this->slugify($shortname !== '' ? $shortname : $id));
        }

        $data = $this->load();
        $existingGrupos = [];
        foreach ($data['materias_inter_carrera'] as $ex) {
            if (($ex['id'] ?? '') === $id && is_array($ex['grupos_comisiones'] ?? null)) {
                $existingGrupos = $ex['grupos_comisiones'];
                break;
            }
        }

        $normalized = [
            'id' => $id,
            'aula_idnumber' => $idnumber,
            'aula_shortname' => $shortname !== '' ? $shortname : strtoupper($id),
            'aula_fullname' => $fullname !== '' ? $fullname : ('Curso Unificado ' . strtoupper($id)),
            'materias_codigos' => $codigos,
            'destino_modo' => $destinoModo,
            'moodle_course_id' => $courseId,
            'moodle_category_id' => $categoryId,
            'crear_grupos_por_comision' => (bool) ($rule['crear_grupos_por_comision'] ?? true),
            'grupos_comisiones' => $existingGrupos,
        ];

        $replaced = false;
        foreach ($data['materias_inter_carrera'] as &$existing) {
            if (($existing['id'] ?? '') === $id) {
                $existing = $normalized;
                $replaced = true;
                break;
            }
        }
        unset($existing);

        if (!$replaced) {
            $data['materias_inter_carrera'][] = $normalized;
        }

        $this->save($data);
        return $id;
    }

    public function deleteInterCarrera(string $id): void
    {
        $data = $this->load();
        $data['materias_inter_carrera'] = array_values(array_filter(
            $data['materias_inter_carrera'],
            static fn (array $r): bool => ($r['id'] ?? '') !== $id
        ));
        $this->save($data);
    }

    /**
     * Agrega un grupo unificado de comisiones (ej. C1-M1-L1) a una regla inter-carrera para un período lectivo.
     *
     * @param string[] $comisionIds
     */
    public function addGrupoComisiones(
        string $ruleId,
        string $cicloId,
        array $comisionIds,
        string $nombre,
        ?int $moodleGroupId = null
    ): string {
        $cleanIds = array_values(array_unique(array_filter(
            array_map(static fn ($v): string => trim((string) $v), $comisionIds),
            static fn (string $v): bool => $v !== ''
        )));
        if (count($cleanIds) < 2) {
            throw new \InvalidArgumentException('Seleccioná al menos 2 comisiones para unificarlas en un mismo grupo.');
        }

        $nombreClean = trim($nombre);
        if ($nombreClean === '') {
            throw new \InvalidArgumentException('El nombre del grupo unificado no puede estar vacío.');
        }

        $data = $this->load();
        $found = false;
        $groupId = 'grp-' . $this->slugify($nombreClean);

        foreach ($data['materias_inter_carrera'] as &$rule) {
            if (($rule['id'] ?? '') !== $ruleId) {
                continue;
            }
            $found = true;
            $rule['grupos_comisiones'] ??= [];
            $rule['grupos_comisiones'][$cicloId] ??= [];

            // Verificar que ninguna comisión ya esté en otro grupo unificado de este período
            foreach ($rule['grupos_comisiones'][$cicloId] as $existingGrp) {
                $overlap = array_intersect($cleanIds, $existingGrp['comision_ids'] ?? []);
                if ($overlap !== []) {
                    throw new \InvalidArgumentException(
                        'Alguna de las comisiones seleccionadas ya forma parte del grupo unificado "' . ($existingGrp['nombre'] ?? '') . '".'
                    );
                }
            }

            $rule['grupos_comisiones'][$cicloId][] = [
                'id' => $groupId,
                'nombre' => $nombreClean,
                'comision_ids' => $cleanIds,
                'moodle_group_id' => ($moodleGroupId !== null && $moodleGroupId > 0) ? $moodleGroupId : null,
            ];
            break;
        }
        unset($rule);

        if (!$found) {
            throw new \RuntimeException("No se encontró la unificación transversal '{$ruleId}'.");
        }

        $this->save($data);
        return $groupId;
    }

    public function deleteGrupoComisiones(string $ruleId, string $cicloId, string $groupRuleId): void
    {
        $data = $this->load();
        foreach ($data['materias_inter_carrera'] as &$rule) {
            if (($rule['id'] ?? '') !== $ruleId) {
                continue;
            }
            if (isset($rule['grupos_comisiones'][$cicloId]) && is_array($rule['grupos_comisiones'][$cicloId])) {
                $rule['grupos_comisiones'][$cicloId] = array_values(array_filter(
                    $rule['grupos_comisiones'][$cicloId],
                    static fn (array $g): bool => ($g['id'] ?? '') !== $groupRuleId
                ));
            }
            break;
        }
        unset($rule);
        $this->save($data);
    }

    private function slugify(string $value): string
    {
        $clean = strtolower((string) preg_replace('/[^a-zA-Z0-9]+/', '-', trim($value)));
        $clean = trim($clean, '-');
        return $clean !== '' ? $clean : ('regla-' . substr(md5($value . microtime()), 0, 6));
    }
}
