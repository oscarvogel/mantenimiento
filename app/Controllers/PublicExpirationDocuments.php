<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Expirations\ExpirationProposalWarnings;
use App\Application\Expirations\ExpirationPublicLinkAccess;
use App\Application\Expirations\Port\ExpirationDocumentAnalysis;
use App\Application\Expirations\SubmitExpirationProposal;
use App\Application\Notifications\ExpirationProposalNoticeMessageBuilder;
use App\Application\Notifications\NotifyResponsiblesOfExpirationProposal;
use App\Application\Notifications\Port\ExpirationProposalResponsibleNotifier;
use App\Infrastructure\Assets\Attachment\LocalPrivateAttachmentStorage;
use App\Infrastructure\Expirations\CodeIgniterDriverExpirationDigestReader;
use App\Infrastructure\Expirations\CodeIgniterExpirationPublicLinkRepository;
use App\Infrastructure\Expirations\CodeIgniterExpirationRegularizationRepository;
use App\Infrastructure\Expirations\CodeIgniterExpirationUnitOfWork;
use App\Infrastructure\Expirations\MiniMaxExpirationDocumentAnalyzer;
use App\Infrastructure\Notifications\CodeIgniterExpirationProposalNoticeContextReader;
use CodeIgniter\HTTP\RedirectResponse;
use Config\Services;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use Throwable;

/**
 * Página pública (sin login) del enlace de 72 h que llega por WhatsApp al
 * chofer: muestra sus vencimientos del digest, deja subir la foto del
 * comprobante (la IA propone los datos y el chofer los revisa) y crea una
 * regularización PENDIENTE para el responsable. El token es la credencial;
 * todo se revalida en servidor al abrir y al enviar.
 */
final class PublicExpirationDocuments extends BaseController
{
    private const MAX_FILE_BYTES = 8 * 1024 * 1024;

