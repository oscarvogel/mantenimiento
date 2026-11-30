# Bitácora — Despliegue del rediseño del shell (#605, #606, #607)

**Fecha:** 30/11/2026. **Release:** `be10ae4bf03658a922d64e60a9e317316e45c444`.

## Staging (`fasa_189`, `mantenimiento-staging`)

- Desplegado desde Coolify fijando el Commit SHA: primero `db7fa11e`, después `be10ae4b`. Contenedor `719551b90a02`, `healthy`.
- `app/` idéntica a `main` (1383 archivos), 22 bundles en 200, sin migraciones nuevas ni pendientes.
- 45 vistas medidas a 375 y 1280 px con el usuario demo, solo lectura. Único defecto, el filtro de Control de lecturas, corregido en #607.

## Producción (Ferozo)

**Control previo.** Comparación por FTPS contra `195d6a5a`: 1426 archivos iguales, 11 nuevos aún ausentes y solo el manifest distinto. Sin drift. Sin migraciones ni cambios en `composer.lock`, `index.php` o `.htaccess`.

**Por qué no se usó `deploy-ferozo.py`.** Aborta ante las 60 bajas de archivos runtime del rediseño, y sube en orden alfabético: el manifest llega antes que los bundles. Las bajas no se aplicaron: los archivos viejos quedan sin uso.

**Ejecución (10:30 ART).** 49 archivos desde los blobs de git; 45 subidos y 4 ya idénticos. Cada archivo se subió a un nombre temporal, se releyó y se renombró.

1. Bundles, fuentes y logo.
2. Clases PHP nuevas.
3. PHP modificado, manifest, `app.php` y vistas públicas: 35 segundos.

**Verificación.** 49 archivos byte a byte, `MISMATCHES=0`; sin temporales remotos; 22 assets idénticos por HTTP; `login` y `favicon.ico` 200; `.env`, `app/`, `vendor/` y `writable/` 403; `migrate.php` 404; rutas internas 302. El log de producción no tiene entradas del 30/11.

**Rollback.** `dist/backup-pre-be10ae4b` (local, sin versionar) guarda los 21 archivos previos y el inventario con SHA-256. Los bundles anteriores siguen en el servidor.

## Pendiente

- Aceptación con usuarios reales y con los roles chofer, técnico y gerencial. La lectura por QR se probó solo en local, sin IA.
- `deploy-ferozo.py`: publicar el manifest al final y decidir cómo tratar las bajas.
- `composer.json` responde 200 en producción y staging.
