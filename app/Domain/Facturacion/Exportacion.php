<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DateTimeImmutable;
use DomainException;

/**
 * Datos de operación de la Factura E (tipo 19 de ARCA, exportación).
 *
 * Los datos del receptor (país destino, domicilio, CUIT país o identificador
 * impositivo) los completa el caso de uso desde el padrón de clientes. Este
 * objeto es inmutable y normaliza las reglas que dependen del tipo de
 * exportación: los bienes exigen incoterm y permiso "N"; los servicios y
 * otros exigen fecha de pago.
 */
final readonly class Exportacion
{
    /** @var list<int> */
    public const TIPOS_EXPO = [1, 2, 4];

    /** @var list<int> */
    public const IDIOMAS = [1, 2, 3];

    private function __construct(
        private int $tipoExpo,
        private int $dstCmp,
        private ?string $dstCmpNombre,
        private string $domicilioCliente,
        private ?string $cuitPaisCliente,
        private ?string $idImpositivo,
        private string $formaPago,
        private ?string $incoterms,
        private ?string $incotermsDs,
        private int $idiomaCbte,
        private ?DateTimeImmutable $fechaPago,
        private ?string $permisoExistente,
    ) {
    }

    public static function desde(
        int $tipoExpo,
        int $dstCmp,
        ?string $dstCmpNombre,
        string $domicilioCliente,
        ?string $cuitPaisCliente,
        ?string $idImpositivo,
        string $formaPago,
        ?string $incoterms,
        ?string $incotermsDs,
        int $idiomaCbte,
        ?DateTimeImmutable $fechaPago,
        ?string $permisoExistente,
        DateTimeImmutable $fechaComprobante,
    ): self {
        if (! in_array($tipoExpo, self::TIPOS_EXPO, true)) {
            throw new DomainException('Elegí un tipo de exportación válido: 1 bienes, 2 servicios o 4 otros.');
        }

        if ($dstCmp <= 0) {
            throw new DomainException('El país destino de la exportación no es válido.');
        }

        $dstCmpNombre = self::textoOpcional($dstCmpNombre);
        if ($dstCmpNombre !== null && mb_strlen($dstCmpNombre) > 100) {
            throw new DomainException('El nombre del país destino admite hasta 100 caracteres.');
        }

        $domicilioCliente = trim($domicilioCliente);
        if ($domicilioCliente === '') {
            throw new DomainException('Indicá el domicilio del cliente en el exterior.');
        }
        if (mb_strlen($domicilioCliente) > 300) {
            throw new DomainException('El domicilio del cliente en el exterior admite hasta 300 caracteres.');
        }

        $cuitPaisCliente = self::textoOpcional($cuitPaisCliente);
        if ($cuitPaisCliente !== null) {
            if (preg_match('/^\d{1,11}$/', $cuitPaisCliente) !== 1) {
                throw new DomainException('El CUIT del país del cliente debe contener solo dígitos (hasta 11).');
            }
        }

        $idImpositivo = self::textoOpcional($idImpositivo);
        if ($idImpositivo !== null && mb_strlen($idImpositivo) > 50) {
            throw new DomainException('El identificador impositivo del exterior admite hasta 50 caracteres.');
        }

        if ($cuitPaisCliente === null && $idImpositivo === null) {
            throw new DomainException('Indicá el CUIT del país del cliente o el identificador impositivo del exterior.');
        }

        $formaPago = trim($formaPago);
        if ($formaPago === '') {
            throw new DomainException('Indicá la forma de pago de la exportación.');
        }
        if (mb_strlen($formaPago) > 50) {
            throw new DomainException('La forma de pago de la exportación admite hasta 50 caracteres.');
        }

        $incoterms = self::textoOpcional($incoterms);
        if ($tipoExpo === 1) {
            if ($incoterms === null) {
                throw new DomainException('La Factura E de bienes necesita el incoterm.');
            }
            if (mb_strlen($incoterms) > 3) {
                throw new DomainException('El incoterm admite hasta 3 caracteres.');
            }
        } elseif ($incoterms !== null && mb_strlen($incoterms) > 3) {
            throw new DomainException('El incoterm admite hasta 3 caracteres.');
        }

        $incotermsDs = self::textoOpcional($incotermsDs);
        if ($incotermsDs !== null && mb_strlen($incotermsDs) > 20) {
            throw new DomainException('La descripción del incoterm admite hasta 20 caracteres.');
        }

        if (! in_array($idiomaCbte, self::IDIOMAS, true)) {
            throw new DomainException('Elegí un idioma válido para el comprobante: 1 español, 2 inglés o 3 portugués.');
        }

        $permiso = self::textoOpcional($permisoExistente);
        if ($permiso !== null) {
            $permiso = strtoupper($permiso);
        }
        if ($tipoExpo === 1) {
            if ($permiso !== null && $permiso !== 'N') {
                throw new DomainException('El permiso de exportación para bienes solo puede ser "N" o quedar vacío.');
            }
            $permiso = 'N';
        } else {
            $permiso = null;
        }

        if ($tipoExpo === 1) {
            $fechaPago = null;
        } else {
            if ($fechaPago === null) {
                throw new DomainException('La exportación de servicios u otros necesita la fecha de pago.');
            }
            if ($fechaPago->format('Y-m-d') < $fechaComprobante->format('Y-m-d')) {
                throw new DomainException('La fecha de pago no puede ser anterior a la fecha del comprobante.');
            }
        }

        return new self(
            tipoExpo: $tipoExpo,
            dstCmp: $dstCmp,
            dstCmpNombre: $dstCmpNombre,
            domicilioCliente: $domicilioCliente,
            cuitPaisCliente: $cuitPaisCliente,
            idImpositivo: $idImpositivo,
            formaPago: $formaPago,
            incoterms: $incoterms,
            incotermsDs: $incotermsDs,
            idiomaCbte: $idiomaCbte,
            fechaPago: $fechaPago,
            permisoExistente: $permiso,
        );
    }

    public function tipoExpo(): int
    {
        return $this->tipoExpo;
    }

    public function dstCmp(): int
    {
        return $this->dstCmp;
    }

    public function dstCmpNombre(): ?string
    {
        return $this->dstCmpNombre;
    }

    public function domicilioCliente(): string
    {
        return $this->domicilioCliente;
    }

    public function cuitPaisCliente(): ?string
    {
        return $this->cuitPaisCliente;
    }

    public function idImpositivo(): ?string
    {
        return $this->idImpositivo;
    }

    public function formaPago(): string
    {
        return $this->formaPago;
    }

    public function incoterms(): ?string
    {
        return $this->incoterms;
    }

    public function incotermsDs(): ?string
    {
        return $this->incotermsDs;
    }

    public function idiomaCbte(): int
    {
        return $this->idiomaCbte;
    }

    public function fechaPago(): ?DateTimeImmutable
    {
        return $this->fechaPago;
    }

    public function permisoExistente(): ?string
    {
        return $this->permisoExistente;
    }

    private static function textoOpcional(?string $valor): ?string
    {
        if ($valor === null) {
            return null;
        }
        $valor = trim($valor);

        return $valor === '' ? null : $valor;
    }
}
