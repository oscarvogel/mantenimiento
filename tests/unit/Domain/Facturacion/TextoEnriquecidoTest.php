<?php

declare(strict_types=1);

namespace Tests\Unit\Domain\Facturacion;

use App\Domain\Facturacion\TextoEnriquecido;
use DomainException;
use PHPUnit\Framework\TestCase;

final class TextoEnriquecidoTest extends TestCase
{
    public function testTextoPlanoSinHtml(): void
    {
        $texto = TextoEnriquecido::desde("uno\ndos");

        self::assertSame('uno<br>dos', $texto->html());
        self::assertSame("uno\ndos", $texto->textoPlano());
        self::assertSame(7, $texto->longitud());
        self::assertFalse($texto->esVacio());
    }

    public function testEscapaElSignoMenorSueltoYElAmpersand(): void
    {
        $texto = TextoEnriquecido::desde('a < b & c > d');

        self::assertSame('a &lt; b &amp; c &gt; d', $texto->html());
        self::assertSame('a < b & c > d', $texto->textoPlano());
    }

    public function testUnMenorSueltoEnHtmlSeEscapa(): void
    {
        $texto = TextoEnriquecido::desde('<strong>a < b</strong>');

        self::assertSame('<strong>a &lt; b</strong>', $texto->html());
    }

    public function testDescartaScriptConSuContenido(): void
    {
        $texto = TextoEnriquecido::desde('<script>alert(1)</script>Hola');

        self::assertSame('Hola', $texto->html());
        self::assertStringNotContainsString('alert', $texto->html());
    }

    public function testDescartaImagenConOnerror(): void
    {
        $texto = TextoEnriquecido::desde('<img src=x onerror=alert(1)>Hola');

        self::assertSame('Hola', $texto->html());
    }

    public function testDescartaSvgConOnload(): void
    {
        $texto = TextoEnriquecido::desde('<svg onload=alert(1)><circle/></svg>Hola');

        self::assertSame('Hola', $texto->html());
    }

    public function testDescartaElEnlaceConservandoElTexto(): void
    {
        $texto = TextoEnriquecido::desde('<a href="javascript:alert(1)" onclick="x()">texto</a>');

        self::assertSame('texto', $texto->html());
    }

    public function testSpanConColorYSoloQuedaElFontSizePermitido(): void
    {
        $texto = TextoEnriquecido::desde('<span style="color:red;font-size:18px">grande</span>');

        self::assertSame('<span style="font-size: 18px">grande</span>', $texto->html());
    }

    public function testSpanConFontSizeNoPermitidoSeDesenvuelve(): void
    {
        $texto = TextoEnriquecido::desde('<span style="font-size: 17px">normal</span>');

        self::assertSame('normal', $texto->html());
    }

    public function testNormalizaByI(): void
    {
        self::assertSame('<strong>uno</strong>', TextoEnriquecido::desde('<b>uno</b>')->html());
        self::assertSame('<em>dos</em>', TextoEnriquecido::desde('<i>dos</i>')->html());
        self::assertSame(
            '<strong>uno <em>dos</em> tres</strong>',
            TextoEnriquecido::desde('<b>uno <i>dos</i> tres</b>')->html(),
        );
    }

    public function testLosBloquesSeTraducenASaltos(): void
    {
        self::assertSame('uno<br>dos', TextoEnriquecido::desde('<div>uno</div><div>dos</div>')->html());
        self::assertSame('uno<br>dos', TextoEnriquecido::desde('<p>uno</p><p>dos</p>')->html());
        self::assertSame('uno<br>dos', TextoEnriquecido::desde("<div>uno</div>\n<div>dos</div>")->html());
        self::assertSame('uno', TextoEnriquecido::desde('<div>uno</div>')->html());
    }

    public function testFontSizeHeredadoYKeywords(): void
    {
        self::assertSame(
            '<span style="font-size: 18px">grande</span>',
            TextoEnriquecido::desde('<font size="5">grande</font>')->html(),
        );
        self::assertSame(
            '<span style="font-size: 24px">grande</span>',
            TextoEnriquecido::desde('<span style="font-size: x-large">grande</span>')->html(),
        );
        self::assertSame(
            '<span style="font-size: 10px">chico</span>',
            TextoEnriquecido::desde('<span style="font-size: xx-small">chico</span>')->html(),
        );
    }

