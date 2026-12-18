<?php

declare(strict_types=1);

namespace App\Adapters\Guarani;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

/**
 * Adaptador Mock con datos realistas de SIU-Guaraní 3.22 (UNM) para probar:
 * - Filtros por Período Lectivo, Departamento Académico UNM y Carrera
 * - Materias transversales unificadas (Análisis Matemático I; Matemáticas Economía+Comunicación+Abogacía)
 * - Materias de nombre igual sin unificar (Estadística en Administración y Trabajo Social) para probar Semáforo Amarillo
 * - Múltiples comisiones como grupos dentro de 1 aula (Algoritmos y Programación)
 * - Altas de usuarios por DNI en username y bajas (suspensión de matrícula)
 */
final class GuaraniMockAdapter implements GuaraniAdapterInterface
{
    /** @var array<string, array<string, mixed>> */
    private array $links = [];

    public function __construct(private readonly ?string $linksFile = null)
    {
        $this->links = $this->loadLinks();
    }

    public function getName(): string
    {
        return 'SIU-Guaraní 3.22 (UNM - entorno local)';
    }

    public function getDetectedVersion(): string
    {
        return 'SIU-Guaraní 3.22';
    }

    public function getCiclosLectivos(): array
    {
        return [
            new CicloLectivo('2026-1C', 2026, '1C', '1° Cuatrimestre'),
            new CicloLectivo('2026-2C', 2026, '2C', '2° Cuatrimestre'),
            new CicloLectivo('2026-ANUAL', 2026, 'ANUAL', '1° Anual'),
            new CicloLectivo('2025-2C', 2025, '2C', '2° Cuatrimestre'),
        ];
    }

    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array
    {
        $materias = [
            // Departamento de Ciencias Aplicadas y Tecnología (DCAYT)
            new Materia('M101', 'ING-AM1', 'Análisis Matemático I', 'ING-ELEC', 'Ingeniería en Electrónica', 'DCAYT', 'Ciencias Aplicadas y Tecnología'),
            new Materia('M201', 'AMB-AM1', 'Análisis Matemático I', 'LIC-AMB', 'Licenciatura en Gestión Ambiental', 'DCAYT', 'Ciencias Aplicadas y Tecnología'),
            new Materia('M102', 'ING-ALG', 'Algoritmos y Programación', 'ING-ELEC', 'Ingeniería en Electrónica', 'DCAYT', 'Ciencias Aplicadas y Tecnología'),
            new Materia('M103', 'ING-SOP', 'Sistemas Operativos', 'ING-ELEC', 'Ingeniería en Electrónica', 'DCAYT', 'Ciencias Aplicadas y Tecnología'),

            // Departamento de Ciencias Económicas y Jurídicas (DCEYJ)
            new Materia('M301', 'ECO-MAT1', 'Matemáticas 1', 'LIC-ECO', 'Licenciatura en Economía', 'DCEYJ', 'Ciencias Económicas y Jurídicas'),
            new Materia('M501', 'ABO-MAT', 'Matemáticas', 'ABO', 'Abogacía', 'DCEYJ', 'Ciencias Económicas y Jurídicas'),
            new Materia('M601', 'ADM-EST', 'Estadística', 'LIC-ADM', 'Licenciatura en Administración', 'DCEYJ', 'Ciencias Económicas y Jurídicas'),

            // Departamento de Humanidades y Ciencias Sociales (DHYCS)
            new Materia('M401', 'COM-MAT', 'Matemáticas', 'LIC-COM', 'Licenciatura en Comunicación', 'DHYCS', 'Humanidades y Ciencias Sociales'),
            new Materia('M701', 'TSO-EST', 'Estadística', 'LIC-TSO', 'Licenciatura en Trabajo Social', 'DHYCS', 'Humanidades y Ciencias Sociales'),
        ];

        if ($carreraCodigo !== null && $carreraCodigo !== '') {
            return array_values(array_filter(
                $materias,
                static fn (Materia $m): bool => $m->carreraCodigo === $carreraCodigo
            ));
        }

        return $materias;
    }

