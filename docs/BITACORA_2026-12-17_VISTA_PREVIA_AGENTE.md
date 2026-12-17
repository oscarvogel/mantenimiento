# Bitácora de revisión — Vista previa del Agente (PR #668)

## Contexto

Revisión del PR #668 de Román sobre la rama `feat/interfaz-agente-ia` en su fork
`romanvsc/mantenimiento`, commit `cfa10d2c`.

El PR agrega una vista previa Vue de presentación en `frontend/previews/agent`,
una maqueta portable `Agente-Vogel.html`. No modifica `src`, ni el catálogo del
portal, ni el backend, ni migraciones.

El trabajo de revisión y corrección se realizó en el worktree
`C:\Programacion\mantenimiento-pr668`, rama `fix/pr668-agente-preview`.

## Hallazgos

1. **Costo visible en Actividad:** la vista ocultaba el costo en el resumen,
   pero lo seguía mostrando en el detalle desplegado.
2. **Formato de fechas manual:** `AgentOperation` y `AgentUsage` formateaban
   fechas con `split`/`reverse` en lugar de usar `formatDate` de
   `frontend/src/ui/format.js` (ver `docs/DESIGN_TOKENS.md`).
3. **Valores fuera de tokens:** se usaban `text-[11px]` y radios arbitrarios
   (`rounded-[22px]`, `rounded-[26px]`, `rounded-[20px]`) en lugar de los
   tokens definidos en `docs/DESIGN_TOKENS.md`.
4. **Hover sin cambio en tema oscuro:** el botón «Nueva conversación» usaba
   `text-secondary-900` y `hover:bg-accent-400`; en oscuro `--accent` ya es
   `accent-400`, por lo que no se percibía cambio en el hover.
5. **Cobertura de viewports incompleta:** `check-agent-preview.mjs` solo
   verificaba 320, 768 y 1280; faltaban `1366x768` y `1638x969`, y un script npm
   para ejecutar la verificación.

## Correcciones

Commit `7908148d`:

- `AgentUsage.vue`: el costo se muestra solo cuando `!activity`; se reemplazó
  el formateo manual por `formatDate`.
- `AgentOperation.vue`: se usa `formatDate` con respaldo «Sin completar».
- `AgentWorkspace.vue`, `AgentComposer.vue`, `AgentSettings.vue`,
  `AgentOperation.vue` y `AgentUsage.vue`: se aplicaron los tokens `text-xs`,
  `rounded-card`, `text-accent-foreground` y `hover:bg-accent-hover`.
- `check-agent-preview.mjs`: se agregaron los anchos `1366x768` y `1638x969`, y
  una aserción de que Actividad no muestra USD.
- `package.json`: se agregó el script `qa:agent-preview`.
- `README.md`: actualizado.

## Verificación

- `npm run qa:agent-preview`: OK en 320, 768, 1280, 1366 y 1638.
- `npm test`: 140 archivos / 962 pruebas en verde.
- `git diff --check`: limpio.
- Staging: `fasa_189` (`192.168.0.189:22`) no respondió (timeout) desde esta
  máquina. El PR no cambia el bundle de producción, por lo que no aplica
  `verify:build-sync`.

## Pendientes

- Publicación: el fork de Román no permite push desde esta cuenta y
  `maintainerCanModify=false`; se decidió abrir un PR sustituto a `main` desde
  `fix/pr668-agente-preview`, que conserva el commit `cfa10d2c` de Román.
- Validar en `fasa_189` cuando vuelva el acceso.
