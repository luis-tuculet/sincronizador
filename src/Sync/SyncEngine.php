<?php

declare(strict_types=1);

namespace App\Sync;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Config\Config;
use App\Domain\Mapping\MappingResolver;
use App\Domain\Models\AulaDestino;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

final class SyncEngine
{
    /** @var array<string, bool> */
    private array $plannedUsers = [];

    /** @var array<string, bool> */
    private array $plannedCategories = [];

    public function __construct(
        private readonly Config $config,
        private readonly GuaraniAdapterInterface $guarani,
        private readonly MoodleAdapterInterface $moodle,
        private readonly MappingResolver $resolver,
    ) {
    }

    /**
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool}|null $globalOverride
     * @return AulaDestino[]
     */
    public function previewAulas(string $cicloId, ?array $globalOverride = null): array
    {
        $ciclo = $this->findCicloOrFail($cicloId);
        $materias = $this->guarani->getMaterias($ciclo->id);
        $comisiones = $this->guarani->getComisiones($ciclo->id);
        return $this->resolver->resolve($ciclo, $materias, $comisiones, $globalOverride);
    }

    /**
     * Requisito 5: Acción MASIVA / Migración Global preconfigurada de todo un ciclo lectivo
     * (o del subconjunto de aulas seleccionadas en el asistente de Migración Global).
     *
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool, organize_subcategories?:string}|null $globalOverride
     * @param string[]|null $onlyAulaIdnumbers
     */
    public function syncCiclo(
        string $cicloId,
        bool $dryRun = true,
        ?array $globalOverride = null,
        ?array $onlyAulaIdnumbers = null
    ): SyncReport {
        $this->resetRunCache();
        $aulas = $this->selectAulas($cicloId, $globalOverride, $onlyAulaIdnumbers);
        $organizeMode = (string) ($globalOverride['organize_subcategories'] ?? $this->resolver->getRepository()->load()['global_config']['organize_subcategories'] ?? 'none');
        $report = $this->newReport("Migración global ciclo: {$cicloId} (" . count($aulas) . " aulas)", $dryRun);

        foreach ($aulas as $aula) {
            $this->processAula($aula, $dryRun, $report, null, $organizeMode);
        }

        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Ejecuta el Semáforo Pre-vuelo (Rojo/Amarillo/Verde) + vista previa numérica del lote seleccionado.
     *
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool, organize_subcategories?:string}|null $globalOverride
     * @param string[]|null $onlyAulaIdnumbers
     * @return array{
     *   aulas: AulaDestino[],
     *   preflight: array{status:string, blockers:array<int, array<string, mixed>>, warnings:array<int, array<string, mixed>>},
     *   dry_run: SyncReport
     * }
     */
    public function analyzePreFlight(
        string $cicloId,
        ?array $globalOverride = null,
        ?array $onlyAulaIdnumbers = null
    ): array {
        $aulas = $this->selectAulas($cicloId, $globalOverride, $onlyAulaIdnumbers);
        $checker = new PreFlightChecker($this->moodle);
        $preflight = $checker->check($aulas);

        $this->resetRunCache();
        $organizeMode = (string) ($globalOverride['organize_subcategories'] ?? $this->resolver->getRepository()->load()['global_config']['organize_subcategories'] ?? 'none');
        $dryRunReport = $this->newReport("Pre-vuelo Global: {$cicloId}", true);
        foreach ($aulas as $aula) {
            if ($aula->destinoModo === 'existing' && $aula->moodleCourseId !== null && $this->moodle->findCourseById($aula->moodleCourseId) === null) {
                continue;
            }
            $this->processAula($aula, true, $dryRunReport, null, $organizeMode);
        }

        return [
            'aulas' => $aulas,
            'preflight' => $preflight,
            'dry_run' => $dryRunReport,
        ];
    }

    /**
     * @param array{target_category_id?:?int, course_match_strategy?:string, auto_groups_if_multiple_comisiones?:bool, organize_subcategories?:string}|null $globalOverride
     * @param string[]|null $onlyAulaIdnumbers
     * @return AulaDestino[]
     */
    private function selectAulas(string $cicloId, ?array $globalOverride, ?array $onlyAulaIdnumbers): array
    {
        $aulas = $this->previewAulas($cicloId, $globalOverride);
        if ($onlyAulaIdnumbers === null) {
            return $aulas;
        }
        $allowed = array_flip($onlyAulaIdnumbers);
        return array_values(array_filter(
            $aulas,
            static fn (AulaDestino $a): bool => isset($allowed[$a->idnumber])
        ));
    }

