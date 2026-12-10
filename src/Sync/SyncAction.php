<?php

declare(strict_types=1);

namespace App\Sync;

final class SyncAction
{
    public function __construct(
        public readonly string $tipo,    // create_category | create_course | create_group | create_user | update_user | enrol_user | suspend_enrolment | add_group_member | noop
        public readonly string $entidad, // category | course | group | user | enrolment
        public readonly string $clave,
        public readonly string $detalle,
        public readonly bool $aplicado,
    ) {
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'tipo' => $this->tipo,
            'entidad' => $this->entidad,
            'clave' => $this->clave,
            'detalle' => $this->detalle,
            'aplicado' => $this->aplicado,
        ];
    }
}
