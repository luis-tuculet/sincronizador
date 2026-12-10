<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class Comision
{
    public function __construct(
        public readonly string $id,
        public readonly string $codigo,
        public readonly string $nombre,
        public readonly string $materiaId,
        public readonly string $cicloLectivoId,
        public readonly string $turno = '',
    ) {
    }

    public function groupIdnumber(): string
    {
        return 'grupo:' . $this->id;
    }
}
