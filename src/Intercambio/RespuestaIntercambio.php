<?php

declare(strict_types=1);

namespace SiiDte\Intercambio;

use SiiDte\Exceptions\SiiException;
use SiiDte\Libro\LibroXml;
use SiiDte\Signature\XmlSigner;

/**
 * Respuestas de intercambio a un EnvioDTE recibido de otro contribuyente (etapa de intercambio de la
 * certificación y operación normal como receptor):
 *
 * 1. Recepción del envío (RespuestaDTE con RecepcionEnvio): acuse técnico del sobre y de cada DTE.
 * 2. Recibo de mercaderías o servicios (EnvioRecibos, Ley 19.983): solo de los DTE aceptados.
 * 3. Resultado comercial (RespuestaDTE con ResultadoDTE): aceptado, con discrepancias o rechazado.
 *
 * Los tres se firman con el certificado del receptor y se validan contra los XSD oficiales.
 */
final class RespuestaIntercambio
{
    private const SII = 'http://www.sii.cl/SiiDte';
    private const DSIG = 'http://www.w3.org/2000/09/xmldsig#';
    private const MAX_XML_BYTES = 5242880;

    public const DECLARACION_RECIBO = 'El acuse de recibo que se declara en este acto, de acuerdo a lo dispuesto en la letra b) del Art. 4, '
        . 'y la letra c) del Art. 5 de la Ley 19.983, acredita que la entrega de mercaderias o servicio(s) prestado(s) ha(n) sido recibido(s).';

    /** EstadoRecepEnv (RespuestaEnvioDTE_v10.xsd). */
    public const ESTADOS_ENVIO = [
        0 => 'Envio Recibido Conforme',
        1 => 'Envio Rechazado - Error de Schema',
        2 => 'Envio Rechazado - Error de Firma',
        3 => 'Envio Rechazado - RUT Receptor No Corresponde',
        90 => 'Envio Rechazado - Archivo Repetido',
        91 => 'Envio Rechazado - Archivo Ilegible',
        99 => 'Envio Rechazado - Otros',
    ];

    /** EstadoRecepDTE. */
    public const ESTADOS_RECEPCION_DTE = [
        0 => 'DTE Recibido OK',
        1 => 'DTE No Recibido - Error de Firma',
        2 => 'DTE No Recibido - Error en RUT Emisor',
        3 => 'DTE No Recibido - Error en RUT Receptor',
        4 => 'DTE No Recibido - DTE Repetido',
        99 => 'DTE No Recibido - Otros',
    ];

    /** EstadoDTE (resultado comercial). */
    public const ESTADOS_RESULTADO = [
        0 => 'DTE Aceptado OK',
        1 => 'DTE Aceptado con Discrepancias',
        2 => 'DTE Rechazado',
    ];

