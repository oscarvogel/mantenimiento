<?php

declare(strict_types=1);

use App\Application\Chatbot\Catalog\ReadCapabilityManifest;
use App\Infrastructure\Chatbot\Tools\StaticToolRegistry;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit;
}

require dirname(__DIR__) . '/vendor/autoload.php';

echo json_encode(
    ReadCapabilityManifest::export(new StaticToolRegistry()),
    JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE,
), PHP_EOL;
