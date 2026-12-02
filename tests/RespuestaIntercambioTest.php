<?php

declare(strict_types=1);

namespace SiiDte\Tests;

use PHPUnit\Framework\TestCase;
use SiiDte\Document\DteDocumentBuilder;
use SiiDte\Document\SiiSchemaValidator;
use SiiDte\Document\TedBuilder;
use SiiDte\Envelope\EnvelopeBuilder;
use SiiDte\Exceptions\SiiException;
use SiiDte\Folio\CafInspector;
use SiiDte\Intercambio\RespuestaIntercambio;
use SiiDte\Tests\Support\SyntheticSii;

final class RespuestaIntercambioTest extends TestCase
{
    private const RECEPTOR = '77824715-1';
    private const DSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const SII = 'http://www.sii.cl/SiiDte';

    public function testRespondeEnvioConUnDteParaElReceptorYOtroAjeno(): void
    {
        $envio = RespuestaIntercambio::leerEnvio($this->envelope(), self::RECEPTOR);
        self::assertTrue($envio['firma_valida']);
        self::assertSame(0, $envio['estado']);
        self::assertSame([true, true], array_column($envio['documentos'], 'firma_valida'));
        self::assertSame([0, 3], array_column($envio['documentos'], 'estado_recepcion'));

        $out = RespuestaIntercambio::responder($envio, [
            'rut_responde' => self::RECEPTOR, 'rut_firma' => '12345678-5', 'nombre_archivo' => 'ENVIO_DTE_1.xml',
            'cod_envio' => 7, 'contacto' => ['nombre' => 'Contacto', 'mail' => 'dte@example.cl'],
        ], SyntheticSii::get()->signer(), new \DateTimeImmutable('2026-12-01T10:00:00'));

        $validator = new SiiSchemaValidator();
        $validator->validate($out['recepcion'], 'respuesta_envio');
        $validator->validate($out['resultado'], 'respuesta_envio');
        self::assertNotNull($out['recibos']);
        $validator->validate($out['recibos'], 'envio_recibos');

        foreach (['recepcion' => 1, 'recibos' => 2, 'resultado' => 1] as $file => $signatures) {
            self::assertSame($signatures, $this->verifyAll((string) $out[$file]), "Firmas de {$file}");
            self::assertLessThan(4090, max(array_map('strlen', explode("\n", (string) $out[$file]))));
        }

        $reception = $this->xpath($out['recepcion']);
        self::assertSame('0', $reception->evaluate('string(//s:RecepcionEnvio/s:EstadoRecepEnv)'));
        self::assertSame('2', $reception->evaluate('string(//s:RecepcionEnvio/s:NroDTE)'));
        self::assertSame('SetDoc', $reception->evaluate('string(//s:EnvioDTEID)'));
        self::assertSame(['0', '3'], $this->values($reception, '//s:RecepcionDTE/s:EstadoRecepDTE'));

        $result = $this->xpath($out['resultado']);
        self::assertSame(['0', '2'], $this->values($result, '//s:ResultadoDTE/s:EstadoDTE'));
        self::assertSame('-1', $result->evaluate('string(//s:ResultadoDTE[s:EstadoDTE="2"]/s:CodRchDsc)'));
        self::assertSame(['7', '7'], $this->values($result, '//s:ResultadoDTE/s:CodEnvio'));

        // Solo el DTE aceptado lleva recibo de mercaderías.
        $receipts = $this->xpath((string) $out['recibos']);
        self::assertSame(['1'], $this->values($receipts, '//s:DocumentoRecibo/s:Folio'));
        self::assertSame(RespuestaIntercambio::DECLARACION_RECIBO, $receipts->evaluate('string(//s:Declaracion)'));
    }

