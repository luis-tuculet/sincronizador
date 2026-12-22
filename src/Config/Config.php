<?php

declare(strict_types=1);

namespace App\Config;

final class Config
{
    public function __construct(
        public readonly string $projectRoot,
        public readonly string $adapterMode,
        public readonly string $guaraniApiUrl,
        public readonly string $guaraniApiUser,
        public readonly string $guaraniApiPassword,
        public readonly int $guaraniTimeout,
        public readonly string $moodleUrl,
        public readonly string $moodleWsToken,
        public readonly int $moodleTimeout,
        public readonly int $moodleRoleStudent,
        public readonly int $moodleRoleTeacher,
        public readonly int $moodleRoleNonEditingTeacher,
        public readonly string $moodleDefaultAuth,
        public readonly string $mappingsFile,
        public readonly string $auditLogFile,
        public readonly bool $defaultDryRun,
        /** create_only | on_individual | always (ver .env.example) */
        public readonly string $passwordPolicy = 'on_individual',
        /** Archivo de bloqueo para impedir dos ejecuciones "apply" simultáneas ('' = sin bloqueo) */
        public readonly string $lockFile = '',
        /** Conexión PDO a la base de Moodle, solo para escribir mdl_user.password (como la página de cambio unificado) */
        public readonly string $moodleDbDsn = '',
        public readonly string $moodleDbUser = '',
        public readonly string $moodleDbPassword = '',
        public readonly string $moodleDbPrefix = 'mdl_',
        /**
         * Tope de seguridad: si en un aula habría que desmatricular más de este % de los matriculados
         * (y al menos 5 personas), no se desmatricula a nadie en esa aula y se informa como error para revisar.
         */
        public readonly int $maxBajasPorcentaje = 50,
        /** digest | basic (la API REST de Guaraní 3.22 usa digest por defecto, ver servidor.ini) */
        public readonly string $guaraniAuth = 'digest',
        /** ID de la plataforma "Moodle" en Guaraní (recurso /cursos). 0 = no registrar vínculos en Guaraní */
        public readonly int $guaraniPlataformaId = 0,
        /** Estados de /inscripciones que cuentan como inscripción vigente (A = aceptada, P = pendiente) */
        public readonly array $guaraniEstadosActivos = ['A'],
        /** Responsabilidades docentes (texto, sin distinguir mayúsculas) que van como profesor sin permiso de edición */
        public readonly array $guaraniResponsabilidadesNoEditor = [],
        /** Registros por página al listar /comisiones y /cursos */
        public readonly int $guaraniPageSize = 200,
        /** Resolver la carrera de cada materia con /planes-versiones (una llamada por versión de plan: lento) */
        public readonly bool $guaraniResolverCarreras = false,
        /** Conexión PDO de SOLO LECTURA a la base de Guaraní: la API REST no expone mdp_personas.clave_moodle */
        public readonly string $guaraniDbDsn = '',
        public readonly string $guaraniDbUser = '',
        public readonly string $guaraniDbPassword = '',
        /** Consulta que devuelve la clave_moodle de un DNI (parámetro :dni) */
        public readonly string $guaraniDbClaveSql = self::DEFAULT_CLAVE_SQL,
        /** Consulta que devuelve el año académico de un período lectivo (parámetro :periodo) */
        public readonly string $guaraniDbAnioSql = self::DEFAULT_ANIO_SQL,
        /** Consulta que devuelve el id de persona de un DNI (parámetro :dni), para acciones individuales */
        public readonly string $guaraniDbPersonaSql = self::DEFAULT_PERSONA_SQL,
    ) {
    }

    public const DEFAULT_CLAVE_SQL = 'SELECT p.clave_moodle FROM negocio.mdp_personas p '
        . 'JOIN negocio.mdp_personas_documentos d ON d.documento = p.documento_principal '
        . 'WHERE d.nro_documento = :dni';

    /** Guaraní 3: el período lectivo cuelga de un período (sga_periodos) que tiene el año académico */
    public const DEFAULT_ANIO_SQL = 'SELECT p.anio_academico FROM negocio.sga_periodos_lectivos pl '
        . 'JOIN negocio.sga_periodos p ON p.periodo = pl.periodo '
        . 'WHERE pl.periodo_lectivo = :periodo';

    /** Mismas columnas que la consulta de la clave (no hace falta otro permiso) */
    public const DEFAULT_PERSONA_SQL = 'SELECT p.persona FROM negocio.mdp_personas p '
        . 'JOIN negocio.mdp_personas_documentos d ON d.documento = p.documento_principal '
        . 'WHERE d.nro_documento = :dni';

    /** @return string[] */
    private static function csv(string $value): array
    {
        return array_values(array_filter(array_map('trim', explode(',', $value)), static fn (string $v): bool => $v !== ''));
    }

    /** @return int[] Roles que administra el sincronizador (el resto de los roles del curso no se tocan) */
    public function managedRoleIds(): array
    {
        return array_values(array_unique([
            $this->moodleRoleStudent,
            $this->moodleRoleTeacher,
            $this->moodleRoleNonEditingTeacher,
        ]));
    }

