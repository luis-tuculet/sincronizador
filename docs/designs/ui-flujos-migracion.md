# Especificación Técnica: Flujos Funcionales del Panel Web y Motor de Sincronización

## 1. Objetivos (Goals)
Soportar de extremo a extremo (UI Web + `SyncEngine` + Adaptadores `mock` y `rest` de SIU-Guaraní 3.22 y Moodle 5.x) los 5 flujos operativos requeridos:
1. **Migrar 1 Materia → Curso Moodle (Existente o Nuevo):** seleccionar una materia de Guaraní y elegir si migra a un curso ya existente en Moodle o crea uno nuevo en una categoría/subcategoría elegida.
2. **Comisiones → Grupos:** si la materia (o conjunto de materias unificadas) tiene más de una comisión, matricular a estudiantes/docentes y asignar cada comisión como grupo dentro del curso Moodle.
3. **Acciones Individuales sobre Estudiantes/Docentes en un Curso:** buscar/seleccionar un usuario (por DNI o desde el listado del curso/Guaraní) y ejecutar sobre un curso Moodle específico: sincronizar desde Guaraní, matricular/cambiar rol (+ grupo opcional), suspender matrícula (`suspend=1`) o reactivar matrícula (`suspend=0`).
4. **Asociar Materias de Diferentes Carreras (Inter-carrera):** crear, editar, eliminar y ejecutar asociaciones de N materias de distintas carreras (ej. *Matemáticas 1 - Lic. en Economía* + *Matemáticas - Lic. en Comunicación* + *Matemáticas - Abogacía*) hacia un único curso Moodle (nuevo o existente), convirtiendo sus comisiones en grupos.
5. **Migración Global Preconfigurada:** preconfigurar en `config/agrupaciones.json` la categoría/subcategoría destino, la estrategia de resolución de aulas (*buscar por nombre o crear si no existe*, o *por idnumber*) y las unificaciones inter-carrera, con vista previa (`dry-run`) y ejecución masiva.

## 2. No-Objetivos (Non-Goals)
- No se elimina historial ni calificaciones: las bajas siempre suspenden matrícula (`suspend = 1`).
- No se introducen dependencias externas pesadas (sin frameworks JS ni Docker); PHP 8.2 puro + HTML/CSS/JS vanilla limpio y mantenible.
- No se modifican credenciales ni se exponen tokens en el cliente.

## 3. Contratos de Adaptadores (`MoodleAdapterInterface`)
Métodos nuevos a agregar en `MoodleAdapterInterface`, `MoodleMockAdapter` y `MoodleRestAdapter`:
- `getCategories(): array` → `array<int, array{id:int, name:string, idnumber:string, parent:int, path:string}>` (WS: `core_course_get_categories`).
- `getCourses(?int $categoryId = null): array` → `array<int, array{id:int, fullname:string, shortname:string, idnumber:string, categoryid:int}>` (WS: `core_course_get_courses` / `core_course_get_courses_by_field`).
- `findCourseById(int $courseId): ?array` (WS: `core_course_get_courses_by_field`, `field=id`).
- `findCourseByName(string $name, ?int $categoryId = null): ?array` (búsqueda normalizada case-insensitive por `fullname` o `shortname`, filtrable por categoría).
- Extensión de `getEnrolledUsers(int $courseId)` para devolver también `firstname`, `lastname`, `email` cuando estén disponibles.

## 4. Esquema Persistido (`config/agrupaciones.json`)
```json
{
  "global_config": {
    "target_category_id": 2,
    "course_match_strategy": "find_by_name_or_create",
    "auto_groups_if_multiple_comisiones": true
  },
  "materias_inter_carrera": [
    {
      "id": "matematicas-comun",
      "aula_idnumber": "aula:MAT-COMUN",
      "aula_shortname": "MAT-COMUN",
      "aula_fullname": "Matemáticas - Común Inter-carrera",
      "materias_codigos": ["ECO-MAT1", "COM-MAT", "ABO-MAT"],
      "destino_modo": "find_or_create",
      "moodle_course_id": null,
      "moodle_category_id": 2,
      "crear_grupos_por_comision": true
    }
  ],
  "comisiones_como_grupos": []
}
```

## 5. Métodos del Motor (`SyncEngine`)
- `syncCiclo(string $cicloId, bool $dryRun = true, ?array $globalOverride = null): SyncReport`
- `syncMateria(string $cicloId, string $materiaCodigo, array $destinoConfig, bool $dryRun = true): SyncReport`
- `syncInterCarreraRule(string $cicloId, string $ruleId, bool $dryRun = true): SyncReport`
- `syncUsuarioEnCurso(string $dni, int $courseId, string $operacion, ?string $rol = null, ?int $groupId = null, bool $dryRun = true): SyncReport`
- Deduplicación de acciones planificadas en modo `dry-run` (`$plannedUsers`, `$plannedCourses`, `$plannedGroups`) para que los conteos de vista previa coincidan 1:1 con aplicar.

## 6. Arquitectura del Panel Web (`public/index.php`)
5 pestañas claras y directas en el panel:
1. **Migrar Materia** (Requisitos 1 y 2)
2. **Unificar Carreras** (Requisito 4)
3. **Estudiantes / Docentes** (Requisito 3)
4. **Migración Global** (Requisito 5)
5. **Estado Moodle** (vista rápida de categorías, cursos, grupos y matriculados/suspendidos en el entorno activo para verificar resultados al instante)
