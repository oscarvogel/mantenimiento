<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Identity\ActorContext;
use App\Application\Trips\AddTripLegCommand;
use App\Application\Trips\CorrectTripLegCommand;
use App\Application\Trips\CreateTripCommand;
use App\Application\Trips\CreateTripConceptCommand;
use App\Application\Trips\CreateTripExpenseCategoryCommand;
use App\Application\Trips\DeleteOperationalTripCost;
use App\Application\Trips\DeleteOperationalTripCostCommand;
use App\Application\Trips\ListOperationalTrips;
use App\Application\Trips\MarkTripSettlementPaidCommand;
use App\Application\Trips\OperationalTripFilters;
use App\Application\Trips\OperationalTripOperatorView;
use App\Application\Trips\SetTripLegInvoiceCommand;
use App\Application\Trips\RegisterTripCashMovementCommand;
use App\Application\Trips\RegisterTripExpenseCommand;
use App\Application\Trips\RegisterTripFuelCommand;
use App\Application\Trips\RegisterTripOtherEarningCommand;
use App\Application\Trips\SaveTripLogbookEntryCommand;
use App\Application\Trips\UpdateTripCashMovementCommand;
use App\Application\Trips\UpdateTripCommand;
use App\Application\Trips\UpdateTripExpenseCommand;
use App\Application\Trips\UpdateTripFuelLoadCommand;
use App\Application\Trips\UpdateTripDriverPercentageCommand;
use App\Application\Trips\UpdateTripLegCommand;
use App\Application\Trips\UpdateTripOtherEarningCommand;
use App\Domain\Geography\InvalidLocalityInput;
use App\Infrastructure\Identity\SessionActorContext;
use App\Presentation\TripClosingReturn;
use App\Controllers\Traits\InterpretsTripCostInput;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use Throwable;

final class OperationalTrips extends BaseController
{
    use InterpretsTripCostInput;

    /**
     * Tamaño de página pedido en la URL. Un valor ausente o fuera del catálogo
     * vuelve al tamaño por defecto: una URL vieja o editada a mano no rompe el
     * listado (#532).
     */
    private function perPage(mixed $value): int
    {
        $parsed = filter_var($value, FILTER_VALIDATE_INT);

        return is_int($parsed) && in_array($parsed, ListOperationalTrips::PER_PAGE_OPTIONS, true)
            ? $parsed
            : ListOperationalTrips::DEFAULT_PER_PAGE;
    }

    public function index(): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $filters = OperationalTripFilters::fromQuery($this->request->getGet());
            $requestedPage = filter_var($this->request->getGet('pagina'), FILTER_VALIDATE_INT);
            $page = $requestedPage === false || $requestedPage === null ? 1 : $requestedPage;
            $perPage = $this->perPage($this->request->getGet('por_pagina'));
            $payload = service('listOperationalTrips')->execute($actor, $filters, $page, $perPage);
            // El panel de cierre usa esta ruta para volver al listado con los
            // mismos filtros. `cierre` se descarta: el panel lo vuelve a agregar.
            $query = array_diff_key($this->request->getGet(), ['cierre' => true]);
            $payload['returnTo'] = '/viajes/operativos' . ($query !== [] ? '?' . http_build_query($query) : '');