    public static function fromEnv(string $projectRoot): self
    {
        $env = static fn (string $key, string $default = ''): string =>
            (string) ($_ENV[$key] ?? (getenv($key) !== false ? getenv($key) : $default));

        $resolvePath = static function (string $path) use ($projectRoot): string {
            if (preg_match('/^[A-Za-z]:[\\\\\\/]|^\//', $path) === 1) {
                return $path;
            }
            return rtrim($projectRoot, '\\/') . DIRECTORY_SEPARATOR . ltrim($path, '\\/');
        };

        return new self(
            projectRoot: $projectRoot,
            adapterMode: strtolower($env('APP_ADAPTER_MODE', 'mock')),
            guaraniApiUrl: rtrim($env('GUARANI_API_URL', ''), '/'),
            guaraniApiUser: $env('GUARANI_API_USER', ''),
            guaraniApiPassword: $env('GUARANI_API_PASSWORD', ''),
            guaraniTimeout: max(5, (int) $env('GUARANI_API_TIMEOUT', '30')),
            moodleUrl: rtrim($env('MOODLE_URL', ''), '/'),
            moodleWsToken: $env('MOODLE_WS_TOKEN', ''),
            moodleTimeout: max(5, (int) $env('MOODLE_API_TIMEOUT', '30')),
            moodleRoleStudent: (int) $env('MOODLE_ROLE_STUDENT', '5'),
            moodleRoleTeacher: (int) $env('MOODLE_ROLE_TEACHER', '3'),
            moodleRoleNonEditingTeacher: (int) $env('MOODLE_ROLE_NONEDITING_TEACHER', '4'),
            moodleDefaultAuth: $env('MOODLE_DEFAULT_AUTH', 'manual'),
            mappingsFile: $resolvePath($env('MAPPINGS_FILE', 'config/agrupaciones.json')),
            auditLogFile: $resolvePath($env('AUDIT_LOG_FILE', 'storage/logs/sync-audit.jsonl')),
            defaultDryRun: strtolower($env('SYNC_DRY_RUN', 'true')) !== 'false',
            passwordPolicy: in_array(strtolower($env('SYNC_PASSWORD_POLICY', 'on_individual')), ['create_only', 'on_individual', 'always'], true)
                ? strtolower($env('SYNC_PASSWORD_POLICY', 'on_individual'))
                : 'on_individual',
            lockFile: $resolvePath($env('SYNC_LOCK_FILE', 'storage/sync.lock')),
            moodleDbDsn: $env('MOODLE_DB_DSN', ''),
            moodleDbUser: $env('MOODLE_DB_USER', ''),
            moodleDbPassword: $env('MOODLE_DB_PASSWORD', ''),
            moodleDbPrefix: $env('MOODLE_DB_PREFIX', 'mdl_'),
            maxBajasPorcentaje: max(1, min(100, (int) $env('SYNC_MAX_BAJAS_PORCENTAJE', '50'))),
            guaraniAuth: strtolower($env('GUARANI_API_AUTH', 'digest')) === 'basic' ? 'basic' : 'digest',
            guaraniPlataformaId: max(0, (int) $env('GUARANI_PLATAFORMA_ID', '0')),
            guaraniEstadosActivos: array_map('strtoupper', self::csv($env('GUARANI_ESTADOS_INSCRIPCION_ACTIVOS', 'A'))) ?: ['A'],
            guaraniResponsabilidadesNoEditor: array_map('mb_strtolower', self::csv($env('GUARANI_RESPONSABILIDADES_NO_EDITOR', ''))),
            guaraniPageSize: max(20, min(1000, (int) $env('GUARANI_API_PAGE_SIZE', '200'))),
            guaraniResolverCarreras: strtolower($env('GUARANI_RESOLVER_CARRERAS', 'false')) === 'true',
            guaraniDbDsn: $env('GUARANI_DB_DSN', ''),
            guaraniDbUser: $env('GUARANI_DB_USER', ''),
            guaraniDbPassword: $env('GUARANI_DB_PASSWORD', ''),
            guaraniDbClaveSql: trim($env('GUARANI_DB_CLAVE_SQL', '')) !== '' ? $env('GUARANI_DB_CLAVE_SQL') : self::DEFAULT_CLAVE_SQL,
            guaraniDbAnioSql: trim($env('GUARANI_DB_ANIO_SQL', '')) !== '' ? $env('GUARANI_DB_ANIO_SQL') : self::DEFAULT_ANIO_SQL,
            guaraniDbPersonaSql: self::DEFAULT_PERSONA_SQL,
        );
    }

    public function roleIdFor(string $rol): int
    {
        return match ($rol) {
            'teacher' => $this->moodleRoleTeacher,
            'nonediting_teacher' => $this->moodleRoleNonEditingTeacher,
            default => $this->moodleRoleStudent,
        };
    }
}
