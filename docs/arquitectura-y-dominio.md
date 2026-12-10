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

## 3. Decisiones Pendientes por Definir en Equipo
- [ ] **Stack técnico del script:** (ej. Python / PHP / Node.js).
- [ ] **Origen de datos en SIU-Guaraní:** API REST de Guaraní 3, vistas/consultas SQL directas a PostgreSQL, o exportación intermedia.
- [ ] **Integración con Moodle:** Moodle Web Services REST API (`core_user_*`, `core_course_*`, `enrol_manual_*`, `core_group_*`) o plugin/CLI de Moodle.
- [ ] **Convención de `idnumber` en Moodle:** clave única determinística para garantizar idempotencia en cursos, categorías, usuarios y grupos.
- [ ] **Política de bajas/desmatriculaciones:** suspender matrícula vs. desmatricular vs. solo altas/actualizaciones.
