# Agente IA de Vogel

## Abrir la maqueta

Abrí `frontend/dist/Agente-Vogel.html` con doble clic. Es un archivo portátil que funciona sin servidor. Para compartir la maqueta alcanza con enviar ese HTML. No ingreses información real.

- Elegí **Crear un viaje**, seleccioná un chofer y tocá **Revisar**. Podés editar los datos antes de ver el ejemplo de confirmación. **Ver estado** permite saltar a Procesando, resultado o error.
- Los otros accesos muestran lecturas, reparaciones, gastos, margen y una guía. Los pendientes abren listados con búsqueda.
- Abrí **Consumo y costos** para filtrar y desplegar consultas. El total mensual ilustrativo es independiente de los filtros. En **Configuración** podés cambiar la selección de proveedor y modelo. La clave está desactivada.
- En celular, el menú está arriba a la izquierda. El control de tema está a la derecha.

Los borradores de formularios se conservan en memoria por operación hasta cancelar o recargar. Las conversaciones son accesos a ejemplos. La caja de texto permite escribir, sin enviar ni interpretar. El botón de confirmación cambia el estado visual. No valida, registra ni cobra nada.

## Regenerar y comprobar

Con las dependencias habituales instaladas, desde `frontend` ejecutá

```powershell
npm run qa:agent-preview
```

También podés ejecutar los pasos por separado:

```powershell
node scripts/build-agent-preview.mjs
node scripts/check-agent-preview.mjs
```

La comprobación requiere Chromium de Playwright. Inspecciona solo el archivo generado, sin conexión, en cinco anchos. El directorio dist se ignora en Git. La compilación es independiente de los bundles de producción.

## Integración futura

La entrada de demostración es `preview.js`. El catálogo del servidor sigue mostrando IA como próxima funcionalidad. No se reemplazó el chatbot flotante. Para integrar la vista, reutilizar los componentes Vue en el frontend del portal y agregar su carpeta al escaneo Tailwind de producción si se mantienen fuera de src. No publicar el HTML de ejemplo como página operativa.

| Componente | Entrada y eventos |
| --- | --- |
| AgentWorkspace | Recibe data y portalUrl opcional para volver al portal. Coordina el menú y los ejemplos. Reemplazar el selector de estados y las transiciones de demostración por el estado de la conversación real. Evitar una segunda barra lateral al montar la vista. |
| AgentComposer | enabled está apagado por defecto. Emite send con texto, attach, camera y voice. Habilitar solo capacidades implementadas y autorizadas. |
| AgentOperation | Recibe operation, values, state y feedback. Emite change(clave, valor), review, edit, confirm, cancel y retry. El padre conserva los valores editados. Los controles entregan cadenas. |
| AgentUsage | Recibe usage, totals y el indicador activity. Los costos ya vienen formateados en USD. Para datos reales incorporar paginación y filtros del servidor, un identificador estable por consulta y estados de costo pendiente o desconocido. |
| AgentSettings | Recibe providers con name y models. La selección es visual. La conexión real requiere una acción explícita y respuesta del servidor. Nunca devolver una clave guardada al navegador. |

### Respuestas visuales

`examples.js` contiene ejemplos del formato de presentación, sin imponer una API. Cada operación usa id, title y opcionalmente prompt y reply. El contenido determina la variante.

- **Formulario** con fields de key, label, value, type y options opcional. La variante trip usa from y to para el recorrido. Los estados son edit, review, processing, success y error. Mostrar success únicamente después de una confirmación del servidor.
- **Listado** con rows de etiqueta y detalle. Para el gráfico agregar metric, unit y bars con label, value y width porcentual.
- **Guía** con steps de texto.

El coordinador real deberá traducir respuestas a componentes permitidos, sin insertar HTML ni ejecutar código del proveedor. Usar IDs reales separados de los nombres de equipos, personas y clientes. Mantener borradores por conversación y por operación. Revisar los campos obligatorios contra los casos de uso actuales antes de habilitar escrituras.

### Responsabilidades pendientes del servidor

- Habilitar el acceso desde Inicio y conservar el retorno al portal. Verificar IA habilitada por empresa, permiso de uso, permisos de cada operación y alcance de sucursal.
- Revisar las rutas existentes de mantenimiento/chatbot y su auditoría. El campo tokens_used no representa un importe monetario. El historial de conversaciones y la medición de consumo son responsabilidades distintas.
- Registrar cada consulta y su resultado, usuario autorizado, fecha, proveedor, modelo, tokens y costo con moneda. Entregar totales al frontend. No interpretar un costo desconocido como cero.
- Resolver autorización, credenciales, pago al proveedor y persistencia en servidor. Los controles de configuración y auditoría deben mostrarse únicamente a usuarios habilitados.