    /**
     * Lee un EnvioDTE y verifica sus firmas (sobre y cada DTE) y los RUT contra el receptor esperado.
     * No valida el XSD del sobre recibido ni el timbre (TED).
     *
     * Con $rechazarFirmaDte = false una firma de DTE inválida queda informada en firma_valida pero no
     * rechaza el DTE: el set de intercambio del SII rellena fecha y receptor en DTE ya firmados, así que
     * sus firmas individuales no verifican (la del sobre sí).
     *
     * @return array{
     *   set_id: string, rut_emisor: string, rut_envia: string, rut_receptor: string, digest: ?string,
     *   firma_valida: bool, estado: int, glosa: string,
     *   documentos: list<array{tipo: int, folio: int, fecha: string, rut_emisor: string, rut_receptor: string,
     *     razon_social_emisor: string, total: int, firma_valida: bool, estado_recepcion: int, glosa_recepcion: string}>
     * }
     */
    public static function leerEnvio(string $xml, string $rutReceptor, bool $rechazarFirmaDte = true): array
    {
        $rutReceptor = LibroXml::rut($rutReceptor, 'del receptor');
        if (strlen($xml) > self::MAX_XML_BYTES) {
            throw new SiiException('El sobre recibido supera el límite de 5 MiB.');
        }
        if (preg_match('/<!\s*DOCTYPE\b/i', $xml) === 1) {
            throw new SiiException('No se permiten declaraciones DTD en el XML.');
        }
        $doc = new \DOMDocument();
        $doc->preserveWhiteSpace = true;
        $previous = libxml_use_internal_errors(true);
        try {
            if (!$doc->loadXML($xml, LIBXML_NONET) || $doc->doctype !== null) {
                throw new SiiException('El archivo no es un XML legible.');
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
        }
        $root = $doc->documentElement;
        if (!$root instanceof \DOMElement || $root->localName !== 'EnvioDTE' || $root->namespaceURI !== self::SII) {
            throw new SiiException('El archivo no es un EnvioDTE del SII.');
        }
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('s', self::SII);
        $xpath->registerNamespace('ds', self::DSIG);
        $set = $xpath->query('/s:EnvioDTE/s:SetDTE')->item(0);
        if (!$set instanceof \DOMElement || $set->getAttribute('ID') === '') {
            throw new SiiException('El EnvioDTE no tiene SetDTE con ID.');
        }
        $text = static fn(string $query, ?\DOMNode $context = null): string => trim((string) $xpath->evaluate("string({$query})", $context));

        $envelopeSignature = $xpath->query('/s:EnvioDTE/ds:Signature')->item(0);
        $envelopeValid = $envelopeSignature instanceof \DOMElement && self::verifySignature($doc, $envelopeSignature, $set);
        $digest = $envelopeSignature instanceof \DOMElement ? $text('ds:SignedInfo/ds:Reference/ds:DigestValue', $envelopeSignature) : '';

        $envelopeReceiver = strtoupper($text('s:Caratula/s:RutReceptor', $set));
        $documents = [];
        $seen = [];
        foreach ($xpath->query('s:DTE', $set) as $dte) {
            $document = $xpath->query('s:Documento|s:Liquidacion|s:Exportaciones', $dte)->item(0);
            if (!$document instanceof \DOMElement) {
                continue;
            }
            $signature = $xpath->query('ds:Signature', $dte)->item(0);
            $entry = [
                'tipo' => (int) $text('s:Encabezado/s:IdDoc/s:TipoDTE', $document),
                'folio' => (int) $text('s:Encabezado/s:IdDoc/s:Folio', $document),
                'fecha' => $text('s:Encabezado/s:IdDoc/s:FchEmis', $document),
                'rut_emisor' => strtoupper($text('s:Encabezado/s:Emisor/s:RUTEmisor', $document)),
                'rut_receptor' => strtoupper($text('s:Encabezado/s:Receptor/s:RUTRecep', $document)),
                'razon_social_emisor' => $text('s:Encabezado/s:Emisor/s:RznSoc', $document),
                'total' => (int) $text('s:Encabezado/s:Totales/s:MntTotal', $document),
                'firma_valida' => $signature instanceof \DOMElement && self::verifySignature($doc, $signature, $document),
            ];
            $key = $entry['tipo'] . '-' . $entry['folio'] . '-' . $entry['rut_emisor'];
            $entry['estado_recepcion'] = match (true) {
                $rechazarFirmaDte && !$entry['firma_valida'] => 1,
                $entry['rut_emisor'] !== strtoupper($text('s:Caratula/s:RutEmisor', $set)) => 2,
                $entry['rut_receptor'] !== $rutReceptor => 3,
                isset($seen[$key]) => 4,
                default => 0,
            };
            $entry['glosa_recepcion'] = self::ESTADOS_RECEPCION_DTE[$entry['estado_recepcion']];
            $seen[$key] = true;
            $documents[] = $entry;
        }
        if ($documents === []) {
            throw new SiiException('El EnvioDTE no contiene documentos.');
        }

        $state = match (true) {
            !$envelopeValid => 2,
            $envelopeReceiver !== $rutReceptor => 3,
            default => 0,
        };

        return [
            'set_id' => $set->getAttribute('ID'),
            'rut_emisor' => strtoupper($text('s:Caratula/s:RutEmisor', $set)),
            'rut_envia' => strtoupper($text('s:Caratula/s:RutEnvia', $set)),
            'rut_receptor' => $envelopeReceiver,
            'digest' => $digest !== '' ? preg_replace('/\s+/', '', $digest) : null,
            'firma_valida' => $envelopeValid,
            'estado' => $state,
            'glosa' => self::ESTADOS_ENVIO[$state],
            'documentos' => $documents,
        ];
    }

    /**
     * Arma y firma las tres respuestas.
     *
     * @param array<string, mixed> $envio Resultado de leerEnvio()
     * @param array<string, mixed> $options rut_responde (receptor), rut_firma (titular del certificado),
     *        nombre_archivo, cod_envio, id_respuesta, recinto, fecha_recepcion, contacto{nombre,fono,mail},
     *        resultados: [ "tipo-folio" => 0|1|2 ] (por defecto: aceptado si se recibió OK, rechazado si no),
     *        glosas: [ "tipo-folio" => texto ]
     * @return array{recepcion: string, recibos: ?string, resultado: string, documentos: list<array<string, mixed>>}
     */
    public static function responder(array $envio, array $options, XmlSigner $signer, ?\DateTimeImmutable $now = null): array
    {
        $now ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Santiago'));
        $responder = LibroXml::rut($options['rut_responde'] ?? null, 'de quien responde');
        $signerRut = LibroXml::rut($options['rut_firma'] ?? null, 'de quien firma');
        $sender = LibroXml::rut($envio['rut_emisor'] ?? null, 'emisor del envío');
        $codEnvio = self::positive($options['cod_envio'] ?? 1, 'cod_envio', 10);
        $idRespuesta = self::positive($options['id_respuesta'] ?? $codEnvio, 'id_respuesta', 10);
        $documents = [];
        foreach ($envio['documentos'] as $document) {
            $key = $document['tipo'] . '-' . $document['folio'];
            $default = $document['estado_recepcion'] === 0 ? 0 : 2;
            $raw = $options['resultados'][$key] ?? $default;
            $result = is_int($raw) || (is_string($raw) && preg_match('/^\d$/D', $raw) === 1) ? (int) $raw : -1;
            if (!isset(self::ESTADOS_RESULTADO[$result])) {
                throw new SiiException("Resultado inválido para el DTE {$key}.");
            }
            if ($document['estado_recepcion'] !== 0 && $result !== 2) {
                throw new SiiException("El DTE {$key} no se recibió conforme: solo puede rechazarse.");
            }
            $gloss = trim((string) ($options['glosas'][$key] ?? ''));
            if ($gloss === '') {
                $gloss = $result === 2 && $document['estado_recepcion'] !== 0
                    ? $document['glosa_recepcion']
                    : self::ESTADOS_RESULTADO[$result];
            }
            $documents[] = $document + ['resultado' => $result, 'glosa_resultado' => mb_substr($gloss, 0, 256)];
        }

        $timestamp = $now->format('Y-m-d\TH:i:s');
        $receivedAt = (string) ($options['fecha_recepcion'] ?? $timestamp);

        // 1. Recepción del envío.
        [$doc, $result] = self::respuesta('ResultadoEnvio', $responder, $sender, $idRespuesta, 1, $options['contacto'] ?? [], $timestamp);
        $reception = self::add($doc, $result, 'RecepcionEnvio');
        self::text($doc, $reception, 'NmbEnvio', mb_substr((string) ($options['nombre_archivo'] ?? 'EnvioDTE.xml'), 0, 80));
        self::text($doc, $reception, 'FchRecep', $receivedAt);
        self::text($doc, $reception, 'CodEnvio', (string) $codEnvio);
        self::text($doc, $reception, 'EnvioDTEID', mb_substr((string) $envio['set_id'], 0, 80));
        if (!empty($envio['digest'])) {
            self::text($doc, $reception, 'Digest', (string) $envio['digest']);
        }
        self::text($doc, $reception, 'RutEmisor', $sender);
        self::text($doc, $reception, 'RutReceptor', $responder);
        self::text($doc, $reception, 'EstadoRecepEnv', (string) $envio['estado']);
        self::text($doc, $reception, 'RecepEnvGlosa', (string) $envio['glosa']);
        if ($envio['estado'] === 0) {
            self::text($doc, $reception, 'NroDTE', (string) count($documents));
            foreach ($documents as $document) {
                $node = self::add($doc, $reception, 'RecepcionDTE');
                self::documentId($doc, $node, $document);
                self::text($doc, $node, 'EstadoRecepDTE', (string) $document['estado_recepcion']);
                self::text($doc, $node, 'RecepDTEGlosa', $document['glosa_recepcion']);
            }
        }
        $recepcion = $signer->signRespuesta(self::save($doc));

        // 2. Recibos de mercaderías (solo DTE aceptados).
        $accepted = array_values(array_filter($documents, static fn(array $d): bool => $d['resultado'] !== 2));
        $recibos = null;
        if ($accepted !== []) {
            $recinto = mb_substr(trim((string) ($options['recinto'] ?? '')) ?: 'Oficina central', 0, 80);
            $signedReceipts = [];
            foreach ($accepted as $document) {
                $receipt = self::document('Recibo');
                $receipt->documentElement->setAttribute('version', '1.0');
                $body = self::add($receipt, $receipt->documentElement, 'DocumentoRecibo');
                $body->setAttribute('ID', 'R' . $document['tipo'] . 'F' . $document['folio']);
                self::text($receipt, $body, 'TipoDoc', (string) $document['tipo']);
                self::text($receipt, $body, 'Folio', (string) $document['folio']);
                self::text($receipt, $body, 'FchEmis', $document['fecha']);
                self::text($receipt, $body, 'RUTEmisor', $document['rut_emisor']);
                self::text($receipt, $body, 'RUTRecep', $document['rut_receptor']);
                self::text($receipt, $body, 'MntTotal', (string) $document['total']);
                self::text($receipt, $body, 'Recinto', $recinto);
                self::text($receipt, $body, 'RutFirma', $signerRut);
                self::text($receipt, $body, 'Declaracion', self::DECLARACION_RECIBO);
                self::text($receipt, $body, 'TmstFirmaRecibo', $timestamp);
                $signedReceipts[] = $signer->signRecibo(self::save($receipt));
            }

            $envelope = self::document('EnvioRecibos');
            $envelope->documentElement->setAttribute('version', '1.0');
            $setNode = self::add($envelope, $envelope->documentElement, 'SetRecibos');
            $setNode->setAttribute('ID', 'SetRecibos');
            $cover = self::add($envelope, $setNode, 'Caratula');
            $cover->setAttribute('version', '1.0');
            self::text($envelope, $cover, 'RutResponde', $responder);
            self::text($envelope, $cover, 'RutRecibe', $sender);
            self::contact($envelope, $cover, $options['contacto'] ?? []);
            self::text($envelope, $cover, 'TmstFirmaEnv', $timestamp);

            // Los Recibo firmados se insertan como texto: importNode agrega declaraciones de espacio de
            // nombres ("xmlns:default") que cambian su forma canónica, y formatOutput indentaría su
            // SignedInfo; ambas cosas invalidan la firma de cada recibo.
            $receiptsXml = '';
            foreach ($signedReceipts as $signedReceipt) {
                $receiptsXml .= preg_replace('/^<\?xml[^>]*\?>\s*/', '', $signedReceipt) . "\n";
            }
            $envelopeXml = self::save($envelope);
            $closing = strrpos($envelopeXml, '</SetRecibos>');
            if ($closing === false) {
                throw new SiiException('No se pudo armar el SetRecibos.');
            }
            $recibos = $signer->signEnvioRecibos(substr($envelopeXml, 0, $closing) . $receiptsXml . substr($envelopeXml, $closing));
        }

        // 3. Resultado comercial.
        [$doc, $result] = self::respuesta('ResultadoDTE', $responder, $sender, $idRespuesta + 1, count($documents), $options['contacto'] ?? [], $timestamp);
        foreach ($documents as $document) {
            $node = self::add($doc, $result, 'ResultadoDTE');
            self::documentId($doc, $node, $document);
            self::text($doc, $node, 'CodEnvio', (string) $codEnvio);
            self::text($doc, $node, 'EstadoDTE', (string) $document['resultado']);
            self::text($doc, $node, 'EstadoDTEGlosa', $document['glosa_resultado']);
            if ($document['resultado'] === 2) {
                self::text($doc, $node, 'CodRchDsc', '-1');
            }
        }
        $resultado = $signer->signRespuesta(self::save($doc));

        return ['recepcion' => $recepcion, 'recibos' => $recibos, 'resultado' => $resultado, 'documentos' => $documents];
    }

    /**
     * Verifica una firma XMLDSig (RSA-SHA1, C14N inclusivo) que referencia a $target, con la clave
     * pública del certificado incluido en KeyInfo. No valida la cadena de confianza del certificado.
     */
    public static function verifySignature(\DOMDocument $doc, \DOMElement $signature, \DOMElement $target): bool
    {
        $xpath = new \DOMXPath($doc);
        $xpath->registerNamespace('ds', self::DSIG);
        $signedInfo = $xpath->query('ds:SignedInfo', $signature)->item(0);
        $reference = $xpath->query('ds:SignedInfo/ds:Reference', $signature)->item(0);
        if (!$signedInfo instanceof \DOMElement || !$reference instanceof \DOMElement
            || $reference->getAttribute('URI') !== '#' . $target->getAttribute('ID')
        ) {
            return false;
        }
        $canonical = $target->C14N();
        $expected = preg_replace('/\s+/', '', (string) $xpath->evaluate('string(ds:DigestValue)', $reference));
        if ($canonical === false || !hash_equals((string) $expected, base64_encode(hash('sha1', $canonical, true)))) {
            return false;
        }
        $certificate = preg_replace('/\s+/', '', (string) $xpath->evaluate('string(ds:KeyInfo/ds:X509Data/ds:X509Certificate)', $signature));
        $value = base64_decode(preg_replace('/\s+/', '', (string) $xpath->evaluate('string(ds:SignatureValue)', $signature)) ?? '', true);
        $signedCanonical = $signedInfo->C14N();
        if ($certificate === '' || $value === false || $signedCanonical === false) {
            return false;
        }
        $pem = "-----BEGIN CERTIFICATE-----\n" . chunk_split((string) $certificate, 64, "\n") . "-----END CERTIFICATE-----\n";
        $key = @openssl_pkey_get_public($pem);
        $ok = $key !== false && openssl_verify($signedCanonical, $value, $key, OPENSSL_ALGO_SHA1) === 1;
        while (openssl_error_string() !== false) {
            // Limpia la cola de errores de OpenSSL.
        }

        return $ok;
    }

    /**
     * @param array<string, mixed> $contact
     * @return array{0: \DOMDocument, 1: \DOMElement}
     */
    private static function respuesta(string $id, string $responder, string $sender, int $responseId, int $details, array $contact, string $timestamp): array
    {
        $doc = self::document('RespuestaDTE');
        $doc->documentElement->setAttribute('version', '1.0');
        $result = self::add($doc, $doc->documentElement, 'Resultado');
        $result->setAttribute('ID', $id);
        $cover = self::add($doc, $result, 'Caratula');
        $cover->setAttribute('version', '1.0');
        self::text($doc, $cover, 'RutResponde', $responder);
        self::text($doc, $cover, 'RutRecibe', $sender);
        self::text($doc, $cover, 'IdRespuesta', (string) $responseId);
        self::text($doc, $cover, 'NroDetalles', (string) $details);
        self::contact($doc, $cover, $contact);
        self::text($doc, $cover, 'TmstFirmaResp', $timestamp);

        return [$doc, $result];
    }

    /** @param array<string, mixed> $contact */
    private static function contact(\DOMDocument $doc, \DOMElement $cover, array $contact): void
    {
        foreach (['nombre' => ['NmbContacto', 40], 'fono' => ['FonoContacto', 40], 'mail' => ['MailContacto', 80]] as $key => [$name, $max]) {
            $value = trim((string) ($contact[$key] ?? ''));
            if ($value !== '') {
                self::text($doc, $cover, $name, mb_substr($value, 0, $max));
            }
        }
    }

    /** @param array<string, mixed> $document */
    private static function documentId(\DOMDocument $doc, \DOMElement $node, array $document): void
    {
        self::text($doc, $node, 'TipoDTE', (string) $document['tipo']);
        self::text($doc, $node, 'Folio', (string) $document['folio']);
        self::text($doc, $node, 'FchEmis', $document['fecha']);
        self::text($doc, $node, 'RUTEmisor', $document['rut_emisor']);
        self::text($doc, $node, 'RUTRecep', $document['rut_receptor']);
        self::text($doc, $node, 'MntTotal', (string) $document['total']);
    }

    /**
     * Documento ISO-8859-1 con una línea por elemento (el SII rechaza líneas de más de 4090 caracteres).
     * Sin xmlns:xsi en la raíz: la firma de cada Recibo se calcula fuera del EnvioRecibos y el contexto de
     * espacios de nombres debe ser el mismo al verificarla dentro del sobre.
     */
    private static function document(string $rootName): \DOMDocument
    {
        $doc = new \DOMDocument('1.0', 'ISO-8859-1');
        $doc->formatOutput = true;
        $doc->appendChild($doc->createElementNS(self::SII, $rootName));

        return $doc;
    }

    private static function add(\DOMDocument $doc, \DOMElement $parent, string $name): \DOMElement
    {
        $element = $doc->createElementNS(self::SII, $name);
        $parent->appendChild($element);

        return $element;
    }

    private static function text(\DOMDocument $doc, \DOMElement $parent, string $name, string $value): void
    {
        self::add($doc, $parent, $name)->appendChild($doc->createTextNode($value));
    }

    private static function save(\DOMDocument $doc): string
    {
        $xml = $doc->saveXML();
        if ($xml === false) {
            throw new SiiException('No se pudo serializar la respuesta de intercambio.');
        }

        return $xml;
    }

    private static function positive(mixed $value, string $label, int $digits): int
    {
        $string = (string) $value;
        if (preg_match('/^[1-9]\d{0,' . ($digits - 1) . '}$/D', $string) !== 1) {
            throw new SiiException("{$label} debe ser un entero positivo de hasta {$digits} dígitos.");
        }

        return (int) $string;
    }
}
