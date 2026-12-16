<?php

declare(strict_types=1);

namespace App\Infrastructure\Chatbot\Guides;

use App\Application\Chatbot\Guide\Port\UsageGuideCatalog;
use App\Application\Chatbot\Guide\UsageGuide;

/**
 * Catálogo estático armado con proveedores por módulo.
 *
 * El núcleo del chatbot sólo conoce este puerto y los casos de uso de guías.
 * Para sumar un módulo se agrega un UsageGuideProvider nuevo a la lista.
 */
final class StaticUsageGuideCatalog implements UsageGuideCatalog
{
    /**
     * @var list<UsageGuideProvider>
     */
    private array $providers;

    /**
     * @param list<UsageGuideProvider>|null $providers
     */
    public function __construct(?array $providers = null)
    {
        $this->providers = $providers ?? [
            new TripsUsageGuides(),
            new MeasurementUsageGuides(),
        ];
    }

    /**
     * @return list<UsageGuide>
     */
    public function all(): array
    {
        $guides = [];
        foreach ($this->providers as $provider) {
            foreach ($provider->guides() as $guide) {
                $guides[] = $guide;
            }
        }

        return $guides;
    }
}
