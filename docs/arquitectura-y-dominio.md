# Arquitectura y Dominio — Sincronizador Guaraní-Moodle

## 1. Alcance Funcional
Este documento define las entidades y reglas de negocio para sincronizar **SIU-Guaraní** con **Moodle**.

### Entidades a sincronizar
| Entidad SIU-Guaraní | Destino en Moodle | Notas |
| :--- | :--- | :--- |
| **Ciclo Lectivo / Período** | Categoría de cursos (o prefijo/estructura de categorías) | Define el contexto temporal de las aulas. |
| **Materia** | Aula / Curso (o agrupada con otras materias) | Puede tener mapeo 1:1 o N:1 entre carreras. |
| **Comisión** | Aula individual o **Grupo** dentro de un aula | Varias comisiones pueden convivir como grupos en una misma aula. |
| **Usuario** (Docente / Alumno) | Usuario Moodle + Matriculación + Membresía de Grupo | Identificador único estable (ej. DNI / CUIL / legajo / username institucional). |

## 2. Escenarios Clave de Mapeo
1. **Varias comisiones → 1 aula con grupos:**
   - Una materia con comisiones A, B y C se migra a una única aula en Moodle, creando un grupo por comisión y asignando a cada estudiante/docente a su grupo correspondiente.
2. **Materias de diferentes carreras → 1 aula única:**
   - Materias equivalentes o compartidas entre distintas carreras (con distintos códigos en SIU-Guaraní) se agrupan mediante una tabla/regla de mapeo hacia una misma aula destino (y opcionalmente grupos por carrera o comisión).
3. **Acciones masivas e individuales:**
   - **Masivas:** sincronizar todo un ciclo lectivo, carrera o conjunto filtrado de materias/comisiones.
   - **Individuales:** sincronizar una única aula, una comisión específica o un usuario puntual.

## 3. Decisiones Técnicas Confirmadas
- [x] **Stack técnico:** **PHP 8.2+** sobre **XAMPP** en desarrollo local (sin Docker), con arquitectura desacoplada por capas (`Core/SyncEngine` + `Adapters` + `CLI` + `Web UI`).
- [x] **Origen de datos:** **SIU-Guaraní 3.22** vía **API REST** (desacoplado mediante interfaz `GuaraniAdapterInterface`, con `GuaraniRestAdapter` y `GuaraniMockAdapter` para pruebas locales).
- [x] **Destino:** **Moodle 5.x** vía **Moodle Web Services (API REST oficial)** (desacoplado mediante `MoodleAdapterInterface`, con `MoodleRestAdapter` y `MoodleMockAdapter`):
  - Categorías: `core_course_get_categories`, `core_course_create_categories`
  - Cursos: `core_course_get_courses_by_field`, `core_course_create_courses`
  - Usuarios: `core_user_get_users`, `core_user_create_users`, `core_user_update_users`
  - Matriculaciones y suspensiones: `core_enrol_get_enrolled_users`, `enrol_manual_enrol_users` (con `suspend=1` para bajas)
  - Grupos: `core_group_get_course_groups`, `core_group_create_groups`, `core_group_add_group_members`, `core_group_delete_group_members`
- [x] **Identificador único de usuario:** **DNI en `username`** (normalizado en minúsculas sin puntos/espacios) y `idnumber` estable para idempotencia.
- [x] **Política de bajas:** **Suspender matrícula** (`suspend = 1` en `enrol_manual_enrol_users`), conservando historial y calificaciones del estudiante en Moodle.
- [x] **Modo de operación:** **Motor reutilizable** consumido tanto desde **CLI** (tareas programadas/masivas + `--dry-run`) como desde un **panel web interno** (acciones masivas e individuales con vista previa de cambios antes de aplicar).

## 4. Arquitectura Propuesta (Capas)
```text
src/
├── Config/          # Carga de .env y configuración de reglas/mapeos
├── Clients/
│   ├── GuaraniClient.php   # Cliente HTTP para API REST de SIU-Guaraní 3
│   └── MoodleClient.php    # Cliente HTTP para Moodle Web Services REST
├── Domain/
│   ├── Models/             # DTOs: CicloLectivo, Materia, Comision, Usuario, AulaDestino
│   └── Mapping/            # Reglas de agrupación (N comisiones -> grupos; N materias inter-carrera -> 1 aula)
├── Sync/
│   ├── SyncPlan.php        # Plan de cambios (para dry-run y vista previa web)
│   └── SyncEngine.php      # Motor idempotente (ejecución masiva o individual)
├── Storage/                # Repositorio de reglas de agrupación y logs de auditoría (SQLite/JSON)
├── Cli/                    # Comandos de consola (bin/sync)
└── Web/                    # Panel web interno (acciones masivas/individuales + vista previa)
```

## 5. Decisiones Pendientes por Definir en Equipo
- [ ] **Endpoints exactos habilitados en SIU-Guaraní 3.22 (UNM):** confirmar rutas/parámetros reales de la instancia para completar el mapeo en `GuaraniRestAdapter`.
- [ ] **Convención de `idnumber` para cursos, categorías y grupos:** (propuesta inicial implementada: `ciclo:{anio}-{periodo}`, `aula:{codigo}`, `grupo:{comision_id}`).
- [ ] **IDs de roles en Moodle 5.x:** confirmar los `roleid` institucionales (por defecto en Moodle: `5` = Estudiante, `3` = Profesor editor, `4` = Profesor sin permiso de edición).
