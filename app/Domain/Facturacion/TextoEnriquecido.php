<?php

declare(strict_types=1);

namespace App\Domain\Facturacion;

use DOMDocument;
use DOMElement;
use DOMNode;
use DOMText;
use DomainException;

/**
 * Texto enriquecido de facturación: HTML básico saneado y normalizado.
 *
 * Es la única fuente de verdad del subconjunto permitido (negrita, cursiva,
 * subrayado, tamaño de letra y saltos) y de su salida canónica. Todo HTML que
 * llega (formulario, persistencia legada, pegado) pasa por acá: se sanea,
 * nunca se rechaza por HTML inválido, y el resultado es determinista e
 * idempotente. El PDF consume `lineas()`; no interpreta etiquetas.
 */
final class TextoEnriquecido
{
    public const MAX_CARACTERES = 5000;

    /** @var list<int> */
    public const TAMANOS_PX = [10, 12, 14, 16, 18, 24, 32];

    private const MAX_BYTES = 200000;

    /** @var array<string,int> */
    private const KEYWORDS = [
        'xx-small' => 10,
        'x-small' => 12,
        'small' => 14,
        'medium' => 16,
        'large' => 18,
        'x-large' => 24,
        'xx-large' => 32,
    ];

    /** @var array<int,int> */
    private const FONT_SIZE_MAP = [1 => 10, 2 => 12, 3 => 14, 4 => 16, 5 => 18, 6 => 24, 7 => 32];

    /** @var list<string> */
    private const DROP_WITH_CONTENT = [
        'script', 'style', 'iframe', 'object', 'embed', 'svg', 'math',
        'template', 'noscript', 'head', 'title',
    ];

    /** @var list<string> */
    private const BLOCKS = [
        'div', 'p', 'li', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6', 'blockquote', 'pre',
    ];

    /**
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas
     */
    private function __construct(
        private readonly string $html,
        private readonly string $textoPlano,
        private readonly array $lineas,
    ) {
    }

    public static function desde(?string $html): self
    {
        if ($html === null || $html === '') {
            return new self('', '', []);
        }

        if (strlen($html) > self::MAX_BYTES) {
            throw new DomainException('El texto supera el tamaño máximo admitido.');
        }

        $lineas = str_contains($html, '<')
            ? self::lineasDesdeHtml($html)
            : self::lineasDesdePlano($html);

        $lineas = self::normalizarLineas($lineas);

        return new self(self::serializar($lineas), self::textoDe($lineas), $lineas);
    }

    public function html(): string
    {
        return $this->html;
    }

    public function textoPlano(): string
    {
        return $this->textoPlano;
    }

    public function longitud(): int
    {
        return mb_strlen($this->textoPlano);
    }

    public function esVacio(): bool
    {
        return $this->textoPlano === '';
    }

    /** @return list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> */
    public function lineas(): array
    {
        return $this->lineas;
    }

