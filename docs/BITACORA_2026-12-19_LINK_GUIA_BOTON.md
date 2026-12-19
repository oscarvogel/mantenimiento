# Bitácora — Enlace de guía como botón en el chat

**Fecha:** 19/12/2026
**PR:** [#678](https://github.com/oscarvogel/mantenimiento/pull/678) (merge `fb56eb1e`)
**Alcance:** solo frontend (ChatMessage). Sin migraciones ni cambios de backend.

## Pedido

Oscar: el link de las guías (ej. «Ir a empleados y choferes») se veía como texto subrayado común y no resaltaba. Pidió darle estilo de botón.

## Cambio

En `ChatMessage.vue`, si el enlace Markdown ocupa solo su línea (el caso del link de guía que agrega el asistente al final de la respuesta), se renderiza como botón primario sólido (pastilla azul). Los enlaces en medio del texto conservan el estilo subrayado actual. Cobertura en ambas suites de ChatMessage (botón en línea propia, subrayado en línea mixta).

## Despliegue y verificación

- Staging (`fb56eb1e`): verificación visual con usuario demo — la pregunta por el alta de chofer responde con la guía y el enlace «Ir a empleados y choferes» como botón azul sólido. Captura local en `dist/centro-ia-validacion/04-link-boton-guia.png`.
- Producción: solo assets por `deploy-assets-quirurgico.py` (10 bundles nuevos, manifest verificado, huérfanos respaldados en `.deploy/assets-20261219-104015-fb56eb1e/`). Gates HTTP OK; bundle viejo 404 y nuevo 200.
