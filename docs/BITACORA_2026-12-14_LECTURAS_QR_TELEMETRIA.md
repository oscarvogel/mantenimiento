# Bitácora 2026-12-14 — Bloqueo de saltos imposibles en QR y aceptación manual de telemetría

**Rama:** `fix/lecturas-qr-telemetria` (worktree `mantenimiento-lecturas`, base `origin/main` `abd57d03`).  
**Alcance:** producción no se modificó; no hay migraciones. Deploy y commit pendientes de aprobación.

## Contexto

La auditoría de producción del 14/12 detectó que la lectura QR `1007` de `AD738EA`
(30/11/2026) pasó de 881.135 km a 8.811.354 km porque el QR público solo pedía
confirmar el aviso de salto grande y escribía `equipos.km_actual` directamente,
sin aplicar la regla de dominio `SaltoKilometrico`. El error se propagó al plan
preventivo.

Además, la flota tiene 15 equipos con telemetría útil y 20 con lecturas vencidas;
se pidió un circuito manual para revisar los km más viejos contra telemetría y
aceptar el dato cuando corresponda.

## Cambios

### Parte A — QR público

- `PublicEquipmentReadings::store()` evalúa `SaltoKilometrico($kmActual, $kmIngresado)`
  antes de la confirmación `confirm_large_jump`. Si es implausible, rechaza con
  `implausible_jump` (ES/PT), no inserta lectura ni actualiza `km_actual`.
- El aviso + confirmación se mantiene para saltos plausibles mayores a 5.000 km.
- `analyze()` también descarta una detección de IA con salto implausible
  (`ai_implausible`) además de la regla de valor menor existente.

### Parte B — Aceptación manual de telemetría

- Nuevo origen de dominio `EquipmentReading::TELEMETRY = 'TELEMETRIA'` (sin
  migración de esquema).
- Regla pura `TelemetryReadingPolicy` / `TelemetryReadingAssessment`:
  acepta telemetría mayor y plausible; bloquea ausente, sin km, menor, igual,
  anterior a la última lectura o salto implausible; permite lectura inicial si
  el equipo no tiene km.
- Puerto `TelemetryReadingLookup` + adaptador `CodeIgniterTelemetryReadingLookup`
  sobre `telematia_ultima_lectura`, con vínculo e integración activos, preferencia
  por `PRINCIPAL` y observación más reciente, aislado por empresa.
- Caso de uso `AcceptTelemetryReading`: resuelve el equipo y la telemetría en el
  servidor, valida permiso `lecturas.cargar` y sucursal, crea la lectura
  `TELEMETRIA` con fecha `observada_en` y referencia
  `TELEMETRIA:<proveedor>#<unidad>@<observada_en>`, y reutiliza
  `RegisterReadingAndReevaluate` para actualizar odómetro y planes en una
  transacción.
- `ListReadingControl` / payload / pantalla de Control de lecturas muestran km,
  fecha y proveedor de telemetría, estado de aceptación y el botón explícito
  `Aceptar km telemetría`, con modal de antes/después.
- Ruta `POST mantenimiento/lecturas/control/telemetria` con CSRF y permiso
  `lecturas.cargar`; el cliente solo envía `equipmentId`.

## Pruebas ejecutadas

- PHPUnit: **3148 pruebas, 12090 aserciones, 52 skipped, OK**.
- Vitest: **937 pruebas en 136 archivos, OK**.
- `npm run build`, `npm run qa:encoding:source`, `qa:encoding:build` y
  `npm run verify:build-sync`: **OK**.
- Pruebas nuevas: política de telemetría, caso de uso, adaptador SQLite,
  listado con telemetría, payload, contrato de QR y UI de la pantalla.

## Pendientes

- Revisión de código y aprobación del usuario.
- Verificación en staging `fasa_189` y luego deploy a producción Ferozo.
- Corregir los datos productivos de `AD738EA` (lectura/odómetro/plan) y las
  unidades con lecturas vencidas; eso no forma parte de este cambio.