    /**
     * Requisitos 1 y 2: Migrar 1 materia de Guaraní a un curso Moodle (existente o nuevo),
     * convirtiendo sus comisiones en grupos dentro del curso.
     *
     * @param array{
     *   mode:string,
     *   moodle_course_id?:?int,
     *   moodle_category_id?:?int,
     *   fullname?:string,
     *   shortname?:string,
     *   comisiones_como_grupos?:bool,
     *   comision_ids?:string[],
     *   course_match_strategy?:string
     * } $destinoConfig
     */
    public function syncMateria(string $cicloId, string $materiaCodigo, array $destinoConfig, bool $dryRun = true): SyncReport
    {
        $this->resetRunCache();
        $ciclo = $this->findCicloOrFail($cicloId);
        $materia = $this->findMateriaByCodigoOrFail($ciclo->id, $materiaCodigo);
        $comisiones = $this->guarani->getComisiones($ciclo->id, $materia->id);

        $filtroIds = array_values(array_filter(
            array_map('strval', $destinoConfig['comision_ids'] ?? []),
            static fn (string $v): bool => $v !== ''
        ));
        if ($filtroIds !== []) {
            $comisiones = array_values(array_filter(
                $comisiones,
                static fn (Comision $c): bool => in_array($c->id, $filtroIds, true)
            ));
        }

        if ($comisiones === []) {
            throw new \RuntimeException("La materia '{$materia->nombre}' ({$materia->codigo}) no tiene comisiones seleccionadas en el ciclo '{$ciclo->id}'.");
        }

        $mode = in_array($destinoConfig['mode'] ?? '', ['existing', 'create', 'find_or_create'], true)
            ? (string) $destinoConfig['mode']
            : 'create';
        $courseId = isset($destinoConfig['moodle_course_id']) && is_numeric($destinoConfig['moodle_course_id']) && (int) $destinoConfig['moodle_course_id'] > 0
            ? (int) $destinoConfig['moodle_course_id']
            : null;
        $categoryId = isset($destinoConfig['moodle_category_id']) && is_numeric($destinoConfig['moodle_category_id']) && (int) $destinoConfig['moodle_category_id'] > 0
            ? (int) $destinoConfig['moodle_category_id']
            : null;
        $suffix = $ciclo->anio . '-' . strtoupper($ciclo->periodo);

        if ($mode === 'existing') {
            if ($courseId === null) {
                throw new \InvalidArgumentException('Seleccioná un curso existente de Moodle como destino.');
            }
            $existingCourse = $this->moodle->findCourseById($courseId);
            if ($existingCourse === null) {
                throw new \RuntimeException("El curso de Moodle ID #{$courseId} no existe.");
            }
            $fullname = $existingCourse['fullname'];
            $shortname = $existingCourse['shortname'];
            $idnumber = $existingCourse['idnumber'] !== '' ? $existingCourse['idnumber'] : "course:{$courseId}";
        } else {
            $fullname = trim((string) ($destinoConfig['fullname'] ?? ''));
            if ($fullname === '') {
                $fullname = "{$materia->nombre} ({$ciclo->nombre})";
            }
            $shortname = trim((string) ($destinoConfig['shortname'] ?? ''));
            if ($shortname === '') {
                $shortname = "{$materia->codigo}-{$suffix}";
            }
            $idnumber = "aula:{$materia->codigo}:{$suffix}";
        }

        $usarGrupos = array_key_exists('comisiones_como_grupos', $destinoConfig)
            ? (bool) $destinoConfig['comisiones_como_grupos']
            : count($comisiones) > 1;
        $matchStrategy = (string) ($destinoConfig['course_match_strategy'] ?? 'find_by_name_or_create');

        $aula = new AulaDestino(
            idnumber: $idnumber,
            shortname: $shortname,
            fullname: $fullname,
            categoriaIdnumber: $ciclo->idnumber(),
            categoriaNombre: $ciclo->nombre,
            comisiones: $comisiones,
            materiasOrigen: [$materia],
            usarGrupos: $usarGrupos,
            tipoRegla: $usarGrupos ? 'comisiones_como_grupos' : 'individual',
            moodleCourseId: $courseId,
            moodleCategoryId: $categoryId,
            destinoModo: $mode,
            courseMatchStrategy: $matchStrategy,
        );

        $report = $this->newReport("Materia individual: {$materia->codigo} → {$fullname}", $dryRun);
        $this->processAula($aula, $dryRun, $report);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Requisito 4: Ejecutar una regla de unificación de materias inter-carrera por su ID.
     */
    public function syncInterCarreraRule(string $cicloId, string $ruleId, bool $dryRun = true): SyncReport
    {
        $this->resetRunCache();
        $aulas = $this->previewAulas($cicloId);
        $target = null;
        foreach ($aulas as $aula) {
            if ($aula->ruleId === $ruleId) {
                $target = $aula;
                break;
            }
        }
        if ($target === null) {
            throw new \RuntimeException("No se encontró la asociación inter-carrera '{$ruleId}' con comisiones activas en '{$cicloId}'.");
        }

        $report = $this->newReport("Unificación inter-carrera: {$target->fullname}", $dryRun);
        $this->processAula($target, $dryRun, $report);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Acción INDIVIDUAL por aula (incluyendo aulas agrupadas inter-carrera o multi-comisión).
     */
    public function syncAula(string $cicloId, string $aulaIdnumber, bool $dryRun = true): SyncReport
    {
        $this->resetRunCache();
        $aulas = $this->previewAulas($cicloId);
        $target = null;
        foreach ($aulas as $aula) {
            if ($aula->idnumber === $aulaIdnumber) {
                $target = $aula;
                break;
            }
        }
        if ($target === null) {
            throw new \RuntimeException("No se encontró el aula '{$aulaIdnumber}' en el ciclo '{$cicloId}'.");
        }

        $report = $this->newReport("Aula individual: {$aulaIdnumber}", $dryRun);
        $this->processAula($target, $dryRun, $report);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Acción INDIVIDUAL por comisión puntual (sincroniza su aula contenedora filtrando esa comisión).
     */
    public function syncComision(string $cicloId, string $comisionId, bool $dryRun = true): SyncReport
    {
        $this->resetRunCache();
        $aulas = $this->previewAulas($cicloId);
        $targetAula = null;
        foreach ($aulas as $aula) {
            foreach ($aula->comisiones as $com) {
                if ($com->id === $comisionId) {
                    $targetAula = $aula;
                    break 2;
                }
            }
        }
        if ($targetAula === null) {
            throw new \RuntimeException("No se encontró la comisión '{$comisionId}' en el ciclo '{$cicloId}'.");
        }

        $report = $this->newReport("Comisión individual: {$comisionId}", $dryRun);
        $this->processAula($targetAula, $dryRun, $report, $comisionId);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Acción INDIVIDUAL global por usuario (DNI en username): crea o actualiza sus datos en Moodle.
     */
    public function syncUsuario(string $dni, bool $dryRun = true): SyncReport
    {
        $this->resetRunCache();
        $usuario = $this->guarani->getUsuarioPorDni($dni);
        if ($usuario === null) {
            throw new \RuntimeException("No se encontró ningún usuario en SIU-Guaraní con DNI '{$dni}'.");
        }

        $report = $this->newReport("Usuario individual: DNI {$usuario->username()}", $dryRun);
        $this->ensureUser($usuario, $dryRun, $report, true);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Requisito 3: Acción INDIVIDUAL sobre un estudiante o docente en un curso específico de Moodle.
     *
     * @param string $operacion sync_from_guarani | enrol_or_update | suspend | reactivate
     */
    public function syncUsuarioEnCurso(
        string $dni,
        int $courseId,
        string $operacion = 'sync_from_guarani',
        ?string $rol = null,
        ?int $groupId = null,
        bool $dryRun = true
    ): SyncReport {
        $this->resetRunCache();
        $cleanDni = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', trim($dni)));
        if ($cleanDni === '') {
            throw new \InvalidArgumentException('Ingresá un DNI válido para el estudiante o docente.');
        }

        $course = $this->moodle->findCourseById($courseId);
        if ($course === null) {
            throw new \RuntimeException("No se encontró el curso de Moodle ID #{$courseId}.");
        }

        $guaraniUser = $this->guarani->getUsuarioPorDni($cleanDni);
        $moodleUser = $this->moodle->findUserByUsername($cleanDni);
        $enrolled = $this->moodle->getEnrolledUsers($courseId);
        $existingEnrol = $enrolled[$cleanDni] ?? null;

        $report = $this->newReport("Acción individual DNI {$cleanDni} en '{$course['shortname']}' ({$operacion})", $dryRun);

        // Suspender matrícula explícita (conserva calificaciones)
        if ($operacion === 'suspend') {
            if ($existingEnrol === null) {
                $report->add(new SyncAction(
                    tipo: 'noop',
                    entidad: 'enrolment',
                    clave: "{$course['shortname']}:{$cleanDni}",
                    detalle: "DNI {$cleanDni} no está matriculado en '{$course['fullname']}'",
                    aplicado: false,
                ));
            } elseif ($existingEnrol['suspended']) {
                $report->add(new SyncAction(
                    tipo: 'noop',
                    entidad: 'enrolment',
                    clave: "{$course['shortname']}:{$cleanDni}",
                    detalle: "La matrícula de DNI {$cleanDni} en '{$course['fullname']}' ya se encuentra suspendida",
                    aplicado: false,
                ));
            } else {
                $roleId = $existingEnrol['roleids'][0] ?? $this->config->roleIdFor($rol ?? 'student');
                if (!$dryRun) {
                    $this->moodle->enrolUser($courseId, $existingEnrol['id'], $roleId, true);
                }
                $report->add(new SyncAction(
                    tipo: 'suspend_enrolment',
                    entidad: 'enrolment',
                    clave: "{$course['shortname']}:{$cleanDni}",
                    detalle: "Suspender matrícula de DNI {$cleanDni} en '{$course['fullname']}' (conserva historial/notas)",
                    aplicado: !$dryRun,
                ));
            }
            $report->appendToAuditLog($this->config->auditLogFile);
            return $report;
        }

        // Reactivar matrícula explícita
        if ($operacion === 'reactivate') {
            if ($existingEnrol === null) {
                throw new \RuntimeException("DNI {$cleanDni} no tiene matrícula previa en '{$course['fullname']}'. Usá 'Matricular / Actualizar rol'.");
            }
            $roleId = $rol !== null && $rol !== ''
                ? $this->config->roleIdFor($rol)
                : ($existingEnrol['roleids'][0] ?? $this->config->roleIdFor('student'));
            if (!$dryRun) {
                $this->moodle->enrolUser($courseId, $existingEnrol['id'], $roleId, false);
            }
            $report->add(new SyncAction(
                tipo: 'enrol_user',
                entidad: 'enrolment',
                clave: "{$course['shortname']}:{$cleanDni}",
                detalle: "Reactivar matrícula de DNI {$cleanDni} en '{$course['fullname']}' (roleid={$roleId})",
                aplicado: !$dryRun,
            ));
            $this->assignUserToGroupIfRequested($courseId, $groupId, $existingEnrol['id'], $cleanDni, $dryRun, $report);
            $report->appendToAuditLog($this->config->auditLogFile);
            return $report;
        }

        // sync_from_guarani: respeta estado activo/baja de Guaraní
        if ($operacion === 'sync_from_guarani') {
            if ($guaraniUser === null) {
                throw new \RuntimeException("No se encontró el DNI '{$cleanDni}' en SIU-Guaraní.");
            }
            $effectiveRol = ($rol !== null && $rol !== '') ? $rol : $guaraniUser->rol;
            $roleId = $this->config->roleIdFor($effectiveRol);

            if (!$guaraniUser->activo) {
                if ($existingEnrol !== null && !$existingEnrol['suspended']) {
                    if (!$dryRun) {
                        $this->moodle->enrolUser($courseId, $existingEnrol['id'], $roleId, true);
                    }
                    $report->add(new SyncAction(
                        tipo: 'suspend_enrolment',
                        entidad: 'enrolment',
                        clave: "{$course['shortname']}:{$cleanDni}",
                        detalle: "Baja en Guaraní: suspender matrícula de {$guaraniUser->apellido}, {$guaraniUser->nombre} (DNI {$cleanDni}) en '{$course['fullname']}'",
                        aplicado: !$dryRun,
                    ));
                } else {
                    $report->add(new SyncAction(
                        tipo: 'noop',
                        entidad: 'enrolment',
                        clave: "{$course['shortname']}:{$cleanDni}",
                        detalle: "DNI {$cleanDni} figura dado de baja en Guaraní y no tiene matrícula activa en '{$course['fullname']}'",
                        aplicado: false,
                    ));
                }
                $report->appendToAuditLog($this->config->auditLogFile);
                return $report;
            }

            $moodleUserId = $this->ensureUser($guaraniUser, $dryRun, $report, true);
            $needsEnrol = $existingEnrol === null || $existingEnrol['suspended'] || !in_array($roleId, $existingEnrol['roleids'], true);
            if ($needsEnrol) {
                if (!$dryRun && $moodleUserId !== null) {
                    $this->moodle->enrolUser($courseId, $moodleUserId, $roleId, false);
                }
                $report->add(new SyncAction(
                    tipo: 'enrol_user',
                    entidad: 'enrolment',
                    clave: "{$course['shortname']}:{$cleanDni}",
                    detalle: "Matricular/actualizar {$guaraniUser->apellido}, {$guaraniUser->nombre} (DNI {$cleanDni}, rol {$effectiveRol}) en '{$course['fullname']}'",
                    aplicado: !$dryRun,
                ));
            }
            $this->assignUserToGroupIfRequested($courseId, $groupId, $moodleUserId, $cleanDni, $dryRun, $report);
            $report->appendToAuditLog($this->config->auditLogFile);
            return $report;
        }

        // enrol_or_update: fuerza matrícula o cambio de rol (estudiante/docente) en el curso
        $moodleUserId = null;
        if ($guaraniUser !== null) {
            $moodleUserId = $this->ensureUser($guaraniUser, $dryRun, $report, true);
            $effectiveRol = ($rol !== null && $rol !== '') ? $rol : $guaraniUser->rol;
            $label = "{$guaraniUser->apellido}, {$guaraniUser->nombre} (DNI {$cleanDni})";
        } elseif ($moodleUser !== null) {
            $moodleUserId = (int) $moodleUser['id'];
            $effectiveRol = ($rol !== null && $rol !== '') ? $rol : 'student';
            $label = "{$moodleUser['lastname']}, {$moodleUser['firstname']} (DNI {$cleanDni})";
        } else {
            throw new \RuntimeException("El DNI '{$cleanDni}' no existe ni en SIU-Guaraní ni en Moodle.");
        }

        $roleId = $this->config->roleIdFor($effectiveRol);
        if (!$dryRun && $moodleUserId !== null) {
            $this->moodle->enrolUser($courseId, $moodleUserId, $roleId, false);
        }
        $report->add(new SyncAction(
            tipo: 'enrol_user',
            entidad: 'enrolment',
            clave: "{$course['shortname']}:{$cleanDni}",
            detalle: "Matricular/actualizar rol ({$effectiveRol}) de {$label} en '{$course['fullname']}'",
            aplicado: !$dryRun,
        ));
        $this->assignUserToGroupIfRequested($courseId, $groupId, $moodleUserId, $cleanDni, $dryRun, $report);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    private function processAula(
        AulaDestino $aula,
        bool $dryRun,
        SyncReport $report,
        ?string $onlyComisionId = null,
        string $organizeSubcategories = 'none'
    ): void {
        $courseId = null;
        $courseShortname = $aula->shortname;

        // 1. Resolver curso destino según destinoModo (existing | create | find_or_create)
        if ($aula->destinoModo === 'existing' && $aula->moodleCourseId !== null) {
            $course = $this->moodle->findCourseById($aula->moodleCourseId);
            if ($course === null) {
                throw new \RuntimeException("Curso existente ID #{$aula->moodleCourseId} no encontrado en Moodle.");
            }
            $courseId = $course['id'];
            $courseShortname = $course['shortname'];
            $report->add(new SyncAction(
                tipo: 'match_course',
                entidad: 'course',
                clave: "course:{$courseId}",
                detalle: "Usar curso existente #{$courseId} '{$course['fullname']}' [{$aula->tipoRegla}]",
                aplicado: !$dryRun,
            ));
        } else {
            $categoryId = $this->resolveCategoryId($aula, $dryRun, $report, $organizeSubcategories);
            $course = null;

            if ($aula->destinoModo !== 'create') {
                $course = $this->moodle->findCourseByIdnumber($aula->idnumber);
                if ($course === null && $aula->courseMatchStrategy === 'find_by_name_or_create') {
                    // Busca por nombre en la categoría destino y si no, en todo Moodle
                    $course = $this->moodle->findCourseByName($aula->fullname, $categoryId)
                        ?? $this->moodle->findCourseByName($aula->shortname, $categoryId)
                        ?? $this->moodle->findCourseByName($aula->fullname, null);
                    if ($course !== null) {
                        $report->add(new SyncAction(
                            tipo: 'match_course',
                            entidad: 'course',
                            clave: "course:{$course['id']}",
                            detalle: "Aula encontrada por nombre: #{$course['id']} '{$course['fullname']}' (sin duplicar)",
                            aplicado: !$dryRun,
                        ));
                    }
                }
            }

            if ($course !== null) {
                $courseId = $course['id'];
                $courseShortname = $course['shortname'];
            } else {
                if (!$dryRun) {
                    $created = $this->moodle->createCourse(
                        $aula->fullname,
                        $aula->shortname,
                        $aula->idnumber,
                        (int) ($categoryId ?? 1),
                    );
                    $courseId = $created['id'];
                    $courseShortname = $created['shortname'];
                }
                $report->add(new SyncAction(
                    tipo: 'create_course',
                    entidad: 'course',
                    clave: $aula->idnumber,
                    detalle: "Crear aula '{$aula->fullname}' en categoría #" . ($categoryId ?? 'nueva') . " [{$aula->tipoRegla}]",
                    aplicado: !$dryRun,
                ));
            }
        }

        $enrolledByUsername = $courseId !== null ? $this->moodle->getEnrolledUsers($courseId) : [];
        $groupsByIdnumber = ($courseId !== null && $aula->usarGrupos) ? $this->moodle->getCourseGroups($courseId) : [];
        $groupsById = [];
        $groupsByName = [];
        foreach ($groupsByIdnumber as $gk => $gData) {
            $groupsById[(int) $gData['id']] = $gk;
            $groupsByName[mb_strtolower(trim((string) $gData['name']))] = $gk;
        }
        $guaraniLinks = $this->guarani->getVinculacionesMoodle();

        // Mapear comisiones que forman parte de un grupo unificado (ej. C1-M1-L1)
        $comisionToUnifiedGroup = [];
        foreach ($aula->gruposUnificados as $ug) {
            $ugKey = 'grp:' . $courseShortname . ':' . ($ug['id'] !== '' ? $ug['id'] : md5((string) $ug['nombre']));
            foreach ($ug['comision_ids'] as $cid) {
                $comisionToUnifiedGroup[$cid] = [
                    'key' => $ugKey,
                    'name' => (string) $ug['nombre'],
                    'moodle_group_id' => $ug['moodle_group_id'] ?? null,
                ];
            }
        }
        $plannedGroupMembers = [];

        // 2. Comisiones -> Grupos (unificados o individuales) + Vínculo bidireccional en SIU-Guaraní + Usuarios + Matriculaciones + Bajas
        foreach ($aula->comisiones as $comision) {
            if ($onlyComisionId !== null && $comision->id !== $onlyComisionId) {
                continue;
            }

            $groupId = null;
            $resolvedGroupKey = null;
            $resolvedGroupName = null;

            if ($aula->usarGrupos) {
                $unified = $comisionToUnifiedGroup[$comision->id] ?? null;
                $targetKey = $unified !== null ? $unified['key'] : $comision->groupIdnumber();
                $targetName = $unified !== null ? $unified['name'] : $comision->nombre;
                $preferredGroupId = $unified !== null ? $unified['moodle_group_id'] : null;

                // 1) Si se vinculó explícitamente a un grupo existente del curso
                if ($preferredGroupId !== null && isset($groupsById[$preferredGroupId])) {
                    $resolvedGroupKey = $groupsById[$preferredGroupId];
                    $groupId = (int) $groupsByIdnumber[$resolvedGroupKey]['id'];
                    $resolvedGroupName = (string) $groupsByIdnumber[$resolvedGroupKey]['name'];
                } elseif (isset($groupsByIdnumber[$targetKey])) {
                    // 2) Existe por idnumber
                    $resolvedGroupKey = $targetKey;
                    $groupId = $groupsByIdnumber[$targetKey]['id'] > 0 ? (int) $groupsByIdnumber[$targetKey]['id'] : null;
                    $resolvedGroupName = (string) $groupsByIdnumber[$targetKey]['name'];
                } elseif (isset($groupsByName[mb_strtolower(trim($targetName))])) {
                    // 3) Existe por nombre exacto (ej. C1-M1-L1)
                    $resolvedGroupKey = $groupsByName[mb_strtolower(trim($targetName))];
                    $groupId = $groupsByIdnumber[$resolvedGroupKey]['id'] > 0 ? (int) $groupsByIdnumber[$resolvedGroupKey]['id'] : null;
                    $resolvedGroupName = (string) $groupsByIdnumber[$resolvedGroupKey]['name'];
                } else {
                    // 4) Crear grupo nuevo (una sola vez aunque varias comisiones compartan este grupo unificado)
                    $resolvedGroupKey = $targetKey;
                    $resolvedGroupName = $targetName;
                    if (!$dryRun && $courseId !== null) {
                        $createdGroup = $this->moodle->createGroup($courseId, $targetName, $targetKey);
                        $groupId = $createdGroup['id'];
                        $groupsByIdnumber[$targetKey] = [
                            'id' => $groupId,
                            'name' => $targetName,
                            'idnumber' => $targetKey,
                            'members' => [],
                        ];
                        $groupsById[$groupId] = $targetKey;
                        $groupsByName[mb_strtolower(trim($targetName))] = $targetKey;
                    } else {
                        $groupsByIdnumber[$targetKey] = [
                            'id' => 0,
                            'name' => $targetName,
                            'idnumber' => $targetKey,
                            'members' => [],
                        ];
                        $groupsByName[mb_strtolower(trim($targetName))] = $targetKey;
                    }
                    $report->add(new SyncAction(
                        tipo: 'create_group',
                        entidad: 'group',
                        clave: $targetKey,
                        detalle: "Crear grupo '{$targetName}' en aula '{$courseShortname}'" . ($unified !== null ? ' [unificado]' : ''),
                        aplicado: !$dryRun,
                    ));
                }
            }

            // Persistir/reflejar la relación Comisión ↔ Curso/Grupo de Campus Virtual de vuelta en SIU-Guaraní
            $existingLink = $guaraniLinks[$comision->id] ?? null;
            $expectedGroupName = $aula->usarGrupos ? $resolvedGroupName : null;
            $linkMatches = $existingLink !== null
                && $courseId !== null
                && (int) ($existingLink['moodle_course_id'] ?? 0) === $courseId
                && (!$aula->usarGrupos || ($groupId !== null && (int) ($existingLink['moodle_group_id'] ?? 0) === $groupId));

            if (!$linkMatches) {
                if (!$dryRun && $courseId !== null) {
                    $guaraniLinks[$comision->id] = $this->guarani->vincularComisionConCursoMoodle(
                        comisionId: $comision->id,
                        moodleCourseId: $courseId,
                        moodleCourseShortname: $courseShortname,
                        moodleGroupId: $groupId,
                        moodleGroupName: $expectedGroupName,
                    );
                }
                $groupTxt = ($aula->usarGrupos && $resolvedGroupName !== null) ? " / grupo '{$resolvedGroupName}'" : '';
                $courseRef = $courseId !== null ? "#{$courseId} '{$courseShortname}'" : "'{$courseShortname}'";
                $report->add(new SyncAction(
                    tipo: 'link_guarani',
                    entidad: 'guarani_link',
                    clave: "{$comision->id}->{$courseShortname}",
                    detalle: "Reflejar relación en SIU-Guaraní: comisión '{$comision->codigo}' ↔ Campus Virtual {$courseRef}{$groupTxt}",
                    aplicado: !$dryRun && $courseId !== null,
                ));
            }

            $usuarios = $this->guarani->getUsuariosPorComision($comision->id);
            foreach ($usuarios as $usuario) {
                $username = $usuario->username();
                $roleId = $this->config->roleIdFor($usuario->rol);
                $existingEnrol = $enrolledByUsername[$username] ?? null;

                // Política de BAJAS: suspender matrícula en Moodle (conservar calificaciones)
                if (!$usuario->activo) {
                    if ($existingEnrol !== null && !$existingEnrol['suspended']) {
                        if (!$dryRun && $courseId !== null) {
                            $this->moodle->enrolUser($courseId, $existingEnrol['id'], $roleId, true);
                        }
                        $enrolledByUsername[$username]['suspended'] = true;
                        $report->add(new SyncAction(
                            tipo: 'suspend_enrolment',
                            entidad: 'enrolment',
                            clave: "{$courseShortname}:{$username}",
                            detalle: "Suspender matrícula de {$usuario->apellido}, {$usuario->nombre} (DNI {$username}) en '{$courseShortname}'",
                            aplicado: !$dryRun,
                        ));
                    } else {
                        $report->add(new SyncAction(
                            tipo: 'noop',
                            entidad: 'enrolment',
                            clave: "{$courseShortname}:{$username}",
                            detalle: "Baja sin cambios para DNI {$username} (no matriculado o ya suspendido)",
                            aplicado: false,
                        ));
                    }
                    continue;
                }

                // Usuario ACTIVO: crear/actualizar usuario (DNI en username)
                $moodleUserId = $this->ensureUser($usuario, $dryRun, $report);

                // Matricular o reactivar si estaba suspendido
                $needsEnrol = $existingEnrol === null
                    || $existingEnrol['suspended']
                    || !in_array($roleId, $existingEnrol['roleids'], true);

                if ($needsEnrol) {
                    if (!$dryRun && $courseId !== null && $moodleUserId !== null) {
                        $this->moodle->enrolUser($courseId, $moodleUserId, $roleId, false);
                    }
                    $enrolledByUsername[$username] = [
                        'id' => (int) ($moodleUserId ?? 0),
                        'username' => $username,
                        'firstname' => $usuario->nombre,
                        'lastname' => $usuario->apellido,
                        'email' => $usuario->email,
                        'suspended' => false,
                        'roleids' => [$roleId],
                    ];
                    $report->add(new SyncAction(
                        tipo: 'enrol_user',
                        entidad: 'enrolment',
                        clave: "{$courseShortname}:{$username}",
                        detalle: "Matricular a {$usuario->apellido}, {$usuario->nombre} (DNI {$username}, rol {$usuario->rol}) en '{$courseShortname}'",
                        aplicado: !$dryRun,
                    ));
                }

                // Membresía de grupo: solo ESTUDIANTES se asignan a grupos (los docentes acceden transversalmente a todo el curso)
                if ($aula->usarGrupos && $usuario->rol === 'student' && $resolvedGroupKey !== null) {
                    $members = $groupsByIdnumber[$resolvedGroupKey]['members'] ?? [];
                    $memberDedupKey = $resolvedGroupKey . ':' . $username;
                    $alreadyInGroup = ($moodleUserId !== null && in_array($moodleUserId, $members, true))
                        || isset($plannedGroupMembers[$memberDedupKey]);
                    if (!$alreadyInGroup) {
                        $plannedGroupMembers[$memberDedupKey] = true;
                        if (!$dryRun && $groupId !== null && $moodleUserId !== null) {
                            $this->moodle->addGroupMember($groupId, $moodleUserId);
                            $groupsByIdnumber[$resolvedGroupKey]['members'][] = $moodleUserId;
                        }
                        $report->add(new SyncAction(
                            tipo: 'add_group_member',
                            entidad: 'group',
                            clave: "{$resolvedGroupKey}:{$username}",
                            detalle: "Asignar estudiante DNI {$username} al grupo '{$resolvedGroupName}'",
                            aplicado: !$dryRun,
                        ));
                    }
                }
            }
        }
    }

    private function resolveCategoryId(
        AulaDestino $aula,
        bool $dryRun,
        SyncReport $report,
        string $organizeSubcategories = 'none'
    ): ?int {
        $baseCategoryId = null;
        if ($aula->moodleCategoryId !== null && $aula->moodleCategoryId > 0) {
            $baseCategoryId = $aula->moodleCategoryId;
        } else {
            $category = $this->moodle->findCategoryByIdnumber($aula->categoriaIdnumber);
            if ($category !== null) {
                $baseCategoryId = $category['id'];
            } else {
                if (!$dryRun) {
                    $created = $this->moodle->createCategory($aula->categoriaNombre, $aula->categoriaIdnumber);
                    $baseCategoryId = $created['id'];
                }
                if (!isset($this->plannedCategories[$aula->categoriaIdnumber])) {
                    $this->plannedCategories[$aula->categoriaIdnumber] = true;
                    $report->add(new SyncAction(
                        tipo: 'create_category',
                        entidad: 'category',
                        clave: $aula->categoriaIdnumber,
                        detalle: "Crear categoría '{$aula->categoriaNombre}'",
                        aplicado: !$dryRun,
                    ));
                }
            }
        }

        // Subcategorías opcionales por Departamento / Carrera (solo si se activó y el aula tiene 1 depto/carrera)
        if ($organizeSubcategories === 'none' || $aula->tipoRegla === 'materias_inter_carrera' || $aula->materiasOrigen === []) {
            return $baseCategoryId;
        }

        $materia = $aula->materiasOrigen[0];
        $parentId = (int) ($baseCategoryId ?? 0);

        $deptKey = "cat:{$parentId}:dept:{$materia->departamentoCodigo}";
        $deptCat = $this->moodle->findCategoryByIdnumber($deptKey);
        if ($deptCat !== null) {
            $deptId = $deptCat['id'];
        } else {
            $deptId = null;
            if (!$dryRun && $parentId > 0) {
                $createdDept = $this->moodle->createCategory($materia->departamentoNombre, $deptKey, $parentId);
                $deptId = $createdDept['id'];
            }
            if (!isset($this->plannedCategories[$deptKey])) {
                $this->plannedCategories[$deptKey] = true;
                $report->add(new SyncAction(
                    tipo: 'create_category',
                    entidad: 'category',
                    clave: $deptKey,
                    detalle: "Crear subcategoría Departamento '{$materia->departamentoNombre}'",
                    aplicado: !$dryRun,
                ));
            }
        }

        if ($organizeSubcategories !== 'departamento_carrera') {
            return $deptId ?? $baseCategoryId;
        }

        $careerParent = (int) ($deptId ?? $parentId);
        $careerKey = "cat:{$careerParent}:car:{$materia->carreraCodigo}";
        $careerCat = $this->moodle->findCategoryByIdnumber($careerKey);
        if ($careerCat !== null) {
            return $careerCat['id'];
        }

        $careerId = null;
        if (!$dryRun && $careerParent > 0) {
            $createdCareer = $this->moodle->createCategory($materia->carreraNombre, $careerKey, $careerParent);
            $careerId = $createdCareer['id'];
        }
        if (!isset($this->plannedCategories[$careerKey])) {
            $this->plannedCategories[$careerKey] = true;
            $report->add(new SyncAction(
                tipo: 'create_category',
                entidad: 'category',
                clave: $careerKey,
                detalle: "Crear subcategoría Carrera '{$materia->carreraNombre}'",
                aplicado: !$dryRun,
            ));
        }

        return $careerId ?? $deptId ?? $baseCategoryId;
    }

    private function assignUserToGroupIfRequested(
        int $courseId,
        ?int $groupId,
        ?int $moodleUserId,
        string $username,
        bool $dryRun,
        SyncReport $report
    ): void {
        if ($groupId === null || $groupId <= 0) {
            return;
        }
        $groups = $this->moodle->getCourseGroups($courseId);
        $targetGroup = null;
        foreach ($groups as $g) {
            if ((int) $g['id'] === $groupId) {
                $targetGroup = $g;
                break;
            }
        }
        if ($targetGroup === null) {
            throw new \RuntimeException("El grupo ID #{$groupId} no pertenece al curso #{$courseId}.");
        }
        if ($moodleUserId !== null && in_array($moodleUserId, $targetGroup['members'], true)) {
            return;
        }
        if (!$dryRun && $moodleUserId !== null) {
            $this->moodle->addGroupMember($groupId, $moodleUserId);
        }
        $report->add(new SyncAction(
            tipo: 'add_group_member',
            entidad: 'group',
            clave: "{$targetGroup['idnumber']}:{$username}",
            detalle: "Asignar DNI {$username} al grupo '{$targetGroup['name']}'",
            aplicado: !$dryRun,
        ));
    }

    private function ensureUser(Usuario $usuario, bool $dryRun, SyncReport $report, bool $forcePasswordSync = false): ?int
    {
        $username = $usuario->username();
        $existing = $this->moodle->findUserByUsername($username);

        if ($existing === null) {
            $userId = null;
            if (!$dryRun) {
                $created = $this->moodle->createUser($usuario);
                $userId = $created['id'];
            }
            if (!isset($this->plannedUsers[$username])) {
                $this->plannedUsers[$username] = true;
                $pwdNote = $usuario->hasClaveMoodle() ? ', clave_moodle sincronizada' : ', sin clave_moodle';
                $report->add(new SyncAction(
                    tipo: 'create_user',
                    entidad: 'user',
                    clave: $username,
                    detalle: "Crear usuario {$usuario->apellido}, {$usuario->nombre} (username={$username}, email={$usuario->email}{$pwdNote})",
                    aplicado: !$dryRun,
                ));
            }
            return $userId;
        }

        $profileChanged = $existing['firstname'] !== $usuario->nombre
            || $existing['lastname'] !== $usuario->apellido
            || strtolower($existing['email']) !== strtolower($usuario->email);

        // Si el adaptador expone huella de password (Mock) detecta cambios exactos; en actualización explícita sincroniza clave_moodle
        $passwordChanged = false;
        if ($usuario->hasClaveMoodle()) {
            if (array_key_exists('password_fp', $existing)) {
                $passwordChanged = $existing['password_fp'] !== $usuario->claveMoodleFingerprint();
            } elseif ($forcePasswordSync) {
                $passwordChanged = true;
            }
        }

        if ($profileChanged || $passwordChanged) {
            if (!$dryRun) {
                $this->moodle->updateUser($existing['id'], $usuario);
            }
            if (!isset($this->plannedUsers[$username])) {
                $this->plannedUsers[$username] = true;
                $pwdNote = $passwordChanged ? ' (+ clave_moodle)' : '';
                $report->add(new SyncAction(
                    tipo: 'update_user',
                    entidad: 'user',
                    clave: $username,
                    detalle: "Actualizar usuario DNI {$username} ({$usuario->apellido}, {$usuario->nombre}){$pwdNote}",
                    aplicado: !$dryRun,
                ));
            }
        }

        return $existing['id'];
    }

    private function findCicloOrFail(string $cicloId): CicloLectivo
    {
        foreach ($this->guarani->getCiclosLectivos() as $ciclo) {
            if ($ciclo->id === $cicloId) {
                return $ciclo;
            }
        }
        throw new \RuntimeException("Ciclo lectivo '{$cicloId}' no encontrado en SIU-Guaraní.");
    }

    private function findMateriaByCodigoOrFail(string $cicloId, string $codigo): Materia
    {
        foreach ($this->guarani->getMaterias($cicloId) as $m) {
            if ($m->codigo === $codigo) {
                return $m;
            }
        }
        throw new \RuntimeException("Materia '{$codigo}' no encontrada en SIU-Guaraní para el ciclo '{$cicloId}'.");
    }

    private function resetRunCache(): void
    {
        $this->plannedUsers = [];
        $this->plannedCategories = [];
    }

    private function newReport(string $alcance, bool $dryRun): SyncReport
    {
        return new SyncReport(
            alcance: $alcance,
            dryRun: $dryRun,
            guaraniAdapter: $this->guarani->getName(),
            moodleAdapter: $this->moodle->getName(),
        );
    }
}