            return $this->renderApp($actor, 'trips-operations', 'trips-operations', 'Viajes operativos', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudieron cargar los viajes operativos.');
        }
    }

    public function create(): string|RedirectResponse
    {
        try {
            $payload = service('tripFormOptions')->execute($this->actor());
            $oldInput = session('_ci_old_input');
            $payload['old'] = is_array($oldInput) && is_array($oldInput['post'] ?? null)
                ? $oldInput['post']
                : [];

            return $this->renderApp($this->actor(), 'trips-operations', 'trip-operations-create', 'Nuevo viaje', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo abrir el alta de viajes.');
        }
    }

    public function localities(): ResponseInterface
    {
        try {
            $localities = service('searchTripLocalities')->execute(
                $this->actor(),
                (string) $this->request->getGet('q'),
            );

            return $this->response->setJSON(['localities' => $localities]);
        } catch (Throwable $exception) {
            $status = $exception instanceof DomainException ? 403 : 500;
            if ($status === 500) {
                log_message('error', 'No se pudieron buscar localidades para viajes: {message}', ['message' => $exception->getMessage()]);
            }
            return $this->response->setStatusCode($status)->setJSON(['message' => $exception instanceof DomainException ? $exception->getMessage() : 'No se pudieron buscar localidades.']);
        }
    }

    public function provinces(): ResponseInterface
    {
        try {
            return $this->response->setJSON([
                'provinces' => service('listTripLocalityProvinces')->execute($this->actor()),
            ]);
        } catch (Throwable $exception) {
            return $this->localityFailure($exception, 'No se pudieron cargar las provincias.');
        }
    }

    public function storeLocality(): ResponseInterface
    {
        try {
            $provinceId = filter_var(
                $this->request->getPost('provincia_id'),
                FILTER_VALIDATE_INT,
                ['options' => ['min_range' => 1]],
            );
            if ($provinceId === false) {
                throw new InvalidLocalityInput('Elegí la provincia de la localidad.');
            }

            return $this->response->setJSON([
                'locality' => service('createTripLocality')->execute(
                    $this->actor(),
                    (int) $provinceId,
                    (string) $this->request->getPost('nombre'),
                ),
            ]);
        } catch (Throwable $exception) {
            return $this->localityFailure($exception, 'No se pudo dar de alta la localidad.');
        }
    }

    /**
     * Alta de un concepto del catálogo desde el propio viaje.
     *
     * Responde JSON para que el operador pueda seguir cargando el gasto o el
     * haber sin salir de la pantalla del viaje.
     */
    public function addConcept(int $tripId): ResponseInterface
    {
        try {
            $command = CreateTripConceptCommand::fromInput((array) $this->request->getPost());

            return $this->response->setJSON([
                'concept' => service('createTripConcept')->execute($this->actor(), $tripId, $command),
            ]);
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló el alta de un concepto de viaje: {message}', ['message' => $exception->getMessage()]);
            }

            return $this->response->setStatusCode($exception instanceof DomainException ? 422 : 500)->setJSON([
                'message' => $exception instanceof DomainException
                    ? $exception->getMessage()
                    : 'No se pudo dar de alta el concepto.',
            ]);
        }
    }

    /**
     * Alta de una categoría de gasto desde el propio viaje.
     */
    public function addExpenseCategory(int $tripId): ResponseInterface
    {
        try {
            $command = CreateTripExpenseCategoryCommand::fromInput((array) $this->request->getPost());

            return $this->response->setJSON([
                'category' => service('createTripExpenseCategory')->execute($this->actor(), $tripId, $command),
            ]);
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló el alta de una categoría de gasto de viaje: {message}', ['message' => $exception->getMessage()]);
            }

            return $this->response->setStatusCode($exception instanceof DomainException ? 422 : 500)->setJSON([
                'message' => $exception instanceof DomainException
                    ? $exception->getMessage()
                    : 'No se pudo dar de alta la categoría.',
            ]);
        }
    }

    public function store(): RedirectResponse
    {
        try {
            $command = CreateTripCommand::fromInput($this->tripPostWithoutInvoice());
            $result = service('createTrip')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $result->id)->with(
                'success',
                'El viaje #' . $result->number . ' quedó iniciado y en curso.',
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo iniciar el viaje.', '/viajes/operativos/nuevo');
        }
    }

    public function addLeg(int $tripId): RedirectResponse
    {
        try {
            $command = AddTripLegCommand::fromInput(array_replace(
                self::withoutInvoice((array) $this->request->getPost()),
                ['viaje_id' => $tripId],
            ));
            service('addTripLeg')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El tramo quedó agregado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo agregar el tramo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function update(int $tripId): RedirectResponse
    {
        try {
            $command = UpdateTripCommand::fromInput((array) $this->request->getPost());
            service('updateTrip')->execute($this->actor(), $tripId, $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El viaje quedó actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo actualizar el viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateLeg(int $tripId, int $legId): RedirectResponse
    {
        try {
            $command = UpdateTripLegCommand::fromInput(array_replace(
                self::withoutInvoice((array) $this->request->getPost()),
                ['viaje_id' => $tripId, 'leg_id' => $legId],
            ));
            service('updateTripLeg')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El tramo quedó actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo actualizar el tramo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function correctLeg(int $tripId, int $legId): RedirectResponse
    {
        try {
            $command = CorrectTripLegCommand::fromInput(array_replace(
                self::withoutInvoice((array) $this->request->getPost()),
                ['viaje_id' => $tripId, 'leg_id' => $legId],
            ));
            service('correctTripLeg')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with(
                'success',
                'El tramo quedó corregido. La corrección quedó auditada con su motivo.',
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo corregir el tramo.', '/viajes/operativos/' . $tripId);
        }
    }

    /** Flete de facturación del tramo: se carga desde «Resultado para la empresa». */
    public function setLegInvoice(int $tripId, int $legId): RedirectResponse
    {
        $location = '/viajes/operativos/' . $tripId . '/resultado-empresa';
        try {
            $command = SetTripLegInvoiceCommand::fromInput(array_replace(
                (array) $this->request->getPost(),
                ['viaje_id' => $tripId, 'leg_id' => $legId],
            ));
            service('setTripLegInvoice')->execute($this->actor(), $command);

            return redirect()->to($location)->with('success', 'El flete de facturación quedó guardado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo guardar el flete de facturación.', $location);
        }
    }

    public function completeLegEndDate(int $tripId, int $legId): RedirectResponse
    {
        $location = $this->backFromPanel('/viajes/operativos/' . $tripId);
        try {
            $endDate = $this->requiredEndDate('fecha_fin', 'La fecha de fin del tramo');
            service('completeTripLegEndDate')->execute($this->actor(), $tripId, $legId, $endDate);

            return redirect()->to($location)->with(
                'success',
                'La fecha de fin quedó cargada: el tramo ya se puede facturar si el resto de sus datos está completo.',
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar la fecha de fin del tramo.', $location);
        }
    }

    public function cancelLeg(int $tripId, int $legId): RedirectResponse
    {
        try {
            $reason = (string) $this->request->getPost('motivo_anulacion');
            service('cancelTripLeg')->execute($this->actor(), $tripId, $legId, $reason);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El tramo quedó anulado y conserva su historial.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo anular el tramo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function show(int $tripId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();

            return $this->renderApp(
                $actor,
                'trips-operations',
                'trip-operations-detail',
                'Detalle del viaje',
                $this->tripDetailPayload($actor, $tripId),
            );
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar el viaje.');
        }
    }

    public function summaryPdf(int $tripId): ResponseInterface
    {
        try {
            $pdf = service('generateOperationalTripSummaryPdf')->execute($this->actor(), $tripId);

            return $this->response
                ->setHeader('Content-Type', 'application/pdf')
                ->setHeader('Content-Disposition', 'attachment; filename="resumen-viaje-' . $tripId . '.pdf"')
                ->setHeader('Content-Length', (string) strlen($pdf))
                ->setBody($pdf);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo generar el resumen del viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    /**
     * Vista «Liquidación del chofer». El payload es solo la proyección segura:
     * los importes comerciales del viaje no viajan al navegador.
     */
    public function driverSettlement(int $tripId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getDriverSettlement')->execute($actor, $tripId);

            return $this->renderApp($actor, 'trips-operations', 'trip-driver-settlement', 'Liquidación del chofer', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar la liquidación del chofer.', '/viajes/operativos/' . $tripId);
        }
    }

    public function companyResult(int $tripId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $payload = service('getTripCompanyResult')->execute($actor, $tripId);

            return $this->renderApp($actor, 'trips-operations', 'trip-company-result', 'Resultado para la empresa', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cargar el resultado del viaje para la empresa.', '/viajes/operativos/' . $tripId);
        }
    }

    public function driverSettlementPdf(int $tripId): ResponseInterface
    {
        try {
            $pdf = service('generateDriverSettlementPdf')->execute($this->actor(), $tripId);

            return $this->response
                ->setHeader('Content-Type', 'application/pdf')
                // En línea: se abre en el visor del navegador para revisarla e imprimirla.
                ->setHeader('Content-Disposition', 'inline; filename="liquidacion-chofer-viaje-' . $tripId . '.pdf"')
                ->setHeader('Cache-Control', 'private, no-store')
                ->setHeader('Content-Length', (string) strlen($pdf))
                ->setBody($pdf);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo generar la liquidación del chofer.', '/viajes/operativos/' . $tripId);
        }
    }

    /**
     * Marca como pagada la liquidación del chofer del viaje. El importe no se
     * recibe del navegador: sale de la liquidación calculada en el servidor.
     */
    public function markSettlementPaid(int $tripId): RedirectResponse
    {
        // El panel de cierre del listado manda su propia ruta en `volver`.
        $location = $this->backFromPanel('/viajes/operativos/' . $tripId);
        try {
            $command = new MarkTripSettlementPaidCommand(
                $tripId,
                $this->optionalDate($this->request->getPost('fecha_pago'), 'La fecha de pago'),
                $this->optionalInt('medio_pago_id'),
                $this->text('comprobante', 80),
                $this->text('observaciones', 500),
            );
            service('markTripSettlementPaid')->execute($this->actor(), $command);

            return redirect()->to($location)->with('success', 'La liquidación del chofer quedó marcada como pagada.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo marcar el pago de la liquidación.', $location);
        }
    }

    public function voidSettlementPayment(int $tripId): RedirectResponse
    {
        $location = $this->backFromPanel('/viajes/operativos/' . $tripId);
        try {
            service('voidTripSettlementPayment')->execute(
                $this->actor(),
                $tripId,
                trim((string) $this->request->getPost('motivo_anulacion')),
            );

            return redirect()->to($location)->with('success', 'El pago de la liquidación quedó revertido.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo revertir el pago de la liquidación.', $location);
        }
    }

    /**
     * Panel «Cierre del viaje» (JSON): estado de facturación de los tramos,
     * cuenta corriente del cliente y liquidación del chofer. La autorización y
     * el alcance los valida el caso de uso con el detalle del viaje.
     */
    public function closingSummary(int $tripId): ResponseInterface
    {
        try {
            return $this->response->setJSON(
                service('getTripClosingSummary')->execute($this->actor(), $tripId),
            );
        } catch (Throwable $exception) {
            $status = $exception instanceof DomainException ? 403 : 500;
            if ($status === 500) {
                log_message('error', 'No se pudo cargar el cierre del viaje: {message}', ['message' => $exception->getMessage()]);
            }

            return $this->response->setStatusCode($status)->setJSON([
                'message' => $exception instanceof DomainException
                    ? $exception->getMessage()
                    : (ENVIRONMENT === 'development'
                        ? 'No se pudo cargar el cierre del viaje. ' . $exception->getMessage()
                        : 'No se pudo cargar el cierre del viaje.'),
            ]);
        }
    }

    /**
     * Destino de regreso tras marcar o revertir el pago: solo se acepta el
     * listado de viajes operativos con el panel de cierre abierto.
     */
    private function backFromPanel(string $fallback): string
    {
        return TripClosingReturn::sanitize($this->request->getPost('volver')) ?? $fallback;
    }

    public function start(int $tripId): RedirectResponse
    {
        try {
            $departureAt = $this->optionalDate($this->request->getPost('fecha_salida_real'), 'La fecha real de salida');
            $km = filter_var($this->request->getPost('km_salida'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($km === false) {
                throw new DomainException('Ingresá el odómetro de salida del viaje.');
            }

            service('startTrip')->execute($this->actor(), $tripId, $departureAt, (int) $km);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El viaje quedó en curso.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo iniciar el viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    public function finish(int $tripId): RedirectResponse
    {
        try {
            $returnAt = $this->optionalDate($this->request->getPost('fecha_regreso_real'), 'La fecha real de regreso');
            $km = filter_var($this->request->getPost('km_regreso'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 0]]);
            if ($km === false) {
                throw new DomainException('Ingresá el odómetro de regreso del viaje.');
            }

            service('finishTrip')->execute($this->actor(), $tripId, $returnAt, (int) $km);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El viaje quedó cerrado y se generó la lectura del equipo.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cerrar el viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    public function cancel(int $tripId): RedirectResponse
    {
        try {
            $reason = trim((string) $this->request->getPost('motivo_cancelacion'));
            service('cancelTrip')->execute($this->actor(), $tripId, $reason);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El viaje quedó cancelado y conserva su historial.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cancelar el viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    public function addFuel(int $tripId): RedirectResponse
    {
        try {
            $command = new RegisterTripFuelCommand(
                $tripId,
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('litros'),
                $this->optionalAmount('importe'),
                $this->currency(),
                $this->rate(),
                $this->optionalInt('kilometraje'),
                $this->text('estacion', 120),
                $this->text('comprobante', 80),
                $this->text('observaciones', 500),
                $this->optionalInt('tramo_id'),
                $this->confirmsRateOne(),
                destination: $this->fuelDestination(),
            );
            service('registerTripFuel')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'La carga de combustible quedó registrada.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo registrar el combustible.', '/viajes/operativos/' . $tripId);
        }
    }

    /**
     * Recibe el XLSX del reporte de consumos y abre su vista previa.
     *
     * El archivo se guarda en un almacenamiento privado y la vista previa se
     * muestra en una URL propia (GET). Así refrescar el navegador no vuelve a
     * subir el archivo, y confirmar es un POST explícito.
     */
    public function previewFuelImport(int $tripId): RedirectResponse
    {
        try {
            $actor = $this->actor();
            $companyId = $this->assertCanImportFuel($actor);
            $file = $this->request->getFile('archivo');
            if ($file === null || ! $file->isValid() || $file->hasMoved()) {
                throw new DomainException('Seleccioná el archivo XLSX del reporte de consumos.');
            }
            if (strtolower((string) $file->getClientExtension()) !== 'xlsx') {
                throw new DomainException('El reporte de consumos tiene que ser un archivo XLSX.');
            }
            if ($file->getSize() > 5 * 1024 * 1024) {
                throw new DomainException('El reporte de consumos no puede superar los 5 MB.');
            }
            $signature = (string) file_get_contents($file->getTempName(), false, null, 0, 4);
            if (! str_starts_with($signature, "PK\x03\x04")) {
                throw new DomainException('El archivo no es un XLSX válido.');
            }

            $store = service('fuelConsumptionImportFileStore');
            $store->cleanUp();
            $token = $store->store($file->getTempName(), $companyId, $actor->userId(), $tripId);

            return redirect()
                ->to(base_url('viajes/operativos/' . $tripId . '/combustible/importar?token=' . $token))
                ->with('success', 'Reporte recibido. Revisá las cargas detectadas antes de importar.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo leer el reporte de consumos.', '/viajes/operativos/' . $tripId);
        }
    }

    public function showFuelImport(int $tripId): string|RedirectResponse
    {
        try {
            $actor = $this->actor();
            $companyId = $this->assertCanImportFuel($actor);
            $token = (string) $this->request->getGet('token');
            $path = service('fuelConsumptionImportFileStore')
                ->pathFor($companyId, $actor->userId(), $tripId, $token);
            $preview = service('previewTripFuelConsumption')->execute($actor, $tripId, $path);
            $preview['token'] = $token;

            $payload = $this->tripDetailPayload($actor, $tripId);
            $payload['fuelImport'] = $preview;

            return $this->renderApp($actor, 'trips-operations', 'trip-operations-detail', 'Detalle del viaje', $payload);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo preparar la importación de consumos.', '/viajes/operativos/' . $tripId);
        }
    }

    public function confirmFuelImport(int $tripId): RedirectResponse
    {
        $token = (string) $this->request->getPost('token');
        try {
            $actor = $this->actor();
            $companyId = $this->assertCanImportFuel($actor);
            $store = service('fuelConsumptionImportFileStore');
            $path = $store->pathFor($companyId, $actor->userId(), $tripId, $token);
            $result = service('confirmTripFuelConsumption')->execute($actor, $tripId, $path);
            $store->discard($companyId, $actor->userId(), $tripId, $token);

            if ((int) $result['imported'] === 0) {
                return redirect()->to('/viajes/operativos/' . $tripId)->with(
                    'warning',
                    'No se importó ninguna carga nueva: ya estaban cargadas o no corresponden al camión y las fechas del viaje.',
                );
            }

            $message = sprintf(
                'Se importaron %d %s de combustible (%s L por $ %s).',
                (int) $result['imported'],
                (int) $result['imported'] === 1 ? 'carga' : 'cargas',
                number_format((float) $result['liters'], 2, ',', '.'),
                number_format((float) $result['amount'], 2, ',', '.'),
            );

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', $message);
        } catch (Throwable $exception) {
            // La vista previa no se reutiliza después de un error: se vuelve a
            // subir el archivo, que es el paso que el operador ya conoce.
            try {
                $actor = $this->actor();
                $companyId = $this->assertCanImportFuel($actor);
                service('fuelConsumptionImportFileStore')->discard($companyId, $actor->userId(), $tripId, $token);
            } catch (Throwable) {
                // Si tampoco se puede descartar, el archivo vence por antigüedad.
            }

            return $this->failure($exception, 'No se pudo importar el reporte de consumos.', '/viajes/operativos/' . $tripId);
        }
    }

    public function discardFuelImport(int $tripId): RedirectResponse
    {
        try {
            $actor = $this->actor();
            $companyId = $this->assertCanImportFuel($actor);
            service('fuelConsumptionImportFileStore')->discard(
                $companyId,
                $actor->userId(),
                $tripId,
                (string) $this->request->getPost('token'),
            );

            return redirect()->to('/viajes/operativos/' . $tripId)
                ->with('success', 'Importación cancelada. No se cargó combustible.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo cancelar la importación.', '/viajes/operativos/' . $tripId);
        }
    }

    public function addExpense(int $tripId): RedirectResponse
    {
        try {
            $paidBy = strtoupper(trim((string) $this->request->getPost('pagado_por')));
            if ($paidBy === '') {
                $paidBy = (string) $this->request->getPost('pagado_de_caja') === '1' ? 'CAJA' : 'EMPRESA';
            }
            $command = new RegisterTripExpenseCommand(
                $tripId,
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('importe'),
                $this->optionalInt('categoria_id'),
                $this->currency(),
                $this->rate(),
                $this->optionalInt('medio_pago_id'),
                $paidBy === 'CAJA',
                $this->text('comprobante', 80),
                $this->text('observaciones', 500),
                $this->optionalInt('tramo_id'),
                $paidBy,
                $this->optionalInt('concepto_id'),
                $this->optionalFloat('cantidad'),
                $this->confirmsRateOne(),
            );
            service('registerTripExpense')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El gasto quedó registrado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo registrar el gasto.', '/viajes/operativos/' . $tripId);
        }
    }

    public function reattributeExpensesToCash(int $tripId): RedirectResponse
    {
        try {
            $count = service('reattributeTripExpensesToCash')->execute($this->actor(), $tripId);
            if ($count === 0) {
                return redirect()->to('/viajes/operativos/' . $tripId)
                    ->with('success', 'No había gastos pagados por la empresa para pasar a la caja.');
            }

            $message = $count === 1
                ? 'El gasto pagado por la empresa quedó imputado a la caja del chofer.'
                : "Los {$count} gastos pagados por la empresa quedaron imputados a la caja del chofer.";

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', $message);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudieron reatribuir los gastos a la caja.', '/viajes/operativos/' . $tripId);
        }
    }

    public function addOtherEarning(int $tripId): RedirectResponse
    {
        try {
            $command = RegisterTripOtherEarningCommand::fromInput([
                'viaje_id' => $tripId,
                'empleado_id' => $this->request->getPost('empleado_id'),
                'fecha' => $this->request->getPost('fecha'),
                'importe' => $this->request->getPost('importe'),
                'moneda' => $this->request->getPost('moneda'),
                'cotizacion' => $this->request->getPost('cotizacion'),
                'confirma_cotizacion_uno' => $this->request->getPost('confirma_cotizacion_uno'),
                'concepto' => $this->request->getPost('concepto'),
                'concepto_id' => $this->request->getPost('concepto_id'),
                'cantidad' => $this->request->getPost('cantidad'),
                'observaciones' => $this->request->getPost('observaciones'),
            ]);
            service('registerTripOtherEarning')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El haber del chofer quedó registrado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo registrar el haber del chofer.', '/viajes/operativos/' . $tripId);
        }
    }

    public function addLogbookEntry(int $tripId): RedirectResponse
    {
        try {
            $command = SaveTripLogbookEntryCommand::fromInput((array) $this->request->getPost() + ['viaje_id' => $tripId]);
            service('saveTripLogbookEntry')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'La etapa del diario de bordo quedó registrada y la estadía se calculó automáticamente.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo registrar la etapa del diario de bordo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateLogbookEntry(int $tripId, int $entryId): RedirectResponse
    {
        try {
            $input = (array) $this->request->getPost();
            $input['id'] = $entryId;
            $input['viaje_id'] = $tripId;
            $command = SaveTripLogbookEntryCommand::fromInput($input);
            service('saveTripLogbookEntry')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'La etapa del diario de bordo quedó actualizada.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo actualizar la etapa del diario de bordo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function deleteLogbookEntry(int $tripId, int $entryId): RedirectResponse
    {
        try {
            service('deleteTripLogbookEntry')->execute($this->actor(), $tripId, $entryId);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'La etapa del diario de bordo se quitó y la estadía dejó de liquidarse.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo quitar la etapa del diario de bordo.', '/viajes/operativos/' . $tripId);
        }
    }

    public function addCashMovement(int $tripId): RedirectResponse
    {
        try {
            $command = new RegisterTripCashMovementCommand(
                $tripId,
                strtoupper(trim((string) $this->request->getPost('tipo'))),
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('importe'),
                $this->currency(),
                $this->rate(),
                $this->text('observaciones', 500),
                $this->confirmsRateOne(),
            );
            service('registerTripCashMovement')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El movimiento de caja quedó registrado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo registrar el movimiento de caja.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateFuel(int $tripId, int $movementId): RedirectResponse
    {
        try {
            $command = new UpdateTripFuelLoadCommand(
                $tripId,
                $movementId,
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('litros'),
                $this->optionalAmount('importe'),
                $this->currency(),
                $this->rate(),
                $this->optionalInt('kilometraje'),
                $this->text('estacion', 120),
                $this->text('comprobante', 80),
                $this->text('observaciones', 500),
                $this->optionalInt('tramo_id'),
                $this->confirmsRateOne(),
                $this->changeReason(),
                destination: $this->fuelDestination(),
            );
            service('updateTripFuelLoad')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'Se actualizaron los datos de combustible.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo editar la carga de combustible.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateExpense(int $tripId, int $movementId): RedirectResponse
    {
        try {
            $paidBy = strtoupper(trim((string) $this->request->getPost('pagado_por')));
            if ($paidBy === '') {
                $paidBy = (string) $this->request->getPost('pagado_de_caja') === '1' ? 'CAJA' : 'EMPRESA';
            }
            $command = new UpdateTripExpenseCommand(
                $tripId,
                $movementId,
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('importe'),
                $this->optionalInt('categoria_id'),
                $this->currency(),
                $this->rate(),
                $this->optionalInt('medio_pago_id'),
                $this->optionalInt('tramo_id'),
                $paidBy,
                $this->text('comprobante', 80),
                $this->text('observaciones', 500),
                $this->confirmsRateOne(),
                $this->changeReason(),
            );
            service('updateTripExpense')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'Se actualizaron los datos del gasto.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo editar el gasto.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateCashMovement(int $tripId, int $movementId): RedirectResponse
    {
        try {
            $command = new UpdateTripCashMovementCommand(
                $tripId,
                $movementId,
                strtoupper(trim((string) $this->request->getPost('tipo'))),
                $this->requiredDateTime('fecha'),
                $this->requiredFloat('importe'),
                $this->currency(),
                $this->rate(),
                $this->text('observaciones', 500),
                $this->confirmsRateOne(),
                $this->changeReason(),
            );
            service('updateTripCashMovement')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'Se actualizaron los datos del movimiento de caja.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo editar el movimiento de caja.', '/viajes/operativos/' . $tripId);
        }
    }

    public function deleteFuel(int $tripId, int $movementId): RedirectResponse
    {
        return $this->deleteCostMovement($tripId, $movementId, DeleteOperationalTripCost::FUEL, 'La carga de combustible se quitó de los totales del viaje.');
    }

    public function deleteExpense(int $tripId, int $movementId): RedirectResponse
    {
        return $this->deleteCostMovement($tripId, $movementId, DeleteOperationalTripCost::EXPENSE, 'El gasto se quitó de los totales del viaje.');
    }

    public function deleteCashMovement(int $tripId, int $movementId): RedirectResponse
    {
        return $this->deleteCostMovement($tripId, $movementId, DeleteOperationalTripCost::CASH, 'El movimiento se quitó del saldo de caja del viaje.');
    }

    public function updateDriverPercentage(int $tripId): RedirectResponse
    {
        try {
            $command = new UpdateTripDriverPercentageCommand(
                $tripId,
                $this->requiredInt('empleado_id', 'Elegí el chofer del viaje.'),
                $this->requiredPercentage('porcentaje'),
            );
            service('updateTripDriverPercentage')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'El porcentaje de liquidación quedó actualizado.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo actualizar el porcentaje de liquidación.', '/viajes/operativos/' . $tripId);
        }
    }

    public function updateOtherEarning(int $tripId, int $movementId): RedirectResponse
    {        try {
            $command = new UpdateTripOtherEarningCommand(
                $tripId,
                $movementId,
                $this->requiredInt('empleado_id', 'Elegí el chofer del haber.'),
                $this->requiredDate('fecha'),
                $this->requiredFloat('importe'),
                $this->currency(),
                $this->rate(),
                $this->optionalInt('concepto_id'),
                $this->optionalFloat('cantidad') ?? 1.0,
                trim((string) $this->request->getPost('concepto')),
                $this->text('observaciones', 500),
                $this->confirmsRateOne(),

                $this->changeReason(),
            );
            service('updateTripOtherEarning')->execute($this->actor(), $command);

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', 'Se actualizaron los datos del haber.');
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo editar el haber.', '/viajes/operativos/' . $tripId);
        }
    }

    public function deleteOtherEarning(int $tripId, int $movementId): RedirectResponse
    {
        return $this->deleteCostMovement($tripId, $movementId, DeleteOperationalTripCost::EARNING, 'El haber se quitó de la liquidación del viaje.');
    }

    private function deleteCostMovement(int $tripId, int $movementId, string $type, string $successMessage): RedirectResponse
    {
        try {
            service('deleteOperationalTripCost')->execute(
                $this->actor(),
                new DeleteOperationalTripCostCommand($tripId, $movementId, $type),
            );

            return redirect()->to('/viajes/operativos/' . $tripId)->with('success', $successMessage);
        } catch (Throwable $exception) {
            return $this->failure($exception, 'No se pudo quitar el movimiento del viaje.', '/viajes/operativos/' . $tripId);
        }
    }

    private function requiredInt(string $key, string $message): int
    {
        $value = filter_var(trim((string) $this->request->getPost($key)), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($value === false) {
            throw new DomainException($message);
        }

        return (int) $value;
    }

    private function requiredPercentage(string $key): float
    {
        $raw = str_replace(',', '.', trim((string) $this->request->getPost($key)));
        if ($raw === '' || ! is_numeric($raw) || (float) $raw < 0 || (float) $raw > 100) {
            throw new DomainException('El porcentaje de liquidación debe estar entre 0 y 100.');
        }

        return (float) $raw;
    }

    private function requiredDate(string $key): DateTimeImmutable
    {
        $raw = trim((string) $this->request->getPost($key));
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException('Indicá una fecha válida para el haber.');
        }

        return $date;
    }

    private function requiredEndDate(string $key, string $label): DateTimeImmutable
    {
        $raw = trim((string) $this->request->getPost($key));
        if ($raw === '') {
            throw new DomainException('Indicá una fecha válida para ' . lcfirst($label) . '.');
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $raw);
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new DomainException('Indicá una fecha válida para ' . lcfirst($label) . '.');
        }

        return $date;
    }

    private function optionalDate(mixed $value, string $label = 'La fecha real de salida'): ?DateTimeImmutable
    {
        $raw = trim((string) ($value ?? ''));
        if ($raw === '') {
            return null;
        }
        foreach (['!Y-m-d', '!Y-m-d\TH:i', '!Y-m-d H:i:s', '!Y-m-d\TH:i:s'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $raw);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                // Las fechas del viaje no llevan hora: si llega una, se descarta.
                return $date->setTime(0, 0);
            }
        }

        throw new DomainException($label . ' no es válida.');
    }

    /**
     * Las pantallas del viaje no cargan el flete de facturación: si igual llega
     * en el envío, se descarta (decisión del cliente, 26/12/2026).
     *
     * @param array<string,mixed> $leg
     * @return array<string,mixed>
     */
    private static function withoutInvoice(array $leg): array
    {
        return array_diff_key($leg, array_flip(OperationalTripOperatorView::INVOICE_LEG_FIELDS));
    }

    /** @return array<string,mixed> */
    private function tripPostWithoutInvoice(): array
    {
        $input = (array) $this->request->getPost();
        if (is_array($input['tramos'] ?? null)) {
            $input['tramos'] = array_map(
                static fn (mixed $leg): mixed => is_array($leg) ? self::withoutInvoice($leg) : $leg,
                $input['tramos'],
            );
        }

        return $input;
    }

    private function assertCanImportFuel(ActorContext $actor): int
    {
        $companyId = $actor->companyId();
        if ($actor->isSuperAdmin() || $companyId === null || ! $actor->hasPermission('viajes.operar')) {
            throw new DomainException('No tenés permiso para importar combustible de viajes.');
        }

        return $companyId;
    }

    /** @return array<string,mixed> */
    private function tripDetailPayload(ActorContext $actor, int $tripId): array
    {
        // Con esta pantalla se liquida al chofer: no lleva el resultado de la empresa.
        $payload = OperationalTripOperatorView::fromDetail(service('getOperationalTrip')->execute($actor, $tripId));
        $payload['backUrl'] = base_url('viajes/operativos');
        if (! empty($payload['canEdit'])) {
            $formOptions = service('tripFormOptions')->execute($actor);
            $payload['editOptions'] = [
                'branches' => $formOptions['branches'] ?? [],
                'tractors' => $formOptions['tractors'] ?? [],
                'trailers' => $formOptions['trailers'] ?? [],
                'drivers' => $formOptions['drivers'] ?? [],
            ];
        }

        return $payload;
    }

    private function actor(): ActorContext
    {
        $actor = (new SessionActorContext())->current();
        if ($actor === null) {
            throw new DomainException('Tu sesión no está disponible.');
        }

        return $actor;
    }

    private function localityFailure(Throwable $exception, string $fallback): ResponseInterface
    {
        if ($exception instanceof InvalidLocalityInput) {
            return $this->response->setStatusCode(422)->setJSON(['message' => $exception->getMessage()]);
        }
        if ($exception instanceof DomainException) {
            return $this->response->setStatusCode(403)->setJSON(['message' => $exception->getMessage()]);
        }

        log_message('error', 'Falló un alta rápida de localidad de viajes: {message}', ['message' => $exception->getMessage()]);

        return $this->response->setStatusCode(500)->setJSON([
            'message' => ENVIRONMENT === 'development' ? $fallback . ' ' . $exception->getMessage() : $fallback,
        ]);
    }

    private function failure(Throwable $exception, string $fallback, string $location = '/viajes/operativos'): RedirectResponse
    {
        if (! $exception instanceof DomainException) {
            log_message('error', 'Falló una operación de viajes: {message}', ['message' => $exception->getMessage()]);
        }

        $message = $exception instanceof DomainException
            ? $exception->getMessage()
            : (ENVIRONMENT === 'development'
                ? $fallback . ' ' . $exception->getMessage()
                : $fallback);

        return redirect()->to($location)->withInput()->with('error', $message);
    }
}
