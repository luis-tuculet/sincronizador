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

    /**
     * Búsqueda en lote (evita una llamada por usuario en corridas masivas).
     *
     * @param string[] $usernames
     * @return array<string, array{id:int,username:string,firstname:string,lastname:string,email:string,idnumber:string}> Indexado por username (minúsculas); los que no existen no aparecen
     */
    public function findUsersByUsernames(array $usernames): array;

    /**
     * Crea el usuario con una clave aleatoria que nadie conoce y SIN enviar mail.
     * La clave real se escribe después con setPasswordHash() (la de Guaraní), o la pone la página
     * de cambio unificado cuando el estudiante genere su clave en Guaraní.
     *
     * @return array{id:int,username:string,firstname:string,lastname:string,email:string,idnumber:string}
     */
    public function createUser(Usuario $usuario): array;

    /** Actualiza nombre, apellido, email (solo si viene informado) e idnumber. Nunca toca la clave. */
    public function updateUser(int $moodleUserId, Usuario $usuario): void;

    /**
     * Escribe la clave ya encriptada (clave_moodle de Guaraní) en mdl_user.password, igual que la página
     * de cambio unificado. No pasa por el Web Service: éste solo acepta claves en texto plano.
     *
     * @return bool true si la clave cambió, false si ya era la misma
     */
    public function setPasswordHash(int $moodleUserId, string $passwordHash): bool;

    /**
     * Devuelve los usuarios matriculados en un curso.
     * "suspended" se refiere a la MATRÍCULA en el curso (no a la cuenta del usuario).
     *
     * @return array<string, array{id:int,username:string,firstname:string,lastname:string,email:string,suspended:bool,roleids:int[]}> Indexado por username
     */
    public function getEnrolledUsers(int $courseId): array;

    /**
     * Matricula, suspende o reactiva la matrícula (suspend=true -> suspend=1 en Moodle 5.x).
     * Si el usuario ya está matriculado, Moodle AGREGA el rol indicado sin quitar los anteriores:
     * para quitar un rol usar unassignRole().
     */
    public function enrolUser(int $courseId, int $userId, int $roleId, bool $suspend = false): void;

    /** Quita un rol del usuario en el contexto del curso (no desmatricula ni borra calificaciones). */
    public function unassignRole(int $courseId, int $userId, int $roleId): void;

    /**
     * Desmatricula al usuario del curso (enrol_manual_unenrol_users). Moodle lo saca también de los grupos del curso.
     * Las calificaciones quedan en el historial y se recuperan si se lo vuelve a matricular
     * (si "Recuperar calificaciones" está activo en Moodle).
     */
    public function unenrolUser(int $courseId, int $userId): void;

    /**
     * @return array<string, array{id:int,name:string,idnumber:string,members:int[]}> Indexado por idnumber, con los IDs de usuario miembros
     */
    public function getCourseGroups(int $courseId): array;

    /** @return array{id:int,name:string,idnumber:string} */
    public function createGroup(int $courseId, string $name, string $idnumber): array;

    public function addGroupMember(int $groupId, int $userId): void;

    public function removeGroupMember(int $groupId, int $userId): void;
}
