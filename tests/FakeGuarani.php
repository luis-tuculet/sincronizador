<?php

declare(strict_types=1);

namespace Tests;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

/**
 * Guaraní en memoria, controlable desde cada test (a diferencia de GuaraniMockAdapter, que tiene datos fijos de demo).
 */
final class FakeGuarani implements GuaraniAdapterInterface
{
    public const CICLO = '2026-1C';

    /** @var Materia[] */
    public array $materias = [];

    /** @var Comision[] */
    public array $comisiones = [];

    /** @var array<string, Usuario[]> Inscriptos por id de comisión */
    public array $padron = [];

    /** @var array<string, bool> Comisiones cuya lectura de inscriptos falla (simula error de la API) */
    public array $comisionesQueFallan = [];

    /** @var array<string, ?string> clave_moodle (encriptada) por DNI; si no está, se usa self::hash($dni) */
    public array $claves = [];

    public int $clavesConsultadas = 0;

    /** @var array<string, array<string, mixed>> */
    public array $links = [];

    public function getName(): string
    {
        return 'Guaraní de tests';
    }

    public function getDetectedVersion(): string
    {
        return 'test';
    }

    public function getCiclosLectivos(): array
    {
        return [new CicloLectivo(self::CICLO, 2026, '1C', '1° Cuatrimestre')];
    }

    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array
    {
        return $this->materias;
    }

    public function getComisiones(?string $cicloId = null, ?string $materiaId = null): array
    {
        return array_values(array_filter(
            $this->comisiones,
            static fn (Comision $c): bool => $materiaId === null || $materiaId === '' || $c->materiaId === $materiaId
        ));
    }

    public function getUsuariosPorComision(string $comisionId): array
    {
        if (isset($this->comisionesQueFallan[$comisionId])) {
            throw new \RuntimeException("HTTP 500 simulado en /comisiones/{$comisionId}/alumnos");
        }
        return $this->padron[$comisionId] ?? [];
    }

    public function getUsuarioPorDni(string $dni): ?Usuario
    {
        foreach ($this->padron as $usuarios) {
            foreach ($usuarios as $u) {
                if ($u->username() === strtolower($dni)) {
                    return $u;
                }
            }
        }
        return null;
    }

    public function getClaveMoodle(string $dni): ?string
    {
        $this->clavesConsultadas++;
        return array_key_exists($dni, $this->claves) ? $this->claves[$dni] : self::hash($dni);
    }

    /** Clave encriptada de prueba con formato bcrypt (no es una clave real). */
    public static function hash(string $semilla): string
    {
        return '$2y$10$' . substr(str_repeat(hash('sha256', $semilla), 2), 0, 53);
    }

    public function registraVinculos(): bool
    {
        return true;
    }

    public function getVinculacionesMoodle(?string $cicloId = null): array
    {
        return $this->links;
    }

    public function vincularComisionConCursoMoodle(
        string $comisionId,
        int $moodleCourseId,
        string $moodleCourseShortname,
        ?int $moodleGroupId = null,
        ?string $moodleGroupName = null
    ): array {
        return $this->links[$comisionId] = [
            'comision_id' => $comisionId,
            'moodle_course_id' => $moodleCourseId,
            'moodle_course_shortname' => $moodleCourseShortname,
            'moodle_group_id' => $moodleGroupId,
            'moodle_group_name' => $moodleGroupName,
            'synced_at' => date('c'),
        ];
    }

    // ---------------------------------------------------------------- Ayudas para armar escenarios

    public function addMateria(string $id, string $codigo, string $nombre): void
    {
        $this->materias[] = new Materia($id, $codigo, $nombre, 'CAR', 'Carrera de prueba');
    }

    /** @param Usuario[] $usuarios */
    public function addComision(string $id, string $codigo, string $materiaId, array $usuarios): void
    {
        $this->comisiones[] = new Comision($id, $codigo, "Comisión {$codigo}", $materiaId, self::CICLO);
        $this->padron[$id] = $usuarios;
    }

    /** Reemplaza los datos de una persona en todas las comisiones donde figura. */
    public function replaceUsuario(string $dni, ?Usuario $nuevo, ?string $soloComision = null): void
    {
        foreach ($this->padron as $comId => $usuarios) {
            if ($soloComision !== null && $comId !== $soloComision) {
                continue;
            }
            $out = [];
            foreach ($usuarios as $u) {
                if ($u->dni === $dni) {
                    if ($nuevo !== null) {
                        $out[] = $nuevo;
                    }
                    continue;
                }
                $out[] = $u;
            }
            $this->padron[$comId] = $out;
        }
    }
}
