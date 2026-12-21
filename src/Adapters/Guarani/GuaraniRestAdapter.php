<?php

declare(strict_types=1);

namespace App\Adapters\Guarani;

use App\Adapters\Contracts\GuaraniAdapterInterface;
use App\Config\Config;
use App\Domain\Models\CicloLectivo;
use App\Domain\Models\Comision;
use App\Domain\Models\Materia;
use App\Domain\Models\Usuario;

/**
 * Adaptador para la API REST v2 de SIU-Guaraní 3.22, armado según el swagger de la instancia UNM
 * (docs/guarani-api.md). Permisos necesarios: ver ese mismo documento (recursos_usuarios.php).
 *
 * Qué sale de dónde:
 * - Ciclos lectivos y materias: no hay endpoint propio; se arman a partir de GET /comisiones
 *   (solo devuelve comisiones ACTIVAS, con su periodo_lectivo y actividad).
 * - Estudiantes: GET /inscripciones?comision=X (inscripciones vigentes = sga_insc_cursada).
 *   Una baja o un cambio de comisión hace que la persona deje de aparecer en esa comisión.
 * - Docentes: GET /comisiones/{id}/docentes (+ GET /docentes/{id} para el email).
 * - Clave: la API no expone mdp_personas.clave_moodle; se lee por PDO de solo lectura (GUARANI_DB_*).
 * - Vínculo comisión ↔ aula: recurso /cursos de la plataforma GUARANI_PLATAFORMA_ID
 *   (id_curso_externo = id del curso de Moodle). Guaraní no guarda el grupo.
 */
final class GuaraniRestAdapter implements GuaraniAdapterInterface
{
    /** @var array<string, array<string, mixed>>|null Comisiones activas por id (una sola lectura por ejecución) */
    private ?array $comisionesCache = null;

    /** @var array<string, array<string, string>>|null código de actividad => [código de propuesta => nombre] */
    private ?array $carrerasCache = null;

    /** @var array<string, array{id_curso_externo:int, comisiones:string[]}>|null Cursos de la plataforma por id_curso */
    private ?array $cursosCache = null;

    /** @var array<string, string> Email por id de docente */
    private array $emailDocenteCache = [];

    /** @var array<string, ?int> Cache en memoria del año académico por período lectivo */
    private array $anioCache = [];
    /** @var array<string, ?string> Cache en memoria de mdp_personas.clave_moodle por DNI */
    private array $claveMoodleCache = [];

    private ?\PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function getName(): string
    {
        return 'SIU-Guaraní 3.22 REST (' . ($this->config->guaraniApiUrl ?: 'sin URL') . ')';
    }

    public function getDetectedVersion(): string
    {
        return 'SIU-Guaraní 3.22 (REST v2)';
    }

