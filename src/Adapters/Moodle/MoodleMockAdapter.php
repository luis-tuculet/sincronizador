<?php

declare(strict_types=1);

namespace App\Adapters\Moodle;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Domain\Models\Usuario;

/**
 * Adaptador Mock persistido en JSON para simular Moodle 5.x localmente,
 * verificar idempotencia, vista previa (dry-run) y suspensión de matrículas.
 */
final class MoodleMockAdapter implements MoodleAdapterInterface
{
    /** @var array<string, mixed> */
    private array $state;

    public function __construct(private readonly string $stateFile)
    {
        $this->state = $this->loadState();
    }

    public function getName(): string
    {
        return 'Moodle 5.x (entorno local persistido)';
    }

    public function getDetectedVersion(): string
    {
        return 'Moodle 5.x';
    }

    public function getCategories(): array
    {
        $byId = [];
        foreach ($this->state['categories'] as $cat) {
            $byId[(int) $cat['id']] = $cat;
        }

        $result = [];
        foreach ($this->state['categories'] as $cat) {
            $parts = [];
            $curr = $cat;
            $guard = 0;
            while ($curr !== null && $guard < 10) {
                array_unshift($parts, (string) $curr['name']);
                $parentId = (int) ($curr['parent'] ?? 0);
                $curr = $parentId > 0 ? ($byId[$parentId] ?? null) : null;
                $guard++;
            }
            $result[] = [
                'id' => (int) $cat['id'],
                'name' => (string) $cat['name'],
                'idnumber' => (string) ($cat['idnumber'] ?? ''),
                'parent' => (int) ($cat['parent'] ?? 0),
                'path' => implode(' / ', $parts),
            ];
        }

        usort($result, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $result;
    }

    public function findCategoryByIdnumber(string $idnumber): ?array
    {
        foreach ($this->state['categories'] as $cat) {
            if (($cat['idnumber'] ?? '') === $idnumber) {
                return $cat;
            }
        }
        return null;
    }

    public function createCategory(string $name, string $idnumber, int $parent = 0): array
    {
        $id = $this->nextId('category');
        $cat = ['id' => $id, 'name' => $name, 'idnumber' => $idnumber, 'parent' => $parent];
        $this->state['categories'][] = $cat;
        $this->saveState();
        return $cat;
    }

    public function getCourses(?int $categoryId = null): array
    {
        $result = [];
        foreach ($this->state['courses'] as $course) {
            if ($categoryId !== null && (int) $course['categoryid'] !== $categoryId) {
                continue;
            }
            $result[] = [
                'id' => (int) $course['id'],
                'fullname' => (string) $course['fullname'],
                'shortname' => (string) $course['shortname'],
                'idnumber' => (string) ($course['idnumber'] ?? ''),
                'categoryid' => (int) $course['categoryid'],
            ];
        }
        return $result;
    }

    public function findCourseById(int $courseId): ?array
    {
        foreach ($this->state['courses'] as $course) {
            if ((int) $course['id'] === $courseId) {
                return [
                    'id' => (int) $course['id'],
                    'fullname' => (string) $course['fullname'],
                    'shortname' => (string) $course['shortname'],
                    'idnumber' => (string) ($course['idnumber'] ?? ''),
                    'categoryid' => (int) $course['categoryid'],
                ];
            }
        }
        return null;
    }

    public function findCourseByIdnumber(string $idnumber): ?array
    {
        if ($idnumber === '') {
            return null;
        }
        foreach ($this->state['courses'] as $course) {
            if (($course['idnumber'] ?? '') === $idnumber) {
                return $course;
            }
        }
        return null;
    }

    public function findCourseByName(string $name, ?int $categoryId = null): ?array
    {
        $needle = mb_strtolower(trim($name));
        if ($needle === '') {
            return null;
        }
        foreach ($this->state['courses'] as $course) {
            if ($categoryId !== null && (int) $course['categoryid'] !== $categoryId) {
                continue;
            }
            $full = mb_strtolower(trim((string) ($course['fullname'] ?? '')));
            $short = mb_strtolower(trim((string) ($course['shortname'] ?? '')));
            if ($full === $needle || $short === $needle) {
                return [
                    'id' => (int) $course['id'],
                    'fullname' => (string) $course['fullname'],
                    'shortname' => (string) $course['shortname'],
                    'idnumber' => (string) ($course['idnumber'] ?? ''),
                    'categoryid' => (int) $course['categoryid'],
                ];
            }
        }
        return null;
    }

    public function createCourse(string $fullname, string $shortname, string $idnumber, int $categoryId): array
    {
        $id = $this->nextId('course');
        $course = [
            'id' => $id,
            'fullname' => $fullname,
            'shortname' => $shortname,
            'idnumber' => $idnumber,
            'categoryid' => $categoryId,
        ];
        $this->state['courses'][] = $course;
        $this->saveState();
        return $course;
    }

    public function findUserByUsername(string $username): ?array
    {
        $target = strtolower($username);
        foreach ($this->state['users'] as $user) {
            if (strtolower((string) ($user['username'] ?? '')) === $target) {
                return $user;
            }
        }
        return null;
    }

    public function findUsersByUsernames(array $usernames): array
    {
        $wanted = [];
        foreach ($usernames as $u) {
            $wanted[strtolower(trim((string) $u))] = true;
        }
        $indexed = [];
        foreach ($this->state['users'] as $user) {
            $uname = strtolower((string) ($user['username'] ?? ''));
            if (isset($wanted[$uname])) {
                $indexed[$uname] = $user;
            }
        }
        return $indexed;
    }

    public function createUser(Usuario $usuario): array
    {
        $id = $this->nextId('user');
        $user = [
            'id' => $id,
            'username' => $usuario->username(),
            'firstname' => $usuario->nombre,
            'lastname' => $usuario->apellido,
            'email' => $usuario->email,
            'idnumber' => $usuario->idnumber(),
            // Como en REST: se crea con una clave aleatoria; la real se escribe con setPasswordHash()
            'password_hash' => null,
        ];
        $this->state['users'][] = $user;
        $this->saveState();
        return $user;
    }

    public function updateUser(int $moodleUserId, Usuario $usuario): void
    {
        foreach ($this->state['users'] as &$user) {
            if ((int) $user['id'] === $moodleUserId) {
                $user['firstname'] = $usuario->nombre;
                $user['lastname'] = $usuario->apellido;
                if ($usuario->hasValidEmail()) {
                    $user['email'] = trim($usuario->email);
                }
                $user['idnumber'] = $usuario->idnumber();
                break;
            }
        }
        unset($user);
        $this->saveState();
    }

    public function setPasswordHash(int $moodleUserId, string $passwordHash): bool
    {
        $changed = false;
        foreach ($this->state['users'] as &$user) {
            if ((int) $user['id'] === $moodleUserId) {
                $changed = ($user['password_hash'] ?? null) !== $passwordHash;
                $user['password_hash'] = $passwordHash;
                break;
            }
        }
        unset($user);
        $this->saveState();
        return $changed;
    }

    /** Como Moodle: desmatricula y lo saca de los grupos del curso. */
    public function unenrolUser(int $courseId, int $userId): void
    {
        $key = (string) $courseId;
        $this->state['enrolments'][$key] = array_values(array_filter(
            $this->state['enrolments'][$key] ?? [],
            static fn (array $e): bool => (int) $e['userid'] !== $userId
        ));
        foreach ($this->state['groups'] as &$g) {
            if ((int) $g['courseid'] === $courseId) {
                $g['members'] = array_values(array_filter(
                    array_map('intval', $g['members'] ?? []),
                    static fn (int $m): bool => $m !== $userId
                ));
            }
        }
        unset($g);
        $this->saveState();
    }

    public function getEnrolledUsers(int $courseId): array
    {
        $key = (string) $courseId;
        $enrols = $this->state['enrolments'][$key] ?? [];
        $usersById = [];
        foreach ($this->state['users'] as $u) {
            $usersById[(int) $u['id']] = $u;
        }

        $indexed = [];
        foreach ($enrols as $enrol) {
            $uid = (int) $enrol['userid'];
            $u = $usersById[$uid] ?? null;
            if ($u === null) {
                continue;
            }
            $uname = strtolower((string) $u['username']);
            $indexed[$uname] = [
                'id' => $uid,
                'username' => $uname,
                'firstname' => (string) ($u['firstname'] ?? ''),
                'lastname' => (string) ($u['lastname'] ?? ''),
                'email' => (string) ($u['email'] ?? ''),
                'suspended' => (bool) ($enrol['suspended'] ?? false),
                'roleids' => self::enrolRoleIds($enrol),
            ];
        }
        return $indexed;
    }

    /**
     * Igual que enrol_manual_enrol_users en Moodle: si ya está matriculado, AGREGA el rol
     * (no reemplaza los anteriores) y actualiza el estado de suspensión.
     */
    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void
    {
        $key = (string) $courseId;
        $this->state['enrolments'][$key] ??= [];
        $found = false;
        foreach ($this->state['enrolments'][$key] as &$enrol) {
            if ((int) $enrol['userid'] === $userId) {
                $roleIds = self::enrolRoleIds($enrol);
                if (!in_array($roleId, $roleIds, true)) {
                    $roleIds[] = $roleId;
                }
                $enrol['roleids'] = $roleIds;
                unset($enrol['roleid']);
                $enrol['suspended'] = $suspend;
                $found = true;
                break;
            }
        }
        unset($enrol);

        if (!$found) {
            $this->state['enrolments'][$key][] = [
                'userid' => $userId,
                'roleids' => [$roleId],
                'suspended' => $suspend,
            ];
        }
        $this->saveState();
    }

    public function unassignRole(int $courseId, int $userId, int $roleId): void
    {
        $key = (string) $courseId;
        foreach ($this->state['enrolments'][$key] ?? [] as $i => $enrol) {
            if ((int) $enrol['userid'] === $userId) {
                $roleIds = array_values(array_filter(
                    self::enrolRoleIds($enrol),
                    static fn (int $r): bool => $r !== $roleId
                ));
                $this->state['enrolments'][$key][$i]['roleids'] = $roleIds;
                unset($this->state['enrolments'][$key][$i]['roleid']);
                break;
            }
        }
        $this->saveState();
    }

    /**
     * Compatibilidad con estados mock guardados antes de soportar varios roles por matrícula ("roleid").
     *
     * @param array<string, mixed> $enrol
     * @return int[]
     */
    private static function enrolRoleIds(array $enrol): array
    {
        if (isset($enrol['roleids']) && is_array($enrol['roleids'])) {
            return array_values(array_map('intval', $enrol['roleids']));
        }
        return isset($enrol['roleid']) ? [(int) $enrol['roleid']] : [];
    }

    public function getCourseGroups(int $courseId): array
    {
        $indexed = [];
        foreach ($this->state['groups'] as $g) {
            if ((int) $g['courseid'] === $courseId) {
                $indexed[(string) $g['idnumber']] = [
                    'id' => (int) $g['id'],
                    'name' => (string) $g['name'],
                    'idnumber' => (string) $g['idnumber'],
                    'members' => array_map('intval', $g['members'] ?? []),
                ];
            }
        }
        return $indexed;
    }

    public function createGroup(int $courseId, string $name, string $idnumber): array
    {
        $id = $this->nextId('group');
        $group = [
            'id' => $id,
            'courseid' => $courseId,
            'name' => $name,
            'idnumber' => $idnumber,
            'members' => [],
        ];
        $this->state['groups'][] = $group;
        $this->saveState();
        return ['id' => $id, 'name' => $name, 'idnumber' => $idnumber];
    }

    public function addGroupMember(int $groupId, int $userId): void
    {
        foreach ($this->state['groups'] as &$g) {
            if ((int) $g['id'] === $groupId) {
                $members = array_map('intval', $g['members'] ?? []);
                if (!in_array($userId, $members, true)) {
                    $members[] = $userId;
                    $g['members'] = $members;
                }
                break;
            }
        }
        unset($g);
        $this->saveState();
    }

    public function removeGroupMember(int $groupId, int $userId): void
    {
        foreach ($this->state['groups'] as &$g) {
            if ((int) $g['id'] === $groupId) {
                $g['members'] = array_values(array_filter(
                    array_map('intval', $g['members'] ?? []),
                    static fn (int $m): bool => $m !== $userId
                ));
                break;
            }
        }
        unset($g);
        $this->saveState();
    }

    public function reset(): void
    {
        $this->state = $this->initialState();
        $this->saveState();
    }

    private function nextId(string $seq): int
    {
        $this->state['seq'][$seq] = ((int) ($this->state['seq'][$seq] ?? 0)) + 1;
        return (int) $this->state['seq'][$seq];
    }

    /** @return array<string, mixed> */
    private function loadState(): array
    {
        if (!is_file($this->stateFile)) {
            $state = $this->initialState();
            $this->state = $state;
            $this->saveState();
            return $state;
        }
        $raw = file_get_contents($this->stateFile);
        $decoded = $raw !== false ? json_decode($raw, true) : null;
        return is_array($decoded) ? $decoded : $this->initialState();
    }

    private function saveState(): void
    {
        $dir = dirname($this->stateFile);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        file_put_contents($this->stateFile, json_encode($this->state, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
    }

    /**
     * Estado inicial con 1 usuario pre-existente (DNI 41200300) matriculado activo
     * para demostrar la suspensión automática de matrícula cuando figura dado de baja en Guaraní.
     *
     * @return array<string, mixed>
     */
    private function initialState(): array
    {
        return [
            'seq' => ['category' => 6, 'course' => 3, 'user' => 1, 'group' => 1],
            'categories' => [
                ['id' => 1, 'name' => 'Ciclo Lectivo 2026', 'idnumber' => 'ciclo:2026', 'parent' => 0],
                ['id' => 2, 'name' => '1° Cuatrimestre 2026', 'idnumber' => 'ciclo:2026-1C', 'parent' => 1],
                ['id' => 3, 'name' => '2° Cuatrimestre 2026', 'idnumber' => 'ciclo:2026-2C', 'parent' => 1],
                ['id' => 4, 'name' => '1° Anual 2026', 'idnumber' => 'ciclo:2026-ANUAL', 'parent' => 1],
                ['id' => 5, 'name' => 'Ciclo Lectivo 2025', 'idnumber' => 'ciclo:2025', 'parent' => 0],
                ['id' => 6, 'name' => '2° Cuatrimestre 2025', 'idnumber' => 'ciclo:2025-2C', 'parent' => 5],
            ],
            'courses' => [
                [
                    'id' => 1,
                    'fullname' => 'Análisis Matemático I - Común (1° Cuatrimestre 2026)',
                    'shortname' => 'AM1-COMUN-2026-1C',
                    'idnumber' => 'aula:AM1-COMUN:2026-1C',
                    'categoryid' => 2,
                ],
                [
                    'id' => 2,
                    'fullname' => 'Matemáticas - Aula Común Inter-carrera',
                    'shortname' => 'MAT-COMUN-2026',
                    'idnumber' => '',
                    'categoryid' => 2,
                ],
                [
                    'id' => 3,
                    'fullname' => 'Algoritmos y Programación (1° Cuatrimestre 2026)',
                    'shortname' => 'ALG-2026-1C',
                    'idnumber' => '',
                    'categoryid' => 2,
                ],
            ],
            'users' => [
                [
                    'id' => 1,
                    'username' => '41200300',
                    'firstname' => 'Sofía',
                    'lastname' => 'Peralta',
                    'email' => 'speralta@estudiantes.unm.edu.ar',
                    'idnumber' => 'dni:41200300',
                ],
            ],
            'enrolments' => [
                '1' => [
                    ['userid' => 1, 'roleids' => [5], 'suspended' => false],
                ],
            ],
            'groups' => [],
        ];
    }
}
