<?php

declare(strict_types=1);

namespace SiiDte\Libro;

use SiiDte\Exceptions\SiiException;
use SiiDte\Utils\RutHelper;

/**
 * Piezas comunes de los libros electrónicos (LibroCompraVenta y LibroGuia): documento ISO-8859-1,
 * carátula, normalización de RUT y montos.
 *
 * @internal
 */
final class LibroXml
{
    public const SII_NAMESPACE = 'http://www.sii.cl/SiiDte';
    private const XSI_NAMESPACE = 'http://www.w3.org/2001/XMLSchema-instance';

    public readonly \DOMDocument $document;
    public readonly \DOMElement $root;
    public readonly \DOMElement $envio;

    public function __construct(string $rootName, string $schemaFile, string $id)
    {
        $this->document = new \DOMDocument('1.0', 'ISO-8859-1');
        // Una línea por elemento: el SII rechaza envíos con líneas de más de 4090 caracteres (CHR-00002).
        $this->document->formatOutput = true;
        $this->root = $this->document->createElementNS(self::SII_NAMESPACE, $rootName);
        $this->root->setAttributeNS('http://www.w3.org/2000/xmlns/', 'xmlns:xsi', self::XSI_NAMESPACE);
        $this->root->setAttributeNS(self::XSI_NAMESPACE, 'xsi:schemaLocation', self::SII_NAMESPACE . ' ' . $schemaFile);
        $this->root->setAttribute('version', '1.0');
        $this->document->appendChild($this->root);
        $this->envio = $this->add($this->root, 'EnvioLibro');
        $this->envio->setAttribute('ID', $id);
    }

    /**
     * Carátula común. Los campos propios de cada libro (TipoOperacion) se insertan con $extra
     * en la posición que exige su XSD.
     *
     * @param array<string, mixed> $caratula rut_emisor, rut_envia, periodo (AAAA-MM), fecha_resolucion,
     *        numero_resolucion, tipo_libro (ESPECIAL), tipo_envio (TOTAL), folio_notificacion
     * @param array<string, string> $extra Elementos que van entre NroResol y TipoLibro
     */
    public function caratula(array $caratula, array $extra = []): void
    {
        $node = $this->add($this->envio, 'Caratula');
        $period = (string) ($caratula['periodo'] ?? '');
        if (preg_match('/^\d{4}-(0[1-9]|1[0-2])$/D', $period) !== 1) {
            throw new SiiException('El período tributario del libro debe tener formato AAAA-MM.');
        }
        $resolutionDate = (string) ($caratula['fecha_resolucion'] ?? '');
        $parsedDate = \DateTimeImmutable::createFromFormat('!Y-m-d', $resolutionDate);
        if ($parsedDate === false || $parsedDate->format('Y-m-d') !== $resolutionDate) {
            throw new SiiException('La fecha de resolución del libro no es válida.');
        }
        $resolution = $caratula['numero_resolucion'] ?? null;
        if (!is_int($resolution) && !(is_string($resolution) && preg_match('/^\d+$/D', $resolution) === 1)) {
            throw new SiiException('El número de resolución del libro no es válido.');
        }
        $bookType = (string) ($caratula['tipo_libro'] ?? 'ESPECIAL');
        $notification = $caratula['folio_notificacion'] ?? ($bookType === 'ESPECIAL' ? 1 : null);
        if ($notification !== null && preg_match('/^[1-9]\d{0,9}$/D', (string) $notification) !== 1) {
            throw new SiiException('El folio de notificación del libro debe ser un entero positivo.');
        }

        $this->text($node, 'RutEmisorLibro', self::rut($caratula['rut_emisor'] ?? null, 'emisor del libro'));
        $this->text($node, 'RutEnvia', self::rut($caratula['rut_envia'] ?? ($caratula['rut_emisor'] ?? null), 'de quien envía'));
        $this->text($node, 'PeriodoTributario', $period);
        $this->text($node, 'FchResol', $resolutionDate);
        $this->text($node, 'NroResol', (string) (int) $resolution);
        foreach ($extra as $name => $value) {
            $this->text($node, $name, $value);
        }
        $this->text($node, 'TipoLibro', $bookType);
        $this->text($node, 'TipoEnvio', (string) ($caratula['tipo_envio'] ?? 'TOTAL'));
        if ($notification !== null) {
            $this->text($node, 'FolioNotificacion', (string) $notification);
        }
    }

    public function finish(?\DateTimeImmutable $timestamp): string
    {
        $timestamp ??= new \DateTimeImmutable('now', new \DateTimeZone('America/Santiago'));
        $this->text($this->envio, 'TmstFirma', $timestamp->format('Y-m-d\\TH:i:s'));
        $xml = $this->document->saveXML();
        if ($xml === false) {
            throw new SiiException('No se pudo serializar el libro electrónico.');
        }

        return $xml;
    }

    public function add(\DOMElement $parent, string $name): \DOMElement
    {
        $element = $this->document->createElementNS(self::SII_NAMESPACE, $name);
        $parent->appendChild($element);

        return $element;
    }

    public function text(\DOMElement $parent, string $name, string $value): \DOMElement
    {
        $element = $this->add($parent, $name);
        $element->appendChild($this->document->createTextNode($value));

        return $element;
    }

    /** Agrega el elemento solo si el monto es distinto de cero. */
    public function amount(\DOMElement $parent, string $name, int $value): void
    {
        if ($value !== 0) {
            $this->text($parent, $name, (string) $value);
        }
    }

    /** RUT en el formato del SII: 12345678-9, sin puntos y con K mayúscula. */
    public static function rut(mixed $value, string $label): string
    {
        $rut = strtoupper(preg_replace('/[.\s]/', '', (string) $value) ?? '');
        if (!RutHelper::validate($rut)) {
            throw new SiiException("El RUT {$label} no es válido.");
        }
        $rut = str_contains($rut, '-') ? $rut : substr($rut, 0, -1) . '-' . substr($rut, -1);

        return ltrim($rut, '0');
    }

    /** Monto entero no negativo (pesos). */
    public static function int(mixed $value, string $label): int
    {
        if ($value === null || $value === '') {
            return 0;
        }
        if (is_int($value)) {
            $int = $value;
        } elseif (is_string($value) && preg_match('/^\d+$/D', $value) === 1) {
            $int = (int) $value;
        } elseif (is_float($value) && floor($value) === $value) {
            $int = (int) $value;
        } else {
            throw new SiiException("El monto {$label} debe ser un entero en pesos.");
        }
        if ($int < 0) {
            throw new SiiException("El monto {$label} no puede ser negativo.");
        }

        return $int;
    }

    public static function date(mixed $value, string $label): string
    {
        $date = (string) $value;
        $parsed = \DateTimeImmutable::createFromFormat('!Y-m-d', $date);
        if ($parsed === false || $parsed->format('Y-m-d') !== $date) {
            throw new SiiException("La fecha {$label} debe tener formato AAAA-MM-DD.");
        }

        return $date;
    }

    /** Razón social recortada a los 50 caracteres que permiten los XSD de libros. */
    public static function name(mixed $value): string
    {
        return mb_substr(trim((string) $value), 0, 50, 'UTF-8');
    }
}
