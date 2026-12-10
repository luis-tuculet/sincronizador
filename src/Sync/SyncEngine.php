<?php

declare(strict_types=1);

namespace App\Sync;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Config\Config;
use App\Domain\Mapping\MappingResolver;
use App\Domain\Models\AulaDestino;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Usuario;

final class SyncEngine
{
    public function __construct(
        private readonly Config $config,
        private readonly GuaraniAdapterInterface $guarani,
        private readonly MoodleAdapterInterface $moodle,
        private readonly MappingResolver $resolver,
    ) {
    }

    /** @return AulaDestino[] */
    public function previewAulas(string $cicloId): array
    {
        $ciclo = $this->findCicloOrFail($cicloId);
        $materias = $this->guarani->getMaterias($ciclo->id);
        $comisiones = $this->guarani->getComisiones($ciclo->id);
        return $this->resolver->resolve($ciclo, $materias, $comisiones);
    }

    /**
     * Acción MASIVA: sincroniza todas las aulas, grupos, usuarios y bajas de un ciclo lectivo.
     */
    public function syncCiclo(string $cicloId, bool $dryRun = true): SyncReport
    {
        $aulas = $this->previewAulas($cicloId);
        $report = $this->newReport("Ciclo masivo: {$cicloId}", $dryRun);

        foreach ($aulas as $aula) {
            $this->processAula($aula, $dryRun, $report);
        }

        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    /**
     * Acción INDIVIDUAL por aula (incluyendo aulas agrupadas inter-carrera o multi-comisión).
     */
    public function syncAula(string $cicloId, string $aulaIdnumber, bool $dryRun = true): SyncReport
    {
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
     * Acción INDIVIDUAL por usuario (DNI en username): crea o actualiza sus datos en Moodle.
     */
    public function syncUsuario(string $dni, bool $dryRun = true): SyncReport
    {
        $usuario = $this->guarani->getUsuarioPorDni($dni);
        if ($usuario === null) {
            throw new \RuntimeException("No se encontró ningún usuario en SIU-Guaraní con DNI '{$dni}'.");
        }

        $report = $this->newReport("Usuario individual: DNI {$usuario->username()}", $dryRun);
        $this->ensureUser($usuario, $dryRun, $report);
        $report->appendToAuditLog($this->config->auditLogFile);
        return $report;
    }

    private function processAula(AulaDestino $aula, bool $dryRun, SyncReport $report, ?string $onlyComisionId = null): void
    {
        // 1. Categoría (Ciclo Lectivo)
        $category = $this->moodle->findCategoryByIdnumber($aula->categoriaIdnumber);
        $categoryId = $category['id'] ?? null;
        if ($category === null) {
            if (!$dryRun) {
                $created = $this->moodle->createCategory($aula->categoriaNombre, $aula->categoriaIdnumber);
                $categoryId = $created['id'];
            }
            $report->add(new SyncAction(
                tipo: 'create_category',
                entidad: 'category',
                clave: $aula->categoriaIdnumber,
                detalle: "Crear categoría '{$aula->categoriaNombre}'",
                aplicado: !$dryRun,
            ));
        }

        // 2. Curso / Aula en Moodle
        $course = $this->moodle->findCourseByIdnumber($aula->idnumber);
        $courseId = $course['id'] ?? null;
        if ($course === null) {
            if (!$dryRun) {
                $created = $this->moodle->createCourse(
                    $aula->fullname,
                    $aula->shortname,
                    $aula->idnumber,
                    (int) ($categoryId ?? 1),
                );
                $courseId = $created['id'];
            }
            $report->add(new SyncAction(
                tipo: 'create_course',
                entidad: 'course',
                clave: $aula->idnumber,
                detalle: "Crear aula '{$aula->fullname}' [{$aula->tipoRegla}]",
                aplicado: !$dryRun,
            ));
        }

        $enrolledByUsername = $courseId !== null ? $this->moodle->getEnrolledUsers($courseId) : [];
        $groupsByIdnumber = ($courseId !== null && $aula->usarGrupos) ? $this->moodle->getCourseGroups($courseId) : [];

        // 3. Comisiones -> Grupos + Usuarios + Matriculaciones + Bajas (Suspensión)
        foreach ($aula->comisiones as $comision) {
            if ($onlyComisionId !== null && $comision->id !== $onlyComisionId) {
                continue;
            }

            $groupId = null;
            if ($aula->usarGrupos) {
                $groupKey = $comision->groupIdnumber();
                if (!isset($groupsByIdnumber[$groupKey])) {
                    if (!$dryRun && $courseId !== null) {
                        $createdGroup = $this->moodle->createGroup($courseId, $comision->nombre, $groupKey);
                        $groupId = $createdGroup['id'];
                        $groupsByIdnumber[$groupKey] = [
                            'id' => $groupId,
                            'name' => $comision->nombre,
                            'idnumber' => $groupKey,
                            'members' => [],
                        ];
                    }
                    $report->add(new SyncAction(
                        tipo: 'create_group',
                        entidad: 'group',
                        clave: $groupKey,
                        detalle: "Crear grupo '{$comision->nombre}' en aula '{$aula->shortname}'",
                        aplicado: !$dryRun,
                    ));
                } else {
                    $groupId = $groupsByIdnumber[$groupKey]['id'];
                }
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
                        $report->add(new SyncAction(
                            tipo: 'suspend_enrolment',
                            entidad: 'enrolment',
                            clave: "{$aula->shortname}:{$username}",
                            detalle: "Suspender matrícula de {$usuario->apellido}, {$usuario->nombre} (DNI {$username}) en '{$aula->shortname}'",
                            aplicado: !$dryRun,
                        ));
                    } else {
                        $report->add(new SyncAction(
                            tipo: 'noop',
                            entidad: 'enrolment',
                            clave: "{$aula->shortname}:{$username}",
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
                        'suspended' => false,
                        'roleids' => [$roleId],
                    ];
                    $report->add(new SyncAction(
                        tipo: 'enrol_user',
                        entidad: 'enrolment',
                        clave: "{$aula->shortname}:{$username}",
                        detalle: "Matricular a {$usuario->apellido}, {$usuario->nombre} (DNI {$username}, rol {$usuario->rol}) en '{$aula->shortname}'",
                        aplicado: !$dryRun,
                    ));
                }

                // Membresía de grupo si el aula usa grupos por comisión
                if ($aula->usarGrupos) {
                    $groupKey = $comision->groupIdnumber();
                    $members = $groupsByIdnumber[$groupKey]['members'] ?? [];
                    $alreadyInGroup = $moodleUserId !== null && in_array($moodleUserId, $members, true);
                    if (!$alreadyInGroup) {
                        if (!$dryRun && $groupId !== null && $moodleUserId !== null) {
                            $this->moodle->addGroupMember($groupId, $moodleUserId);
                            $groupsByIdnumber[$groupKey]['members'][] = $moodleUserId;
                        }
                        $report->add(new SyncAction(
                            tipo: 'add_group_member',
                            entidad: 'group',
                            clave: "{$groupKey}:{$username}",
                            detalle: "Asignar DNI {$username} al grupo '{$comision->nombre}'",
                            aplicado: !$dryRun,
                        ));
                    }
                }
            }
        }
    }

    private function ensureUser(Usuario $usuario, bool $dryRun, SyncReport $report): ?int
    {
        $username = $usuario->username();
        $existing = $this->moodle->findUserByUsername($username);

        if ($existing === null) {
            $userId = null;
            if (!$dryRun) {
                $created = $this->moodle->createUser($usuario);
                $userId = $created['id'];
            }
            $report->add(new SyncAction(
                tipo: 'create_user',
                entidad: 'user',
                clave: $username,
                detalle: "Crear usuario {$usuario->apellido}, {$usuario->nombre} (username={$username}, email={$usuario->email})",
                aplicado: !$dryRun,
            ));
            return $userId;
        }

        $changed = $existing['firstname'] !== $usuario->nombre
            || $existing['lastname'] !== $usuario->apellido
            || strtolower($existing['email']) !== strtolower($usuario->email);

        if ($changed) {
            if (!$dryRun) {
                $this->moodle->updateUser($existing['id'], $usuario);
            }
            $report->add(new SyncAction(
                tipo: 'update_user',
                entidad: 'user',
                clave: $username,
                detalle: "Actualizar datos de usuario DNI {$username} ({$usuario->apellido}, {$usuario->nombre})",
                aplicado: !$dryRun,
            ));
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
