<?php

declare(strict_types=1);

namespace Tests;

use App\Adapters\Contracts\MoodleAdapterInterface;
use App\Domain\Models\Usuario;

/**
 * Envuelve a otro adaptador de Moodle y hace fallar createCourse para los shortnames indicados
 * (simula un error del Web Service en una sola aula).
 */
final class FlakyMoodle implements MoodleAdapterInterface
{
    /** @var array<string, bool> */
    public array $fallarCrearCurso = [];

    public function __construct(private readonly MoodleAdapterInterface $inner)
    {
    }

    public function createCourse(string $fullname, string $shortname, string $idnumber, int $categoryId): array
    {
        if (isset($this->fallarCrearCurso[$shortname])) {
            throw new \RuntimeException("Moodle WS (core_course_create_courses) rechazó la operación: error simulado para {$shortname}");
        }
        return $this->inner->createCourse($fullname, $shortname, $idnumber, $categoryId);
    }

    public function getName(): string { return $this->inner->getName(); }
    public function getDetectedVersion(): string { return $this->inner->getDetectedVersion(); }
    public function getCategories(): array { return $this->inner->getCategories(); }
    public function findCategoryByIdnumber(string $idnumber): ?array { return $this->inner->findCategoryByIdnumber($idnumber); }
    public function createCategory(string $name, string $idnumber, int $parent = 0): array { return $this->inner->createCategory($name, $idnumber, $parent); }
    public function getCourses(?int $categoryId = null): array { return $this->inner->getCourses($categoryId); }
    public function findCourseById(int $courseId): ?array { return $this->inner->findCourseById($courseId); }
    public function findCourseByIdnumber(string $idnumber): ?array { return $this->inner->findCourseByIdnumber($idnumber); }
    public function findCourseByName(string $name, ?int $categoryId = null): ?array { return $this->inner->findCourseByName($name, $categoryId); }
    public function findUserByUsername(string $username): ?array { return $this->inner->findUserByUsername($username); }
    public function findUsersByUsernames(array $usernames): array { return $this->inner->findUsersByUsernames($usernames); }
    public function createUser(Usuario $usuario): array { return $this->inner->createUser($usuario); }
    public function updateUser(int $moodleUserId, Usuario $usuario): void { $this->inner->updateUser($moodleUserId, $usuario); }
    public function setPasswordHash(int $moodleUserId, string $passwordHash): bool { return $this->inner->setPasswordHash($moodleUserId, $passwordHash); }
    public function unenrolUser(int $courseId, int $userId): void { $this->inner->unenrolUser($courseId, $userId); }
    public function getEnrolledUsers(int $courseId): array { return $this->inner->getEnrolledUsers($courseId); }
    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void { $this->inner->enrolUser($courseId, $userId, $roleId, $suspend); }
    public function unassignRole(int $courseId, int $userId, int $roleId): void { $this->inner->unassignRole($courseId, $userId, $roleId); }
    public function getCourseGroups(int $courseId): array { return $this->inner->getCourseGroups($courseId); }
    public function createGroup(int $courseId, string $name, string $idnumber): array { return $this->inner->createGroup($courseId, $name, $idnumber); }
    public function addGroupMember(int $groupId, int $userId): void { $this->inner->addGroupMember($groupId, $userId); }
    public function removeGroupMember(int $groupId, int $userId): void { $this->inner->removeGroupMember($groupId, $userId); }
}
