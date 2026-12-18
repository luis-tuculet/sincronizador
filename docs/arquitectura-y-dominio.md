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
  - Mapeo real contra el swagger de la instancia UNM (API REST v2, auth basic) y permisos del usuario `sincronizador_moodle`: ver [`guarani-api.md`](guarani-api.md).
  - `clave_moodle` no está en la API: se lee por conexión de **solo lectura** a la base de Guaraní (`GUARANI_DB_*`).
  - El vínculo comisión ↔ aula se registra en el recurso `/cursos` de Guaraní (plataforma `GUARANI_PLATAFORMA_ID`); Guaraní no guarda el grupo.
- [x] **Destino:** **Moodle 5.x** vía **Moodle Web Services (API REST oficial)** (desacoplado mediante `MoodleAdapterInterface`, con `MoodleRestAdapter` y `MoodleMockAdapter`):
  - Categorías: `core_course_get_categories`, `core_course_create_categories`
  - Cursos: `core_course_get_courses_by_field`, `core_course_create_courses`
  - Usuarios: `core_user_get_users`, `core_user_create_users`, `core_user_update_users`
  - Matriculaciones y bajas: `core_enrol_get_enrolled_users`, `enrol_manual_enrol_users`, `enrol_manual_unenrol_users`
  - Clave: **no** pasa por el Web Service (solo acepta texto plano). Se escribe `clave_moodle` ya encriptada en `mdl_user.password` por conexión directa a la base de Moodle (`MOODLE_DB_*`), igual que la página de cambio unificado.
  - Usuarios en lote: `core_user_get_users_by_field` (evita una llamada por usuario)
  - Cambio de rol: `core_role_unassign_roles` (Moodle agrega roles pero no quita el anterior)
  - Grupos: `core_group_get_course_groups`, `core_group_get_group_members`, `core_group_create_groups`, `core_group_add_group_members`, `core_group_delete_group_members`
- [x] **Identificador único de usuario:** **DNI en `username`** (normalizado en minúsculas sin puntos/espacios) y `idnumber` estable para idempotencia.
- [x] **Política de bajas (decisión UNM, dic-2026):** una baja o un cambio de comisión **desmatricula** del aula vieja y saca del grupo viejo. **Nunca se suspende** ni se borra el usuario. Los cambios de comisión suelen hacerse antes de la cursada. Las calificaciones quedan en el historial de Moodle y se recuperan si se lo vuelve a matricular (con "Recuperar calificaciones" activo).
- [x] **Clave unificada (decisión UNM, dic-2026):** la clave la gestiona Guaraní; el estudiante no la cambia en Moodle. La página de cambio unificado la escribe en ambas bases. El sincronizador la **migra siempre al crear el usuario** (por si el estudiante generó su clave antes de existir en Moodle). Si todavía no tiene clave, se lo crea igual con una clave aleatoria y sin mail.
- [x] **Modo de operación:** **Motor reutilizable** consumido tanto desde **CLI** (tareas programadas/masivas + `--dry-run`) como desde un **panel web interno** (acciones masivas e individuales con vista previa de cambios antes de aplicar).

## 3.1 Reglas de sincronización de un aula
El motor (`src/Sync/SyncEngine.php`) procesa cada aula así:
1. **Padrón consolidado por persona:** una persona puede figurar en varias comisiones del aula. Se la considera **activa si tiene al menos una inscripción activa** (no depende del orden de las comisiones). Sus roles y grupos son los de sus inscripciones activas.
2. **Roles:** se matricula con todos sus roles. Si cambió de rol, se quita el rol anterior, solo entre los roles que administra el sincronizador (estudiante, profesor, profesor sin edición). Otros roles asignados a mano en Moodle no se tocan.
3. **Grupos:** se asigna a **estudiantes y docentes** al grupo de su comisión. Los profesores sin edición no tienen `accessallgroups`, así que en modo "grupos separados" sin grupo no verían a sus alumnos. Si alguien cambió de comisión, se lo saca del grupo viejo (solo de los grupos que el sincronizador usa en esa aula).
4. **Bajas y cambios de comisión:** se toman de los inscriptos actuales de cada comisión (`sga_insc_cursada`); no hace falta leer `sga_insc_cursada_logs`.
   - Si alguien deja de figurar en todas las comisiones del aula (o figura dado de baja), se lo **desmatricula** del aula. Moodle lo saca también de los grupos.
   - Si cambió a otra comisión de **la misma aula**, sigue matriculado y solo cambia de grupo.
   - Si cambió a una comisión de **otra aula**, se lo desmatricula de la vieja y se lo matricula en la nueva.
   - Solo se desmatricula a quien tiene únicamente roles administrados (estudiante, profesor, profesor sin edición); nunca a quien tiene otros roles puestos a mano.
   - **Tope de seguridad:** si en un aula habría que desmatricular a más del `SYNC_MAX_BAJAS_PORCENTAJE` (50% por defecto, y al menos 5 personas), no se desmatricula a nadie y se informa como error para revisar.
5. **Cuándo NO se reconcilia** (no se desmatricula, no se limpian grupos ni roles sobrantes):
   - Sincronización de una sola comisión.
   - Migrar materia a un **curso existente** elegido a mano, o con un subconjunto de comisiones.
   - Si Guaraní devolvió el padrón **vacío** o falló la lectura de alguna comisión del aula.
6. **Errores aislados:** un error en un aula, una comisión o un usuario (por ejemplo, sin email válido) se registra como acción `error` y la corrida sigue. El CLI termina con código `2` si hubo errores.
7. **Auditoría:** cada ejecución deja una línea en `storage/logs/sync-audit.jsonl` con el resumen, el resultado (`ok`, `con_errores`, `abortado`) y el detalle de cada acción. **Contiene DNI y nombres:** no compartir ni commitear.
8. **Clave (`clave_moodle`):** al crear el usuario se migra siempre. Para usuarios que ya existen, según `SYNC_PASSWORD_POLICY`: `on_individual` (por defecto) la sincroniza en acciones individuales para reparar desincronizaciones; `always` también en corridas masivas (solo escribe si difiere); `create_only` nunca. Solo se escribe si tiene formato de clave encriptada; si no, se informa como error y no se escribe.
9. **Concurrencia:** solo una ejecución puede aplicar cambios a la vez (`SYNC_LOCK_FILE`). La vista previa no se bloquea.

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
- [x] **Endpoints de SIU-Guaraní 3.22 (UNM):** mapeados contra el swagger de desarrollo (dic-2026), ver [`guarani-api.md`](guarani-api.md). Falta probarlos contra el servidor y confirmar los formatos marcados como "a verificar".
- [ ] **Convención de `idnumber` para cursos, categorías y grupos:** (propuesta inicial implementada: `ciclo:{anio}-{periodo}`, `aula:{codigo}`, `grupo:{comision_id}`).
- [ ] **IDs de roles en Moodle 5.x:** confirmar los `roleid` institucionales (por defecto en Moodle: `5` = Estudiante, `3` = Profesor editor, `4` = Profesor sin permiso de edición).
