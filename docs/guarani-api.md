# API REST de SIU-Guaraní (UNM): cómo la usa el sincronizador

Mapeo hecho con el swagger de la instancia de desarrollo (API REST v2, Guaraní 3.22, autenticación **basic**), en diciembre de 2026.
El código está en `src/Adapters/Guarani/GuaraniRestAdapter.php`.

## 1. Qué dato sale de dónde

| Dato | Endpoint | Notas |
|---|---|---|
| Ciclos lectivos | `GET /comisiones` (paginado) | No hay endpoint de períodos y `PeriodoLectivo` solo tiene id y nombre (revisado en el swagger completo). Se arman con el `periodo_lectivo` de las comisiones. El año académico no viene en la API ("2° Cuatrimestre"): se lee de la base (`GUARANI_DB_ANIO_SQL`). |
| Materias | `GET /comisiones` | La `actividad` (`codigo`, `nombre`) de cada comisión. El id de materia es el **código** de actividad. |
| Comisiones | `GET /comisiones` | Solo devuelve comisiones **activas**. Se lee una vez por ejecución y se filtra en memoria. |
| Estudiantes de una comisión | `GET /inscripciones?comision=X&estado_inscripcion=AP` | Inscripciones vigentes (`sga_insc_cursada`). Vigente = estado en `GUARANI_ESTADOS_INSCRIPCION_ACTIVOS` (por defecto `A`). Quien no aparece (baja o cambio de comisión) se desmatricula del aula. |
| Docentes de una comisión | `GET /comisiones/{id}/docentes` | Solo si el período lectivo está activo. El rol depende de `responsabilidad` (ver `GUARANI_RESPONSABILIDADES_NO_EDITOR`). |
| Email del docente | `GET /docentes/{id_docente}` | El listado de docentes de la comisión no trae email. Una llamada por docente, con cache. |
| Usuario puntual por DNI | Base de solo lectura (id de persona por número de documento) y `GET /personas/{persona}/datospersonales` | `GET /personas` exige país + tipo + número de documento, que varían según la persona; por eso el id se busca en la base con las mismas columnas que la clave. Nombre, apellido y mail salen de `datospersonales`. |
| Carrera de cada materia (opcional) | `GET /planes-versiones` y `GET /planes-versiones/{id}/actividades` | Solo con `GUARANI_RESOLVER_CARRERAS=true`: hace una llamada por versión de plan. Sirve para las subcategorías por carrera. |
| Vínculo comisión ↔ aula de Moodle | `GET/POST /cursos`, `GET /cursos/{id}`, `PUT/DELETE /cursos/{id}/comisiones/{id}` | Un "curso" de Guaraní es un aula de Moodle (`id_curso_externo` = id del curso de Moodle) en la plataforma `GUARANI_PLATAFORMA_ID`. Si la comisión estaba en otra aula, se la saca de esa. **No guarda el grupo.** |
| `clave_moodle` | **No está en la API** | Se lee por conexión de solo lectura a la base (`GUARANI_DB_*`). Consulta por defecto en `.env.example`, configurable con `GUARANI_DB_CLAVE_SQL`. |

## 2. A verificar contra el servidor

- Formato de `documento` en `/comisiones/{id}/docentes`: se toma el último tramo y se sacan puntos y guiones (`"DNI 30.123.456"` → `30123456`).
- Valores reales de `estado` en `/inscripciones` (se asume `A` aceptada y `P` pendiente). **Decisión UNM:** solo se matriculan las aceptadas (`GUARANI_ESTADOS_INSCRIPCION_ACTIVOS=A`).
- Nombres exactos de las `responsabilidad` docentes, para completar `GUARANI_RESPONSABILIDADES_NO_EDITOR`.
- ~~Formato del nombre del período lectivo~~: confirmado sin año ("2° Cuatrimestre", "1° Anual"); el año se lee de `sga_periodos.anio_academico`.
- Si `GET /cursos` trae `comisiones`; si no las trae, se piden a `GET /cursos/{id}`.
- ~~Si el `page` de los listados empieza en 0 o en 1.~~ Confirmado: empieza en **1** (`page=0` devuelve HTTP 400).
- ~~Tablas y columnas de la consulta de `clave_moodle`~~: confirmado `negocio.mdp_personas.clave_moodle` (dic-2026).
- ID de la plataforma Moodle en Guaraní (`GUARANI_PLATAFORMA_ID`).

## 3. Usuario de API y permisos

En el servidor de Guaraní:

