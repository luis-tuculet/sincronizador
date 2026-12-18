<?php

declare(strict_types=1);

namespace Tests;

use App\Adapters\Moodle\MoodleMockAdapter;
use App\Domain\Models\Usuario;

/**
 * Escenario base: materia "Algoritmos" (ALG) con dos comisiones -> 1 aula con 2 grupos.
 *   C1: docente 20000001 + estudiante 30000001
 *   C2: docente 20000001 + profesor sin edición 20000002 + estudiante 30000002
 */
final class SyncEngineTest extends TestCase
{
    private const AULA = 'aula:ALG:2026-1C';
    private const CICLO = FakeGuarani::CICLO;

    private function escenarioBase(): FakeGuarani
    {
        $g = new FakeGuarani();
        $g->addMateria('M1', 'ALG', 'Algoritmos');
        $g->addComision('C1', 'COM-01', 'M1', [
            $this->usuario('20000001', 'teacher'),
            $this->usuario('30000001'),
        ]);
        $g->addComision('C2', 'COM-02', 'M1', [
            $this->usuario('20000001', 'teacher'),
            $this->usuario('20000002', 'nonediting_teacher'),
            $this->usuario('30000002'),
        ]);
        return $g;
    }

    // ================================================================ Idempotencia y vista previa

    public function testPrimeraCorridaCreaTodoYLaSegundaNoCambiaNada(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);

        $report = $engine->syncCiclo(self::CICLO, false);
        $this->assertCount(0, $report->errors(), 'la primera corrida no debería tener errores');

        $this->assertCount(4, $m->getEnrolledUsers($this->courseId($m)), 'matriculados');
        $this->assertSame(['20000001', '30000001'], $this->miembros($m, 'grupo:C1'), 'grupo C1');
        $this->assertSame(['20000001', '20000002', '30000002'], $this->miembros($m, 'grupo:C2'), 'grupo C2 (incluye al profesor sin edición)');