    public function getComisiones(?string $cicloId = null, ?string $materiaId = null): array
    {
        $comisiones = [
            new Comision('C-AM1-ING-A', 'ING-A', 'Comisión ING-A (Mañana)', 'M101', '2026-1C', 'Mañana'),
            new Comision('C-AM1-AMB-A', 'AMB-A', 'Comisión AMB-A (Tarde)', 'M201', '2026-1C', 'Tarde'),
            new Comision('C-ECO-MAT1-A', 'ECO-A', 'Economía - Com. A (Mañana)', 'M301', '2026-1C', 'Mañana'),
            new Comision('C-ECO-MAT1-B', 'ECO-B', 'Economía - Com. B (Noche)', 'M301', '2026-1C', 'Noche'),
            new Comision('C-COM-MAT-A', 'COM-A', 'Comunicación - Com. A (Tarde)', 'M401', '2026-1C', 'Tarde'),
            new Comision('C-ABO-MAT-A', 'ABO-A', 'Abogacía - Com. A (Mañana)', 'M501', '2026-1C', 'Mañana'),
            new Comision('C-ABO-MAT-B', 'ABO-B', 'Abogacía - Com. B (Noche)', 'M501', '2026-1C', 'Noche'),
            new Comision('C-ALG-01', 'COM-01', 'Comisión 01 (Mañana)', 'M102', '2026-1C', 'Mañana'),
            new Comision('C-ALG-02', 'COM-02', 'Comisión 02 (Tarde)', 'M102', '2026-1C', 'Tarde'),
            new Comision('C-ALG-03', 'COM-03', 'Comisión 03 (Noche)', 'M102', '2026-1C', 'Noche'),
            new Comision('C-SOP-01', 'COM-01', 'Comisión Única (Noche)', 'M103', '2026-1C', 'Noche'),
            // Dos materias con mismo nombre ("Estadística") sin unificar aún -> dispara alerta amarilla preventiva
            new Comision('C-ADM-EST-A', 'ADM-A', 'Administración - Com. A (Mañana)', 'M601', '2026-1C', 'Mañana'),
            new Comision('C-TSO-EST-A', 'TSO-A', 'Trabajo Social - Com. A (Tarde)', 'M701', '2026-1C', 'Tarde'),
        ];

        return array_values(array_filter($comisiones, static function (Comision $c) use ($cicloId, $materiaId): bool {
            if ($cicloId !== null && $cicloId !== '' && $c->cicloLectivoId !== $cicloId) {
                return false;
            }
            if ($materiaId !== null && $materiaId !== '' && $c->materiaId !== $materiaId) {
                return false;
            }
            return true;
        }));
    }

