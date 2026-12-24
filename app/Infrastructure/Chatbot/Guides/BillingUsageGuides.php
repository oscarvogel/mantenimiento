<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Guías operativas del módulo Facturación.
 *
 * El contenido sale de ComprobanteFormPage.vue, ComprobantesPage.vue y las
 * rutas declaradas en app/Config/Routes.php. ARCA asigna el número al
 * autorizar: el sistema nunca reserva numeración.
 */
final class BillingUsageGuides implements UsageGuideProvider
{
    public function module(): string
    {
        return 'billing';
    }

    /**
     * @return list<UsageGuide>
     */
    public function guides(): array
    {
        return [
            $this->issueGuide(),
            $this->listGuide(),
        ];
    }

    private function issueGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'facturacion.emitir',
            module: 'billing',
            title: 'Emitir un comprobante de facturación',
            whenToUse: 'Cuando hay que emitir una factura u otro comprobante contra un cliente y obtener su autorización de ARCA. No usar para consultar comprobantes ya emitidos.',
            summary: 'La emisión pide un solo envío a ARCA a través del portal: si autoriza, el comprobante se guarda con su CAE y número asignado por ARCA; si rechaza, no se guarda nada y se muestra el motivo.',
            steps: [
                'Entrá al módulo Facturación → Emitir comprobante.',
                'Buscá el cliente por nombre o documento y seleccionalo.',
                'Elegí el tipo de comprobante y cargá el punto de venta, el concepto y la fecha (no puede ser futura).',
                'Completá las fechas de servicio y de vencimiento de pago que pida el concepto.',
                'Elegí la moneda; en moneda extranjera cargá la cotización.',
                'Cargá los renglones (cantidad y precio unitario de cada ítem) y revisá el panel de Netos (subtotal, bonificaciones, retenciones e impuestos según aplique).',
                'Emití: el sistema pide la autorización a ARCA y, si aprueba, guarda el comprobante con el número y el CAE que devuelve ARCA.',
            ],
            requiredData: [
                'El cliente',
                'Tipo de comprobante y punto de venta',
                'Concepto y fecha del comprobante',
                'Moneda (y cotización si es extranjera)',
                'Al menos un renglón con cantidad y precio unitario',
            ],
            preconditions: [
                'Emitir requiere el permiso de emisión de facturación y una conexión ARCA configurada para la empresa (homologación o producción según el ambiente).',
                'El cliente debe existir en el padrón de clientes de la empresa.',
                'ARCA asigna el número al autorizar: el sistema no genera ni reserva numeración propia.',
            ],
            commonBlocks: [
                'Si ARCA rechaza, el comprobante no se emite ni se guarda: se muestra el motivo del rechazo para corregir y reintentar.',
                'Sin conexión configurada para la empresa, la emisión no puede autorizarse: primero hay que cargar la conexión.',
                'Un comprobante ya autorizado no se anula: se revierte con una nota de crédito asociada, autorizada del mismo modo.',
                'La fecha del comprobante no puede superar el día de hoy.',
                'Si el cliente del comprobante no es el del tramo: «El tramo {N} es de otro cliente. Corregí el cliente del tramo en el viaje o emití la factura al cliente del tramo.»',
                'Si el neto facturado difiere del flete de los tramos: «El neto facturado ({NETO} {MONEDA}) difiere de la suma de los fletes de los tramos ({FLETE} {MONEDA}). Corregí el importe o confirmá la diferencia.»',
            ],
            menuPath: 'Facturación → Emitir comprobante',
            routePath: 'mantenimiento/facturacion/emitir',
            routeLabel: 'Ir a emitir comprobante',
            permission: 'facturacion.emitir',
            relatedKeys: ['facturacion.consultar'],
            actionPermission: null,
        );
    }

    private function listGuide(): UsageGuide
    {
        return new UsageGuide(
            key: 'facturacion.consultar',
            module: 'billing',
            title: 'Consultar e imprimir comprobantes emitidos',
            whenToUse: 'Cuando hay que buscar un comprobante ya emitido, ver su detalle con el CAE o imprimirlo. No usar para emitir uno nuevo.',
            summary: 'El listado muestra los comprobantes de la empresa con su número, cliente, fecha y estado; la ficha trae el detalle y la impresión en PDF.',
            steps: [
                'Entrá al módulo Facturación (listado de comprobantes).',
                'Buscá el comprobante por cliente, número o fecha.',
                'Abrí la ficha para ver renglones, netos, retenciones y el CAE de ARCA.',
                'Imprimí el comprobante desde la ficha o el listado.',
            ],
            requiredData: [
                'Un criterio de búsqueda si la lista es larga (cliente, número o período)',
            ],
            preconditions: [
                'Consultar requiere el permiso de visualización de facturación; imprimir requiere además el permiso de impresión.',
                'Solo se ven los comprobantes de la empresa del usuario.',
            ],
            commonBlocks: [
                'Si el comprobante no aparece, revisá el período y que sea de tu empresa.',
                'Imprimir sin el permiso de impresión no está disponible aunque puedas ver el listado.',
            ],
            menuPath: 'Facturación → Comprobantes',
            routePath: 'mantenimiento/facturacion',
            routeLabel: 'Ir a comprobantes',
            permission: 'facturacion.ver',
            relatedKeys: ['facturacion.emitir'],
            actionPermission: 'facturacion.imprimir',
        );
    }
}
