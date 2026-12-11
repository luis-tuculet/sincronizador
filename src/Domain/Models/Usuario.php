<?php

declare(strict_types=1);

namespace App\Domain\Models;

final class Usuario
{
    public function __construct(
        public readonly string $dni,
        public readonly string $nombre,
        public readonly string $apellido,
        public readonly string $email,
        public readonly string $rol = 'student', // student | teacher | nonediting_teacher
        public readonly bool $activo = true,
        public readonly ?string $claveMoodle = null, // Proviene de negocio.mdp_personas.clave_moodle
    ) {
    }

    /**
     * Regla institucional: DNI normalizado como username en Moodle 5.x.
     */
    public function username(): string
    {
        return strtolower((string) preg_replace('/[^a-zA-Z0-9]/', '', trim($this->dni)));
    }

    public function idnumber(): string
    {
        return 'dni:' . $this->username();
    }

    public function hasClaveMoodle(): bool
    {
        return $this->claveMoodle !== null && trim($this->claveMoodle) !== '';
    }

    /**
     * Huella no reversible (SHA-256) para detectar cambios de clave_moodle sin exponer ni loguear la contraseña.
     */
    public function claveMoodleFingerprint(): ?string
    {
        if (!$this->hasClaveMoodle()) {
            return null;
        }
        return hash('sha256', (string) $this->claveMoodle);
    }
}
