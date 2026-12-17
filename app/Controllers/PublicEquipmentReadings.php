<?php

declare(strict_types=1);

namespace App\Controllers;

use App\Application\Measurement\OdometerImageAnalysis;
use App\Application\Notifications\ReadingReceiptMessageBuilder;
use App\Application\PublicEquipmentAccess\ResolvePublicEquipmentToken;
use App\Infrastructure\Identity\SessionActorContext;
use App\Infrastructure\PublicEquipmentAccess\CodeIgniterPublicEquipmentTokenRepository;
use App\Infrastructure\Measurement\MiniMaxOdometerImageAnalyzer;
use App\Infrastructure\Measurement\ReadingEvidenceStorage;
use App\Domain\Assets\SaltoKilometrico;
use App\Domain\Measurement\AiDiscrepancyPolicy;
use App\Domain\Measurement\AiDiscrepancySeverityPolicy;
use App\Domain\Measurement\AiOdometerPlausibility;
use App\Domain\Measurement\OdometroSinMillon;
use App\Domain\Measurement\ReadingEvidenceMethod;
use App\Domain\Notifications\NotifiableEvent;
use App\Domain\Notifications\NotificationSeverity;
use CodeIgniter\HTTP\RedirectResponse;
use CodeIgniter\HTTP\ResponseInterface;
use DateTimeImmutable;
use DomainException;
use Throwable;

final class PublicEquipmentReadings extends BaseController
{
    private const RATE_LIMIT = 10;
    private const RATE_WINDOW_MINUTES = 10;
    private const MAX_KM_JUMP = 5000;
    private const MAX_HOURS_JUMP = 500.0;
    private const MAX_EVIDENCE_BYTES = 8 * 1024 * 1024;
    private const INVALID_REASON_ODOMETER_NOT_VISIBLE = 'ODOMETER_NOT_VISIBLE';
    private const AI_STATUS_EVIDENCE_DOUBTFUL = 'EVIDENCIA_DUDOSA';

    public function show(string $token): string
    {
        $locale = 'ES';
        try {
            $access = $this->resolve($token);
            $equipment = $this->equipment((int) $access['empresa_id'], (int) $access['equipo_id']);
            if ($equipment === null) {
                throw new DomainException($this->tr($locale, 'invalid_access'));
            }
            $locale = $this->equipmentLocale($equipment);

            $registered = (string) $this->request->getGet('registrada') === '1';

            return view('public_equipment/reading', [
                'token' => $token,
                'equipment' => $equipment,
                'requestKey' => $registered ? '' : $this->uuid(),
                'registered' => $registered,
                'readingReceipt' => session()->getFlashdata('reading_receipt'),
                'success' => session()->getFlashdata('success'),
                'error' => session()->getFlashdata('error'),
                'largeJump' => (bool) session()->getFlashdata('large_jump'),
                'locale' => $locale,
                'labels' => $this->labels($locale),
            ]);
        } catch (Throwable $exception) {
            return view('public_equipment/invalid', [
                'locale' => $locale,
                'title' => $this->tr($locale, 'access_unavailable'),
                'message' => $exception instanceof DomainException
                    ? $exception->getMessage()
                    : $this->tr($locale, 'open_failed'),
            ]);
        }
    }

