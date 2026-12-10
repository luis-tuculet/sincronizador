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
    private const ENDPOINTS = [
        'ciclos' => '/periodos-lectivos',
        'materias' => '/actividades',
        'comisiones' => '/comisiones',
        'comision_alumnos' => '/comisiones/{id}/alumnos',
        'comision_docentes' => '/comisiones/{id}/docentes',
        'persona_por_dni' => '/personas',
    ];

    public function __construct(private readonly Config $config)
    {
    }

    public function getName(): string
    {
        return 'SIU-Guaraní 3.22 REST (' . ($this->config->guaraniApiUrl ?: 'sin URL') . ')';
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

        return new Usuario(
            dni: (string) ($row['nro_documento'] ?? $row['numero_documento'] ?? $row['dni'] ?? ''),
            nombre: (string) ($row['nombres'] ?? $row['nombre'] ?? ''),
            apellido: (string) ($row['apellido'] ?? $row['apellidos'] ?? ''),
            email: (string) ($row['email'] ?? $row['correo'] ?? ''),
            rol: (string) ($row['rol'] ?? $defaultRol),
            activo: $activo,
        );
    }

    /**
     * @param array<string, mixed> $query
     * @return array<int|string, mixed>
     */
    private function request(string $method, string $path, array $query = []): array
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

        $options = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CUSTOMREQUEST => $method,
            CURLOPT_TIMEOUT => $this->config->guaraniTimeout,
            CURLOPT_HTTPHEADER => ['Accept: application/json'],
        ];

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
