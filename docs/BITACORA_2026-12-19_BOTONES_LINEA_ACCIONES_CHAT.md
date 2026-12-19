# Bitácora — Botones en líneas de acciones del chat (regresión)

**Fecha:** 19/12/2026
**PR:** [#682](https://github.com/oscarvogel/mantenimiento/pull/682) (merge `c1113435`, fix `61e1ab33`)
**Alcance:** solo frontend (ChatMessage). Sin migraciones ni cambios de backend.

## Pedido

Oscar: en una respuesta del asistente, los enlaces de acciones («Ver ficha del equipo · Ver planes») se veían como links subrayados comunes en vez de botones, tras el cambio del enlace de guía como botón (#678).

## Causa y cambio

En `ChatMessage.vue` el estilo de botón solo se aplicaba cuando el enlace era el único token de la línea (`line.length === 1`). Una línea de acciones con dos enlaces separados por «·» tiene tres tokens, así que quedaba subrayada. Se agregó `isActionLine(line)`: si la línea está compuesta solo por enlaces y separadores (`·`, `•`, `|`, `,`, `:`, `/`, `-`, espacios), cada enlace se renderiza como botón primario. Los enlaces dentro de una frase conservan el estilo subrayado y las tablas no cambiaron. Cobertura en `frontend/tests/operations/ChatMessage.test.js` (línea de acciones con dos enlaces); suite frontend completa 985 tests en verde; `BUILD_SYNC=OK`.

## Despliegue y verificación

- **Staging** (`fasa_189_ts` / Coolify, vía API con PAT temporal revocado al terminar): `main@c1113435`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261219T223746` healthy. Gates: `/login` 200, `/.env` `/app` `/vendor` 403, assets 200, chunk `chatbot-Bcys_bBU.js` con el regex de la corrección, `migrate:status` sin pendientes, sin errores de log posteriores al deploy.
- **Producción:** solo assets por `deploy-assets-quirurgico.py` desde el worktree `mantenimiento-main` en `c1113435` (producción estaba en `6c9816a9`, verificado por hash del manifest y de los PHP de #680/#681): 9 bundles nuevos subidos, manifest último (`remoto = local`), 24 bundles con HTTP 200, 9 huérfanos respaldados y borrados en `.deploy/assets-20261219-195245-c1113435/`.
- **Gates HTTP producción:** `/login` y `/favicon.ico` 200; `/.env`, `/.env.example`, `/app`, `/vendor`, `/writable` 403; `/migrate.php` 404; `/inicio` sin sesión 302; bundle nuevo `chatbot-Bcys_bBU.js` 200 con SHA-256 idéntico al local (`472b3976…`) y bundle viejo `chatbot-EOEg5K47.js` 404.
- **Pendiente:** la verificación visual autenticada en producción no se hizo con credenciales reales; la lógica de renderizado está cubierta por los tests de `ChatMessage` y el chunk servido es byte a byte el commiteado.

## Rollback

Re-subir el manifest y los huérfanos desde `.deploy/assets-20261219-195245-c1113435/` del worktree `mantenimiento-main` (procedimiento en el encabezado de `deploy-assets-quirurgico.py`). Sin efectos sobre datos.
