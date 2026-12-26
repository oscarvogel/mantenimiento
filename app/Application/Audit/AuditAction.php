<?php

declare(strict_types=1);

namespace App\Application\Audit;

enum AuditAction: string
{
    case AGENTE_PROPUESTA = 'agente.propuesta';
    case AGENTE_CONFIRMACION = 'agente.confirmacion';
    case AGENTE_EJECUCION = 'agente.ejecucion';
    case AGENTE_RESULTADO = 'agente.resultado';
    case AGENTE_CANCELACION = 'agente.cancelacion';
    case AGENTE_VENCIMIENTO = 'agente.vencimiento';
    case EMPRESA_CREADA = 'empresa.creada';
    case EMPRESA_ACTUALIZADA = 'empresa.actualizada';
    case SUCURSAL_CREADA = 'sucursal.creada';
    case SUCURSAL_ACTUALIZADA = 'sucursal.actualizada';
    case USUARIO_CREADO = 'usuario.creado';
    case USUARIO_ACTUALIZADO = 'usuario.actualizado';
    case USUARIO_EMPRESA_CAMBIADA = 'usuario.empresa_cambiada';
    case USUARIO_ROLES_ASIGNADOS = 'usuario.roles_asignados';
    case USUARIO_ACCESO_ASIGNADO = 'usuario.acceso_asignado';
    case USUARIO_PASSWORD_RESTABLECIDA = 'usuario.password_restablecida';
    case ASIGNACION_CHOFER_CERRADA = 'asignacion.chofer_cerrada';
    case NOTIFICACION_WHATSAPP_CANCELADA = 'notificacion.whatsapp_cancelada';
    case CLIENTE_CC_CARGO_REGISTRADO = 'cliente_cc.cargo_registrado';
    case CLIENTE_CC_CARGO_ANULADO = 'cliente_cc.cargo_anulado';
    case CLIENTE_CC_TRAMO_NO_COBRABLE = 'cliente_cc.tramo_no_cobrable';
    case CLIENTE_CC_TRAMO_REABIERTO = 'cliente_cc.tramo_reabierto';
    case CLIENTE_CC_COBRANZA_REGISTRADA = 'cliente_cc.cobranza_registrada';
    case CLIENTE_CC_COBRANZA_ACREDITADA = 'cliente_cc.cobranza_acreditada';
    case CLIENTE_CC_COBRANZA_ANULADA = 'cliente_cc.cobranza_anulada';
    case CLIENTE_CC_COBRANZA_IMPUTADA = 'cliente_cc.cobranza_imputada';
    case CLIENTE_CC_PREVISTO_RECONOCIDO = 'cliente_cc.previsto_reconocido';
    case CLIENTE_CC_PREVISTO_MODIFICADO = 'cliente_cc.previsto_modificado';
    case CLIENTE_CC_PREVISTO_CANCELADO = 'cliente_cc.previsto_cancelado';
    case CLIENTE_CC_PREVISTO_FORMALIZADO = 'cliente_cc.previsto_formalizado';
    case CLIENTE_CC_PREVISTO_EXCEPTUADO = 'cliente_cc.previsto_exceptuado';
    case CLIENTE_CC_PREVISTO_EXCEPCION_LEVANTADA = 'cliente_cc.previsto_excepcion_levantada';
    case CLIENTE_RECIBO_REGISTRADO = 'cliente_recibo.registrado';
    case CLIENTE_RECIBO_CONFIRMADO = 'cliente_recibo.confirmado';
    case CLIENTE_RECIBO_ANULADO = 'cliente_recibo.anulado';
    case CLIENTE_RECIBO_MEDIO_ACREDITADO = 'cliente_recibo.medio_acreditado';
    case CLIENTE_RECIBO_PAGO_IMPUTADO = 'cliente_recibo.pago_imputado';
    case CLIENTE_RECIBO_BORRADOR_DESCARTADO = 'cliente_recibo.borrador_descartado';
    case CLIENTE_RECIBO_ADJUNTO_AGREGADO = 'cliente_recibo.adjunto_agregado';
    case FACTURACION_CONEXION_GUARDADA = 'facturacion.conexion_guardada';
    case FACTURACION_EMISOR_GUARDADO = 'facturacion.emisor_guardado';
    case FACTURACION_ALICUOTAS_CARGADAS = 'facturacion.alicuotas_cargadas';
    case FACTURACION_DIFERENCIA_IMPORTE_CONFIRMADA = 'facturacion.diferencia_importe_confirmada';
    case FACTURACION_EMISION_REINTENTADA = 'facturacion.emision_reintentada';
    case FACTURACION_COMPROBANTE_DESCARTADO = 'facturacion.comprobante_descartado';
    case VENCIMIENTO_REGULARIZACION_APROBADA = 'vencimiento.regularizacion_aprobada';
    case VENCIMIENTO_REGULARIZACION_RECHAZADA = 'vencimiento.regularizacion_rechazada';
}
