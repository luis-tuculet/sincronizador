# Moodle 5.x: configurar el acceso del sincronizador

El sincronizador usa dos accesos a Moodle:

1. **Web Services REST**, con un token, para categorías, cursos, usuarios, matrículas y grupos.
2. **La base de datos**, solo para escribir la clave encriptada en `mdl_user.password`. El Web Service solo acepta claves en texto plano, así que hace lo mismo que la página de cambio unificado.

Todo se hace como administrador de Moodle. Los menús son los de Moodle 5.x (Administración del sitio).

## 1. Habilitar los Web Services y el protocolo REST

1. **General → Funcionalidades avanzadas**: marcar *Habilitar servicios web* y guardar.
2. **Servidor → Servicios web → Administrar protocolos**: habilitar **REST** (el ojo abierto).
3. **Plugins → Matriculaciones → Administrar plugins de matriculación**: tienen que estar habilitadas la **Matriculación manual** y la opción de agregarla a los cursos nuevos. El sincronizador matricula y desmatricula con ese método.

## 2. Usuario del servicio

1. **Usuarios → Agregar usuario**: por ejemplo `ws_sincronizador`, método de autenticación *Cuentas manuales*, con una clave larga. No usar un administrador.
2. **Usuarios → Permisos → Definir roles → Agregar un nuevo rol**:
   - Nombre: `Web service sincronizador`. Contexto: **Sistema**.
   - Permitir (*Allow*) estas capacidades:

| Para | Capacidades |
|---|---|
| Usar REST | `webservice/rest:use` |
| Categorías | `moodle/category:manage`, `moodle/category:viewhiddencategories` |
| Cursos | `moodle/course:create`, `moodle/course:view`, `moodle/course:update`, `moodle/course:viewhiddencourses`, `moodle/course:visibility` |
| Usuarios | `moodle/user:create`, `moodle/user:update`, `moodle/user:viewdetails`, `moodle/user:viewalldetails`, `moodle/user:viewhiddendetails` |
| Matrículas | `enrol/manual:enrol`, `enrol/manual:unenrol`, `moodle/course:enrolreview`, `moodle/course:viewparticipants`, `moodle/role:assign` |
| Grupos | `moodle/course:managegroups`, `moodle/site:accessallgroups` |

   - En la pestaña **Permitir asignaciones de rol** de ese rol, permitirle asignar *Estudiante*, *Profesor* y *Profesor sin permiso de edición*. Sin esto, `enrol_manual_enrol_users` y `core_role_unassign_roles` fallan aunque tenga `moodle/role:assign`.
3. **Usuarios → Permisos → Asignar roles de sistema**: asignar ese rol a `ws_sincronizador`.

## 3. Servicio externo y funciones

1. **Servidor → Servicios web → Servicios externos → Agregar**:
   - Nombre: `Sincronizador Guaraní`. Marcar *Habilitado* y *Solo usuarios autorizados*.
2. En la lista, en ese servicio, **Funciones → Agregar funciones**, y agregar estas 19:

```
core_webservice_get_site_info
core_course_get_categories
core_course_create_categories
core_course_get_courses
core_course_get_courses_by_field
core_course_create_courses
core_user_get_users
core_user_get_users_by_field
core_user_create_users
core_user_update_users
core_enrol_get_enrolled_users
enrol_manual_enrol_users
enrol_manual_unenrol_users
core_role_unassign_roles
core_group_get_course_groups
core_group_get_group_members
core_group_create_groups
core_group_add_group_members
core_group_delete_group_members
```

3. **Usuarios autorizados**: agregar `ws_sincronizador`.

## 4. Token

**Servidor → Servicios web → Administrar tokens → Crear token**:
- Usuario: `ws_sincronizador`. Servicio: `Sincronizador Guaraní`.
- **Restricción de IP**: la IP del servidor donde corre el sincronizador.
- *Válido hasta*: opcional, por ejemplo fin de año.

El token se muestra una sola vez: va directo a `MOODLE_WS_TOKEN` en el `.env` del servidor, nunca al repositorio.

## 5. Usuario de base de datos (solo para `mdl_user.password`)

Lo crea quien administra la base de Moodle. Solo puede leer y escribir esas columnas de `mdl_user`. Si el prefijo no es `mdl_`, ajustar el nombre de la tabla y `MOODLE_DB_PREFIX`.

**MySQL / MariaDB**

```sql
CREATE USER 'sincronizador_pw'@'<IP del sincronizador>' IDENTIFIED BY '<clave propia>';
GRANT SELECT (id, deleted, password, timemodified), UPDATE (password, timemodified)
  ON <base_moodle>.mdl_user TO 'sincronizador_pw'@'<IP del sincronizador>';
```

DSN: `mysql:host=<servidor>;dbname=<base_moodle>;charset=utf8mb4`

**PostgreSQL**

```sql
CREATE ROLE sincronizador_pw LOGIN PASSWORD '<clave propia>' CONNECTION LIMIT 3;
GRANT CONNECT ON DATABASE <base_moodle> TO sincronizador_pw;
GRANT USAGE ON SCHEMA public TO sincronizador_pw;
GRANT SELECT (id, deleted, password, timemodified), UPDATE (password, timemodified)
  ON public.mdl_user TO sincronizador_pw;
```

Además, en `pg_hba.conf`: `host <base_moodle> sincronizador_pw <IP del sincronizador>/32 scram-sha-256`.

DSN: `pgsql:host=<servidor>;port=5432;dbname=<base_moodle>`

## 6. Probar

En el servidor del sincronizador: `php bin/check.php`. Ver la sección "Prueba de conexiones" del README.
