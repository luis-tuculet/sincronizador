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
    ) {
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
