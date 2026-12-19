<?php

declare(strict_types=1);

namespace App\Application\Expirations\Port;

interface ExpirationDocumentAnalyzer
{
    public function analyze(string $absolutePath, string $mimeType): ExpirationDocumentAnalysis;
}
