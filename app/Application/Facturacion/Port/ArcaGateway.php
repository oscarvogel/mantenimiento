<?php

declare(strict_types=1);

namespace App\Application\Facturacion\Port;

use App\Application\Facturacion\ArcaConfigurationException;
use App\Application\Facturacion\ArcaUnavailableException;
use App\Application\Facturacion\AutorizacionResult;
use App\Application\Facturacion\ComprobanteParaAutorizar;

/**
 * Puerta hacia la autoridad de aplicacion, a traves de la API de facturacion
 * del Portal Vogel.
 *
 * El dominio y los casos de uso de Facturacion no conocen el protocolo, el
 * certificado ni el web service: define esta interfaz y el adaptador vive en
 * infraestructura. Asi el circuito completo se puede probar sin llamar a
 * ARCA, y la autorizacion deja de ser un detalle de transporte.
 *
 * ARCA asigna el numero del comprobante: `authorize()` no recibe numero y lo
 * devuelve en el resultado. No existe operacion de anulacion: un comprobante
 * con CAE se revierte emitiendo una nota de credito con el comprobante
 * asociado, que se autoriza con este mismo `authorize()`.
 *
 * Un rechazo de ARCA se devuelve como resultado (`RECHAZADO`), no como
 * excepcion. Lo mismo vale para un error del portal sin CAE (`ERROR`): es
 * un resultado con certeza de que nada se emitio, no una falla de transporte.
 * Solo una falla de transporte o de configuracion es excepcion:
 * `ArcaUnavailableException` cuando ARCA/portal no responde, y
 * `ArcaConfigurationException` cuando la conexion de la empresa esta mal o
 * el portal la rechaza.
 *
 * Ante un timeout o una `ArcaUnavailableException` el estado del comprobante
 * es incierto: la emision pudo haber llegado. Despues de un timeout o de una
 * `ArcaUnavailableException`, consultar por la misma referencia con
 * `statusByReference()`. Si el resultado es `ERROR` (el portal fallo sin
 * emitir: no hay CAE), se puede emitir de nuevo con una referencia nueva.
 * Si es `PENDIENTE`, hay que mirar el codigo:
 *
 * - `NO_RECIBIDA`: el portal nunca registro el pedido (404 con
 *   `detail.status = no_recibida`). Reintentar con la misma referencia es
 *   seguro.
 * - `EMISION_INCIERTA`: el portal reservo numero (`cbte_nro`) o respondio 409
 *   con `EMISION_ESTADO_INCIERTO` (normalizado a `EMISION_INCIERTA`). ARCA
 *   pudo haber autorizado: nunca liberar los tramos ni emitir con otra
 *   referencia.
 * - `EMISION_EN_PROCESO`: el portal respondio 409 porque todavia esta
 *   procesando la referencia; conserva su propio codigo. Tampoco se libera
 *   ningun tramo ni se emite con otra referencia.
 * - `REFERENCIA_INCONSISTENTE`: la referencia no coincide con el comprobante
 *   guardado en el portal; nunca se reenvia.
 *
 * Cualquier otro 404 no prueba que el comprobante no se haya recibido: el
 * adaptador lo informa como `ArcaUnavailableException` (URL o proxy mal
 * configurado). Un resultado con `environment` distinto al ambiente de la
 * conexion es `ArcaConfigurationException`. **Nunca** emitir con otra
 * referencia mientras el estado sea incierto, porque eso generaria un
 * segundo CAE para el mismo hecho.
 */
interface ArcaGateway
{
    public function authorize(ComprobanteParaAutorizar $comprobante): AutorizacionResult;

    public function statusByReference(int $companyId, string $externalReference): AutorizacionResult;
}