    /** @return list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> */
    private static function lineasDesdePlano(string $texto): array
    {
        // Sin `<` el texto se trata como plano, pero las entidades (p. ej. el
        // `&amp;` de una salida canónica previa) se decodifican antes de
        // volver a escapar: así la salida es idempotente también sin etiquetas.
        $texto = html_entity_decode($texto, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $texto = str_replace("\u{00A0}", ' ', $texto);
        $texto = str_replace(["\r\n", "\r"], "\n", $texto);

        $lineas = [];
        foreach (explode("\n", $texto) as $parte) {
            $lineas[] = $parte === '' ? [] : [[
                'texto' => $parte,
                'negrita' => false,
                'cursiva' => false,
                'subrayado' => false,
                'tamano' => null,
            ]];
        }

        return $lineas;
    }

    /** @return list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> */
    private static function lineasDesdeHtml(string $html): array
    {
        $lineas = [[]];
        $estiloVacio = ['negrita' => false, 'cursiva' => false, 'subrayado' => false, 'tamano' => null];

        $anterior = libxml_use_internal_errors(true);
        try {
            $documento = new DOMDocument('1.0', 'UTF-8');
            $documento->loadHTML(
                '<meta http-equiv="Content-Type" content="text/html; charset=utf-8">'
                . '<div data-rich-root="1">' . $html . '</div>',
            );

            $raiz = null;
            foreach ($documento->getElementsByTagName('div') as $div) {
                if ($div instanceof DOMElement && $div->getAttribute('data-rich-root') === '1') {
                    $raiz = $div;
                    break;
                }
            }

            if ($raiz === null) {
                return self::lineasDesdePlano(strip_tags($html));
            }

            self::recorrer($raiz, $estiloVacio, $lineas);
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($anterior);
        }

        return $lineas;
    }

    /**
     * @param array{negrita:bool,cursiva:bool,subrayado:bool,tamano:?int} $estilo
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas
     */
    private static function recorrer(DOMNode $nodo, array $estilo, array &$lineas): void
    {
        if ($nodo instanceof DOMText) {
            self::agregarTexto($lineas, $nodo->textContent, $estilo);

            return;
        }

        if (! $nodo instanceof DOMElement) {
            return;
        }

        $tag = strtolower($nodo->tagName);

        if (in_array($tag, self::DROP_WITH_CONTENT, true)) {
            return;
        }

        if ($tag === 'br') {
            $lineas[] = [];

            return;
        }

        $esBloque = in_array($tag, self::BLOCKS, true);
        if ($esBloque) {
            $ultima = array_key_last($lineas);
            if (self::lineaTieneContenido($lineas[$ultima])) {
                $lineas[] = [];
            } else {
                // Solo espacios (p. ej. la indentación entre bloques): no
                // deben quedar como espacio inicial de la línea del bloque.
                $lineas[$ultima] = [];
            }
        }

        $estiloHijo = $estilo;
        if ($tag === 'b' || $tag === 'strong') {
            $estiloHijo['negrita'] = true;
        } elseif ($tag === 'i' || $tag === 'em') {
            $estiloHijo['cursiva'] = true;
        } elseif ($tag === 'u') {
            $estiloHijo['subrayado'] = true;
        } elseif ($tag === 'font') {
            $tamano = self::tamanoDesdeFontSize($nodo->getAttribute('size'));
            if ($tamano !== null) {
                $estiloHijo['tamano'] = $tamano;
            }
        }

        // `styleWithCSS` puede dejar `font-size` en cualquier etiqueta (p. ej.
        // `<b style="font-size: large">` al aplicar tamaño sobre negrita); el
        // subconjunto permitido solo conserva esa propiedad, sin importar la etiqueta.
        $tamano = self::tamanoDesdeStyle($nodo->getAttribute('style'));
        if ($tamano !== null) {
            $estiloHijo['tamano'] = $tamano;
        }

        foreach ($nodo->childNodes as $hijo) {
            self::recorrer($hijo, $estiloHijo, $lineas);
        }

        if ($esBloque && self::lineaTieneContenido($lineas[array_key_last($lineas)])) {
            $lineas[] = [];
        }
    }

    /**
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas
     * @param array{negrita:bool,cursiva:bool,subrayado:bool,tamano:?int} $estilo
     */
    private static function agregarTexto(array &$lineas, string $texto, array $estilo): void
    {
        $texto = str_replace("\u{00A0}", ' ', $texto);
        $texto = str_replace(["\r\n", "\r", "\n", "\t"], ' ', $texto);
        if ($texto === '') {
            return;
        }

        $ultima = array_key_last($lineas);
        $linea = $lineas[$ultima];
        $ultimoRun = $linea === [] ? null : $linea[array_key_last($linea)];

        if ($ultimoRun !== null
            && $ultimoRun['negrita'] === $estilo['negrita']
            && $ultimoRun['cursiva'] === $estilo['cursiva']
            && $ultimoRun['subrayado'] === $estilo['subrayado']
            && $ultimoRun['tamano'] === $estilo['tamano']
        ) {
            $linea[array_key_last($linea)]['texto'] .= $texto;
        } else {
            $linea[] = [
                'texto' => $texto,
                'negrita' => $estilo['negrita'],
                'cursiva' => $estilo['cursiva'],
                'subrayado' => $estilo['subrayado'],
                'tamano' => $estilo['tamano'],
            ];
        }

        $lineas[$ultima] = $linea;
    }

    /** @param list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}> $linea */
    private static function lineaTieneContenido(array $linea): bool
    {
        foreach ($linea as $run) {
            if (trim($run['texto']) !== '') {
                return true;
            }
        }

        return false;
    }

    private static function tamanoDesdeStyle(string $style): ?int
    {
        foreach (explode(';', $style) as $declaracion) {
            $partes = explode(':', $declaracion, 2);
            if (count($partes) !== 2 || strtolower(trim($partes[0])) !== 'font-size') {
                continue;
            }

            $valor = strtolower(trim($partes[1]));
            $valor = trim((string) preg_replace('/\s*!important$/', '', $valor));

            if (isset(self::KEYWORDS[$valor])) {
                return self::KEYWORDS[$valor];
            }

            if (preg_match('/^(\d+)(?:\.0+)?px$/', $valor, $coincidencia) === 1) {
                $px = (int) $coincidencia[1];

                return in_array($px, self::TAMANOS_PX, true) ? $px : null;
            }

            return null;
        }

        return null;
    }

    private static function tamanoDesdeFontSize(string $size): ?int
    {
        $size = trim($size);
        if (preg_match('/^[1-7]$/', $size) !== 1) {
            return null;
        }

        return self::FONT_SIZE_MAP[(int) $size];
    }

    /**
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas
     * @return list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>>
     */
    private static function normalizarLineas(array $lineas): array
    {
        $normalizadas = [];

        foreach ($lineas as $linea) {
            $fusionada = [];
            foreach ($linea as $run) {
                if ($run['texto'] === '') {
                    continue;
                }

                $ultimo = $fusionada === [] ? null : $fusionada[array_key_last($fusionada)];
                if ($ultimo !== null
                    && $ultimo['negrita'] === $run['negrita']
                    && $ultimo['cursiva'] === $run['cursiva']
                    && $ultimo['subrayado'] === $run['subrayado']
                    && $ultimo['tamano'] === $run['tamano']
                ) {
                    $fusionada[array_key_last($fusionada)]['texto'] .= $run['texto'];
                } else {
                    $fusionada[] = $run;
                }
            }

            while ($fusionada !== []) {
                $ultimoIndice = array_key_last($fusionada);
                $fusionada[$ultimoIndice]['texto'] = rtrim($fusionada[$ultimoIndice]['texto'], " \t");
                if ($fusionada[$ultimoIndice]['texto'] !== '') {
                    break;
                }
                array_pop($fusionada);
            }

            $normalizadas[] = $fusionada;
        }

        while ($normalizadas !== [] && $normalizadas[0] === []) {
            array_shift($normalizadas);
        }
        while ($normalizadas !== [] && $normalizadas[array_key_last($normalizadas)] === []) {
            array_pop($normalizadas);
        }

        $sinDuplicadas = [];
        foreach ($normalizadas as $linea) {
            if ($linea === [] && $sinDuplicadas !== [] && $sinDuplicadas[array_key_last($sinDuplicadas)] === []) {
                continue;
            }
            $sinDuplicadas[] = $linea;
        }

        return $sinDuplicadas;
    }

    /** @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas */
    private static function textoDe(array $lineas): string
    {
        $textos = [];
        foreach ($lineas as $linea) {
            $texto = '';
            foreach ($linea as $run) {
                $texto .= $run['texto'];
            }
            $textos[] = rtrim($texto, " \t");
        }

        return implode("\n", $textos);
    }

    /**
     * Serializa con anidado fijo strong → em → u → span, abriendo y cerrando
     * solo lo que cambia entre runs contiguos.
     *
     * @param list<list<array{texto:string,negrita:bool,cursiva:bool,subrayado:bool,tamano:?int}>> $lineas
     */
    private static function serializar(array $lineas): string
    {
        $htmlLineas = [];

        foreach ($lineas as $linea) {
            $html = '';
            /** @var list<string> $abiertas clave de etiqueta abierta, en orden externo→interno */
            $abiertas = [];

            foreach ($linea as $run) {
                $deseadas = [];
                if ($run['negrita']) {
                    $deseadas[] = 'strong';
                }
                if ($run['cursiva']) {
                    $deseadas[] = 'em';
                }
                if ($run['subrayado']) {
                    $deseadas[] = 'u';
                }
                if ($run['tamano'] !== null) {
                    $deseadas[] = 'span:' . $run['tamano'];
                }

                $comun = 0;
                $limite = min(count($abiertas), count($deseadas));
                while ($comun < $limite && $abiertas[$comun] === $deseadas[$comun]) {
                    $comun++;
                }

                for ($i = count($abiertas) - 1; $i >= $comun; $i--) {
                    $html .= '</' . self::etiquetaDe($abiertas[$i]) . '>';
                }
                $abiertas = array_slice($abiertas, 0, $comun);

                for ($i = $comun; $i < count($deseadas); $i++) {
                    $html .= self::aperturaDe($deseadas[$i]);
                    $abiertas[] = $deseadas[$i];
                }

                $html .= htmlspecialchars($run['texto'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            }

            for ($i = count($abiertas) - 1; $i >= 0; $i--) {
                $html .= '</' . self::etiquetaDe($abiertas[$i]) . '>';
            }

            $htmlLineas[] = $html;
        }

        return implode('<br>', $htmlLineas);
    }

    private static function etiquetaDe(string $clave): string
    {
        return str_starts_with($clave, 'span:') ? 'span' : $clave;
    }

    private static function aperturaDe(string $clave): string
    {
        if (str_starts_with($clave, 'span:')) {
            return '<span style="font-size: ' . substr($clave, 5) . 'px">';
        }

        return '<' . $clave . '>';
    }
}
