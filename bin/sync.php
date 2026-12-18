#!/usr/bin/env php
<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Adapters\AdapterFactory;
use App\Adapters\Guarani\GuaraniMockAdapter;
use App\Adapters\Moodle\MoodleMockAdapter;
use App\Config\Config;
use App\Domain\Mapping\AgrupacionRepository;
use App\Domain\Mapping\MappingResolver;
use App\Sync\SyncEngine;

$projectRoot = dirname(__DIR__);
$config = Config::fromEnv($projectRoot);
$guarani = AdapterFactory::createGuarani($config);
$moodle = AdapterFactory::createMoodle($config);
$resolver = new MappingResolver(new AgrupacionRepository($config->mappingsFile));
$engine = new SyncEngine($config, $guarani, $moodle, $resolver);

$opts = getopt('', [
    'list',
    'ciclo:',
    'aula:',
    'comision:',
    'dni:',
    'dry-run',
    'simulacion',
    'apply',
    'json',
    'reset-mock',
    'help',
]);

if (isset($opts['help']) || $opts === []) {
    echo <<<TXT
Sincronizador SIU-Guaraní 3.22 -> Moodle 5.x (CLI)
Adaptadores activos:
  - Guaraní: {$guarani->getName()}
  - Moodle:  {$moodle->getName()}

Uso:
  php bin/sync.php --list                                   Listar ciclos y aulas resueltas
  php bin/sync.php --ciclo=2026-1C --dry-run                Vista previa MASIVA del ciclo
  php bin/sync.php --ciclo=2026-1C --apply                  Ejecutar sincronización MASIVA
  php bin/sync.php --ciclo=2026-1C --aula=ID --dry-run      Sincronizar 1 aula individual
  php bin/sync.php --ciclo=2026-1C --comision=ID --dry-run  Sincronizar 1 comisión individual
  php bin/sync.php --dni=40100200 --dry-run                 Sincronizar 1 usuario individual (DNI)
  php bin/sync.php --reset-mock                             Reiniciar estado local mock de Moodle
  (--json devuelve salida estructurada en JSON)

TXT;
    exit(0);
}

try {
    if (isset($opts['reset-mock'])) {
        if ($moodle instanceof MoodleMockAdapter) {
            $moodle->reset();
            if ($guarani instanceof GuaraniMockAdapter) {
                $guarani->resetLinks();
            }
            echo "Estado mock de Moodle y vinculaciones de SIU-Guaraní reiniciados correctamente.\n";
            exit(0);
        }
        fwrite(STDERR, "El adaptador activo no es Mock.\n");
        exit(1);
    }

    if (isset($opts['list'])) {
        foreach ($guarani->getCiclosLectivos() as $ciclo) {
            echo "=== Ciclo {$ciclo->id} ({$ciclo->nombre}) [{$ciclo->idnumber()}] ===\n";
            $aulas = $engine->previewAulas($ciclo->id);
            if ($aulas === []) {
                echo "  (sin comisiones)\n";
                continue;
            }
            foreach ($aulas as $aula) {
                $coms = implode(', ', array_map(static fn ($c) => $c->id . ' (' . $c->codigo . ')', $aula->comisiones));
                $grupos = $aula->usarGrupos ? 'SI' : 'NO';
                echo "  - [{$aula->tipoRegla}] {$aula->idnumber} | {$aula->fullname}\n";
                echo "      Grupos: {$grupos} | Comisiones: {$coms}\n";
            }
        }
        exit(0);
    }

    $dryRun = isset($opts['apply']) ? false : true;
    $cicloId = isset($opts['ciclo']) ? (string) $opts['ciclo'] : '';

    if (isset($opts['dni'])) {
        $report = $engine->syncUsuario((string) $opts['dni'], $dryRun);
    } elseif (isset($opts['aula'])) {
        if ($cicloId === '') {
            throw new RuntimeException('Debe indicar --ciclo=<ID> junto con --aula=<IDNUMBER>.');
        }
        $report = $engine->syncAula($cicloId, (string) $opts['aula'], $dryRun);
    } elseif (isset($opts['comision'])) {
        if ($cicloId === '') {
            throw new RuntimeException('Debe indicar --ciclo=<ID> junto con --comision=<ID>.');
        }
        $report = $engine->syncComision($cicloId, (string) $opts['comision'], $dryRun);
    } elseif ($cicloId !== '') {
        $report = $engine->syncCiclo($cicloId, $dryRun);
    } else {
        throw new RuntimeException('Debe indicar una acción (--list, --ciclo, --aula, --comision o --dni).');
    }

    // Código de salida: 0 = ok, 2 = terminó pero con errores en algunas aulas/usuarios (ver reporte), 1 = falla general
    $exitCode = $report->hasErrors() ? 2 : 0;

    if (isset($opts['json'])) {
        echo json_encode($report->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE) . "\n";
        exit($exitCode);
    }

    $modo = $report->dryRun ? 'SIMULACIÓN (vista previa, sin cambios)' : 'APPLY (cambios aplicados)';
    echo "Alcance: {$report->alcance}\n";
    echo "Modo:    {$modo}\n";
    echo "Guaraní: {$report->guaraniAdapter}\n";
    echo "Moodle:  {$report->moodleAdapter}\n";
    echo str_repeat('-', 72) . "\n";

    foreach ($report->actions() as $action) {
        $tag = strtoupper($action->tipo);
        $estado = $action->tipo === 'error' ? 'ERROR' : ($action->aplicado ? 'OK' : 'PLAN');
        echo sprintf("[%s] %-18s | %s\n", $estado, $tag, $action->detalle);
    }

    echo str_repeat('-', 72) . "\n";
    echo "Resumen:\n";
    foreach ($report->summary() as $k => $v) {
        if ($v > 0) {
            echo sprintf("  %-20s: %d\n", $k, $v);
        }
    }
    if ($report->hasErrors()) {
        fwrite(STDERR, "\nATENCIÓN: hubo " . count($report->errors()) . " error(es). El resto se procesó; ver acciones [ERROR] arriba y el log de auditoría.\n");
    }
    exit($exitCode);
} catch (Throwable $e) {
    fwrite(STDERR, "ERROR: {$e->getMessage()}\n");
    exit(1);
}
