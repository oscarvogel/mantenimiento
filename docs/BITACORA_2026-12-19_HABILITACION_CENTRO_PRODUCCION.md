# Bitácora — Habilitación del Centro de Operaciones IA en producción

**Fecha:** 19/12/2026
**Entorno:** Ferozo (FTPS) · **Código desplegado:** `main @ b475ddac` (sin cambios de código en esta habilitación)

## Cambio aplicado

Solo configuración, en el `.env` productivo (vía FTPS: subida como `.env.new`,
rename sobre `.env`, verificación por SHA-256 de la descarga; sin mostrar
valores sensibles):

```dotenv
ai.workspaceEnabled = true
ai.currency = USD
ai.costPerMillion = 0.30
```

El proveedor ya estaba configurado en producción (`ai.enabled=true`,
`ai.provider=minimax`, `ai.model=MiniMax-M3`, API key presente), igual que en
staging. `ai.costPerMillion=0.30` es la **tarifa de prueba** usada en la
validación de staging: el costo mostrado es estimado y debe reemplazarse por
la tarifa real de MiniMax antes de usarlo con fines económicos.

## Verificación

- `.env` remoto post-cambio: hash idéntico al archivo preparado; claves
  `ai.workspaceEnabled=true`, `ai.currency=USD`, `ai.costPerMillion=0.30`
  presentes.
- HTTP: `/login` 200, `/.env` 403, `/migrate.php` y `/backup.php` 404,
  `/inicio` y rutas del chatbot sin sesión 302, bundles del Centro 200.
- La página autenticada del Centro no se probó con credenciales productivas
  (no se usaron credenciales de usuarios reales): la validación funcional
  completa es la de staging con idéntico código y configuración de proveedor.

## Reversión

Quitar `ai.workspaceEnabled` (o ponerlo en `false`) en el `.env` productivo
con el mismo procedimiento (`.env.new` + rename + hash). Sin efectos sobre
datos: conversaciones, borradores y consumo quedan registrados pero la
página y los endpoints del espacio vuelven a responder 403.
