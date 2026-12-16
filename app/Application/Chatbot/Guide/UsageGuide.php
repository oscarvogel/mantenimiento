<?php

declare(strict_types=1);

namespace App\Application\Chatbot\Guide;

/**
 * Guía operativa de uso de una pantalla del sistema.
 *
 * El contenido es texto para el operario y se mantiene versionado con el código:
 * cada paso, campo y bloqueo debe poder rastrearse a la pantalla, la ruta o la
 * validación vigente. La guía no ejecuta la acción: sólo explica cómo hacerla.
 *
 * `whenToUse` está escrito para el modelo: le dice para qué sirve la guía y en
 * qué se diferencia de las parecidas. El backend no interpreta la pregunta ni
 * puntúa palabras: la IA elige la guía y el backend controla permisos y links.
 */
final readonly class UsageGuide
{
    /**
     * @param string $whenToUse      Frase en lenguaje natural que le indica al modelo cuándo usar esta guía
     * @param list<string> $steps        Pasos en lenguaje de operario
     * @param list<string> $requiredData Datos que pide la pantalla
     * @param list<string> $preconditions Estado previo necesario
     * @param list<string> $commonBlocks Bloqueos habituales con el mensaje real del sistema
     * @param list<string> $relatedKeys  Guías relacionadas (opcional)
     * @param string|null $actionPermission Permiso adicional para ejecutar la acción cuando
     *                                      la pantalla destino tiene un filtro distinto
     */
    public function __construct(
        public string $key,
        public string $module,
        public string $title,
        public string $whenToUse,
        public string $summary,
        public array $steps,
        public array $requiredData,
        public array $preconditions,
        public array $commonBlocks,
        public string $menuPath,
        public string $routePath,
        public string $routeLabel,
        public string $permission,
        public array $relatedKeys = [],
        public ?string $actionPermission = null,
    ) {
    }

    public function requiredActionPermission(): string
    {
        return $this->actionPermission ?? $this->permission;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        return [
            'key' => $this->key,
            'module' => $this->module,
            'title' => $this->title,
            'when_to_use' => $this->whenToUse,
            'summary' => $this->summary,
            'steps' => $this->steps,
            'required_data' => $this->requiredData,
            'preconditions' => $this->preconditions,
            'common_blocks' => $this->commonBlocks,
            'menu_path' => $this->menuPath,
            'route_path' => $this->routePath,
            'route_label' => $this->routeLabel,
            'permission' => $this->permission,
            'related_keys' => $this->relatedKeys,
        ];
    }
}
