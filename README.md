# Sincronizador Guaraní-Moodle

Herramienta de sincronización de **Usuarios, Comisiones, Materias y Ciclos Lectivos** desde **SIU-Guaraní** hacia **Moodle**.

## Capacidades principales
- Sincronización de **Ciclos Lectivos**, **Materias**, **Comisiones** y **Usuarios** (docentes y estudiantes).
- Migración de **múltiples comisiones como grupos** dentro de una misma aula de Moodle.
- **Agrupación de materias de distintas carreras** en una única aula compartida de Moodle.
- Ejecución en modo **masivo** o **individual**, con enfoque idempotente y soporte planificado de *dry-run*.

## Configuración inicial
1. Copiar `.env.example` a `.env` y completar las credenciales locales (nunca subir `.env` al repositorio).
2. Revisar `docs/arquitectura-y-dominio.md` para ver el modelo de mapeo y decisiones de diseño.

## Colaboración (Antigravity + Claude Team + GitHub)

### 1. Conectar este repositorio a GitHub
Una vez creado el repositorio privado en GitHub:
```bash
git remote add origin <URL_DEL_REPOSITORIO_GITHUB>
git push -u origin main
```

### 2. Trabajar desde Antigravity
- Abrí esta carpeta como **workspace activo** en Antigravity.
- Antigravity cargará automáticamente tus skills globales (`~/.gemini/config/skills/`) junto con `AGENTS.md` y cualquier skill en `.agents/skills/`.

### 3. Colaborar con colegas en Claude Team
- **Claude Team (web — Projects):** crear un *Project* compartido en la organización **UNM STIC**, vincular este repositorio mediante la integración de GitHub y sincronizar `AGENTS.md`, `docs/` y `src/`.
- **Claude Code (CLI / IDE):** clonar el repositorio; `CLAUDE.md` importa automáticamente `AGENTS.md` y lee los skills compartidos en `.claude/skills/`.
