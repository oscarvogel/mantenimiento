# Bitácora — Deploy a producción del agente fases 2 y 3 (#671/#672 integradas)

**Fecha:** 18–19/12/2026
**PRs:** [#673](https://github.com/oscarvogel/mantenimiento/pull/673) (fase 2, merge `e0d47ff3`) · [#674](https://github.com/oscarvogel/mantenimiento/pull/674) (fase 3, merge `b475ddac`)
**Producción:** Ferozo / FTPS, sin SSH ni CLI · **Destino:** `main @ b475ddac` (antes: `0520d571`)
**Staging:** `fasa_189` / Docker / Coolify, stack `mantenimiento-staging`

Las PRs originales del fork (`romanvsc`, #671 y #672) no se podían actualizar
desde este repo (`maintainerCanModify=false`): se rebasearon localmente sobre
`main` (fase 2: `c13b1d6c` → `2ca57eaa`, limpio; fase 3: `cb8096d1` → `fd03718a`,
conflictos solo en `assets/dashboard`, regenerados con BUILD_SYNC=OK), se
mergearon vía PRs de integración con CI verde y las originales se cerraron como
reemplazadas. El registro de escrituras sigue vacío: ninguna fase habilita
escrituras del agente.

---

## Fase 2 — catálogo de lecturas, resolvedores y borradores

Staging: deploy `e0d47ff3` healthy; respaldo
`pre-agente-p0-20261218-181646.sql.gz`; migración
`2026-12-18-120200_CreateChatbotDrafts` aplicada (up/rollback/up OK, tabla
`chatbot_borradores` con 3 FKs); smoke HTTP OK (`toolCalls` → 422,
`screen` inválido → 422, confirmar bogus → 404, limiter contando).

Producción:

- Backup previo: `dist/ferozo-backup-fase2-20261218.sql` (155 tablas,
  104.462.847 bytes, SHA-256 `8c2e753a…`; datos de `telematia_buckets`
  salteados por el 500 de su SELECT en Ferozo, quedó su estructura).
- Pasada 1: migración aplicada por el portón (21:32Z), portón borrado (404).
- Pasada 2: 21 archivos PHP subidos con delete previo + hash verificado
  (orden: clases nuevas → modificados → handler). Sin cambios de assets.
- Incidente: en `ProcessMessageHandler.php` un timeout de FTPS hizo fallar el
  DELETE y el STOR sobre el archivo existente dejó el híbrido conocido
  (no trunca al achicar); se reparó con delete+upload verificado.

## Fase 3 — Centro de Operaciones IA y consumo por consulta

Staging: deploy `b475ddac` healthy; respaldo
`pre-agente-p0-20261218-184331.sql.gz`; migración
`2026-12-18-120300_CreateChatbotUsage` aplicada (up/rollback/up OK, tabla
`chatbot_consumo`); smoke de gates OK: página del Centro, `espacio`,
`consumo`, `borradores` y `resolver` → **403** con `ai.workspaceEnabled` en
`false` (default), widget intacto (conversación 200, `toolCalls` → 422).

Producción:

- Backup previo: `dist/ferozo-backup-fase3-20261218.sql` (156 tablas,
  104.486.769 bytes, SHA-256 `da48fa7c…`; misma salvedad de
  `telematia_buckets`).
- Pasada 1: migración de consumo aplicada por el portón (21:57Z), borrado (404).
- Pasada 2: 21 archivos PHP con delete previo + hash verificado; assets con
  `deploy-assets-quirurgico.py` (13 bundles nuevos, manifest último, 24/24
  bundles HTTP 200, 11 huérfanos respaldados en
  `.deploy/assets-20261219-071543-b475ddac/`).

## Verificación posterior (ambas fases)

| Chequeo | Resultado |
|---|---|
| `/login` · `/favicon.ico` | **200** |
| `/.env` · `/.env.example` · `/app` · `/vendor` · `/writable` | **403** |
| `/migrate.php` · `/backup.php` | **404** |
| `/inicio` y rutas del chatbot sin sesión | **302** al login |
| Log de producción | sin errores nuevos (solo Wialon, recurrente) |

`.deploy/production.json` actualizado por fase (`e0d47ff3`, luego `b475ddac`).

## Rollback

- **Fase 3:** código/assets desde el respaldo del quirúrgico; los 21 PHP
  previos se pueden re-subir desde `0244d6da`/`0520d571` con delete previo
  (bug de truncado del STOR). Esquema: el `down()` de consumo se niega si hay
  filas; el código anterior no lee las tablas nuevas.
- **Fase 2:** idem; datos pre-deploy en los backups SQL de arriba (salvo
  `telematia_buckets`, no tocada por ninguno de los dos deploys).

## Pendientes

- Centro apagado por defecto (`ai.workspaceEnabled=false`): habilitarlo
  requiere setear la variable en Coolify (staging) y en el `.env` productivo,
  más validar con proveedor real (tokens/tarifa/costo) y navegación
  escritorio/móvil con evidencia visual.
- Paridad directa de las diez lecturas restantes de fase 2 (pendiente de #671).
- Concurrencia MariaDB de dos conexiones (no ejercida; sin capacidades
  confirmables registradas es inalcanzable hoy).
- Verificación visual con sesión real en producción.
