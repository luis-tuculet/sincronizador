# Sincronizador Guaraní-Moodle

Herramienta en **PHP 8.2+** para sincronizar **Usuarios, Comisiones, Materias y Ciclos Lectivos** desde **SIU-Guaraní 3.22 (API REST)** hacia **Moodle 5.x (Web Services REST)**.

## Capacidades principales
- **Adaptadores desacoplados (`mock` / `rest`):** permite probar todo localmente con datos realistas y luego pasar a los servidores reales solo cambiando `APP_ADAPTER_MODE=rest` en `.env`.
- **Múltiples comisiones → grupos en 1 aula:** configurable en `config/agrupaciones.json` (`comisiones_como_grupos`).
- **Materias de distintas carreras → 1 única aula:** configurable en `config/agrupaciones.json` (`materias_inter_carrera`).
- **Identificador de usuario:** DNI normalizado como `username` en Moodle.
- **Política de bajas:** suspende la matrícula (`suspend = 1` en `enrol_manual_enrol_users`), preservando calificaciones e historial.
- **Acciones masivas e individuales con vista previa (`dry-run`):** disponibles tanto por **CLI** (`bin/sync.php`) como en el **panel web interno** (`public/index.php`).

## Ejecución local con XAMPP (PHP 8.2+)

### 1. Configuración
Copiá `.env.example` a `.env` (por defecto arranca en `APP_ADAPTER_MODE=mock` y `SYNC_DRY_RUN=true`).

### 2. Uso por CLI
```powershell
# Listar ciclos lectivos y aulas resueltas (incluye agrupaciones)
C:\xampp\php\php.exe bin/sync.php --list

# Vista previa MASIVA (sin escribir cambios)
C:\xampp\php\php.exe bin/sync.php --ciclo=2026-1C --dry-run

# Aplicar sincronización MASIVA
C:\xampp\php\php.exe bin/sync.php --ciclo=2026-1C --apply

# Acciones INDIVIDUALES (por aula, por comisión o por DNI)
C:\xampp\php\php.exe bin/sync.php --ciclo=2026-1C --aula=aula:AM1-COMUN:2026-1C --dry-run
C:\xampp\php\php.exe bin/sync.php --ciclo=2026-1C --comision=C-ALG-01 --dry-run
C:\xampp\php\php.exe bin/sync.php --dni=40100200 --dry-run
```

### 3. Panel Web Interno
Podés levantarlo rápido con el servidor embebido de PHP de XAMPP:
```powershell
C:\xampp\php\php.exe -S 127.0.0.1:8088 -t public
```
Y abrir `http://127.0.0.1:8088` en tu navegador (o apuntar un VirtualHost de Apache en XAMPP hacia la carpeta `public/`).

## Colaboración (Antigravity + Claude Team + GitHub)
- **Reglas compartidas:** editar únicamente `AGENTS.md` (`CLAUDE.md` lo importa automáticamente).
- **Documentación de dominio:** `docs/arquitectura-y-dominio.md`.
- **Ramas y PRs:** trabajar en ramas (`feat/...`, `fix/...`) sobre `main`.
