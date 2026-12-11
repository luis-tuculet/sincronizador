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
 * Adaptador REST desacoplado para SIU-Guaraní 3.22.
 *
 * Los endpoints pueden ajustarse en ENDPOINTS si la instancia UNM utiliza rutas
 * personalizadas en su API REST de Guaraní 3.22.
 */
final class GuaraniRestAdapter implements GuaraniAdapterInterface
{
    /**
     * =========================================================================
     * >>> PUNTO DE INTEGRACIÓN: API REST SIU-GUARANÍ 3.22 <<<
     * =========================================================================
     * 1. Configurar GUARANI_API_URL, GUARANI_API_USER y GUARANI_API_PASSWORD en .env
     *    (con APP_ADAPTER_MODE=rest).
     * 2. Ajustar las rutas de ENDPOINTS debajo según el Swagger de la instancia
     *    de desarrollo/producción de SIU-Guaraní 3.22 de la UNM.
     * 3. Si la instancia usa Bearer Token en lugar de HTTP Basic Auth, ajustar
     *    los headers en el método request() al final de esta clase.
     * =========================================================================
     */
    private const ENDPOINTS = [
        'ciclos' => '/periodos-lectivos',
        'materias' => '/actividades',
        'comisiones' => '/comisiones',
        'comision_alumnos' => '/comisiones/{id}/alumnos',
        'comision_docentes' => '/comisiones/{id}/docentes',
        'persona_por_dni' => '/personas', // Debe exponer mdp_personas.clave_moodle si no viene en comisiones
        'comision_plataforma_virtual' => '/comisiones/{id}/plataforma-virtual', // PUT vínculo comisión <-> curso/grupo Moodle
        'vinculaciones_pv' => '/plataformas-virtuales/vinculaciones', // GET vínculos ya persistidos en Guaraní
    ];

    /** @var array<string, ?string> Cache en memoria de mdp_personas.clave_moodle por DNI */
    private array $claveMoodleCache = [];

    public function __construct(private readonly Config $config)
    {
    }

    public function getName(): string
    {
        return 'SIU-Guaraní 3.22 REST (' . ($this->config->guaraniApiUrl ?: 'sin URL') . ')';
    }

    public function getDetectedVersion(): string
    {
        return 'SIU-Guaraní 3.22 (REST)';
    }

    public function getCiclosLectivos(): array
    {
        $rows = $this->request('GET', self::ENDPOINTS['ciclos']);
        $result = [];
        foreach ($rows as $row) {
            $id = (string) ($row['periodo_lectivo'] ?? $row['id'] ?? '');
            $anio = (int) ($row['anio_academico'] ?? $row['anio'] ?? date('Y'));
            $periodo = (string) ($row['periodo'] ?? $id);
            $nombre = (string) ($row['nombre'] ?? "{$anio} - {$periodo}");
            if ($id !== '') {
                $result[] = new CicloLectivo($id, $anio, $periodo, $nombre);
            }
        }
        return $result;
    }

    public function getMaterias(?string $cicloId = null, ?string $carreraCodigo = null): array
    {
        $query = array_filter([
            'periodo_lectivo' => $cicloId,
            'propuesta' => $carreraCodigo,
        ]);
        $rows = $this->request('GET', self::ENDPOINTS['materias'], $query);
        $result = [];
        foreach ($rows as $row) {
            $result[] = new Materia(
                id: (string) ($row['actividad'] ?? $row['id'] ?? ''),
                codigo: (string) ($row['codigo'] ?? $row['actividad'] ?? ''),
                nombre: (string) ($row['nombre'] ?? ''),
                carreraCodigo: (string) ($row['propuesta_codigo'] ?? $row['carrera_codigo'] ?? 'GEN'),
                carreraNombre: (string) ($row['propuesta_nombre'] ?? $row['carrera_nombre'] ?? 'General'),
                departamentoCodigo: (string) ($row['departamento_codigo'] ?? $row['responsable_academica_codigo'] ?? 'GEN'),
                departamentoNombre: (string) ($row['departamento_nombre'] ?? $row['responsable_academica_nombre'] ?? 'General'),
            );
        }
        return $result;
    }

    public function getComisiones(?string $cicloId = null, ?string $materiaId = null): array
    {
        $query = array_filter([
            'periodo_lectivo' => $cicloId,
            'actividad' => $materiaId,
        ]);
        $rows = $this->request('GET', self::ENDPOINTS['comisiones'], $query);
        $result = [];
        foreach ($rows as $row) {
            $result[] = new Comision(
                id: (string) ($row['comision'] ?? $row['id'] ?? ''),
                codigo: (string) ($row['codigo'] ?? $row['nombre'] ?? $row['comision'] ?? ''),
                nombre: (string) ($row['nombre'] ?? ('Comisión ' . ($row['comision'] ?? ''))),
                materiaId: (string) ($row['actividad'] ?? $row['materia_id'] ?? ''),
                cicloLectivoId: (string) ($row['periodo_lectivo'] ?? $cicloId ?? ''),
                turno: (string) ($row['turno'] ?? ''),
            );
        }
        return $result;
    }

    public function getUsuariosPorComision(string $comisionId): array
    {
        $usuarios = [];

        $docentesPath = str_replace('{id}', rawurlencode($comisionId), self::ENDPOINTS['comision_docentes']);
        foreach ($this->request('GET', $docentesPath) as $row) {
            $usuarios[] = $this->hydrateUsuario($row, 'teacher');
        }

        $alumnosPath = str_replace('{id}', rawurlencode($comisionId), self::ENDPOINTS['comision_alumnos']);
        foreach ($this->request('GET', $alumnosPath) as $row) {
            $usuarios[] = $this->hydrateUsuario($row, 'student');
        }

        return $usuarios;
    }

