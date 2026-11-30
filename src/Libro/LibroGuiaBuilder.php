<?php

declare(strict_types=1);

namespace SiiDte\Libro;

use SiiDte\Exceptions\SiiException;

/**
 * Construye el libro electrónico de guías de despacho (LibroGuia_v10.xsd) sin firmar.
 *
 * Calcula el resumen del período: guías de venta (TpoOper 1) y su monto, guías anuladas y los
 * traslados que no son venta agrupados por tipo. Fírmalo con XmlSigner::signLibro() y valídalo con
 * el perfil XSD `libro_guia`.
 *
 * Cada detalle:
 *   folio, fecha (AAAA-MM-DD), tipo_operacion (IndTraslado 1..7), rut, razon_social, neto, iva,
 *   tasa_iva (19 por defecto cuando hay neto), total, anulado (1: antes de enviarla al SII,
 *   2: después de enviarla), y si la guía se facturó: tipo_ref, folio_ref, fecha_ref.
 */
final class LibroGuiaBuilder
{
    /**
     * @param array<string, mixed> $caratula rut_emisor, rut_envia, periodo, fecha_resolucion, numero_resolucion,
     *        tipo_envio, folio_notificacion
     * @param list<array<string, mixed>> $detalles
     */
    public static function build(array $caratula, array $detalles, ?\DateTimeImmutable $timestamp = null): string
    {
        if ($detalles === []) {
            throw new SiiException('El libro de guías debe tener al menos una guía.');
        }
        $lines = array_map(fn(array $detalle): array => self::normalize($detalle), $detalles);

        $xml = new LibroXml('LibroGuia', 'LibroGuia_v10.xsd', 'LibroGuia');
        $xml->caratula(['tipo_libro' => 'ESPECIAL'] + $caratula);

        $summary = self::totals($lines);
        $node = $xml->add($xml->envio, 'ResumenPeriodo');
        $xml->amount($node, 'TotFolAnulado', $summary['folios_anulados']);
        $xml->amount($node, 'TotGuiaAnulada', $summary['guias_anuladas']);
        $xml->text($node, 'TotGuiaVenta', (string) $summary['guias_venta']);
        $xml->text($node, 'TotMntGuiaVta', (string) $summary['monto_venta']);
        foreach ($summary['traslados'] as $transfer) {
            $transferNode = $xml->add($node, 'TotTraslado');
            $xml->text($transferNode, 'TpoTraslado', (string) $transfer['tipo']);
            $xml->text($transferNode, 'CantGuia', (string) $transfer['cantidad']);
            $xml->text($transferNode, 'MntGuia', (string) $transfer['monto']);
        }

        foreach ($lines as $line) {
            $detail = $xml->add($xml->envio, 'Detalle');
            $xml->text($detail, 'Folio', (string) $line['folio']);
            if ($line['anulado'] !== null) {
                $xml->text($detail, 'Anulado', (string) $line['anulado']);
            }
            $xml->text($detail, 'TpoOper', (string) $line['tipo_operacion']);
            $xml->text($detail, 'FchDoc', $line['fecha']);
            $xml->text($detail, 'RUTDoc', $line['rut']);
            if ($line['razon_social'] !== '') {
                $xml->text($detail, 'RznSoc', $line['razon_social']);
            }
            $xml->amount($detail, 'MntNeto', $line['neto']);
            if ($line['tasa_iva'] !== null) {
                $xml->text($detail, 'TasaImp', $line['tasa_iva']);
            }
            $xml->amount($detail, 'IVA', $line['iva']);
            $xml->text($detail, 'MntTotal', (string) $line['total']);
            if ($line['tipo_ref'] !== null) {
                $xml->text($detail, 'TpoDocRef', (string) $line['tipo_ref']);
                $xml->text($detail, 'FolioDocRef', (string) $line['folio_ref']);
                $xml->text($detail, 'FchDocRef', $line['fecha_ref']);
            }
        }

        return $xml->finish($timestamp);
    }

    /**
     * Las guías anuladas no se suman a las de venta ni a los traslados.
     *
     * @param list<array<string, mixed>> $lines Detalle normalizado
     * @return array{folios_anulados: int, guias_anuladas: int, guias_venta: int, monto_venta: int, traslados: list<array{tipo: int, cantidad: int, monto: int}>}
     */
    public static function totals(array $lines): array
    {
        $summary = ['folios_anulados' => 0, 'guias_anuladas' => 0, 'guias_venta' => 0, 'monto_venta' => 0, 'traslados' => []];
        foreach ($lines as $line) {
            if ($line['anulado'] === 1) {
                $summary['folios_anulados']++;
            } elseif ($line['anulado'] === 2) {
                $summary['guias_anuladas']++;
            } elseif ($line['tipo_operacion'] === 1) {
                $summary['guias_venta']++;
                $summary['monto_venta'] += $line['total'];
            } else {
                $type = $line['tipo_operacion'];
                $summary['traslados'][$type] ??= ['tipo' => $type, 'cantidad' => 0, 'monto' => 0];
                $summary['traslados'][$type]['cantidad']++;
                $summary['traslados'][$type]['monto'] += $line['total'];
            }
        }
        ksort($summary['traslados']);
        $summary['traslados'] = array_values($summary['traslados']);

        return $summary;
    }

    /**
     * @param array<string, mixed> $detalle
     * @return array<string, mixed>
     */
    public static function normalize(array $detalle): array
    {
        $folio = LibroXml::int($detalle['folio'] ?? null, 'folio de la guía');
        if ($folio < 1) {
            throw new SiiException('Cada guía del libro debe tener folio.');
        }
        $label = "de la guía {$folio}";
        $operation = (int) ($detalle['tipo_operacion'] ?? 0);
        if ($operation < 1 || $operation > 7) {
            throw new SiiException("El tipo de traslado {$label} debe estar entre 1 y 7.");
        }
        $cancelled = $detalle['anulado'] ?? null;
        if ($cancelled !== null && !in_array((int) $cancelled, [1, 2], true)) {
            throw new SiiException("El estado de anulación {$label} debe ser 1 o 2.");
        }
        $line = [
            'folio' => $folio,
            'anulado' => $cancelled === null ? null : (int) $cancelled,
            'tipo_operacion' => $operation,
            'fecha' => LibroXml::date($detalle['fecha'] ?? null, $label),
            'rut' => LibroXml::rut($detalle['rut'] ?? null, $label),
            'razon_social' => LibroXml::name($detalle['razon_social'] ?? ''),
            'neto' => LibroXml::int($detalle['neto'] ?? 0, "neto {$label}"),
            'iva' => LibroXml::int($detalle['iva'] ?? 0, "IVA {$label}"),
            'tipo_ref' => null,
            'folio_ref' => null,
            'fecha_ref' => null,
        ];
        $line['tasa_iva'] = $line['neto'] > 0 ? (string) ($detalle['tasa_iva'] ?? '19') : null;
        $line['total'] = isset($detalle['total']) && $detalle['total'] !== ''
            ? LibroXml::int($detalle['total'], "total {$label}")
            : $line['neto'] + $line['iva'];
        if (!empty($detalle['folio_ref'])) {
            $line['tipo_ref'] = (int) ($detalle['tipo_ref'] ?? 33);
            $line['folio_ref'] = LibroXml::int($detalle['folio_ref'], "de la factura {$label}");
            $line['fecha_ref'] = LibroXml::date($detalle['fecha_ref'] ?? null, "de la factura {$label}");
        }

        return $line;
    }
}