    public function getCiclosLectivos(): array
    {
        $nombres = [];
        foreach ($this->comisionesActivas() as $row) {
            $pl = is_array($row['periodo_lectivo'] ?? null) ? $row['periodo_lectivo'] : [];
            $id = (string) ($pl['periodo_lectivo'] ?? '');
            if ($id !== '' && !isset($nombres[$id])) {
                $nombres[$id] = trim((string) ($pl['nombre'] ?? '')) ?: "Período {$id}";
            }
        }

        // anio y periodo forman el sufijo de los shortname (ej. 2026-2-CUATRIMESTRE).
        // Año: de la base de Guaraní (la API no lo trae); si no se puede, del nombre; si no, el año actual.
        $datos = [];
        $usos = [];
        foreach ($nombres as $id => $nombre) {
            $id = (string) $id;
            $anio = $this->anioAcademico($id)
                ?? (preg_match('/\b(?:19|20)\d{2}\b/', $nombre, $m) === 1 ? (int) $m[0] : (int) date('Y'));
            $periodo = self::slug(str_replace((string) $anio, '', $nombre)) ?: $id;
            $datos[$id] = [$anio, $periodo, $nombre];
            $usos["{$anio}-{$periodo}"] = ($usos["{$anio}-{$periodo}"] ?? 0) + 1;
        }

        $result = [];
        foreach ($datos as $id => [$anio, $periodo, $nombre]) {
            if ($usos["{$anio}-{$periodo}"] > 1) {
                $periodo .= '-' . $id; // dos períodos con el mismo nombre: se distinguen por id
            }
            $result[] = new CicloLectivo((string) $id, $anio, $periodo, $nombre);
        }
        usort($result, static fn (CicloLectivo $a, CicloLectivo $b): int => [$b->anio, $a->nombre] <=> [$a->anio, $b->nombre]);
        return $result;
    }

    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array
    {
        $carreras = $this->carrerasPorActividad();
        $materias = [];
        foreach ($this->comisionesActivas($cicloId) as $row) {
            $act = is_array($row['actividad'] ?? null) ? $row['actividad'] : [];
            $codigo = trim((string) ($act['codigo'] ?? ''));
            if ($codigo === '' || isset($materias[$codigo])) {
                continue;
            }
            $props = $carreras[$codigo] ?? [];
            if ($carreraCodigo !== null && $carreraCodigo !== '' && !isset($props[$carreraCodigo])) {
                continue;
            }
            if (count($props) === 1) {
                $carCodigo = (string) array_key_first($props);
                $carNombre = (string) reset($props);
            } elseif (count($props) > 1) {
                $carCodigo = 'VARIAS';
                $carNombre = 'Varias carreras: ' . implode(', ', $props);
            } else {
                $carCodigo = 'GEN';
                $carNombre = 'General';
            }
            $materias[$codigo] = new Materia(
                id: $codigo,
                codigo: $codigo,
                nombre: trim((string) ($act['nombre'] ?? '')) ?: $codigo,
                carreraCodigo: $carCodigo,
                carreraNombre: $carNombre,
            );
        }
        return array_values($materias);
    }

    public function getComisiones(?string $cicloId = null, ?string $materiaId = null): array
    {
        $result = [];
        foreach ($this->comisionesActivas($cicloId) as $id => $row) {
            $act = is_array($row['actividad'] ?? null) ? $row['actividad'] : [];
            $codigoMateria = trim((string) ($act['codigo'] ?? ''));
            if ($materiaId !== null && $materiaId !== '' && $codigoMateria !== $materiaId) {
                continue;
            }
            $pl = is_array($row['periodo_lectivo'] ?? null) ? $row['periodo_lectivo'] : [];
            $nombre = trim((string) ($row['nombre'] ?? '')) ?: "Comisión {$id}";
            $result[] = new Comision(
                id: (string) $id,
                codigo: $nombre,
                nombre: $nombre,
                materiaId: $codigoMateria,
                cicloLectivoId: (string) ($pl['periodo_lectivo'] ?? $cicloId ?? ''),
                turno: is_string($row['turno'] ?? null) ? $row['turno'] : '',
            );
        }
        return $result;
    }

    public function getUsuariosPorComision(string $comisionId): array
    {
        $usuarios = [];
        $id = rawurlencode($comisionId);

        foreach ($this->request('GET', "/comisiones/{$id}/docentes") as $row) {
            if (!is_array($row)) {
                continue;
            }
            $responsabilidad = mb_strtolower(trim((string) ($row['responsabilidad'] ?? '')));
            $usuarios[] = new Usuario(
                dni: self::numeroDocumento((string) ($row['documento'] ?? '')),
                nombre: (string) ($row['nombres'] ?? ''),
                apellido: (string) ($row['apellido'] ?? ''),
                email: $this->emailDocente((string) ($row['docente'] ?? '')),
                rol: in_array($responsabilidad, $this->config->guaraniResponsabilidadesNoEditor, true) ? 'nonediting_teacher' : 'teacher',
                activo: true,
            );
        }

        // AP = aceptadas y pendientes vigentes. Las pendientes vienen como inactivas salvo que
        // GUARANI_ESTADOS_INSCRIPCION_ACTIVOS las incluya.
        foreach ($this->request('GET', '/inscripciones', ['comision' => $comisionId, 'estado_inscripcion' => 'AP']) as $row) {
            if (!is_array($row)) {
                continue;
            }
            if (isset($row['id_comision']) && (string) $row['id_comision'] !== $comisionId) {
                continue;
            }
            $usuarios[] = new Usuario(
                dni: self::numeroDocumento((string) ($row['nro_documento'] ?? '')),
                nombre: (string) ($row['nombres'] ?? ''),
                apellido: (string) ($row['apellido'] ?? ''),
                email: trim((string) ($row['email'] ?? '')),
                rol: 'student',
                activo: in_array(strtoupper(trim((string) ($row['estado'] ?? ''))), $this->config->guaraniEstadosActivos, true),
            );
        }

        return $usuarios;
    }

