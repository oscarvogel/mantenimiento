# Bitácora — Deploy y aceptación de #598 (lecturas por dimensión controlada)

**Fecha:** 04/12/2026
**Issue:** [#598](https://github.com/oscarvogel/mantenimiento/issues/598) (cerrado por el merge del PR)
**PR:** [#634](https://github.com/oscarvogel/mantenimiento/pull/634) · **Merge:** `4e13c912`
**Staging:** `fasa_189` / Docker / Coolify · **Producción:** Ferozo / FTPS, sin SSH ni CLI

---

## 1. Alcance desplegado

La regla de atención de lecturas quedó en dominio puro (`ReadingAttentionPolicy`) y la
comparten el dashboard y el evento `equipo.sin_lectura`. Un tipo con `controla_km = 0` y
`controla_horas = 0` queda fuera del control de lecturas y no incide en la cobertura de
flota. Un tipo que controla una sola dimensión se evalúa y se describe solo por esa
dimensión.

Producción pasó de `ef0658be` a `4e13c912`:

```text
RUNTIME_CHANGES   : 12
MIGRATIONS        : 0
FRONTEND_CHANGES  : 3
FILES_STAGED      : 35
UPLOAD            : OK (30 archivos, 2.502.839 bytes)
SMOKE_TESTS       : OK
DEPLOY_STATUS     : OK
```

Sin migraciones: el cambio de dimensión es un dato de `tipos_equipo`, no esquema.

## 2. Validación en staging (`fasa_189`)

Deploy incremental al stack `mantenimiento-staging`, contenedor
`bdqictyu4q5xkfuh6aoh7sr8-20261204T190350`, imagen `4e13c912`, estado *healthy*.

Datos de prueba en la empresa demo 7:

| Equipo | Tipo | Configuración |
|---|---|---|
| `QA598-SEMI` | Semirremolque (id 10) | `controla_km = 0`, `controla_horas = 0` |
| `QA598-KM` | Camión (id 1) | `controla_km = 1`, `controla_horas = 0` |
| `QA598-HORAS` | Máquina (id 4) | `controla_km = 0`, `controla_horas = 1` |

El tipo `Semirremolque` de staging se cambió de `1/0` a `0/0` como dato.

### Dashboard

```text
equipmentTotal              = 9
equipmentActive             = 9
equipmentWithReadingControl = 8   (antes habría contado el semi)
equipmentWithoutReading     = 2
equipmentWithStaleReading   = 6

QA598-HORAS  SIN_LECTURA  "Nunca registró horas"
QA598-KM     SIN_LECTURA  "Nunca registró km"
QA598-SEMI   ausente del control de lecturas
```

El portal `/inicio` también mostró solo `QA598-KM` y `QA598-HORAS`; el semi no aparece.

### Notificaciones

Se ejecutó el recolector de eventos operativos sin despachar correo ni Web Push:

```text
events=67 created=85 duplicates=66

equipo.sin_lectura · entidad 148 (QA598-SEMI)  → 0 avisos
equipo.sin_lectura · entidad 149 (QA598-KM)    → 1 aviso  dim:KM   "Nunca registró km"
equipo.sin_lectura · entidad 150 (QA598-HORAS) → 1 aviso  dim:HORAS "Nunca registró horas"
```

## 3. Verificación en producción

- Hash SHA-256 de los cuatro archivos clave: **remoto = local** (política, resultado,
  caso de uso del dashboard y generador de eventos).
- `login`, `favicon.ico` y rutas públicas: **200**; `.env`, `app/`, `vendor/`, `writable/`:
  **403**; `migrate.php`: **404**.
- Conteos reales con la regla nueva: **27** equipos activos sin dimensión controlada
  (semirremolques), **34** controlados y **2** controlados sin lectura. Los 27 semis de
  TSA dejan de contarse como «sin lectura».
- Los scripts efímeros de consulta y corrección se borraron; ambos responden **404**.

**Hallazgo:** el tipo `Semirremolque` de producción ya estaba en `controla_km = 0`,
`controla_horas = 0` (id 10). No fue necesario ejecutar el `UPDATE`; el dato ya coincidía
con la decisión del cliente. El fix de código es el que cambia el comportamiento.

## 4. Observación pendiente (no bloqueante)

En producción quedan avisos históricos de `equipo.sin_lectura` para semirremolques:

```text
PENDIENTE = 54
LEIDA     = 27
Último creado = 2026-10-25 09:18:25
```

El generador ya no crea avisos nuevos para esos equipos. Los pendientes son anteriores al
fix y no se tocaron: borrarlos o marcarlos alteraría el historial de notificaciones sin
autorización. Si el cliente quiere limpiar la bandeja, corresponde una decisión aparte.

## 5. Rollback

Re-desplegar `ef0658be` con `scripts/deploy-ferozo.py --from-sha 4e13c912`. No hay
migraciones que revertir ni datos productivos modificados por este deploy.
