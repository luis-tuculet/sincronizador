<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class Materia
{
    public function __construct(
        public readonly string $id,
        public readonly string $codigo,
        public readonly string $nombre,
        public readonly string $carreraCodigo,
        public readonly string $carreraNombre,
        public readonly string $departamentoCodigo = 'GEN',
        public readonly string $departamentoNombre = 'General',
    ) {
    }
}