    public function testFirmaDeDteInvalidaRechazaSoloSiSePide(): void
    {
        // Como el set del SII: se cambia un dato del DTE ya firmado y se vuelve a firmar el sobre.
        $tampered = SyntheticSii::get()->signer()->signEnvelope($this->unsignedEnvelope(static fn(string $dte): string => str_replace('<MntTotal>', '<MntTotal>1', $dte)));

        $strict = RespuestaIntercambio::leerEnvio($tampered, self::RECEPTOR);
        self::assertTrue($strict['firma_valida']);
        self::assertSame([1, 1], array_column($strict['documentos'], 'estado_recepcion'));

        $lenient = RespuestaIntercambio::leerEnvio($tampered, self::RECEPTOR, false);
        self::assertSame([false, false], array_column($lenient['documentos'], 'firma_valida'));
        self::assertSame([0, 3], array_column($lenient['documentos'], 'estado_recepcion'));
    }

    public function testRechazaElSobreParaOtroReceptorYNoAceptaUnDteNoRecibido(): void
    {
        $envio = RespuestaIntercambio::leerEnvio($this->envelope(), '60803000-K');
        self::assertSame(3, $envio['estado']);

        $this->expectException(SiiException::class);
        RespuestaIntercambio::responder(
            RespuestaIntercambio::leerEnvio($this->envelope(), self::RECEPTOR),
            ['rut_responde' => self::RECEPTOR, 'rut_firma' => '12345678-5', 'resultados' => ['33-2' => 0]],
            SyntheticSii::get()->signer()
        );
    }

    public function testRechazaArchivosQueNoSonEnvioDte(): void
    {
        $this->expectException(SiiException::class);
        RespuestaIntercambio::leerEnvio('<?xml version="1.0"?><Otro/>', self::RECEPTOR);
    }

    private function envelope(): string
    {
        return SyntheticSii::get()->signer()->signEnvelope($this->unsignedEnvelope(static fn(string $dte): string => $dte));
    }

    /** @param callable(string): string $alter Cambia cada DTE firmado antes de armar el sobre */
    private function unsignedEnvelope(callable $alter): string
    {
        $sii = SyntheticSii::get();
        $builder = new DteDocumentBuilder(SyntheticSii::emisorConfig());
        $ted = new TedBuilder(new CafInspector());
        $dtes = [];
        foreach ([1 => '77824715-1', 2 => '69507000-4'] as $folio => $rut) {
            [$number, $dv] = explode('-', $rut);
            $xml = $builder->build([
                'tipo' => 33, 'folio' => $folio, 'fecha' => '2026-12-01',
                'receptor' => ['rut' => $number, 'dv' => $dv, 'razon_social' => 'Receptor', 'giro' => 'Comercio', 'direccion' => 'Calle 1', 'comuna' => 'Santiago'],
                'detalle' => [['nombre' => 'Servicio', 'cantidad' => 1, 'precio' => 1000 * $folio]],
            ]);
            $stamped = $ted->addTedToDte($xml, $sii->caf(33), $folio, '2026-12-01T09:00:00', '2026-12-01T09:00:01');
            $dtes[] = $alter($sii->signer()->signDte($stamped));
        }

        return EnvelopeBuilder::buildSet($dtes, SyntheticSii::emisorConfig(), null, new \DateTimeImmutable('2026-12-01T09:00:02'), self::RECEPTOR);
    }

    /** Verifica todas las firmas del XML y devuelve cuántas hay (falla si alguna no verifica). */
    private function verifyAll(string $xml): int
    {
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('ds', self::DSIG);
        $count = 0;
        foreach ($xpath->query('//ds:Signature') as $signature) {
            self::assertInstanceOf(\DOMElement::class, $signature);
            $id = substr((string) $xpath->evaluate('string(ds:SignedInfo/ds:Reference/@URI)', $signature), 1);
            $target = $xpath->query("//*[@ID='{$id}']")->item(0);
            self::assertInstanceOf(\DOMElement::class, $target);
            self::assertTrue(RespuestaIntercambio::verifySignature($doc, $signature, $target), "Firma de {$id}");
            $count++;
        }

        return $count;
    }

    private function xpath(string $xml): \DOMXPath
    {
        $doc = new \DOMDocument();
        $doc->loadXML($xml);
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('s', self::SII);

        return $xpath;
    }

    /** @return list<string> */
    private function values(\DOMXPath $xpath, string $query): array
    {
        $values = [];
        foreach ($xpath->query($query) as $node) {
            $values[] = $node->textContent;
        }

        return $values;
    }
}
