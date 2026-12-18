<?php

declare(strict_types=1);

namespace App\Adapters\Moodle;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Config\Config;
use App\Domain\Models\Usuario;

/**
 * =============================================================================
 * >>> PUNTO DE INTEGRACIÓN: WEB SERVICES REST MOODLE 5.x (CAMPUS VIRTUAL) <<<
 * =============================================================================
 * 1. Configurar MOODLE_URL y MOODLE_WS_TOKEN en .env (con APP_ADAPTER_MODE=rest).
 * 2. Endpoint consumido automáticamente: {MOODLE_URL}/webservice/rest/server.php
 * 3. Funciones Web Services que debe tener habilitadas el servicio externo en Moodle 5.x:
 *    - core_webservice_get_site_info
 *    - core_course_get_categories / core_course_create_categories
 *    - core_course_get_courses / core_course_get_courses_by_field / core_course_create_courses
 *    - core_user_get_users / core_user_get_users_by_field / core_user_create_users / core_user_update_users
 *    - core_enrol_get_enrolled_users / enrol_manual_enrol_users (soporta suspend=1)
 *    - core_role_unassign_roles (cambio de rol: quita el rol anterior)
 *    - enrol_manual_unenrol_users (bajas y cambios de comisión entre aulas)
 *    - core_group_get_course_groups / core_group_get_group_members / core_group_create_groups
 *    - core_group_add_group_members / core_group_delete_group_members
 *    Paso a paso del servicio, rol, token y usuario de base: docs/moodle-ws.md
 * 4. La CLAVE no pasa por el Web Service (solo acepta texto plano): se escribe ya encriptada en
 *    mdl_user.password con MOODLE_DB_DSN / MOODLE_DB_USER / MOODLE_DB_PASSWORD, como la página de cambio unificado.
 * =============================================================================
 */
final class MoodleRestAdapter implements MoodleAdapterInterface
{
    private ?string $detectedVersionCache = null;

    private ?\PDO $pdo = null;

    public function __construct(private readonly Config $config)
    {
    }

    public function getName(): string
    {
        return 'Moodle 5.x Web Services REST (' . ($this->config->moodleUrl ?: 'sin URL') . ')';
    }

    public function getDetectedVersion(): string
    {
        if ($this->detectedVersionCache !== null) {
            return $this->detectedVersionCache;
        }
        try {
            $info = $this->call('core_webservice_get_site_info', []);
            $release = trim((string) ($info['release'] ?? ''));
            $this->detectedVersionCache = $release !== '' ? ('Moodle ' . $release) : 'Moodle 5.x (REST)';
        } catch (\Throwable) {
            $this->detectedVersionCache = 'Moodle 5.x (REST)';
        }
        return $this->detectedVersionCache;
    }

