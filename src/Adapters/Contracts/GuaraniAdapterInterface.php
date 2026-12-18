<?php

declare(strict_types=1);

namespace App\Adapters\Contracts;

use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

interface GuaraniAdapterInterface
{
    public function getName(): string;

    public function getDetectedVersion(): string;

    /** @return CicloLectivo[] */
    public function getCiclosLectivos(): array;

    /** @return Materia[] */
    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array;

    /** @return Comision[] */
    public function getComisiones(?string $cicloId = null, ?string $materiaId = null): array;

    /**
     * Devuelve docentes y estudiantes (activos e inactivos/bajas) de una comisión.
     * @return Usuario[]
     */
    public function getUsuariosPorComision(string $comisionId): array;

    public function getUsuarioPorDni(string $dni): ?Usuario;

    /**
     * Devuelve negocio.mdp_personas.clave_moodle de una persona.
     * El motor la pide solo cuando la necesita (alta de usuario o sincronización de clave),
     * para no hacer una consulta por persona en cada listado de comisión.
     */
    public function getClaveMoodle(string $dni): ?string;

    /**
     * Indica si se pueden registrar vínculos comisión ↔ aula en Guaraní (en REST: si hay GUARANI_PLATAFORMA_ID).
     * Si es false, el motor no intenta registrarlos.
     */
    public function registraVinculos(): bool;

    /**
     * Devuelve las vinculaciones Comisión -> Curso/Grupo de Campus Virtual ya registradas en SIU-Guaraní.
     *
     * @return array<string, array{
     *   comision_id:string,
     *   moodle_course_id:int,
     *   moodle_course_shortname:string,
     *   moodle_group_id:?int,
     *   moodle_group_name:?string,
     *   synced_at:string
     * }> Indexado por comision_id
     */
    public function getVinculacionesMoodle(?string $cicloId = null): array;

    /**
     * Persiste en SIU-Guaraní (Plataforma Virtual / int_pv_cursos) la relación entre una comisión
     * y el curso (y grupo opcional) de Moodle/Campus Virtual para mantener coherencia bidireccional.
     *
     * @return array{
     *   comision_id:string,
     *   moodle_course_id:int,
     *   moodle_course_shortname:string,
     *   moodle_group_id:?int,
     *   moodle_group_name:?string,
     *   synced_at:string
     * }
     */
    public function vincularComisionConCursoMoodle(
        string $comisionId,
        int $moodleCourseId,
        string $moodleCourseShortname,
        ?int $moodleGroupId = null,
        ?string $moodleGroupName = null
    ): array;
}
