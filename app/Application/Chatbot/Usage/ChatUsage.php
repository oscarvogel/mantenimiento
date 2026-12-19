<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Usage;

use App\Application\Identity\ActorContext;
use App\Domain\Chatbot\ChatError;
use DomainException;

final readonly class ChatUsage
{
    public function __construct(private UsageStore $store, private ProviderFactory $factory) {}

    public function overview(ActorContext $actor): array
    {
        if (! $actor->hasPermission('roles.editar')) {
            throw new DomainException('Solo un administrador puede consultar el consumo y los costos.');
        }
        $company = $this->company($actor);
        $plan = $this->factory->forCompany($company);
        return [
            'provider' => $plan->provider,
            'model' => $plan->model,
            'own_key' => $plan->ownKey,
            'currency' => $plan->currency,
            'items' => $this->store->recent($company, $actor->userId()),
        ];
    }

    public function run(ActorContext $actor, int $conversation, callable $operation): mixed
    {
        $company = $this->company($actor);
        $user = $actor->userId();
        $plan = $this->factory->forCompany($company);
        $meter = new MeteredProvider($plan->client);
        $id = $this->store->start($company, $user, $conversation);
        $start = hrtime(true);
        $status = 'error';
        try {
            $result = $operation($meter);
            $status = 'ok';
            return $result;
        } finally {
            $local = $meter->calls === 0;
            $this->store->finish($company, $user, $id, [
                'status' => $status,
                'provider' => $local ? 'local' : $plan->provider,
                'model' => $local ? null : $plan->model,
                'tokens' => $meter->tokens,
                'cost' => $local ? '0' : $plan->cost($meter->tokens),
                'currency' => $plan->currency,
                'duration_ms' => intdiv(hrtime(true) - $start, 1_000_000),
                'prompt_bytes' => $meter->bytes,
                'calls' => $meter->calls,
            ]);
        }
    }

    private function company(ActorContext $actor): int
    {
        if ($actor->isSuperAdmin() || $actor->companyId() === null || ! $actor->hasPermission('chatbot.usar')) {
            throw new ChatError('No tenés permiso para consultar el consumo.');
        }
        return $actor->companyId();
    }
}