    public function testConservaElTamanoQueElEditorDejaEnEtiquetasConFormato(): void
    {
        self::assertSame(
            '<strong><span style="font-size: 18px">grande</span></strong>',
            TextoEnriquecido::desde('<b style="font-size: large;">grande</b>')->html(),
        );
        self::assertSame(
            '<em><span style="font-size: 24px">grande</span></em>',
            TextoEnriquecido::desde('<i style="font-size: x-large;">grande</i>')->html(),
        );
        self::assertSame(
            '<u><span style="font-size: 14px">chico</span></u>',
            TextoEnriquecido::desde('<u style="font-size: small;">chico</u>')->html(),
        );
        self::assertSame(
            '<strong><span style="font-size: 18px">x</span></strong>',
            TextoEnriquecido::desde('<b style="color:red;font-size:large">x</b>')->html(),
        );
        self::assertSame(
            '<strong>x</strong>',
            TextoEnriquecido::desde('<b style="font-size: xxx-large">x</b>')->html(),
        );
    }

    public function testNbspSeConvierteEnEspacio(): void
    {
        $texto = TextoEnriquecido::desde("uno\u{00A0}dos");

        self::assertSame('uno dos', $texto->html());
    }

    public function testEsIdempotente(): void
    {
        $entradas = [
            '<b>uno</b> <i>dos</i>',
            '<div><strong>uno</strong></div><div><span style="color:red;font-size:18px">dos</span></div>',
            '<b style="font-size: large;">grande</b>',
            'texto plano & suelto',
            '<p>uno</p>texto<br><br><br>dos',
            '<font size="2">chico</font> y <u>sub</u>',
        ];

        foreach ($entradas as $entrada) {
            $primera = TextoEnriquecido::desde($entrada)->html();
            self::assertSame($primera, TextoEnriquecido::desde($primera)->html(), $entrada);
        }
    }

    public function testLongitudCuentaCaracteresVisibles(): void
    {
        self::assertSame(5000, TextoEnriquecido::desde(str_repeat('a', 5000))->longitud());
        self::assertSame(5001, TextoEnriquecido::desde(str_repeat('a', 5001))->longitud());
        self::assertSame(4, TextoEnriquecido::desde('<strong>áéíó</strong>')->longitud());
    }

    public function testVacios(): void
    {
        foreach ([null, '', '<br>', '<br><strong> </strong>', '<span style="font-size:18px"></span>', '   '] as $entrada) {
            $texto = TextoEnriquecido::desde($entrada);
            self::assertTrue($texto->esVacio(), var_export($entrada, true));
            self::assertSame('', $texto->html());
        }
    }

    public function testLineasConEstilosYSaltos(): void
    {
        $lineas = TextoEnriquecido::desde(
            '<strong>Negrita</strong> <em>cursiva</em> <u>sub</u> <span style="font-size:24px">grande</span><br>segunda línea'
        )->lineas();

        self::assertCount(2, $lineas);
        self::assertSame('Negrita', $lineas[0][0]['texto']);
        self::assertTrue($lineas[0][0]['negrita']);
        self::assertFalse($lineas[0][0]['cursiva']);
        // Los espacios entre elementos son runs propios sin estilo.
        self::assertSame('cursiva', $lineas[0][2]['texto']);
        self::assertTrue($lineas[0][2]['cursiva']);
        self::assertSame('sub', $lineas[0][4]['texto']);
        self::assertTrue($lineas[0][4]['subrayado']);
        self::assertSame('grande', $lineas[0][6]['texto']);
        self::assertSame(24, $lineas[0][6]['tamano']);
        self::assertSame('segunda línea', $lineas[1][0]['texto']);
        self::assertFalse($lineas[1][0]['negrita']);
    }

    public function testTextoPlanoRecortaEspaciosFinalesYLineasVacias(): void
    {
        $texto = TextoEnriquecido::desde('<br><strong>uno   </strong><br><br><br>dos   <br>');

        self::assertSame("uno\n\ndos", $texto->textoPlano());
    }

    public function testEntradaMayorA200000BytesLanza(): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionMessage('El texto supera el tamaño máximo admitido.');

        TextoEnriquecido::desde(str_repeat('a', 200001));
    }

    public function testTamanosPublicos(): void
    {
        self::assertSame([10, 12, 14, 16, 18, 24, 32], TextoEnriquecido::TAMANOS_PX);
    }

}
