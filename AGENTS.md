# Sincronizador Guaraní-Moodle — Reglas del Proyecto (`AGENTS.md`)

> Este archivo es la **fuente única de verdad** para agentes de IA (Antigravity y Claude Code / Claude Team). `CLAUDE.md` importa este archivo directamente.

## 1. Objetivo y Stack del Proyecto
Desarrollar un sistema en **PHP 8.2+** sobre **XAMPP** en desarrollo local (sin Docker), con **motor reutilizable + CLI + panel web interno**, para sincronizar datos académicos desde la **API REST de SIU-Guaraní 3.22** hacia **Moodle 5.x (Web Services REST API oficial)**, cubriendo:
- **Usuarios** (docentes, estudiantes y roles institucionales) identificados por **DNI en `username`**.
- **Ciclos Lectivos** (períodos/categorías de cursos).
- **Materias** y **Comisiones**.
- **Migración flexible de comisiones:** múltiples comisiones de una materia pueden mapearse como **grupos** dentro de una misma aula de Moodle.
- **Agrupación inter-carrera:** múltiples materias pertenecientes a **diferentes carreras** pueden agruparse y migrarse a una **única aula** compartida en Moodle.
- **Política de bajas:** una baja en una comisión de Guaraní (o un cambio de comisión) **desmatricula** al usuario de esa aula y lo saca de su grupo (`enrol_manual_unenrol_users`). **Nunca se suspende** ni se borra el usuario de Moodle. Se toma de los inscriptos actuales de cada comisión (`sga_insc_cursada`).
- **Clave unificada:** la clave de Moodle es siempre la de Guaraní (`mdp_personas.clave_moodle`, ya encriptada). Se escribe directo en `mdl_user.password` (como la página de cambio unificado) y **se migra siempre al crear el usuario**. El estudiante no cambia su clave en Moodle.
- **Modos de ejecución:** soporte tanto para **acciones masivas** (por ciclo lectivo, carrera o lote) como para **acciones individuales** (una materia, comisión o usuario puntual), siempre con **vista previa / dry-run** previa a aplicar cambios.

## 2. Reglas de Seguridad y Datos Sensibles
- **Nunca commitear credenciales reales** (tokens de Moodle Web Services, accesos a base de datos o API de SIU-Guaraní, `.env`, dumps con datos personales/DNI/emails reales de alumnos o docentes).
- Toda configuración sensible debe cargarse mediante variables de entorno documentadas en `.env.example`.
- Cualquier operación masiva sobre Moodle debe contemplar modo **dry-run** (simulación previa sin escribir cambios) y registro de auditoría/logs antes de ejecutarse en producción.
- Toda sincronización debe ser **idempotente**: re-ejecutar el script no debe duplicar aulas, usuarios, matriculaciones ni grupos.

## 3. Convenciones de Colaboración (Antigravity + Claude Team)
- **Rama principal:** `main` (protegida / estable).
- **Trabajo diario:** crear ramas descriptivas por funcionalidad o fix (`feat/...`, `fix/...`, `docs/...`) y coordinar cambios vía Pull Request.
- **Reglas compartidas:** editar siempre este archivo (`AGENTS.md`). No duplicar reglas en `CLAUDE.md`.
- **Skills del proyecto:**
  - Skills específicos del proyecto para Antigravity: `.agents/skills/<nombre>/SKILL.md`
  - Skills compartidos con el equipo de Claude Code: `.claude/skills/<nombre>/SKILL.md`
- **Documentación funcional:** mantener actualizado `docs/arquitectura-y-dominio.md` con decisiones de mapeo entre SIU-Guaraní y Moodle para que también sirva como contexto en **Claude Team Projects**.

## 4. Estructura del Repositorio
```text
sincronizador-guarani-moodle/
├── AGENTS.md                    # Reglas y contexto principal para agentes
├── CLAUDE.md                    # Puente hacia AGENTS.md para Claude Code
├── README.md                    # Guía del proyecto y flujo colaborativo
├── .env.example                 # Plantilla de variables de entorno
├── .agents/skills/              # Skills de proyecto (Antigravity)
├── .claude/skills/              # Skills de proyecto (Claude Code)
├── docs/
│   └── arquitectura-y-dominio.md
└── src/                         # Código fuente del sincronizador
```
