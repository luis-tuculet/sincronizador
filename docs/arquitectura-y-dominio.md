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
- [x] **Stack técnico:** **PHP 8.2+** (mismo ecosistema que Moodle y SIU-Guaraní), con Composer y arquitectura desacoplada por capas (`Core/SyncEngine` + `Clients` + `CLI` + `Web UI`).
- [x] **Origen de datos en SIU-Guaraní:** **API REST de SIU-Guaraní 3**.
- [x] **Integración con Moodle:** **Moodle Web Services (API REST oficial)** (`core_course_get_categories`, `core_course_create_categories`, `core_course_get_courses_by_field`, `core_course_create_courses`, `core_user_get_users`, `core_user_create_users`, `core_user_update_users`, `enrol_manual_enrol_users`, `enrol_manual_unenrol_users`, `core_group_get_course_groups`, `core_group_create_groups`, `core_group_add_group_members`).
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
- [ ] **Versión exacta de PHP objetivo en servidor** (ej. PHP 8.2 / 8.3) y **versión de Moodle** (4.x / 5.x).
- [ ] **Endpoints disponibles en la instancia de SIU-Guaraní 3** (documentación Swagger/OpenAPI o lista de recursos habilitados en la UNM).
- [ ] **Convención de `idnumber` en Moodle:** clave única determinística para garantizar idempotencia en categorías, cursos, grupos y usuarios.
- [ ] **Política de bajas/desmatriculaciones:** suspender matrícula vs. desmatricular vs. solo altas/actualizaciones.
- [ ] **Persistencia de agrupaciones personalizadas:** dónde guardar las reglas de "materias de distintas carreras → 1 aula" y "comisiones → grupos" (ej. SQLite local o archivo JSON versionable/editable desde el panel web).
