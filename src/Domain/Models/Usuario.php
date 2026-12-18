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

    public function withClaveMoodle(?string $claveMoodle): self
    {
        return new self(
            dni: $this->dni,
            nombre: $this->nombre,
            apellido: $this->apellido,
            email: $this->email,
            rol: $this->rol,
            activo: $this->activo,
            claveMoodle: $claveMoodle,
        );
    }

    public function hasValidEmail(): bool
    {
        return filter_var(trim($this->email), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function hasClaveMoodle(): bool
    {
        return $this->claveMoodle !== null && trim($this->claveMoodle) !== '';
    }

    /**
     * clave_moodle viene YA ENCRIPTADA desde Guaraní (la misma que escribe la página de cambio unificado
     * en mdl_user.password). Se acepta solo si tiene formato de hash que Moodle sabe verificar:
     * crypt moderno ($2y$..., $6$..., etc.) o md5 heredado (32 hex). Así nunca se escribe una clave
     * en texto plano en la base de Moodle.
     */
    public function claveMoodleEsHash(): bool
    {
        if (!$this->hasClaveMoodle()) {
            return false;
        }
        $clave = trim((string) $this->claveMoodle);
        return preg_match('/^\$[0-9a-z]{1,2}\$[^\s]{20,}$/i', $clave) === 1
            || preg_match('/^[a-f0-9]{32}$/i', $clave) === 1;
    }
}