    public function getUsuariosPorComision(string $comisionId): array
    {
        $map = [
            'C-AM1-ING-A' => [
                new Usuario('25111222', 'Laura', 'Fernández', 'lfernandez@unm.edu.ar', 'teacher', true),
                new Usuario('40100200', 'Martín', 'Gómez', 'mgomez@estudiantes.unm.edu.ar', 'student', true),
                new Usuario('41200300', 'Sofía', 'Peralta', 'speralta@estudiantes.unm.edu.ar', 'student', false), // Baja -> suspender
            ],
            'C-AM1-AMB-A' => [
                new Usuario('25111222', 'Laura', 'Fernández', 'lfernandez@unm.edu.ar', 'teacher', true),
                new Usuario('42300400', 'Julián', 'Ríos', 'jrios@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ECO-MAT1-A' => [
                new Usuario('24777888', 'Marcela', 'Quiroga', 'mquiroga@unm.edu.ar', 'teacher', true),
                new Usuario('40888101', 'Tomás', 'Herrera', 'therrera@estudiantes.unm.edu.ar', 'student', true),
                new Usuario('41999202', 'Agustina', 'Paz', 'apaz@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ECO-MAT1-B' => [
                new Usuario('24777888', 'Marcela', 'Quiroga', 'mquiroga@unm.edu.ar', 'teacher', true),
                new Usuario('42111303', 'Nicolás', 'Sánchez', 'nsanchez@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-COM-MAT-A' => [
                new Usuario('26333444', 'Federico', 'Ledesma', 'fledesma@unm.edu.ar', 'nonediting_teacher', true),
                new Usuario('43222404', 'Lucía', 'Morales', 'lmorales@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ABO-MAT-A' => [
                new Usuario('24777888', 'Marcela', 'Quiroga', 'mquiroga@unm.edu.ar', 'teacher', true),
                new Usuario('44333505', 'Franco', 'Medina', 'fmedina@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ABO-MAT-B' => [
                new Usuario('26333444', 'Federico', 'Ledesma', 'fledesma@unm.edu.ar', 'nonediting_teacher', true),
                new Usuario('45444606', 'Malena', 'Vega', 'mvega@estudiantes.unm.edu.ar', 'student', false),
            ],
            'C-ALG-01' => [
                new Usuario('28999111', 'Carlos', 'Méndez', 'cmendez@unm.edu.ar', 'teacher', true),
                new Usuario('40100200', 'Martín', 'Gómez', 'mgomez@estudiantes.unm.edu.ar', 'student', true),
                new Usuario('43400500', 'Camila', 'Sosa', 'csosa@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ALG-02' => [
                new Usuario('29888222', 'Ana', 'Villalba', 'avillalba@unm.edu.ar', 'nonediting_teacher', true),
                new Usuario('44500600', 'Lucas', 'Benítez', 'lbenitez@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ALG-03' => [
                new Usuario('28999111', 'Carlos', 'Méndez', 'cmendez@unm.edu.ar', 'teacher', true),
                new Usuario('45600700', 'Valentina', 'Acosta', 'vacosta@estudiantes.unm.edu.ar', 'student', false),
            ],
            'C-SOP-01' => [
                new Usuario('27555444', 'Diego', 'Navarro', 'dnavarro@unm.edu.ar', 'teacher', true),
                new Usuario('43400500', 'Camila', 'Sosa', 'csosa@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-ADM-EST-A' => [
                new Usuario('23666777', 'Silvia', 'Romero', 'sromero@unm.edu.ar', 'teacher', true),
                new Usuario('46100808', 'Bautista', 'Castro', 'bcastro@estudiantes.unm.edu.ar', 'student', true),
            ],
            'C-TSO-EST-A' => [
                new Usuario('23666777', 'Silvia', 'Romero', 'sromero@unm.edu.ar', 'teacher', true),
                new Usuario('46200909', 'Candela', 'Silva', 'csilva@estudiantes.unm.edu.ar', 'student', true),
            ],
        ];

        $rows = $map[$comisionId] ?? [];
        // Simula la lectura de negocio.mdp_personas.clave_moodle por persona
        return array_map(static fn (Usuario $u): Usuario => new Usuario(
            dni: $u->dni,
            nombre: $u->nombre,
            apellido: $u->apellido,
            email: $u->email,
            rol: $u->rol,
            activo: $u->activo,
            claveMoodle: self::fakeHash($u->username()),
        ), $rows);
    }

    public function getUsuarioPorDni(string $dni): ?Usuario
    {
        $target = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $dni));
        foreach ($this->getComisiones() as $com) {
            foreach ($this->getUsuariosPorComision($com->id) as $user) {
                if ($user->username() === $target) {
                    return $user;
                }
            }
        }
        return null;
    }

    public function getClaveMoodle(string $dni): ?string
    {
        $username = strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', $dni));
        return $username !== '' ? self::fakeHash($username) : null;
    }

    /** Simula negocio.mdp_personas.clave_moodle: viene encriptada (formato bcrypt), no es una clave real. */
    private static function fakeHash(string $username): string
    {
        return '$2y$10$' . substr(str_repeat(hash('sha256', 'demo-' . $username), 2), 0, 53);
    }

    public function registraVinculos(): bool
    {
        return true;
    }

    public function getVinculacionesMoodle(?string $cicloId = null): array
    {
        if ($cicloId === null || $cicloId === '') {
            return $this->links;
        }
        $comIds = [];
        foreach ($this->getComisiones($cicloId) as $c) {
            $comIds[$c->id] = true;
        }
        return array_filter(
            $this->links,
            static fn (array $row, string $comId): bool => isset($comIds[$comId]),
            ARRAY_FILTER_USE_BOTH
        );
    }

    public function vincularComisionConCursoMoodle(
        string $comisionId,
        int $moodleCourseId,
        string $moodleCourseShortname,
        ?int $moodleGroupId = null,
        ?string $moodleGroupName = null
    ): array {
        $record = [
            'comision_id' => $comisionId,
            'moodle_course_id' => $moodleCourseId,
            'moodle_course_shortname' => $moodleCourseShortname,
            'moodle_group_id' => $moodleGroupId,
            'moodle_group_name' => $moodleGroupName,
            'synced_at' => date('c'),
        ];
        $this->links[$comisionId] = $record;
        $this->saveLinks();
        return $record;
    }

    public function resetLinks(): void
    {
        $this->links = [];
        $this->saveLinks();
    }

    /** @return array<string, array<string, mixed>> */
    private function loadLinks(): array
    {
        if ($this->linksFile === null || !is_file($this->linksFile)) {
            return [];
        }
        $raw = file_get_contents($this->linksFile);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : [];
    }

    private function saveLinks(): void
    {
        if ($this->linksFile === null) {
            return;
        }
        $dir = dirname($this->linksFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents(
            $this->linksFile,
            json_encode($this->links, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . PHP_EOL,
            LOCK_EX
        );
    }
}
