# Bitácora — Consumo y costos del Centro IA solo para administradores

**Fecha:** 19/12/2026
**PR:** [#675](https://github.com/oscarvogel/mantenimiento/pull/675) (merge `f5cef3fd`)
**Alcance:** restricción de visibilidad del consumo/costos del Centro de Operaciones IA. Sin migraciones.

## Cambio

Pedido de Oscar: «los costos y eso solo al administrador del sistema».

- **Backend:** `ChatUsage::overview` exige el permiso `roles.editar` (hoy solo
  el rol **Administrador** de empresa lo tiene por defecto). Sin el permiso
  responde 403 (`DomainException` → `workspaceRead`). El registro de consumo
  se sigue generando para todos los turnos; solo cambia la consulta.
- **Frontend:** el payload de la página del Centro expone `canViewUsage` y la
  solapa «Consumo y proveedor» no se renderiza para usuarios sin el permiso.
- El Superadministrador global sigue fuera del Centro (sin empresa), igual que
  antes de este cambio.

## Verificación

- Tests: `ChatUsageTest` (negación para no-admin + camino feliz admin),
  `ChatbotSecurityHttpTest` (Operador → 403 en `consumo`), `ChatbotPage.test.js`
  (solapa oculta sin flag). CI verde en #675, incluido BUILD_SYNC.
- Staging (`f5cef3fd`): el usuario demo (rol Administrador, con `roles.editar`)
  sigue viendo Consumo (200) y `canViewUsage:true`; widget intacto. La
  negación HTTP para no-admin queda cubierta por tests (el usuario Gerencial
  de staging no tiene contraseña conocida para probar por HTTP).
- Producción: 2 archivos PHP subidos con delete previo + hash verificado
  (previos respaldados en `.deploy/consumo-admin-backup/` del workspace);
  assets por quirúrgico (6 bundles nuevos, manifest verificado, huérfanos
  respaldados en `.deploy/assets-20261219-081806-f5cef3fd/`). Gates HTTP OK y
  log sin errores nuevos.

## Rollback

Re-subir `ChatUsage.php` y `Chatbot.php` previos (respaldo local citado) y el
manifest/bundles previos del quirúrgico, con delete previo al subir archivos
más cortos (bug de truncado del STOR de FTPS ya documentado).
