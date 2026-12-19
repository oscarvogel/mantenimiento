# Vencimientos de equipos y empleados

Este módulo registra vencimientos administrativos y operativos sin mezclarlos con los vencimientos de mantenimiento preventivo.

## Alcance

- Equipos/móviles: VTV/ITV, póliza, SENASA, CRVL y otros tipos configurables.
- Empleados/choferes: licencia de conducir y otros tipos configurables.
- Cada tipo pertenece a una empresa, define a qué sujeto aplica, cuántos días antes debe avisarse y si requiere número de documento.
- Cada vencimiento pertenece siempre a una empresa y a un único sujeto: equipo o empleado.
- Los registros retirados quedan conservados fuera del circuito activo.

## Carga manual

Desde la ficha del equipo se pueden registrar, editar y retirar vencimientos del móvil.

Desde **Mantenimiento > Empleados y choferes** se pueden registrar, editar y retirar vencimientos de empleados. En la misma pantalla se administra el catálogo de tipos, incluido el plazo de aviso, si exige documento y su estado activo/inactivo.

### Renovación rápida desde el listado

Desde **Mantenimiento > Vencimientos**, la acción **Renovar** permite registrar la nueva vigencia sin abrir la ficha completa del equipo o empleado. El modal conserva el sujeto, tipo, sucursal y vencimiento actual como contexto, y solicita únicamente los datos de la nueva vigencia.

Una renovación no corrige ni sobrescribe el registro vigente: crea una nueva versión activa y retira la versión anterior del circuito activo. La versión anterior queda conservada como historial. Si provenía de una importación, mantiene su `origen` e `importacion_id`; la nueva versión creada por el operador queda con origen `MANUAL`.

La acción **Ver ficha** permanece disponible para administración completa. **Editar vencimiento** debe reservarse para corregir datos del mismo registro; **Renovar** se usa cuando existe una nueva vigencia real.

## Regularización por foto desde WhatsApp

Flujo completo, de punta a punta, para los vencimientos de **equipos** avisados al chofer asignado:

1. **Mensaje.** El WhatsApp diario de vencimientos (digest por chofer, en sus hitos de aviso o ya vencidos) incluye, solo cuando hay ítems, un enlace público efímero válido por **72 horas** (`mantenimiento/publico/vencimientos/<token>`). Hay un solo enlace vigente por entrega: si el digest se reprograma para la misma clave, se reutiliza el mismo token. En modo piloto el mensaje llega al teléfono piloto, pero el enlace es siempre el del chofer real.
2. **Página pública del chofer.** Sin iniciar sesión (el token es la credencial; solo se guarda su hash SHA-256), muestra los vencimientos del digest de ese chofer —equipo, tipo y vencimiento actual— usando el mismo lector compartido que arma el digest. Un token inexistente responde 404 y uno vencido, revocado o ya usado, 410, sin mostrar datos. Si el chofer dejó de estar asignado al equipo, el vencimiento desaparece de la página y no se acepta la subida.
3. **Foto e IA.** El chofer sube la foto del comprobante (JPG/PNG o PDF, hasta 8 MB, validado por contenido real). La IA (MiniMax, detrás del puerto `ExpirationDocumentAnalyzer`) propone patente, tipo de documento, emisión, vencimiento principal, plazo condicional si el documento trae dos fechas, número, ente emisor y confianza por campo. La página precarga la propuesta, preselecciona el vencimiento cuando la patente coincide y muestra **advertencias** visibles: patente distinta, tipo que no coincide (con alias RTO/VTV/ITV, póliza/seguro, CRVL, SENASA), confianza baja, fechas incoherentes y el caso condicional (ambas fechas, para que el chofer elija). Si la IA no está configurada o falla, la página sigue funcionando con carga manual: la foto sigue siendo obligatoria como adjunto.
4. **Propuesta PENDIENTE.** Al enviar, el servidor revalida todo (enlace vigente, asignación actual, vencimiento del conjunto del token y activo, fechas, propuesta distinta y posterior a la vigente) y crea una **regularización PENDIENTE** con la foto en almacenamiento privado, la emisión y el número propuestos y la extracción de la IA acotada (con sus advertencias). El enlace queda usado: un segundo envío no duplica nada. Mientras la propuesta está PENDIENTE, el digest diario ya no incluye ese vencimiento.
5. **Aviso al responsable.** Apenas la propuesta queda creada (fuera de su transacción: si el aviso falla, la propuesta no se pierde), el sistema encola un WhatsApp por cada usuario activo de la empresa con rol «Responsable de mantenimiento» y teléfono válido, con el chofer, el equipo/tipo, el vigente → propuesto, la advertencia si la IA marcó alguna y el enlace al panel de vencimientos. Es idempotente (una fila por responsable y propuesta en `notificacion_whatsapp_entregas`, tipo `usuario.vencimiento_propuesta_pendiente`, orientado a usuario y no a chofer), respeta el modo piloto (el mensaje va al teléfono piloto nombrando al responsable previsto) y no se encola si la empresa no tiene WhatsApp habilitado o el canal no está disponible. El enlace solo navega: aprobar sigue exigiendo sesión, permiso `equipos.editar`, CSRF y alcance de sucursal.
6. **Revisión del responsable.** En **Mantenimiento > Vencimientos**, la sección «Regularizaciones pendientes» muestra equipo, tipo, vigente → propuesto, chofer, fecha de propuesta y advertencias, con descarga de la foto solo para usuarios autenticados con `equipos.editar`. **Aprobar** aplica la renovación en una sola transacción (nueva versión activa con la emisión/número propuestos, la anterior al historial, marca APROBADO y auditoría; si ya hubo una renovación manual posterior, aborta sin tocar la vigente). **Rechazar** exige motivo, marca RECHAZADO con auditoría y el aviso diario vuelve al día siguiente.

