<?php

declare(strict_types=1);

namespace SiiDte\Tests;

use PHPUnit\Framework\TestCase;
use SiiDte\Document\SiiSchemaValidator;
use SiiDte\Exceptions\SiiException;
use SiiDte\Libro\LibroCompraVentaBuilder;
use SiiDte\Libro\LibroGuiaBuilder;
use SiiDte\Tests\Support\SyntheticSii;

final class LibroBuilderTest extends TestCase
{
    private const DSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const SII = 'http://www.sii.cl/SiiDte';

    private const CARATULA = [
        'rut_emisor' => '97975000-5', 'rut_envia' => '12.345.678-5', 'periodo' => '2026-11',
        'fecha_resolucion' => '2026-11-01', 'numero_resolucion' => 0, 'folio_notificacion' => 1,
    ];

    public function testLibroDeVentasCalculaResumenPorTipoFirmaYValidaXsd(): void
    {
        $xml = LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [
            ['tipo' => 33, 'folio' => 18, 'fecha' => '2026-11-23', 'rut' => '60803000-K', 'razon_social' => 'Servicio de Impuestos Internos café', 'neto' => 10000, 'iva' => 1900],
            ['tipo' => 33, 'folio' => 19, 'fecha' => '2026-11-23', 'rut' => '60803000-K', 'razon_social' => 'SII', 'exento' => 500, 'neto' => 2000, 'iva' => 380],
            ['tipo' => 61, 'folio' => 13, 'fecha' => '2026-11-23', 'rut' => '60803000-K', 'razon_social' => 'SII', 'neto' => 1000, 'iva' => 190, 'tipo_ref' => 33, 'folio_ref' => 18],
        ], null, new \DateTimeImmutable('2026-11-30T12:00:00'));

        $signed = SyntheticSii::get()->signer()->signLibro($xml);
        new SiiSchemaValidator()->validate($signed, 'libro_cv');
        $document = $this->load($signed);
        $this->assertSignatureValid($document);
        $this->assertLinesShort($signed);
        self::assertStringStartsWith('<?xml version="1.0" encoding="ISO-8859-1"?>', $signed);
        self::assertStringContainsString("caf\xE9", $signed, 'La razón social va en ISO-8859-1.');