    public function getUsuarioPorDni(string $dni): ?Usuario
    {
        $dniClean = self::numeroDocumento($dni);
        if ($dniClean === '') {
            return null;
        }
        $contacto = $this->buscarPersona($dniClean);
        if ($contacto === null || !isset($contacto['persona'])) {
            return null;
        }

        $datos = $this->requestOrNull('GET', '/personas/' . rawurlencode((string) $contacto['persona']) . '/datospersonales') ?? [];
        $persona = is_array($datos[0] ?? null) ? $datos[0] : $datos;

        return new Usuario(
            dni: $dniClean,
            nombre: (string) ($persona['nombres'] ?? ''),
            apellido: (string) ($persona['apellido'] ?? ''),
            email: trim((string) ($persona['mail'] ?? '')) ?: trim((string) ($contacto['email'] ?? '')),
            rol: 'student',
            activo: true,
        );
    }

    /**
     * GET /personas exige país + tipo + número de documento juntos, o el usuario de Guaraní.
     * Se prueba por documento (si GUARANI_DOC_PAIS y GUARANI_DOC_TIPO están configurados) y después por usuario = DNI.
     *
     * @return array<string, mixed>|null
     */
    private function buscarPersona(string $dni): ?array
    {
        $consultas = [];
        if ($this->config->guaraniDocPais !== '' && $this->config->guaraniDocTipo !== '') {
            $consultas[] = ['pais' => $this->config->guaraniDocPais, 'tipo_documento' => $this->config->guaraniDocTipo, 'numero_documento' => $dni];
        }
        $consultas[] = ['usuario' => $dni];

        $ultimoError = null;
        $errores = 0;
        foreach ($consultas as $query) {
            try {
                $filas = $this->requestOrNull('GET', '/personas', $query);
            } catch (\RuntimeException $e) {
                $ultimoError = $e;
                $errores++;
                continue;
            }
            if (is_array($filas[0] ?? null) && isset($filas[0]['persona'])) {
                return $filas[0];
            }
        }
        // Si todas las formas de búsqueda dieron error (no "no encontrada"), se informa el error.
        if ($ultimoError !== null && $errores === count($consultas)) {
            throw $ultimoError;
        }
        return null;
    }

    /**
     * Lee negocio.mdp_personas.clave_moodle por la conexión de solo lectura (la API REST no la expone).
     * Un error de conexión se propaga (no se cachea como "sin clave"): así el motor registra el error
     * de ese usuario en lugar de crearlo en Moodle sin su clave de Guaraní.
     */
    public function getClaveMoodle(string $dni): ?string
    {
        $dniClean = self::numeroDocumento($dni);
        if ($dniClean === '') {
            return null;
        }
        if (array_key_exists($dniClean, $this->claveMoodleCache)) {
            return $this->claveMoodleCache[$dniClean];
        }

        $stmt = $this->db()->prepare($this->config->guaraniDbClaveSql);
        $stmt->execute(['dni' => $dniClean]);
        $claves = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $raw) {
            if (is_string($raw) && trim($raw) !== '') {
                $claves[trim($raw)] = true;
            }
        }
        if (count($claves) > 1) {
            throw new \RuntimeException("Hay más de una persona en Guaraní con documento {$dniClean} y claves distintas: revisar a mano.");
        }