Límites conocidos:

- Un PDF se analiza solo por su **primera página** (JPG/PNG van directos).
- La IA puede fallar o leer mal: por eso todo es propuesta revisable por el chofer y decidida por el responsable; las advertencias no bloquean el envío.
- Los vencimientos de **empleados** (licencias) no participan de este flujo: la página pública y la revisión son solo de equipos.

**Excepción agéntica:** aprobar/rechazar regularizaciones **no** se expone al agente/chatbot hasta cerrar la Fase 1 (P0) de seguridad transaccional del roadmap. La lógica ya vive en un único caso de uso (`ReviewExpirationRegularization`) reutilizable por un futuro adaptador; la deuda quedó registrada como VEN-10 en `docs/architecture/AGENTIC_SYSTEM_AUDIT.md`. La extracción por IA documental en sí no es una capacidad del agente: es un adaptador del puerto `ExpirationDocumentAnalyzer` usado por la página del chofer.

## Importación TSA

La pantalla de importaciones acepta:

- **UNIDADES_TRANSPORTE**: XLSX de unidades TSA.
- **VENCIMIENTOS**: XLSX con hojas de unidades y choferes.

En unidades, el código/patente se resuelve contra equipos activos de la misma empresa.

En choferes, el nombre se normaliza y se busca contra empleados activos de la misma empresa. Se aceptan tanto `Nombre Apellido` como `Apellido Nombre`. Si el nombre no identifica exactamente a un empleado, la fila queda con error y no se importa silenciosamente.

La importación siempre pasa por vista previa y confirmación. Los duplicados se omiten por empresa, sujeto, tipo y fecha de vencimiento.

## Estados y avisos

El estado no se guarda: se calcula respecto de la fecha actual y de los días de aviso del tipo.

- **VIGENTE**: fuera de la ventana de aviso.
- **PROXIMO**: dentro de la ventana de aviso.
- **VENCIDO**: la fecha ya pasó.

El ciclo de notificaciones existente emite eventos para vencimientos próximos y vencidos de equipos y empleados. No existe un cron separado para este módulo.

## Seguridad multiempresa

Todas las lecturas, altas, importaciones, tipos y búsquedas están acotadas por `empresa_id`. Las relaciones con equipos y empleados se validan contra la misma empresa antes de persistir.

## Despliegue

Requiere aplicar las migraciones:

`2026-09-08-181500_CreateExpirationTables.php` (vencimientos), `2026-09-27-083500_CreateExpirationRegularizations.php` (regularizaciones) y, para el flujo de foto desde WhatsApp, `2026-12-19-100000_CreateExpirationPublicLinks.php` y `2026-12-19-100100_AddExpirationProposalToRegularizations.php`. Sin la primera de estas dos últimas, el digest sale como antes, sin el renglón del enlace.

No reemplaza ni modifica las tablas de mantenimiento preventivo.
