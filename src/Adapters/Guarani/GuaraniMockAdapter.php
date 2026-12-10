<?php

declare(strict_types=1);

namespace App\Adapters\Guarani;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

/**
 * Adaptador Mock con datos realistas de SIU-Guaraní 3.22 para probar:
 * - Agrupación de materias de distintas carreras en 1 aula (Análisis Matemático I)
 * - Múltiples comisiones como grupos dentro de 1 aula (Algoritmos y Programación)
 * - Aula individual (Sistemas Operativos)
 * - Altas de usuarios por DNI en username y bajas (suspensión de matrícula)
 */
final class GuaraniMockAdapter implements GuaraniAdapterInterface
{
    public function getName(): string
    {
        return 'SIU-Guaraní 3.22 MOCK (datos locales de prueba)';
    }

    public function getCiclosLectivos(): array
    {
        return [
            new CicloLectivo('2026-1C', 2026, '1C', '2026 - 1° Cuatrimestre'),
            new CicloLectivo('2026-2C', 2026, '2C', '2026 - 2° Cuatrimestre'),
        ];
    }

    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array
    {
        $materias = [
            // Materias de distintas carreras que se agruparán en una única aula
            new Materia('M101', 'ING-AM1', 'Análisis Matemático I', 'ING-ELEC', 'Ingeniería en Electrónica'),
            new Materia('M201', 'AMB-AM1', 'Análisis Matemático I', 'LIC-AMB', 'Licenciatura en Gestión Ambiental'),
            // Materia con varias comisiones mapeadas como grupos en 1 aula
            new Materia('M102', 'ING-ALG', 'Algoritmos y Programación', 'ING-ELEC', 'Ingeniería en Electrónica'),
            // Materia sin regla especial -> aula individual por comisión
            new Materia('M103', 'ING-SOP', 'Sistemas Operativos', 'ING-ELEC', 'Ingeniería en Electrónica'),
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
            new Comision('C-ALG-01', 'COM-01', 'Comisión 01 (Mañana)', 'M102', '2026-1C', 'Mañana'),
            new Comision('C-ALG-02', 'COM-02', 'Comisión 02 (Tarde)', 'M102', '2026-1C', 'Tarde'),
            new Comision('C-ALG-03', 'COM-03', 'Comisión 03 (Noche)', 'M102', '2026-1C', 'Noche'),
            new Comision('C-SOP-01', 'COM-01', 'Comisión Única (Noche)', 'M103', '2026-1C', 'Noche'),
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
                new Usuario('41200300', 'Sofía', 'Peralta', 'speralta@estudiantes.unm.edu.ar', 'student', false), // Baja -> suspender matrícula
            ],
            'C-AM1-AMB-A' => [
                new Usuario('25111222', 'Laura', 'Fernández', 'lfernandez@unm.edu.ar', 'teacher', true),
                new Usuario('42300400', 'Julián', 'Ríos', 'jrios@estudiantes.unm.edu.ar', 'student', true),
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
                new Usuario('45600700', 'Valentina', 'Acosta', 'vacosta@estudiantes.unm.edu.ar', 'student', false), // Baja -> suspender matrícula
            ],
            'C-SOP-01' => [
                new Usuario('27555444', 'Diego', 'Navarro', 'dnavarro@unm.edu.ar', 'teacher', true),
                new Usuario('43400500', 'Camila', 'Sosa', 'csosa@estudiantes.unm.edu.ar', 'student', true),
            ],
        ];

        return $map[$comisionId] ?? [];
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
}
