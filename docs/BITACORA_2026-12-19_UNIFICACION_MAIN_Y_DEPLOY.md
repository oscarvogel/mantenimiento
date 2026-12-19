# Bitácora — Unificación en `main` y deploy único (portal #684 + guía #683)

**Fecha:** 19/12/2026
**Pedido:** Oscar — tener todo unificado en `main` para desplegar una sola cosa, en vez de varias ramas/PRs abiertos en paralelo.
**Destino:** `main@dd70cd0f` (merge #684 `d98d2d63` + merge #683 `dd70cd0f`, ambos con CI verde y sin conflictos).

## Qué se unificó

- **PR #684** `feat(portal-tarjeta-centro-ia)` (`9863dc6e`): tarjeta destacada del Centro de Operaciones IA en `/inicio`. Solo frontend (9 archivos: `CommandCenterPage.vue` + test + bundles).
- **PR #683** `feat(guia-liquidacion-chofer-pagada)` (`cc2ecc29`): guía del chatbot para marcar pagada la liquidación del chofer. Solo PHP de guías + tests + `AGENTS.md` (5 archivos). Sin migraciones ni assets.

## Despliegue único

- **Staging** (`fasa_189_ts` / Coolify, PAT temporal revocado): `main@dd70cd0f`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261219T225605` healthy. Gates: `/login` 200, `/.env` `/app` `/vendor` 403, tarjeta del portal presente en el bundle servido, `migrate:status` sin pendientes, sin errores de log posteriores al deploy.
- **Producción** (Ferozo FTPS, `deploy-assets-quirurgico.py --archivos` desde el worktree `mantenimiento-main`): diff contra lo que había en prod (`6c9816a9` en assets/PHP, verificado por hash) = 5 bundles nuevos del portal + `TripsUsageGuides.php` + `AGENTS.md`. Respaldo en `.deploy/assets-20261219-200945-dd70cd0f/`. Verificación: 24 bundles HTTP 200, manifest remoto = local, huérfanos borrados, `/login` 200, `/.env` `/app` 403, `/inicio` sin sesión 302, `main-DaGss2WT.js` con SHA-256 idéntico al commiteado y bundle viejo 404.
- **Pendiente:** confirmación visual autenticada en producción (sin credenciales reales): tarjeta del Centro en `/inicio` con Ctrl+F5.

## Limpieza de ramas y worktrees

Auditoría previa: ningún worktree tenía cambios trackeados sin commitear (solo `.md` de tareas sin trackear). Se archivaron esos `.md` en el workspace temporal de la sesión (`worktree-archive-20261219/`) antes de remover.

- **Worktrees removidos (11):** `mantenimiento-altarapida`, `-chatbot-guia`, `-deployfix`, `-deploytool`, `-facturacion`, `-facturas-fix`, `-gomeria`, `-lecturas`, `-planlecturas`, `-pr668`, `-venc-fotos` (todos con rama ya mergeada).
- **Ramas locales borradas (37):** todas las mergeadas a `origin/main`. Quedan 10 locales: `main`, la checkout del árbol principal (`feat/portal-tarjeta-centro-ia`, ya mergeada, se conserva porque es el árbol de trabajo principal) y 8 no mergeadas (ver abajo).
- **Ramas remotas borradas (127):** todas las que ya eran ancestros de `origin/main` y sin PR abierto (lista guardada en el archivo de la sesión). Quedan ~86 remotas no mergeadas (históricas o abandonadas): no se borraron porque podrían contener trabajo único vía merges squash viejos; borrarlas requiere revisión por rama.
- **PRs abiertos:** ninguno de esta tanda. Sigue abierto el trabajo concurrente `feat/facturacion-viaje-moneda` (PR #685) con su worktree, sin tocar.

## Ramas locales no mergeadas conservadas (decisión pendiente de Oscar)

| Rama | Commits únicos |
|---|---|
| `feat/facturacion-viaje-moneda` | `af44cb6a` facturar viaje DOL/EUR (PR #685 abierto, sesión concurrente) |
| `feat/536-recibos-cobranzas` | `d5dee521` recibos/imputaciones/anulación (#536) |
| `feat/viajes-liquidacion-pagada` | `8febb20e` pago de liquidación + `d5dee521` |
| `fix/lecturas-ia-tacografo` | `4fbdd809` IA tacógrafo / odómetro no visible |
| `fix/whatsapp-reclamo-lecturas` | `72ee82d8` guía del operador + merge `9962b68b` |
| `staging/facturacion-lecturas` | `9962b68b` merge lecturas/facturación para staging |
| `fix/centro-ia-conversaciones` | `5cc33f7c` commit original del PR #679 (reemplazado por `c8ab76c9` vía #681) |
| `respaldo-main-local-20261219` | `402a27a0` resync assets + `5cc33f7c` (respaldo local del 19/12) |

Varias pueden ser contenido ya incorporado por otra vía (p. ej. #536, #679); se conservan hasta que Oscar decida por rama.
