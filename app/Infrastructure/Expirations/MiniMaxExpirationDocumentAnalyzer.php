<?php

declare(strict_types=1);

namespace App\Infrastructure\Expirations;

use App\Application\Expirations\Port\ExpirationDocumentAnalysis;
use App\Application\Expirations\Port\ExpirationDocumentAnalyzer;
use DateTimeImmutable;
use RuntimeException;

/**
 * Extracción del comprobante de vencimiento vía MiniMax, siguiendo el patrón
 * de MiniMaxWorkOrderDocumentAnalyzer: JPG/PNG directos, PDF solo primera
 * página vía Imagick, JSON estricto sin bloques de razonamiento.
 */
final class MiniMaxExpirationDocumentAnalyzer implements ExpirationDocumentAnalyzer
{
    public function __construct(
        private readonly string $apiKey,
        private readonly string $model = 'MiniMax-M3',
        private readonly string $endpoint = 'https://api.minimax.io/v1/chat/completions',
        private readonly int $timeoutSeconds = 60,
    ) {
    }

    public static function fromEnv(): self
    {
        $apiKey = trim((string) (env('ai.apiKey') ?: env('MINIMAX_API_KEY')));

        return new self(
            $apiKey,
            trim((string) (env('ai.documentModel') ?: env('ai.model') ?: 'MiniMax-M3')),
            rtrim(trim((string) (env('ai.documentVisionUrl') ?: 'https://api.minimax.io/v1/chat/completions')), '/'),
            max(10, (int) (env('ai.documentTimeoutSeconds') ?: 60)),
        );
    }

    public function analyze(string $absolutePath, string $mimeType): ExpirationDocumentAnalysis
    {
        if (trim($this->apiKey) === '') {
            throw new RuntimeException('Falta configurar la API key de MiniMax.');
        }
        if (! is_file($absolutePath)) {
            throw new RuntimeException('El documento a analizar no existe.');
        }

        [$imagePath, $imageMime, $cleanup] = $this->prepareImage($absolutePath, strtolower($mimeType));
        try {
            $bytes = file_get_contents($imagePath);
            if ($bytes === false) {
                throw new RuntimeException('No se pudo leer el documento para analizarlo.');
            }

            $payload = [
                'model' => $this->model,
                'temperature' => 0.1,
                'messages' => [[
                    'role' => 'user',
                    'content' => [
                        ['type' => 'text', 'text' => $this->prompt()],
                        ['type' => 'image_url', 'image_url' => ['url' => 'data:' . $imageMime . ';base64,' . base64_encode($bytes)]],
                    ],
                ]],
            ];
            $response = $this->post($payload);
            $content = $response['choices'][0]['message']['content'] ?? null;
            if (! is_string($content) || trim($content) === '') {
                throw new RuntimeException('MiniMax no devolvió contenido analizable.');
            }

            return $this->hydrate($this->decodeJson($content));
        } finally {
            if ($cleanup && is_file($imagePath)) {
                @unlink($imagePath);
            }
        }
    }

    /** @return array{0:string,1:string,2:bool} */
    private function prepareImage(string $path, string $mime): array
    {
        if ($mime === 'image/jpeg' || $mime === 'image/png') {
            return [$path, $mime, false];
        }
        if ($mime !== 'application/pdf') {
            throw new RuntimeException('El formato del documento no puede analizarse con MiniMax.');
        }
        if (! extension_loaded('imagick')) {
            throw new RuntimeException('Para analizar PDF es necesaria la extensión Imagick; JPG/PNG funcionan sin ella.');
        }

        $target = tempnam(sys_get_temp_dir(), 'expdoc_');
        if ($target === false) {
            throw new RuntimeException('No se pudo preparar el PDF para análisis.');
        }
        @unlink($target);
        $target .= '.png';
        $imagick = new \Imagick();
        $imagick->setResolution(160, 160);
        $imagick->readImage($path . '[0]');
        $imagick->setImageFormat('png');
        $imagick->writeImage($target);
        $imagick->clear();
        $imagick->destroy();

        return [$target, 'image/png', true];
    }

    /** @param array<string,mixed> $payload @return array<string,mixed> */
    private function post(array $payload): array
    {
        $curl = curl_init($this->endpoint);
        if ($curl === false) {
            throw new RuntimeException('No se pudo inicializar la conexión con MiniMax.');
        }
        curl_setopt_array($curl, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_TIMEOUT => $this->timeoutSeconds,
            CURLOPT_HTTPHEADER => ['Authorization: Bearer ' . $this->apiKey, 'Content-Type: application/json'],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
        ]);
        $body = curl_exec($curl);
        $status = (int) curl_getinfo($curl, CURLINFO_HTTP_CODE);
        $error = curl_error($curl);
        curl_close($curl);
        if (! is_string($body) || $status < 200 || $status >= 300) {
            throw new RuntimeException('MiniMax rechazó el análisis' . ($error !== '' ? ': ' . $error : ' (HTTP ' . $status . ')') . '.');
        }
        $decoded = json_decode($body, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('MiniMax devolvió una respuesta inválida.');
        }

