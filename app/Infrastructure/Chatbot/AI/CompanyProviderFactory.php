<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\AI;

use App\Application\Chatbot\Usage\ProviderFactory;
use App\Application\Chatbot\Usage\ProviderPlan;
use App\Domain\Chatbot\ChatError;

final class CompanyProviderFactory implements ProviderFactory
{
    public function forCompany(int $company): ProviderPlan
    {
        $prefix = 'ai.company.' . $company . '.';
        $own = env($prefix . 'provider') !== null || env($prefix . 'apiKey') !== null;
        if (! $own) {
            $prefix = 'ai.';
        }
        $config = AIProviderConfig::fromEnv($prefix);
        if ($own && (trim($config->apiKey) === '' || trim($config->model) === ''
            || ! in_array($config->provider, ['openai', 'minimax'], true))) {
            throw new ChatError('La conexión de IA de la empresa está incompleta.');
        }
        $currency = strtoupper(trim((string) env($prefix . 'currency', '')));
        return new ProviderPlan(
            new MiniMaxProvider($config),
            $config->provider,
            $config->model,
            $own,
            preg_match('/^[A-Z]{3}$/D', $currency) ? $currency : null,
            trim((string) env($prefix . 'costPerMillion', '')),
        );
    }
}