    public function getUsuarioPorDni(string $dni): ?Usuario
    {
        $dniClean = preg_replace('/[^0-9]/', '', $dni) ?? $dni;
        $rows = $this->request('GET', self::ENDPOINTS['persona_por_dni'], ['numero_documento' => $dniClean]);
        if ($rows === []) {
            return null;
        }
        $first = is_array($rows[0] ?? null) ? $rows[0] : $rows;
        return $this->hydrateUsuario($first, (string) ($first['rol'] ?? 'student'));
    }

    /**
     * @param array<string, mixed> $row
     */
    private function hydrateUsuario(array $row, string $defaultRol): Usuario
    {
        $estado = strtoupper((string) ($row['estado'] ?? $row['estado_inscripcion'] ?? 'A'));
        $activo = !in_array($estado, ['B', 'BAJA', 'INACTIVO', 'RECHAZADA', 'R'], true);
        $dni = (string) ($row['nro_documento'] ?? $row['numero_documento'] ?? $row['dni'] ?? '');

        // Busca clave_moodle (tabla negocio.mdp_personas.clave_moodle) en el payload o por consulta a /personas
        $rawClave = $row['clave_moodle'] ?? $row['mdp_personas_clave_moodle'] ?? null;
        $claveMoodle = (is_string($rawClave) && trim($rawClave) !== '') ? trim($rawClave) : null;
        if ($claveMoodle === null && $dni !== '' && !array_key_exists('clave_moodle', $row)) {
            $claveMoodle = $this->fetchClaveMoodlePorDni($dni);
        }

        return new Usuario(
            dni: $dni,
            nombre: (string) ($row['nombres'] ?? $row['nombre'] ?? ''),
            apellido: (string) ($row['apellido'] ?? $row['apellidos'] ?? ''),
            email: (string) ($row['email'] ?? $row['correo'] ?? ''),
            rol: (string) ($row['rol'] ?? $defaultRol),
            activo: $activo,
            claveMoodle: $claveMoodle,
        );
    }

    /**
     * Consulta negocio.mdp_personas.clave_moodle vía endpoint /personas cuando el listado de comisión no la incluye.
     */
    private function fetchClaveMoodlePorDni(string $dni): ?string
    {
        $dniClean = preg_replace('/[^0-9]/', '', $dni) ?? $dni;
        if ($dniClean === '') {
            return null;
        }
        if (array_key_exists($dniClean, $this->claveMoodleCache)) {
            return $this->claveMoodleCache[$dniClean];
        }
        try {
            $rows = $this->request('GET', self::ENDPOINTS['persona_por_dni'], ['numero_documento' => $dniClean]);
            $first = is_array($rows[0] ?? null) ? $rows[0] : $rows;
            $raw = $first['clave_moodle'] ?? null;
            $val = (is_string($raw) && trim($raw) !== '') ? trim($raw) : null;
        } catch (\Throwable) {
            $val = null;
        }
        $this->claveMoodleCache[$dniClean] = $val;
        return $val;
    }

    public function getVinculacionesMoodle(?string $cicloId = null): array
    {
        $query = array_filter(['periodo_lectivo' => $cicloId]);
        $rows = $this->request('GET', self::ENDPOINTS['vinculaciones_pv'], $query);
        $indexed = [];
        foreach ($rows as $row) {
            $comId = (string) ($row['comision'] ?? $row['comision_id'] ?? '');
            if ($comId === '') {
                continue;
            }
            $indexed[$comId] = [
                'comision_id' => $comId,
                'moodle_course_id' => (int) ($row['id_curso_externo'] ?? $row['moodle_course_id'] ?? 0),
                'moodle_course_shortname' => (string) ($row['shortname'] ?? $row['moodle_course_shortname'] ?? ''),
                'moodle_group_id' => isset($row['id_grupo_externo']) ? (int) $row['id_grupo_externo'] : null,
                'moodle_group_name' => isset($row['nombre_grupo']) ? (string) $row['nombre_grupo'] : null,
                'synced_at' => (string) ($row['synced_at'] ?? ''),
            ];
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
        $path = str_replace('{id}', rawurlencode($comisionId), self::ENDPOINTS['comision_plataforma_virtual']);
        $payload = [
            'comision' => $comisionId,
            'id_curso_externo' => $moodleCourseId,
            'shortname' => $moodleCourseShortname,
            'id_grupo_externo' => $moodleGroupId,
            'nombre_grupo' => $moodleGroupName,
        ];
        $this->request('PUT', $path, [], $payload);
        return [
            'comision_id' => $comisionId,
            'moodle_course_id' => $moodleCourseId,
            'moodle_course_shortname' => $moodleCourseShortname,
            'moodle_group_id' => $moodleGroupId,
            'moodle_group_name' => $moodleGroupName,
            'synced_at' => date('c'),
        ];
    }

    /**
     * @param array<string, mixed> $query
     * @param array<string, mixed>|null $jsonBody
     * @return array<int|string, mixed>
     */
    private function request(string $method, string $path, array $query = [], ?array $jsonBody = null): array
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
            $options[CURLOPT_HTTPAUTH] = CURLAUTH_BASIC;
            $options[CURLOPT_USERPWD] = $this->config->guaraniApiUser . ':' . $this->config->guaraniApiPassword;
        }

        curl_setopt_array($ch, $options);
        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $error !== '') {
            throw new \RuntimeException("Error de conexión con SIU-Guaraní 3.22 ({$url}): {$error}");
        }

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("SIU-Guaraní 3.22 devolvió HTTP {$status} en {$url}: " . substr((string) $body, 0, 300));
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Respuesta JSON inválida desde SIU-Guaraní 3.22 en {$url}");
        }

        return $decoded;
    }
}
