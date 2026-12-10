<?php

declare(strict_types=1);

namespace App\Adapters\Moodle;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Config\Config;
use App\Domain\Models\Usuario;

/**
 * Adaptador oficial para Moodle 5.x Web Services REST API.
 * Soporta creación/actualización idempotente y suspensión de matrícula (suspend=1).
 */
final class MoodleRestAdapter implements MoodleAdapterInterface
{
    public function __construct(private readonly Config $config)
    {
    }

    public function getName(): string
    {
        return 'Moodle 5.x Web Services REST (' . ($this->config->moodleUrl ?: 'sin URL') . ')';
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

    public function findCourseByIdnumber(string $idnumber): ?array
    {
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

    public function createUser(Usuario $usuario): array
    {
        $rows = $this->call('core_user_create_users', [
            'users' => [
                [
                    'username' => $usuario->username(),
                    'auth' => $this->config->moodleDefaultAuth,
                    'createpassword' => 1,
                    'firstname' => $usuario->nombre,
                    'lastname' => $usuario->apellido,
                    'email' => $usuario->email,
                    'idnumber' => $usuario->idnumber(),
                ],
            ],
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
        $this->call('core_user_update_users', [
            'users' => [
                [
                    'id' => $moodleUserId,
                    'firstname' => $usuario->nombre,
                    'lastname' => $usuario->apellido,
                    'email' => $usuario->email,
                    'idnumber' => $usuario->idnumber(),
                ],
            ],
        ]);
    }

    public function getEnrolledUsers(int $courseId): array
    {
        $rows = $this->call('core_enrol_get_enrolled_users', [
            'courseid' => $courseId,
        ]);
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
                'suspended' => (bool) ($row['suspended'] ?? false),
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

    public function getCourseGroups(int $courseId): array
    {
        $rows = $this->call('core_group_get_course_groups', [
            'courseid' => $courseId,
        ]);
        $indexed = [];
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
