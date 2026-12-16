# TAREA: reclamo de lectura por WhatsApp — celular con formato y botón trabado

Bounded context: **10. Notificaciones** (normalización de celular) y **4. Medición de uso**
(pantalla Control de lecturas). Fecha: 15/12/2026. Rama: `fix/whatsapp-reclamo-lecturas`.

Antes de empezar, leé `AGENTS.md` y la skill `clean-ddd-hexagonal`. No hagas commit ni push.

## Objetivo

1. Que un celular cargado con formato humano (`+54 9 3755 56-7158`) se acepte para WhatsApp,
   normalizado a dígitos (`5493755567158`).
2. Que en Control de lecturas el botón del modal de reclamo no quede en "Enviando…" después de
   un error, ni al cerrar el modal y abrir el reclamo de otro equipo.

## Situación actual (verificada)

- `app/Domain/Notifications/WhatsAppPhone.php`: `normalize()` exige solo dígitos
  (`/^[0-9]+$/`). El legajo del chofer guarda `empleados.telefono` como
  `+54 9 3755 56-7158`, por eso `ClaimReadingReminder` lanza
  "El chofer asignado no tiene un celular válido cargado para WhatsApp.". Todos los usos
  (recordatorio, recibo de lectura, cola de WhatsApp, alta de usuarios, gerencia) pasan por
  esa función, directamente o vía `VogelWhatsAppApiGateway::normalizePhone()`.
- `frontend/src/pages/operations/ReadingControlPage.vue`, `sendClaim()`: pone
  `claimPending = true` y en las ramas de error (respuesta no ok y `catch`) nunca lo vuelve a
  `false`; el `finally` solo resetea `claimBusy`. El botón muestra "Enviando…" mientras
  `claimPending` sea verdadero, también para el siguiente equipo. `sendTelemetry()` ya lo hace
  bien (resetea `telemetryPending` en el `finally`): seguir ese patrón.

## Cambios

1. `WhatsAppPhone::normalize()`: antes de validar, quitar `+` inicial, espacios (incluido
   no separable), guiones, puntos, barras y paréntesis. Después aplicar exactamente las reglas
   actuales (longitud 10–15, no empieza con 0, `54` exige `549` + 10 dígitos, `55`, `56`).
   Cualquier otro carácter (letras, etc.) sigue devolviendo `null`. Devuelve siempre solo dígitos.
2. Mensajes que hoy dicen "solo números"/"solo dígitos" pasan a pedir formato internacional
   aceptando separadores, por ejemplo: "El celular debe cargarse en formato internacional con
   el 9 para Argentina (ej.: +54 9 3764 12-3456)."
   - `app/Application/Organization/TenantAdministrationService.php` (~línea 238)
   - `app/Controllers/SuperAdmin.php` (~línea 1324)
   Si algún test existente verifica el texto exacto, actualizalo al nuevo texto.
3. `ReadingControlPage.vue`: `claimPending` vuelve a `false` en todos los caminos (agregarlo al
   `finally`). Al abrir un reclamo (`openClaim`) el estado arranca limpio: `claimPending=false`
   y sin feedback de error del equipo anterior.

## Criterios de aceptación

- `WhatsAppPhone::normalize('+54 9 3755 56-7158') === '5493755567158'`.
- `'(+54) 9 3764.12.3456'` → `'5493764123456'`; `' 5493764123456 '` sigue funcionando.
- `'+54 3764 12-3456'` (sin 9) → `null`; `'+54 9 3755 ABC'` → `null`; `''` → `null`;
  `'+'` o `'- -'` → `null`; `'12345'` → `null`.
- Los tests actuales de `WhatsAppPhoneTest` siguen pasando sin debilitarse.
- Test de `ClaimReadingReminder` (o el test de aplicación que ya cubra el reclamo, buscarlo en
  `tests/`): un chofer con `telefono = '+54 9 3755 56-7158'` envía el reclamo al número
  normalizado (con piloto desactivado) en lugar de lanzar la excepción.
- Test Vitest nuevo `frontend/tests/operations/ReadingControlPage.test.js` (montaje siguiendo
  el patrón de los tests vecinos, `fetch` mockeado):
  - respuesta `{ ok: false, error: '...' }` → se muestra el error y el botón confirmar vuelve a
    estar habilitado y ya no dice "Enviando…";
  - `fetch` que rechaza (error de red) → mismo resultado;
  - tras un error, cerrar y abrir el reclamo de otro equipo → el botón no dice "Enviando…" y no
    se muestra el error anterior;
  - respuesta ok → cierra el modal y muestra el feedback de éxito (comportamiento actual).

## Fuera de alcance

- Convertir números locales sin código de país (`03755 15 567158`, `3755 567158`).
- Migrar o reescribir los teléfonos ya guardados en la base.
- Cambiar el modal de telemetría u otras pantallas.
- Tocar `phpunit.xml` local (está ignorado y no es parte del repo).

## Comandos que deben pasar

```
wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage"
cd frontend && npx vitest run
cd frontend && npm run build
```

Línea base antes del cambio: PHPUnit 3250 pruebas OK (52 omitidas); Vitest 951 OK.
Si `npm run build` regenera `assets/dashboard/`, dejá el resultado del build en el árbol.