    /** @var array<string,string> */
    private const MIME_BY_EXTENSION = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'png' => 'image/png',
        'pdf' => 'application/pdf',
    ];

    public function show(string $token): ResponseInterface
    {
        [$link, $status] = $this->lookup($token);
        if ($link === null) {
            return $this->linkFailure(404, 'Este enlace no es válido. Revisá que lo hayas copiado completo desde el mensaje de WhatsApp.');
        }

        // Tras enviar, el enlace queda usado pero el chofer debe ver la
        // confirmación, sin ningún dato de vencimientos.
        if ((string) $this->request->getGet('enviada') === '1' && $status === ExpirationPublicLinkAccess::USED) {
            return $this->response->setBody(view('public_expirations/document', [
                'token' => $token,
                'items' => [],
                'driverFirstName' => $this->driverFirstName((int) $link['empresa_id'], (int) $link['empleado_id']),
                'submitted' => true,
                'success' => session()->getFlashdata('success'),
                'error' => session()->getFlashdata('error'),
            ]));
        }

        if ($status !== ExpirationPublicLinkAccess::VALID) {
            return $this->linkFailure(410, $this->linkStatusMessage($status));
        }

        $items = $this->visibleItems($link);

        return $this->response->setBody(view('public_expirations/document', [
            'token' => $token,
            'items' => $items,
            'driverFirstName' => $this->driverFirstName((int) $link['empresa_id'], (int) $link['empleado_id']),
            'submitted' => false,
            'success' => session()->getFlashdata('success'),
            'error' => session()->getFlashdata('error'),
        ]));
    }

    public function analyze(string $token): ResponseInterface
    {
        [$link, $status] = $this->lookup($token);
        if ($link === null || $status !== ExpirationPublicLinkAccess::VALID) {
            return $this->response->setStatusCode($link === null ? 404 : 410)->setJSON([
                'ok' => false,
                'error' => $link === null ? 'Este enlace no es válido.' : $this->linkStatusMessage($status),
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        }

        $items = $this->visibleItems($link);
        if ($items === []) {
            return $this->response->setStatusCode(422)->setJSON([
                'ok' => false,
                'error' => 'Ya no tenés vencimientos para regularizar desde este enlace.',
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        }

        $stored = null;
        try {
            [$tempPath, $mime, $extension, $originalName, $bytes] = $this->validatedUpload();

            $analysis = null;
            $analysisError = null;
            try {
                $analysis = MiniMaxExpirationDocumentAnalyzer::fromEnv()->analyze($tempPath, $mime);
            } catch (Throwable $exception) {
                // Sin IA configurada o con una falla, la carga manual sigue.
                $analysisError = 'No pudimos leer la foto automáticamente. Completá los datos a mano.';
                log_message('notice', 'No se pudo analizar el comprobante de vencimiento: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }

            $companyId = (int) $link['empresa_id'];
            $employeeId = (int) $link['empleado_id'];
            $extraction = $analysis === null
                ? ['metodo_carga' => 'MANUAL']
                : [...$analysis->toExtractionArray(), 'metodo_carga' => 'IA'];

            $selected = $this->selectedItem($items, (int) $this->request->getPost('vencimiento_id'), $analysis);
            $warnings = ExpirationProposalWarnings::fromExtraction(
                $extraction,
                $selected === null ? '' : (string) $selected['plate'],
                $selected === null ? '' : (string) $selected['type'],
            );

            $evidenceRef = null;
            $storageError = null;
            try {
                $stored = $this->storage()->store($tempPath, $companyId, $extension);
                $evidenceRef = bin2hex(random_bytes(16));
                session()->set($this->stagedSessionKey($evidenceRef), [
                    'path' => $stored->privateRelativePath,
                    'mime' => $mime,
                    'bytes' => $bytes,
                    'name' => $originalName,
                    'company_id' => $companyId,
                    'employee_id' => $employeeId,
                    'link_id' => (int) $link['id'],
                    'expires_at' => time() + 1800,
                    'extraction' => $extraction,
                ]);
            } catch (Throwable $exception) {
                $storageError = 'La foto se va a enviar junto con el formulario.';
                log_message('error', 'No se pudo dejar staged el comprobante de vencimiento: {message}', [
                    'message' => $exception->getMessage(),
                ]);
            }

            return $this->response->setJSON([
                'ok' => true,
                'aiAvailable' => $analysis !== null,
                'analysisError' => $analysisError,
                'plate' => $analysis?->plate,
                'documentTypeText' => $analysis?->documentTypeText,
                'issuedDate' => $this->dmy($analysis?->issuedDate),
                'expiresDate' => $this->dmy($analysis?->expiresDate),
                'conditionalDeadline' => $this->dmy($analysis?->conditionalDeadline),
                'documentNumber' => $analysis?->documentNumber,
                'issuer' => $analysis?->issuer,
                'result' => $analysis?->result,
                'warnings' => $warnings,
                'selectedExpirationId' => $selected === null ? null : (int) $selected['expiration_id'],
                'evidenceRef' => $evidenceRef,
                'storageReady' => $evidenceRef !== null,
                'storageError' => $storageError,
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        } catch (DomainException $exception) {
            return $this->response->setStatusCode(422)->setJSON([
                'ok' => false,
                'error' => $exception->getMessage(),
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        } catch (Throwable $exception) {
            log_message('error', 'Falló el análisis del comprobante de vencimiento: {message}', [
                'message' => $exception->getMessage(),
            ]);

            return $this->response->setStatusCode(422)->setJSON([
                'ok' => false,
                'error' => 'No pudimos procesar la foto. Sacá otra o probá con un JPG, PNG o PDF más liviano.',
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        }
    }

    public function store(string $token): ResponseInterface|RedirectResponse
    {
        [$link, $status] = $this->lookup($token);
        if ($link === null) {
            return $this->linkFailure(404, 'Este enlace no es válido. Revisá que lo hayas copiado completo desde el mensaje de WhatsApp.');
        }
        if ($status !== ExpirationPublicLinkAccess::VALID) {
            return $this->linkFailure(410, $this->linkStatusMessage($status));
        }

        $target = base_url('mantenimiento/publico/vencimientos/' . rawurlencode($token));
        $companyId = (int) $link['empresa_id'];
        $employeeId = (int) $link['empleado_id'];
        $storedNewFile = null;

        try {
            $expirationId = (int) $this->request->getPost('vencimiento_id');
            if ($expirationId <= 0) {
                throw new DomainException('Elegí qué vencimiento querés regularizar.');
            }
            $proposedExpiresAt = $this->requiredDate('fecha_vencimiento');
            $issuedAt = $this->optionalDate('fecha_emision');
            $documentNumber = $this->nullablePost('numero_documento', 100);
            $notes = $this->nullablePost('observaciones', 2000);
            if ($issuedAt !== null && $issuedAt > $proposedExpiresAt) {
                throw new DomainException('La fecha de emisión no puede ser posterior al nuevo vencimiento.');
            }

            $evidenceRef = trim((string) $this->request->getPost('evidence_ref'));
            $staged = $this->stagedEvidence($evidenceRef, $companyId, $employeeId, (int) $link['id']);

            if ($staged !== null) {
                $attachment = [
                    'path' => (string) $staged['path'],
                    'name' => (string) $staged['name'],
                    'mime' => (string) $staged['mime'],
                    'bytes' => (int) $staged['bytes'],
                ];
                $extraction = is_array($staged['extraction'] ?? null) ? $staged['extraction'] : ['metodo_carga' => 'MANUAL'];
            } else {
                [$tempPath, $mime, $extension, $originalName, $bytes] = $this->validatedUpload();
                $storedNewFile = $this->storage()->store($tempPath, $companyId, $extension);
                $attachment = [
                    'path' => $storedNewFile->privateRelativePath,
                    'name' => $originalName,
                    'mime' => $mime,
                    'bytes' => $bytes,
                ];
                $extraction = ['metodo_carga' => 'MANUAL'];
                try {
                    $analysis = MiniMaxExpirationDocumentAnalyzer::fromEnv()->analyze($tempPath, $mime);
                    $extraction = [...$analysis->toExtractionArray(), 'metodo_carga' => 'IA'];
                } catch (Throwable) {
                    // La carga manual con la foto alcanza.
                }
            }

            if ($notes !== null) {
                $extraction['observaciones_chofer'] = $notes;
            }

            $database = db_connect();
            $useCase = new SubmitExpirationProposal(
                new CodeIgniterExpirationRegularizationRepository($database),
                new CodeIgniterExpirationPublicLinkRepository($database),
                new CodeIgniterDriverExpirationDigestReader($database),
                new CodeIgniterExpirationUnitOfWork($database),
            );
            $regularizationId = $useCase->execute(
                $link,
                $expirationId,
                $proposedExpiresAt,
                $issuedAt,
                $documentNumber,
                $extraction,
                $attachment,
                new DateTimeImmutable(),
            );

            if ($staged !== null) {
                session()->remove($this->stagedSessionKey($evidenceRef));
            }
            $storedNewFile = null;

            // La propuesta ya quedó confirmada: el aviso al responsable va
            // después del commit y jamás puede hacerla retroceder.
            $this->notifyResponsiblesOfExpirationProposal($regularizationId);

            return redirect()->to($target . '?enviada=1')
                ->with('success', 'Recibimos tu propuesta. El responsable de mantenimiento la va a revisar.');
        } catch (DomainException $exception) {
            if ($storedNewFile !== null) {
                try {
                    $this->storage()->delete($storedNewFile->privateRelativePath);
                } catch (Throwable) {
                }
            }

            return redirect()->to($target)->withInput()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            log_message('error', 'Falló el envío de la propuesta de vencimiento: {message}', [
                'message' => $exception->getMessage(),
            ]);
            if ($storedNewFile !== null) {
                try {
                    $this->storage()->delete($storedNewFile->privateRelativePath);
                } catch (Throwable) {
                }
            }

            return redirect()->to($target)->withInput()->with('error', 'No pudimos guardar tu propuesta. Probá de nuevo; si sigue fallando, avisale al responsable de mantenimiento.');
        }
    }

    /**
     * Avisa por WhatsApp a los responsables de mantenimiento que el chofer
     * subió una propuesta. Va fuera de la transacción de SubmitExpirationProposal:
     * cualquier falla se loguea y el chofer igual ve su confirmación.
     */
    private function notifyResponsiblesOfExpirationProposal(int $regularizationId): void
    {
        try {
            $database = db_connect();
            /** @var ExpirationProposalResponsibleNotifier $notifier */
            $notifier = new NotifyResponsiblesOfExpirationProposal(
                new CodeIgniterExpirationProposalNoticeContextReader($database),
                Services::whatsAppNotificationDeliveryQueue(false),
                Services::whatsAppGateway(false),
                Services::globalNotificationSettingsStore(false),
                Services::notificationClock(false),
                new ExpirationProposalNoticeMessageBuilder(),
            );

            $notifier->notifyResponsiblesOfProposal(
                $regularizationId,
                base_url('mantenimiento/vencimientos'),
            );
        } catch (Throwable $exception) {
            log_message('error', 'No se pudo avisar a los responsables por la propuesta de vencimiento {regularization}: {message}', [
                'regularization' => $regularizationId,
                'message' => $exception->getMessage(),
            ]);
        }
    }

    /** @return array{0:?array<string,mixed>,1:string} link y estado (VIGENTE/EXPIRADO/REVOCADO/USADO) */
    private function lookup(string $token): array
    {
        $plain = trim($token);
        if (preg_match('/^[A-Za-z0-9_-]{20,100}$/', $plain) !== 1) {
            return [null, ExpirationPublicLinkAccess::REVOKED];
        }

        $link = (new CodeIgniterExpirationPublicLinkRepository(db_connect()))->resolveByHash(hash('sha256', $plain));
        if ($link === null) {
            return [null, ExpirationPublicLinkAccess::REVOKED];
        }

        return [$link, ExpirationPublicLinkAccess::classify($link, new DateTimeImmutable())];
    }

    private function linkStatusMessage(string $status): string
    {
        return match ($status) {
            ExpirationPublicLinkAccess::EXPIRED => 'Este enlace venció. Los enlaces para subir la foto duran 72 horas: pedí uno nuevo al responsable de mantenimiento.',
            ExpirationPublicLinkAccess::USED => 'Este enlace ya fue usado para enviar una propuesta. Si necesitás enviar otra, pedí uno nuevo al responsable de mantenimiento.',
            default => 'Este enlace ya no está vigente. Pedí uno nuevo al responsable de mantenimiento.',
        };
    }

    private function linkFailure(int $statusCode, string $message): ResponseInterface
    {
        return $this->response->setStatusCode($statusCode)->setBody(view('public_expirations/invalid', [
            'title' => 'Enlace no disponible',
            'message' => $message,
        ]));
    }

    /**
     * Vencimientos del conjunto del token (fecha de la entrega) que el chofer
     * sigue teniendo asignados hoy.
     *
     * @param array<string,mixed> $link
     * @return list<array<string,mixed>>
     */
    private function visibleItems(array $link): array
    {
        $companyId = (int) $link['empresa_id'];
        $employeeId = (int) $link['empleado_id'];
        $reader = new CodeIgniterDriverExpirationDigestReader(db_connect());
        $today = new DateTimeImmutable();

        $items = [];
        foreach ($reader->itemsForDriver($companyId, $employeeId, ExpirationPublicLinkAccess::deliveryDate($link)) as $item) {
            if ($reader->driverIsAssignedToEquipment($companyId, $employeeId, (int) $item['equipment_id'], $today)) {
                $items[] = $item;
            }
        }

        return $items;
    }

    private function driverFirstName(int $companyId, int $employeeId): ?string
    {
        $row = db_connect()->table('empleados')
            ->select('nombre')
            ->where('id', $employeeId)
            ->where('empresa_id', $companyId)
            ->get()->getRowArray();
        $name = trim((string) ($row['nombre'] ?? ''));

        return $name === '' ? null : $name;
    }

    /** @param list<array<string,mixed>> $items */
    private function selectedItem(array $items, int $requestedId, ?ExpirationDocumentAnalysis $analysis): ?array
    {
        if ($requestedId > 0) {
            foreach ($items as $item) {
                if ((int) $item['expiration_id'] === $requestedId) {
                    return $item;
                }
            }
        }

        $readPlate = $this->normalizePlate((string) ($analysis?->plate ?? ''));
        if ($readPlate !== '') {
            $matches = array_values(array_filter(
                $items,
                fn (array $item): bool => $this->normalizePlate((string) $item['plate']) === $readPlate,
            ));
            if (count($matches) === 1) {
                return $matches[0];
            }
        }

        return null;
    }

    private function normalizePlate(string $plate): string
    {
        return mb_strtoupper((string) preg_replace('/[^A-Za-z0-9]/', '', $plate));
    }

    /** @return array{0:string,1:string,2:string,3:string,4:int} temp, mime finfo, extensión, nombre original acotado, bytes */
    private function validatedUpload(): array
    {
        $file = $this->request->getFile('comprobante');
        if ($file === null) {
            throw new DomainException('La foto del comprobante es obligatoria.');
        }
        if (! $file->isValid()) {
            $message = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'La foto es demasiado grande para enviar. Sacá otra o elegí una imagen más liviana.',
                UPLOAD_ERR_PARTIAL => 'La foto llegó incompleta. Probá de nuevo.',
                UPLOAD_ERR_NO_FILE => 'La foto del comprobante es obligatoria.',
                default => 'No pudimos recibir la foto. Probá de nuevo.',
            };
            throw new DomainException($message);
        }
        if ($file->hasMoved()) {
            throw new DomainException('La foto ya no está disponible. Volvé a seleccionarla.');
        }
        $bytes = (int) $file->getSize();
        if ($bytes <= 0 || $bytes > self::MAX_FILE_BYTES) {
            throw new DomainException('La foto supera el tamaño permitido de 8 MB.');
        }

        $tempPath = $file->getTempName();
        if ($tempPath === '' || ! is_file($tempPath)) {
            throw new DomainException('No pudimos procesar la foto.');
        }

        // Tipo real por finfo, no por lo que declara el navegador.
        $finfo = finfo_open(FILEINFO_MIME_TYPE);
        $realMime = $finfo === false ? '' : strtolower((string) finfo_file($finfo, $tempPath));
        if ($finfo !== false) {
            finfo_close($finfo);
        }
        $extension = array_search($realMime, self::MIME_BY_EXTENSION, true);
        if ($extension === false || $extension === 'jpeg') {
            $extension = $extension === 'jpeg' ? 'jpg' : $extension;
        }
        if ($extension === false) {
            throw new DomainException('El archivo debe ser una foto JPG o PNG, o un PDF.');
        }

        $clientExtension = strtolower(pathinfo($file->getClientName(), PATHINFO_EXTENSION));
        if (! in_array($clientExtension, ['jpg', 'jpeg', 'png', 'pdf'], true)
            || self::MIME_BY_EXTENSION[$clientExtension] !== $realMime) {
            throw new DomainException('La extensión del archivo no coincide con su contenido. Debe ser JPG, PNG o PDF.');
        }

        $originalName = mb_substr(basename($file->getClientName()), 0, 255);

        return [$tempPath, $realMime, (string) $extension, $originalName, $bytes];
    }

    private function storage(): LocalPrivateAttachmentStorage
    {
        $privateRoot = trim((string) env('uploads.privatePath', ''));

        return new LocalPrivateAttachmentStorage(
            $privateRoot === '' ? null : rtrim($privateRoot, '\\/') . DIRECTORY_SEPARATOR . 'vencimientos',
            'vencimientos',
        );
    }

    private function stagedSessionKey(string $reference): string
    {
        return 'public_expiration_document_' . $reference;
    }

    /** @return array<string,mixed>|null */
    private function stagedEvidence(string $reference, int $companyId, int $employeeId, int $linkId): ?array
    {
        if (preg_match('/^[a-f0-9]{32}$/', $reference) !== 1) {
            return null;
        }
        $key = $this->stagedSessionKey($reference);
        $data = session()->get($key);
        if (! is_array($data)) {
            return null;
        }
        if ((int) ($data['company_id'] ?? 0) !== $companyId
            || (int) ($data['employee_id'] ?? 0) !== $employeeId
            || (int) ($data['link_id'] ?? 0) !== $linkId
            || (int) ($data['expires_at'] ?? 0) < time()) {
            session()->remove($key);

            return null;
        }

        return $data;
    }

    private function requiredDate(string $field): DateTimeImmutable
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            throw new DomainException('La nueva fecha de vencimiento es obligatoria.');
        }

        return $this->parseDate($value)
            ?? throw new DomainException('Usá día/mes/año (DD/MM/AAAA), por ejemplo 12/10/2027.');
    }

    private function optionalDate(string $field): ?DateTimeImmutable
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            return null;
        }

        return $this->parseDate($value)
            ?? throw new DomainException('Usá día/mes/año (DD/MM/AAAA), por ejemplo 12/10/2027.');
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        foreach (['!d/m/Y', '!Y-m-d'] as $format) {
            $date = DateTimeImmutable::createFromFormat($format, $value);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))) {
                $expected = ltrim($format, '!');
                if ($date->format($expected) === $value) {
                    return $date;
                }
            }
        }

        return null;
    }

    private function nullablePost(string $field, int $max): ?string
    {
        $value = trim((string) $this->request->getPost($field));
        if ($value === '') {
            return null;
        }
        if (mb_strlen($value) > $max) {
            throw new DomainException('El valor de ' . $field . ' supera el máximo permitido.');
        }

        return $value;
    }

    private function dmy(?string $isoDate): ?string
    {
        if ($isoDate === null || trim($isoDate) === '') {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $isoDate);

        return $date === false ? null : $date->format('d/m/Y');
    }
}
