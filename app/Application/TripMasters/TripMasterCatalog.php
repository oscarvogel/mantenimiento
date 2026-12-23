<?php

declare(strict_types=1);

namespace App\Application\TripMasters;

use App\Application\Identity\ActorContext;
use App\Application\TripMasters\Port\TripMasterRepository;
use App\Domain\Facturacion\CatalogoFiscal;
use App\Domain\Facturacion\DocumentoFiscal;
use App\Domain\Trips\TripConcept;
use DateTimeImmutable;
use DomainException;

final readonly class TripMasterCatalog
{
    public const CATALOGS = [
        'clientes' => ['label' => 'Clientes', 'table' => 'clientes'],
        'domicilios' => ['label' => 'Domicilios de clientes', 'table' => 'viajes_domicilios_clientes'],
        'tipos-carga' => ['label' => 'Tipos de carga', 'table' => 'viajes_tipos_carga'],
        'unidades-carga' => ['label' => 'Unidades de carga', 'table' => 'viajes_unidades_carga'],
        'cotizaciones' => ['label' => 'Cotizaciones', 'table' => 'viajes_cotizaciones'],
        'categorias-gasto' => ['label' => 'Categorías de gastos', 'table' => 'viajes_categorias_gasto'],
        'conceptos' => ['label' => 'Conceptos de gasto y haber', 'table' => 'viajes_conceptos'],
        'medios-pago' => ['label' => 'Medios de pago', 'table' => 'viajes_medios_pago'],
        'tipos-documento' => ['label' => 'Tipos de documento', 'table' => 'viajes_tipos_documento'],
        'liquidaciones' => ['label' => 'Porcentajes de liquidación', 'table' => 'viajes_porcentajes_liquidacion_chofer'],
    ];

    /** @var array<string,list<string>> */
    private const REQUIRED = [
        'clientes' => ['nombre'],
        'domicilios' => ['cliente_id', 'alias', 'calle', 'localidad', 'pais_id'],
        'tipos-carga' => ['nombre'],
        'unidades-carga' => ['nombre', 'simbolo'],
        'categorias-gasto' => ['nombre'],
        'conceptos' => ['nombre', 'categoria', 'unidad', 'importe_unitario'],
        'medios-pago' => ['nombre'],
        'tipos-documento' => ['nombre'],
        'liquidaciones' => ['empleado_id', 'porcentaje', 'vigente_desde'],
    ];

    public function __construct(private TripMasterRepository $repository)
    {
    }

    /** @return array<string,mixed> */
    public function page(ActorContext $actor): array
    {
        $this->authorize($actor, false);
        $companyId = (int) $actor->companyId();
        $catalogs = [];
        foreach (self::CATALOGS as $key => $definition) {
            $catalogs[$key] = [
                'label' => $definition['label'],
                'items' => $this->repository->list($key, $companyId),
            ];
        }
        return [
            'catalogs' => $catalogs,
            'currencies' => $this->repository->list('monedas', $companyId),
            'countries' => $this->repository->list('paises', $companyId),
            // Respaldo para los choferes que todavia no tienen fila en el
            // maestro de porcentajes.
            'liquidationDefault' => $this->repository->liquidationDefault($companyId),
            'canEdit' => $actor->hasPermission('viajes.maestros.editar'),
        ];
    }

    /**
     * Guarda el porcentaje de liquidacion por defecto de la empresa.
     *
     * Es el respaldo para los choferes que no tienen fila en el maestro: sin
     * el, sus viajes quedan sin comision. Un valor null deja la empresa sin
     * default, que es el comportamiento de siempre.
     */
    public function saveLiquidationDefault(ActorContext $actor, ?float $percentage): void
    {
        $this->authorize($actor, true);
        if ($percentage !== null && ($percentage < 0 || $percentage > 100)) {
            throw new DomainException('El porcentaje por defecto debe estar entre 0 y 100.');
        }
        $this->repository->saveLiquidationDefault((int) $actor->companyId(), $percentage, $actor->userId());
    }

    /**
     * Guarda la cotización vigente por moneda de la empresa.
     *
     * @param array<string,mixed> $input
     */
    public function saveExchangeRates(ActorContext $actor, array $input): void
    {
        $this->authorize($actor, true);
        $companyId = (int) $actor->companyId();
        $rates = [];
        foreach ($input as $code => $value) {
            $code = strtoupper(trim((string) $code));
            if ($code === 'ARS' || $code === '' || $value === null || $value === '') {
                continue;
            }
            if (! $this->repository->sharedCurrencyExists($code)) {
                throw new DomainException('La moneda ' . $code . ' no está disponible en el catálogo.');
            }
            if (! is_numeric($value)) {
                throw new DomainException('Ingresá una cotización numérica para ' . $code . '.');
            }
            $rate = (float) $value;
            if ($rate <= 0) {
                throw new DomainException('La cotización de ' . $code . ' debe ser mayor que cero.');
            }
            $rates[$code] = $rate;
        }
        if ($rates === []) {
            return;
        }
        $this->repository->saveExchangeRates($companyId, $rates, $actor->userId());
    }

    /** @param array<string,mixed> $input */
    public function save(ActorContext $actor, string $catalog, array $input, ?int $id = null): int
    {
        $this->authorize($actor, true);
        if ($catalog === 'cotizaciones') {
            throw new DomainException('Las cotizaciones se actualizan desde su propio formulario.');
        }
        if (! isset(self::REQUIRED[$catalog])) {
            throw new DomainException('Ese maestro no se puede modificar desde esta pantalla.');
        }
        $data = $this->normalize($catalog, $input);
        foreach (self::REQUIRED[$catalog] as $required) {
            if (! isset($data[$required]) || $data[$required] === '') {
                throw new DomainException('Completá los campos obligatorios del maestro.');
            }
        }

        $companyId = (int) $actor->companyId();
        if ($catalog === 'domicilios') {
            if (! $this->repository->belongsToCompany('clientes', $companyId, (int) $data['cliente_id'])) {
                throw new DomainException('El cliente seleccionado no pertenece a tu empresa.');
            }
            if (! $this->repository->countryIsActive((int) $data['pais_id'])) {
                throw new DomainException('Seleccioná un país disponible.');
            }
        }
        if ($catalog === 'liquidaciones') {
            if (! $this->repository->employeeBelongsToCompany($companyId, (int) $data['empleado_id'])) {
                throw new DomainException('El empleado seleccionado no pertenece a tu empresa.');
            }
            $percentage = (float) $data['porcentaje'];
            if ($percentage < 0 || $percentage > 100) {
                throw new DomainException('El porcentaje debe estar entre 0 y 100.');
            }
            $from = $data['vigente_desde'];
            $to = $data['vigente_hasta'] ?? null;
            if ($to !== null && $to < $from) {
                throw new DomainException('La vigencia hasta no puede ser anterior a la vigencia desde.');
            }
            if ($this->repository->hasOverlappingLiquidationRate($companyId, (int) $data['empleado_id'], $from, $to, $id)) {
                throw new DomainException('Ese empleado ya tiene un porcentaje vigente en parte de ese período.');
            }
        }
        if ($catalog === 'conceptos' && ! $this->repository->sharedCurrencyExists((string) ($data['moneda'] ?? 'ARS'))) {
            throw new DomainException('La moneda del concepto no está disponible.');
        }

        if ($id !== null) {
            if (! $this->repository->belongsToCompany($catalog, $companyId, $id)) {
                throw new DomainException('No encontramos ese registro dentro de tu empresa.');
            }
            $this->repository->update($catalog, $companyId, $id, $data, $actor->userId());
            return $id;
        }
        return $this->repository->add($catalog, $companyId, $data, $actor->userId());
    }

    public function setActive(ActorContext $actor, string $catalog, int $id, bool $active): void
    {
        $this->authorize($actor, true);
        if ($catalog === 'cotizaciones') {
            throw new DomainException('Las cotizaciones no se inactivan; se actualiza su valor.');
        }
        if (! isset(self::REQUIRED[$catalog])) {
            throw new DomainException('Ese catálogo es compartido y solo se puede consultar.');
        }
        $companyId = (int) $actor->companyId();
        if (! $this->repository->belongsToCompany($catalog, $companyId, $id)) {
            throw new DomainException('No encontramos ese registro dentro de tu empresa.');
        }
        $this->repository->setActive($catalog, $companyId, $id, $active, $actor->userId());
    }

    private function authorize(ActorContext $actor, bool $edit): void
    {
        $permission = $edit ? 'viajes.maestros.editar' : 'viajes.maestros.ver';
        if ($actor->companyId() === null || ! $actor->hasPermission($permission)) {
            throw new DomainException('No tenés acceso a los maestros de Viajes.');
        }
    }

    /** @param array<string,mixed> $input @return array<string,mixed> */
    private function normalize(string $catalog, array $input): array
    {
        $allowed = match ($catalog) {
            'clientes' => ['nombre', 'identificacion_fiscal', 'identificacion_fiscal_tipo', 'condicion_iva_receptor_id', 'telefono', 'email',
                'pais_exportacion_codigo', 'pais_exportacion_nombre', 'domicilio_exportacion',
                'cuit_pais_cliente', 'id_impositivo_extranjero'],
            'domicilios' => ['cliente_id', 'alias', 'calle', 'localidad', 'provincia', 'pais_id', 'codigo_postal'],
            'tipos-carga', 'categorias-gasto' => ['nombre', 'descripcion'],
            'conceptos' => ['nombre', 'categoria', 'unidad', 'importe_unitario', 'moneda', 'permite_editar_importe'],
            'unidades-carga' => ['nombre', 'simbolo'],
            'medios-pago' => ['nombre', 'descripcion'],
            'tipos-documento' => ['nombre', 'codigo', 'descripcion'],
            'liquidaciones' => ['empleado_id', 'porcentaje', 'vigente_desde', 'vigente_hasta'],
            default => [],
        };
        $data = [];
        foreach ($allowed as $field) {
            $value = trim((string) ($input[$field] ?? ''));
            $data[$field] = $value !== '' ? $value : null;
        }
        foreach (['cliente_id', 'pais_id', 'empleado_id'] as $integerField) {
            if (isset($data[$integerField])) {
                $value = filter_var($data[$integerField], FILTER_VALIDATE_INT);
                if ($value === false || $value < 1) {
                    throw new DomainException('Elegí una opción válida para los campos relacionados.');
                }
                $data[$integerField] = $value;
            }
        }
        if ($catalog === 'clientes') {
            $this->normalizarDatosFiscales($data);
            $this->normalizarDatosExportacion($data);
        }
        if (isset($data['porcentaje']) && ! is_numeric($data['porcentaje'])) {
            throw new DomainException('Ingresá un porcentaje numérico.');
        }
        if (isset($data['vigente_desde']) && ! $this->validDate($data['vigente_desde'])) {
            throw new DomainException('La fecha de inicio no es válida.');
        }
        if (isset($data['vigente_hasta']) && ! $this->validDate($data['vigente_hasta'])) {
            throw new DomainException('La fecha de fin no es válida.');
        }
        if ($catalog === 'conceptos') {
            // La misma regla de dominio que usa el alta en línea desde el
            // viaje: el maestro y el viaje no pueden divergir.
            $importe = str_replace(',', '.', trim((string) ($data['importe_unitario'] ?? '')));
            if ($importe === '' || ! is_numeric($importe)) {
                throw new DomainException('Ingresá un importe unitario válido, mayor o igual a cero.');
            }
            $editable = true;
            if (array_key_exists('permite_editar_importe', $input)) {
                $editable = (string) $input['permite_editar_importe'] === '1';
            }
            $concept = new TripConcept(
                (string) ($data['nombre'] ?? ''),
                (string) ($data['categoria'] ?? ''),
                (string) ($data['unidad'] ?? ''),
                (float) $importe,
                (string) ($data['moneda'] ?? 'ARS'),
                $editable,
            );

            $data['nombre'] = $concept->name();
            $data['categoria'] = $concept->category();
            $data['unidad'] = $concept->unit();
            $data['importe_unitario'] = $concept->unitAmount();
            $data['moneda'] = $concept->currency();
            if (array_key_exists('permite_editar_importe', $input)) {
                $data['permite_editar_importe'] = $concept->amountEditable() ? '1' : '0';
            } else {
                unset($data['permite_editar_importe']);
            }
        }
        return $data;
    }

    /**
     * Datos fiscales del receptor para facturar (tipo de documento, número
     * normalizado a dígitos y condición de IVA de ARCA), con la fuente única
     * de `CatalogoFiscal` que usa Facturación.
     *
     * Sin tipo de documento el número queda como texto libre, como siempre:
     * los clientes históricos tienen `identificacion_fiscal_tipo` NULL y
     * editarles el teléfono o el email no puede romperse por eso. Con tipo
     * declarado, en cambio, el número es obligatorio y se valida con la misma
     * regla de dominio de la emisión (`DocumentoFiscal`).
     *
     * @param array<string,mixed> $data
     */
    private function normalizarDatosFiscales(array &$data): void
    {
        $tipo = null;
        if (($data['identificacion_fiscal_tipo'] ?? null) !== null) {
            $tipoValidado = filter_var($data['identificacion_fiscal_tipo'], FILTER_VALIDATE_INT);
            if ($tipoValidado === false || ! isset(CatalogoFiscal::TIPOS_DOCUMENTO[$tipoValidado])) {
                throw new DomainException('El tipo de documento fiscal no es válido. Elegí CUIT, DNI u otro documento.');
            }
            $tipo = $tipoValidado;
        }
        $data['identificacion_fiscal_tipo'] = $tipo;

        $condicion = null;
        if (($data['condicion_iva_receptor_id'] ?? null) !== null) {
            $condicionValidada = filter_var($data['condicion_iva_receptor_id'], FILTER_VALIDATE_INT);
            if ($condicionValidada === false || ! isset(CatalogoFiscal::CONDICIONES_IVA[$condicionValidada])) {
                throw new DomainException('La condición de IVA del cliente no es válida. Elegí una de las condiciones de ARCA.');
            }
            $condicion = $condicionValidada;
        }
        $data['condicion_iva_receptor_id'] = $condicion;

        if ($tipo !== null) {
            $numero = trim((string) ($data['identificacion_fiscal'] ?? ''));
            if ($numero === '') {
                throw new DomainException('Indicá el número de CUIT/DNI para el tipo de documento elegido.');
            }

            // Misma regla que la emisión: normaliza guiones/espacios a dígitos
            // y rechaza un documento inválido para el tipo declarado.
            $data['identificacion_fiscal'] = DocumentoFiscal::desde($tipo, $numero)->numero();
        }
    }

    /**
     * Datos de exportación del cliente para la Factura E. Vacío es null y
     * los códigos e identificadores numéricos se validan antes de guardar.
     *
     * @param array<string,mixed> $data
     */
    private function normalizarDatosExportacion(array &$data): void
    {
        $paisCodigo = $data['pais_exportacion_codigo'] ?? null;
        if ($paisCodigo !== null) {
            if (preg_match('/^\d{1,10}$/', $paisCodigo) !== 1 || (int) $paisCodigo <= 0) {
                throw new DomainException('El código de país de exportación debe tener solo dígitos (hasta 10).');
            }
        }

        $paisNombre = $data['pais_exportacion_nombre'] ?? null;
        if ($paisNombre !== null && mb_strlen($paisNombre) > 100) {
            throw new DomainException('El nombre del país de exportación admite hasta 100 caracteres.');
        }

        $domicilio = $data['domicilio_exportacion'] ?? null;
        if ($domicilio !== null && mb_strlen($domicilio) > 300) {
            throw new DomainException('El domicilio de exportación admite hasta 300 caracteres.');
        }

        $cuitPais = $data['cuit_pais_cliente'] ?? null;
        if ($cuitPais !== null && preg_match('/^\d{1,11}$/', $cuitPais) !== 1) {
            throw new DomainException('El CUIT del país del cliente debe tener solo dígitos (hasta 11).');
        }

        $idImpositivo = $data['id_impositivo_extranjero'] ?? null;
        if ($idImpositivo !== null && mb_strlen($idImpositivo) > 50) {
            throw new DomainException('El identificador impositivo del exterior admite hasta 50 caracteres.');
        }

        $data['pais_exportacion_codigo'] = $paisCodigo;
        $data['pais_exportacion_nombre'] = $paisNombre;
        $data['domicilio_exportacion'] = $domicilio;
        $data['cuit_pais_cliente'] = $cuitPais;
        $data['id_impositivo_extranjero'] = $idImpositivo;
    }

    private function validDate(string $value): bool
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);
        return $date !== false && $date->format('Y-m-d') === $value;
    }
}
