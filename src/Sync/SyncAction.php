<?php

declare(strict_types=1);

namespace App\Sync;

final class SyncAction
{
    public function __construct(
        public readonly string $tipo,    // create_category | create_course | match_course | create_group | create_user | update_user | update_password | enrol_user | unassign_role | unenrol_user | suspend_enrolment | add_group_member | remove_group_member | link_guarani | noop | error
        public readonly string $entidad, // category | course | group | user | enrolment | guarani_link | aula | comision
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
