#!/usr/bin/env php
<?php

declare(strict_types=1);

/**
 * Prueba de conexiones del sincronizador (solo lectura: no modifica nada en Guaraní ni en Moodle).
 *
 *   php bin/check.php            -> prueba todo
 *   php bin/check.php --dni=XXX  -> además busca esa persona en Guaraní y si tiene clave_moodle
 *
 * Nunca imprime claves, tokens, hashes ni datos personales: solo OK/ERROR y cantidades.
 * Código de salida: 0 si todo está OK, 1 si algo falló.
 */

require_once dirname(__DIR__) . '/src/bootstrap.php';

use App\Config\Config;

$config = Config::fromEnv(dirname(__DIR__));
$opts = getopt('', ['dni:']);
$dni = isset($opts['dni']) ? preg_replace('/[^0-9A-Za-z]/', '', (string) $opts['dni']) : '';

$fallas = 0;
$ok = static function (string $msg): void { echo "  [OK]    {$msg}\n"; };
$warn = static function (string $msg): void { echo "  [AVISO] {$msg}\n"; };
$fail = static function (string $msg) use (&$fallas): void { $fallas++; echo "  [ERROR] {$msg}\n"; };

/** @return array{0:int, 1:mixed} [código HTTP, JSON decodificado] */
$guarani = static function (string $path, array $query = []) use ($config): array {
    $url = $config->guaraniApiUrl . $path . ($query !== [] ? '?' . http_build_query($query) : '');
    $ch = curl_init($url);
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $config->guaraniTimeout,
        CURLOPT_HTTPHEADER => ['Accept: application/json'],
        CURLOPT_HTTPAUTH => $config->guaraniAuth === 'basic' ? CURLAUTH_BASIC : CURLAUTH_DIGEST,
        CURLOPT_USERPWD => $config->guaraniApiUser . ':' . $config->guaraniApiPassword,
    ]);
    $body = curl_exec($ch);
    $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false || $error !== '') {
        throw new RuntimeException("no se pudo conectar: {$error}");
    }
    return [$status, json_decode((string) $body, true)];
};

/** Texto del error que devuelve Guaraní (campo "descripcion"), para entender un 400 */
$detalle = static fn (mixed $body): string => is_array($body) && isset($body['descripcion'])
    ? ' (' . mb_substr((string) $body['descripcion'], 0, 200) . ')'
    : '';

$moodle = static function (string $function, array $params = []) use ($config): array {
    $ch = curl_init($config->moodleUrl . '/webservice/rest/server.php');
    curl_setopt_array($ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_TIMEOUT => $config->moodleTimeout,
        CURLOPT_POST => true,
        CURLOPT_POSTFIELDS => http_build_query(['wstoken' => $config->moodleWsToken, 'wsfunction' => $function, 'moodlewsrestformat' => 'json'] + $params),
    ]);
    $body = curl_exec($ch);
    $error = curl_error($ch);
    curl_close($ch);
    if ($body === false || $error !== '') {
        throw new RuntimeException("no se pudo conectar: {$error}");
    }
    $data = json_decode((string) $body, true);
    if (!is_array($data)) {
        throw new RuntimeException('respuesta no JSON (¿URL de Moodle incorrecta o REST deshabilitado?)');
    }
    if (isset($data['exception'])) {
        throw new RuntimeException(($data['errorcode'] ?? '') . ': ' . ($data['message'] ?? ''));
    }
    return $data;
};

$driver = static fn (string $dsn): string => strtolower(strstr($dsn, ':', true) ?: '');

// ---------------------------------------------------------------------------------------------
echo "\n1. PHP\n";
echo '  PHP ' . PHP_VERSION . "\n";
version_compare(PHP_VERSION, '8.2.0', '>=') ? $ok('versión 8.2 o superior') : $fail('se necesita PHP 8.2 o superior');
$extensiones = ['curl', 'json', 'mbstring', 'pdo'];
foreach ([$config->guaraniDbDsn, $config->moodleDbDsn] as $dsn) {
    if ($dsn !== '') {
        $extensiones[] = 'pdo_' . $driver($dsn);
    }
}
foreach (array_unique($extensiones) as $ext) {
    extension_loaded($ext) ? $ok("extensión {$ext}") : $fail("falta la extensión {$ext}");
}
extension_loaded('iconv') ? $ok('extensión iconv') : $warn('falta iconv (los nombres de período con acentos quedan menos prolijos)');

