<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Viajes.
 *
 * Todo el contenido sale del código vigente: pantallas Vue, rutas, casos de uso
 * y validaciones del dominio. Si una pantalla o un mensaje cambia, se actualiza
 * acá y queda cubierto por el test de consistencia de rutas.
 */
final class TripsUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'trips';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->createGuide(),
            $this->loadDataGuide(),
            $this->finishGuide(),
            $this->paySettlementGuide(),
            $this->driverAccountGuide(),
        ];
    }

    private function createGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'viajes.crear',
            module: 'trips',
            title: 'Crear un viaje',
            whenToUse: 'Cuando el operario quiere dar de alta un viaje nuevo que todavía no existe y dejarlo En curso con su salida real. No usar si el viaje ya existe y sólo hay que cargarle tramos, combustible, gastos u otros datos.',
            summary: 'El alta operativa crea el viaje ya iniciado: al guardar queda En curso, con número automático, para cargarle tramos, combustible, gastos y caja.',
            steps: [
                'Entrá al módulo Viajes → Operación → Viajes operativos y hacé clic en «Nuevo viaje».',
                'En «Datos del viaje» elegí «Tractor o camión», «Semirremolques del viaje» si corresponde y «Sucursal de origen». Al elegir el tractor se completan empresa, dominio, sucursal, último km y los semirremolques enganchados, y podés ajustarlos.',
                'Completá «Fecha real de salida» y «Odómetro real de salida (km)». La pantalla muestra la última lectura registrada como referencia.',
                'Elegí uno o más «Choferes» y revisá el «% de liquidación del chofer» de cada uno; se guarda el porcentaje vigente y después se puede ajustar.',
                'Cargá al menos un tramo en «Tramos de flete»: «Localidad de origen», «Localidad de destino», «Cliente del tramo», y de forma opcional «Toneladas», «Km del tramo», la moneda y cotización de liquidación, el acuerdo de liquidación, fechas y observaciones. Podés sumar más con «Agregar tramo».',
                'Revisá «Observaciones» si querés y presioná «Iniciar viaje». El sistema confirma «El viaje #N quedó iniciado y en curso.» y abre la ficha del viaje para completar combustible, gastos, caja y demás datos.',
            ],
            requiredData: [
                'Tractor o camión',
                'Sucursal de origen',
                'Fecha real de salida',
                'Odómetro real de salida (km)',
                'Al menos un chofer',
                'Al menos un tramo con localidad de origen, localidad de destino y cliente',
            ],
            preconditions: [
                'El viaje ya está aprobado: el alta operativa registra la salida real y crea el viaje En curso, no una planificación.',
                'El tractor debe ser un tractor o camión (no un acoplado) y los semirremolques elegidos deben ser semirremolques.',
                'Los choferes deben existir y estar activos; el cliente, las localidades y las monedas deben estar disponibles.',
                'No debe haber conflicto de ocupación del tractor, los semirremolques o los choferes en la fecha de salida.',
            ],
            commonBlocks: [
                'Si el tractor o el chofer ya están ocupados, el sistema informa el conflicto y pide «Elegí otra unidad, otro chofer u otra fecha.»',
                'Si no elegís chofer: «Asigná al menos un chofer al viaje.»',
                'Si no cargás tramos: «Agregá al menos un tramo con origen, destino, cliente y fletes.»',
                'Si falta el odómetro de salida: «Ingresá el odómetro real de salida.»',
                'Si elegís un acoplado como tractor: «El equipo elegido es un acoplado; elegí un tractor o camión.»',
                'Si elegís un equipo que no es semirremolque como acoplado: «El equipo elegido no es un semirremolque; revisá la asignación.»',
                'Si un cliente del tramo no existe o está inactivo: «Uno de los clientes de los tramos no existe o está inactivo.»',
                'Si falta permiso: «No tenés permiso para iniciar viajes.»',
            ],
            menuPath: 'Viajes → Operación → Viajes operativos → Nuevo viaje',
            routePath: 'viajes/operativos/nuevo',
            routeLabel: 'Ir a crear un viaje',
            permission: 'viajes.operar',
            relatedKeys: ['viajes.cargar_datos', 'viajes.finalizar'],
        );
    }

    private function loadDataGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'viajes.cargar_datos',
            module: 'trips',
            title: 'Cargar tramos y datos a un viaje',
            whenToUse: 'Cuando el viaje ya existe y el operario quiere cargarle o corregirle tramos, combustible, gastos, otros haberes, diario de bordo o caja del chofer. No usar para dar de alta un viaje nuevo ni para cerrarlo. Tampoco es para marcar pagada la liquidación del chofer: eso es al terminar el viaje y tiene su propia guía. Los haberes del viaje (por ejemplo, estadías) no son comprobantes de facturación como notas de crédito o facturas.',
            summary: 'Abrí el viaje existente desde Viajes operativos y cargá sus tramos, combustible, gastos, otros haberes y caja mientras esté En curso o Planificado.',
            steps: [
                'Entrá a Viajes → Operación → Viajes operativos y abrí el viaje en el que querés cargar datos.',
                'En «Tramos», completá «Localidad de origen», «Localidad de destino», «Cliente», las toneladas y km opcionales, la moneda y cotización del flete de liquidación y el acuerdo de liquidación con el chofer; presioná «Agregar tramo». El flete de facturación se carga en «Resultado para la empresa», con permiso para ver el resultado económico.',
                'Para cambiar un tramo existente usá «Editar» en la fila mientras el viaje esté abierto y «Guardar tramo». Los importes son opcionales mientras el viaje está abierto, pero al cerrar todos los tramos deben tener flete de facturación y de liquidación, y fecha de fin.',
                'Para combustible usá «Cargar combustible»: fecha y hora, litros, destino (Camión, Cámara fría (equipo de frío) o Urea (AdBlue)), importe opcional, moneda, cotización, odómetro, estación, tramo opcional, comprobante y observaciones; guardá con «Guardar combustible». Si aún no tenés el precio, dejá el importe vacío y completalo después desde «Combustible sin precio».',
                'Para gastos usá «Cargar gasto»: categoría, concepto del catálogo, cantidad, fecha y hora, importe, moneda, cotización, medio de pago, tramo opcional, «Pagado por» (Empresa, Chofer (a reintegrar) o Caja del chofer), comprobante y observaciones; guardá con «Guardar gasto».',
                'Para otros haberes usá «Cargar haber»: fecha, concepto del catálogo o concepto libre, cantidad, importe, moneda, cotización y observaciones; guardá con «Guardar haber».',
                'Para estadías por espera usá «Diario de bordo»: etapa (Carga, Frontera o Cliente / descarga), ubicación, chofer, llegada, salida, franquicia (48 h por defecto) y concepto de estadía. El sistema calcula los días por diferencia de fechas y genera el haber; guardá con «Guardar etapa».',
                'Para anticipos, adelanto de sueldo o devoluciones usá «Caja del chofer»: tipo (Caja inicial, Anticipo, Adelanto de sueldo o Devolución), fecha y hora, importe, moneda, cotización y observaciones; guardá con «Guardar movimiento».',
                'Si tenés el reporte de la tarjeta, usá «Importar consumos», revisá la vista previa y confirmá con «Importar N cargas».',
            ],
            requiredData: [
                'Un viaje existente abierto (Planificado o En curso)',
                'Tramo: localidad de origen, localidad de destino y cliente; los fletes, km, toneladas, monedas, fechas y observaciones son opcionales mientras el viaje esté abierto',
                'Combustible: fecha y hora, litros y destino; el importe puede quedar vacío (sin precio) y el tramo es opcional',
                'Gasto: fecha y hora e importe; categoría, concepto, cantidad, moneda, cotización, medio de pago, tramo, pagador y comprobante se completan según el caso',
                'Haber: fecha e importe; concepto (del catálogo o libre) y cantidad se completan según el caso',
                'Diario de bordo: etapa, ubicación, chofer, llegada y concepto de estadía; salida y franquicia se cargan si corresponde',
                'Caja del chofer: tipo, fecha y hora, importe y moneda',
            ],
            preconditions: [
                'El viaje debe estar En curso o Planificado: un viaje Finalizado o Cancelado no admite cargar tramos ni costos.',
                'El viaje debe existir y pertenecer a tu empresa y a una sucursal autorizada.',
                'Tu usuario necesita permiso viajes.operar para cargar tramos y movimientos.',
            ],
            commonBlocks: [
                'Si el viaje está cerrado o cancelado: «No se pueden agregar tramos a un viaje cerrado o cancelado.»',
                'Si falta cliente en un tramo: «Elegí un cliente para el tramo.»',
                'Si falta la localidad de origen o destino: «Elegí una localidad de origen para el tramo.» / «Elegí una localidad de destino para el tramo.»',
                'Si un importe es negativo: «El flete de facturación no puede ser negativo.» / «El flete de liquidación no puede ser negativo.» / «Los kilómetros no pueden ser negativos.»',
                'Si elegís una moneda extranjera sin cotización: «Ingresá la cotización a ARS para el flete de facturación en {MONEDA}.» (o la de liquidación).',
                'Si el viaje está finalizado o cancelado, la ficha muestra «El viaje está cancelado o finalizado; sus costos quedan de solo lectura.» (el combustible finalizado sólo admite completar precios faltantes).',
                'Si falta permiso: «No tenés permiso para cargar tramos de viajes.»',
                'Si un viaje ya está Finalizado y a un tramo sin comprobante le falta la fecha de fin, en «Cierre del viaje» aparece el pendiente «Falta la fecha de fin del tramo …» y en la columna Estado el formulario «Fecha de fin» con «Guardar fecha». La fecha no puede ser anterior al inicio del tramo (o a la salida real del viaje si no tiene) ni posterior al regreso real; al guardar confirma «La fecha de fin quedó cargada: el tramo ya se puede facturar si el resto de sus datos está completo.». Si el tramo ya tiene fecha de fin: «El tramo ya tiene fecha de fin. Para cambiarla usá «Corregir tramo».»',
                'Si el tramo ya está facturado, no se pueden cambiar cliente, origen, destino, fechas, moneda, cotización ni flete de facturación: «El tramo ya está facturado en el comprobante N.º {NÚMERO}: no se pueden cambiar estos datos comerciales: {CAMPOS}. El flete de liquidación y su base sí se pueden cambiar, además de los kilómetros, las toneladas, las notas y el código.» Si tiene un comprobante pendiente de autorización en ARCA: «El tramo tiene un comprobante pendiente de autorización en ARCA: primero consultá su estado en Facturación. No se pueden cambiar estos datos comerciales: {CAMPOS}. El flete de liquidación y su base sí se pueden cambiar, además de los kilómetros, las toneladas, las notas y el código.»',
            ],
            menuPath: 'Viajes → Operación → Viajes operativos → Viaje',
            routePath: 'viajes/operativos',
            routeLabel: 'Ir a viajes operativos',
            permission: 'viajes.ver',
            relatedKeys: ['viajes.crear', 'viajes.finalizar'],
            actionPermission: 'viajes.operar',
        );
    }

    private function finishGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'viajes.finalizar',
            module: 'trips',
            title: 'Finalizar un viaje',
            whenToUse: 'Cuando el viaje ya existe y el operario quiere iniciarlo si está Planificado o cerrarlo con el odómetro de regreso para que quede Finalizado y se genere la lectura del equipo. No usar para crear un viaje ni para cargarle datos. Tampoco es para registrar lecturas de km u horas fuera del cierre de un viaje (por ejemplo la pantalla "Registrar km/horas").',
            summary: 'Con el viaje En curso, abrí su ficha y usá «Cerrar viaje» con «Fecha de regreso» y «Odómetro de regreso». Al confirmar queda Finalizado y se genera la lectura del equipo; si está Planificado, primero se inicia.',
            steps: [
                'Entrá a Viajes → Operación → Viajes operativos y abrí el viaje que querés finalizar.',
                'Si el viaje está Planificado, en «Acciones del viaje» completá «Fecha de salida» y «Odómetro de salida» y presioná «Iniciar viaje»; el viaje pasa a En curso.',
                'En «Cierre del viaje» completá «Fecha de regreso» y «Odómetro de regreso». Si el recorrido ya terminó, el formulario sugiere la fecha del último tramo cerrado y el último km conocido o de telemetría, y podés corregirlos.',
                'Revisá el resumen de odómetro de salida, km recorridos, litros y consumo, y las advertencias. Si falta el flete de liquidación o la fecha de fin de algún tramo, completalo en «Tramos». Si falta el flete de facturación, se carga en «Resultado para la empresa».',
                'Hacé clic en «Cerrar y generar lectura» y confirmá en «¿Cerrar el viaje #N?» con «Cerrar viaje». El viaje pasa a Finalizado y ya no se edita.',
                'El sistema genera la lectura del equipo con el km de regreso y confirma «El viaje quedó cerrado y se generó la lectura del equipo.»',
            ],
            requiredData: [
                'Odómetro de regreso (obligatorio)',
                'Fecha de regreso (si no la indicás, se usa la fecha actual)',
                'Todos los tramos con flete de facturación y flete de liquidación',
                'Todos los tramos con fecha de fin cargada',
            ],
            preconditions: [
                'El viaje debe estar En curso; si está Planificado primero hay que iniciarlo con fecha real y odómetro de salida.',
                'El odómetro de regreso no puede ser menor al de salida y la fecha de regreso no puede ser anterior a la salida.',
                'Todos los tramos deben tener flete de facturación y flete de liquidación.',
                'Todos los tramos deben tener fecha de fin: un tramo sin fecha de fin no se puede facturar. Si el viaje ya está Finalizado y falta esa fecha, se carga desde «Cierre del viaje» con «Fecha de fin» y «Guardar fecha»; el pago al chofer puede quedar pendiente y no impide cerrar.',
                'Tu usuario necesita permiso viajes.operar.',
            ],
            commonBlocks: [
                'Si el viaje no está En curso: «Solo se puede cerrar un viaje en curso.»',
                'Si faltan fletes: «Completá el flete de facturación y el de liquidación de todos los tramos antes de cerrar el viaje. Faltan los tramos: …»',
                'Si faltan fechas de fin: «Cargá la fecha de fin de todos los tramos antes de cerrar el viaje. Faltan los tramos: 1, 2.»',
                'Si no ingresás el odómetro de regreso: «Ingresá el odómetro de regreso del viaje.»',
                'Si el odómetro de regreso no supera al de salida, la pantalla avisa «El odómetro de regreso tiene que ser mayor que el de salida. Revisá los dos contra el tablero.» y al guardar el sistema rechaza con «El odómetro de regreso no puede ser menor al de salida.»',
                'Si la fecha de regreso es anterior a la salida: «La fecha de regreso no puede ser anterior a la salida.»',
                'Avisos que no bloquean el cierre: «No hay tramos cargados.», «No hay combustible cargado.», «No hay gastos cargados.» o cargas de combustible sin precio; el sistema aclara «Podés cerrar igual, pero revisá que corresponda.»',
                'Un viaje Finalizado no se anula: «Solo se puede cancelar un viaje planificado o en curso. Un viaje finalizado no se anula.»',
                'Un tramo facturado no se anula: «El tramo está facturado en el comprobante N.º {NÚMERO}: no se puede anular.» Si su comprobante está pendiente de autorización en ARCA: «El tramo tiene un comprobante pendiente de autorización en ARCA: no se puede anular hasta resolverlo; primero consultá su estado en Facturación.» Tampoco se cancela el viaje si algún tramo vigente está comprometido: «El viaje tiene un tramo facturado en el comprobante N.º {NÚMERO}: no se puede cancelar.» (pendiente: «El viaje tiene un tramo con un comprobante pendiente de autorización en ARCA: no se puede cancelar; primero consultá su estado en Facturación.»)',
                'Si falta permiso: «No tenés permiso para cerrar viajes.»',
            ],
            menuPath: 'Viajes → Operación → Viajes operativos → Viaje → Cierre del viaje',
            routePath: 'viajes/operativos',
            routeLabel: 'Ir a viajes operativos',
            permission: 'viajes.ver',
            relatedKeys: ['viajes.crear', 'viajes.cargar_datos', 'viajes.pagar_liquidacion'],
            actionPermission: 'viajes.operar',
        );
    }

    private function paySettlementGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'viajes.pagar_liquidacion',
            module: 'trips',
            title: 'Marcar pagada la liquidación del chofer',
            whenToUse: 'Cuando el viaje ya está Finalizado y el operario quiere registrar que la liquidación del chofer ya se pagó, o revertir ese registro si se marcó por error. El pago puede quedar pendiente al cerrar el viaje: no es un requisito para cerrarlo y se puede registrar después. No usar para cargar anticipos, adelantos ni gastos de un viaje abierto (eso es «Cargar tramos y datos a un viaje») ni para cerrar el viaje (eso es «Finalizar un viaje»). Acá no se carga ningún importe: el total lo calcula el servidor.',
            summary: 'Con el viaje Finalizado, abrí su ficha en la sección «Liquidación del chofer» y usá «Marcar liquidación como pagada»: revisá el total calculado (no editable), confirmá fecha, medio de pago y comprobante, y registrá el pago con «Confirmar pago». El pago puede quedar pendiente al cerrar el viaje: «El viaje está cerrado» con la nota «Queda pendiente el pago al chofer. Podés registrarlo cuando lo pagues.»',
            steps: [
                'Entrá a Viajes → Operación → Viajes operativos y abrí el viaje Finalizado cuya liquidación querés pagar. Si el listado muestra el badge «Pago pendiente», también podés usar ahí el botón «Marcar pagado», que abre la ficha con el modal ya abierto.',
                'En la ficha, buscá la sección «Liquidación del chofer» y revisá el total a pagar: comisión + haberes + gastos pagados por el chofer − anticipos − caja. Ese importe sale del cálculo del servidor y no se puede editar en el modal.',
                'Hacé clic en «Marcar liquidación como pagada» y se abre el modal «Marcar como pagada» con el chofer y el total.',
                'Completá la «Fecha de pago» (viene con la fecha de hoy y podés corregirla). El «Medio de pago», el «Comprobante» y las «Observaciones» son opcionales.',
                'Confirmá con «Confirmar pago». El sistema registra la liquidación como pagada y confirma «La liquidación del chofer quedó marcada como pagada.»; el viaje pasa a mostrar el pago hecho en vez del badge «Pago pendiente».',
                'Si se marcó por error, usá «Revertir el pago» en la misma sección: pide un motivo obligatorio y el registro anulado se conserva en el historial del viaje, pero deja de contar como pagado.',
            ],
            requiredData: [
                'Un viaje Finalizado existente, de tu empresa y sucursal autorizada',
                'Fecha de pago (la pantalla sugiere la de hoy; podés cambiarla)',
                'Medio de pago, comprobante y observaciones: opcionales',
            ],
            preconditions: [
                'El viaje debe estar Finalizado: un viaje En curso o Planificado todavía no tiene liquidación definitiva y no se puede marcar como pagada.',
                'Debe haber un chofer responsable con su porcentaje de liquidación y las bases de liquidación cargadas en todos los tramos, para que el total esté disponible.',
                'La liquidación no debe estar ya marcada como pagada (si lo está, primero hay que revertir el pago con motivo).',
                'Tu usuario necesita permiso viajes.liquidar además de poder ver el viaje.',
            ],
            commonBlocks: [
                'Si el viaje no está Finalizado: «Solo se puede marcar como pagada la liquidación de un viaje finalizado.»',
                'Si ya está pagada: «La liquidación de este viaje ya está marcada como pagada.»',
                'Si la liquidación no se puede calcular: «La liquidación del chofer todavía no está disponible: revisá el chofer responsable, su porcentaje y las bases de los tramos.»',
                'Si no hay chofer responsable: «La liquidación necesita un chofer responsable para poder pagarse.»',
                'Si el viaje no es de tu empresa o sucursal: «El viaje solicitado no existe o no está autorizado.»',
                'Si falta permiso: «No tenés permiso para marcar el pago de la liquidación del chofer.»',
                'Para revertir sin motivo: «Indicá el motivo para revertir el pago de la liquidación.»',
                'Para revertir algo no pagado: «La liquidación de este viaje no está marcada como pagada.»',
            ],
            menuPath: 'Viajes → Operación → Viajes operativos → Viaje → Liquidación del chofer',
            routePath: 'viajes/operativos',
            routeLabel: 'Ir a viajes operativos',
            permission: 'viajes.ver',
            relatedKeys: ['viajes.finalizar', 'viajes.cargar_datos'],
            actionPermission: 'viajes.liquidar',
        );
    }

    private function driverAccountGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'viajes.cuenta_chofer',
            module: 'trips',
            title: 'Ver la cuenta corriente de un chofer',
            whenToUse: 'Cuando querés saber cuánto se le debe a un chofer o cuánto debe él, o revisar sus movimientos, pendientes de pago, viajes abiertos y viajes sin liquidar. Es una pantalla de solo consulta: no paga, no carga adelantos, no modifica viajes ni saldos.',
            summary: 'Entrá a Viajes → Comercial → Cuentas de choferes, filtrá por nombre o por saldo y abrí la cuenta del chofer para ver su saldo con palabras, sus movimientos y lo que todavía no entra en el saldo.',
            steps: [
                'Entrá a Viajes → Comercial → Cuentas de choferes o, desde Empleados y choferes, usá «Ver cuenta» en la fila del chofer.',
                'En el listado usá «Buscar chofer» por nombre o apellido y el filtro de saldo: Todos, Le debemos, Nos debe o Al día; presioná «Filtrar».',
                'Revisá cada fila: el saldo se dice con palabras («Le debemos»), «Nos debe» o «Al día» y en importe positivo, con cuántos viajes finalizados sin pagar, viajes abiertos y viajes sin liquidar tiene, y el último pago.',
                'Abrí la cuenta del chofer para ver arriba el saldo actual, los pendientes de pago con el enlace a la liquidación del viaje, la tabla de movimientos con saldo acumulado y, aparte, «Viajes abiertos» y «Sin liquidar».',
                'Si necesitás revisar un período, cargá «Desde» y «Hasta» y presioná «Filtrar»: se muestran «Saldo anterior» y «Saldo final del período». El saldo actual de arriba no cambia con el filtro.',
            ],
            requiredData: [
                'Un chofer con algún viaje asignado o pago en una sucursal a la que tengas acceso',
                'Opcional: nombre o apellido para buscar y filtro de saldo',
                'Opcional en el detalle: fecha desde y fecha hasta en formato AAAA-MM-DD',
            ],
            preconditions: [
                'Tu usuario necesita el permiso viajes.liquidacion_chofer.ver.',
                'La cuenta es de tu empresa y solo incluye los viajes de las sucursales asignadas; si no ves todas las sucursales, la pantalla avisa «Solo incluye los viajes de tus sucursales.».',
                'Los enlaces al viaje y a su liquidación solo aparecen si además tenés permiso viajes.ver.',
            ],
            commonBlocks: [
                'Un viaje con pago activo en la liquidación del chofer se muestra con sus importes congelados y su saldo neto es cero.',
                'Un pago anulado no cuenta: el viaje vuelve a quedar pendiente de pago o sin liquidar.',
                'Un viaje finalizado sin pagar que no se puede liquidar queda en «Sin liquidar» con un motivo: «Falta definir el reparto entre choferes», «Falta el porcentaje del chofer» o «Falta la base de liquidación de algún tramo».',
                'Un viaje cancelado con movimientos de caja o gastos del chofer queda en «Sin liquidar» con el motivo «Viaje cancelado con dinero sin rendir»; si no tiene movimientos, no aparece.',
                'Queda fuera del saldo: viajes planificados o en curso (van en «Viajes abiertos» con lo entregado, devuelto y gastado), viajes sin liquidar, adelantos sin viaje, ajustes, pagos parciales y descuentos en el viaje siguiente.',
                'Si el chofer es de otra empresa o está fuera de tus sucursales: «El chofer solicitado no existe o no está autorizado.».',
                'Si falta permiso: «No tenés permiso para consultar las cuentas de choferes.».',
            ],
            menuPath: 'Viajes → Comercial → Cuentas de choferes',
            routePath: 'viajes/cuentas-choferes',
            routeLabel: 'Ir a cuentas de choferes',
            permission: 'viajes.liquidacion_chofer.ver',
            relatedKeys: ['viajes.pagar_liquidacion', 'viajes.finalizar'],
        );
    }
}
