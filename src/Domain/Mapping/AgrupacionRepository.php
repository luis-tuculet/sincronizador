<?php

declare(strict_types=1);

namespace App\Domain\Mapping;

final class AgrupacionRepository
{
    public function __construct(private readonly string $filePath)
    {
    }

    /**
     * @return array{
     *   comisiones_como_grupos: array<int, array{
     *     materia_codigo:string,
     *     aula_idnumber:string,
     *     aula_shortname:string,
     *     aula_fullname:string,
     *     comision_codigos?:string[]
     *   }>,
     *   materias_inter_carrera: array<int, array{
     *     aula_idnumber:string,
     *     aula_shortname:string,
     *     aula_fullname:string,
     *     materias_codigos:string[],
     *     crear_grupos_por_comision?:bool
     *   }>
     * }
     */
    public function load(): array
    {
        if (!is_file($this->filePath)) {
            return [
                'comisiones_como_grupos' => [],
                'materias_inter_carrera' => [],
            ];
        }

        $raw = file_get_contents($this->filePath);
        if ($raw === false || trim($raw) === '') {
            return [
                'comisiones_como_grupos' => [],
                'materias_inter_carrera' => [],
            ];
        }

        $data = json_decode($raw, true);
        if (!is_array($data)) {
            throw new \RuntimeException("Archivo de agrupaciones JSON inválido: {$this->filePath}");
        }

        return [
            'comisiones_como_grupos' => is_array($data['comisiones_como_grupos'] ?? null) ? $data['comisiones_como_grupos'] : [],
            'materias_inter_carrera' => is_array($data['materias_inter_carrera'] ?? null) ? $data['materias_inter_carrera'] : [],
        ];
    }
}