// ---------------------------------------------------------------------------------------------
echo "\n2. API REST de SIU-Guaraní\n";
if ($config->guaraniApiUrl === '' || $config->guaraniApiUser === '') {
    $fail('faltan GUARANI_API_URL o GUARANI_API_USER en .env');
} else {
    try {
        [$st] = $guarani('/status');
        match (true) {
            $st === 200 => $ok("GET /status (autenticación {$config->guaraniAuth})"),
            $st === 401 => $fail('GET /status: HTTP 401, usuario/clave incorrectos o GUARANI_API_AUTH no coincide con servidor.ini'),
            $st === 403 => $fail('GET /status: HTTP 403, el usuario no tiene permiso en recursos_usuarios.php'),
            default => $fail("GET /status: HTTP {$st}"),
        };

        [$st, $info] = $guarani('/info');
        $st === 200 ? $ok('GET /info: ' . trim(($info['nombre'] ?? '') . ' ' . ($info['version'] ?? '') . ' (API ' . ($info['api_version'] ?? '?') . ')')) : $warn("GET /info: HTTP {$st}");

        [$st, $comisiones] = $guarani('/comisiones', ['limit' => 5]);
        $comisionId = null;
        if ($st === 200 && is_array($comisiones)) {
            $ok('GET /comisiones: ' . count($comisiones) . ' comisiones en la primera página');
            $comisionId = isset($comisiones[0]['comision']) ? (string) $comisiones[0]['comision'] : null;
        } else {
            $fail("GET /comisiones: HTTP {$st}" . $detalle($comisiones));
        }

        // Períodos lectivos que aparecen en las comisiones activas (de ahí salen los ciclos del sincronizador)
        [$st, $muestra] = $guarani('/comisiones', ['limit' => $config->guaraniPageSize, 'page' => 1]);
        if ($st === 200 && is_array($muestra)) {
            $periodos = [];
            foreach ($muestra as $c) {
                $pl = is_array($c['periodo_lectivo'] ?? null) ? $c['periodo_lectivo'] : [];
                $key = (string) ($pl['periodo_lectivo'] ?? '?');
                $periodos[$key] ??= ['nombre' => (string) ($pl['nombre'] ?? ''), 'n' => 0];
                $periodos[$key]['n']++;
            }
            echo '          períodos lectivos en la página 1 (' . count($muestra) . " comisiones):\n";
            foreach (array_slice($periodos, 0, 20, true) as $id => $p) {
                echo "            id {$id}: \"{$p['nombre']}\" ({$p['n']} comisiones)\n";
            }
            if (isset($muestra[0]) && is_array($muestra[0])) {
                echo '          campos de una comisión: ' . implode(', ', array_keys($muestra[0])) . "\n";
                if (is_array($muestra[0]['periodo_lectivo'] ?? null)) {
                    echo '          campos de periodo_lectivo: ' . implode(', ', array_keys($muestra[0]['periodo_lectivo'])) . "\n";
                }
            }
        } else {
            $fail("GET /comisiones?page=1: HTTP {$st}" . $detalle($muestra));
        }

        if ($comisionId !== null) {
            [$st, $docentes] = $guarani("/comisiones/{$comisionId}/docentes");
            if ($st === 200 && is_array($docentes)) {
                $ok('GET /comisiones/{id}/docentes: ' . count($docentes) . ' docentes');
                $resp = array_unique(array_filter(array_map(static fn ($d) => is_array($d) ? (string) ($d['responsabilidad'] ?? '') : '', $docentes)));
                if ($resp !== []) {
                    echo '          responsabilidades vistas: ' . implode(', ', $resp) . "\n";
                }
                if (isset($docentes[0]['docente'])) {
                    [$st] = $guarani('/docentes/' . rawurlencode((string) $docentes[0]['docente']));
                    $st === 200 ? $ok('GET /docentes/{id}') : $fail("GET /docentes/{id}: HTTP {$st}");
                }
            } else {
                $st === 404 ? $warn('GET /comisiones/{id}/docentes: 404 (el período puede no estar activo)') : $fail("GET /comisiones/{id}/docentes: HTTP {$st}");
            }

            [$st, $insc] = $guarani('/inscripciones', ['comision' => $comisionId, 'estado_inscripcion' => 'AP']);
            if ($st === 200 && is_array($insc)) {
                $estados = array_count_values(array_map(static fn ($i) => is_array($i) ? (string) ($i['estado'] ?? '?') : '?', $insc));
                $ok('GET /inscripciones: ' . count($insc) . ' inscripciones (estados: ' . json_encode($estados) . ')');
            } else {
                $fail("GET /inscripciones: HTTP {$st}");
            }
        }

        if ($dni !== '') {
            // Guaraní busca por país + tipo + número de documento, o por usuario: se prueban las formas posibles
            $formas = ['usuario' => ['usuario' => $dni]];
            if ($config->guaraniDocPais !== '' && $config->guaraniDocTipo !== '') {
                $formas = ['documento (GUARANI_DOC_PAIS/TIPO)' => ['pais' => $config->guaraniDocPais, 'tipo_documento' => $config->guaraniDocTipo, 'numero_documento' => $dni]] + $formas;
            }
            $personaId = null;
            foreach ($formas as $nombreForma => $query) {
                [$st, $personas] = $guarani('/personas', $query);
                if ($st === 200 && isset($personas[0]['persona'])) {
                    $ok("GET /personas por {$nombreForma}: encontrada");
                    $personaId ??= (string) $personas[0]['persona'];
                } elseif ($st === 200 || $st === 404) {
                    $warn("GET /personas por {$nombreForma}: no la encontró");
                } else {
                    $warn("GET /personas por {$nombreForma}: HTTP {$st}" . $detalle($personas));
                }
            }
            if ($personaId === null) {
                $fail('GET /personas: no se encontró la persona por ninguna forma (configurar GUARANI_DOC_PAIS y GUARANI_DOC_TIPO)');
            } else {
                [$st, $dp] = $guarani('/personas/' . rawurlencode($personaId) . '/datospersonales');
                $st === 200 ? $ok('GET /personas/{id}/datospersonales') : $fail("GET /personas/{id}/datospersonales: HTTP {$st}" . $detalle($dp));
            }
        }

        if ($config->guaraniPlataformaId > 0) {
            [$st, $cursos] = $guarani('/cursos', ['plataforma' => $config->guaraniPlataformaId, 'limit' => 5]);
            if ($st === 200 && is_array($cursos)) {
                $ok('GET /cursos: ' . count($cursos) . ' cursos vinculados (primera página)');
                if (isset($cursos[0]) && !array_key_exists('comisiones', $cursos[0])) {
                    $warn('el listado de /cursos no trae "comisiones": se pedirá el detalle de cada curso (necesita GET cursos/id)');
                }
            } else {
                $fail("GET /cursos: HTTP {$st}");
            }
        } else {
            $warn('GUARANI_PLATAFORMA_ID=0: no se registran vínculos comisión ↔ aula en Guaraní');
        }
    } catch (Throwable $e) {
        $fail('Guaraní: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------------------------
echo "\n3. Base de Guaraní (solo lectura, clave_moodle)\n";
if ($config->guaraniDbDsn === '') {
    $fail('falta GUARANI_DB_DSN: sin esto no se pueden crear usuarios (no se puede migrar la clave)');
} else {
    try {
        $pdo = new PDO($config->guaraniDbDsn, $config->guaraniDbUser, $config->guaraniDbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok('conexión');
        $stmt = $pdo->prepare($config->guaraniDbClaveSql);
        $stmt->execute(['dni' => $dni !== '' ? $dni : '0']);
        $claves = array_filter($stmt->fetchAll(PDO::FETCH_COLUMN), static fn ($c) => is_string($c) && trim($c) !== '');
        $ok('consulta de clave_moodle (permisos correctos)');
        if ($dni !== '') {
            if ($claves === []) {
                $warn('esa persona no tiene clave_moodle (se la crearía igual en Moodle)');
            } else {
                $clave = trim((string) reset($claves));
                $esHash = preg_match('/^\$[0-9a-z]{1,2}\$[^\s]{20,}$/i', $clave) === 1 || preg_match('/^[a-f0-9]{32}$/i', $clave) === 1;
                $esHash ? $ok('tiene clave_moodle con formato de clave encriptada') : $fail('tiene clave_moodle pero NO parece encriptada: no se escribiría');
            }
        }
        // Año académico de cada período lectivo (la API no lo trae)
        if (!empty($periodos)) {
            try {
                $stmt = $pdo->prepare($config->guaraniDbAnioSql);
                foreach (array_keys($periodos) as $plId) {
                    $stmt->execute(['periodo' => (string) $plId]);
                    $anio = $stmt->fetchColumn();
                    echo "          período {$plId} \"{$periodos[$plId]['nombre']}\": año " . ($anio === false ? '(sin dato)' : $anio) . "\n";
                }
                $ok('consulta del año académico de los períodos');
            } catch (Throwable $e) {
                $fail('consulta del año académico (GUARANI_DB_ANIO_SQL): ' . $e->getMessage()
                    . ' -> sin esto el año se toma del nombre del período o el año actual');
            }
        }
        try {
            $pdo->query('SELECT * FROM negocio.mdp_personas LIMIT 1');
            $warn('el usuario puede leer TODA la tabla mdp_personas: conviene limitarlo a las columnas necesarias');
        } catch (Throwable) {
            $ok('el usuario no puede leer el resto de mdp_personas (permisos mínimos)');
        }
    } catch (Throwable $e) {
        $fail('base de Guaraní: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------------------------
echo "\n4. Web Services de Moodle\n";
$funcionesRequeridas = [
    'core_webservice_get_site_info',
    'core_course_get_categories', 'core_course_create_categories',
    'core_course_get_courses', 'core_course_get_courses_by_field', 'core_course_create_courses',
    'core_user_get_users', 'core_user_get_users_by_field', 'core_user_create_users', 'core_user_update_users',
    'core_enrol_get_enrolled_users', 'enrol_manual_enrol_users', 'enrol_manual_unenrol_users',
    'core_role_unassign_roles',
    'core_group_get_course_groups', 'core_group_get_group_members', 'core_group_create_groups',
    'core_group_add_group_members', 'core_group_delete_group_members',
];
if ($config->moodleUrl === '' || $config->moodleWsToken === '') {
    $fail('faltan MOODLE_URL o MOODLE_WS_TOKEN en .env');
} else {
    try {
        $info = $moodle('core_webservice_get_site_info');
        $ok('token válido: Moodle ' . ($info['release'] ?? '?') . ', usuario del servicio "' . ($info['username'] ?? '?') . '"');
        $habilitadas = array_map(static fn ($f) => (string) ($f['name'] ?? ''), $info['functions'] ?? []);
        $faltan = array_values(array_diff($funcionesRequeridas, $habilitadas));
        $faltan === []
            ? $ok('las ' . count($funcionesRequeridas) . ' funciones necesarias están en el servicio')
            : $fail('faltan funciones en el servicio externo: ' . implode(', ', $faltan));
        $moodle('core_course_get_categories');
        $ok('lectura de categorías (permisos del usuario del servicio)');
    } catch (Throwable $e) {
        $fail('Moodle: ' . $e->getMessage());
    }
}

// ---------------------------------------------------------------------------------------------
echo "\n5. Base de Moodle (solo para escribir mdl_user.password)\n";
if ($config->moodleDbDsn === '') {
    $fail('falta MOODLE_DB_DSN: sin esto no se puede migrar la clave al crear usuarios');
} elseif (preg_match('/^[a-z0-9_]*$/i', $config->moodleDbPrefix) !== 1) {
    $fail('MOODLE_DB_PREFIX inválido');
} else {
    try {
        $pdo = new PDO($config->moodleDbDsn, $config->moodleDbUser, $config->moodleDbPassword, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $ok('conexión');
        $tabla = $config->moodleDbPrefix . 'user';
        $pdo->query("SELECT id, deleted FROM {$tabla} WHERE id = 1")->fetchAll();
        $ok("lectura de {$tabla}");
        // No modifica nada: no hay ningún usuario con id -1. Solo verifica el permiso de UPDATE.
        $pdo->exec("UPDATE {$tabla} SET password = password, timemodified = timemodified WHERE id = -1");
        $ok("permiso de UPDATE sobre {$tabla}.password");
    } catch (Throwable $e) {
        $fail('base de Moodle: ' . $e->getMessage());
    }
}

echo "\n" . ($fallas === 0 ? "Todo OK.\n" : "{$fallas} problema(s) para revisar.\n");
exit($fallas === 0 ? 0 : 1);
