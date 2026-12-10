<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class CicloLectivo
{
    public function __construct(
        public readonly string $id,
        public readonly int $anio,
        public readonly string $periodo,
        public readonly string $nombre,
    ) {
    }

    public function idnumber(): string
    {
        return sprintf('ciclo:%d-%s', $this->anio, strtoupper($this->periodo));
    }
}
