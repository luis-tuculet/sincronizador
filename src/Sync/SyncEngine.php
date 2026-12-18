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

    /** @var array<string, bool> Usuarios cuya clave ya se sincronizó en esta ejecución */
    private array $passwordSynced = [];

    /**
     * Cache por ejecución de usuarios de Moodle por username (false = no existe en Moodle).
     * @var array<string, array<string, mixed>|false>
     */
    private array $moodleUserCache = [];

    /**
     * Cache por ejecución de las vinculaciones Comisión ↔ Curso ya registradas en SIU-Guaraní.
     * @var array<string, array<string, mixed>>|null
     */
    private ?array $guaraniLinksCache = null;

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
     * Un error en un aula se registra en el reporte y NO corta la corrida: el resto de las aulas se procesa igual.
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
        $organizeMode = $this->organizeMode($globalOverride);
        $report = $this->newReport("Migración global ciclo: {$cicloId} (" . count($aulas) . " aulas)", $dryRun);

        return $this->execute($report, $dryRun, function (SyncReport $report) use ($aulas, $dryRun, $organizeMode): void {
            foreach ($aulas as $aula) {
                $this->processAulaSafely($aula, $dryRun, $report, null, $organizeMode, true);
            }
        });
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
        $organizeMode = $this->organizeMode($globalOverride);
        $dryRunReport = $this->newReport("Pre-vuelo Global: {$cicloId}", true);
        foreach ($aulas as $aula) {
            if ($aula->destinoModo === 'existing' && $aula->moodleCourseId !== null && $this->moodle->findCourseById($aula->moodleCourseId) === null) {
                continue;
            }
            $this->processAulaSafely($aula, true, $dryRunReport, null, $organizeMode, true);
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

        // Solo se reconcilia (sacar de grupos viejos / quitar roles sobrantes) si esta materia es TODO el padrón del curso:
        // en un curso existente elegido a mano, o con un subconjunto de comisiones, puede haber otros inscriptos legítimos.
        $reconciliar = $mode !== 'existing' && $filtroIds === [];

        $report = $this->newReport("Materia individual: {$materia->codigo} → {$fullname}", $dryRun);
        return $this->execute($report, $dryRun, function (SyncReport $report) use ($aula, $dryRun, $reconciliar): void {
            $this->processAula($aula, $dryRun, $report, null, 'none', $reconciliar);
        });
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
        return $this->execute($report, $dryRun, function (SyncReport $report) use ($target, $dryRun): void {
            $this->processAula($target, $dryRun, $report, null, 'none', true);
        });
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
        return $this->execute($report, $dryRun, function (SyncReport $report) use ($target, $dryRun): void {
            $this->processAula($target, $dryRun, $report, null, 'none', true);
        });
    }

    /**
     * Acción INDIVIDUAL por comisión puntual (sincroniza su aula contenedora filtrando esa comisión).
     * No reconcilia: con una sola comisión no se ve el padrón completo del aula.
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
        return $this->execute($report, $dryRun, function (SyncReport $report) use ($targetAula, $dryRun, $comisionId): void {
            $this->processAula($targetAula, $dryRun, $report, $comisionId, 'none', false);
        });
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
        return $this->execute($report, $dryRun, function (SyncReport $report) use ($usuario, $dryRun): void {
            $this->ensureUser($usuario, $dryRun, $report, true);
        });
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

        $report = $this->newReport("Acción individual DNI {$cleanDni} en '{$course['shortname']}' ({$operacion})", $dryRun);

        return $this->execute($report, $dryRun, function (SyncReport $report) use ($cleanDni, $course, $courseId, $operacion, $rol, $groupId, $dryRun): void {
            $guaraniUser = $this->guarani->getUsuarioPorDni($cleanDni);
            $moodleUser = $this->moodle->findUserByUsername($cleanDni);
            $enrolled = $this->moodle->getEnrolledUsers($courseId);
            $existingEnrol = $enrolled[$cleanDni] ?? null;
            $clave = "{$course['shortname']}:{$cleanDni}";

            // Suspender matrícula explícita (conserva calificaciones)
            if ($operacion === 'suspend') {
                if ($existingEnrol === null) {
                    $report->add(new SyncAction('noop', 'enrolment', $clave, "DNI {$cleanDni} no está matriculado en '{$course['fullname']}'", false));
                } elseif ($existingEnrol['suspended']) {
                    $report->add(new SyncAction('noop', 'enrolment', $clave, "La matrícula de DNI {$cleanDni} en '{$course['fullname']}' ya se encuentra suspendida", false));
                } else {
                    $roleId = $existingEnrol['roleids'][0] ?? $this->config->roleIdFor($rol ?? 'student');
                    if (!$dryRun) {
                        $this->moodle->enrolUser($courseId, $existingEnrol['id'], $roleId, true);
                    }
                    $report->add(new SyncAction('suspend_enrolment', 'enrolment', $clave, "Suspender matrícula de DNI {$cleanDni} en '{$course['fullname']}' (conserva historial/notas)", !$dryRun));
                }
                return;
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
                $report->add(new SyncAction('enrol_user', 'enrolment', $clave, "Reactivar matrícula de DNI {$cleanDni} en '{$course['fullname']}' (roleid={$roleId})", !$dryRun));
                $this->assignUserToGroupIfRequested($courseId, $groupId, $existingEnrol['id'], $cleanDni, $dryRun, $report);
                return;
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
                        $report->add(new SyncAction('suspend_enrolment', 'enrolment', $clave, "Baja en Guaraní: suspender matrícula de {$guaraniUser->apellido}, {$guaraniUser->nombre} (DNI {$cleanDni}) en '{$course['fullname']}'", !$dryRun));
                    } else {
                        $report->add(new SyncAction('noop', 'enrolment', $clave, "DNI {$cleanDni} figura dado de baja en Guaraní y no tiene matrícula activa en '{$course['fullname']}'", false));
                    }
                    return;
                }

                $moodleUserId = $this->ensureUser($guaraniUser, $dryRun, $report, true);
                $needsEnrol = $existingEnrol === null || $existingEnrol['suspended'] || !in_array($roleId, $existingEnrol['roleids'], true);
                if ($needsEnrol) {
                    if (!$dryRun && $moodleUserId !== null) {
                        $this->moodle->enrolUser($courseId, $moodleUserId, $roleId, false);
                    }
                    $report->add(new SyncAction('enrol_user', 'enrolment', $clave, "Matricular/actualizar {$guaraniUser->apellido}, {$guaraniUser->nombre} (DNI {$cleanDni}, rol {$effectiveRol}) en '{$course['fullname']}'", !$dryRun));
                }
                $this->assignUserToGroupIfRequested($courseId, $groupId, $moodleUserId, $cleanDni, $dryRun, $report);
                return;
            }

            // enrol_or_update: fuerza matrícula o CAMBIO de rol (estudiante/docente) en el curso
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
            $report->add(new SyncAction('enrol_user', 'enrolment', $clave, "Matricular/actualizar rol ({$effectiveRol}) de {$label} en '{$course['fullname']}'", !$dryRun));

            // Cambio de rol: Moodle agrega el rol nuevo sin quitar el anterior, así que se quitan los otros roles administrados
            if ($existingEnrol !== null) {
                foreach ($existingEnrol['roleids'] as $oldRoleId) {
                    if ($oldRoleId === $roleId || !in_array($oldRoleId, $this->config->managedRoleIds(), true)) {
                        continue;
                    }
                    if (!$dryRun && $moodleUserId !== null) {
                        $this->moodle->unassignRole($courseId, $moodleUserId, $oldRoleId);
                    }
                    $report->add(new SyncAction('unassign_role', 'enrolment', $clave, "Quitar rol anterior (roleid={$oldRoleId}) a {$label} en '{$course['fullname']}'", !$dryRun));
                }
            }

            $this->assignUserToGroupIfRequested($courseId, $groupId, $moodleUserId, $cleanDni, $dryRun, $report);
        });
    }

    /**
     * Procesa un aula atrapando cualquier error: se registra como acción "error" y la corrida sigue.
     */
    private function processAulaSafely(
        AulaDestino $aula,
        bool $dryRun,
        SyncReport $report,
        ?string $onlyComisionId,
        string $organizeSubcategories,
        bool $reconciliar
    ): void {
        try {
            $this->processAula($aula, $dryRun, $report, $onlyComisionId, $organizeSubcategories, $reconciliar);
        } catch (\Throwable $e) {
            $report->add($this->errorAction('aula', $aula->idnumber, "No se pudo procesar el aula '{$aula->fullname}': {$e->getMessage()}"));
        }
    }

    /**
     * Sincroniza un aula en 4 pasos:
     *  1. Resolver el curso destino (y su categoría).
     *  2. Por cada comisión: resolver su grupo, reflejar el vínculo en Guaraní y leer su padrón.
     *  3. Consolidar el padrón por persona (una persona puede estar en varias comisiones del aula) y aplicar
     *     usuario, matrícula, roles y grupos.
     *  4. Reconciliar grupos contra Moodle (si $reconciliar y el padrón está completo): sacar de los grupos del aula
     *     a quien cambió de comisión. A quien ya no figura en Guaraní no se lo suspende (solo bajas explícitas).
     */
    private function processAula(
        AulaDestino $aula,
        bool $dryRun,
        SyncReport $report,
        ?string $onlyComisionId = null,
        string $organizeSubcategories = 'none',
        bool $reconciliar = false
    ): void {
        // 1. Curso destino
        [$courseId, $courseShortname] = $this->resolveCourse($aula, $dryRun, $report, $organizeSubcategories);

        $enrolledByUsername = $courseId !== null ? $this->moodle->getEnrolledUsers($courseId) : [];
        $groupsByIdnumber = ($courseId !== null && $aula->usarGrupos) ? $this->moodle->getCourseGroups($courseId) : [];
        $groupsById = [];
        $groupsByName = [];
        foreach ($groupsByIdnumber as $gk => $gData) {
            $groupsById[(int) $gData['id']] = $gk;
            $groupsByName[mb_strtolower(trim((string) $gData['name']))] = $gk;
        }
        $guaraniLinks = $this->guaraniLinks();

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

        /**
         * Padrón consolidado del aula por username.
         * @var array<string, array{usuario:Usuario, activo:bool, roles:array<string,bool>, grupos:array<string,bool>}> $personas
         */
        $personas = [];
        /** @var array<string, bool> Grupos que el sincronizador usa en esta aula (solo estos se limpian) */
        $gruposDelAula = [];
        $padronCompleto = true;

        // 2. Comisiones -> Grupos + Vínculo en SIU-Guaraní + lectura del padrón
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

                if ($preferredGroupId !== null && isset($groupsById[$preferredGroupId])) {
                    // a) Vinculado explícitamente a un grupo existente del curso
                    $resolvedGroupKey = $groupsById[$preferredGroupId];
                } elseif (isset($groupsByIdnumber[$targetKey])) {
                    // b) Existe por idnumber
                    $resolvedGroupKey = $targetKey;
                } elseif (isset($groupsByName[mb_strtolower(trim($targetName))])) {
                    // c) Existe por nombre exacto (ej. C1-M1-L1)
                    $resolvedGroupKey = $groupsByName[mb_strtolower(trim($targetName))];
                } else {
                    // d) Crear grupo nuevo (una sola vez aunque varias comisiones compartan este grupo unificado)
                    $resolvedGroupKey = $targetKey;
                    $newGroupId = 0;
                    if (!$dryRun && $courseId !== null) {
                        $createdGroup = $this->moodle->createGroup($courseId, $targetName, $targetKey);
                        $newGroupId = (int) $createdGroup['id'];
                        $groupsById[$newGroupId] = $targetKey;
                    }
                    $groupsByIdnumber[$targetKey] = [
                        'id' => $newGroupId,
                        'name' => $targetName,
                        'idnumber' => $targetKey,
                        'members' => [],
                    ];
                    $groupsByName[mb_strtolower(trim($targetName))] = $targetKey;
                    $report->add(new SyncAction(
                        tipo: 'create_group',
                        entidad: 'group',
                        clave: $targetKey,
                        detalle: "Crear grupo '{$targetName}' en aula '{$courseShortname}'" . ($unified !== null ? ' [unificado]' : ''),
                        aplicado: !$dryRun,
                    ));
                }

                $groupId = (int) $groupsByIdnumber[$resolvedGroupKey]['id'] > 0 ? (int) $groupsByIdnumber[$resolvedGroupKey]['id'] : null;
                $resolvedGroupName = (string) $groupsByIdnumber[$resolvedGroupKey]['name'];
                $gruposDelAula[$resolvedGroupKey] = true;
            }

            // Reflejar la relación Comisión ↔ Curso/Grupo de Campus Virtual en SIU-Guaraní.
            // Si falla, se registra el error y se sigue con los inscriptos de la comisión.
            try {
                $this->linkComisionEnGuarani($comision, $aula, $courseId, $courseShortname, $groupId, $resolvedGroupName, $guaraniLinks, $dryRun, $report);
            } catch (\Throwable $e) {
                $report->add($this->errorAction('guarani_link', $comision->id, "No se pudo registrar el vínculo de la comisión '{$comision->codigo}' en SIU-Guaraní: {$e->getMessage()}"));
            }

            try {
                $usuarios = $this->guarani->getUsuariosPorComision($comision->id);
            } catch (\Throwable $e) {
                $padronCompleto = false;
                $report->add($this->errorAction('comision', $comision->id, "No se pudieron leer los inscriptos de la comisión '{$comision->codigo}' desde SIU-Guaraní: {$e->getMessage()}"));
                continue;
            }

            foreach ($usuarios as $usuario) {
                $username = $usuario->username();
                if ($username === '') {
                    $report->add($this->errorAction('user', $comision->id, "Inscripto sin DNI en la comisión '{$comision->codigo}' ({$usuario->apellido}, {$usuario->nombre}): se omite."));
                    continue;
                }
                $p = $personas[$username] ?? ['usuario' => $usuario, 'activo' => false, 'roles' => [], 'grupos' => []];
                if ($usuario->activo) {
                    if (!$p['activo']) {
                        $p['usuario'] = $usuario; // los datos de una inscripción activa tienen prioridad
                    }
                    $p['activo'] = true;
                    $p['roles'][$usuario->rol] = true;
                    if ($resolvedGroupKey !== null) {
                        $p['grupos'][$resolvedGroupKey] = true;
                    }
                }
                $personas[$username] = $p;
            }
        }

        // 3. Aplicar por persona (un error con una persona no corta el aula)
        // Ojo: PHP convierte claves numéricas ("40100200") en int; se normalizan a string.
        $activos = array_map('strval', array_keys(array_filter($personas, static fn (array $p): bool => $p['activo'])));
        $this->prefetchMoodleUsers($activos);

        /** @var array<int, array<string, bool>> Grupos esperados por ID de usuario de Moodle */
        $gruposEsperadosPorUserId = [];
        foreach ($personas as $username => $p) {
            try {
                $userId = $this->applyPersona((string) $username, $p, $aula, $courseId, $courseShortname, $groupsByIdnumber, $enrolledByUsername, $reconciliar && $padronCompleto, $dryRun, $report);
                if ($userId !== null && $p['activo']) {
                    $gruposEsperadosPorUserId[$userId] = $p['grupos'];
                }
            } catch (\Throwable $e) {
                $report->add($this->errorAction('user', (string) $username, "DNI {$username}: {$e->getMessage()}"));
            }
        }

        // 4. Reconciliación contra Moodle: cambios de comisión dentro del aula (grupos) y bajas (desmatricular).
        if ($courseId === null) {
            return; // vista previa de un aula que todavía no existe: no hay nada que reconciliar
        }
        if (!$reconciliar) {
            foreach ($personas as $username => $p) {
                if (!$p['activo'] && isset($enrolledByUsername[$username])) {
                    $report->add(new SyncAction('noop', 'enrolment', "{$courseShortname}:{$username}", "La baja de DNI {$username} se aplica al sincronizar el aula completa (sincronización parcial)", false));
                }
            }
            return;
        }
        if (!$padronCompleto) {
            $report->add(new SyncAction('noop', 'aula', $aula->idnumber, "No se aplican bajas ni cambios de comisión en '{$courseShortname}': el padrón de Guaraní quedó incompleto por errores", false));
            return;
        }

        if ($aula->usarGrupos) {
            $this->removeStaleGroupMembers($gruposDelAula, $groupsByIdnumber, $gruposEsperadosPorUserId, $enrolledByUsername, $courseShortname, $dryRun, $report);
        }
        $this->unenrolBajas($personas, $enrolledByUsername, $courseId, $courseShortname, $dryRun, $report);
    }

    /**
     * Desmatricula del aula a quien tiene baja en Guaraní o ya no figura en ninguna comisión del aula
     * (baja o cambio de comisión hacia otra aula). Moodle lo saca también de los grupos del curso.
     *
     * Frenos de seguridad:
     *  - Solo personas cuyos roles en el curso son todos administrados por el sincronizador
     *    (estudiante, profesor, profesor sin edición): nunca a quien tiene otros roles asignados a mano.
     *  - Si Guaraní devolvió el padrón vacío, no se desmatricula a nadie.
     *  - Si habría que desmatricular a más del SYNC_MAX_BAJAS_PORCENTAJE de los matriculados (y al menos 5),
     *    no se desmatricula a nadie en el aula y se informa como error para revisar.
     *
     * @param array<string, array{usuario:Usuario, activo:bool, roles:array<string,bool>, grupos:array<string,bool>}> $personas
     * @param array<string, array{id:int,username:string,firstname:string,lastname:string,email:string,suspended:bool,roleids:int[]}> $enrolledByUsername
     */
    private function unenrolBajas(
        array $personas,
        array $enrolledByUsername,
        int $courseId,
        string $courseShortname,
        bool $dryRun,
        SyncReport $report
    ): void {
        if ($personas === []) {
            $report->add(new SyncAction('noop', 'aula', $courseShortname, "Guaraní no devolvió inscriptos para '{$courseShortname}': por seguridad no se desmatricula a nadie", false));
            return;
        }

        $managed = $this->config->managedRoleIds();
        $administrados = 0;
        $bajas = [];
        foreach ($enrolledByUsername as $username => $e) {
            $roles = $e['roleids'];
            if ($roles === [] || array_diff($roles, $managed) !== []) {
                continue; // sin rol o con roles puestos a mano: no se toca
            }
            $administrados++;
            $persona = $personas[$username] ?? null;
            if ($persona !== null && $persona['activo']) {
                continue;
            }
            $bajas[(string) $username] = [
                'enrol' => $e,
                'motivo' => $persona !== null ? 'baja en Guaraní' : 'ya no figura en las comisiones del aula (baja o cambio de comisión)',
            ];
        }

        if ($bajas === []) {
            return;
        }

        $porcentaje = $administrados > 0 ? (count($bajas) * 100) / $administrados : 100;
        if (count($bajas) >= 5 && $porcentaje > $this->config->maxBajasPorcentaje) {
            $report->add($this->errorAction('aula', $courseShortname, sprintf(
                "Se omitieron %d bajas en '%s' (%d%% de los matriculados, tope %d%%). Revisar los datos de Guaraní antes de aplicarlas.",
                count($bajas),
                $courseShortname,
                (int) round($porcentaje),
                $this->config->maxBajasPorcentaje
            )));
            return;
        }

        foreach ($bajas as $username => $b) {
            if (!$dryRun) {
                $this->moodle->unenrolUser($courseId, (int) $b['enrol']['id']);
            }
            $report->add(new SyncAction(
                tipo: 'unenrol_user',
                entidad: 'enrolment',
                clave: "{$courseShortname}:{$username}",
                detalle: "Desmatricular a {$b['enrol']['lastname']}, {$b['enrol']['firstname']} (DNI {$username}) de '{$courseShortname}': {$b['motivo']}",
                aplicado: !$dryRun,
            ));
        }
    }

    /**
     * Aplica usuario, matrícula, roles y grupos de una persona del padrón consolidado.
     *
     * @param array{usuario:Usuario, activo:bool, roles:array<string,bool>, grupos:array<string,bool>} $p
     * @param array<string, array{id:int,name:string,idnumber:string,members:int[]}> $groupsByIdnumber
     * @param array<string, array{id:int,username:string,firstname:string,lastname:string,email:string,suspended:bool,roleids:int[]}> $enrolledByUsername
     * @return int|null ID de Moodle del usuario (null en vista previa si todavía no existe)
     */
    private function applyPersona(
        string $username,
        array $p,
        AulaDestino $aula,
        ?int $courseId,
        string $courseShortname,
        array &$groupsByIdnumber,
        array &$enrolledByUsername,
        bool $quitarRolesSobrantes,
        bool $dryRun,
        SyncReport $report
    ): ?int {
        $usuario = $p['usuario'];
        $existingEnrol = $enrolledByUsername[$username] ?? null;

        // Sin ninguna inscripción activa en el aula: la baja (desmatricular) se resuelve en la reconciliación del aula.
        if (!$p['activo']) {
            return $existingEnrol['id'] ?? null;
        }

        // Usuario ACTIVO: crear/actualizar usuario (DNI en username)
        $moodleUserId = $this->ensureUser($usuario, $dryRun, $report, false);
        if (!$dryRun && $moodleUserId === null) {
            throw new \RuntimeException('no se pudo resolver su usuario en Moodle; no se matricula.');
        }

        // Roles deseados: todos los roles con que figura en las comisiones del aula
        $rolNames = array_keys($p['roles']);
        $desiredRoleIds = array_values(array_unique(array_map(
            fn (string $rol): int => $this->config->roleIdFor($rol),
            $rolNames
        )));
        $existingRoles = $existingEnrol['roleids'] ?? [];
        $missingRoles = array_values(array_diff($desiredRoleIds, $existingRoles));
        $wasSuspended = $existingEnrol !== null && $existingEnrol['suspended'];

        if ($existingEnrol === null || $wasSuspended || $missingRoles !== []) {
            // Para reactivar alcanza con re-enviar uno de sus roles con suspend=0
            $rolesToEnrol = $missingRoles !== [] ? $missingRoles : [$desiredRoleIds[0]];
            if (!$dryRun && $courseId !== null && $moodleUserId !== null) {
                foreach ($rolesToEnrol as $roleId) {
                    $this->moodle->enrolUser($courseId, $moodleUserId, $roleId, false);
                }
            }
            $verbo = $existingEnrol === null ? 'Matricular' : ($wasSuspended ? 'Reactivar matrícula de' : 'Agregar rol a');
            $report->add(new SyncAction(
                tipo: 'enrol_user',
                entidad: 'enrolment',
                clave: "{$courseShortname}:{$username}",
                detalle: "{$verbo} {$usuario->apellido}, {$usuario->nombre} (DNI {$username}, rol " . implode('+', $rolNames) . ") en '{$courseShortname}'",
                aplicado: !$dryRun,
            ));
            $enrolledByUsername[$username] = [
                'id' => (int) ($moodleUserId ?? 0),
                'username' => $username,
                'firstname' => $usuario->nombre,
                'lastname' => $usuario->apellido,
                'email' => $usuario->email,
                'suspended' => false,
                'roleids' => array_values(array_unique(array_merge($existingRoles, $rolesToEnrol))),
            ];
        }

        // Cambio de rol: quitar roles administrados que ya no corresponden (Moodle no los quita solo)
        if ($quitarRolesSobrantes && $existingEnrol !== null) {
            $sobrantes = array_intersect(array_diff($existingRoles, $desiredRoleIds), $this->config->managedRoleIds());
            foreach ($sobrantes as $oldRoleId) {
                if (!$dryRun && $courseId !== null && $moodleUserId !== null) {
                    $this->moodle->unassignRole($courseId, $moodleUserId, (int) $oldRoleId);
                }
                $enrolledByUsername[$username]['roleids'] = array_values(array_diff($enrolledByUsername[$username]['roleids'], [(int) $oldRoleId]));
                $report->add(new SyncAction(
                    tipo: 'unassign_role',
                    entidad: 'enrolment',
                    clave: "{$courseShortname}:{$username}",
                    detalle: "Quitar rol anterior (roleid={$oldRoleId}) a {$usuario->apellido}, {$usuario->nombre} (DNI {$username}) en '{$courseShortname}'",
                    aplicado: !$dryRun,
                ));
            }
        }

        // Membresía de grupos: estudiantes Y docentes. Los profesores sin permiso de edición no tienen
        // "accessallgroups" y, en modo grupos separados, sin grupo no verían a sus alumnos.
        if ($aula->usarGrupos) {
            foreach (array_keys($p['grupos']) as $gKey) {
                $group = $groupsByIdnumber[$gKey] ?? null;
                if ($group === null) {
                    continue;
                }
                if ($moodleUserId !== null && in_array($moodleUserId, $group['members'], true)) {
                    continue;
                }
                $gid = (int) $group['id'] > 0 ? (int) $group['id'] : null;
                if (!$dryRun && $gid !== null && $moodleUserId !== null) {
                    $this->moodle->addGroupMember($gid, $moodleUserId);
                }
                if ($moodleUserId !== null) {
                    $groupsByIdnumber[$gKey]['members'][] = $moodleUserId;
                }
                $report->add(new SyncAction(
                    tipo: 'add_group_member',
                    entidad: 'group',
                    clave: "{$gKey}:{$username}",
                    detalle: "Asignar DNI {$username} (" . implode('+', $rolNames) . ") al grupo '{$group['name']}'",
                    aplicado: !$dryRun,
                ));
            }
        }

        return $moodleUserId;
    }

    /**
     * Saca de los grupos del aula a las personas activas que ya no pertenecen a esa comisión (cambio de comisión).
     * Solo toca los grupos que el sincronizador usa en el aula y solo a personas del padrón actual.
     *
     * @param array<string, bool> $gruposDelAula
     * @param array<string, array{id:int,name:string,idnumber:string,members:int[]}> $groupsByIdnumber
     * @param array<int, array<string, bool>> $gruposEsperadosPorUserId
     * @param array<string, array<string, mixed>> $enrolledByUsername
     */
    private function removeStaleGroupMembers(
        array $gruposDelAula,
        array $groupsByIdnumber,
        array $gruposEsperadosPorUserId,
        array $enrolledByUsername,
        string $courseShortname,
        bool $dryRun,
        SyncReport $report
    ): void {
        $usernameById = [];
        foreach ($enrolledByUsername as $username => $e) {
            $usernameById[(int) $e['id']] = (string) $username;
        }

        foreach (array_keys($gruposDelAula) as $gKey) {
            $group = $groupsByIdnumber[$gKey] ?? null;
            if ($group === null || (int) $group['id'] <= 0) {
                continue;
            }
            foreach (array_unique($group['members']) as $memberId) {
                if (!isset($gruposEsperadosPorUserId[$memberId])) {
                    continue; // no es una persona activa de este padrón: no se toca
                }
                if (isset($gruposEsperadosPorUserId[$memberId][$gKey])) {
                    continue;
                }
                if (!$dryRun) {
                    $this->moodle->removeGroupMember((int) $group['id'], (int) $memberId);
                }
                $who = $usernameById[$memberId] ?? "userid {$memberId}";
                $report->add(new SyncAction(
                    tipo: 'remove_group_member',
                    entidad: 'group',
                    clave: "{$gKey}:{$who}",
                    detalle: "Quitar DNI {$who} del grupo '{$group['name']}' en '{$courseShortname}' (ya no está en esa comisión)",
                    aplicado: !$dryRun,
                ));
            }
        }
    }

    /**
     * @return array{0: ?int, 1: string} [courseId (null en vista previa si se va a crear), shortname]
     */
    private function resolveCourse(AulaDestino $aula, bool $dryRun, SyncReport $report, string $organizeSubcategories): array
    {
        $courseShortname = $aula->shortname;

        if ($aula->destinoModo === 'existing' && $aula->moodleCourseId !== null) {
            $course = $this->moodle->findCourseById($aula->moodleCourseId);
            if ($course === null) {
                throw new \RuntimeException("Curso existente ID #{$aula->moodleCourseId} no encontrado en Moodle.");
            }
            $report->add(new SyncAction(
                tipo: 'match_course',
                entidad: 'course',
                clave: "course:{$course['id']}",
                detalle: "Usar curso existente #{$course['id']} '{$course['fullname']}' [{$aula->tipoRegla}]",
                aplicado: !$dryRun,
            ));
            return [(int) $course['id'], (string) $course['shortname']];
        }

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
            return [(int) $course['id'], (string) $course['shortname']];
        }

        $courseId = null;
        if (!$dryRun) {
            $created = $this->moodle->createCourse(
                $aula->fullname,
                $aula->shortname,
                $aula->idnumber,
                (int) ($categoryId ?? 1),
            );
            $courseId = (int) $created['id'];
            $courseShortname = (string) $created['shortname'];
        }
        $report->add(new SyncAction(
            tipo: 'create_course',
            entidad: 'course',
            clave: $aula->idnumber,
            detalle: "Crear aula '{$aula->fullname}' en categoría #" . ($categoryId ?? 'nueva') . " [{$aula->tipoRegla}]",
            aplicado: !$dryRun,
        ));
        return [$courseId, $courseShortname];
    }

    /**
     * @param array<string, array<string, mixed>> $guaraniLinks
     */
    private function linkComisionEnGuarani(
        Comision $comision,
        AulaDestino $aula,
        ?int $courseId,
        string $courseShortname,
        ?int $groupId,
        ?string $resolvedGroupName,
        array $guaraniLinks,
        bool $dryRun,
        SyncReport $report
    ): void {
        if (!$this->guarani->registraVinculos()) {
            return;
        }
        $existingLink = $guaraniLinks[$comision->id] ?? null;
        $expectedGroupName = $aula->usarGrupos ? $resolvedGroupName : null;
        $linkMatches = $existingLink !== null
            && $courseId !== null
            && (int) ($existingLink['moodle_course_id'] ?? 0) === $courseId
            // La API REST de Guaraní (recurso /cursos) guarda solo el curso, no el grupo:
            // si el vínculo existente no trae grupo, alcanza con que coincida el curso.
            && (!$aula->usarGrupos
                || ($existingLink['moodle_group_id'] ?? null) === null
                || ($groupId !== null && (int) $existingLink['moodle_group_id'] === $groupId));

        if ($linkMatches) {
            return;
        }

        if (!$dryRun && $courseId !== null) {
            $this->guaraniLinksCache[$comision->id] = $this->guarani->vincularComisionConCursoMoodle(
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

    /**
     * Crea o actualiza el usuario en Moodle.
     *
     * Clave: es la de Guaraní (clave_moodle, ya encriptada) y se escribe directo en mdl_user.password,
     * igual que la página de cambio unificado. El estudiante no cambia su clave en Moodle.
     *  - Al CREAR el usuario se migra siempre. Si todavía no generó clave en Guaraní, se crea igual con
     *    una clave aleatoria sin mail; la página de cambio unificado la actualiza cuando la genere.
     *  - Usuarios que ya existen, según SYNC_PASSWORD_POLICY:
     *      create_only   -> nunca (la mantiene la página de cambio unificado)
     *      on_individual -> en acciones individuales explícitas, para reparar desincronizaciones (por defecto)
     *      always        -> también en corridas masivas (solo escribe si difiere; consulta la clave a Guaraní por persona)
     *
     * @throws \RuntimeException si hay que crearlo y no tiene email válido (Moodle lo exige)
     */
    private function ensureUser(Usuario $usuario, bool $dryRun, SyncReport $report, bool $individual = false): ?int
    {
        $username = $usuario->username();
        $existing = $this->lookupMoodleUser($username);

        if ($existing === null) {
            if (!$usuario->hasValidEmail()) {
                throw new \RuntimeException("{$usuario->apellido}, {$usuario->nombre} no tiene un email válido en SIU-Guaraní: no se puede crear su usuario en Moodle.");
            }
            if ($dryRun) {
                if (isset($this->plannedUsers[$username])) {
                    return null; // ya planificado en esta vista previa
                }
                $this->plannedUsers[$username] = true;
                $report->add(new SyncAction(
                    tipo: 'create_user',
                    entidad: 'user',
                    clave: $username,
                    detalle: "Crear usuario {$usuario->apellido}, {$usuario->nombre} (username={$username}, email={$usuario->email}; la clave de Guaraní se migra al aplicar)",
                    aplicado: false,
                ));
                return null;
            }

            if (!$usuario->hasClaveMoodle()) {
                $usuario = $usuario->withClaveMoodle($this->guarani->getClaveMoodle($usuario->dni));
            }
            $created = $this->moodle->createUser($usuario);
            $userId = (int) $created['id'];
            $this->moodleUserCache[$username] = $created;

            $pwdNote = '; todavía no generó clave en Guaraní: la toma desde el cambio unificado cuando la genere';
            if ($usuario->hasClaveMoodle()) {
                if ($usuario->claveMoodleEsHash()) {
                    $this->moodle->setPasswordHash($userId, (string) $usuario->claveMoodle);
                    $pwdNote = '; clave de Guaraní migrada';
                } else {
                    $pwdNote = '; clave NO migrada (ver error)';
                }
            }
            $report->add(new SyncAction(
                tipo: 'create_user',
                entidad: 'user',
                clave: $username,
                detalle: "Crear usuario {$usuario->apellido}, {$usuario->nombre} (username={$username}, email={$usuario->email}{$pwdNote})",
                aplicado: true,
            ));
            if ($usuario->hasClaveMoodle() && !$usuario->claveMoodleEsHash()) {
                $report->add($this->claveInvalidaError($username));
            }
            return $userId;
        }

        $userId = (int) $existing['id'];

        // Perfil (nombre, apellido, email): nunca toca la clave
        $emailDifiere = $usuario->hasValidEmail()
            && strtolower(trim((string) $existing['email'])) !== strtolower(trim($usuario->email));
        $profileChanged = $existing['firstname'] !== $usuario->nombre
            || $existing['lastname'] !== $usuario->apellido
            || $emailDifiere;

        if ($profileChanged && !isset($this->plannedUsers[$username])) {
            $this->plannedUsers[$username] = true;
            if (!$dryRun) {
                $this->moodle->updateUser($userId, $usuario);
            }
            // Refrescar la cache para no volver a actualizarlo en las siguientes aulas de la misma corrida
            $refreshed = $existing;
            $refreshed['firstname'] = $usuario->nombre;
            $refreshed['lastname'] = $usuario->apellido;
            if ($usuario->hasValidEmail()) {
                $refreshed['email'] = trim($usuario->email);
            }
            $this->moodleUserCache[$username] = $refreshed;
            $report->add(new SyncAction(
                tipo: 'update_user',
                entidad: 'user',
                clave: $username,
                detalle: "Actualizar datos de DNI {$username} ({$usuario->apellido}, {$usuario->nombre})",
                aplicado: !$dryRun,
            ));
        }

        // Clave de un usuario existente, según la política
        $syncPassword = $this->config->passwordPolicy === 'always'
            || ($this->config->passwordPolicy === 'on_individual' && $individual);
        if ($syncPassword && !isset($this->passwordSynced[$username])) {
            $this->passwordSynced[$username] = true;
            if (!$usuario->hasClaveMoodle()) {
                $usuario = $usuario->withClaveMoodle($this->guarani->getClaveMoodle($usuario->dni));
            }
            if (!$usuario->hasClaveMoodle()) {
                return $userId; // todavía no generó clave en Guaraní: no hay nada que sincronizar
            }
            if (!$usuario->claveMoodleEsHash()) {
                $report->add($this->claveInvalidaError($username));
                return $userId;
            }
            if ($dryRun) {
                $report->add(new SyncAction('update_password', 'user', $username, "Sincronizar la clave de DNI {$username} con la de Guaraní (solo se escribe si difiere)", false));
            } elseif ($this->moodle->setPasswordHash($userId, (string) $usuario->claveMoodle)) {
                $report->add(new SyncAction('update_password', 'user', $username, "Clave de DNI {$username} actualizada con la de Guaraní", true));
            }
        }

        return $userId;
    }

    private function claveInvalidaError(string $username): SyncAction
    {
        return $this->errorAction('user', $username, "La clave_moodle de DNI {$username} en Guaraní no tiene formato de clave encriptada: no se escribió en Moodle. Revisar en Guaraní.");
    }

    /** @return array<string, mixed>|null */
    private function lookupMoodleUser(string $username): ?array
    {
        if (!array_key_exists($username, $this->moodleUserCache)) {
            $this->moodleUserCache[$username] = $this->moodle->findUserByUsername($username) ?? false;
        }
        $user = $this->moodleUserCache[$username];
        return $user === false ? null : $user;
    }

    /**
     * Trae en lote los usuarios de Moodle que todavía no están en la cache de la corrida.
     *
     * @param string[] $usernames
     */
    private function prefetchMoodleUsers(array $usernames): void
    {
        $missing = array_values(array_filter(
            array_map('strval', $usernames),
            fn (string $u): bool => !array_key_exists($u, $this->moodleUserCache)
        ));
        if ($missing === []) {
            return;
        }
        $found = $this->moodle->findUsersByUsernames($missing);
        foreach ($missing as $username) {
            $this->moodleUserCache[$username] = $found[$username] ?? false;
        }
    }

    /** @return array<string, array<string, mixed>> */
    private function guaraniLinks(): array
    {
        if ($this->guaraniLinksCache === null) {
            $this->guaraniLinksCache = $this->guarani->getVinculacionesMoodle();
        }
        return $this->guaraniLinksCache;
    }

    /**
     * Ejecuta el trabajo con bloqueo (solo al aplicar) y deja SIEMPRE registro en el log de auditoría,
     * también cuando la ejecución se corta por un error inesperado.
     *
     * @param callable(SyncReport): void $work
     */
    private function execute(SyncReport $report, bool $dryRun, callable $work): SyncReport
    {
        $lock = $dryRun ? null : $this->acquireLock();
        try {
            $work($report);
        } catch (\Throwable $e) {
            $report->add($this->errorAction('ejecucion', $report->alcance, "Ejecución interrumpida: {$e->getMessage()}"));
            $report->appendToAuditLog($this->config->auditLogFile, 'abortado');
            throw $e;
        } finally {
            $this->releaseLock($lock);
        }
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /** @return resource|null */
    private function acquireLock()
    {
        if ($this->config->lockFile === '') {
            return null;
        }
        $dir = dirname($this->config->lockFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $handle = fopen($this->config->lockFile, 'c');
        if ($handle === false) {
            throw new \RuntimeException("No se pudo abrir el archivo de bloqueo {$this->config->lockFile}.");
        }
        if (!flock($handle, LOCK_EX | LOCK_NB)) {
            fclose($handle);
            throw new \RuntimeException('Ya hay otra sincronización aplicando cambios. Esperá a que termine y volvé a intentar.');
        }
        return $handle;
    }

    /** @param resource|null $handle */
    private function releaseLock($handle): void
    {
        if (is_resource($handle)) {
            flock($handle, LOCK_UN);
            fclose($handle);
        }
    }

    private function errorAction(string $entidad, string $clave, string $mensaje): SyncAction
    {
        return new SyncAction(
            tipo: 'error',
            entidad: $entidad,
            clave: $clave,
            detalle: $mensaje,
            aplicado: false,
        );
    }

    /**
     * @param array<string, mixed>|null $globalOverride
     */
    private function organizeMode(?array $globalOverride): string
    {
        return (string) ($globalOverride['organize_subcategories']
            ?? $this->resolver->getRepository()->load()['global_config']['organize_subcategories']
            ?? 'none');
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
        $this->passwordSynced = [];
        $this->moodleUserCache = [];
        $this->guaraniLinksCache = null;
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
