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
}