        $totals = $this->totalsByType($document);
        self::assertSame(['TotDoc' => '2', 'TotOpExe' => '1', 'TotMntExe' => '500', 'TotMntNeto' => '12000', 'TotMntIVA' => '2280', 'TotMntTotal' => '14780'], $totals['33']);
        self::assertSame(['TotDoc' => '1', 'TotMntExe' => '0', 'TotMntNeto' => '1000', 'TotMntIVA' => '190', 'TotMntTotal' => '1190'], $totals['61']);
        self::assertSame('VENTA', $this->text($document, 'TipoOperacion'));
        self::assertSame('97975000-5', $this->text($document, 'RutEmisorLibro'));
        self::assertSame('12345678-5', $this->text($document, 'RutEnvia'));
    }

    public function testLibroDeComprasDelSetConUsoComunNoRecuperableYRetencion(): void
    {
        $proveedor = ['fecha' => '2026-11-01', 'rut' => '78885550-8', 'razon_social' => 'Proveedor'];
        $xml = LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'COMPRA'], [
            ['tipo' => 30, 'folio' => 234, 'neto' => 31872, 'iva' => 6056] + $proveedor,
            ['tipo' => 33, 'folio' => 32, 'exento' => 9436, 'neto' => 8164, 'iva' => 1551] + $proveedor,
            ['tipo' => 30, 'folio' => 781, 'neto' => 29913, 'iva_uso_comun' => 5683] + $proveedor,
            ['tipo' => 60, 'folio' => 451, 'neto' => 2788, 'iva' => 530, 'tipo_ref' => 30, 'folio_ref' => 234] + $proveedor,
            ['tipo' => 33, 'folio' => 67, 'neto' => 10724, 'iva_no_recuperable' => [['codigo' => 4, 'monto' => 2038]]] + $proveedor,
            ['tipo' => 46, 'folio' => 9, 'neto' => 9924, 'iva' => 1886, 'otros_impuestos' => [['codigo' => 15, 'tasa' => 19, 'monto' => 1886]]] + $proveedor,
            ['tipo' => 60, 'folio' => 211, 'neto' => 5983, 'iva' => 1137, 'tipo_ref' => 33, 'folio_ref' => 32] + $proveedor,
        ], 0.60, new \DateTimeImmutable('2026-11-30T12:00:00'));

        $signed = SyntheticSii::get()->signer()->signLibro($xml);
        new SiiSchemaValidator()->validate($signed, 'libro_cv');
        $document = $this->load($signed);
        $this->assertSignatureValid($document);

        $totals = $this->totalsByType($document);
        // El IVA de uso común no va en TotMntIVA (IVA con derecho a crédito), pero sí en el total.
        self::assertSame(['TotDoc' => '2', 'TotMntExe' => '0', 'TotMntNeto' => '61785', 'TotMntIVA' => '6056', 'TotMntTotal' => '73524'], $totals['30']);
        self::assertSame(
            ['TotDoc' => '1', 'TotMntExe' => '0', 'TotMntNeto' => '9924', 'TotMntIVA' => '1886', 'TotMntTotal' => '9924'],
            $totals['46'],
            'La retención total del IVA no suma al total de la factura de compra.'
        );

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', self::SII);
        self::assertSame('5683', $xpath->evaluate('string(//s:TotalesPeriodo[s:TpoDoc="30"]/s:TotIVAUsoComun)'));
        self::assertSame('0.600', $xpath->evaluate('string(//s:TotalesPeriodo[s:TpoDoc="30"]/s:FctProp)'));
        self::assertSame('3410', $xpath->evaluate('string(//s:TotalesPeriodo[s:TpoDoc="30"]/s:TotCredIVAUsoComun)'));
        self::assertSame('30', $xpath->evaluate('string(//s:Detalle[s:NroDoc="451"]/s:TpoDocRef)'));
        self::assertSame('234', $xpath->evaluate('string(//s:Detalle[s:NroDoc="451"]/s:FolioDocRef)'));
        self::assertSame('35596', $xpath->evaluate('string(//s:Detalle[s:NroDoc="781"]/s:MntTotal)'));
        self::assertSame('2038', $xpath->evaluate('string(//s:TotalesPeriodo[s:TpoDoc="33"]/s:TotIVANoRec/s:TotMntIVANoRec)'));
        self::assertSame('12762', $xpath->evaluate('string(//s:Detalle[s:NroDoc="67"]/s:MntTotal)'));
        self::assertSame('1886', $xpath->evaluate('string(//s:TotalesPeriodo[s:TpoDoc="46"]/s:TotOtrosImp/s:TotMntImp)'));
        self::assertSame('0', $xpath->evaluate('string(count(//s:Detalle[s:NroDoc="781"]/s:MntIVA))'));
    }

    public function testDocumentoSinMontosInformaCerosEnElDetalle(): void
    {
        $base = ['fecha' => '2026-11-23', 'rut' => '60803000-K', 'razon_social' => 'SII'];
        $xml = LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [
            ['tipo' => 33, 'folio' => 18, 'neto' => 1361290, 'iva' => 258645] + $base,
            ['tipo' => 33, 'folio' => 19, 'neto' => 9922628, 'iva' => 1885299] + $base,
            ['tipo' => 33, 'folio' => 20, 'exento' => 35493, 'neto' => 1937838, 'iva' => 368189] + $base,
            ['tipo' => 33, 'folio' => 21, 'exento' => 13710, 'neto' => 4277385, 'iva' => 812703] + $base,
            // NC 61-13 corrige el giro y ND 56-5 la anula: ambas sin montos.
            ['tipo' => 56, 'folio' => 5, 'tipo_ref' => 61, 'folio_ref' => 13] + $base,
            ['tipo' => 61, 'folio' => 13, 'tipo_ref' => 33, 'folio_ref' => 18] + $base,
            ['tipo' => 61, 'folio' => 14, 'neto' => 4872383, 'iva' => 925753, 'tipo_ref' => 33, 'folio_ref' => 19] + $base,
            ['tipo' => 61, 'folio' => 15, 'exento' => 35493, 'neto' => 1937838, 'iva' => 368189, 'tipo_ref' => 33, 'folio_ref' => 20, 'anulacion_completa' => true] + $base,
        ], null, new \DateTimeImmutable('2026-11-30T12:00:00'));

        $signed = SyntheticSii::get()->signer()->signLibro($xml);
        new SiiSchemaValidator()->validate($signed, 'libro_cv');
        $document = $this->load($signed);
        $this->assertSignatureValid($document);
        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', self::SII);
        foreach (['56' => '5', '61' => '13'] as $type => $folio) {
            foreach (['MntExe', 'MntNeto', 'MntIVA', 'MntTotal'] as $field) {
                self::assertSame('0', $xpath->evaluate("string(//s:Detalle[s:TpoDoc=\"{$type}\"][s:NroDoc=\"{$folio}\"]/s:{$field})"), "{$type}/{$folio} {$field}");
            }
        }
        self::assertSame(0.0, $xpath->evaluate('count(//s:Detalle[s:TpoDoc="56"][s:NroDoc="5"]/s:TpoDocRef)'));
        self::assertSame(0.0, $xpath->evaluate('count(//s:Detalle[s:TpoDoc="61"][s:NroDoc="13"]/s:TpoDocRef)'));
        self::assertSame(0.0, $xpath->evaluate('count(//s:Detalle[s:TpoDoc="61"][s:NroDoc="14"]/s:TpoDocRef)'));
        self::assertSame('33', $xpath->evaluate('string(//s:Detalle[s:TpoDoc="61"][s:NroDoc="15"]/s:TpoDocRef)'));
        self::assertSame('20', $xpath->evaluate('string(//s:Detalle[s:TpoDoc="61"][s:NroDoc="15"]/s:FolioDocRef)'));

        $totals = $this->totalsByType($document);
        self::assertSame(['TotDoc' => '4', 'TotOpExe' => '2', 'TotMntExe' => '49203', 'TotMntNeto' => '17499141', 'TotMntIVA' => '3324836', 'TotMntTotal' => '20873180'], $totals['33']);
        self::assertSame(['TotDoc' => '1', 'TotMntExe' => '0', 'TotMntNeto' => '0', 'TotMntIVA' => '0', 'TotMntTotal' => '0'], $totals['56']);
        self::assertSame(['TotDoc' => '3', 'TotOpExe' => '1', 'TotMntExe' => '35493', 'TotMntNeto' => '6810221', 'TotMntIVA' => '1293942', 'TotMntTotal' => '8139656'], $totals['61']);
        // Con montos se siguen omitiendo los ceros.
        self::assertSame(0.0, $xpath->evaluate('count(//s:Detalle[s:NroDoc="18"]/s:MntExe)'));
    }

    public function testLibroDeGuiasSeparaVentasAnuladasYTraslados(): void
    {
        $base = ['fecha' => '2026-11-23', 'rut' => '60803000-K', 'razon_social' => 'SII'];
        $xml = LibroGuiaBuilder::build(self::CARATULA, [
            ['folio' => 9, 'tipo_operacion' => 5, 'rut' => '97975000-5', 'razon_social' => 'Empresa de prueba'] + $base,
            ['folio' => 10, 'tipo_operacion' => 1, 'neto' => 161268, 'iva' => 30641, 'folio_ref' => 21, 'fecha_ref' => '2026-11-23'] + $base,
            ['folio' => 11, 'tipo_operacion' => 1, 'neto' => 183038, 'iva' => 34777, 'anulado' => 2] + $base,
        ], new \DateTimeImmutable('2026-11-30T12:00:00'));

        $signed = SyntheticSii::get()->signer()->signLibro($xml);
        new SiiSchemaValidator()->validate($signed, 'libro_guia');
        $document = $this->load($signed);
        $this->assertSignatureValid($document);
        $this->assertLinesShort($signed);

        $xpath = new \DOMXPath($document);
        $xpath->registerNamespace('s', self::SII);
        self::assertSame('1', $xpath->evaluate('string(//s:ResumenPeriodo/s:TotGuiaAnulada)'));
        self::assertSame('1', $xpath->evaluate('string(//s:ResumenPeriodo/s:TotGuiaVenta)'));
        self::assertSame('191909', $xpath->evaluate('string(//s:ResumenPeriodo/s:TotMntGuiaVta)'));
        self::assertSame('5', $xpath->evaluate('string(//s:ResumenPeriodo/s:TotTraslado/s:TpoTraslado)'));
        self::assertSame('1', $xpath->evaluate('string(//s:ResumenPeriodo/s:TotTraslado/s:CantGuia)'));
        self::assertSame('33', $xpath->evaluate('string(//s:Detalle[s:Folio="10"]/s:TpoDocRef)'));
        self::assertSame('21', $xpath->evaluate('string(//s:Detalle[s:Folio="10"]/s:FolioDocRef)'));
        self::assertSame('ESPECIAL', $xpath->evaluate('string(//s:Caratula/s:TipoLibro)'));
    }

    public function testRechazaDatosInvalidos(): void
    {
        $cases = [
            'período' => fn() => LibroGuiaBuilder::build(['periodo' => '2026-13'] + self::CARATULA, [['folio' => 1, 'tipo_operacion' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K']]),
            'tipo de traslado' => fn() => LibroGuiaBuilder::build(self::CARATULA, [['folio' => 1, 'tipo_operacion' => 9, 'fecha' => '2026-11-01', 'rut' => '60803000-K']]),
            'RUT' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [['tipo' => 33, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-1']]),
            'operación' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'OTRA'], [['tipo' => 33, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K']]),
            'uso común sin factor' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'COMPRA'], [['tipo' => 30, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K', 'neto' => 100, 'iva_uso_comun' => 19]]),
            'monto decimal' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [['tipo' => 33, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K', 'neto' => '10.5']]),
            'referencia incompleta' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [['tipo' => 61, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K', 'tipo_ref' => 33]]),
            'nota de crédito no electrónica sin indicador de anulación' => fn() => LibroCompraVentaBuilder::build(self::CARATULA + ['tipo_operacion' => 'VENTA'], [['tipo' => 60, 'folio' => 1, 'fecha' => '2026-11-01', 'rut' => '60803000-K', 'tipo_ref' => 33, 'folio_ref' => 1]]),
        ];
        foreach ($cases as $name => $case) {
            try {
                $case();
                self::fail("Debía rechazar: {$name}");
            } catch (SiiException) {
                self::assertTrue(true);
            }
        }
    }

    public function testNoFirmaDosVecesNiOtrasRaices(): void
    {
        $signer = SyntheticSii::get()->signer();
        $signed = $signer->signLibro(LibroGuiaBuilder::build(self::CARATULA, [
            ['folio' => 1, 'tipo_operacion' => 5, 'fecha' => '2026-11-01', 'rut' => '60803000-K'],
        ]));
        $this->expectException(SiiException::class);
        $signer->signLibro($signed);
    }

    /** @return array<string, array<string, string>> */
    private function totalsByType(\DOMDocument $document): array
    {
        $totals = [];
        foreach ($document->getElementsByTagNameNS(self::SII, 'TotalesPeriodo') as $node) {
            $values = [];
            foreach ($node->childNodes as $child) {
                if ($child instanceof \DOMElement && $child->childElementCount === 0
                    && in_array($child->localName, ['TotDoc', 'TotOpExe', 'TotMntExe', 'TotMntNeto', 'TotMntIVA', 'TotMntTotal'], true)) {
                    $values[$child->localName] = $child->textContent;
                }
            }
            $totals[$this->childText($node, 'TpoDoc')] = $values;
        }

        return $totals;
    }

    private function assertSignatureValid(\DOMDocument $document): void
    {
        $root = $document->documentElement;
        $signature = null;
        foreach ($root->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === 'Signature' && $child->namespaceURI === self::DSIG) {
                $signature = $child;
            }
        }
        self::assertNotNull($signature, 'La firma va como hija de la raíz.');
        self::assertSame($signature, $root->lastElementChild);
        $target = $document->getElementsByTagNameNS(self::SII, 'EnvioLibro')->item(0);
        self::assertInstanceOf(\DOMElement::class, $target);
        $reference = $signature->getElementsByTagNameNS(self::DSIG, 'Reference')->item(0);
        self::assertSame('#' . $target->getAttribute('ID'), $reference?->getAttribute('URI'));

        $b64 = fn(string $tag): string => preg_replace('/\s+/', '', $signature->getElementsByTagNameNS(self::DSIG, $tag)->item(0)?->textContent ?? '') ?? '';
        self::assertSame(base64_encode(hash('sha1', $target->C14N(), true)), $b64('DigestValue'));
        $publicKey = openssl_pkey_get_public("-----BEGIN CERTIFICATE-----\n" . chunk_split($b64('X509Certificate'), 64, "\n") . "-----END CERTIFICATE-----\n");
        self::assertNotFalse($publicKey);
        $signedInfo = $signature->getElementsByTagNameNS(self::DSIG, 'SignedInfo')->item(0);
        self::assertSame(1, openssl_verify($signedInfo->C14N(), base64_decode($b64('SignatureValue'), true), $publicKey, OPENSSL_ALGO_SHA1));
    }

    private function assertLinesShort(string $xml): void
    {
        foreach (explode("\n", $xml) as $line) {
            self::assertLessThan(4090, strlen($line), 'El SII rechaza líneas de 4090 caracteres o más (CHR-00002).');
        }
    }

    private function load(string $xml): \DOMDocument
    {
        $document = new \DOMDocument();
        $document->preserveWhiteSpace = true;
        self::assertTrue($document->loadXML($xml, LIBXML_NONET));

        return $document;
    }

    private function text(\DOMDocument $document, string $name): string
    {
        return $document->getElementsByTagNameNS(self::SII, $name)->item(0)?->textContent ?? '';
    }

    private function childText(\DOMElement $node, string $name): string
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof \DOMElement && $child->localName === $name) {
                return $child->textContent;
            }
        }

        return '';
    }
}