    public function getCategories(): array
    {
        $rows = $this->call('core_course_get_categories', []);
        $byId = [];
        foreach ($rows as $row) {
            $byId[(int) $row['id']] = $row;
        }

        $result = [];
        foreach ($rows as $row) {
            $parts = [];
            $curr = $row;
            $guard = 0;
            while ($curr !== null && $guard < 12) {
                array_unshift($parts, (string) ($curr['name'] ?? ''));
                $parentId = (int) ($curr['parent'] ?? 0);
                $curr = $parentId > 0 ? ($byId[$parentId] ?? null) : null;
                $guard++;
            }
            $result[] = [
                'id' => (int) $row['id'],
                'name' => (string) ($row['name'] ?? ''),
                'idnumber' => (string) ($row['idnumber'] ?? ''),
                'parent' => (int) ($row['parent'] ?? 0),
                'path' => implode(' / ', $parts),
            ];
        }

        usort($result, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $result;
    }

    public function findCategoryByIdnumber(string $idnumber): ?array
    {
        $rows = $this->call('core_course_get_categories', [
            'criteria' => [
                ['key' => 'idnumber', 'value' => $idnumber],
            ],
        ]);
        if (!isset($rows[0])) {
            return null;
        }
        return [
            'id' => (int) $rows[0]['id'],
            'name' => (string) $rows[0]['name'],
            'idnumber' => (string) ($rows[0]['idnumber'] ?? $idnumber),
        ];
    }

    public function createCategory(string $name, string $idnumber, int $parent = 0): array
    {
        $rows = $this->call('core_course_create_categories', [
            'categories' => [
                [
                    'name' => $name,
                    'parent' => $parent,
                    'idnumber' => $idnumber,
                ],
            ],
        ]);
        return [
            'id' => (int) $rows[0]['id'],
            'name' => (string) $rows[0]['name'],
            'idnumber' => $idnumber,
        ];
    }

    public function getCourses(?int $categoryId = null): array
    {
        if ($categoryId !== null) {
            $res = $this->call('core_course_get_courses_by_field', [
                'field' => 'category',
                'value' => (string) $categoryId,
            ]);
            $rows = $res['courses'] ?? [];
        } else {
            $rows = $this->call('core_course_get_courses', []);
        }

        $result = [];
        foreach ($rows as $c) {
            $id = (int) ($c['id'] ?? 0);
            if ($id <= 1) {
                continue; // Excluir portada del sitio Moodle (id=1)
            }
            $result[] = [
                'id' => $id,
                'fullname' => (string) ($c['fullname'] ?? ''),
                'shortname' => (string) ($c['shortname'] ?? ''),
                'idnumber' => (string) ($c['idnumber'] ?? ''),
                'categoryid' => (int) ($c['categoryid'] ?? 0),
            ];
        }
        return $result;
    }

    public function findCourseById(int $courseId): ?array
    {
        $res = $this->call('core_course_get_courses_by_field', [
            'field' => 'id',
            'value' => (string) $courseId,
        ]);
        $courses = $res['courses'] ?? [];
        if (!isset($courses[0])) {
            return null;
        }
        $c = $courses[0];
        return [
            'id' => (int) $c['id'],
            'fullname' => (string) $c['fullname'],
            'shortname' => (string) $c['shortname'],
            'idnumber' => (string) ($c['idnumber'] ?? ''),
            'categoryid' => (int) $c['categoryid'],
        ];
    }

    public function findCourseByIdnumber(string $idnumber): ?array
    {
        if ($idnumber === '') {
            return null;
        }
        $res = $this->call('core_course_get_courses_by_field', [
            'field' => 'idnumber',
            'value' => $idnumber,
        ]);
        $courses = $res['courses'] ?? [];
        if (!isset($courses[0])) {
            return null;
        }
        $c = $courses[0];
        return [
            'id' => (int) $c['id'],
            'fullname' => (string) $c['fullname'],
            'shortname' => (string) $c['shortname'],
            'idnumber' => (string) ($c['idnumber'] ?? $idnumber),
            'categoryid' => (int) $c['categoryid'],
        ];
    }

    public function findCourseByName(string $name, ?int $categoryId = null): ?array
    {
        $needle = mb_strtolower(trim($name));
        if ($needle === '') {
            return null;
        }
        foreach ($this->getCourses($categoryId) as $c) {
            if (mb_strtolower(trim($c['fullname'])) === $needle || mb_strtolower(trim($c['shortname'])) === $needle) {
                return $c;
            }
        }
        return null;
    }

    public function createCourse(string $fullname, string $shortname, string $idnumber, int $categoryId): array
    {
        $rows = $this->call('core_course_create_courses', [
            'courses' => [
                [
                    'fullname' => $fullname,
                    'shortname' => $shortname,
                    'idnumber' => $idnumber,
                    'categoryid' => $categoryId,
                    'groupmode' => 1, // Grupos separados habilitado por defecto
                ],
            ],
        ]);
        return [
            'id' => (int) $rows[0]['id'],
            'fullname' => $fullname,
            'shortname' => (string) ($rows[0]['shortname'] ?? $shortname),
            'idnumber' => $idnumber,
            'categoryid' => $categoryId,
        ];
    }

    public function findUserByUsername(string $username): ?array
    {
        $res = $this->call('core_user_get_users', [
            'criteria' => [
                ['key' => 'username', 'value' => strtolower($username)],
            ],
        ]);
        $users = $res['users'] ?? [];
        if (!isset($users[0])) {
            return null;
        }
        $u = $users[0];
        return [
            'id' => (int) $u['id'],
            'username' => (string) $u['username'],
            'firstname' => (string) $u['firstname'],
            'lastname' => (string) $u['lastname'],
            'email' => (string) $u['email'],
            'idnumber' => (string) ($u['idnumber'] ?? ''),
        ];
    }

    public function findUsersByUsernames(array $usernames): array
    {
        $clean = array_values(array_unique(array_filter(array_map(
            static fn ($u): string => strtolower(trim((string) $u)),
            $usernames
        ), static fn (string $u): bool => $u !== '')));

        $indexed = [];
        foreach (array_chunk($clean, 100) as $chunk) {
            $rows = $this->call('core_user_get_users_by_field', [
                'field' => 'username',
                'values' => $chunk,
            ]);
            foreach ($rows as $u) {
                if (!is_array($u) || !isset($u['id'])) {
                    continue;
                }
                $username = strtolower((string) ($u['username'] ?? ''));
                $indexed[$username] = [
                    'id' => (int) $u['id'],
                    'username' => $username,
                    'firstname' => (string) ($u['firstname'] ?? ''),
                    'lastname' => (string) ($u['lastname'] ?? ''),
                    'email' => (string) ($u['email'] ?? ''),
                    'idnumber' => (string) ($u['idnumber'] ?? ''),
                ];
            }
        }
        return $indexed;
    }

    public function createUser(Usuario $usuario): array
    {
        $payload = [
            'username' => $usuario->username(),
            'auth' => $this->config->moodleDefaultAuth,
            'firstname' => $usuario->nombre,
            'lastname' => $usuario->apellido,
            'email' => $usuario->email,
            'idnumber' => $usuario->idnumber(),
        ];

        // Clave aleatoria que nadie conoce y sin mail (createpassword=1 haría que Moodle le envíe una clave propia).
        // La clave real (clave_moodle de Guaraní, ya encriptada) se escribe después con setPasswordHash().
        // El prefijo cumple la política de claves por defecto de Moodle (mayúscula, minúscula, número y símbolo).
        $payload['password'] = 'Aa1!' . bin2hex(random_bytes(16));

        $rows = $this->call('core_user_create_users', [
            'users' => [$payload],
        ]);
        return [
            'id' => (int) $rows[0]['id'],
            'username' => $usuario->username(),
            'firstname' => $usuario->nombre,
            'lastname' => $usuario->apellido,
            'email' => $usuario->email,
            'idnumber' => $usuario->idnumber(),
        ];
    }

    public function updateUser(int $moodleUserId, Usuario $usuario): void
    {
        $payload = [
            'id' => $moodleUserId,
            'firstname' => $usuario->nombre,
            'lastname' => $usuario->apellido,
            'idnumber' => $usuario->idnumber(),
        ];

        // Nunca pisar el email de Moodle con un valor vacío o inválido venido de Guaraní
        if ($usuario->hasValidEmail()) {
            $payload['email'] = trim($usuario->email);
        }

        $this->call('core_user_update_users', [
            'users' => [$payload],
        ]);
    }

    public function getEnrolledUsers(int $courseId): array
    {
        $rows = $this->call('core_enrol_get_enrolled_users', [
            'courseid' => $courseId,
        ]);

        // El campo "suspended" que devuelve este WS es la suspensión de la CUENTA, no de la matrícula.
        // Para saber qué matrículas están activas se consulta de nuevo con onlyactive=1:
        // quien está en la lista completa pero no en la de activos tiene la matrícula suspendida.
        $activeRows = $this->call('core_enrol_get_enrolled_users', [
            'courseid' => $courseId,
            'options' => [
                ['name' => 'onlyactive', 'value' => 1],
            ],
        ]);
        $activeIds = [];
        foreach ($activeRows as $row) {
            if (is_array($row) && isset($row['id'])) {
                $activeIds[(int) $row['id']] = true;
            }
        }

        $indexed = [];
        foreach ($rows as $row) {
            $username = strtolower((string) ($row['username'] ?? ''));
            if ($username === '') {
                continue;
            }
            $roleIds = [];
            foreach (($row['roles'] ?? []) as $role) {
                if (isset($role['roleid'])) {
                    $roleIds[] = (int) $role['roleid'];
                }
            }
            $indexed[$username] = [
                'id' => (int) $row['id'],
                'username' => $username,
                'firstname' => (string) ($row['firstname'] ?? ''),
                'lastname' => (string) ($row['lastname'] ?? ''),
                'email' => (string) ($row['email'] ?? ''),
                'suspended' => !isset($activeIds[(int) $row['id']]),
                'roleids' => $roleIds,
            ];
        }
        return $indexed;
    }

    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void
    {
        $this->call('enrol_manual_enrol_users', [
            'enrolments' => [
                [
                    'roleid' => $roleId,
                    'userid' => $userId,
                    'courseid' => $courseId,
                    'suspend' => $suspend ? 1 : 0,
                ],
            ],
        ]);
    }

    public function setPasswordHash(int $moodleUserId, string $passwordHash): bool
    {
        $prefix = $this->config->moodleDbPrefix;
        if (preg_match('/^[a-z0-9_]*$/i', $prefix) !== 1) {
            throw new \RuntimeException('MOODLE_DB_PREFIX inválido.');
        }
        $stmt = $this->db()->prepare(
            "UPDATE {$prefix}user SET password = :hash, timemodified = :ahora"
            . ' WHERE id = :id AND deleted = 0 AND password <> :hash_actual'
        );
        $stmt->execute([
            'hash' => $passwordHash,
            'ahora' => time(),
            'id' => $moodleUserId,
            'hash_actual' => $passwordHash,
        ]);
        return $stmt->rowCount() > 0;
    }

    public function unenrolUser(int $courseId, int $userId): void
    {
        $this->call('enrol_manual_unenrol_users', [
            'enrolments' => [
                [
                    'userid' => $userId,
                    'courseid' => $courseId,
                ],
            ],
        ]);
    }

    /**
     * Conexión a la base de Moodle, solo para mdl_user.password. Se abre recién cuando hace falta.
     * El usuario de base debería tener permiso de UPDATE únicamente sobre la tabla de usuarios.
     */
    private function db(): \PDO
    {
        if ($this->pdo !== null) {
            return $this->pdo;
        }
        if ($this->config->moodleDbDsn === '') {
            throw new \RuntimeException('MOODLE_DB_DSN no está configurado en .env: no se puede escribir la clave en Moodle.');
        }
        $this->pdo = new \PDO(
            $this->config->moodleDbDsn,
            $this->config->moodleDbUser,
            $this->config->moodleDbPassword,
            [\PDO::ATTR_ERRMODE => \PDO::ERRMODE_EXCEPTION, \PDO::ATTR_EMULATE_PREPARES => false]
        );
        return $this->pdo;
    }

    public function unassignRole(int $courseId, int $userId, int $roleId): void
    {
        $this->call('core_role_unassign_roles', [
            'unassignments' => [
                [
                    'roleid' => $roleId,
                    'userid' => $userId,
                    'contextlevel' => 'course',
                    'instanceid' => $courseId,
                ],
            ],
        ]);
    }

    public function getCourseGroups(int $courseId): array
    {
        $rows = $this->call('core_group_get_course_groups', [
            'courseid' => $courseId,
        ]);
        $indexed = [];
        $idnumberByGroupId = [];
        foreach ($rows as $row) {
            $idnumber = (string) ($row['idnumber'] ?? '');
            if ($idnumber === '') {
                continue;
            }
            $indexed[$idnumber] = [
                'id' => (int) $row['id'],
                'name' => (string) $row['name'],
                'idnumber' => $idnumber,
                'members' => [],
            ];
            $idnumberByGroupId[(int) $row['id']] = $idnumber;
        }

        // Miembros reales de cada grupo: sin esto, cada corrida volvería a "agregar" a todos
        // y la vista previa nunca quedaría en cero.
        if ($idnumberByGroupId !== []) {
            $membersRows = $this->call('core_group_get_group_members', [
                'groupids' => array_keys($idnumberByGroupId),
            ]);
            foreach ($membersRows as $mr) {
                $gid = (int) ($mr['groupid'] ?? 0);
                if (!isset($idnumberByGroupId[$gid])) {
                    continue;
                }
                $indexed[$idnumberByGroupId[$gid]]['members'] = array_map('intval', $mr['userids'] ?? []);
            }
        }

        return $indexed;
    }

    public function createGroup(int $courseId, string $name, string $idnumber): array
    {
        $rows = $this->call('core_group_create_groups', [
            'groups' => [
                [
                    'courseid' => $courseId,
                    'name' => $name,
                    'description' => "Grupo sincronizado desde SIU-Guaraní ({$idnumber})",
                    'idnumber' => $idnumber,
                ],
            ],
        ]);
        return [
            'id' => (int) $rows[0]['id'],
            'name' => (string) $rows[0]['name'],
            'idnumber' => $idnumber,
        ];
    }

    public function addGroupMember(int $groupId, int $userId): void
    {
        $this->call('core_group_add_group_members', [
            'members' => [
                [
                    'groupid' => $groupId,
                    'userid' => $userId,
                ],
            ],
        ]);
    }

    public function removeGroupMember(int $groupId, int $userId): void
    {
        $this->call('core_group_delete_group_members', [
            'members' => [
                [
                    'groupid' => $groupId,
                    'userid' => $userId,
                ],
            ],
        ]);
    }

    /**
     * @param array<string, mixed> $params
     * @return array<int|string, mixed>
     */
    private function call(string $wsFunction, array $params = []): array
    {
        if ($this->config->moodleUrl === '' || $this->config->moodleWsToken === '') {
            throw new \RuntimeException('MOODLE_URL o MOODLE_WS_TOKEN no están configurados en .env');
        }

        $endpoint = $this->config->moodleUrl . '/webservice/rest/server.php';
        $payload = array_merge([
            'wstoken' => $this->config->moodleWsToken,
            'wsfunction' => $wsFunction,
            'moodlewsrestformat' => 'json',
        ], $params);

        $ch = curl_init($endpoint);
        if ($ch === false) {
            throw new \RuntimeException('No se pudo inicializar cURL para Moodle 5.x.');
        }

        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => http_build_query($payload),
            CURLOPT_TIMEOUT => $this->config->moodleTimeout,
        ]);

        $body = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($body === false || $error !== '') {
            throw new \RuntimeException("Error de conexión con Moodle 5.x ({$wsFunction}): {$error}");
        }

        if ($status < 200 || $status >= 300) {
            throw new \RuntimeException("Moodle 5.x devolvió HTTP {$status} en {$wsFunction}");
        }

        if (trim((string) $body) === 'null' || trim((string) $body) === '') {
            return [];
        }

        $decoded = json_decode((string) $body, true);
        if (!is_array($decoded)) {
            throw new \RuntimeException("Respuesta inválida de Moodle 5.x en {$wsFunction}");
        }

        if (isset($decoded['exception'])) {
            $msg = (string) ($decoded['message'] ?? $decoded['errorcode'] ?? 'Error Moodle WS');
            throw new \RuntimeException("Moodle WS ({$wsFunction}) rechazó la operación: {$msg}");
        }

        return $decoded;
    }
}
