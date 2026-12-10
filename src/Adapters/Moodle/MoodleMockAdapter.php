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
        return 'Moodle 5.x MOCK (estado local persistido)';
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

    public function findCourseByIdnumber(string $idnumber): ?array
    {
        foreach ($this->state['courses'] as $course) {
            if (($course['idnumber'] ?? '') === $idnumber) {
                return $course;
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
                $user['email'] = $usuario->email;
                $user['idnumber'] = $usuario->idnumber();
                break;
            }
        }
        unset($user);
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
                'suspended' => (bool) ($enrol['suspended'] ?? false),
                'roleids' => [(int) $enrol['roleid']],
            ];
        }
        return $indexed;
    }

    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void
    {
        $key = (string) $courseId;
        $this->state['enrolments'][$key] ??= [];
        $found = false;
        foreach ($this->state['enrolments'][$key] as &$enrol) {
            if ((int) $enrol['userid'] === $userId) {
                $enrol['roleid'] = $roleId;
                $enrol['suspended'] = $suspend;
                $found = true;
                break;
            }
        }
        unset($enrol);

        if (!$found) {
            $this->state['enrolments'][$key][] = [
                'userid' => $userId,
                'roleid' => $roleId,
                'suspended' => $suspend,
            ];
        }
        $this->saveState();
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
            'seq' => ['category' => 1, 'course' => 1, 'user' => 1, 'group' => 1],
            'categories' => [
                ['id' => 1, 'name' => '2026 - 1° Cuatrimestre', 'idnumber' => 'ciclo:2026-1C', 'parent' => 0],
            ],
            'courses' => [
                [
                    'id' => 1,
                    'fullname' => 'Análisis Matemático I - Común (2026 - 1° Cuatrimestre)',
                    'shortname' => 'AM1-COMUN-2026-1C',
                    'idnumber' => 'aula:AM1-COMUN:2026-1C',
                    'categoryid' => 1,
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
                    ['userid' => 1, 'roleid' => 5, 'suspended' => false],
                ],
            ],
            'groups' => [],
        ];
    }
}