        $this->assertCount(0, $this->changes($engine->syncCiclo(self::CICLO, true)), 'la vista previa posterior debería quedar en cero');
        $this->assertCount(0, $this->changes($engine->syncCiclo(self::CICLO, false)), 'una segunda aplicación no debería cambiar nada');
    }

    public function testVistaPreviaNoEscribeNiConsultaClaves(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();

        $report = $this->engine($g, $m)->syncCiclo(self::CICLO, true);

        $this->assertTrue(count($this->actionsOf($report, ['create_course'])) === 1, 'la vista previa debería planificar la creación del aula');
        $this->assertCount(4, $this->actionsOf($report, ['create_user']), 'usuarios planificados');
        $this->assertCount(0, $m->getCourses(), 'no debería haberse creado ningún curso');
        $this->assertSame(null, $m->findUserByUsername('30000001'), 'no debería haberse creado ningún usuario');
        $this->assertSame(0, $g->clavesConsultadas, 'la vista previa no debería consultar clave_moodle a Guaraní');
        $this->assertSame([], $g->links, 'la vista previa no debería escribir vínculos en Guaraní');
    }

    // ================================================================ Bajas (desmatricular, nunca suspender)

    public function testBajaEnGuaraniDesmatriculaYAlVolverSeMatricula(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        $g->replaceUsuario('30000001', $this->usuario('30000001', 'student', false));
        $report = $engine->syncCiclo(self::CICLO, false);
        $this->assertTrue(!$this->estaMatriculado($m, '30000001'), 'baja -> desmatriculado del aula');
        $this->assertSame(['20000001'], $this->miembros($m, 'grupo:C1'), 'y fuera de su grupo');
        $this->assertCount(0, $this->actionsOf($report, ['suspend_enrolment']), 'nunca se suspende');
        $this->assertSame(true, $m->findUserByUsername('30000001') !== null, 'su usuario de Moodle sigue existiendo');

        $g->replaceUsuario('30000001', $this->usuario('30000001'));
        $engine->syncCiclo(self::CICLO, false);
        $this->assertTrue($this->estaMatriculado($m, '30000001'), 'vuelve a estar activo -> se lo matricula de nuevo');
    }

    public function testQuienYaNoFiguraEnLaComisionSeDesmatricula(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        // Desaparecen del padrón de C2 el estudiante y el profesor sin edición (así refleja Guaraní una baja)
        $g->replaceUsuario('30000002', null);
        $g->replaceUsuario('20000002', null);
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertTrue(!$this->estaMatriculado($m, '30000002'), 'estudiante desmatriculado');
        $this->assertTrue(!$this->estaMatriculado($m, '20000002'), 'profesor sin edición desmatriculado');
        $this->assertTrue($this->estaMatriculado($m, '20000001'), 'el docente que sigue en C1 se queda');
        $this->assertCount(2, $this->actionsOf($report, ['unenrol_user']), 'dos bajas');
    }

    public function testCambioDeComisionEntreAulasDistintas(): void
    {
        // Sin agrupar comisiones: cada comisión es un aula propia
        file_put_contents($this->tmpDir . DIRECTORY_SEPARATOR . 'agrupaciones.json', json_encode([
            'global_config' => ['auto_groups_if_multiple_comisiones' => false],
        ]));
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);
        $aulaC1 = 'aula:ALG:COM-01:2026-1C';
        $aulaC2 = 'aula:ALG:COM-02:2026-1C';
        $this->assertTrue($this->estaMatriculado($m, '30000001', $aulaC1), 'arranca en el aula de C1');

        $g->replaceUsuario('30000001', null, 'C1');
        $g->padron['C2'][] = $this->usuario('30000001');
        $engine->syncCiclo(self::CICLO, false);

        $this->assertTrue(!$this->estaMatriculado($m, '30000001', $aulaC1), 'sale del aula vieja');
        $this->assertTrue($this->estaMatriculado($m, '30000001', $aulaC2), 'entra al aula nueva');
    }

    public function testDemasiadasBajasEnUnAulaNoSeAplicanYSeInforman(): void
    {
        $g = $this->escenarioBase();
        foreach (range(1, 6) as $i) {
            $g->padron['C1'][] = $this->usuario('3100000' . $i);
        }
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m, ['maxBajasPorcentaje' => 50]);
        $engine->syncCiclo(self::CICLO, false);

        // Desaparecen 7 de 10 matriculados (por ejemplo, Guaraní devolvió datos incompletos)
        $g->padron['C1'] = [$this->usuario('20000001', 'teacher')];
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertCount(0, $this->actionsOf($report, ['unenrol_user']), 'no se desmatricula a nadie');
        $this->assertCount(1, $report->errors(), 'se informa para revisar');
        $this->assertTrue($this->estaMatriculado($m, '31000001'), 'siguen matriculados');
    }

    public function testSiGuaraniDevuelvePadronVacioNoSeTocaNada(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        $g->padron['C1'] = [];
        $g->padron['C2'] = [];
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertCount(0, $this->changes($report), 'no debería cambiar nada en Moodle');
        $this->assertSame(['20000001', '30000001'], $this->miembros($m, 'grupo:C1'), 'los grupos quedan como estaban');
    }

    public function testSiFallaUnaComisionSeRegistraYElRestoSigue(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        $g->comisionesQueFallan['C2'] = true;
        $g->padron['C1'][] = $this->usuario('30000003'); // alta nueva en la comisión que sí responde
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $report->errors(), 'el error de la comisión queda registrado');
        $this->assertTrue($this->estaMatriculado($m, '30000002'), 'el estudiante de la comisión que falló sigue matriculado');
        $this->assertTrue(in_array('30000002', $this->miembros($m, 'grupo:C2'), true), 'y sigue en su grupo');
        $this->assertSame(false, $this->matricula($m, '30000003')['suspended'], 'el alta de la comisión que respondió se procesa igual');
    }

    // ================================================================ Personas en varias comisiones, roles y grupos

    public function testActivoEnUnaComisionYBajaEnOtraQuedaActivo(): void
    {
        foreach (['activo-primero' => [true, false], 'baja-primero' => [false, true]] as $caso => [$enC1, $enC2]) {
            $g = $this->escenarioBase();
            $g->padron['C1'][] = $this->usuario('30000003', 'student', $enC1);
            $g->padron['C2'][] = $this->usuario('30000003', 'student', $enC2);
            $m = $this->emptyMoodle($caso);

            $this->engine($g, $m)->syncCiclo(self::CICLO, false);

            $this->assertSame(false, $this->matricula($m, '30000003')['suspended'], "{$caso}: debería quedar activo");
            $grupoActivo = $enC1 ? 'grupo:C1' : 'grupo:C2';
            $grupoBaja = $enC1 ? 'grupo:C2' : 'grupo:C1';
            $this->assertTrue(in_array('30000003', $this->miembros($m, $grupoActivo), true), "{$caso}: debería estar en {$grupoActivo}");
            $this->assertTrue(!in_array('30000003', $this->miembros($m, $grupoBaja), true), "{$caso}: no debería estar en {$grupoBaja}");
        }
    }

    public function testCambioDeComisionMueveDeGrupo(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        $g->replaceUsuario('30000001', null, 'C1');
        $g->padron['C2'][] = $this->usuario('30000001');
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertSame(['20000001'], $this->miembros($m, 'grupo:C1'), 'sale del grupo viejo');
        $this->assertTrue(in_array('30000001', $this->miembros($m, 'grupo:C2'), true), 'entra al grupo nuevo');
        $this->assertCount(1, $this->actionsOf($report, ['remove_group_member']), 'una sola baja de grupo');
    }

    public function testCambioDeRolQuitaElRolAnterior(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m);
        $engine->syncCiclo(self::CICLO, false);

        $g->replaceUsuario('30000001', $this->usuario('30000001', 'nonediting_teacher'));
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertSame([4], $this->matricula($m, '30000001')['roleids'], 'debería quedar solo con el rol de profesor sin edición');
        $this->assertCount(1, $this->actionsOf($report, ['unassign_role']), 'se quita el rol de estudiante');
    }

    // ================================================================ Errores aislados y auditoría

    public function testUsuarioSinEmailSeInformaYNoCortaElAula(): void
    {
        $g = $this->escenarioBase();
        $g->padron['C1'][] = $this->usuario('30000005', 'student', true, '');
        $m = $this->emptyMoodle();

        $report = $this->engine($g, $m)->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $report->errors(), 'error por email inválido');
        $this->assertTrue(str_contains($report->errors()[0]->detalle, 'email'), 'el error menciona el email');
        $this->assertSame(null, $m->findUserByUsername('30000005'), 'no se crea el usuario sin email');
        $this->assertSame(false, $this->matricula($m, '30000001')['suspended'], 'el resto del aula se procesa');
    }

    public function testErrorEnUnAulaNoCortaLaCorridaYQuedaEnLaAuditoria(): void
    {
        $g = $this->escenarioBase();
        $g->addMateria('M2', 'SOP', 'Sistemas Operativos');
        $g->addComision('C3', 'COM-03', 'M2', [$this->usuario('20000003', 'teacher'), $this->usuario('30000009')]);
        $moodle = $this->emptyMoodle();
        $flaky = new FlakyMoodle($moodle);
        $flaky->fallarCrearCurso['ALG-2026-1C'] = true;

        $report = $this->engine($g, $flaky)->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $report->errors(), 'un error (el aula ALG)');
        $sop = $moodle->findCourseByIdnumber('aula:SOP:COM-03:2026-1C');
        $this->assertTrue($sop !== null, 'el aula SOP se crea igual');
        $this->assertCount(2, $moodle->getEnrolledUsers((int) $sop['id']), 'matriculados en SOP');

        $audit = $this->auditEntries();
        $this->assertCount(1, $audit, 'una entrada de auditoría');
        $this->assertSame('con_errores', $audit[0]['resultado'], 'resultado en auditoría');
        $this->assertTrue(count($audit[0]['acciones']) > 0, 'la auditoría guarda el detalle de las acciones');
    }

    public function testEjecucionInterrumpidaQuedaEnLaAuditoria(): void
    {
        $g = $this->escenarioBase();
        $flaky = new FlakyMoodle($this->emptyMoodle());
        $flaky->fallarCrearCurso['ALG-2026-1C'] = true;
        $engine = $this->engine($g, $flaky);

        $this->assertThrows('error simulado', fn () => $engine->syncAula(self::CICLO, self::AULA, false));

        $audit = $this->auditEntries();
        $this->assertCount(1, $audit, 'una entrada de auditoría');
        $this->assertSame('abortado', $audit[0]['resultado'], 'resultado en auditoría');
    }

    public function testNoSePermitenDosAplicacionesSimultaneas(): void
    {
        $g = $this->escenarioBase();
        $engine = $this->engine($g, $this->emptyMoodle());

        $lock = fopen($this->tmpDir . DIRECTORY_SEPARATOR . 'sync.lock', 'c');
        $this->assertTrue($lock !== false && flock($lock, LOCK_EX | LOCK_NB), 'el test debería poder tomar el bloqueo');
        try {
            $this->assertThrows('Ya hay otra sincronización', fn () => $engine->syncCiclo(self::CICLO, false));
            $engine->syncCiclo(self::CICLO, true); // la vista previa no necesita bloqueo
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
        $report = $engine->syncCiclo(self::CICLO, false);
        $this->assertCount(0, $report->errors(), 'liberado el bloqueo, se puede aplicar');
        $this->assertTrue($this->changes($report) !== [], 'y aplica los cambios');
    }

    // ================================================================ Clave (clave_moodle de Guaraní, ya encriptada)

    public function testAlCrearElUsuarioSeMigraLaClaveDeGuarani(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();

        $report = $this->engine($g, $m)->syncCiclo(self::CICLO, false);

        $this->assertCount(0, $report->errors(), 'sin errores');
        $this->assertSame(FakeGuarani::hash('30000001'), $m->findUserByUsername('30000001')['password_hash'], 'clave de Guaraní escrita en Moodle');
    }

    public function testSinClaveEnGuaraniSeCreaIgual(): void
    {
        $g = $this->escenarioBase();
        $g->claves['30000001'] = null; // todavía no generó su clave en Guaraní
        $m = $this->emptyMoodle();

        $report = $this->engine($g, $m)->syncCiclo(self::CICLO, false);

        $this->assertCount(0, $report->errors(), 'no es un error');
        $this->assertTrue($this->estaMatriculado($m, '30000001'), 'se crea y matricula igual');
        $this->assertSame(null, $m->findUserByUsername('30000001')['password_hash'], 'queda con la clave aleatoria hasta que la genere en Guaraní');
    }

    public function testClaveSinFormatoEncriptadoNoSeEscribe(): void
    {
        $g = $this->escenarioBase();
        $g->claves['30000001'] = 'clave-en-texto-plano';
        $m = $this->emptyMoodle();

        $report = $this->engine($g, $m)->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $report->errors(), 'se informa para revisar en Guaraní');
        $this->assertSame(null, $m->findUserByUsername('30000001')['password_hash'], 'nunca se escribe texto plano en mdl_user.password');
        $this->assertTrue($this->estaMatriculado($m, '30000001'), 'el usuario se crea y matricula igual');
    }

    public function testCorridaMasivaNoTocaClavesYLaAccionIndividualLaRepara(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m, ['passwordPolicy' => 'on_individual']);
        $engine->syncCiclo(self::CICLO, false);

        // Cambia la clave en Guaraní (y el apellido, para forzar una actualización de datos)
        $g->claves['30000001'] = FakeGuarani::hash('nueva');
        $g->replaceUsuario('30000001', new Usuario('30000001', 'Nombre30000001', 'OtroApellido', 'u30000001@unm.edu.ar'));
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $this->actionsOf($report, ['update_user']), 'se actualizan los datos');
        $this->assertCount(0, $this->actionsOf($report, ['update_password']), 'la corrida masiva no toca la clave');
        $this->assertSame(FakeGuarani::hash('30000001'), $m->findUserByUsername('30000001')['password_hash'], 'la clave sigue igual');

        $engine->syncUsuario('30000001', false);
        $this->assertSame(FakeGuarani::hash('nueva'), $m->findUserByUsername('30000001')['password_hash'], 'la acción individual la sincroniza');
        $this->assertCount(0, $this->changes($engine->syncUsuario('30000001', false)), 'repetirla no cambia nada');
    }

    public function testPoliticaAlwaysSincronizaClavesEnCorridaMasivaSoloSiDifieren(): void
    {
        $g = $this->escenarioBase();
        $m = $this->emptyMoodle();
        $engine = $this->engine($g, $m, ['passwordPolicy' => 'always']);
        $engine->syncCiclo(self::CICLO, false);

        $g->claves['30000002'] = FakeGuarani::hash('otra');
        $report = $engine->syncCiclo(self::CICLO, false);

        $this->assertCount(1, $this->actionsOf($report, ['update_password']), 'solo la clave que cambió');
        $this->assertSame(FakeGuarani::hash('otra'), $m->findUserByUsername('30000002')['password_hash'], 'clave actualizada');
    }

    // ================================================================ Ayudas

    private function courseId(MoodleMockAdapter $m, string $aula = self::AULA): int
    {
        $course = $m->findCourseByIdnumber($aula);
        $this->assertTrue($course !== null, "el aula {$aula} debería existir en Moodle");
        return (int) $course['id'];
    }

    private function estaMatriculado(MoodleMockAdapter $m, string $dni, string $aula = self::AULA): bool
    {
        return isset($m->getEnrolledUsers($this->courseId($m, $aula))[$dni]);
    }

    /** @return array{id:int,suspended:bool,roleids:int[]} */
    private function matricula(MoodleMockAdapter $m, string $dni): array
    {
        $enrolled = $m->getEnrolledUsers($this->courseId($m));
        $this->assertTrue(isset($enrolled[$dni]), "DNI {$dni} debería estar matriculado");
        return $enrolled[$dni];
    }

    /** @return string[] usernames ordenados de los miembros del grupo */
    private function miembros(MoodleMockAdapter $m, string $grupoIdnumber): array
    {
        $courseId = $this->courseId($m);
        $groups = $m->getCourseGroups($courseId);
        $this->assertTrue(isset($groups[$grupoIdnumber]), "el grupo {$grupoIdnumber} debería existir");
        $usernameById = [];
        foreach ($m->getEnrolledUsers($courseId) as $username => $e) {
            $usernameById[(int) $e['id']] = (string) $username;
        }
        $out = array_map(static fn (int $id): string => $usernameById[$id] ?? "id:{$id}", $groups[$grupoIdnumber]['members']);
        sort($out);
        return $out;
    }

    /** @return array<int, array<string, mixed>> */
    private function auditEntries(): array
    {
        if (!is_file($this->auditLogFile())) {
            return [];
        }
        $lines = file($this->auditLogFile(), FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES) ?: [];
        return array_map(static fn (string $l): array => json_decode($l, true), $lines);
    }
}