        return $decoded;
    }

    /** @return array<string,mixed> */
    private function decodeJson(string $content): array
    {
        $content = trim($content);
        $content = preg_replace('/<think\b[^>]*>.*?<\/think>/is', '', $content) ?? $content;
        $content = trim($content);
        $content = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', $content) ?? $content;
        $decoded = json_decode($content, true, 512, JSON_THROW_ON_ERROR);
        if (! is_array($decoded)) {
            throw new RuntimeException('La salida estructurada de MiniMax no es válida.');
        }

        return $decoded;
    }

    /** @param array<string,mixed> $data */
    private function hydrate(array $data): ExpirationDocumentAnalysis
    {
        $confidence = is_array($data['confianza'] ?? null) ? $data['confianza'] : [];

        return new ExpirationDocumentAnalysis(
            plate: $this->nullableString($data['patente'] ?? null, 20),
            documentTypeText: $this->nullableString($data['tipo_documento_texto'] ?? null, 120),
            issuedDate: $this->parseDate($data['fecha_emision'] ?? null),
            expiresDate: $this->parseDate($data['fecha_vencimiento_principal'] ?? null),
            conditionalDeadline: $this->parseDate($data['plazo_condicional'] ?? null),
            documentNumber: $this->nullableString($data['numero_documento'] ?? null, 100),
            issuer: $this->nullableString($data['ente_emisor'] ?? null, 150),
            result: $this->nullableString($data['resultado_observaciones'] ?? null, 500),
            sourceLanguage: $this->normalizeLanguage($data['idioma_fuente'] ?? null),
            confidences: array_map(
                static fn ($value): float => max(0.0, min(1.0, (float) $value)),
                array_filter($confidence, 'is_numeric'),
            ),
        );
    }

    private function nullableString(mixed $value, int $max): ?string
    {
        $value = trim((string) $value);
        if ($value === '') {
            return null;
        }

        return mb_substr($value, 0, $max);
    }

    /** Acepta DD/MM/AAAA o YYYY-MM-DD tal cual vienen; si no parsea, null (no se inventa). */
    private function parseDate(mixed $value): ?string
    {
        $text = trim((string) $value);
        if ($text === '') {
            return null;
        }
        foreach (['!d/m/Y' => 'd/m/Y', '!Y-m-d' => 'Y-m-d'] as $format => $expected) {
            $date = DateTimeImmutable::createFromFormat($format, $text);
            $errors = DateTimeImmutable::getLastErrors();
            if ($date !== false
                && ($errors === false || ($errors['warning_count'] === 0 && $errors['error_count'] === 0))
                && $date->format($expected) === $text) {
                return $date->format('Y-m-d');
            }
        }

        return null;
    }

    private function normalizeLanguage(mixed $value): ?string
    {
        $language = strtolower(trim((string) $value));
        if ($language === '') {
            return null;
        }
        if (str_starts_with($language, 'es') || in_array($language, ['spanish', 'español', 'espanol'], true)) {
            return 'es';
        }
        if (str_starts_with($language, 'pt') || in_array($language, ['portuguese', 'português', 'portugues'], true)) {
            return 'pt';
        }

        return substr($language, 0, 10);
    }

    private function prompt(): string
    {
        return <<<'PROMPT'
Analizá la foto o imagen de este comprobante de vencimiento de un equipo (VTV/RTO/ITV, póliza de seguro, CRVL, SENASA u otro). Respondé EXCLUSIVAMENTE JSON válido, sin markdown ni comentarios. No inventes datos que no estén visibles: si un dato no se lee, devolvé null. La confianza debe ser 0..1 por campo. Preservá identificadores tal cual aparecen (patente/dominio, número de documento, ente emisor): no los traduzcas ni los reformatees.

FECHAS: devolvé las fechas en formato DD/MM/AAAA tal como figuran en el documento. Si el documento trae DOS fechas —por ejemplo el vencimiento del campo principal y un plazo al pie o "válido hasta" condicional (como en constancias de RTO donde figura una fecha de vencimiento y, al pie, un plazo de circulación)— extraé AMBAS: la principal en fecha_vencimiento_principal y la del pie en plazo_condicional. No elijas una en silencio.

Schema exacto:
{"idioma_fuente":string|null,"patente":string|null,"tipo_documento_texto":string|null,"fecha_emision":"DD/MM/AAAA"|null,"fecha_vencimiento_principal":"DD/MM/AAAA"|null,"plazo_condicional":"DD/MM/AAAA"|null,"numero_documento":string|null,"ente_emisor":string|null,"resultado_observaciones":string|null,"confianza":{"patente":number,"tipo_documento":number,"fecha_emision":number,"fecha_vencimiento":number,"plazo_condicional":number,"numero_documento":number}}
tipo_documento_texto es el texto literal del tipo tal como aparece (por ejemplo "RTO", "VTV", "Póliza"). El resto de los textos debe quedar en español.
PROMPT;
    }
}
