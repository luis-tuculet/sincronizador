<?php

declare(strict_types=1);

namespace Tests;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Adapters\Moodle\MoodleMockAdapter;
use App\Config\Config;
use App\Domain\Mapping\AgrupacionRepository;
use App\Domain\Mapping\MappingResolver;
use App\Domain\Models\Usuario;
use App\Sync\SyncAction;
use App\Sync\SyncEngine;
use App\Sync\SyncReport;

abstract class TestCase
{
    protected string $tmpDir = '';

    public function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'sincronizador-tests-' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0775, true);
    }

    public function tearDown(): void
    {
        if ($this->tmpDir !== '' && is_dir($this->tmpDir)) {
            $this->removeDir($this->tmpDir);
        }
    }

    // ---------------------------------------------------------------- Fábricas

    /** Moodle simulado vacío (sin cursos, usuarios ni categorías), persistido en el directorio temporal del test. */
    protected function emptyMoodle(string $nombre = 'moodle-state'): MoodleMockAdapter
    {
        $stateFile = $this->tmpDir . DIRECTORY_SEPARATOR . $nombre . '.json';
        file_put_contents($stateFile, json_encode([
            'seq' => ['category' => 0, 'course' => 0, 'user' => 0, 'group' => 0],
            'categories' => [],
            'courses' => [],
            'users' => [],
            'enrolments' => new \stdClass(),
            'groups' => [],
        ]));
        return new MoodleMockAdapter($stateFile);
    }

    /**
     * @param array<string, mixed> $overrides Parámetros de Config a reemplazar (ej. passwordPolicy)
     */
    protected function config(array $overrides = []): Config
    {
        $args = array_merge([
            'projectRoot' => $this->tmpDir,
            'adapterMode' => 'mock',
            'guaraniApiUrl' => '',
            'guaraniApiUser' => '',
            'guaraniApiPassword' => '',
            'guaraniTimeout' => 30,
            'moodleUrl' => '',
            'moodleWsToken' => '',
            'moodleTimeout' => 30,
            'moodleRoleStudent' => 5,
            'moodleRoleTeacher' => 3,
            'moodleRoleNonEditingTeacher' => 4,
            'moodleDefaultAuth' => 'manual',
            'mappingsFile' => $this->tmpDir . DIRECTORY_SEPARATOR . 'agrupaciones.json', // no existe -> reglas por defecto
            'auditLogFile' => $this->auditLogFile(),
            'defaultDryRun' => true,
            'passwordPolicy' => 'on_individual',
            'lockFile' => $this->tmpDir . DIRECTORY_SEPARATOR . 'sync.lock',
        ], $overrides);
        return new Config(...$args);
    }

    /** @param array<string, mixed> $configOverrides */
    protected function engine(FakeGuarani $guarani, MoodleAdapterInterface $moodle, array $configOverrides = []): SyncEngine
    {
        $config = $this->config($configOverrides);
        return new SyncEngine($config, $guarani, $moodle, new MappingResolver(new AgrupacionRepository($config->mappingsFile)));
    }

    protected function auditLogFile(): string
    {
        return $this->tmpDir . DIRECTORY_SEPARATOR . 'audit.jsonl';
    }

    protected function usuario(string $dni, string $rol = 'student', bool $activo = true, ?string $email = null): Usuario
    {
        return new Usuario(
            dni: $dni,
            nombre: 'Nombre' . $dni,
            apellido: 'Apellido' . $dni,
            email: $email ?? "u{$dni}@unm.edu.ar",
            rol: $rol,
            activo: $activo,
        );
    }

    // ---------------------------------------------------------------- Consultas al reporte

    /**
     * @param string[] $tipos
     * @return SyncAction[]
     */
    protected function actionsOf(SyncReport $report, array $tipos): array
    {
        return array_values(array_filter($report->actions(), static fn (SyncAction $a): bool => in_array($a->tipo, $tipos, true)));
    }

    /** Acciones que implican un cambio en Moodle o Guaraní (para verificar idempotencia). */
    protected function changes(SyncReport $report): array
    {
        return $this->actionsOf($report, [
            'create_category', 'create_course', 'create_group', 'create_user', 'update_user', 'update_password', 'enrol_user',
            'unassign_role', 'unenrol_user', 'suspend_enrolment', 'add_group_member', 'remove_group_member', 'link_guarani',
        ]);
    }

    // ---------------------------------------------------------------- Aserciones

    protected function assertSame(mixed $expected, mixed $actual, string $msg = ''): void
    {
        if ($expected !== $actual) {
            throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . 'se esperaba ' . var_export($expected, true) . ' y se obtuvo ' . var_export($actual, true));
        }
    }

    protected function assertTrue(bool $condition, string $msg): void
    {
        if (!$condition) {
            throw new AssertionFailed($msg);
        }
    }

    /** @param mixed[] $array */
    protected function assertCount(int $expected, array $array, string $msg = ''): void
    {
        if (count($array) !== $expected) {
            $detail = array_map(static fn ($a): string => $a instanceof SyncAction ? "[{$a->tipo}] {$a->detalle}" : var_export($a, true), $array);
            throw new AssertionFailed(($msg !== '' ? $msg . ': ' : '') . "se esperaban {$expected} elementos y hay " . count($array) . ($detail !== [] ? "\n      " . implode("\n      ", $detail) : ''));
        }
    }

    /** @param callable(): mixed $fn */
    protected function assertThrows(string $messageContains, callable $fn): void
    {
        try {
            $fn();
        } catch (AssertionFailed $e) {
            throw $e;
        } catch (\Throwable $e) {
            if (!str_contains($e->getMessage(), $messageContains)) {
                throw new AssertionFailed("Se esperaba una excepción con '{$messageContains}' y llegó: {$e->getMessage()}");
            }
            return;
        }
        throw new AssertionFailed("Se esperaba una excepción con '{$messageContains}' y no hubo ninguna.");
    }

    private function removeDir(string $dir): void
    {
        foreach (scandir($dir) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $path = $dir . DIRECTORY_SEPARATOR . $item;
            is_dir($path) ? $this->removeDir($path) : @unlink($path);
        }
        @rmdir($dir);
    }
}
