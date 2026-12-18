<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Adapters\AdapterFactory;
use App\Adapters\Guarani\GuaraniMockAdapter;
use App\Adapters\Moodle\MoodleMockAdapter;
use App\Config\Config;
use App\Domain\Mapping\AgrupacionRepository;
use App\Domain\Mapping\MappingResolver;
use App\Domain\Models\AulaDestino;
use App\Domain\Models\Comision;
use App\Sync\SyncEngine;
use App\Sync\SyncReport;

$projectRoot = dirname(__DIR__);
$config = Config::fromEnv($projectRoot);
$guarani = AdapterFactory::createGuarani($config);
$moodle = AdapterFactory::createMoodle($config);
$repo = new AgrupacionRepository($config->mappingsFile);
$resolver = new MappingResolver($repo);
$engine = new SyncEngine($config, $guarani, $moodle, $resolver);

$ciclos = $guarani->getCiclosLectivos();
$ciclosPorAnio = [];
$ciclosById = [];
foreach ($ciclos as $c) {
    $ciclosPorAnio[$c->anio][] = $c;
    $ciclosById[$c->id] = $c;
}
krsort($ciclosPorAnio);
$aniosAcademicos = array_keys($ciclosPorAnio);

$requestedCiclo = (string) ($_POST['ciclo'] ?? $_GET['ciclo'] ?? '');
$requestedAnio = isset($_POST['anio']) ? (int) $_POST['anio'] : (isset($_GET['anio']) ? (int) $_GET['anio'] : 0);

if ($requestedAnio > 0 && isset($ciclosPorAnio[$requestedAnio])) {
    $selectedAnio = $requestedAnio;
} elseif ($requestedCiclo !== '' && isset($ciclosById[$requestedCiclo])) {
    $selectedAnio = $ciclosById[$requestedCiclo]->anio;
} else {
    $selectedAnio = (int) ($aniosAcademicos[0] ?? (int) date('Y'));
}

$ciclosDelAnio = $ciclosPorAnio[$selectedAnio] ?? $ciclos;
if ($requestedCiclo !== '' && isset($ciclosById[$requestedCiclo]) && $ciclosById[$requestedCiclo]->anio === $selectedAnio) {
    $selectedCiclo = $requestedCiclo;
} else {
    $selectedCiclo = $ciclosDelAnio[0]->id ?? ($ciclos[0]->id ?? '');
}
$activeSection = (string) ($_POST['section'] ?? $_GET['section'] ?? 'global');
if (!in_array($activeSection, ['individual', 'global', 'moodle'], true)) {
    $activeSection = 'global';
}
$globalStep = (int) ($_POST['step'] ?? $_GET['step'] ?? 2);
if ($globalStep < 1 || $globalStep > 3) {
    $globalStep = 2;
}

$filterDept = (string) ($_POST['filter_dept'] ?? $_GET['filter_dept'] ?? '');
$filterCarrera = (string) ($_POST['filter_carrera'] ?? $_GET['filter_carrera'] ?? '');
$selectedAulaIds = null;
if (isset($_POST['selected_aulas']) && is_array($_POST['selected_aulas'])) {
    $selectedAulaIds = array_values(array_filter(array_map('strval', $_POST['selected_aulas']), static fn (string $v): bool => $v !== ''));
}

