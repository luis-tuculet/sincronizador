<?php

declare(strict_types=1);

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Adapters\AdapterFactory;
use App\Adapters\Moodle\MoodleMockAdapter;
use App\Config\Config;
use App\Domain\Mapping\AgrupacionRepository;
use App\Domain\Mapping\MappingResolver;
use App\Sync\SyncEngine;
use App\Sync\SyncReport;

$projectRoot = dirname(__DIR__);
$config = Config::fromEnv($projectRoot);
$guarani = AdapterFactory::createGuarani($config);
$moodle = AdapterFactory::createMoodle($config);
$resolver = new MappingResolver(new AgrupacionRepository($config->mappingsFile));
$engine = new SyncEngine($config, $guarani, $moodle, $resolver);

$ciclos = $guarani->getCiclosLectivos();
$selectedCiclo = (string) ($_POST['ciclo'] ?? $_GET['ciclo'] ?? ($ciclos[0]->id ?? ''));
$report = null;
$error = null;
$notice = null;

if ($_SERVER['REQUEST_METHOD'] === 'POST') {
    $accion = (string) ($_POST['accion'] ?? '');
    $dryRun = ($_POST['modo'] ?? 'dry-run') !== 'apply';

    try {
        if ($accion === 'reset_mock' && $moodle instanceof MoodleMockAdapter) {
            $moodle->reset();
            $notice = 'Estado local Mock de Moodle reiniciado a su estado inicial.';
        } elseif ($accion === 'sync_ciclo') {
            $report = $engine->syncCiclo($selectedCiclo, $dryRun);
        } elseif ($accion === 'sync_aula') {
            $report = $engine->syncAula($selectedCiclo, (string) ($_POST['aula'] ?? ''), $dryRun);
        } elseif ($accion === 'sync_comision') {
            $report = $engine->syncComision($selectedCiclo, (string) ($_POST['comision'] ?? ''), $dryRun);
        } elseif ($accion === 'sync_usuario') {
            $report = $engine->syncUsuario((string) ($_POST['dni'] ?? ''), $dryRun);
        }
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$aulas = [];
if ($selectedCiclo !== '') {
    try {
        $aulas = $engine->previewAulas($selectedCiclo);
    } catch (Throwable $e) {
        $error = $e->getMessage();
    }
}

$h = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
?>
<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Sincronizador SIU-Guaraní 3.22 → Moodle 5.x</title>
  <style>
    :root { --bg:#0f172a; --card:#1e293b; --muted:#94a3b8; --text:#f8fafc; --accent:#38bdf8; --ok:#22c55e; --warn:#f59e0b; --danger:#ef4444; --border:#334155; }
    * { box-sizing:border-box; }
    body { margin:0; font-family:system-ui,-apple-system,Segoe UI,Roboto,sans-serif; background:var(--bg); color:var(--text); line-height:1.45; }
    .wrap { max-width:1180px; margin:0 auto; padding:24px; }
    h1 { margin:0 0 6px; font-size:1.5rem; }
    .sub { color:var(--muted); font-size:.92rem; margin-bottom:20px; }
    .grid { display:grid; grid-template-columns:repeat(auto-fit,minmax(300px,1fr)); gap:16px; margin-bottom:20px; }
    .card { background:var(--card); border:1px solid var(--border); border-radius:10px; padding:16px; }
    .card h2 { margin:0 0 12px; font-size:1.05rem; }
    .badge { display:inline-block; padding:2px 8px; border-radius:999px; font-size:.75rem; font-weight:600; background:#334155; color:#e2e8f0; }
    .b-inter { background:#7c3aed; }
    .b-grupos { background:#0284c7; }
    .b-indiv { background:#475569; }
    .b-suspend { background:var(--danger); }
    .b-create { background:var(--ok); color:#052e16; }
    .b-enrol { background:var(--accent); color:#082f49; }
    label { display:block; font-size:.85rem; color:var(--muted); margin-bottom:4px; }
    select, input[type=text] { width:100%; padding:8px 10px; border-radius:6px; border:1px solid var(--border); background:#0f172a; color:var(--text); margin-bottom:10px; }
    .row { display:flex; gap:8px; flex-wrap:wrap; align-items:center; }
    button { cursor:pointer; border:0; border-radius:6px; padding:8px 14px; font-weight:600; font-size:.86rem; }
    .btn-preview { background:var(--accent); color:#082f49; }
    .btn-apply { background:var(--ok); color:#052e16; }
    .btn-muted { background:#334155; color:#f8fafc; }
    table { width:100%; border-collapse:collapse; font-size:.88rem; }
    th, td { text-align:left; padding:10px; border-bottom:1px solid var(--border); vertical-align:top; }
    th { color:var(--muted); font-weight:600; }
    .alert { padding:12px 14px; border-radius:8px; margin-bottom:16px; font-size:.9rem; }
    .alert-err { background:#450a0a; border:1px solid var(--danger); }
    .alert-ok { background:#052e16; border:1px solid var(--ok); }
    code { background:#0f172a; padding:2px 5px; border-radius:4px; font-size:.82rem; }
  </style>
</head>
<body>
<div class="wrap">
  <h1>Sincronizador SIU-Guaraní 3.22 → Moodle 5.x</h1>
  <div class="sub">
    Guaraní: <code><?= $h($guarani->getName()) ?></code> &nbsp;|&nbsp;
    Moodle: <code><?= $h($moodle->getName()) ?></code> &nbsp;|&nbsp;
    Reglas: <code>DNI → username</code> · <code>Bajas → suspender matrícula</code>
  </div>

  <?php if ($error !== null): ?>
    <div class="alert alert-err"><strong>Error:</strong> <?= $h($error) ?></div>
  <?php endif; ?>
  <?php if ($notice !== null): ?>
    <div class="alert alert-ok"><?= $h($notice) ?></div>
  <?php endif; ?>

  <div class="grid">
    <div class="card">
      <h2>Acción Masiva (Ciclo Lectivo)</h2>
      <form method="post">
        <input type="hidden" name="accion" value="sync_ciclo">
        <label for="ciclo">Ciclo Lectivo</label>
        <select id="ciclo" name="ciclo" onchange="location.href='?ciclo='+encodeURIComponent(this.value)">
          <?php foreach ($ciclos as $c): ?>
            <option value="<?= $h($c->id) ?>" <?= $c->id === $selectedCiclo ? 'selected' : '' ?>>
              <?= $h($c->id . ' — ' . $c->nombre) ?>
            </option>
          <?php endforeach; ?>
        </select>
        <div class="row">
          <button type="submit" name="modo" value="dry-run" class="btn-preview">Vista Previa (Dry-Run)</button>
          <button type="submit" name="modo" value="apply" class="btn-apply">Aplicar Masivo</button>
          <?php if ($moodle instanceof MoodleMockAdapter): ?>
            <button type="submit" name="accion" value="reset_mock" class="btn-muted">Reiniciar Mock</button>
          <?php endif; ?>
        </div>
      </form>
    </div>

    <div class="card">
      <h2>Acción Individual por Usuario (DNI)</h2>
      <form method="post">
        <input type="hidden" name="accion" value="sync_usuario">
        <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
        <label for="dni">DNI (será el username en Moodle)</label>
        <input id="dni" type="text" name="dni" placeholder="Ej: 40100200" required>
        <div class="row">
          <button type="submit" name="modo" value="dry-run" class="btn-preview">Vista Previa DNI</button>
          <button type="submit" name="modo" value="apply" class="btn-apply">Sincronizar DNI</button>
        </div>
      </form>
    </div>
  </div>

  <div class="card" style="margin-bottom:20px;">
    <h2>Aulas Resueltas para <?= $h($selectedCiclo) ?> (Acciones Individuales por Aula / Comisión)</h2>
    <table>
      <thead>
        <tr>
          <th>Aula Destino</th>
          <th>Tipo de Mapeo</th>
          <th>Comisiones / Grupos</th>
          <th>Acciones</th>
        </tr>
      </thead>
      <tbody>
      <?php if ($aulas === []): ?>
        <tr><td colspan="4" style="color:var(--muted);">No hay comisiones registradas para este ciclo.</td></tr>
      <?php endif; ?>
      <?php foreach ($aulas as $aula): ?>
        <?php
          $badgeClass = match ($aula->tipoRegla) {
              'materias_inter_carrera' => 'b-inter',
              'comisiones_como_grupos' => 'b-grupos',
              default => 'b-indiv',
          };
        ?>
        <tr>
          <td>
            <strong><?= $h($aula->fullname) ?></strong><br>
            <code><?= $h($aula->idnumber) ?></code>
          </td>
          <td>
            <span class="badge <?= $badgeClass ?>"><?= $h($aula->tipoRegla) ?></span><br>
            <small style="color:var(--muted);"><?= $aula->usarGrupos ? 'Con grupos por comisión' : 'Sin grupos' ?></small>
          </td>
          <td>
            <?php foreach ($aula->comisiones as $com): ?>
              <div style="margin-bottom:4px;">
                <code><?= $h($com->id) ?></code> <?= $h($com->nombre) ?>
                <form method="post" style="display:inline;">
                  <input type="hidden" name="accion" value="sync_comision">
                  <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
                  <input type="hidden" name="comision" value="<?= $h($com->id) ?>">
                  <button type="submit" name="modo" value="dry-run" class="btn-muted" style="padding:2px 7px;font-size:.74rem;">Preview</button>
                  <button type="submit" name="modo" value="apply" class="btn-apply" style="padding:2px 7px;font-size:.74rem;">Aplicar</button>
                </form>
              </div>
            <?php endforeach; ?>
          </td>
          <td>
            <form method="post" class="row">
              <input type="hidden" name="accion" value="sync_aula">
              <input type="hidden" name="ciclo" value="<?= $h($selectedCiclo) ?>">
              <input type="hidden" name="aula" value="<?= $h($aula->idnumber) ?>">
              <button type="submit" name="modo" value="dry-run" class="btn-preview">Preview Aula</button>
              <button type="submit" name="modo" value="apply" class="btn-apply">Aplicar Aula</button>
            </form>
          </td>
        </tr>
      <?php endforeach; ?>
      </tbody>
    </table>
  </div>

  <?php if ($report instanceof SyncReport): ?>
    <div class="card">
      <h2>Resultado: <?= $h($report->alcance) ?> — <span class="badge"><?= $report->dryRun ? 'DRY-RUN (Vista Previa)' : 'APLICADO' ?></span></h2>
      <div class="row" style="margin-bottom:12px;">
        <?php foreach ($report->summary() as $k => $v): if ($v > 0): ?>
          <span class="badge"><?= $h("{$k}: {$v}") ?></span>
        <?php endif; endforeach; ?>
      </div>
      <table>
        <thead>
          <tr>
            <th>Estado</th>
            <th>Operación</th>
            <th>Clave</th>
            <th>Detalle</th>
          </tr>
        </thead>
        <tbody>
        <?php foreach ($report->actions() as $act): ?>
          <?php
            $cls = match ($act->tipo) {
                'suspend_enrolment' => 'b-suspend',
                'create_category', 'create_course', 'create_group', 'create_user' => 'b-create',
                'enrol_user', 'add_group_member' => 'b-enrol',
                default => '',
            };
          ?>
          <tr>
            <td><?= $act->aplicado ? 'APLICADO' : 'PLAN' ?></td>
            <td><span class="badge <?= $cls ?>"><?= $h($act->tipo) ?></span></td>
            <td><code><?= $h($act->clave) ?></code></td>
            <td><?= $h($act->detalle) ?></td>
          </tr>
        <?php endforeach; ?>
        </tbody>
      </table>
    </div>
  <?php endif; ?>
</div>
</body>
</html>
