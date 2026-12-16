# TAREA — Facturación H3a: pantallas de emisión, listado y ficha

## Objetivo

Incorporar al portal `/inicio` el módulo **Facturación → Comprobantes** para que un
operador de una empresa pueda emitir una factura contra el portal de ARCA desde la
interfaz, ver el listado filtrado y abrir la ficha del comprobante con su CAE e
historial. H3b (PDF con QR y pantalla de conexión) queda fuera de esta entrega.

## Contexto y límites

- Bounded context: **14. Facturación electrónica**.
- Skill obligatoria: `clean-ddd-hexagonal` (dirección `Presentation → Application → Domain`).
- Los casos de uso existentes son `EmitirComprobante` y `ConsultarEstadoComprobante`
  (`app/Application/Facturacion`). No reimplementar la emisión en el controlador.
- La lectura de listado/ficha va por un **read model** de aplicación con adaptador CI4;
  el controlador no consulta tablas de facturación directamente.
- Todo acceso a datos filtra por `empresa_id` de la sesión. Un superadministrador global
  sin empresa no opera facturación.
- Permisos ya creados por H1: `facturacion.ver`, `facturacion.emitir`,
  `facturacion.imprimir`, `facturacion.configurar`. No asignarlos a roles por defecto.
- No tocar migraciones ni seeders salvo que falte un índice estrictamente necesario
  (no debería).

## Alcance H3a

### 1. Listado

- Ruta `GET /mantenimiento/facturacion` con filtros: texto (cliente o número),
  tipo de comprobante, estado, desde/hasta, página y tamaño.
- Columnas: fecha, tipo, punto de venta, número (o “Borrador”), cliente, total,
  estado y CAE cuando exista.
- Paginación y estado vacío con lenguaje humano.
- Enlace “Emitir comprobante” visible solo con `facturacion.emitir`.

### 2. Emisión

- Ruta `GET /mantenimiento/facturacion/emitir` y `POST /mantenimiento/facturacion`.
- Formulario:
  - selector de cliente con **autocomplete** (no un desplegable largo) que muestre
    nombre y documento; el cliente debe tener tipo de documento y condición de IVA.
  - tipo de comprobante (Factura A/B/C y notas que ya soporte el caso de uso),
    punto de venta, concepto, fecha, moneda y cotización.
  - renglones dinámicos: descripción, cantidad, precio unitario y alícuota de IVA
    tomada de `facturacion_referencias_contables` de la empresa.
  - **cálculo de netos en vivo** (cantidad × precio, IVA por alícuota, total) con
    la misma regla de redondeo del dominio; el backend sigue siendo la autoridad.
  - referencia externa de idempotencia generada al abrir el formulario y reutilizada
    en el reintento.
- Al enviar, llamar a `service('emitirComprobante')` con el `ActorContext` de sesión.
- Un `AUTORIZADO` redirige a la ficha con mensaje de CAE; un `RECHAZADO`/`PENDIENTE`/
  `ERROR` también redirige a la ficha, mostrando el resultado como mensaje humano
  (nunca una excepción cruda).

### 3. Ficha

- Ruta `GET /mantenimiento/facturacion/(:num)`.
- Muestra: empresa, cliente y documento, tipo/punto de venta/número, fecha, concepto,
  moneda y cotización, neto/IVA/total, estado, CAE y vencimiento, historial de estados
  con fecha y detalle, y referencia externa.
- Botón “Reimprimir” con `facturacion.imprimir`: en H3a puede quedar deshabilitado
  con un aviso “PDF disponible en H3b”, sin romper la ficha.
- Enlace de vuelta al listado y al portal.

### 4. Autocomplete de clientes

- Endpoint `GET /mantenimiento/facturacion/clientes?q=...` con `facturacion.emitir`,
  mínimo 2 caracteres, máximo 20 resultados, filtrado por empresa.
- Devuelve `id`, `nombre`, `documento`, `tipo_documento`, `condicion_iva_id` y un
  indicador `puede_facturar`. No expone datos de otras empresas.

## Criterios de aceptación

1. Un usuario con `facturacion.ver` ve el listado y la ficha; sin el permiso recibe 403.
2. Un usuario con `facturacion.emitir` emite una Factura C de homologación desde la
   pantalla y llega a la ficha con el CAE; el comprobante queda `AUTORIZADO`.
3. Un rechazo de ARCA se muestra en la ficha como resultado, no como error 500, y
   queda en el historial.
4. Un cliente sin tipo de documento o sin condición de IVA se bloquea con un mensaje
   humano antes de llamar al portal.
5. El listado filtra por estado, tipo y período, y no muestra comprobantes de otra
   empresa.
6. El POST tiene CSRF y no acepta importes negativos ni renglones vacíos.
7. El cálculo en vivo coincide con el total persistido en los casos probados.
8. Tests: unitarios de dominio/read model, HTTP de rutas/permisos/CSRF/empresa,
   frontend (Vitest) de la página de emisión, `php -l`, suite PHPUnit completa,
   `npm test` y build cuando corresponda.
9. Responsive: escritorio y móvil; la tabla del listado se puede usar en pantalla
   chica y el formulario no pierde campos.

## Casos límite

- Dos envíos con la misma referencia externa: un solo comprobante.
- Portal caído: estado `PENDIENTE` y mensaje que invita a consultar; no reemitir con
  otra referencia.
- Comprobante ya autorizado: la ficha no ofrece reemitir.
- Importes con hasta 4 decimales en cantidad/precio; el total se redondea una vez.
- Alícuota 0 % en Factura C: no se envía el objeto IVA (fix #648).
- Empresa sin conexión de facturación: mensaje claro para configurarla (H4).
- Listado vacío y búsqueda sin resultados.

## Fuera de alcance

- PDF con QR fiscal (H3b).
- Pantalla de conexión de producción (H4).
- Notas de crédito/débito con asociados, retenciones, bonificaciones y DGR.
- Asignación de permisos a roles.
- Deploy o cambios de base de datos.

## Comandos que deben pasar

```bash
php -l app/Controllers/FacturacionComprobantes.php
php vendor/bin/phpunit -c phpunit.dist.xml --no-coverage
npm test
npm run build   # si se toca frontend
```

En Windows/WSL, PHP se ejecuta con `wsl.exe bash -lc "cd /mnt/c/Programacion/mantenimiento && ..."`.
