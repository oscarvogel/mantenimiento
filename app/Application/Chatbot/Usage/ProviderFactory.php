<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Usage;

interface ProviderFactory
{
    public function forCompany(int $company): ProviderPlan;
}