$report = null;
$error = null;
$notice = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    $dryRun = ($_POST['modo'] ?? 'dry-run') !== 'apply';

    try {
        if ($accion === 'reset_mock' && $moodle instanceof MoodleMockAdapter) {
            $moodle->reset();
            if ($guarani instanceof GuaraniMockAdapter) {
                $guarani->resetLinks();
            }
            $notice = 'Estado local de pruebas de Campus Virtual y vinculaciones de SIU-Guaraní reiniciados a su estado inicial.';
        } elseif ($accion === 'sync_materia') {
            $activeSection = 'individual';
            $materiaCodigo = (string) ($_POST['materia_codigo'] ?? '');
            $comisionIds = is_array($_POST['comision_ids'] ?? null) ? array_map('strval', $_POST['comision_ids']) : [];
            $report = $engine->syncMateria($selectedCiclo, $materiaCodigo, [
                'mode' => (string) ($_POST['destino_modo'] ?? 'existing'),
                'moodle_course_id' => isset($_POST['moodle_course_id']) && $_POST['moodle_course_id'] !== '' ? (int) $_POST['moodle_course_id'] : null,
                'moodle_category_id' => isset($_POST['moodle_category_id']) && $_POST['moodle_category_id'] !== '' ? (int) $_POST['moodle_category_id'] : null,
                'fullname' => (string) ($_POST['aula_fullname'] ?? ''),
                'shortname' => (string) ($_POST['aula_shortname'] ?? ''),
                'comisiones_como_grupos' => isset($_POST['comisiones_como_grupos']),
                'comision_ids' => $comisionIds,
                'course_match_strategy' => 'find_by_name_or_create',
            ], $dryRun);
        } elseif ($accion === 'sync_usuario_curso') {
            $activeSection = 'individual';
            $courseId = (int) ($_POST['course_id'] ?? 0);
            $groupId = isset($_POST['group_id']) && $_POST['group_id'] !== '' ? (int) $_POST['group_id'] : null;
            $rol = trim((string) ($_POST['rol'] ?? ''));
            $report = $engine->syncUsuarioEnCurso(
                dni: (string) ($_POST['dni'] ?? ''),
                courseId: $courseId,
                operacion: (string) ($_POST['operacion'] ?? 'sync_from_guarani'),
                rol: $rol !== '' ? $rol : null,
                groupId: $groupId,
                dryRun: $dryRun,
            );
        } elseif ($accion === 'save_inter_carrera') {
            $activeSection = 'global';
            $globalStep = (int) ($_POST['return_step'] ?? 1);
            $codigos = is_array($_POST['materias_codigos'] ?? null) ? array_map('strval', $_POST['materias_codigos']) : [];
            $savedId = $repo->upsertInterCarrera([
                'id' => (string) ($_POST['rule_id'] ?? ''),
                'aula_fullname' => (string) ($_POST['aula_fullname'] ?? ''),
                'aula_shortname' => (string) ($_POST['aula_shortname'] ?? ''),
                'materias_codigos' => $codigos,
                'destino_modo' => (string) ($_POST['destino_modo'] ?? 'find_or_create'),
                'moodle_course_id' => isset($_POST['moodle_course_id']) && $_POST['moodle_course_id'] !== '' ? (int) $_POST['moodle_course_id'] : null,
                'moodle_category_id' => isset($_POST['moodle_category_id']) && $_POST['moodle_category_id'] !== '' ? (int) $_POST['moodle_category_id'] : null,
                'crear_grupos_por_comision' => isset($_POST['crear_grupos_por_comision']),
            ]);
            // Al crear una unificación desde Paso 2/3, refrescamos selección para incluir la nueva aula unificada
            $selectedAulaIds = null;
            $notice = "Unificación transversal '{$savedId}' guardada. Las materias que la integran ya quedaron protegidas contra duplicación.";
        } elseif ($accion === 'delete_inter_carrera') {
            $activeSection = 'global';
            $globalStep = 1;
            $ruleId = (string) ($_POST['rule_id'] ?? '');
            $repo->deleteInterCarrera($ruleId);
            $notice = "Unificación transversal '{$ruleId}' eliminada.";
        } elseif ($accion === 'add_grupo_comisiones') {
            $activeSection = 'global';
            $globalStep = (int) ($_POST['return_step'] ?? 1);
            $ruleId = (string) ($_POST['rule_id'] ?? '');
            $comIds = is_array($_POST['comision_ids'] ?? null) ? array_map('strval', $_POST['comision_ids']) : [];
            $grpName = (string) ($_POST['grupo_nombre'] ?? '');
            $moodleGrpId = isset($_POST['moodle_group_id']) && $_POST['moodle_group_id'] !== '' ? (int) $_POST['moodle_group_id'] : null;
            $repo->addGrupoComisiones($ruleId, $selectedCiclo, $comIds, $grpName, $moodleGrpId);
            $notice = "Grupo unificado '{$grpName}' guardado para el período {$selectedCiclo}. Al sincronizar, las comisiones quedarán vinculadas en SIU-Guaraní a este grupo.";
        } elseif ($accion === 'delete_grupo_comisiones') {
            $activeSection = 'global';
            $globalStep = (int) ($_POST['return_step'] ?? 1);
            $repo->deleteGrupoComisiones(
                (string) ($_POST['rule_id'] ?? ''),
                $selectedCiclo,
                (string) ($_POST['group_rule_id'] ?? '')
            );
            $notice = 'Grupo unificado de comisiones eliminado (sus comisiones volverán a migrarse como grupos individuales).';
        } elseif ($accion === 'go_step_3') {
            $activeSection = 'global';
            $globalStep = 3;
            if (isset($_POST['save_config_too']) && $_POST['save_config_too'] === '1') {
                $repo->saveGlobalConfig([
                    'target_category_id' => isset($_POST['target_category_id']) && $_POST['target_category_id'] !== '' ? (int) $_POST['target_category_id'] : null,
                    'course_match_strategy' => (string) ($_POST['course_match_strategy'] ?? 'find_by_name_or_create'),
                    'auto_groups_if_multiple_comisiones' => isset($_POST['auto_groups_if_multiple_comisiones']),
                    'organize_subcategories' => (string) ($_POST['organize_subcategories'] ?? 'none'),
                ]);
                $notice = 'Preconfiguración global actualizada y Validación recalculada.';
            }
        } elseif ($accion === 'migrate_global_now') {
            $activeSection = 'global';
            $globalStep = 3;
            $repo->saveGlobalConfig([
                'target_category_id' => isset($_POST['target_category_id']) && $_POST['target_category_id'] !== '' ? (int) $_POST['target_category_id'] : null,
                'course_match_strategy' => (string) ($_POST['course_match_strategy'] ?? 'find_by_name_or_create'),
                'auto_groups_if_multiple_comisiones' => isset($_POST['auto_groups_if_multiple_comisiones']),
                'organize_subcategories' => (string) ($_POST['organize_subcategories'] ?? 'none'),
            ]);

            // Validación server-side del Semáforo Pre-vuelo (reaseguro real)
            $checkResult = $engine->analyzePreFlight($selectedCiclo, null, $selectedAulaIds);
            $pf = $checkResult['preflight'];
            if ($pf['status'] === 'red') {
                throw new \RuntimeException('Migración bloqueada por conflictos críticos (Semáforo Rojo). Corregí los errores indicados antes de migrar.');
            }
            if ($pf['status'] === 'yellow') {
                $acked = is_array($_POST['ack_warnings'] ?? null) ? array_map('strval', $_POST['ack_warnings']) : [];
                foreach ($pf['warnings'] as $w) {
                    if (!in_array((string) $w['id'], $acked, true)) {
                        throw new \RuntimeException('Debés revisar y confirmar todas las advertencias amarillas antes de ejecutar "Migrar todo ahora".');
                    }
                }
            }

            $report = $engine->syncCiclo($selectedCiclo, false, null, $selectedAulaIds);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

// Datos base de Guaraní y Moodle
$rulesData = $repo->load();
$globalConfig = $rulesData['global_config'];
$interRules = $rulesData['materias_inter_carrera'];

$materias = $selectedCiclo !== '' ? $guarani->getMaterias($selectedCiclo) : [];
$comisiones = $selectedCiclo !== '' ? $guarani->getComisiones($selectedCiclo) : [];
$comisionesPorMateria = [];
foreach ($comisiones as $c) {
    $comisionesPorMateria[$c->materiaId][] = $c;
}

$departamentos = [];
$carreras = [];
$materiasPorDeptoCarrera = [];
$materiasByCodigo = [];
foreach ($materias as $m) {
    $departamentos[$m->departamentoCodigo] = $m->departamentoNombre;
    $carreras[$m->carreraCodigo] = [
        'codigo' => $m->carreraCodigo,
        'nombre' => $m->carreraNombre,
        'dept' => $m->departamentoCodigo,
    ];
    $materiasPorDeptoCarrera[$m->departamentoNombre][$m->carreraNombre][] = $m;
    $materiasByCodigo[$m->codigo] = $m;
}

$guaraniUsuariosMap = [];
foreach ($comisiones as $c) {
    foreach ($guarani->getUsuariosPorComision($c->id) as $u) {
        $guaraniUsuariosMap[$u->username()] = $u;
    }
}

$moodleCategories = [];
$moodleCourses = [];
$categoriesById = [];
$coursesById = [];
try {
    $moodleCategories = $moodle->getCategories();
    foreach ($moodleCategories as $cat) {
        $categoriesById[$cat['id']] = $cat;
    }
    $moodleCourses = $moodle->getCourses();
    foreach ($moodleCourses as $course) {
        $coursesById[$course['id']] = $course;
    }
} catch (Throwable $e) {
    $error = $error ?? $e->getMessage();
}

$selectedCourseId = (int) ($_POST['course_id'] ?? $_GET['course_id'] ?? ($moodleCourses[0]['id'] ?? 0));
$selectedCourseGroups = $selectedCourseId > 0 ? $moodle->getCourseGroups($selectedCourseId) : [];
$selectedCourseEnrolled = $selectedCourseId > 0 ? $moodle->getEnrolledUsers($selectedCourseId) : [];

// Aulas resueltas del ciclo actual
$allAulas = $selectedCiclo !== '' ? $engine->previewAulas($selectedCiclo) : [];

// Filtrado por Departamento y/o Carrera para el Paso 2 de Migración Global
$filteredAulas = array_values(array_filter($allAulas, static function (AulaDestino $aula) use ($filterDept, $filterCarrera): bool {
    if ($filterDept === '' && $filterCarrera === '') {
        return true;
    }
    foreach ($aula->materiasOrigen as $m) {
        $okDept = ($filterDept === '' || $m->departamentoCodigo === $filterDept);
        $okCar = ($filterCarrera === '' || $m->carreraCodigo === $filterCarrera);
        if ($okDept && $okCar) {
            return true;
        }
    }
    return false;
}));

// Si no vino selección explícita aún, por defecto quedan seleccionadas todas las aulas visibles del filtro
$effectiveSelectedIds = $selectedAulaIds ?? array_map(static fn (AulaDestino $a): string => $a->idnumber, $filteredAulas);
$effectiveSelectedSet = array_flip($effectiveSelectedIds);

// Análisis Pre-vuelo para el Paso 3
$preFlightBundle = null;
if ($activeSection === 'global' && $globalStep === 3 && $selectedCiclo !== '') {
    try {
        $preFlightBundle = $engine->analyzePreFlight($selectedCiclo, null, $effectiveSelectedIds);
    } catch (Throwable $e) {
        $error = $error ?? $e->getMessage();
    }
}

// Payload JS para Vía Individual (Tab 1) y Modal de Categorías
$materiasJsPayload = [];
foreach ($materias as $m) {
    $coms = $comisionesPorMateria[$m->id] ?? [];
    $materiasJsPayload[$m->codigo] = [
        'codigo' => $m->codigo,
        'nombre' => $m->nombre,
        'carrera' => $m->carreraNombre,
        'departamento' => $m->departamentoNombre,
        'comisiones' => array_map(static fn (Comision $c): array => [
            'id' => $c->id,
            'codigo' => $c->codigo,
            'nombre' => $c->nombre,
            'turno' => $c->turno,
        ], $coms),
    ];
}

// Payload JS para la ventana "Unificar Comisiones en Grupos" de cada aula transversal
$comisionesById = [];
foreach ($comisiones as $c) {
    $comisionesById[$c->id] = $c;
}
$interRulesGroupsJs = [];
foreach ($interRules as $rule) {
    $rid = (string) ($rule['id'] ?? '');
    $gruposActuales = (isset($rule['grupos_comisiones'][$selectedCiclo]) && is_array($rule['grupos_comisiones'][$selectedCiclo]))
        ? $rule['grupos_comisiones'][$selectedCiclo]
        : [];
    $assignedMap = [];
    foreach ($gruposActuales as $g) {
        foreach (($g['comision_ids'] ?? []) as $cid) {
            $assignedMap[(string) $cid] = (string) ($g['nombre'] ?? '');
        }
    }

    $materiasList = [];
    foreach (($rule['materias_codigos'] ?? []) as $cod) {
        $mObj = $materiasByCodigo[$cod] ?? null;
        if ($mObj === null) {
            continue;
        }
        $coms = $comisionesPorMateria[$mObj->id] ?? [];
        $materiasList[] = [
            'codigo' => $mObj->codigo,
            'nombre' => $mObj->nombre,
            'carrera' => $mObj->carreraNombre,
            'comisiones' => array_map(static fn (Comision $c): array => [
                'id' => $c->id,
                'codigo' => $c->codigo,
                'nombre' => $c->nombre,
                'assigned_to' => $assignedMap[$c->id] ?? null,
            ], $coms),
        ];
    }

    $existingMoodleGroups = [];
    if (($rule['destino_modo'] ?? '') === 'existing' && !empty($rule['moodle_course_id'])) {
        foreach ($moodle->getCourseGroups((int) $rule['moodle_course_id']) as $mg) {
            $existingMoodleGroups[] = [
                'id' => (int) $mg['id'],
                'name' => (string) $mg['name'],
            ];
        }
    }

    $interRulesGroupsJs[$rid] = [
        'id' => $rid,
        'title' => (string) ($rule['aula_fullname'] ?? $rid),
        'materias' => $materiasList,
        'existing_moodle_groups' => $existingMoodleGroups,
    ];
}

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
$roleLabel = static function (array $roleIds) use ($config): string {
    $labels = [];
    foreach ($roleIds as $rid) {
        if ($rid === $config->roleIdFor('teacher')) {
            $labels[] = 'Docente';
        } elseif ($rid === $config->roleIdFor('nonediting_teacher')) {
            $labels[] = 'Docente s/ed.';
        } elseif ($rid === $config->roleIdFor('student')) {
            $labels[] = 'Estudiante';
        } else {
            $labels[] = 'Rol #' . $rid;
        }
    }
    return implode(', ', $labels) ?: '-';
};
$defaultCatId = (int) ($globalConfig['target_category_id'] ?? ($moodleCategories[1]['id'] ?? 0));
$defaultCatPath = $categoriesById[$defaultCatId]['path'] ?? 'Automática por Ciclo Lectivo';
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sincronizador SIU-Guaraní → Campus Virtual | UNM</title>
  <link rel="icon" type="image/png" href="/favicon.png">
  <link rel="shortcut icon" type="image/png" href="/favicon.png">
  <link rel="apple-touch-icon" href="/assets/logo-unm.png">
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link href="https://fonts.googleapis.com/css2?family=Montserrat:wght@300;500;600;700&family=Roboto:wght@400;500;700&display=swap" rel="stylesheet">
  <style>
    :root {
      --unm-navy:#0A2447;
      --unm-navy-deep:#012C63;
      --unm-sky:#6EC1E4;
      --unm-green:#1E7E34;
      --unm-slate:#54595F;
      --bg:#F4F6F9;
      --surface:#FFFFFF;
      --card:#FFFFFF;
      --muted:#5C5C5C;
      --text:#333333;
      --ok:#1E7E34;
      --warn:#B45309;
      --danger:#B91C1C;
      --border:#D8DEE6;
    }
    * { box-sizing:border-box; }
    html, body { height:100%; }
    body {
      margin:0; display:flex; flex-direction:column;
      font-family:'Roboto', -apple-system, BlinkMacSystemFont, "Segoe UI", Arial, sans-serif;
      background:var(--bg); color:var(--text); line-height:1.5;
    }

    /* Header institucional UNM */
    .unm-header { background:var(--unm-navy); color:#FFFFFF; border-bottom:4px solid var(--unm-sky); }
    .unm-header-inner {
      max-width:1260px; margin:0 auto; padding:16px 24px;
      display:flex; justify-content:space-between; align-items:center; gap:20px; flex-wrap:wrap;
    }
    .brand { display:flex; align-items:center; gap:14px; }
    .brand-logo-box { background:#FFFFFF; border-radius:10px; padding:6px 8px; display:flex; align-items:center; flex-shrink:0; }
    .brand-logo-box img { height:54px; width:auto; display:block; }
    .brand-legend { display:flex; flex-direction:column; gap:2px; line-height:1.25; }
    .brand-legend .l1 { font-family:'Montserrat', sans-serif; font-size:1.05rem; font-weight:700; color:#FFFFFF; }
    .brand-legend .l2 { font-size:.86rem; color:#DBEAFE; }
    .brand-legend .l3 { font-family:'Montserrat', sans-serif; font-size:.82rem; font-weight:600; text-transform:uppercase; letter-spacing:.05em; color:var(--unm-sky); }
    .header-meta { text-align:right; display:flex; flex-direction:column; align-items:flex-end; gap:6px; }
    .app-title { font-family:'Montserrat', sans-serif; margin:0; font-size:1.1rem; font-weight:500; letter-spacing:.03em; text-transform:uppercase; color:#FFFFFF; }
    .header-pills { display:flex; gap:8px; flex-wrap:wrap; justify-content:flex-end; font-size:.76rem; }
    .header-pill { background:rgba(255,255,255,0.12); border:1px solid rgba(110,193,228,0.45); color:#F8FAFC; padding:3px 10px; border-radius:9999px; }

    /* Barra blanca de navegación (3 secciones) */
    .unm-nav-bar { background:#FFFFFF; border-bottom:1px solid var(--border); }
    .unm-nav-inner {
      max-width:1260px; margin:0 auto; padding:10px 24px;
      display:flex; justify-content:space-between; align-items:center; gap:14px; flex-wrap:wrap;
    }
    .tabs { display:flex; gap:8px; flex-wrap:wrap; }
    .tab {
      text-decoration:none; color:#303030; background:#FFFFFF; border:1px solid transparent;
      padding:8px 16px; border-radius:9999px; font-size:.88rem; font-weight:500; transition:all .15s;
    }
    .tab:hover { color:var(--unm-navy); background:#EFF6FF; border-color:#BFDBFE; }
    .tab.active { background:var(--unm-navy); color:#FFFFFF; border-color:var(--unm-navy); font-weight:600; }
    .ciclo-picker { display:flex; align-items:center; gap:8px; }
    .ciclo-picker label { margin:0; font-size:.78rem; color:var(--muted); text-transform:uppercase; letter-spacing:.03em; font-weight:600; white-space:nowrap; }
    .ciclo-picker select { margin:0; min-width:210px; padding:7px 12px; border-radius:9999px; border:1px solid var(--unm-navy); background:#FFFFFF; color:var(--unm-navy); font-weight:500; }

    .wrap { max-width:1260px; width:100%; margin:0 auto; padding:24px; flex:1; }
    code { background:#EEF2F7; border:1px solid #DCE3EC; padding:2px 6px; border-radius:4px; font-size:.8rem; color:var(--unm-navy-deep); }

    /* Stepper Migración Global */
    .stepper { display:grid; grid-template-columns:repeat(3,1fr); gap:12px; margin-bottom:20px; }
    .step-item {
      display:flex; align-items:center; gap:10px; text-decoration:none;
      background:#FFFFFF; border:1px solid var(--border); border-radius:6px; padding:12px 14px; color:var(--muted);
    }
    .step-item.active { border-color:var(--unm-navy); border-left:4px solid var(--unm-navy); color:var(--unm-navy); background:#F0F7FF; }
    .step-item.done { border-color:#BBF7D0; background:#F0FDF4; color:#166534; }
    .step-num {
      width:28px; height:28px; border-radius:9999px; display:flex; align-items:center; justify-content:center;
      font-weight:700; font-size:.85rem; background:#E2E8F0; color:#334155; flex-shrink:0;
    }
    .step-item.active .step-num { background:var(--unm-navy); color:#FFFFFF; }
    .step-item.done .step-num { background:var(--ok); color:#FFFFFF; }
    .step-title { font-family:'Montserrat', sans-serif; font-weight:600; font-size:.86rem; display:block; }
    .step-sub { font-size:.76rem; color:var(--muted); display:block; }

    .grid-2 { display:grid; grid-template-columns:repeat(auto-fit,minmax(360px,1fr)); gap:20px; margin-bottom:20px; }
    .card {
      background:var(--card); border:1px solid var(--border); border-top:3px solid var(--unm-navy);
      border-radius:4px; padding:20px; margin-bottom:20px;
    }
    .card h2 {
      font-family:'Montserrat', sans-serif; margin:0 0 6px; font-size:1.02rem; font-weight:600;
      color:var(--unm-navy); text-transform:uppercase; letter-spacing:.02em;
    }
    .card .desc { margin:0 0 14px; color:var(--muted); font-size:.87rem; }

    label { display:block; font-size:.84rem; color:#333333; margin-bottom:5px; font-weight:500; }
    select, input[type=text], input[type=search] {
      width:100%; padding:9px 11px; border-radius:4px; border:1px solid #B8C2CC;
      background:#FFFFFF; color:var(--text); margin-bottom:12px; font-size:.89rem; font-family:inherit;
    }
    select:focus, input:focus { outline:none; border-color:var(--unm-navy); box-shadow:0 0 0 2px rgba(10,36,71,0.12); }

    .check-row { display:flex; align-items:center; gap:8px; margin:7px 0 10px; font-size:.87rem; cursor:pointer; color:#333333; }
    .check-row input { width:auto; margin:0; accent-color:var(--unm-navy); }
    .radio-group { display:flex; gap:8px; flex-wrap:wrap; margin-bottom:12px; }
    .radio-pill {
      display:flex; align-items:center; gap:7px; background:#F8FAFC; border:1px solid #CBD5E1;
      padding:6px 12px; border-radius:9999px; cursor:pointer; font-size:.84rem;
    }
    .radio-pill input { margin:0; accent-color:var(--unm-navy); }
    .box-soft { background:#F8FAFC; border:1px solid var(--border); border-radius:4px; padding:13px; margin-bottom:12px; }
    .carrera-title {
      font-family:'Montserrat', sans-serif; font-size:.75rem; text-transform:uppercase; letter-spacing:.04em;
      color:var(--unm-navy); margin:8px 0 4px; font-weight:700; border-bottom:1px solid #E2E8F0; padding-bottom:2px;
    }

    .row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
    .between { display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; }
    button, .btn-link {
      cursor:pointer; border:1.5px solid transparent; border-radius:9999px; padding:9px 17px;
      font-weight:600; font-size:.84rem; font-family:'Roboto', sans-serif; transition:all .15s; text-decoration:none; display:inline-flex; align-items:center; gap:6px;
    }
    button:disabled { opacity:.45; cursor:not-allowed; }
    .btn-preview { background:#FFFFFF; color:var(--unm-navy); border-color:var(--unm-navy); }
    .btn-preview:hover:not(:disabled) { background:#EFF6FF; }
    .btn-apply { background:var(--unm-navy); color:#FFFFFF; border-color:var(--unm-navy); }
    .btn-apply:hover:not(:disabled) { background:var(--unm-navy-deep); }
    .btn-ok { background:var(--ok); color:#FFFFFF; border-color:var(--ok); }
    .btn-ok:hover:not(:disabled) { background:#166534; }
    .btn-danger { background:#FFFFFF; color:var(--danger); border-color:var(--danger); }
    .btn-danger:hover:not(:disabled) { background:#FEF2F2; }
    .btn-muted { background:#E7E7E7; color:#303030; border-color:#D1D5DB; }
    .btn-sm { padding:5px 12px; font-size:.77rem; }

    .badge { display:inline-block; padding:3px 10px; border-radius:9999px; font-size:.73rem; font-weight:600; background:#E7E7E7; color:#333333; }
    .b-inter { background:#EDE9FE; color:#5B21B6; border:1px solid #DDD6FE; }
    .b-grupos { background:#E0F2FE; color:#075985; border:1px solid #BAE6FD; }
    .b-indiv { background:#F1F5F9; color:#475569; border:1px solid #CBD5E1; }
    .b-suspend { background:#FEE2E2; color:#991B1B; border:1px solid #FECACA; }
    .b-create { background:#DCFCE7; color:#166534; border:1px solid #BBF7D0; }
    .b-enrol { background:#DBEAFE; color:#1E40AF; border:1px solid #BFDBFE; }
    .b-match { background:#FEF3C7; color:#92400E; border:1px solid #FDE68A; }

    /* Semáforo Pre-vuelo */
    .semaforo { border-radius:6px; padding:16px; margin-bottom:16px; border-left:5px solid; }
    .sem-green { background:#F0FDF4; border-color:#16A34A; color:#14532D; }
    .sem-yellow { background:#FFFBEB; border-color:#D97706; color:#78350F; }
    .sem-red { background:#FEF2F2; border-color:#DC2626; color:#7F1D1D; }
    .sem-head { display:flex; align-items:center; gap:10px; font-family:'Montserrat', sans-serif; font-weight:700; font-size:.96rem; margin-bottom:6px; }
    .sem-dot { width:14px; height:14px; border-radius:9999px; display:inline-block; }
    .sem-green .sem-dot { background:#16A34A; }
    .sem-yellow .sem-dot { background:#D97706; }
    .sem-red .sem-dot { background:#DC2626; }
    .warn-card { background:#FFFFFF; border:1px solid #FDE68A; border-radius:4px; padding:10px 12px; margin-top:8px; color:#333333; }

    table { width:100%; border-collapse:collapse; font-size:.86rem; }
    th, td { text-align:left; padding:10px 9px; border-bottom:1px solid #E5E7EB; vertical-align:top; }
    th { background:#F1F5F9; color:var(--unm-navy); font-weight:600; font-size:.77rem; text-transform:uppercase; letter-spacing:.03em; }
    tr.row-absorbed { background:#F8FAFC; color:#64748B; }
    tr.row-absorbed td { padding-top:6px; padding-bottom:6px; font-size:.82rem; border-bottom:1px dashed #E2E8F0; }

    .alert { padding:12px 16px; border-radius:4px; margin-bottom:16px; font-size:.89rem; border-left:4px solid transparent; }
    .alert-err { background:#FEF2F2; color:#991B1B; border-color:var(--danger); }
    .alert-ok { background:#F0FDF4; color:#166534; border-color:var(--ok); }
    .muted { color:var(--muted); font-size:.83rem; }
    .hidden { display:none !important; }
    .scroll-list { max-height:240px; overflow-y:auto; padding-right:4px; }

    /* Selector de categoría con ventana modal */
    .cat-picker-box { display:flex; gap:8px; align-items:center; margin-bottom:12px; }
    .cat-picker-display {
      flex:1; padding:9px 12px; background:#F8FAFC; border:1px solid #B8C2CC; border-radius:4px;
      font-size:.88rem; color:var(--unm-navy); font-weight:500;
    }
    .modal-backdrop {
      position:fixed; inset:0; background:rgba(10,36,71,0.55); display:flex; align-items:center; justify-content:center;
      z-index:1000; padding:16px;
    }
    .modal {
      background:#FFFFFF; border-top:4px solid var(--unm-navy); border-radius:6px; width:100%; max-width:600px;
      max-height:85vh; display:flex; flex-direction:column; box-shadow:0 10px 30px rgba(0,0,0,0.25);
    }
    .modal-head { padding:14px 18px; border-bottom:1px solid var(--border); display:flex; justify-content:space-between; align-items:center; }
    .modal-head h3 { margin:0; font-family:'Montserrat', sans-serif; color:var(--unm-navy); font-size:1rem; }
    .modal-body { padding:16px 18px; overflow-y:auto; }
    .cat-option {
      display:flex; justify-content:space-between; align-items:center; width:100%; text-align:left;
      padding:9px 12px; border:1px solid #E2E8F0; border-radius:4px; background:#FFFFFF; color:#333333;
      margin-bottom:6px; font-weight:500;
    }
    .cat-option:hover { background:#EFF6FF; border-color:var(--unm-navy); color:var(--unm-navy); }

    .unm-footer { background:var(--unm-navy); color:#DBEAFE; border-top:3px solid var(--unm-sky); margin-top:24px; }
    .unm-footer-inner {
      max-width:1260px; margin:0 auto; padding:16px 24px;
      display:flex; justify-content:space-between; align-items:center; gap:12px; flex-wrap:wrap; font-size:.8rem;
    }
    .unm-footer strong { color:#FFFFFF; }

    /* Tour Autoasistido UNM */
    .tour-help-btn {
      background:var(--unm-sky); color:var(--unm-navy); border:0; border-radius:9999px;
      padding:4px 12px; font-size:.76rem; font-weight:700; cursor:pointer;
    }
    .tour-help-btn:hover { background:#93D5F0; }
    .tour-backdrop {
      position:fixed; inset:0; background:rgba(10,36,71,0.52); z-index:1100;
    }
    .tour-highlight {
      position:relative !important; z-index:1105 !important;
      box-shadow:0 0 0 4px var(--unm-sky), 0 0 0 8px rgba(10,36,71,0.35) !important;
      border-radius:6px;
    }
    .tour-popover {
      position:fixed; z-index:1110; width:min(410px, calc(100vw - 24px));
      background:#FFFFFF; border:1px solid var(--border); border-top:4px solid var(--unm-navy);
      border-radius:8px; padding:16px 18px; box-shadow:0 16px 40px rgba(10,36,71,0.32);
      color:var(--text);
    }
    .tour-top { display:flex; justify-content:space-between; align-items:center; gap:8px; margin-bottom:8px; }
    .tour-step-badge {
      background:var(--unm-navy); color:#FFFFFF; font-family:'Montserrat', sans-serif;
      font-size:.72rem; font-weight:700; padding:3px 10px; border-radius:9999px; letter-spacing:.03em;
    }
    .tour-title {
      font-family:'Montserrat', sans-serif; margin:0 0 8px; font-size:1rem; font-weight:700; color:var(--unm-navy);
    }
    .tour-body { font-size:.86rem; line-height:1.5; color:#333333; margin-bottom:12px; }
    .tour-body p { margin:0 0 6px; }
    .tour-body p:last-child { margin-bottom:0; }
    .tour-tip {
      background:#EFF6FF; border-left:3px solid var(--unm-sky); padding:7px 10px; border-radius:4px;
      font-size:.81rem; color:var(--unm-navy); margin-top:8px;
    }
    .tour-foot { display:flex; justify-content:space-between; align-items:center; gap:8px; flex-wrap:wrap; border-top:1px solid #E5E7EB; padding-top:10px; }

    @media (max-width: 820px) {
      .stepper { grid-template-columns:1fr; }
      .header-meta { align-items:flex-start; text-align:left; }
    }
  </style>
</head>
<body>
<header class="unm-header">
  <div class="unm-header-inner">
    <div class="brand">
      <div class="brand-logo-box">
        <img src="/assets/logo-unm.png" alt="Logo Universidad Nacional de Moreno">
      </div>
      <div class="brand-legend">
        <span class="l1">Dirección de Entornos Virtuales</span>
        <span class="l2">Secretaría de Tecnologías de la Información y Comunicaciones</span>
        <span class="l3">Universidad Nacional de Moreno</span>
      </div>
    </div>
    <div class="header-meta">
      <h1 class="app-title">Sincronizador SIU-Guaraní → Campus Virtual</h1>
      <div class="header-pills">
        <span class="header-pill" title="<?= $h($guarani->getName()) ?>"><?= $h($guarani->getDetectedVersion()) ?></span>
        <span class="header-pill" title="<?= $h($moodle->getName()) ?>"><?= $h($moodle->getDetectedVersion()) ?></span>
        <button type="button" class="tour-help-btn" onclick="startGuidedTour(true)" title="Iniciar tour guiado paso a paso">Guía Rápida</button>
      </div>
    </div>
  </div>
</header>

<div class="unm-nav-bar">
  <div class="unm-nav-inner">
    <nav class="tabs">
      <a class="tab <?= $activeSection === 'individual' ? 'active' : '' ?>" href="?section=individual&anio=<?= $selectedAnio ?>&ciclo=<?= urlencode($selectedCiclo) ?>&course_id=<?= $selectedCourseId ?>">1. Vía Individual</a>
      <a class="tab <?= $activeSection === 'global' ? 'active' : '' ?>" href="?section=global&step=2&anio=<?= $selectedAnio ?>&ciclo=<?= urlencode($selectedCiclo) ?>">2. Migración Global</a>
      <a class="tab <?= $activeSection === 'moodle' ? 'active' : '' ?>" href="?section=moodle&anio=<?= $selectedAnio ?>&ciclo=<?= urlencode($selectedCiclo) ?>">3. Estado Campus Virtual (<?= count($moodleCourses) ?> aulas)</a>
    </nav>
    <form method="get" class="ciclo-picker">
      <input type="hidden" name="section" value="<?= $h($activeSection) ?>">
      <input type="hidden" name="step" value="<?= $globalStep ?>">
      <label for="top-anio">Año Académico</label>
      <select id="top-anio" name="anio" onchange="this.form.submit()" style="min-width:98px;">
        <?php foreach ($aniosAcademicos as $anio): ?>
          <option value="<?= $anio ?>" <?= $anio === $selectedAnio ? 'selected' : '' ?>><?= $anio ?></option>
        <?php endforeach; ?>
      </select>
      <label for="top-ciclo">Período</label>
      <select id="top-ciclo" name="ciclo" onchange="this.form.submit()" style="min-width:175px;">
        <?php foreach ($ciclosDelAnio as $c): ?>
          <option value="<?= $h($c->id) ?>" <?= $c->id === $selectedCiclo ? 'selected' : '' ?>>
            <?= $h($c->nombre) ?> (<?= $h($c->periodo) ?>)
          </option>
        <?php endforeach; ?>
      </select>
    </form>
  </div>
</div>

<main class="wrap">
  <?php if ($error !== null): ?>
    <div class="alert alert-err"><strong>Error:</strong> <?= $h($error) ?></div>
  <?php endif; ?>
  <?php if ($notice !== null): ?>
    <div class="alert alert-ok"><?= $h($notice) ?></div>
  <?php endif; ?>

  <?php if ($report instanceof SyncReport): ?>
    <div class="card" style="border-top-color: <?= $report->dryRun ? 'var(--unm-sky)' : 'var(--ok)' ?>;">
      <div class="between" style="margin-bottom:10px;">
        <h2 style="margin:0;">
          <?= $report->dryRun ? 'Vista Previa (Simulación — sin cambios aplicados)' : 'Sincronización Aplicada' ?>
          — <?= $h($report->alcance) ?>
        </h2>
        <span class="badge <?= $report->dryRun ? 'b-enrol' : 'b-create' ?>"><?= count($report->actions()) ?> acciones</span>
      </div>
      <div class="row" style="margin-bottom:12px;">
        <?php foreach ($report->summary() as $tipo => $cantidad): ?>
          <?php
            $cls = match ($tipo) {
                'suspend_enrolment', 'error', 'unassign_role', 'remove_group_member', 'unenrol_user' => 'b-suspend',
                'create_course', 'create_group', 'create_user', 'create_category' => 'b-create',
                'enrol_user', 'add_group_member' => 'b-enrol',
                'match_course' => 'b-match',
                'link_guarani' => 'b-inter',
                default => '',
            };
          ?>
          <span class="badge <?= $cls ?>"><?= $h($tipo) ?>: <?= $cantidad ?></span>
        <?php endforeach; ?>
      </div>
      <?php if ($report->actions() === []): ?>
        <div class="muted">Sin cambios pendientes: Moodle ya está sincronizado con SIU-Guaraní para esta selección.</div>
      <?php else: ?>
        <table>
          <thead><tr><th>Tipo</th><th>Entidad</th><th>Clave</th><th>Detalle</th><th>Estado</th></tr></thead>
          <tbody>
          <?php foreach ($report->actions() as $act): ?>
            <tr>
              <td><code><?= $h($act->tipo) ?></code></td>
              <td><?= $h($act->entidad) ?></td>
              <td><code><?= $h($act->clave) ?></code></td>
              <td><?= $h($act->detalle) ?></td>
              <td><?= $act->aplicado ? '<span class="badge b-create">Aplicado</span>' : '<span class="badge">Preview</span>' ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  <?php endif; ?>

  <?php /* ===================== SECCIÓN 1: VÍA INDIVIDUAL ===================== */ ?>
  <?php if ($activeSection === 'individual'): ?>
    <div class="card">
      <h2>A. Migrar una Materia Individual a Moodle</h2>
      <p class="desc">Elegí una materia de SIU-Guaraní, seleccioná un curso existente en Moodle o creá uno nuevo en la categoría elegida, y convertí sus comisiones en grupos.</p>

      <form method="post">
        <input type="hidden" name="accion" value="sync_materia">
        <input type="hidden" name="section" value="individual">
        <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">

        <div class="grid-2">
          <div>
            <label for="mat-select">1. Materia en SIU-Guaraní</label>
            <select id="mat-select" name="materia_codigo" required>
              <?php foreach ($materiasPorDeptoCarrera as $depto => $porCarrera): ?>
                <?php foreach ($porCarrera as $carrera => $mats): ?>
                  <optgroup label="<?= $h($depto) ?> — <?= $h($carrera) ?>">
                    <?php foreach ($mats as $m): ?>
                      <?php $cantCom = count($comisionesPorMateria[$m->id] ?? []); ?>
                      <option value="<?= $h($m->codigo) ?>">
                        <?= $h($m->nombre) ?> [<?= $h($m->codigo) ?>] — <?= $cantCom ?> <?= $cantCom === 1 ? 'comisión' : 'comisiones' ?>
                      </option>
                    <?php endforeach; ?>
                  </optgroup>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </select>

            <div class="box-soft">
              <label style="margin-bottom:6px;">Comisiones a migrar</label>
              <div id="mat-comisiones-list" class="muted">Seleccioná una materia...</div>
            </div>

            <label class="check-row">
              <input type="checkbox" id="mat-usar-grupos" name="comisiones_como_grupos" value="1" checked>
              <span><strong>Convertir comisiones en grupos</strong> dentro del curso Moodle</span>
            </label>
          </div>

          <div>
            <label>2. Destino en Moodle 5.x</label>
            <div class="radio-group">
              <label class="radio-pill">
                <input type="radio" name="destino_modo" value="existing" checked onchange="toggleMateriaDestino()">
                Curso existente
              </label>
              <label class="radio-pill">
                <input type="radio" name="destino_modo" value="create" onchange="toggleMateriaDestino()">
                Crear curso nuevo
              </label>
              <label class="radio-pill">
                <input type="radio" name="destino_modo" value="find_or_create" onchange="toggleMateriaDestino()">
                Buscar por nombre o crear
              </label>
            </div>

            <div id="mat-dest-existing">
              <label for="mat-course-id">Curso existente en Moodle</label>
              <select id="mat-course-id" name="moodle_course_id">
                <?php foreach ($moodleCourses as $c): ?>
                  <?php $catPath = $categoriesById[$c['categoryid']]['path'] ?? ('Cat #' . $c['categoryid']); ?>
                  <option value="<?= $c['id'] ?>">
                    #<?= $c['id'] ?> — <?= $h($c['fullname']) ?> [<?= $h($c['shortname']) ?>] (<?= $h($catPath) ?>)
                  </option>
                <?php endforeach; ?>
              </select>
            </div>

            <div id="mat-dest-new" class="hidden">
              <label>Categoría / Subcategoría de Moodle</label>
              <input type="hidden" id="mat-cat-id" name="moodle_category_id" value="<?= $defaultCatId ?>">
              <div class="cat-picker-box">
                <div class="cat-picker-display" id="mat-cat-display"><?= $h($defaultCatPath) ?></div>
                <button type="button" class="btn-preview btn-sm" onclick="openCatModal('mat-cat-id','mat-cat-display')">Elegir categoría...</button>
              </div>

              <label for="mat-fullname">Nombre completo del curso</label>
              <input type="text" id="mat-fullname" name="aula_fullname">

              <label for="mat-shortname">Nombre corto (shortname)</label>
              <input type="text" id="mat-shortname" name="aula_shortname">
            </div>
          </div>
        </div>

        <div class="row">
          <button type="submit" name="modo" value="dry-run" class="btn-preview">Vista Previa (Simulación)</button>
          <button type="submit" name="modo" value="apply" class="btn-apply">Migrar Materia a Moodle</button>
        </div>
      </form>
    </div>

    <div class="grid-2">
      <div class="card">
        <h2>B. Acción Individual sobre Estudiante o Docente</h2>
        <p class="desc">Actualizá matrícula, rol, grupo o suspensión (conservando notas) de un estudiante o docente puntual en un curso de Moodle.</p>

        <form method="get" style="margin-bottom:10px;">
          <input type="hidden" name="section" value="individual">
          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
          <label for="usr-course-select">1. Curso de Moodle a actualizar</label>
          <select id="usr-course-select" name="course_id" onchange="this.form.submit()">
            <?php foreach ($moodleCourses as $c): ?>
              <option value="<?= $c['id'] ?>" <?= $c['id'] === $selectedCourseId ? 'selected' : '' ?>>
                #<?= $c['id'] ?> — <?= $h($c['fullname']) ?> [<?= $h($c['shortname']) ?>]
              </option>
            <?php endforeach; ?>
          </select>
        </form>

        <form method="post">
          <input type="hidden" name="accion" value="sync_usuario_curso">
          <input type="hidden" name="section" value="individual">
          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
          <input type="hidden" name="course_id" value="<?= $selectedCourseId ?>">

          <label for="usr-dni">2. DNI del Estudiante o Docente (username en Moodle)</label>
          <input type="text" id="usr-dni" name="dni" list="guarani-dnis" placeholder="Ej: 40100200 o 25111222" required>
          <datalist id="guarani-dnis">
            <?php foreach ($guaraniUsuariosMap as $u): ?>
              <option value="<?= $h($u->username()) ?>">
                <?= $h($u->apellido . ', ' . $u->nombre . ' (' . $u->rol . ($u->activo ? '' : ' - BAJA') . ')') ?>
              </option>
            <?php endforeach; ?>
          </datalist>

          <label for="usr-op">3. Acción a ejecutar</label>
          <select id="usr-op" name="operacion">
            <option value="sync_from_guarani">Sincronizar desde Guaraní (alta/actualización o baja → suspender)</option>
            <option value="enrol_or_update">Matricular / Actualizar rol en el curso</option>
            <option value="suspend">Suspender matrícula (conserva calificaciones)</option>
            <option value="reactivate">Reactivar matrícula suspendida</option>
          </select>

          <div class="grid-2" style="gap:10px; margin-bottom:0;">
            <div>
              <label for="usr-rol">Rol</label>
              <select id="usr-rol" name="rol">
                <option value="">Según SIU-Guaraní</option>
                <option value="student">Estudiante</option>
                <option value="teacher">Docente (Editor)</option>
                <option value="nonediting_teacher">Docente sin edición</option>
              </select>
            </div>
            <div>
              <label for="usr-group">Grupo (opcional)</label>
              <select id="usr-group" name="group_id">
                <option value="">— Sin cambio de grupo —</option>
                <?php foreach ($selectedCourseGroups as $g): ?>
                  <option value="<?= $g['id'] ?>"><?= $h($g['name']) ?> (<?= count($g['members']) ?>)</option>
                <?php endforeach; ?>
              </select>
            </div>
          </div>

          <div class="row">
            <button type="submit" name="modo" value="dry-run" class="btn-preview">Vista Previa</button>
            <button type="submit" name="modo" value="apply" class="btn-apply">Aplicar al Curso</button>
          </div>
        </form>
      </div>

      <div class="card">
        <h2>Matriculados Actuales en Curso #<?= $selectedCourseId ?></h2>
        <p class="desc"><?= $h($coursesById[$selectedCourseId]['fullname'] ?? 'Sin curso seleccionado') ?></p>
        <?php if ($selectedCourseEnrolled === []): ?>
          <div class="muted">No hay usuarios matriculados todavía en este curso.</div>
        <?php else: ?>
          <table>
            <thead><tr><th>DNI</th><th>Nombre</th><th>Rol</th><th>Estado</th><th>Acción</th></tr></thead>
            <tbody>
            <?php foreach ($selectedCourseEnrolled as $enr): ?>
              <tr>
                <td><code><?= $h($enr['username']) ?></code></td>
                <td><?= $h(trim(($enr['lastname'] ?? '') . ', ' . ($enr['firstname'] ?? ''), ', ')) ?></td>
                <td><?= $h($roleLabel($enr['roleids'])) ?></td>
                <td><?= $enr['suspended'] ? '<span class="badge b-suspend">Suspendido</span>' : '<span class="badge b-create">Activo</span>' ?></td>
                <td>
                  <form method="post">
                    <input type="hidden" name="accion" value="sync_usuario_curso">
                    <input type="hidden" name="section" value="individual">
                    <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
                    <input type="hidden" name="course_id" value="<?= $selectedCourseId ?>">
                    <input type="hidden" name="dni" value="<?= $h($enr['username']) ?>">
                    <input type="hidden" name="operacion" value="<?= $enr['suspended'] ? 'reactivate' : 'suspend' ?>">
                    <button type="submit" name="modo" value="apply" class="<?= $enr['suspended'] ? 'btn-ok' : 'btn-danger' ?> btn-sm">
                      <?= $enr['suspended'] ? 'Reactivar' : 'Suspender' ?>
                    </button>
                  </form>
                </td>
              </tr>
            <?php endforeach; ?>
            </tbody>
          </table>
        <?php endif; ?>
      </div>
    </div>

  <?php /* ===================== SECCIÓN 2: MIGRACIÓN GLOBAL (3 PASOS) ===================== */ ?>
  <?php elseif ($activeSection === 'global'): ?>
    <div class="stepper">
      <a class="step-item <?= $globalStep === 1 ? 'active' : ($globalStep > 1 ? 'done' : '') ?>" href="?section=global&step=1&ciclo=<?= urlencode($selectedCiclo) ?>">
        <span class="step-num">1</span>
        <div>
          <span class="step-title">Transversales / Unificaciones</span>
          <span class="step-sub"><?= count($interRules) ?> plantillas activas (anti-duplicados)</span>
        </div>
      </a>
      <a class="step-item <?= $globalStep === 2 ? 'active' : ($globalStep > 2 ? 'done' : '') ?>" href="?section=global&step=2&ciclo=<?= urlencode($selectedCiclo) ?>">
        <span class="step-num">2</span>
        <div>
          <span class="step-title">Filtrar y Seleccionar Materias</span>
          <span class="step-sub">Por Período, Departamento y Carrera</span>
        </div>
      </a>
      <a class="step-item <?= $globalStep === 3 ? 'active' : '' ?>" href="?section=global&step=3&ciclo=<?= urlencode($selectedCiclo) ?>">
        <span class="step-num">3</span>
        <div>
          <span class="step-title">Categoría, Validación y Migrar</span>
          <span class="step-sub">Chequeo preliminar + Migrar Todo</span>
        </div>
      </a>
    </div>

    <?php if ($globalStep === 1): ?>
      <div class="grid-2">
        <div class="card">
          <h2>Paso 1 — Plantillas de Materias Transversales (<?= count($interRules) ?>)</h2>
          <p class="desc">Definí qué materias de distintas carreras comparten una misma aula en Moodle. Se guardan como plantilla reutilizable entre períodos lectivos y bloquean duplicados en el Paso 2.</p>

          <?php if ($interRules === []): ?>
            <div class="muted">Todavía no hay materias transversales unificadas.</div>
          <?php else: ?>
            <?php foreach ($interRules as $rule): ?>
              <div class="box-soft">
                <div class="between" style="margin-bottom:4px;">
                  <strong><?= $h((string) $rule['aula_fullname']) ?></strong>
                  <span class="badge b-inter"><?= $h((string) $rule['destino_modo']) ?></span>
                </div>
                <div class="muted" style="margin-bottom:6px;">
                  <?php if (($rule['destino_modo'] ?? '') === 'existing' && !empty($rule['moodle_course_id'])): ?>
                    Destino fijo: Curso existente <code>#<?= (int) $rule['moodle_course_id'] ?></code> (<?= $h($coursesById[(int) $rule['moodle_course_id']]['fullname'] ?? 'no encontrado') ?>)
                  <?php else: ?>
                    Shortname: <code><?= $h((string) $rule['aula_shortname']) ?></code> · Categoría: <code><?= $h($categoriesById[(int) ($rule['moodle_category_id'] ?? 0)]['path'] ?? 'Según Paso 3') ?></code>
                  <?php endif; ?>
                </div>
                <div style="margin-bottom:8px;">
                  <?php foreach (($rule['materias_codigos'] ?? []) as $cod): ?>
                    <?php $mObj = $materiasByCodigo[$cod] ?? null; ?>
                    <span class="badge" style="margin:2px 4px 2px 0;"><?= $h((string) $cod) ?><?= $mObj ? ' · ' . $h($mObj->carreraNombre) : '' ?></span>
                  <?php endforeach; ?>
                </div>

                <?php
                  $ruleIdStr = (string) ($rule['id'] ?? '');
                  $ruleGrupos = (isset($rule['grupos_comisiones'][$selectedCiclo]) && is_array($rule['grupos_comisiones'][$selectedCiclo]))
                      ? $rule['grupos_comisiones'][$selectedCiclo]
                      : [];
                ?>
                <div style="background:#FFFFFF; border:1px solid #E2E8F0; border-radius:4px; padding:8px 10px; margin-bottom:10px;">
                  <div class="between" style="margin-bottom:6px;">
                    <span style="font-size:.79rem; font-weight:600; color:var(--unm-navy);">Grupos Unificados de Comisiones (<?= $h($selectedCiclo) ?>):</span>
                    <button type="button" class="btn-preview btn-sm" onclick="openGroupComisionesModal(<?= $h(json_encode($ruleIdStr, JSON_UNESCAPED_UNICODE)) ?>, 1)">Unificar Comisiones en Grupos...</button>
                  </div>
                  <?php if ($ruleGrupos === []): ?>
                    <div class="muted" style="font-size:.79rem;">Sin grupos unificados aún (cada comisión se migrará como su propio grupo).</div>
                  <?php else: ?>
                    <?php foreach ($ruleGrupos as $rg): ?>
                      <?php
                        $comLabels = array_map(
                            static fn ($cid): string => isset($comisionesById[$cid]) ? $comisionesById[$cid]->codigo : (string) $cid,
                            $rg['comision_ids'] ?? []
                        );
                      ?>
                      <div class="between" style="padding:4px 0; border-top:1px dashed #E2E8F0;">
                        <div>
                          <span class="badge b-grupos"><?= $h((string) ($rg['nombre'] ?? '')) ?></span>
                          <span class="muted" style="font-size:.78rem;">← <?= $h(implode(' + ', $comLabels)) ?></span>
                        </div>
                        <form method="post" style="display:inline;">
                          <input type="hidden" name="accion" value="delete_grupo_comisiones">
                          <input type="hidden" name="section" value="global">
                          <input type="hidden" name="return_step" value="1">
                          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
                          <input type="hidden" name="rule_id" value="<?= $h($ruleIdStr) ?>">
                          <input type="hidden" name="group_rule_id" value="<?= $h((string) ($rg['id'] ?? '')) ?>">
                          <button type="submit" class="btn-muted btn-sm" style="padding:2px 8px;">Quitar</button>
                        </form>
                      </div>
                    <?php endforeach; ?>
                  <?php endif; ?>
                </div>

                <form method="post" onsubmit="return confirm('¿Eliminar esta unificación transversal?');">
                  <input type="hidden" name="accion" value="delete_inter_carrera">
                  <input type="hidden" name="section" value="global">
                  <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
                  <input type="hidden" name="rule_id" value="<?= $h($ruleIdStr) ?>">
                  <button type="submit" class="btn-danger btn-sm">Eliminar unificación</button>
                </form>
              </div>
            <?php endforeach; ?>
          <?php endif; ?>

          <div class="row" style="margin-top:14px;">
            <a class="btn-link btn-apply" href="?section=global&step=2&ciclo=<?= urlencode($selectedCiclo) ?>">Continuar al Paso 2: Filtrar y Seleccionar →</a>
          </div>
        </div>

        <div class="card">
          <h2>Nueva Unificación Transversal</h2>
          <p class="desc">Seleccioná 2 o más materias de distintas carreras para agruparlas en 1 aula (también podés hacerlo directo desde la tabla del Paso 2).</p>
          <form method="post">
            <input type="hidden" name="accion" value="save_inter_carrera">
            <input type="hidden" name="section" value="global">
            <input type="hidden" name="return_step" value="1">
            <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">

            <input type="search" placeholder="Filtrar materias o carreras..." oninput="filterUnificarList(this.value)">
            <div class="box-soft scroll-list">
              <?php foreach ($materiasPorDeptoCarrera as $depto => $porCarrera): ?>
                <?php foreach ($porCarrera as $carrera => $mats): ?>
                  <div class="carrera-title"><?= $h($depto) ?> — <?= $h($carrera) ?></div>
                  <?php foreach ($mats as $m): ?>
                    <label class="check-row uni-item" data-text="<?= $h(mb_strtolower($depto . ' ' . $carrera . ' ' . $m->nombre . ' ' . $m->codigo)) ?>">
                      <input type="checkbox" name="materias_codigos[]" value="<?= $h($m->codigo) ?>">
                      <span><?= $h($m->nombre) ?> <code><?= $h($m->codigo) ?></code></span>
                    </label>
                  <?php endforeach; ?>
                <?php endforeach; ?>
              <?php endforeach; ?>
            </div>

            <label>Curso destino en Moodle</label>
            <div class="radio-group">
              <label class="radio-pill"><input type="radio" name="destino_modo" value="find_or_create" checked onchange="togglePaso1Destino()"> Buscar por nombre o crear</label>
              <label class="radio-pill"><input type="radio" name="destino_modo" value="existing" onchange="togglePaso1Destino()"> Curso existente</label>
              <label class="radio-pill"><input type="radio" name="destino_modo" value="create" onchange="togglePaso1Destino()"> Crear nuevo</label>
            </div>

            <div id="p1-existing" class="hidden">
              <label for="p1-course">Curso existente</label>
              <select id="p1-course" name="moodle_course_id">
                <?php foreach ($moodleCourses as $c): ?>
                  <option value="<?= $c['id'] ?>">#<?= $c['id'] ?> — <?= $h($c['fullname']) ?> [<?= $h($c['shortname']) ?>]</option>
                <?php endforeach; ?>
              </select>
            </div>

            <div id="p1-new">
              <label for="p1-fullname">Nombre del aula unificada</label>
              <input type="text" id="p1-fullname" name="aula_fullname" placeholder="Ej: Estadística - Aula Común">
              <label for="p1-shortname">Nombre corto</label>
              <input type="text" id="p1-shortname" name="aula_shortname" placeholder="Ej: EST-COMUN">
              <input type="hidden" id="p1-cat-id" name="moodle_category_id" value="<?= $defaultCatId ?>">
              <label>Categoría Moodle</label>
              <div class="cat-picker-box">
                <div class="cat-picker-display" id="p1-cat-display"><?= $h($defaultCatPath) ?></div>
                <button type="button" class="btn-preview btn-sm" onclick="openCatModal('p1-cat-id','p1-cat-display')">Elegir categoría...</button>
              </div>
            </div>

            <label class="check-row"><input type="checkbox" name="crear_grupos_por_comision" value="1" checked><span>Convertir comisiones en grupos dentro del curso</span></label>
            <button type="submit" class="btn-apply">Guardar Unificación</button>
          </form>
        </div>
      </div>

    <?php elseif ($globalStep === 2): ?>
      <div class="card">
        <div class="between" style="margin-bottom:10px;">
          <div>
            <h2 style="margin:0;">Paso 2 — Filtrar y Seleccionar Materias a Migrar</h2>
            <p class="desc" style="margin:4px 0 0;">Filtrá por Departamento Académico y/o Carrera. Las materias ya unificadas aparecen en una única fila transversal y sus materias sueltas quedan bloqueadas para impedir duplicados.</p>
          </div>
          <a class="btn-link btn-preview btn-sm" href="?section=global&step=1&ciclo=<?= urlencode($selectedCiclo) ?>">← Gestionar Transversales (<?= count($interRules) ?>)</a>
        </div>

        <form method="get" class="grid-2" style="grid-template-columns:repeat(auto-fit,minmax(220px,1fr)); gap:12px; margin-bottom:14px;">
          <input type="hidden" name="section" value="global">
          <input type="hidden" name="step" value="2">
          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
          <div>
            <label for="f-dept">Departamento Académico UNM</label>
            <select id="f-dept" name="filter_dept" onchange="this.form.submit()">
              <option value="">— Todos los Departamentos —</option>
              <?php foreach ($departamentos as $dcod => $dnom): ?>
                <option value="<?= $h($dcod) ?>" <?= $dcod === $filterDept ? 'selected' : '' ?>><?= $h($dnom) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div>
            <label for="f-car">Carrera</label>
            <select id="f-car" name="filter_carrera" onchange="this.form.submit()">
              <option value="">— Todas las Carreras —</option>
              <?php foreach ($carreras as $ccod => $cinfo): ?>
                <?php if ($filterDept !== '' && $cinfo['dept'] !== $filterDept) continue; ?>
                <option value="<?= $h($ccod) ?>" <?= $ccod === $filterCarrera ? 'selected' : '' ?>><?= $h($cinfo['nombre']) ?></option>
              <?php endforeach; ?>
            </select>
          </div>
          <div style="display:flex; align-items:flex-end; padding-bottom:12px;">
            <?php if ($filterDept !== '' || $filterCarrera !== ''): ?>
              <a class="btn-link btn-muted btn-sm" href="?section=global&step=2&ciclo=<?= urlencode($selectedCiclo) ?>">Limpiar filtros</a>
            <?php endif; ?>
          </div>
        </form>

        <form method="post" id="form-step2">
          <input type="hidden" name="accion" value="go_step_3">
          <input type="hidden" name="section" value="global">
          <input type="hidden" name="step" value="3">
          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
          <input type="hidden" name="filter_dept" value="<?= $h($filterDept) ?>">
          <input type="hidden" name="filter_carrera" value="<?= $h($filterCarrera) ?>">

          <div class="between box-soft">
            <div class="row">
              <button type="button" class="btn-muted btn-sm" onclick="toggleAllAulas(true)">Seleccionar todo</button>
              <button type="button" class="btn-muted btn-sm" onclick="toggleAllAulas(false)">Deseleccionar todo</button>
            </div>
            <button type="submit" class="btn-apply">Continuar al Paso 3: Categoría y Validación →</button>
          </div>

          <div id="inline-unify-bar" class="hidden" style="background:#EFF6FF; border:2px solid var(--unm-navy); border-radius:6px; padding:12px 14px; margin-bottom:12px;">
            <div class="between">
              <div>
                <div id="inline-unify-msg" style="font-weight:600; color:var(--unm-navy); font-size:.88rem; margin-bottom:6px;"></div>
                <div id="inline-unify-badges" class="row"></div>
              </div>
              <div class="row">
                <button type="button" class="btn-apply btn-sm" id="btn-unify-inline" disabled onclick="openInlineUnifyModal()">Unificar en 1 aula...</button>
                <button type="button" class="btn-muted btn-sm" onclick="clearInlineUnifyPicks()">Cancelar</button>
              </div>
            </div>
          </div>

          <table>
            <thead>
              <tr>
                <th style="width:42px;">Migrar</th>
                <th>Aula / Materia Destino</th>
                <th>Departamento / Carrera</th>
                <th>Tipo y Comisiones</th>
                <th style="width:145px;">Unificar en 1 aula</th>
              </tr>
            </thead>
            <tbody>
            <?php if ($filteredAulas === []): ?>
              <tr><td colspan="5" class="muted">No hay materias con comisiones activas para el filtro seleccionado.</td></tr>
            <?php else: ?>
              <?php foreach ($filteredAulas as $aula): ?>
                <?php
                  $isTrans = $aula->tipoRegla === 'materias_inter_carrera';
                  $checked = isset($effectiveSelectedSet[$aula->idnumber]);
                  $deptList = array_values(array_unique(array_map(static fn ($m): string => $m->departamentoNombre, $aula->materiasOrigen)));
                  $carList = array_values(array_unique(array_map(static fn ($m): string => $m->carreraNombre, $aula->materiasOrigen)));
                  $singleMat = (!$isTrans && count($aula->materiasOrigen) === 1) ? $aula->materiasOrigen[0] : null;
                ?>
                <tr>
                  <td>
                    <input type="checkbox" class="chk-aula" name="selected_aulas[]" value="<?= $h($aula->idnumber) ?>" <?= $checked ? 'checked' : '' ?>>
                  </td>
                  <td>
                    <strong><?= $h($aula->fullname) ?></strong><br>
                    <code><?= $h($aula->shortname) ?></code>
                    <?php if ($aula->moodleCourseId !== null): ?>
                      <span class="badge b-match">Curso existente #<?= $aula->moodleCourseId ?></span>
                    <?php endif; ?>
                  </td>
                  <td>
                    <div><?= $h(implode(' · ', $deptList)) ?></div>
                    <div class="muted"><?= $h(implode(' · ', $carList)) ?></div>
                  </td>
                  <td>
                    <?php if ($isTrans): ?>
                      <span class="badge b-inter">Transversal · <?= count($carList) ?> carreras</span>
                    <?php elseif ($aula->usarGrupos): ?>
                      <span class="badge b-grupos">Multi-comisión → Grupos</span>
                    <?php else: ?>
                      <span class="badge b-indiv">Individual</span>
                    <?php endif; ?>
                    <div class="muted" style="margin-top:4px;"><?= count($aula->comisiones) ?> <?= count($aula->comisiones) === 1 ? 'comisión' : 'comisiones' ?></div>
                    <?php if ($isTrans && $aula->gruposUnificados !== []): ?>
                      <div style="margin-top:4px;">
                        <?php foreach ($aula->gruposUnificados as $gu): ?>
                          <span class="badge b-grupos" style="margin:2px 3px 0 0;">Grupo: <?= $h((string) $gu['nombre']) ?></span>
                        <?php endforeach; ?>
                      </div>
                    <?php endif; ?>
                  </td>
                  <td>
                    <?php if ($singleMat !== null): ?>
                      <label class="check-row" style="margin:0; font-size:.78rem;">
                        <input type="checkbox" class="chk-unify-pick" value="<?= $h($singleMat->codigo) ?>" data-name="<?= $h($singleMat->nombre) ?>" data-carrera="<?= $h($singleMat->carreraNombre) ?>" onchange="updateInlineUnifyBtn()">
                        <span>Agrupar</span>
                      </label>
                    <?php elseif ($isTrans && $aula->ruleId !== null && $aula->ruleId !== ''): ?>
                      <button type="button" class="btn-preview btn-sm" onclick="openGroupComisionesModal(<?= $h(json_encode($aula->ruleId, JSON_UNESCAPED_UNICODE)) ?>, 2)">Unificar Comisiones</button>
                    <?php else: ?>
                      <span class="muted">Ya unificada</span>
                    <?php endif; ?>
                  </td>
                </tr>

                <?php /* Materias individuales ya absorbidas por esta Aula Transversal: visibles pero bloqueadas */ ?>
                <?php if ($isTrans): ?>
                  <?php foreach ($aula->materiasOrigen as $matAbs): ?>
                    <tr class="row-absorbed">
                      <td><input type="checkbox" disabled title="Ya incluida en aula transversal"></td>
                      <td colspan="2">
                        ↳ <?= $h($matAbs->nombre) ?> <code><?= $h($matAbs->codigo) ?></code> — <?= $h($matAbs->carreraNombre) ?>
                      </td>
                      <td colspan="2">
                        <span class="badge">Bloqueada · Ya incluida en «<?= $h($aula->shortname) ?>»</span>
                      </td>
                    </tr>
                  <?php endforeach; ?>
                <?php endif; ?>
              <?php endforeach; ?>
            <?php endif; ?>
            </tbody>
          </table>
        </form>
      </div>

    <?php elseif ($globalStep === 3): ?>
      <?php
        $pf = $preFlightBundle['preflight'] ?? ['status' => 'red', 'blockers' => [], 'warnings' => []];
        $dry = $preFlightBundle['dry_run'] ?? null;
        $selectedAulasObj = $preFlightBundle['aulas'] ?? [];
      ?>
      <div class="card">
        <div class="between" style="margin-bottom:12px;">
          <div>
            <h2 style="margin:0;">Paso 3 — Categoría Campus Virtual, Validación y Migración Global</h2>
            <p class="desc" style="margin:4px 0 0;">Lote seleccionado: <strong><?= count($selectedAulasObj) ?> aulas</strong> del período <code><?= $h($selectedCiclo) ?></code>.</p>
          </div>
          <a class="btn-link btn-preview btn-sm" href="?section=global&step=2&ciclo=<?= urlencode($selectedCiclo) ?>">← Volver al Paso 2 (Selección)</a>
        </div>

        <form method="post" id="form-step3-config">
          <input type="hidden" name="section" value="global">
          <input type="hidden" name="step" value="3">
          <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
          <input type="hidden" name="save_config_too" value="1">
          <?php foreach ($effectiveSelectedIds as $aid): ?>
            <input type="hidden" name="selected_aulas[]" value="<?= $h($aid) ?>">
          <?php endforeach; ?>

          <div class="grid-2" style="margin-bottom:12px;">
            <div>
              <label>Categoría / Subcategoría destino en Moodle (levantada en vivo)</label>
              <input type="hidden" id="g-cat-id" name="target_category_id" value="<?= $defaultCatId ?>">
              <div class="cat-picker-box">
                <div class="cat-picker-display" id="g-cat-display"><?= $h($defaultCatPath) ?></div>
                <button type="button" class="btn-preview btn-sm" onclick="openCatModal('g-cat-id','g-cat-display')">Ventana de Categorías...</button>
              </div>

              <label for="g-org-sub">Subcategorías automáticas debajo de la elegida</label>
              <select id="g-org-sub" name="organize_subcategories">
                <option value="none" <?= $globalConfig['organize_subcategories'] === 'none' ? 'selected' : '' ?>>No crear subcategorías (todas las aulas directo en la categoría elegida)</option>
                <option value="departamento" <?= $globalConfig['organize_subcategories'] === 'departamento' ? 'selected' : '' ?>>Organizar en subcategorías por Departamento Académico</option>
                <option value="departamento_carrera" <?= $globalConfig['organize_subcategories'] === 'departamento_carrera' ? 'selected' : '' ?>>Organizar por Departamento Académico / Carrera</option>
              </select>
            </div>

            <div>
              <label for="g-strategy">Resolución de aulas en Moodle</label>
              <select id="g-strategy" name="course_match_strategy">
                <option value="find_by_name_or_create" <?= $globalConfig['course_match_strategy'] === 'find_by_name_or_create' ? 'selected' : '' ?>>Buscar aula por nombre (o idnumber) y crearla si no existe</option>
                <option value="idnumber_only" <?= $globalConfig['course_match_strategy'] === 'idnumber_only' ? 'selected' : '' ?>>Buscar solo por idnumber técnico y crearla si no existe</option>
              </select>

              <label class="check-row">
                <input type="checkbox" name="auto_groups_if_multiple_comisiones" value="1" <?= $globalConfig['auto_groups_if_multiple_comisiones'] ? 'checked' : '' ?>>
                <span>Si una materia tiene más de 1 comisión, convertir automáticamente en grupos</span>
              </label>

              <button type="submit" name="accion" value="go_step_3" class="btn-preview btn-sm">Guardar y Recalcular Validación</button>
            </div>
          </div>

          <?php /* SEMÁFORO PRE-VUELO (VERDE / AMARILLO / ROJO) */ ?>
          <?php if ($pf['status'] === 'red'): ?>
            <div class="semaforo sem-red">
              <div class="sem-head"><span class="sem-dot"></span> SEMÁFORO ROJO — Migración bloqueada por conflictos críticos</div>
              <ul style="margin:6px 0 0 18px; padding:0;">
                <?php foreach ($pf['blockers'] as $b): ?>
                  <li><?= $h((string) $b['mensaje']) ?></li>
                <?php endforeach; ?>
              </ul>
            </div>
          <?php elseif ($pf['status'] === 'yellow'): ?>
            <div class="semaforo sem-yellow">
              <div class="sem-head"><span class="sem-dot"></span> SEMÁFORO AMARILLO — Revisión obligatoria antes de "Migrar Todo Ahora"</div>
              <div style="font-size:.86rem;">Se detectaron advertencias preventivas para evitar aulas duplicadas. Podés unificarlas ahora en 1 clic o confirmar explícitamente cada punto para habilitar la migración:</div>
              <?php foreach ($pf['warnings'] as $w): ?>
                <div class="warn-card">
                  <div style="margin-bottom:6px;"><strong>⚠</strong> <?= $h((string) $w['mensaje']) ?></div>
                  <div class="between">
                    <label class="check-row" style="margin:0; font-weight:600; color:#78350F;">
                      <input type="checkbox" class="chk-ack-warn" name="ack_warnings[]" value="<?= $h((string) $w['id']) ?>" onchange="updateMigrateNowState()">
                      <span>Revisé esta advertencia y confirmo que deben procesarse así</span>
                    </label>
                    <?php if (!empty($w['materias_codigos'])): ?>
                      <button type="button" class="btn-preview btn-sm"
                        data-codes="<?= $h(implode(',', $w['materias_codigos'])) ?>"
                        data-title="<?= $h((string) ($w['nombre_sugerido'] ?? 'Aula Común')) ?>"
                        onclick="openInlineUnifyModalFromWarning(this)">
                        Unificar ahora en 1 aula
                      </button>
                    <?php endif; ?>
                  </div>
                </div>
              <?php endforeach; ?>
            </div>
          <?php else: ?>
            <div class="semaforo sem-green">
              <div class="sem-head"><span class="sem-dot"></span> SEMÁFORO VERDE — Sin conflictos ni posibles duplicados</div>
              <div style="font-size:.86rem;">Todo verificado. Podés ejecutar la migración global en 1 clic sin aprobar materia por materia.</div>
            </div>
          <?php endif; ?>

          <?php if ($dry instanceof SyncReport): ?>
            <div class="box-soft">
              <div style="font-weight:600; color:var(--unm-navy); margin-bottom:8px;">Resumen de Validación del Lote (Simulación):</div>
              <div class="row" style="margin-bottom:10px;">
                <?php foreach ($dry->summary() as $tipo => $cant): ?>
                  <span class="badge"><?= $h($tipo) ?>: <?= $cant ?></span>
                <?php endforeach; ?>
              </div>
              <details>
                <summary style="cursor:pointer; font-size:.84rem; color:var(--unm-navy); font-weight:500;">Ver detalle completo de las <?= count($dry->actions()) ?> acciones planificadas</summary>
                <table style="margin-top:8px;">
                  <thead><tr><th>Acción</th><th>Clave</th><th>Detalle</th></tr></thead>
                  <tbody>
                  <?php foreach ($dry->actions() as $a): ?>
                    <tr><td><code><?= $h($a->tipo) ?></code></td><td><code><?= $h($a->clave) ?></code></td><td><?= $h($a->detalle) ?></td></tr>
                  <?php endforeach; ?>
                  </tbody>
                </table>
              </details>
            </div>
          <?php endif; ?>

          <div class="row">
            <button type="submit" id="btn-migrate-now" name="accion" value="migrate_global_now" class="btn-ok"
              <?= $pf['status'] !== 'green' ? 'disabled' : '' ?>>
              Confirmar y Migrar Todo Ahora (<?= count($selectedAulasObj) ?> aulas)
            </button>
          </div>
        </form>
      </div>
    <?php endif; ?>

  <?php /* ===================== SECCIÓN 3: ESTADO MOODLE ===================== */ ?>
  <?php elseif ($activeSection === 'moodle'): ?>
    <div class="card">
      <div class="between" style="margin-bottom:12px;">
        <div>
          <h2 style="margin:0;">Estado Actual de Moodle 5.x</h2>
          <div class="muted"><?= $h($moodle->getName()) ?> · <?= count($moodleCategories) ?> categorías · <?= count($moodleCourses) ?> cursos</div>
        </div>
        <?php if ($moodle instanceof MoodleMockAdapter): ?>
          <form method="post">
            <input type="hidden" name="accion" value="reset_mock">
            <input type="hidden" name="section" value="moodle">
            <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
            <button type="submit" class="btn-danger">Reiniciar Entorno de Pruebas</button>
          </form>
        <?php endif; ?>
      </div>

      <div class="box-soft" style="margin-bottom:16px;">
        <div style="font-weight:600; color:var(--unm-navy); margin-bottom:6px;">Categorías Disponibles en Moodle:</div>
        <div class="row">
          <?php foreach ($moodleCategories as $cat): ?>
            <span class="badge b-grupos">#<?= $cat['id'] ?> · <?= $h($cat['path']) ?></span>
          <?php endforeach; ?>
        </div>
      </div>

      <table>
        <thead><tr><th>ID</th><th>Curso</th><th>Categoría</th><th>Grupos</th><th>Matriculados</th></tr></thead>
        <tbody>
        <?php foreach ($moodleCourses as $c): ?>
          <?php
            $grps = $moodle->getCourseGroups($c['id']);
            $enrs = $moodle->getEnrolledUsers($c['id']);
            $activos = count(array_filter($enrs, static fn (array $e): bool => !$e['suspended']));
            $susp = count($enrs) - $activos;
          ?>
          <tr>
            <td><code>#<?= $c['id'] ?></code></td>
            <td><strong><?= $h($c['fullname']) ?></strong><br><code><?= $h($c['shortname']) ?></code></td>
            <td><?= $h($categoriesById[$c['categoryid']]['path'] ?? ('#' . $c['categoryid'])) ?></td>
            <td>
              <?php if ($grps === []): ?><span class="muted">Sin grupos</span>
              <?php else: foreach ($grps as $g): ?>
                <span class="badge b-grupos" style="margin:2px 3px 2px 0;"><?= $h($g['name']) ?> (<?= count($g['members']) ?>)</span>
              <?php endforeach; endif; ?>
            </td>
            <td>
              <span class="badge b-create"><?= $activos ?> activos</span>
              <?php if ($susp > 0): ?><span class="badge b-suspend"><?= $susp ?> susp.</span><?php endif; ?>
            </td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>

    <?php $vinculosGuarani = $guarani->getVinculacionesMoodle($selectedCiclo); ?>
    <div class="card">
      <h2>Relaciones Reflejadas en SIU-Guaraní (Comisión ↔ Campus Virtual)</h2>
      <p class="desc">Cada migración persiste automáticamente en SIU-Guaraní (Plataforma Virtual) la relación entre cada comisión y su curso/grupo del Campus Virtual para mantener coherencia de datos.</p>
      <?php if ($vinculosGuarani === []): ?>
        <div class="muted">Todavía no hay vinculaciones registradas en SIU-Guaraní para el período <code><?= $h($selectedCiclo) ?></code>. Al ejecutar una migración individual o global aparecerán acá.</div>
      <?php else: ?>
        <table>
          <thead><tr><th>Comisión SIU-Guaraní</th><th>Curso Campus Virtual</th><th>Grupo Asignado</th><th>Última Sincronización</th></tr></thead>
          <tbody>
          <?php foreach ($vinculosGuarani as $v): ?>
            <tr>
              <td><code><?= $h((string) $v['comision_id']) ?></code></td>
              <td><span class="badge b-enrol">#<?= (int) $v['moodle_course_id'] ?></span> <code><?= $h((string) $v['moodle_course_shortname']) ?></code></td>
              <td>
                <?php if (!empty($v['moodle_group_id'])): ?>
                  <span class="badge b-grupos">#<?= (int) $v['moodle_group_id'] ?> · <?= $h((string) ($v['moodle_group_name'] ?? '')) ?></span>
                <?php else: ?>
                  <span class="muted">Sin grupo (aula individual)</span>
                <?php endif; ?>
              </td>
              <td class="muted"><?= $h((string) ($v['synced_at'] ?? '')) ?></td>
            </tr>
          <?php endforeach; ?>
          </tbody>
        </table>
      <?php endif; ?>
    </div>
  <?php endif; ?>
</main>

<!-- MODAL: VENTANA DE SELECCIÓN DE CATEGORÍAS DE MOODLE -->
<div id="cat-modal" class="modal-backdrop hidden" onclick="if(event.target===this) closeCatModal()">
  <div class="modal">
    <div class="modal-head">
      <h3>Seleccionar Categoría / Subcategoría de Moodle</h3>
      <button type="button" class="btn-muted btn-sm" onclick="closeCatModal()">Cerrar</button>
    </div>
    <div class="modal-body">
      <input type="search" id="cat-modal-search" placeholder="Buscar categoría (ej: 1° Cuatrimestre 2026, Anual...)" oninput="filterCatModal(this.value)">
      <div id="cat-modal-list">
        <?php foreach ($moodleCategories as $cat): ?>
          <button type="button" class="cat-option" data-search="<?= $h(mb_strtolower($cat['path'] . ' ' . $cat['idnumber'])) ?>"
            onclick="selectCategory(<?= $cat['id'] ?>, <?= $h(json_encode($cat['path'], JSON_UNESCAPED_UNICODE)) ?>)">
            <span><?= $h($cat['path']) ?></span>
            <span class="badge">ID #<?= $cat['id'] ?></span>
          </button>
        <?php endforeach; ?>
      </div>
    </div>
  </div>
</div>

<!-- MODAL: UNIFICAR MATERIAS INLINE DESDE PASO 2 / SEMÁFORO PASO 3 -->
<div id="unify-modal" class="modal-backdrop hidden" onclick="if(event.target===this) closeInlineUnifyModal()">
  <div class="modal">
    <div class="modal-head">
      <h3>Unificar Materias Transversales en 1 Aula</h3>
      <button type="button" class="btn-muted btn-sm" onclick="closeInlineUnifyModal()">Cerrar</button>
    </div>
    <div class="modal-body">
      <form method="post" id="form-unify-modal">
        <input type="hidden" name="accion" value="save_inter_carrera">
        <input type="hidden" name="section" value="global">
        <input type="hidden" name="return_step" value="<?= $globalStep ?>">
        <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">

        <div class="box-soft">
          <label style="margin-bottom:4px;">Materias a unificar:</label>
          <div id="unify-modal-codes-list" class="row"></div>
          <div id="unify-modal-hidden-inputs"></div>
        </div>

        <label>Destino en Moodle</label>
        <div class="radio-group">
          <label class="radio-pill"><input type="radio" name="destino_modo" value="find_or_create" checked onchange="toggleModalUnifyDestino()"> Buscar por nombre o crear</label>
          <label class="radio-pill"><input type="radio" name="destino_modo" value="existing" onchange="toggleModalUnifyDestino()"> Curso existente</label>
          <label class="radio-pill"><input type="radio" name="destino_modo" value="create" onchange="toggleModalUnifyDestino()"> Crear nuevo</label>
        </div>

        <div id="um-existing" class="hidden">
          <label for="um-course">Curso existente en Moodle</label>
          <select id="um-course" name="moodle_course_id">
            <?php foreach ($moodleCourses as $c): ?>
              <option value="<?= $c['id'] ?>">#<?= $c['id'] ?> — <?= $h($c['fullname']) ?> [<?= $h($c['shortname']) ?>]</option>
            <?php endforeach; ?>
          </select>
        </div>

        <div id="um-new">
          <label for="um-fullname">Nombre del aula unificada</label>
          <input type="text" id="um-fullname" name="aula_fullname" required>
          <label for="um-shortname">Nombre corto</label>
          <input type="text" id="um-shortname" name="aula_shortname" required>
          <input type="hidden" name="moodle_category_id" value="<?= $defaultCatId ?>">
        </div>

        <label class="check-row"><input type="checkbox" name="crear_grupos_por_comision" value="1" checked><span>Convertir cada comisión en un grupo dentro del curso</span></label>
        <div class="row">
          <button type="submit" class="btn-apply">Guardar Unificación</button>
          <button type="button" class="btn-muted" onclick="closeInlineUnifyModal()">Cancelar</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- MODAL: UNIFICAR COMISIONES EN GRUPOS DENTRO DE UN AULA TRANSVERSAL -->
<div id="group-comisiones-modal" class="modal-backdrop hidden" onclick="if(event.target===this) closeGroupComisionesModal()">
  <div class="modal">
    <div class="modal-head">
      <h3 id="gcm-title">Unificar Comisiones en Grupos</h3>
      <button type="button" class="btn-muted btn-sm" onclick="closeGroupComisionesModal()">Cerrar</button>
    </div>
    <div class="modal-body">
      <form method="post" id="form-group-comisiones">
        <input type="hidden" name="accion" value="add_grupo_comisiones">
        <input type="hidden" name="section" value="global">
        <input type="hidden" id="gcm-return-step" name="return_step" value="1">
        <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
        <input type="hidden" id="gcm-rule-id" name="rule_id" value="">

        <p class="muted" style="margin-top:0;">
          Seleccioná 2 o más comisiones de las materias unificadas para combinarlas en un mismo grupo de estudiantes en el Campus Virtual (ej. <code>C1-M1-L1</code>).
          Las comisiones que queden sin agrupar se migrarán como grupos individuales. Los docentes acceden transversalmente a todo el curso.
        </p>

        <div class="box-soft scroll-list" id="gcm-comisiones-box"></div>

        <label for="gcm-nombre">Nombre del grupo unificado (generado automáticamente)</label>
        <input type="text" id="gcm-nombre" name="grupo_nombre" placeholder="Ej: ECO-A-COM-A-ABO-A" required>

        <div id="gcm-existing-group-wrap" class="hidden">
          <label for="gcm-existing-group">Vincular a un grupo ya existente en el Campus Virtual (opcional)</label>
          <select id="gcm-existing-group" name="moodle_group_id">
            <option value="">— Automático: buscar por nombre o crear grupo nuevo —</option>
          </select>
        </div>

        <div class="row">
          <button type="submit" id="gcm-submit" class="btn-apply" disabled>Guardar Grupo Unificado</button>
          <button type="button" class="btn-muted" onclick="closeGroupComisionesModal()">Cancelar</button>
        </div>
      </form>
    </div>
  </div>
</div>

<!-- TOUR AUTOASISTIDO INICIAL -->
<div id="tour-backdrop" class="tour-backdrop hidden" onclick="endGuidedTour(false)"></div>
<div id="tour-popover" class="tour-popover hidden" role="dialog" aria-modal="true" aria-labelledby="tour-title">
  <div class="tour-top">
    <span id="tour-step-badge" class="tour-step-badge">Paso 1 de 6</span>
    <button type="button" class="btn-muted btn-sm" onclick="endGuidedTour(true)">Omitir</button>
  </div>
  <h3 id="tour-title" class="tour-title"></h3>
  <div id="tour-body" class="tour-body"></div>
  <div id="tour-tip" class="tour-tip hidden"></div>
  <div class="tour-foot" style="margin-top:12px;">
    <label class="check-row" style="margin:0; font-size:.76rem; color:var(--muted);">
      <input type="checkbox" id="tour-dont-show" checked>
      <span>No mostrar automáticamente</span>
    </label>
    <div class="row">
      <button type="button" id="tour-prev" class="btn-muted btn-sm" onclick="prevTourStep()">Anterior</button>
      <button type="button" id="tour-next" class="btn-apply btn-sm" onclick="nextTourStep()">Siguiente →</button>
    </div>
  </div>
</div>

<footer class="unm-footer">
  <div class="unm-footer-inner">
    <div><strong>Dirección de Entornos Virtuales</strong> · Secretaría de Tecnologías de la Información y Comunicaciones · <strong>Universidad Nacional de Moreno</strong></div>
    <div>Reglas activas: DNI → username · Bajas → suspender matrícula</div>
  </div>
</footer>

<script>
const MATERIAS_DATA = <?= json_encode($materiasJsPayload, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const INTER_RULES_GROUPS = <?= json_encode($interRulesGroupsJs, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;
const CICLO_ACTIVO = <?= json_encode($selectedCiclo, JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT) ?>;

let catTargetInputId = null;
let catTargetDisplayId = null;

function openCatModal(inputId, displayId) {
  catTargetInputId = inputId;
  catTargetDisplayId = displayId;
  const s = document.getElementById('cat-modal-search');
  if (s) { s.value = ''; filterCatModal(''); }
  document.getElementById('cat-modal').classList.remove('hidden');
}
function closeCatModal() {
  document.getElementById('cat-modal').classList.add('hidden');
}
function filterCatModal(q) {
  const needle = (q || '').toLowerCase().trim();
  document.querySelectorAll('#cat-modal-list .cat-option').forEach(btn => {
    const txt = btn.getAttribute('data-search') || '';
    btn.classList.toggle('hidden', needle !== '' && !txt.includes(needle));
  });
}
function selectCategory(id, path) {
  const inp = document.getElementById(catTargetInputId);
  const disp = document.getElementById(catTargetDisplayId);
  if (inp) inp.value = String(id);
  if (disp) disp.textContent = String(path);
  closeCatModal();
}

function toggleMateriaDestino() {
  const checked = document.querySelector('input[name="destino_modo"]:checked');
  if (!checked) return;
  const ex = document.getElementById('mat-dest-existing');
  const nw = document.getElementById('mat-dest-new');
  if (ex) ex.classList.toggle('hidden', checked.value !== 'existing');
  if (nw) nw.classList.toggle('hidden', checked.value === 'existing');
}

function renderMateriaComisiones() {
  const sel = document.getElementById('mat-select');
  const box = document.getElementById('mat-comisiones-list');
  if (!sel || !box) return;
  const data = MATERIAS_DATA[sel.value];
  box.textContent = '';
  if (!data || !data.comisiones.length) {
    const empty = document.createElement('span');
    empty.className = 'muted';
    empty.textContent = 'Sin comisiones en este período.';
    box.appendChild(empty);
    return;
  }
  data.comisiones.forEach(c => {
    const lbl = document.createElement('label');
    lbl.className = 'check-row';
    lbl.style.margin = '4px 0';
    const chk = document.createElement('input');
    chk.type = 'checkbox';
    chk.name = 'comision_ids[]';
    chk.value = String(c.id);
    chk.checked = true;
    const sp = document.createElement('span');
    sp.appendChild(document.createTextNode(String(c.nombre) + ' '));
    const code = document.createElement('code');
    code.textContent = String(c.codigo);
    sp.appendChild(code);
    lbl.appendChild(chk);
    lbl.appendChild(sp);
    box.appendChild(lbl);
  });
  const chkGrupos = document.getElementById('mat-usar-grupos');
  if (chkGrupos) chkGrupos.checked = data.comisiones.length > 1;
  const fn = document.getElementById('mat-fullname');
  const sn = document.getElementById('mat-shortname');
  if (fn) fn.value = `${data.nombre} (${CICLO_ACTIVO})`;
  if (sn) sn.value = `${data.codigo}-${CICLO_ACTIVO}`;
}

function togglePaso1Destino() {
  const checked = document.querySelector('input[name="destino_modo"]:checked');
  if (!checked) return;
  const ex = document.getElementById('p1-existing');
  const nw = document.getElementById('p1-new');
  if (ex) ex.classList.toggle('hidden', checked.value !== 'existing');
  if (nw) nw.classList.toggle('hidden', checked.value === 'existing');
}

function filterUnificarList(q) {
  const needle = (q || '').toLowerCase().trim();
  document.querySelectorAll('.uni-item').forEach(el => {
    const txt = el.getAttribute('data-text') || '';
    el.classList.toggle('hidden', needle !== '' && !txt.includes(needle));
  });
}

function toggleAllAulas(state) {
  document.querySelectorAll('.chk-aula').forEach(c => { c.checked = state; });
}

function updateInlineUnifyBtn() {
  const picks = Array.from(document.querySelectorAll('.chk-unify-pick:checked'));
  const bar = document.getElementById('inline-unify-bar');
  const msg = document.getElementById('inline-unify-msg');
  const badges = document.getElementById('inline-unify-badges');
  const btn = document.getElementById('btn-unify-inline');
  if (!bar || !msg || !badges || !btn) return;

  if (picks.length === 0) {
    bar.classList.add('hidden');
    return;
  }

  bar.classList.remove('hidden');
  badges.textContent = '';
  picks.forEach(p => {
    const b = document.createElement('span');
    b.className = 'badge b-inter';
    b.textContent = `${p.getAttribute('data-name') || ''} (${p.value} · ${p.getAttribute('data-carrera') || ''})`;
    badges.appendChild(b);
  });

  if (picks.length === 1) {
    msg.textContent = '1 materia marcada para unificar — tildá al menos 1 materia más para agruparlas en el mismo curso:';
    btn.textContent = 'Seleccioná al menos 2 materias';
    btn.disabled = true;
  } else {
    msg.textContent = `Estas ${picks.length} materias se van a unificar juntas en un único curso del Campus Virtual:`;
    btn.textContent = `Unificar estas ${picks.length} materias en 1 aula...`;
    btn.disabled = false;
  }
}

function clearInlineUnifyPicks() {
  document.querySelectorAll('.chk-unify-pick:checked').forEach(p => { p.checked = false; });
  updateInlineUnifyBtn();
}

function populateUnifyModal(codes, suggestedTitle) {
  const list = document.getElementById('unify-modal-codes-list');
  const hidden = document.getElementById('unify-modal-hidden-inputs');
  list.textContent = '';
  hidden.textContent = '';
  codes.forEach(code => {
    const badge = document.createElement('span');
    badge.className = 'badge b-inter';
    badge.textContent = code;
    list.appendChild(badge);
    const inp = document.createElement('input');
    inp.type = 'hidden';
    inp.name = 'materias_codigos[]';
    inp.value = code;
    hidden.appendChild(inp);
  });
  const fn = document.getElementById('um-fullname');
  const sn = document.getElementById('um-shortname');
  if (fn) fn.value = suggestedTitle || 'Aula Común Inter-carrera';
  if (sn) sn.value = (suggestedTitle || 'COMUN').toUpperCase().replace(/[^A-Z0-9]+/g, '-').replace(/^-|-$/g, '').slice(0, 18);
  document.getElementById('unify-modal').classList.remove('hidden');
}

function openInlineUnifyModal() {
  const picks = Array.from(document.querySelectorAll('.chk-unify-pick:checked'));
  if (picks.length < 2) return;
  const codes = picks.map(p => p.value);
  const firstName = picks[0].getAttribute('data-name') || 'Materia';
  populateUnifyModal(codes, `${firstName} - Aula Común`);
}

function openInlineUnifyModalFromWarning(btn) {
  const codes = (btn.getAttribute('data-codes') || '').split(',').filter(Boolean);
  const title = btn.getAttribute('data-title') || 'Aula Común';
  if (codes.length < 2) return;
  populateUnifyModal(codes, title);
}

function closeInlineUnifyModal() {
  document.getElementById('unify-modal').classList.add('hidden');
}

function toggleModalUnifyDestino() {
  const checked = document.querySelector('#form-unify-modal input[name="destino_modo"]:checked');
  if (!checked) return;
  document.getElementById('um-existing').classList.toggle('hidden', checked.value !== 'existing');
  document.getElementById('um-new').classList.toggle('hidden', checked.value === 'existing');
  const fn = document.getElementById('um-fullname');
  const sn = document.getElementById('um-shortname');
  if (fn) fn.required = checked.value !== 'existing';
  if (sn) sn.required = checked.value !== 'existing';
}

function updateMigrateNowState() {
  const btn = document.getElementById('btn-migrate-now');
  if (!btn) return;
  const warns = Array.from(document.querySelectorAll('.chk-ack-warn'));
  if (warns.length === 0) return;
  btn.disabled = !warns.every(w => w.checked);
}

function openGroupComisionesModal(ruleId, returnStep) {
  const data = INTER_RULES_GROUPS[ruleId];
  if (!data) return;
  document.getElementById('gcm-rule-id').value = ruleId;
  document.getElementById('gcm-return-step').value = String(returnStep || 1);
  document.getElementById('gcm-title').textContent = 'Unificar Comisiones — ' + data.title;

  const box = document.getElementById('gcm-comisiones-box');
  box.textContent = '';

  data.materias.forEach(mat => {
    const hdr = document.createElement('div');
    hdr.className = 'carrera-title';
    hdr.textContent = `${mat.nombre} (${mat.carrera} · ${mat.codigo})`;
    box.appendChild(hdr);

    if (!mat.comisiones.length) {
      const em = document.createElement('div');
      em.className = 'muted';
      em.textContent = 'Sin comisiones en este período.';
      box.appendChild(em);
      return;
    }

    mat.comisiones.forEach(c => {
      const lbl = document.createElement('label');
      lbl.className = 'check-row';
      lbl.style.margin = '4px 0';

      const chk = document.createElement('input');
      chk.type = 'checkbox';
      chk.className = 'gcm-com-chk';
      chk.name = 'comision_ids[]';
      chk.value = String(c.id);
      chk.setAttribute('data-code', String(c.codigo));
      if (c.assigned_to) {
        chk.disabled = true;
      } else {
        chk.addEventListener('change', updateGroupComisionesAutoName);
      }

      const sp = document.createElement('span');
      sp.appendChild(document.createTextNode(`${c.nombre} `));
      const codeEl = document.createElement('code');
      codeEl.textContent = String(c.codigo);
      sp.appendChild(codeEl);

      if (c.assigned_to) {
        const b = document.createElement('span');
        b.className = 'badge b-grupos';
        b.style.marginLeft = '6px';
        b.textContent = `Ya en grupo: ${c.assigned_to}`;
        sp.appendChild(b);
      }

      lbl.appendChild(chk);
      lbl.appendChild(sp);
      box.appendChild(lbl);
    });
  });

  // Selector opcional de grupo existente en Campus Virtual
  const wrap = document.getElementById('gcm-existing-group-wrap');
  const sel = document.getElementById('gcm-existing-group');
  sel.textContent = '';
  const defOpt = document.createElement('option');
  defOpt.value = '';
  defOpt.textContent = '— Automático: buscar por nombre o crear grupo nuevo —';
  sel.appendChild(defOpt);

  if (data.existing_moodle_groups && data.existing_moodle_groups.length > 0) {
    data.existing_moodle_groups.forEach(g => {
      const opt = document.createElement('option');
      opt.value = String(g.id);
      opt.textContent = `#${g.id} — ${g.name}`;
      sel.appendChild(opt);
    });
    wrap.classList.remove('hidden');
  } else {
    wrap.classList.add('hidden');
  }

  document.getElementById('gcm-nombre').value = '';
  document.getElementById('gcm-submit').disabled = true;
  document.getElementById('group-comisiones-modal').classList.remove('hidden');
}

function updateGroupComisionesAutoName() {
  const checked = Array.from(document.querySelectorAll('.gcm-com-chk:checked'));
  const codes = checked.map(c => c.getAttribute('data-code') || '').filter(Boolean);
  document.getElementById('gcm-nombre').value = codes.join('-');
  document.getElementById('gcm-submit').disabled = checked.length < 2;
}

function closeGroupComisionesModal() {
  document.getElementById('group-comisiones-modal').classList.add('hidden');
}

document.addEventListener('DOMContentLoaded', () => {
  const matSel = document.getElementById('mat-select');
  if (matSel) {
    matSel.addEventListener('change', renderMateriaComisiones);
    renderMateriaComisiones();
    toggleMateriaDestino();
  }
  if (document.getElementById('p1-existing')) togglePaso1Destino();

  // Lanzar tour autoasistido la primera vez que se ingresa
  try {
    if (localStorage.getItem('unm_sync_tour_done') !== '1') {
      setTimeout(() => startGuidedTour(false), 350);
    }
  } catch (e) {}
});

/* ===================== MOTOR DE TOUR AUTOASISTIDO ===================== */
let tourSteps = [];
let tourIndex = 0;
let tourActiveEl = null;

function buildTourSteps() {
  const steps = [
    {
      selector: '.unm-header',
      title: 'Bienvenido al Sincronizador SIU-Guaraní → Campus Virtual',
      purpose: 'Esta herramienta sincroniza materias, comisiones, docentes, estudiantes y bajas desde SIU-Guaraní hacia el Campus Virtual (Moodle) de la UNM.',
      how: 'En la parte superior derecha ves las versiones detectadas de SIU-Guaraní y Moodle. Las bajas nunca borran notas (suspenden la matrícula) y las relaciones curso/grupo quedan guardadas de vuelta en SIU-Guaraní.',
      tip: 'Podés volver a abrir esta guía en cualquier momento desde el botón "Guía Rápida".'
    },
    {
      selector: '.tabs',
      title: 'Las 3 secciones principales',
      purpose: 'Organiza el trabajo en las dos vías de sincronización más el panel de verificación.',
      how: 'Usá "1. Vía Individual" para migrar una materia puntual o actualizar un estudiante/docente por DNI; "2. Migración Global" para migrar lotes completos; y "3. Estado Campus Virtual" para auditar aulas, grupos y vínculos reflejados en SIU-Guaraní.',
      tip: 'Todas las operaciones cuentan con Simulación previa antes de aplicar cambios reales.'
    },
    {
      selector: '.ciclo-picker',
      title: 'Selector Año Académico y Período',
      purpose: 'Define el recorte temporal de SIU-Guaraní sobre el que estás trabajando.',
      how: 'Elegí primero el Año Académico (ej. 2026) y luego el Período Lectivo disponible (1° Cuatrimestre, 2° Cuatrimestre, 1° Anual, etc.). Toda la pantalla se actualiza automáticamente.',
      tip: ''
    }
  ];

  // Pasos contextuales según la pantalla actual
  if (document.querySelector('.stepper')) {
    steps.push({
      selector: '.stepper',
      title: 'Asistente de Migración Global (3 pasos)',
      purpose: 'Evita duplicar aulas transversales y te permite validar conflictos antes de migrar en bloque.',
      how: 'Paso 1: definí materias transversales y grupos unificados de comisiones. Paso 2: filtrá y seleccioná qué materias migrar. Paso 3: elegí la categoría del Campus Virtual, revisá la Validación y pulsá "Migrar Todo Ahora".',
      tip: ''
    });
  }

  if (document.getElementById('f-dept')) {
    steps.push({
      selector: '#f-dept',
      title: 'Filtros por Departamento Académico y Carrera',
      purpose: 'Te permite acotar la migración global a un Departamento UNM o a una Carrera puntual.',
      how: 'Seleccioná un Departamento o una Carrera para filtrar la tabla. Las aulas transversales compartidas aparecerán como una sola fila seleccionable y sus materias individuales quedarán bloqueadas debajo para impedir duplicados.',
      tip: ''
    });
  }

  if (document.getElementById('form-step2')) {
    steps.push({
      selector: '#form-step2 table',
      title: 'Migrar, Unificar Materias y Unificar Comisiones',
      purpose: 'Desde esta tabla controlás qué entra al lote y podés resolver unificaciones sin cambiar de pantalla.',
      how: 'Columna izquierda ("Migrar"): tildá las aulas que van al lote. Columna derecha ("Unificar en 1 aula"): tildá "Agrupar" en 2+ materias sueltas para unirlas en 1 curso, o usá "Unificar Comisiones" en un aula transversal para combinar comisiones en grupos (ej. C1-M1-L1).',
      tip: 'En aulas con grupos, solo los estudiantes van a grupos; los docentes acceden transversalmente a todo el curso.'
    });
  }

  if (document.getElementById('form-step3-config')) {
    steps.push({
      selector: '#g-cat-display',
      title: 'Categoría del Campus Virtual y Validación',
      purpose: 'Asegura que los cursos se creen en la categoría correcta (ej. Ciclo Lectivo 2026 / 1° Cuatrimestre 2026) y sin colisiones.',
      how: 'Usá "Ventana de Categorías..." para elegir el destino en Moodle. El chequeo preliminar (Verde / Amarillo / Rojo) detecta posibles materias transversales sin unificar antes de habilitar "Confirmar y Migrar Todo Ahora".',
      tip: 'Si aparece una alerta amarilla, podés unificarla en 1 clic o confirmar explícitamente que deben migrar separadas.'
    });
  }

  if (document.getElementById('mat-select')) {
    steps.push({
      selector: '#mat-select',
      title: 'Vía Individual: Migrar 1 Materia',
      purpose: 'Ideal para migrar o actualizar una materia puntual fuera del proceso global.',
      how: 'Elegí la materia, seleccioná sus comisiones (si hay más de 1 se convierten en grupos automáticamente) y decidí si va a un Curso existente o a un Curso nuevo. Probá siempre con "Vista Previa (Simulación)".',
      tip: ''
    });
  }

  if (document.getElementById('usr-dni')) {
    steps.push({
      selector: '#usr-dni',
      title: 'Acción Individual sobre Estudiante o Docente',
      purpose: 'Resuelve altas tardías, cambios de rol, asignación a grupo o bajas puntuales por DNI.',
      how: 'Elegí el curso del Campus Virtual, ingresá el DNI (username en Moodle) y seleccioná la acción: Sincronizar desde Guaraní, Matricular/Actualizar rol, Suspender matrícula o Reactivar.',
      tip: 'Suspender conserva el historial y las calificaciones del estudiante.'
    });
  }

  return steps.filter(s => !s.selector || document.querySelector(s.selector));
}

function startGuidedTour(manual) {
  tourSteps = buildTourSteps();
  if (!tourSteps.length) return;
  tourIndex = 0;
  document.getElementById('tour-backdrop').classList.remove('hidden');
  document.getElementById('tour-popover').classList.remove('hidden');
  renderTourStep();
}

function renderTourStep() {
  clearTourHighlight();
  const step = tourSteps[tourIndex];
  if (!step) return;

  document.getElementById('tour-step-badge').textContent = `Paso ${tourIndex + 1} de ${tourSteps.length}`;
  document.getElementById('tour-title').textContent = step.title;

  const body = document.getElementById('tour-body');
  body.textContent = '';
  const p1 = document.createElement('p');
  const s1 = document.createElement('strong');
  s1.textContent = 'Para qué sirve: ';
  p1.appendChild(s1);
  p1.appendChild(document.createTextNode(step.purpose));
  body.appendChild(p1);

  const p2 = document.createElement('p');
  const s2 = document.createElement('strong');
  s2.textContent = 'Cómo se usa: ';
  p2.appendChild(s2);
  p2.appendChild(document.createTextNode(step.how));
  body.appendChild(p2);

  const tipEl = document.getElementById('tour-tip');
  if (step.tip) {
    tipEl.textContent = step.tip;
    tipEl.classList.remove('hidden');
  } else {
    tipEl.classList.add('hidden');
  }

  document.getElementById('tour-prev').disabled = tourIndex === 0;
  document.getElementById('tour-next').textContent = tourIndex === tourSteps.length - 1 ? 'Finalizar ✓' : 'Siguiente →';

  const target = step.selector ? document.querySelector(step.selector) : null;
  if (target) {
    tourActiveEl = target;
    target.classList.add('tour-highlight');
    target.scrollIntoView({ behavior: 'smooth', block: 'center' });
    setTimeout(() => positionTourPopover(target), 180);
  } else {
    positionTourPopover(null);
  }
}

function positionTourPopover(target) {
  const pop = document.getElementById('tour-popover');
  if (!pop) return;
  const vw = window.innerWidth;
  const vh = window.innerHeight;
  const pw = pop.offsetWidth || 390;
  const ph = pop.offsetHeight || 240;

  if (!target) {
    pop.style.left = Math.max(12, Math.round((vw - pw) / 2)) + 'px';
    pop.style.top = Math.max(12, Math.round((vh - ph) / 2)) + 'px';
    return;
  }

  const rect = target.getBoundingClientRect();
  let top = rect.bottom + 14;
  if (top + ph > vh - 12) {
    top = rect.top - ph - 14;
  }
  if (top < 12) {
    top = Math.max(12, Math.min(vh - ph - 12, Math.round((vh - ph) / 2)));
  }

  let left = rect.left;
  if (left + pw > vw - 12) {
    left = vw - pw - 12;
  }
  if (left < 12) left = 12;

  pop.style.left = Math.round(left) + 'px';
  pop.style.top = Math.round(top) + 'px';
}

function nextTourStep() {
  if (tourIndex < tourSteps.length - 1) {
    tourIndex++;
    renderTourStep();
  } else {
    endGuidedTour(true);
  }
}

function prevTourStep() {
  if (tourIndex > 0) {
    tourIndex--;
    renderTourStep();
  }
}

function clearTourHighlight() {
  if (tourActiveEl) {
    tourActiveEl.classList.remove('tour-highlight');
    tourActiveEl = null;
  }
}

function endGuidedTour(savePreference) {
  clearTourHighlight();
  document.getElementById('tour-backdrop').classList.add('hidden');
  document.getElementById('tour-popover').classList.add('hidden');
  const chk = document.getElementById('tour-dont-show');
  if (savePreference && (!chk || chk.checked)) {
    try { localStorage.setItem('unm_sync_tour_done', '1'); } catch (e) {}
  }
}

window.addEventListener('resize', () => {
  if (tourActiveEl && !document.getElementById('tour-popover').classList.contains('hidden')) {
    positionTourPopover(tourActiveEl);
  }
});
document.addEventListener('keydown', (e) => {
  if (e.key === 'Escape' && !document.getElementById('tour-popover').classList.contains('hidden')) {
    endGuidedTour(false);
  }
});
</script>
</body>
</html>