        return $this->claveMoodleCache[$dniClean] = $claves === [] ? null : (string) array_key_first($claves);
    }

    /**
     * Año académico de un período lectivo, leído de la base de Guaraní (la API de /comisiones solo trae
     * el nombre, p. ej. "2° Cuatrimestre"). Devuelve null si no hay conexión configurada o la consulta falla:
     * en ese caso se usa el año del nombre o el actual (bin/check.php avisa si la consulta no funciona).
     */
    private function anioAcademico(string $periodoLectivoId): ?int
    {
        if (array_key_exists($periodoLectivoId, $this->anioCache)) {
            return $this->anioCache[$periodoLectivoId];
        }
        if ($this->config->guaraniDbDsn === '') {
            return $this->anioCache[$periodoLectivoId] = null;
        }
        try {
            $stmt = $this->db()->prepare($this->config->guaraniDbAnioSql);
            $stmt->execute(['periodo' => $periodoLectivoId]);
            $valor = $stmt->fetchColumn();
        } catch (\Throwable) {
            $valor = false;
        }
        $anio = is_numeric($valor) && (int) $valor >= 1900 ? (int) $valor : null;
        return $this->anioCache[$periodoLectivoId] = $anio;
    }

    public function registraVinculos(): bool
    {
        return $this->config->guaraniPlataformaId > 0;
    }

    public function getVinculacionesMoodle(?string $cicloId = null): array
    {
        if ($this->config->guaraniPlataformaId <= 0) {
            return [];
        }
        $indexed = [];
        foreach ($this->cursos() as $curso) {
            foreach ($curso['comisiones'] as $comId) {
                $indexed[$comId] = [
                    'comision_id' => $comId,
                    'moodle_course_id' => $curso['id_curso_externo'],
                    'moodle_course_shortname' => '',
                    'moodle_group_id' => null, // Guaraní no guarda el grupo
                    'moodle_group_name' => null,
                    'synced_at' => '',
                ];
            }
        }
        return $indexed;
    }

    public function vincularComisionConCursoMoodle(
        string $comisionId,
        int $moodleCourseId,
        string $moodleCourseShortname,
        ?int $moodleGroupId = null,
        ?string $moodleGroupName = null
    ): array {
        if ($this->config->guaraniPlataformaId <= 0) {
            throw new \RuntimeException('GUARANI_PLATAFORMA_ID no está configurado: no se registra el vínculo en Guaraní.');
        }

        $destino = $this->cursoIdPorCursoMoodle($moodleCourseId);
        if ($destino === null) {
            $this->request('POST', '/cursos', [], [
                'plataforma' => $this->config->guaraniPlataformaId,
                'id_curso_externo' => $moodleCourseId,
            ]);
            $this->cursosCache = null;
            $destino = $this->cursoIdPorCursoMoodle($moodleCourseId);
            if ($destino === null) {
                throw new \RuntimeException("Guaraní aceptó el alta del curso de Moodle #{$moodleCourseId} pero no aparece en GET /cursos.");
            }
        }

        // Si la comisión estaba asociada a otra aula (cambio de agrupación), se la desasocia de esa.
        foreach ($this->cursos() as $idCurso => $curso) {
            $idCurso = (string) $idCurso;
            if ($idCurso !== $destino && in_array($comisionId, $curso['comisiones'], true)) {
                $this->requestOrNull('DELETE', '/cursos/' . rawurlencode($idCurso) . '/comisiones/' . rawurlencode($comisionId));
                $this->cursosCache[$idCurso]['comisiones'] = array_values(array_diff($curso['comisiones'], [$comisionId]));
            }
        }

        $this->request('PUT', '/cursos/' . rawurlencode($destino) . '/comisiones/' . rawurlencode($comisionId));
        if (!in_array($comisionId, $this->cursosCache[$destino]['comisiones'], true)) {
            $this->cursosCache[$destino]['comisiones'][] = $comisionId;
        }

        return [
            'comision_id' => $comisionId,
            'moodle_course_id' => $moodleCourseId,
            'moodle_course_shortname' => $moodleCourseShortname,
            'moodle_group_id' => null,
            'moodle_group_name' => null,
            'synced_at' => date('c'),
        ];
    }

    // ------------------------------------------------------------------ Lecturas con cache

    /** @return array<string, array<string, mixed>> */
    private function comisionesActivas(?string $cicloId = null): array
    {
        if ($this->comisionesCache === null) {
            $this->comisionesCache = [];
            foreach ($this->paginate('/comisiones', ['order' => '+actividad'], 'comision') as $row) {
                $id = (string) ($row['comision'] ?? '');
                if ($id !== '') {
                    $this->comisionesCache[$id] = $row;
                }
            }
        }
        if ($cicloId === null || $cicloId === '') {
            return $this->comisionesCache;
        }
        return array_filter(
            $this->comisionesCache,
            static fn (array $row): bool => (string) ($row['periodo_lectivo']['periodo_lectivo'] ?? '') === $cicloId
        );
    }

    /** @return array<string, array<string, string>> */
    private function carrerasPorActividad(): array
    {
        if ($this->carrerasCache !== null) {
            return $this->carrerasCache;
        }
        $this->carrerasCache = [];
        if (!$this->config->guaraniResolverCarreras) {
            return $this->carrerasCache;
        }
        // Solo sirve para ordenar aulas en subcategorías por carrera: si falla, las materias quedan en "General".
        try {
            $planes = $this->request('GET', '/planes-versiones');
        } catch (\Throwable) {
            return $this->carrerasCache;
        }
        foreach ($planes as $pv) {
            $pvId = (string) ($pv['plan_version'] ?? '');
            $prop = is_array($pv['propuesta'] ?? null) ? $pv['propuesta'] : [];
            $propCodigo = trim((string) ($prop['codigo'] ?? ''));
            if ($pvId === '' || $propCodigo === '') {
                continue;
            }
            try {
                $actividades = $this->request('GET', '/planes-versiones/' . rawurlencode($pvId) . '/actividades');
            } catch (\Throwable) {
                continue;
            }
            foreach ($actividades as $a) {
                $codigo = trim((string) ($a['codigo'] ?? ''));
                if ($codigo !== '') {
                    $this->carrerasCache[$codigo][$propCodigo] = trim((string) ($prop['nombre'] ?? '')) ?: $propCodigo;
                }
            }
        }
        return $this->carrerasCache;
    }

    /** @return array<string, array{id_curso_externo:int, comisiones:string[]}> */
    private function cursos(): array
    {
        if ($this->cursosCache !== null) {
            return $this->cursosCache;
        }
        $this->cursosCache = [];
        foreach ($this->paginate('/cursos', ['plataforma' => $this->config->guaraniPlataformaId], 'id_curso') as $row) {
            $id = (string) ($row['id_curso'] ?? '');
            if ($id === '') {
                continue;
            }
            // El listado puede no traer las comisiones: en ese caso se piden al detalle del curso.
            if (!array_key_exists('comisiones', $row)) {
                $row = $this->request('GET', '/cursos/' . rawurlencode($id));
            }
            $this->cursosCache[$id] = [
                'id_curso_externo' => (int) ($row['id_curso_externo'] ?? 0),
                'comisiones' => array_values(array_map('strval', is_array($row['comisiones'] ?? null) ? $row['comisiones'] : [])),
            ];
        }
        return $this->cursosCache;
    }

    private function cursoIdPorCursoMoodle(int $moodleCourseId): ?string
    {
        foreach ($this->cursos() as $id => $curso) {
            if ($curso['id_curso_externo'] === $moodleCourseId) {
                return (string) $id;
            }
        }
        return null;
    }

    private function emailDocente(string $idDocente): string
    {
        if ($idDocente === '') {
            return '';
        }
        if (!isset($this->emailDocenteCache[$idDocente])) {
            // Si no se puede leer, queda sin email y el motor lo informa como error de ese docente.
            try {
                $docente = $this->requestOrNull('GET', '/docentes/' . rawurlencode($idDocente)) ?? [];
            } catch (\Throwable) {
                $docente = [];
            }
            $this->emailDocenteCache[$idDocente] = trim((string) ($docente['email'] ?? ''));
        }
        return $this->emailDocenteCache[$idDocente];
    }

    /**
     * Recorre un listado paginado (limit/page). Corta cuando una página viene vacía o sin registros nuevos,
     * así funciona aunque el servidor limite el tamaño de página. Guaraní numera las páginas desde 1
     * (page=0 devuelve HTTP 400).
     *
     * @param array<string, mixed> $query
     * @return array<int, array<string, mixed>>
     */
    private function paginate(string $path, array $query, string $idField): array
    {
        $size = $this->config->guaraniPageSize;
        $seen = [];
        $out = [];
        for ($page = 1; $page <= 10000; $page++) {
            $rows = $this->request('GET', $path, $query + ['limit' => $size, 'page' => $page]);
            $nuevos = 0;
            foreach ($rows as $row) {
                if (!is_array($row)) {
                    continue;
                }
                $key = (string) ($row[$idField] ?? md5((string) json_encode($row)));
                if (isset($seen[$key])) {
                    continue;
                }
                $seen[$key] = true;
                $out[] = $row;
                $nuevos++;
            }
            if ($nuevos === 0) {
                break;
            }
        }
        return $out;
    }

    private function db(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->config->guaraniDbDsn === '') {
            throw new \RuntimeException(
                'GUARANI_DB_DSN no está configurado: la API REST de Guaraní no expone mdp_personas.clave_moodle '
                . 'y hace falta para migrar la clave al crear usuarios.'
            );
        }
        $this->pdo = new \PDO($this->config->guaraniDbDsn, $this->config->guaraniDbUser, $this->config->guaraniDbPassword, [
            \PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION,
        ]);
        return $this->pdo;
    }

    // ------------------------------------------------------------------ HTTP

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $jsonBody
     * @return array<int|string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $jsonBody = null): array
    {
        return $this->send($method, $path, $query, $jsonBody, false) ?? [];
    }

    /**
     * Igual que request(), pero un 404 ("no existe") devuelve null en lugar de lanzar error.
     *
     * @param array<string, mixed> $query
     * @return array<int|string, mixed>|null
     */
    private function requestOrNull(string $method, string $path, array $query = []): ?array
    {
        return $this->send($method, $path, $query, null, true);
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $jsonBody
     * @return array<int|string, mixed>|null
     */
    private function send(string $method, string $path, array $query, ?array $jsonBody, bool $allow404): ?array
    {
        if ($this->config->guaraniApiUrl === '') {
            throw new \RuntimeException('GUARANI_API_URL no está configurado en .env');
        }

        $url = $this->config->guaraniApiUrl . $path;
        if ($query !== []) {
            $url .= '?' . http_build_query($query);
        }

        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('No se pudo inicializar cURL para SIU-Guaraní.');
        }

        $headers = ['Accept: application/json'];
        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => $this->config->guaraniTimeout,
        ];
        if ($jsonBody !== null) {
            $headers[] = 'Content-Type: application/json';
            $options[CURLOPT_POSTFIELDS] = json_encode($jsonBody, JSON_UNESCAPED_UNICODE);
        }
        $options[CURLOPT_HTTPHEADER] = $headers;

        if ($this->config->guaraniApiUser !== '') {
            $options[CURLOPT_HTTPAUTH] = $this->config->guaraniAuth === 'basic' ? CURLAUTH_BASIC : CURLAUTH_DIGEST;
            $options[CURLOPT_USERPWD] = $this->config->guaraniApiUser . ':' . $this->config->guaraniApiPassword;
        }

        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        // Los mensajes muestran solo el método y la ruta (sin host ni parámetros con DNI).
        $ref = "{$method} {$path}";
        if ($body === false || $error !== '') {
            throw new \RuntimeException("Error de conexión con SIU-Guaraní ({$ref}): {$error}");
        }
        if ($status === 404 && $allow404) {
            return null;
        }
        if ($status === 401 || $status === 403) {
            throw new \RuntimeException("SIU-Guaraní rechazó el acceso a {$ref} (HTTP {$status}): revisar usuario/clave y recursos_usuarios.php.");
        }
        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("SIU-Guaraní devolvió HTTP {$status} en {$ref}: " . substr((string) $body, 0, 300));
        }
        if (trim((string) $body) === '') {
            return []; // 201/204 sin cuerpo
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Respuesta JSON inválida desde SIU-Guaraní en {$ref}");
        }
        return $decoded;
    }

    // ------------------------------------------------------------------ Utilidades

    /** "DNI 30.123.456" -> "30123456" (se queda con el último tramo y saca puntos/guiones) */
    private static function numeroDocumento(string $documento): string
    {
        $partes = preg_split('/\s+/', trim($documento)) ?: [];
        $ultimo = (string) end($partes);
        return (string) preg_replace('/[^A-Za-z0-9]/', '', $ultimo);
    }

    private static function slug(string $texto): string
    {
        $ascii = function_exists('iconv') ? (string) @iconv('UTF-8', 'ASCII//TRANSLIT', $texto) : $texto;
        $slug = trim((string) preg_replace('/[^A-Z0-9]+/', '-', strtoupper($ascii)), '-');
        return substr($slug, 0, 24);
    }
}