    public function analyze(string $token): ResponseInterface
    {
        $stored = null;
        $equipment = null;
        $locale = 'ES';

        try {
            $access = $this->resolve($token);
            $equipment = $this->equipment((int) $access['empresa_id'], (int) $access['equipo_id']);
            if ($equipment === null) {
                throw new DomainException($this->tr($locale, 'invalid_access'));
            }
            $locale = $this->equipmentLocale($equipment);

            [$tempPath, $mime] = $this->validatedEvidenceUpload($locale);

            // La IA no depende del almacenamiento persistente: primero analizamos
            // el archivo temporal recibido. Si luego falla el staging, el chofer
            // igual puede ver la lectura propuesta y enviar la misma foto en el POST final.
            $analysis = null;
            $analysisError = null;
            try {
                $analysis = MiniMaxOdometerImageAnalyzer::fromEnv()->analyze($tempPath, $mime);
            } catch (Throwable $exception) {
                $analysisError = $exception->getMessage();
                log_message('notice', 'No se pudo analizar evidencia de lectura: {message}', [
                    'message' => $analysisError,
                ]);
            }

            $evidenceRef = null;
            $storageError = null;
            $evidenceDoubtful = $this->isDoubtfulEvidence($analysis);
            $visibleKm = $evidenceDoubtful ? null : $analysis?->kilometers;
            $currentKm = $equipment['km_actual'] === null ? null : (int) $equipment['km_actual'];
            $kilometersReconstruidos = false;
            $reconstructedKm = null;
            if (! (new AiOdometerPlausibility())->accepts($visibleKm, $currentKm)) {
                $reconstructed = (new OdometroSinMillon($visibleKm, $currentKm))->reconstruido();
                if ($reconstructed !== null) {
                    $kilometersReconstruidos = true;
                    $reconstructedKm = $reconstructed;
                }
            }
            $detectedKm = $kilometersReconstruidos ? $reconstructedKm : $visibleKm;
            $plausibilityAccepted = (new AiOdometerPlausibility())->accepts($detectedKm, $currentKm);
            $detectedJumpImplausible = (new SaltoKilometrico($currentKm, $detectedKm))->esImplausible();
            $detectionDiscarded = ! $plausibilityAccepted || $detectedJumpImplausible;
            $discardMessage = ! $plausibilityAccepted
                ? $this->tr($locale, 'ai_lower')
                : ($detectedJumpImplausible ? $this->tr($locale, 'ai_implausible') : null);
            $legible = $evidenceDoubtful ? false : ($detectionDiscarded ? false : ($analysis?->legible ?? false));

            if ($analysis === null || $analysis->evidenceValid || $evidenceDoubtful) {
                try {
                    $stored = $this->evidenceStorage()->store(
                        $tempPath,
                        (int) $equipment['empresa_id'],
                        $mime,
                    );

                    $evidenceRef = bin2hex(random_bytes(16));
                    session()->set($this->stagedEvidenceSessionKey($evidenceRef), [
                        'path' => $stored['path'],
                        'mime' => $stored['mime'],
                        'bytes' => $stored['bytes'],
                        'company_id' => (int) $equipment['empresa_id'],
                        'equipment_id' => (int) $equipment['id'],
                        'expires_at' => time() + 1800,
                        'km_detectado_ia' => $detectedKm,
                        'km_visible_ia' => $kilometersReconstruidos ? $visibleKm : null,
                        'confianza_ia' => $analysis?->confidence,
                        'legible_ia' => $legible,
                        'observacion_ia' => $analysis?->observation,
                        'evidencia_valida_ia' => $analysis?->evidenceValid ?? true,
                        'motivo_invalido_ia' => $analysis?->invalidReason,
                        'deteccion_descartada_ia' => $detectionDiscarded,
                        'motivo_descarte_ia' => $discardMessage,
                    ]);
                } catch (Throwable $exception) {
                    $storageError = $exception->getMessage();
                    log_message('error', 'No se pudo dejar staged la evidencia de lectura: {message}', [
                        'message' => $storageError,
                    ]);
                }
            }

            return $this->response->setJSON([
                'ok' => true,
                'kilometers' => $evidenceDoubtful ? null : ($detectionDiscarded ? null : $detectedKm),
                'confidence' => $analysis?->confidence,
                'legible' => $legible,
                'observation' => $analysis?->observation,
                'evidenceValid' => $analysis?->evidenceValid ?? false,
                'invalidReason' => $analysis?->invalidReason,
                'deteccionDescartada' => $detectionDiscarded,
                'kilometrosReconstruidos' => $kilometersReconstruidos,
                'kilometrosVisibles' => $kilometersReconstruidos ? $visibleKm : null,
                'evidenceError' => $analysis !== null && ! $analysis->evidenceValid && ! $evidenceDoubtful
                    ? $this->invalidEvidenceMessage($analysis->invalidReason, $locale)
                    : null,
                'analysisError' => $analysis === null
                    ? $this->tr($locale, 'ai_unreadable')
                    : $discardMessage,
                'evidenceDoubtful' => $evidenceDoubtful,
                'aiOdometerNotFound' => $evidenceDoubtful,
                'warning' => $evidenceDoubtful
                    ? $this->tr($locale, 'ai_odometer_not_found')
                    : null,
                'evidenceRef' => $evidenceRef,
                'storageReady' => $evidenceRef !== null,
                'storageError' => $storageError,
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        } catch (Throwable $exception) {
            if ($stored !== null && $equipment !== null) {
                try {
                    $this->evidenceStorage()->delete((string) $stored['path'], (int) $equipment['empresa_id']);
                } catch (Throwable) {
                }
            }

            log_message('notice', 'No se pudo preparar evidencia de lectura: {message}', ['message' => $exception->getMessage()]);
            return $this->response->setStatusCode(422)->setJSON([
                'ok' => false,
                'error' => $exception instanceof DomainException
                    ? $exception->getMessage()
                    : $this->tr($locale, 'photo_retake'),
                'csrfToken' => csrf_token(),
                'csrfHash' => csrf_hash(),
            ]);
        }
    }

    public function evidence(int $readingId): ResponseInterface
    {
        $actor = (new \App\Infrastructure\Identity\SessionActorContext())->current();
        if ($actor === null) {
            return $this->response->setStatusCode(401);
        }

        $row = db_connect()->table('lecturas_equipo_evidencias ev')
            ->select('ev.archivo_path, ev.mime_type, ev.empresa_id')
            ->join('lecturas_equipo le', 'le.id = ev.lectura_id AND le.empresa_id = ev.empresa_id', 'inner')
            ->where('ev.lectura_id', $readingId)
            ->where('ev.empresa_id', $actor->companyId())
            ->get()
            ->getRowArray();

        if ($row === null) {
            return $this->response->setStatusCode(404);
        }

        try {
            $content = $this->evidenceStorage()->read((string) $row['archivo_path'], (int) $row['empresa_id']);
            return $this->response
                ->setHeader('Content-Type', (string) $row['mime_type'])
                ->setHeader('Cache-Control', 'private, max-age=300')
                ->setBody($content);
        } catch (Throwable $exception) {
            log_message('warning', 'No se pudo leer evidencia de lectura: {message}', ['message' => $exception->getMessage()]);
            return $this->response->setStatusCode(404);
        }
    }

    public function reviewEvidence(int $readingId): RedirectResponse
    {
        try {
            $actor = (new SessionActorContext())->current();
            if ($actor === null) {
                throw new DomainException('No existe un contexto autenticado válido.');
            }

            service('reviewReadingEvidence')->execute(
                $actor,
                $readingId,
                (string) $this->request->getPost('motivo'),
                $this->request->getPost('observacion') === null
                    ? null
                    : (string) $this->request->getPost('observacion'),
            );

            return redirect()->back()->with('success', 'Evidencia marcada como revisada.');
        } catch (DomainException $exception) {
            return redirect()->back()->withInput()->with('error', $exception->getMessage());
        } catch (Throwable $exception) {
            log_message('error', 'No se pudo revisar la evidencia de lectura {reading}: {message}', [
                'reading' => $readingId,
                'message' => $exception->getMessage(),
            ]);

            return redirect()->back()->with('error', 'No se pudo revisar la evidencia.');
        }
    }

    public function store(string $token): RedirectResponse
    {
        $target = base_url('mantenimiento/publico/equipo/' . rawurlencode($token) . '/lectura');
        $requestKey = trim((string) $this->request->getPost('request_key'));
        $locale = 'ES';
        $reconstructedKmForRetry = null;

        try {
            $access = $this->resolve($token);
            $tokenId = (int) $access['id'];
            $database = db_connect();
            $equipment = $this->equipment((int) $access['empresa_id'], (int) $access['equipo_id']);
            if ($equipment === null) {
                throw new DomainException($this->tr($locale, 'invalid_access'));
            }
            $locale = $this->equipmentLocale($equipment);
            $ipHash = hash('sha256', (string) $this->request->getIPAddress());

            if ($requestKey === '' || strlen($requestKey) > 36) {
                throw new DomainException($this->tr($locale, 'invalid_request'));
            }

            $existing = $database->table('qr_lecturas_auditoria')
                ->where('request_key', $requestKey)
                ->get()
                ->getRowArray();
            if ($existing !== null && ($existing['resultado'] ?? '') === 'ACEPTADO') {
                return redirect()->to($target . '?registrada=1')->with('success', $this->tr($locale, 'already_registered'));
            }

            $since = date('Y-m-d H:i:s', time() - (self::RATE_WINDOW_MINUTES * 60));
            $recent = $database->table('qr_lecturas_auditoria')
                ->where('token_id', $tokenId)
                ->where('ip_hash', $ipHash)
                ->where('created_at >=', $since)
                ->countAllResults();
            if ($recent >= self::RATE_LIMIT) {
                throw new DomainException($this->tr($locale, 'rate_limit'));
            }

            $evidenceRef = trim((string) $this->request->getPost('evidence_ref'));
            $stagedEvidence = $this->stagedEvidence(
                $evidenceRef,
                (int) $equipment['empresa_id'],
                (int) $equipment['id'],
            );

            $evidenceTempPath = null;
            $evidenceMime = null;
            $aiAnalysis = null;

            if ($stagedEvidence !== null) {
                $aiAnalysis = new \App\Application\Measurement\OdometerImageAnalysis(
                    isset($stagedEvidence['km_detectado_ia']) && $stagedEvidence['km_detectado_ia'] !== null
                        ? (int) $stagedEvidence['km_detectado_ia']
                        : null,
                    isset($stagedEvidence['confianza_ia']) && $stagedEvidence['confianza_ia'] !== null
                        ? (float) $stagedEvidence['confianza_ia']
                        : null,
                    (bool) ($stagedEvidence['legible_ia'] ?? false),
                    isset($stagedEvidence['observacion_ia']) && $stagedEvidence['observacion_ia'] !== null
                        ? (string) $stagedEvidence['observacion_ia']
                        : null,
                    (bool) ($stagedEvidence['evidencia_valida_ia'] ?? false),
                    isset($stagedEvidence['motivo_invalido_ia']) && $stagedEvidence['motivo_invalido_ia'] !== null
                        ? (string) $stagedEvidence['motivo_invalido_ia']
                        : null,
                );
            } else {
                [$evidenceTempPath, $evidenceMime] = $this->validatedEvidenceUpload($locale);
                try {
                    $aiAnalysis = MiniMaxOdometerImageAnalyzer::fromEnv()->analyze($evidenceTempPath, $evidenceMime);
                } catch (Throwable $exception) {
                    log_message('notice', 'IA de odómetro no disponible; se continúa con carga manual: {message}', [
                        'message' => $exception->getMessage(),
                    ]);
                }
            }

            $evidenceDoubtful = $this->isDoubtfulEvidence($aiAnalysis);
            if ($aiAnalysis !== null && ! $aiAnalysis->evidenceValid && ! $evidenceDoubtful) {
                throw new DomainException($this->invalidEvidenceMessage($aiAnalysis->invalidReason, $locale));
            }

            $kilometers = $this->nullableInt($this->request->getPost('kilometers'), $locale);
            $hours = $this->nullableHours($this->request->getPost('hours'), $locale);
            $notes = trim((string) $this->request->getPost('notes'));
            if (mb_strlen($notes) > 500) {
                throw new DomainException($this->tr($locale, 'notes_too_long'));
            }

            if ((int) $equipment['controla_km'] === 1 && $kilometers === null) {
                throw new DomainException($this->tr($locale, 'km_required'));
            }
            if ((int) $equipment['controla_horas'] === 1 && $hours === null) {
                throw new DomainException($this->tr($locale, 'hours_required'));
            }
            if ($kilometers === null && $hours === null) {
                throw new DomainException($this->tr($locale, 'reading_required'));
            }
            $currentKm = $equipment['km_actual'] === null ? null : (int) $equipment['km_actual'];
            if ($kilometers !== null && $currentKm !== null && $kilometers < $currentKm) {
                $reconstructed = (new OdometroSinMillon($kilometers, $currentKm))->reconstruido();
                if ($reconstructed !== null) {
                    $reconstructedKmForRetry = $reconstructed;
                    throw new DomainException($this->sixDigitsMessage($locale, $reconstructed));
                }
                throw new DomainException($this->tr($locale, 'km_lower'));
            }
            if ($hours !== null && $equipment['horas_actuales'] !== null && $hours < (float) $equipment['horas_actuales']) {
                throw new DomainException($this->tr($locale, 'hours_lower'));
            }

            // Un salto imposible (por ejemplo 881.135 -> 8.811.354 km) no se
            // acepta ni con la confirmación del aviso: la regla de dominio
            // SaltoKilometrico se aplica también al QR público antes de
            // insertar la lectura o tocar el odómetro del equipo.
            if ((new SaltoKilometrico($currentKm, $kilometers))->esImplausible()) {
                throw new DomainException($this->tr($locale, 'implausible_jump'));
            }

            $largeJump =
                ($kilometers !== null && $equipment['km_actual'] !== null && $kilometers - (int) $equipment['km_actual'] > self::MAX_KM_JUMP)
                || ($hours !== null && $equipment['horas_actuales'] !== null && $hours - (float) $equipment['horas_actuales'] > self::MAX_HOURS_JUMP);

            if ($largeJump && (string) $this->request->getPost('confirm_large_jump') !== '1') {
                throw new DomainException($this->tr($locale, 'large_jump'));
            }

            $duplicateSince = date('Y-m-d H:i:s', time() - 120);
            $duplicate = $database->table('lecturas_equipo')
                ->where('empresa_id', (int) $equipment['empresa_id'])
                ->where('equipo_id', (int) $equipment['id'])
                ->where('origen', 'QR_ANONIMO')
                ->where('referencia_origen', 'PUBLIC_TOKEN#' . $tokenId)
                ->where('anulada', 0)
                ->where('created_at >=', $duplicateSince);

            $kilometers === null
                ? $duplicate->where('kilometraje', null)
                : $duplicate->where('kilometraje', $kilometers);
            $hours === null
                ? $duplicate->where('horometro', null)
                : $duplicate->where('horometro', $hours);

            if ($duplicate->countAllResults() > 0) {
                return redirect()->to($target . '?registrada=1')->with('success', $this->tr($locale, 'already_registered'));
            }

            if (! $database->tableExists('lecturas_equipo_evidencias')) {
                throw new DomainException(
                    $this->normalizeLocale($locale) === 'PT'
                        ? 'A atualização de evidências ainda não foi aplicada neste ambiente. Execute as migrações antes de registrar.'
                        : 'La actualización de evidencias todavía no fue aplicada en este entorno. Ejecutá las migraciones antes de registrar.'
                );
            }

            $now = date('Y-m-d H:i:s');
            $storedEvidence = $stagedEvidence !== null
                ? [
                    'path' => (string) $stagedEvidence['path'],
                    'mime' => (string) $stagedEvidence['mime'],
                    'bytes' => (int) $stagedEvidence['bytes'],
                ]
                : $this->evidenceStorage()->store(
                    (string) $evidenceTempPath,
                    (int) $equipment['empresa_id'],
                    (string) $evidenceMime,
                );
            $database->transBegin();
            try {
                $readingInserted = $database->table('lecturas_equipo')->insert([
                    'empresa_id' => (int) $equipment['empresa_id'],
                    'sucursal_id' => (int) $equipment['sucursal_id'],
                    'equipo_id' => (int) $equipment['id'],
                    'fecha_lectura' => $now,
                    'kilometraje' => $kilometers,
                    'horometro' => $hours,
                    'origen' => 'QR_ANONIMO',
                    'referencia_origen' => 'PUBLIC_TOKEN#' . $tokenId,
                    'usuario_id' => null,
                    'observaciones' => $notes === '' ? null : $notes,
                    'anulada' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
                if ($readingInserted !== true) {
                    $dbError = $database->error();
                    log_message('error', 'Falló insert de lectura QR: {code} {message}', [
                        'code' => (string) ($dbError['code'] ?? ''),
                        'message' => (string) ($dbError['message'] ?? ''),
                    ]);
                    throw new DomainException($this->tr($locale, 'save_failed'));
                }
                $readingId = (int) $database->insertID();

                $detectedKm = $evidenceDoubtful ? null : $aiAnalysis?->kilometers;
                $confidence = $aiAnalysis?->confidence;
                $aiStatus = $evidenceDoubtful
                    ? self::AI_STATUS_EVIDENCE_DOUBTFUL
                    : ($aiAnalysis === null
                        ? 'NO_DISPONIBLE'
                        : ($aiAnalysis->legible ? 'DETECTADO' : 'NO_LEGIBLE'));
                $method = $evidenceDoubtful
                    ? ReadingEvidenceMethod::EVIDENCE_DOUBTFUL
                    : ($detectedKm === null
                        ? 'FOTO_MANUAL'
                        : ($kilometers === $detectedKm ? 'FOTO_IA_CONFIRMADA' : 'FOTO_IA_CORREGIDA'));

                $aiObservation = $aiAnalysis?->observation;
                if ($aiObservation !== null) {
                    $aiObservation = mb_substr($aiObservation, 0, 255);
                }

                $evidenceInserted = $database->table('lecturas_equipo_evidencias')->insert([
                    'empresa_id' => (int) $equipment['empresa_id'],
                    'lectura_id' => $readingId,
                    'archivo_path' => $storedEvidence['path'],
                    'mime_type' => $storedEvidence['mime'],
                    'archivo_bytes' => $storedEvidence['bytes'],
                    'km_detectado_ia' => $detectedKm,
                    'confianza_ia' => $confidence,
                    'estado_ia' => $aiStatus,
                    'km_confirmado' => $kilometers,
                    'metodo_carga' => $method,
                    'observacion_ia' => $aiObservation,
                    'created_at' => $now,
                ]);
                if ($evidenceInserted !== true) {
                    $dbError = $database->error();
                    log_message('error', 'Falló insert de evidencia de lectura: {code} {message}', [
                        'code' => (string) ($dbError['code'] ?? ''),
                        'message' => (string) ($dbError['message'] ?? ''),
                    ]);
                    throw new DomainException(
                        $this->normalizeLocale($locale) === 'PT'
                            ? 'Não foi possível salvar a evidência da leitura.'
                            : 'No se pudo guardar la evidencia de la lectura.'
                    );
                }

                $update = ['updated_at' => $now];
                if ($kilometers !== null) {
                    $update['km_actual'] = $kilometers;
                }
                if ($hours !== null) {
                    $update['horas_actuales'] = $hours;
                }
                $equipmentUpdated = $database->table('equipos')
                    ->where('id', (int) $equipment['id'])
                    ->where('empresa_id', (int) $equipment['empresa_id'])
                    ->update($update);
                if ($equipmentUpdated !== true) {
                    $dbError = $database->error();
                    log_message('error', 'Falló actualización del equipo tras lectura QR: {code} {message}', [
                        'code' => (string) ($dbError['code'] ?? ''),
                        'message' => (string) ($dbError['message'] ?? ''),
                    ]);
                    throw new DomainException($this->tr($locale, 'save_failed'));
                }

                $auditInserted = $database->table('qr_lecturas_auditoria')->insert([
                    'token_id' => $tokenId,
                    'request_key' => $requestKey,
                    'ip_hash' => $ipHash,
                    'user_agent' => mb_substr((string) $this->request->getUserAgent(), 0, 255),
                    'resultado' => 'ACEPTADO',
                    'motivo' => null,
                    'lectura_id' => $readingId,
                    'created_at' => $now,
                ]);
                if ($auditInserted !== true) {
                    $dbError = $database->error();
                    log_message('error', 'Falló auditoría aceptada de lectura QR: {code} {message}', [
                        'code' => (string) ($dbError['code'] ?? ''),
                        'message' => (string) ($dbError['message'] ?? ''),
                    ]);
                    throw new DomainException($this->tr($locale, 'save_failed'));
                }

                if (! $database->transStatus()) {
                    throw new DomainException($this->tr($locale, 'save_failed'));
                }
                $database->transCommit();
                if ($evidenceRef !== '') {
                    session()->remove($this->stagedEvidenceSessionKey($evidenceRef));
                }
            } catch (Throwable $exception) {
                $database->transRollback();
                if ($stagedEvidence === null && isset($storedEvidence['path'])) {
                    $this->evidenceStorage()->delete((string) $storedEvidence['path'], (int) $equipment['empresa_id']);
                }
                throw $exception;
            }

            if (! $evidenceDoubtful && $this->shouldAlertAiDiscrepancy($detectedKm, $kilometers, $aiAnalysis?->confidence)) {
                try {
                    $this->publishAiDiscrepancyAlert(
                        $database,
                        $equipment,
                        $readingId,
                        (int) $detectedKm,
                        (int) $kilometers,
                        (float) $aiAnalysis->confidence,
                    );
                } catch (Throwable $notificationError) {
                    // Una falla al notificar nunca debe invalidar una lectura ya persistida.
                    log_message('error', 'No se pudo alertar discrepancia IA de lectura {reading}: {message}', [
                        'reading' => $readingId,
                        'message' => $notificationError->getMessage(),
                    ]);
                }
            }

            try {
                session()->setFlashdata('reading_receipt', [
                    'code' => ReadingReceiptMessageBuilder::receiptCode($readingId),
                    'kilometers' => $kilometers,
                    'hours' => $hours,
                ]);

                service('sendReadingReceipt')->execute(
                    (int) $equipment['empresa_id'],
                    (int) $equipment['id'],
                    $readingId,
                );
            } catch (Throwable $receiptError) {
                // El acuse es best-effort: la lectura ya está confirmada.
                log_message('error', 'No se pudo disparar el acuse de lectura {reading}: {message}', [
                    'reading' => $readingId,
                    'message' => $receiptError->getMessage(),
                ]);
            }

            return redirect()->to($target . '?registrada=1')->with('success', $this->tr($locale, 'success'));
        } catch (Throwable $exception) {
            if (! $exception instanceof DomainException) {
                log_message('error', 'Falló lectura QR anónima: {message}', ['message' => $exception->getMessage()]);
            }

            if ($requestKey !== '') {
                $this->auditRejected($token, $requestKey, $exception->getMessage());
            }

            $redirect = redirect()->to($target)->withInput()->with(
                'error',
                $exception instanceof DomainException ? $exception->getMessage() : $this->tr($locale, 'register_failed'),
            );
            if ($reconstructedKmForRetry !== null) {
                $oldPost = $this->request->getPost();
                $oldPost['kilometers'] = (string) $reconstructedKmForRetry;
                session()->setFlashdata('_ci_old_input', [
                    'get' => $this->request->getGet(),
                    'post' => $oldPost,
                ]);
            }
            if ($exception instanceof DomainException && $exception->getMessage() === $this->tr($locale, 'large_jump')) {
                $redirect->with('large_jump', true);
            }
            return $redirect;
        }
    }

    private function shouldAlertAiDiscrepancy(?int $detectedKm, ?int $confirmedKm, ?float $confidence): bool
    {
        return (new AiDiscrepancyPolicy())->needsReview($detectedKm, $confirmedKm, $confidence);
    }

    /** @return list<int> */
    private function userIdsByRole(\CodeIgniter\Database\BaseConnection $database, int $companyId, string $roleName): array
    {
        $rows = $database->table('usuarios u')
            ->select('DISTINCT u.id', false)
            ->join('usuario_roles ur', 'ur.usuario_id = u.id', 'inner')
            ->join('roles r', 'r.id = ur.rol_id', 'inner')
            ->where('u.empresa_id', $companyId)
            ->where('u.activo', 1)
            ->where('u.deleted_at', null)
            ->where('r.nombre', $roleName)
            ->get()
            ->getResultArray();

        return array_values(array_filter(
            array_map(static fn (array $row): int => (int) ($row['id'] ?? 0), $rows),
            static fn (int $id): bool => $id > 0,
        ));
    }

    /** @param array<string,mixed> $equipment */
    private function publishAiDiscrepancyAlert(
        \CodeIgniter\Database\BaseConnection $database,
        array $equipment,
        int $readingId,
        int $detectedKm,
        int $confirmedKm,
        float $confidence,
    ): void {
        $responsables = $this->userIdsByRole($database, (int) $equipment['empresa_id'], 'Responsable de mantenimiento');
        $administradores = $this->userIdsByRole($database, (int) $equipment['empresa_id'], 'Administrador');
        $equipmentCount = service('aiDiscrepancyMetrics')->equipmentCount((int) $equipment['empresa_id'], (int) $equipment['id'], 30);
        $companyCount = service('aiDiscrepancyMetrics')->companyCount((int) $equipment['empresa_id'], 7);
        $critical = (new AiDiscrepancySeverityPolicy())->isCritical($equipmentCount, $companyCount);
        $recipientIds = $critical
            ? array_values(array_unique(array_merge($responsables, $administradores)))
            : ($responsables !== [] ? $responsables : $administradores);
        if ($recipientIds === []) {
            log_message('warning', 'Lectura {reading} con discrepancia IA sin destinatario configurado.', [
                'reading' => $readingId,
            ]);
            return;
        }

        $difference = abs($detectedKm - $confirmedKm);
        $equipmentCode = trim((string) ($equipment['codigo'] ?? 'Equipo'));
        $confidencePercent = (int) round($confidence * 100);

        \Config\Services::publishNotifiableEvent(false)->publish(new NotifiableEvent(
            (int) $equipment['empresa_id'],
            (int) $equipment['sucursal_id'],
            'lectura.discrepancia_ia',
            $critical ? NotificationSeverity::CRITICAL : NotificationSeverity::WARNING,
            'Revisar lectura: ' . $equipmentCode,
            'La IA detectó ' . number_format($detectedKm, 0, ',', '.') . ' km (' . $confidencePercent
                . '% de confianza), pero se confirmaron ' . number_format($confirmedKm, 0, ',', '.')
                . ' km. Diferencia: ' . number_format($difference, 0, ',', '.') . ' km.'
                . ' Reincidencia: ' . $equipmentCount . ' en 30 días en el equipo; '
                . $companyCount . ' en 7 días en la empresa.',
            'lectura_equipo',
            (string) $readingId,
            'lectura_discrepancia_ia:lectura:' . $readingId,
            (string) parse_url(base_url('mantenimiento/lecturas/' . $readingId . '/evidencia'), PHP_URL_PATH),
            new DateTimeImmutable(),
            $recipientIds,
        ));
    }

    private function auditRejected(string $token, string $requestKey, string $reason): void
    {
        try {
            $access = $this->resolve($token);
            $db = db_connect();
            if ($db->table('qr_lecturas_auditoria')->where('request_key', $requestKey)->countAllResults() > 0) {
                return;
            }
            $db->table('qr_lecturas_auditoria')->insert([
                'token_id' => (int) $access['id'],
                'request_key' => $requestKey,
                'ip_hash' => hash('sha256', (string) $this->request->getIPAddress()),
                'user_agent' => mb_substr((string) $this->request->getUserAgent(), 0, 255),
                'resultado' => 'RECHAZADO',
                'motivo' => mb_substr($reason, 0, 255),
                'lectura_id' => null,
                'created_at' => date('Y-m-d H:i:s'),
            ]);
        } catch (Throwable) {
            // La auditoría no debe convertir un error de usuario en un error 500.
        }
    }

    /** @return array<string,mixed> */
    private function resolve(string $token): array
    {
        return (new ResolvePublicEquipmentToken(
            new CodeIgniterPublicEquipmentTokenRepository(db_connect()),
        ))->execute($token);
    }

    /** @return array<string,mixed>|null */
    private function equipment(int $companyId, int $equipmentId): ?array
    {
        return db_connect()->table('equipos e')
            ->select('e.id, e.empresa_id, e.sucursal_id, e.codigo, e.patente, e.km_actual, e.horas_actuales, e.estado')
            ->select('te.nombre tipo_nombre, te.controla_km, te.controla_horas')
            ->select('co.idioma_notificaciones empresa_idioma_notificaciones')
            ->select('s.idioma_notificaciones sucursal_idioma_notificaciones')
            ->join('tipos_equipo te', 'te.id = e.tipo_equipo_id', 'inner')
            ->join('sucursales s', 's.id = e.sucursal_id AND s.empresa_id = e.empresa_id', 'inner')
            ->join('empresas co', 'co.id = e.empresa_id', 'inner')
            ->where('e.id', $equipmentId)
            ->where('e.empresa_id', $companyId)
            ->where('e.estado', 'ACTIVO')
            ->where('e.deleted_at', null)
            ->get()
            ->getRowArray();
    }

    /** @return array<string,mixed>|null */
    private function stagedEvidence(string $reference, int $companyId, int $equipmentId): ?array
    {
        if (! preg_match('/^[a-f0-9]{32}$/', $reference)) {
            return null;
        }

        $key = $this->stagedEvidenceSessionKey($reference);
        $data = session()->get($key);
        if (! is_array($data)) {
            return null;
        }

        if ((int) ($data['company_id'] ?? 0) !== $companyId
            || (int) ($data['equipment_id'] ?? 0) !== $equipmentId
            || (int) ($data['expires_at'] ?? 0) < time()) {
            if (isset($data['path'])) {
                try {
                    $this->evidenceStorage()->delete((string) $data['path'], $companyId);
                } catch (Throwable) {
                }
            }
            session()->remove($key);
            return null;
        }

        return $data;
    }

    private function stagedEvidenceSessionKey(string $reference): string
    {
        return 'public_reading_evidence_' . $reference;
    }

    /** @return array{0:string,1:string} */
    private function validatedEvidenceUpload(string $locale): array
    {
        $file = $this->request->getFile('evidence_photo');
        if ($file === null) {
            throw new DomainException($this->tr($locale, 'photo_required'));
        }
        if (! $file->isValid()) {
            $key = match ($file->getError()) {
                UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => 'photo_too_big_upload',
                UPLOAD_ERR_PARTIAL => 'photo_partial',
                UPLOAD_ERR_NO_FILE => 'photo_required',
                default => 'photo_not_received',
            };
            throw new DomainException($this->tr($locale, $key));
        }
        if ($file->hasMoved()) {
            throw new DomainException($this->tr($locale, 'photo_moved'));
        }
        if ($file->getSize() <= 0 || $file->getSize() > self::MAX_EVIDENCE_BYTES) {
            throw new DomainException($this->tr($locale, 'photo_size'));
        }

        $mime = strtolower((string) $file->getMimeType());
        if (! in_array($mime, ['image/jpeg', 'image/png'], true)) {
            throw new DomainException($this->tr($locale, 'photo_type'));
        }

        $tempPath = $file->getTempName();
        if ($tempPath === '' || ! is_file($tempPath)) {
            throw new DomainException($this->tr($locale, 'photo_unprocessable'));
        }

        return [$tempPath, $mime];
    }

    private function evidenceStorage(): ReadingEvidenceStorage
    {
        // Preferir una raíz específica para evidencias. Si no existe, derivarla
        // como hermana del storage privado ya probado de adjuntos, sin sondear
        // rutas externas que puedan disparar open_basedir en Ferozo.
        $configured = trim((string) env('uploads.readingEvidencePath', ''));
        if ($configured !== '') {
            return new ReadingEvidenceStorage($configured);
        }

        $privateRoot = rtrim(trim((string) env('uploads.privatePath', '')), '\\/');
        if ($privateRoot !== '') {
            return new ReadingEvidenceStorage(
                dirname($privateRoot) . DIRECTORY_SEPARATOR . 'lecturas',
            );
        }

        return new ReadingEvidenceStorage();
    }

    private function isDoubtfulEvidence(?OdometerImageAnalysis $analysis): bool
    {
        return $analysis !== null
            && ! $analysis->evidenceValid
            && strtoupper(trim((string) $analysis->invalidReason)) === self::INVALID_REASON_ODOMETER_NOT_VISIBLE;
    }

    private function invalidEvidenceMessage(?string $reason, string $locale): string
    {
        $pt = [
            'NOT_DASHBOARD' => 'A foto não parece mostrar o painel ou hodômetro do veículo. Tire outra foto do hodômetro.',
            'ODOMETER_NOT_VISIBLE' => 'O painel aparece, mas o hodômetro total não está visível. Tire outra foto mostrando a quilometragem.',
            'TRIP_ONLY' => 'A foto mostra apenas a viagem parcial (Trip). Precisamos do hodômetro total.',
            'TOO_BLURRY' => 'A foto está muito desfocada, escura ou com reflexos para servir como evidência. Tire outra foto.',
            'OTHER' => 'A foto não serve como evidência válida do hodômetro. Tire outra foto mostrando claramente a quilometragem.',
        ];
        $es = [
            'NOT_DASHBOARD' => 'La foto no parece mostrar el tablero u odómetro del vehículo. Sacá otra foto del odómetro.',
            'ODOMETER_NOT_VISIBLE' => 'Se ve el tablero, pero no el odómetro total. Sacá otra foto donde se vea el kilometraje.',
            'TRIP_ONLY' => 'La foto muestra solamente el viaje parcial (Trip). Necesitamos el odómetro total.',
            'TOO_BLURRY' => 'La foto está demasiado borrosa, oscura o con reflejos para servir como evidencia. Sacá otra foto.',
            'OTHER' => 'La foto no sirve como evidencia válida del odómetro. Sacá otra foto donde se vea claramente el kilometraje.',
        ];
        $catalog = $this->normalizeLocale($locale) === 'PT' ? $pt : $es;
        $key = strtoupper(trim((string) $reason));
        return $catalog[$key] ?? $catalog['OTHER'];
    }

    private function nullableInt(mixed $value, string $locale): ?int
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }
        if (filter_var($value, FILTER_VALIDATE_INT) === false || (int) $value < 0) {
            throw new DomainException($this->tr($locale, 'invalid_km'));
        }
        return (int) $value;
    }

    private function nullableHours(mixed $value, string $locale): ?float
    {
        $value = str_replace(',', '.', trim((string) $value));
        if ($value === '') {
            return null;
        }
        if (! is_numeric($value) || (float) $value < 0) {
            throw new DomainException($this->tr($locale, 'invalid_hours'));
        }
        return round((float) $value, 1);
    }

    /** @param array<string,mixed> $equipment */
    private function equipmentLocale(array $equipment): string
    {
        $branchLocale = trim((string) ($equipment['sucursal_idioma_notificaciones'] ?? ''));
        if ($branchLocale !== '') {
            return $this->normalizeLocale($branchLocale);
        }

        return $this->normalizeLocale((string) ($equipment['empresa_idioma_notificaciones'] ?? 'ES'));
    }

    private function normalizeLocale(string $locale): string
    {
        return strtoupper(trim($locale)) === 'PT' ? 'PT' : 'ES';
    }

    /** @return array<string,string> */
    private function labels(string $locale): array
    {
        $locale = $this->normalizeLocale($locale);

        if ($locale === 'PT') {
            return [
                'title' => 'Registrar leitura',
                'last_km' => 'Última quilometragem',
                'last_hours' => 'Último horímetro',
                'current_km' => 'Quantos quilômetros o painel mostra agora?',
                'current_km_help' => 'Exemplo: se o painel mostra 494497, digite 494497.',
                'photo' => 'Foto obrigatória do painel',
                'photo_help' => 'Tire uma foto nítida mostrando o hodômetro. A foto ficará salva como evidência.',
                'analyze' => 'Ler quilometragem com IA',
                'analyzing' => 'Analisando foto...',
                'current_hours' => 'Horas atuais',
                'notes' => 'Observação (opcional)',
                'confirm_jump' => 'Confirmo que revisei o valor e ele está correto.',
                'submit' => 'Registrar leitura',
            'saving' => 'Salvando...',
            'registered_title' => 'Leitura registrada',
            'registered_help' => 'A leitura foi salva corretamente. Você já pode fechar esta janela.',
            'receipt_km' => 'Quilometragem registrada',
            'receipt_hours' => 'Horímetro registrado',
            'receipt_code' => 'Comprovante',
            'receipt_help' => 'Guarde este comprovante.',
            'evidence_ready' => 'Foto salva como evidência ✓',
            'evidence_preview_alt' => 'Pré-visualização da evidência',
            'evidence_kept' => 'A foto já foi salva. Você pode registrar a leitura sem selecioná-la novamente.',
            'preparing' => 'Preparando foto...',
            'photo_failed' => 'Não conseguimos processar a foto.',
            'not_readable' => 'Não conseguimos ler o hodômetro automaticamente. Você pode digitar o valor manualmente.',
            'photo_sent_on_submit' => 'A foto será enviada ao registrar a leitura.',
            'ai_detected' => 'A IA detectou {km} km{confidence}. Revise o valor e corrija se necessário.',
            'ai_reconstructed' => 'O painel mostra {visible}. Como o equipamento já passou do milhão, propusemos {km} km. Revise antes de enviar.',
            'ai_confidence' => ' · confiança {percent}%',
            'number_locale' => 'pt-BR',
            'photo_saved_on_submit' => 'A foto será salva junto com a leitura ao registrar.',
            'retake_before_submit' => 'Selecione ou tire uma foto novamente antes de registrar.',
            'photo_required_submit' => 'Selecione ou tire uma foto antes de registrar.',
            'ai_odometer_not_found' => 'Não conseguimos encontrar a quilometragem na foto. Digite o valor manualmente: a foto fica guardada para que a revisem.',
            ];
        }

        return [
            'title' => 'Registrar lectura',
            'last_km' => 'Último kilometraje',
            'last_hours' => 'Último horómetro',
            'current_km' => '¿Cuántos kilómetros marca ahora el tablero?',
            'current_km_help' => 'Ejemplo: si el tablero muestra 494497, escribí 494497.',
            'photo' => 'Foto obligatoria del tablero',
            'photo_help' => 'Sacá una foto nítida donde se vea el odómetro. La foto quedará guardada como evidencia.',
            'analyze' => 'Leer kilometraje con IA',
            'analyzing' => 'Analizando foto...',
            'current_hours' => 'Horas actuales',
            'notes' => 'Observación (opcional)',
            'confirm_jump' => 'Confirmo que revisé el valor y es correcto.',
            'submit' => 'Registrar lectura',
            'saving' => 'Guardando...',
            'registered_title' => 'Lectura registrada',
            'registered_help' => 'La lectura quedó guardada correctamente. Ya podés cerrar esta ventana.',
            'receipt_km' => 'Kilometraje registrado',
            'receipt_hours' => 'Horómetro registrado',
            'receipt_code' => 'Comprobante',
            'receipt_help' => 'Guardá este comprobante.',
            'evidence_ready' => 'Foto guardada como evidencia ✓',
            'evidence_preview_alt' => 'Vista previa de la evidencia',
            'evidence_kept' => 'La foto ya quedó guardada. Podés registrar la lectura sin volver a seleccionarla.',
            'preparing' => 'Preparando foto...',
            'photo_failed' => 'No pudimos procesar la foto.',
            'not_readable' => 'No pudimos leer automáticamente el odómetro. Podés escribir el valor manualmente.',
            'photo_sent_on_submit' => 'La foto se enviará al registrar la lectura.',
            'ai_detected' => 'IA detectó {km} km{confidence}. Revisá el valor y corregilo si hace falta.',
            'ai_reconstructed' => 'El tablero muestra {visible}. Como el equipo ya pasó el millón, propusimos {km} km. Revisalo antes de enviar.',
            'ai_confidence' => ' · confianza {percent}%',
            'number_locale' => 'es-AR',
            'photo_saved_on_submit' => 'La foto se guardará junto con la lectura al registrar.',
            'retake_before_submit' => 'Volvé a seleccionar o tomar una foto antes de registrar.',
            'photo_required_submit' => 'Seleccioná o sacá una foto antes de registrar.',
            'ai_odometer_not_found' => 'No pudimos encontrar el kilometraje en la foto. Escribilo a mano: la foto queda guardada para que la revisen.',
        ];
    }

    private function sixDigitsMessage(string $locale, int $reconstructed): string
    {
        return str_replace(
            '{km}',
            number_format($reconstructed, 0, ',', '.'),
            $this->tr($locale, 'km_six_digits'),
        );
    }

    private function tr(string $locale, string $key): string
    {
        $pt = [
            'invalid_access' => 'O acesso público não é válido ou não está mais disponível.',
            'access_unavailable' => 'Acesso indisponível',
            'open_failed' => 'Não foi possível abrir o acesso público.',
            'invalid_request' => 'A solicitação não é válida. Abra novamente o link do equipamento.',
            'already_registered' => 'A leitura já havia sido registrada.',
            'rate_limit' => 'O limite temporário de tentativas foi atingido. Tente novamente mais tarde.',
            'notes_too_long' => 'A observação não pode exceder 500 caracteres.',
            'km_required' => 'Informe a quilometragem atual.',
            'hours_required' => 'Informe as horas atuais.',
            'reading_required' => 'Informe uma leitura.',
            'km_lower' => 'A leitura não pode ser menor que a quilometragem atual.',
            'km_six_digits' => 'O painel mostra apenas 6 dígitos. O equipamento já passou do milhão: são {km} km? Revise o valor e envie novamente.',
            'hours_lower' => 'A leitura não pode ser menor que o horímetro atual.',
            'large_jump' => 'A leitura apresenta uma variação incomumente grande. Confirme o valor antes de salvar.',
            'implausible_jump' => 'A leitura tem um salto de quilometragem impossível. Confira o valor no painel e digite novamente.',
            'save_failed' => 'Não foi possível salvar a leitura.',
            'success' => 'Leitura registrada com sucesso. Obrigado.',
            'register_failed' => 'Não foi possível registrar a leitura.',
            'invalid_km' => 'A quilometragem não é válida.',
            'invalid_hours' => 'O horímetro não é válido.',
            'ai_lower' => 'A IA leu um valor menor que a quilometragem atual. Digite a quilometragem manualmente.',
            'ai_implausible' => 'A IA leu um valor com um salto de quilometragem impossível. Digite a quilometragem manualmente.',
            'ai_unreadable' => 'Não conseguimos ler o hodômetro automaticamente. Você pode informar a quilometragem manualmente.',
            'ai_odometer_not_found' => 'Não conseguimos encontrar a quilometragem na foto. Digite o valor manualmente: a foto fica guardada para que a revisem.',
            'photo_retake' => 'Não conseguimos processar a foto. Tire outra.',
            'photo_required' => 'A foto do painel é obrigatória.',
            'photo_too_big_upload' => 'A foto é grande demais para enviar. Tire outra ou escolha uma imagem mais leve.',
            'photo_partial' => 'A foto foi enviada de forma incompleta. Tente novamente.',
            'photo_not_received' => 'Não foi possível receber a foto do painel. Tente novamente.',
            'photo_moved' => 'A foto do painel não está mais disponível. Selecione-a novamente.',
            'photo_size' => 'A foto do painel excede o tamanho permitido de 8 MB.',
            'photo_type' => 'A evidência deve ser uma foto JPG ou PNG.',
            'photo_unprocessable' => 'Não foi possível processar a foto do painel.',
        ];
        $es = [
            'invalid_access' => 'El acceso público no es válido o dejó de estar vigente.',
            'access_unavailable' => 'Acceso no disponible',
            'open_failed' => 'No se pudo abrir el acceso público.',
            'invalid_request' => 'La solicitud no es válida. Volvé a abrir el enlace del equipo.',
            'already_registered' => 'La lectura ya había sido registrada.',
            'rate_limit' => 'Se alcanzó el límite temporal de intentos. Probá nuevamente más tarde.',
            'notes_too_long' => 'La observación no puede superar 500 caracteres.',
            'km_required' => 'Ingresá los kilómetros actuales.',
            'hours_required' => 'Ingresá las horas actuales.',
            'reading_required' => 'Ingresá una lectura.',
            'km_lower' => 'La lectura no puede ser menor que el kilometraje actual.',
            'km_six_digits' => 'El tablero muestra solo 6 dígitos. El equipo ya pasó el millón: ¿son {km} km? Revisá el valor y volvé a enviar.',
            'hours_lower' => 'La lectura no puede ser menor que el horómetro actual.',
            'large_jump' => 'La lectura tiene un salto inusualmente grande. Confirmá el valor antes de guardarlo.',
            'implausible_jump' => 'La lectura tiene un salto de kilometraje imposible. Revisá el valor en el tablero y volvé a ingresarlo.',
            'save_failed' => 'No se pudo guardar la lectura.',
            'success' => 'Lectura registrada correctamente. Gracias.',
            'register_failed' => 'No se pudo registrar la lectura.',
            'invalid_km' => 'El kilometraje no es válido.',
            'invalid_hours' => 'El horómetro no es válido.',
            'ai_lower' => 'La IA leyó un valor menor al kilometraje actual. Ingresá el kilometraje manualmente.',
            'ai_implausible' => 'La IA leyó un valor con un salto de kilometraje imposible. Ingresá el kilometraje manualmente.',
            'ai_unreadable' => 'No pudimos leer automáticamente el odómetro. Podés ingresar el kilometraje manualmente.',
            'ai_odometer_not_found' => 'No pudimos encontrar el kilometraje en la foto. Escribilo a mano: la foto queda guardada para que la revisen.',
            'photo_retake' => 'No pudimos procesar la foto. Volvé a tomarla.',
            'photo_required' => 'La foto del tablero es obligatoria.',
            'photo_too_big_upload' => 'La foto es demasiado grande para subirla. Volvé a tomarla o elegí una imagen más liviana.',
            'photo_partial' => 'La foto se subió de forma incompleta. Volvé a intentarlo.',
            'photo_not_received' => 'No se pudo recibir la foto del tablero. Volvé a intentarlo.',
            'photo_moved' => 'La foto del tablero ya no está disponible. Volvé a seleccionarla.',
            'photo_size' => 'La foto del tablero supera el tamaño permitido de 8 MB.',
            'photo_type' => 'La evidencia debe ser una foto JPG o PNG.',
            'photo_unprocessable' => 'No se pudo procesar la foto del tablero.',
        ];

        $catalog = $this->normalizeLocale($locale) === 'PT' ? $pt : $es;
        return $catalog[$key] ?? $key;
    }

    private function uuid(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }
}
