# Bitácora — Botón del Centro IA ilegible en tema oscuro

**Fecha:** 19/12/2026
**PR:** [#686](https://github.com/oscarvogel/mantenimiento/pull/686) (merge `b00710f1`, fix `ef3131f2`)
**Alcance:** solo frontend (1 clase en `CommandCenterPage.vue` + test). Sin migraciones ni backend.

## Pedido y captura

Oscar mostró `/inicio` en tema claro y oscuro: en oscuro el botón «Abrir el Centro de Operaciones IA» de la tarjeta nueva se veía con texto oscuro sobre fondo oscuro, casi ilegible.

## Causa raíz

El botón usaba `bg-white` esperando blanco literal. Pero `frontend/src/styles.css` tiene un puente de compatibilidad para vistas legacy:

```css
html[data-theme='dark'] .bg-white { background-color: rgb(var(--surface-raised)) !important; }
```

En tema oscuro todo `.bg-white` pasa a superficie oscura; el texto `secondary-900` (azul marino en ambos temas) quedaba oscuro sobre oscuro.

## Cambio

`bg-white` → `bg-[#ffffff]` y `hover:bg-white/90` → `hover:bg-[#ffffff]/90` en el CTA de la tarjeta del Centro IA. La clase arbitraria genera `.bg-\[\#ffffff\]`, que el puente no intercepta. Aserción de regresión en `CommandCenterPage.test.js` (la clase `bg-white` no debe volver a ese botón). `BUILD_SYNC=OK`; CI del PR en verde.

## Despliegue y verificación

- **Staging** (`fasa_189_ts` / Coolify, PAT temporal revocado): `main@b00710f1`, contenedor `bdqictyu4q5xkfuh6aoh7sr8-20261219T232419` healthy. La regla `bg-\[\#ffffff\]` está en el CSS servido (`main-cETI7HhS.css` del build de staging); `/login` 200, `/.env` `/app` 403, sin errores de log posteriores al deploy.
- **Producción:** solo assets por `deploy-assets-quirurgico.py` (5 bundles nuevos, manifest último, huérfanos respaldados en `.deploy/assets-20261219-213621-b00710f1/`). Gates: `/login` 200, `/.env` 403, CSS nuevo 200 / viejo 404, y el `main-Cda7JsnS.css` servido es byte a byte el commiteado (SHA-256 `8a4b2af0…`) con la regla arbitraria presente.
- **Pendiente:** confirmación visual autenticada en oscuro (recargar con Ctrl+F5 y alternar tema).

## Nota

El puente de `styles.css` sigue activo para las vistas legacy que usan `bg-white`/`slate` crudos: cualquier UI nueva sobre superficies oscuras debe evitar `bg-white` literal o usar blanco arbitrario.