1. `instalacion/i__desarrollo/p__guarani/rest/servidor_usuarios.ini`:
   ```ini
   [sincronizador_moodle]
   password = "<clave propia, no commitear>"
   ```
2. `instalacion/i__desarrollo/p__guarani/rest/recursos_usuarios.php`: definir `$usuarios_moodle = ['sincronizador_moodle'];` **sin agregarlo a `$todos`**, y sumarlo a estos recursos:

| Recurso | Métodos |
|---|---|
| `status`, `info`, `api-docs` | GET |
| `comisiones`, `comisiones/id`, `comisiones/id/docentes` | GET |
| `inscripciones` | GET |
| `docentes/id` | GET |
| `personas`, `personas/id/datospersonales` | GET |
| `planes-versiones`, `planes-versiones/id/actividades` | GET |
| `cursos` | GET, POST |
| `cursos/id` | GET |
| `cursos/id/comisiones/id` | PUT, DELETE |

Las escrituras se limitan al vínculo comisión ↔ aula. Si no se quiere que escriba en Guaraní, se quitan `cursos` POST y `cursos/id/comisiones/id`, y se deja `GUARANI_PLATAFORMA_ID=0`.

Para probar la conexión: `GET <url>/status` con el usuario debe devolver 200.

## 4. Usuario de base de solo lectura (para `clave_moodle`)

Lo crea un administrador de PostgreSQL en la base de Guaraní. Tiene permiso solo sobre las columnas que usan las consultas (clave y año académico), nada más.

Sin la clave de `postgres`: entrar por SSH **al servidor donde corre PostgreSQL**, con root o sudo, y abrir la consola como el usuario del sistema `postgres`. La autenticación *peer* del socket local no pide clave:

```bash
sudo -u postgres psql          # si hay varias instancias: pg_lsclusters y agregar -p <puerto>
\l                             -- buscar el nombre de la base de Guaraní
\c <base_guarani>              -- los GRANT de esquema y tabla se ejecutan conectado a ESA base
```

Para no dejar la clave en el historial de psql, crear el rol sin `PASSWORD` y después usar `\password sincronizador_moodle_ro`. Si PostgreSQL corre en Docker: `docker exec -it <contenedor> psql -U postgres`.

```sql
CREATE ROLE sincronizador_moodle_ro LOGIN PASSWORD '<clave propia, no commitear>'
  CONNECTION LIMIT 3;
ALTER ROLE sincronizador_moodle_ro SET default_transaction_read_only = on;
ALTER ROLE sincronizador_moodle_ro SET statement_timeout = '10s';

GRANT CONNECT ON DATABASE <base_guarani> TO sincronizador_moodle_ro;
GRANT USAGE ON SCHEMA negocio TO sincronizador_moodle_ro;
GRANT SELECT (persona, documento_principal, clave_moodle) ON negocio.mdp_personas TO sincronizador_moodle_ro;
GRANT SELECT (documento, nro_documento) ON negocio.mdp_personas_documentos TO sincronizador_moodle_ro;
GRANT SELECT (periodo_lectivo, periodo) ON negocio.sga_periodos_lectivos TO sincronizador_moodle_ro;
GRANT SELECT (periodo, anio_academico) ON negocio.sga_periodos TO sincronizador_moodle_ro;
```

Si se cambia `GUARANI_DB_CLAVE_SQL` o `GUARANI_DB_ANIO_SQL`, hay que dar SELECT también sobre las columnas nuevas que use.

En `pg_hba.conf`, permitir solo desde la máquina del sincronizador y recargar la configuración (`SELECT pg_reload_conf();`):

```
host  <base_guarani>  sincronizador_moodle_ro  <IP del sincronizador>/32  scram-sha-256
```

Prueba, conectado con ese usuario:

```sql
-- Debe devolver la clave (o NULL):
SELECT p.clave_moodle FROM negocio.mdp_personas p
JOIN negocio.mdp_personas_documentos d ON d.documento = p.documento_principal
WHERE d.nro_documento = '<un DNI de prueba>';

-- Debe fallar con "permission denied":
SELECT * FROM negocio.mdp_personas LIMIT 1;
```

PHP necesita la extensión `pdo_pgsql`: en Linux (Debian/Ubuntu) `sudo apt install php8.2-pgsql` (con la versión de PHP del servidor); en XAMPP, `extension=pdo_pgsql` en `php.ini`. Reiniciar Apache o PHP-FPM.

La IP de `pg_hba.conf` es la del servidor donde corre el sincronizador.
