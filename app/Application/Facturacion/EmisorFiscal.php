<?php

declare(strict_types=1);

namespace App\Application\Facturacion;

use InvalidArgumentException;

/**
 * Datos fiscales del emisor de la empresa.
 *
 * No vive en `empresas`: el maestro solo guarda razón social, nombre de
 * fantasía y CUIT. El domicilio fiscal, la condición de IVA, los ingresos
 * brutos y el inicio de actividades son propios de Facturación y se cargan en
 * `facturacion_emisores`.
 *
 * El CUIT legal y el CUIT del certificado son distintos a propósito: el
 * encabezado del comprobante muestra el legal y el QR fiscal usa el del
 * certificado con el que el portal firmó. Si difieren, el comprobante es de
 * homologación y el PDF lo advierte.
 */
final readonly class EmisorFiscal
{
    public function __construct(
        public string $cuit,
        public string $razonSocial,
        public ?string $nombreFantasia,
        public string $domicilio,
        public string $localidad,
        public string $provincia,
        public string $codigoPostal,
        public int $condicionIvaId,
        public ?string $ingresosBrutos = null,
        public ?string $inicioActividades = null,
    ) {
        if (preg_match('/^\d{11}$/', $cuit) !== 1) {
            throw new InvalidArgumentException('El CUIT del emisor debe tener 11 dígitos.');
        }
    }

    /**
     * Claves exactas de las columnas de snapshot en `comprobantes_venta`.
     *
     * El CUIT del certificado se guarda si viene informado; el QR lo necesita
     * para una reimpresión fiel. Es independiente del CUIT legal.
     *
     * @return array<string,string|int|null>
     */
    public function snapshot(?string $cuitCertificado = null): array
    {
        return [
            'emisor_cuit' => $this->cuit,
            'emisor_razon_social' => $this->razonSocial,
            'emisor_domicilio' => $this->domicilio,
            'emisor_condicion_iva_id' => $this->condicionIvaId,
            'emisor_ingresos_brutos' => $this->ingresosBrutos,
            'emisor_inicio_actividades' => $this->inicioActividades,
            'emisor_cuit_certificado' => $this->normalizarCuit($cuitCertificado),
        ];
    }

    private function normalizarCuit(?string $cuit): ?string
    {
        $cuit = trim((string) $cuit);

        return preg_match('/^\d{11}$/', $cuit) === 1 ? $cuit : null;
    }
}
