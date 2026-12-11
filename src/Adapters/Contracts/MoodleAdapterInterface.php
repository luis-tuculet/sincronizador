<?php

declare(strict_types=1);

namespace App\Adapters\Contracts;

use App\Domain\Models\Usuario;

interface MoodleAdapterInterface
{
    public function getName(): string;

    public function getDetectedVersion(): string;

    /** @return array<int, array{id:int,name:string,idnumber:string,parent:int,path:string}> */
    public function getCategories(): array;

    /** @return array{id:int,name:string,idnumber:string}|null */
    public function findCategoryByIdnumber(string $idnumber): ?array;

    /** @return array{id:int,name:string,idnumber:string} */
    public function createCategory(string $name, string $idnumber, int $parent = 0): array;

    /** @return array<int, array{id:int,fullname:string,shortname:string,idnumber:string,categoryid:int}> */
    public function getCourses(?int $categoryId = null): array;

    /** @return array{id:int,fullname:string,shortname:string,idnumber:string,categoryid:int}|null */
    public function findCourseById(int $courseId): ?array;

    /** @return array{id:int,fullname:string,shortname:string,idnumber:string,categoryid:int}|null */
    public function findCourseByIdnumber(string $idnumber): ?array;

    /** @return array{id:int,fullname:string,shortname:string,idnumber:string,categoryid:int}|null */
    public function findCourseByName(string $name, ?int $categoryId = null): ?array;

    /** @return array{id:int,fullname:string,shortname:string,idnumber:string,categoryid:int} */
    public function createCourse(string $fullname, string $shortname, string $idnumber, int $categoryId): array;

    /** @return array{id:int,username:string,firstname:string,lastname:string,email:string,idnumber:string}|null */
    public function findUserByUsername(string $username): ?array;

    /** @return array{id:int,username:string,firstname:string,lastname:string,email:string,idnumber:string} */
    public function createUser(Usuario $usuario): array;

    public function updateUser(int $moodleUserId, Usuario $usuario): void;

    /**
     * Devuelve los usuarios matriculados en un curso con su estado de suspensión.
     * @return array<string, array{id:int,username:string,firstname:string,lastname:string,email:string,suspended:bool,roleids:int[]}> Indexado por username
     */
    public function getEnrolledUsers(int $courseId): array;

    /**
     * Matricula, actualiza rol o suspende la matrícula (suspend=true -> suspend=1 en Moodle 5.x).
     */
    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void;

    /**
     * @return array<string, array{id:int,name:string,idnumber:string,members:int[]}> Indexado por idnumber
     */
    public function getCourseGroups(int $courseId): array;

    /** @return array{id:int,name:string,idnumber:string} */
    public function createGroup(int $courseId, string $name, string $idnumber): array;

    public function addGroupMember(int $groupId, int $userId): void;
}
