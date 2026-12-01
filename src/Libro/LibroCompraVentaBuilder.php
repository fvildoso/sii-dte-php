<?php

declare(strict_types=1);

namespace SiiDte\Libro;

use SiiDte\Exceptions\SiiException;

/**
 * Construye el libro electrónico de compras o ventas (IECV, LibroCV_v10.xsd) sin firmar.
 *
 * Calcula el resumen del período por tipo de documento a partir del detalle. Fírmalo con
 * XmlSigner::signLibro() y valídalo con el perfil XSD `libro_cv` antes de enviarlo.
 *
 * Cada detalle:
 *   tipo, folio, fecha (AAAA-MM-DD), rut, razon_social, exento, neto, iva, tasa_iva (19 por defecto
 *   cuando hay neto), anulado (bool), tipo_ref/folio_ref (nota de crédito o débito),
 *   anulacion_completa (bool; para emitir referencias de notas de crédito en VENTA),
 *   iva_no_recuperable: [['codigo' => 1..9, 'monto' => int]], iva_uso_comun (int),
 *   otros_impuestos: [['codigo' => int, 'tasa' => num, 'monto' => int]], total (opcional).
 *
 * El IVA de uso común y el no recuperable van en sus propios campos y no en `iva` (MntIVA es el IVA
 * con derecho a crédito). Si no se indica `total`, se calcula como exento + neto + IVA + IVA no
 * recuperable + IVA uso común + otros impuestos, descontando las retenciones (por ejemplo, el código
 * 15 de la factura de compra con retención total).
 */
final class LibroCompraVentaBuilder
{
    /** Códigos de impuesto que son retenciones y no se suman al total del documento. */
    private const RETENCIONES = [15, 30, 31, 32, 33, 34, 36, 37, 38, 39, 41, 47, 48];

    /**
     * @param array<string, mixed> $caratula rut_emisor, rut_envia, periodo, fecha_resolucion, numero_resolucion,
     *        tipo_operacion (COMPRA|VENTA), tipo_libro, tipo_envio, folio_notificacion
     * @param list<array<string, mixed>> $detalles
     * @param float|null $factorProporcionalidad Factor de proporcionalidad del IVA uso común (0.001 a 0.999)
     */
    public static function build(
        array $caratula,
        array $detalles,
        ?float $factorProporcionalidad = null,
        ?\DateTimeImmutable $timestamp = null,
    ): string {
        $operation = strtoupper((string) ($caratula['tipo_operacion'] ?? ''));
        if (!in_array($operation, ['COMPRA', 'VENTA'], true)) {
            throw new SiiException('El tipo de operación del libro debe ser COMPRA o VENTA.');
        }
        if ($detalles === []) {
            throw new SiiException('El libro debe tener al menos un documento.');
        }
        if ($factorProporcionalidad !== null && ($factorProporcionalidad <= 0 || $factorProporcionalidad >= 1)) {
            throw new SiiException('El factor de proporcionalidad del IVA debe estar entre 0 y 1.');
        }

        $lines = array_map(fn(array $detalle): array => self::normalize($detalle, $operation), $detalles);
        $xml = new LibroXml('LibroCompraVenta', 'LibroCV_v10.xsd', 'Libro' . ucfirst(strtolower($operation)));
        $xml->caratula($caratula, ['TipoOperacion' => $operation]);

        $summary = $xml->add($xml->envio, 'ResumenPeriodo');
        foreach (self::totals($lines, $factorProporcionalidad) as $total) {
            self::appendTotal($xml, $summary, $total);
        }
        foreach ($lines as $line) {
            self::appendLine($xml, $line);
        }

        return $xml->finish($timestamp);
    }

    /**
     * Resumen del período por tipo de documento, en el orden en que aparece cada tipo.
     *
     * @param list<array<string, mixed>> $lines Detalle normalizado
     * @return list<array<string, mixed>>
     */
    public static function totals(array $lines, ?float $factorProporcionalidad = null): array
    {
        $totals = [];
        foreach ($lines as $line) {
            $type = $line['tipo'];
            $total = $totals[$type] ?? [
                'tipo' => $type, 'documentos' => 0, 'anulados' => 0, 'operaciones_exentas' => 0,
                'exento' => 0, 'neto' => 0, 'iva' => 0, 'iva_no_recuperable' => [],
                'operaciones_uso_comun' => 0, 'iva_uso_comun' => 0, 'otros_impuestos' => [], 'total' => 0,
            ];
            if ($line['anulado']) {
                $total['anulados']++;
                $totals[$type] = $total;
                continue;
            }
            $total['documentos']++;
            $total['operaciones_exentas'] += $line['exento'] > 0 ? 1 : 0;
            $total['exento'] += $line['exento'];
            $total['neto'] += $line['neto'];
            $total['iva'] += $line['iva'];
            foreach ($line['iva_no_recuperable'] as $noRec) {
                $code = $noRec['codigo'];
                $total['iva_no_recuperable'][$code] ??= ['codigo' => $code, 'operaciones' => 0, 'monto' => 0];
                $total['iva_no_recuperable'][$code]['operaciones']++;
                $total['iva_no_recuperable'][$code]['monto'] += $noRec['monto'];
            }
            if ($line['iva_uso_comun'] > 0) {
                $total['operaciones_uso_comun']++;
                $total['iva_uso_comun'] += $line['iva_uso_comun'];
            }
            foreach ($line['otros_impuestos'] as $tax) {
                $code = $tax['codigo'];
                $total['otros_impuestos'][$code] ??= ['codigo' => $code, 'monto' => 0];
                $total['otros_impuestos'][$code]['monto'] += $tax['monto'];
            }
            $total['total'] += $line['total'];
            $totals[$type] = $total;
        }

        foreach ($totals as &$total) {
            if ($total['iva_uso_comun'] > 0) {
                if ($factorProporcionalidad === null) {
                    throw new SiiException('Hay documentos con IVA de uso común: indica el factor de proporcionalidad.');
                }
                $total['factor_proporcionalidad'] = $factorProporcionalidad;
                $total['credito_iva_uso_comun'] = (int) round($total['iva_uso_comun'] * $factorProporcionalidad);
            }
            $total['documentos'] += $total['anulados'];
        }
        unset($total);

        return array_values($totals);
    }

    /**
     * @param array<string, mixed> $detalle
     * @return array<string, mixed>
     */
    public static function normalize(array $detalle, string $operation = 'COMPRA'): array
    {
        $operation = strtoupper($operation);
        if (!in_array($operation, ['COMPRA', 'VENTA'], true)) {
            throw new SiiException('El tipo de operación del libro debe ser COMPRA o VENTA.');
        }
        $type = $detalle['tipo'] ?? null;
        if (!is_int($type) && !(is_string($type) && preg_match('/^\d{2,3}$/D', $type) === 1)) {
            throw new SiiException('Cada documento del libro debe indicar su tipo.');
        }
        $type = (int) $type;
        $folio = LibroXml::int($detalle['folio'] ?? null, 'folio');
        if ($folio < 1) {
            throw new SiiException("El documento tipo {$type} del libro no tiene folio.");
        }
        $label = "del documento {$type}-{$folio}";
        $hasReferenceType = isset($detalle['tipo_ref']) && $detalle['tipo_ref'] !== '';
        $hasReferenceFolio = isset($detalle['folio_ref']) && $detalle['folio_ref'] !== '';
        if ($hasReferenceType !== $hasReferenceFolio) {
            throw new SiiException("La referencia {$label} debe incluir tipo y folio.");
        }
        $hasReference = $hasReferenceType && $hasReferenceFolio;
        $isCreditNote = in_array($type, [60, 61, 112], true);
        $fullAnnulment = false;
        if ($operation === 'VENTA') {
            if (array_key_exists('anulacion_completa', $detalle) && !is_bool($detalle['anulacion_completa'])) {
                throw new SiiException("El indicador de anulación completa {$label} debe ser booleano.");
            }
            $fullAnnulment = $detalle['anulacion_completa'] ?? false;
            if ($fullAnnulment && !$isCreditNote) {
                throw new SiiException("La anulación completa {$label} solo aplica a notas de crédito.");
            }
            if ($fullAnnulment && !$hasReference) {
                throw new SiiException("La nota de crédito {$label} debe incluir su referencia para indicar anulación completa.");
            }
            if ($type === 60 && $hasReference && !array_key_exists('anulacion_completa', $detalle)) {
                throw new SiiException("La nota de crédito no electrónica {$label} debe indicar si la anulación es completa.");
            }
        }
        $line = [
            'tipo' => $type,
            'folio' => $folio,
            'anulado' => !empty($detalle['anulado']),
            'fecha' => LibroXml::date($detalle['fecha'] ?? null, $label),
            'rut' => LibroXml::rut($detalle['rut'] ?? null, $label),
            'razon_social' => LibroXml::name($detalle['razon_social'] ?? ''),
            'tipo_ref' => isset($detalle['tipo_ref']) && $detalle['tipo_ref'] !== '' ? (int) $detalle['tipo_ref'] : null,
            'folio_ref' => isset($detalle['folio_ref']) && $detalle['folio_ref'] !== '' ? LibroXml::int($detalle['folio_ref'], "de referencia {$label}") : null,
            'incluir_referencia' => $hasReference && ($operation === 'COMPRA' || ($isCreditNote && $fullAnnulment)),
            'exento' => LibroXml::int($detalle['exento'] ?? 0, "exento {$label}"),
            'neto' => LibroXml::int($detalle['neto'] ?? 0, "neto {$label}"),
            'iva' => LibroXml::int($detalle['iva'] ?? 0, "IVA {$label}"),
            'iva_uso_comun' => LibroXml::int($detalle['iva_uso_comun'] ?? 0, "IVA uso común {$label}"),
            'iva_no_recuperable' => [],
            'otros_impuestos' => [],
        ];
        $line['tasa_iva'] = $line['neto'] > 0 ? (string) ($detalle['tasa_iva'] ?? '19') : null;
        foreach ($detalle['iva_no_recuperable'] ?? [] as $noRec) {
            $code = (int) ($noRec['codigo'] ?? 0);
            if ($code < 1 || $code > 9) {
                throw new SiiException("El código de IVA no recuperable {$label} no es válido.");
            }
            $line['iva_no_recuperable'][] = ['codigo' => $code, 'monto' => LibroXml::int($noRec['monto'] ?? null, "IVA no recuperable {$label}")];
        }
        foreach ($detalle['otros_impuestos'] ?? [] as $tax) {
            $code = (int) ($tax['codigo'] ?? 0);
            if ($code < 1) {
                throw new SiiException("Un código de impuesto adicional {$label} no es válido.");
            }
            $line['otros_impuestos'][] = [
                'codigo' => $code,
                'tasa' => (string) ($tax['tasa'] ?? ''),
                'monto' => LibroXml::int($tax['monto'] ?? null, "impuesto {$code} {$label}"),
            ];
        }

        if (isset($detalle['total']) && $detalle['total'] !== '') {
            $line['total'] = LibroXml::int($detalle['total'], "total {$label}");
        } else {
            $total = $line['exento'] + $line['neto'] + $line['iva'] + $line['iva_uso_comun']
                + array_sum(array_column($line['iva_no_recuperable'], 'monto'));
            // Las retenciones (como el IVA retenido de una factura de compra) se descuentan del total.
            foreach ($line['otros_impuestos'] as $tax) {
                $total += in_array($tax['codigo'], self::RETENCIONES, true) ? -$tax['monto'] : $tax['monto'];
            }
            if ($total < 0) {
                throw new SiiException("El total calculado {$label} es negativo.");
            }
            $line['total'] = $total;
        }

        return $line;
    }

    /** @param array<string, mixed> $total */
    private static function appendTotal(LibroXml $xml, \DOMElement $summary, array $total): void
    {
        $node = $xml->add($summary, 'TotalesPeriodo');
        $xml->text($node, 'TpoDoc', (string) $total['tipo']);
        $xml->text($node, 'TotDoc', (string) $total['documentos']);
        $xml->amount($node, 'TotAnulado', $total['anulados']);
        $xml->amount($node, 'TotOpExe', $total['operaciones_exentas']);
        $xml->text($node, 'TotMntExe', (string) $total['exento']);
        $xml->text($node, 'TotMntNeto', (string) $total['neto']);
        $xml->text($node, 'TotMntIVA', (string) $total['iva']);
        foreach ($total['iva_no_recuperable'] as $noRec) {
            $noRecNode = $xml->add($node, 'TotIVANoRec');
            $xml->text($noRecNode, 'CodIVANoRec', (string) $noRec['codigo']);
            $xml->text($noRecNode, 'TotOpIVANoRec', (string) $noRec['operaciones']);
            $xml->text($noRecNode, 'TotMntIVANoRec', (string) $noRec['monto']);
        }
        if ($total['iva_uso_comun'] > 0) {
            $xml->text($node, 'TotOpIVAUsoComun', (string) $total['operaciones_uso_comun']);
            $xml->text($node, 'TotIVAUsoComun', (string) $total['iva_uso_comun']);
            $xml->text($node, 'FctProp', number_format($total['factor_proporcionalidad'], 3, '.', ''));
            $xml->text($node, 'TotCredIVAUsoComun', (string) $total['credito_iva_uso_comun']);
        }
        foreach ($total['otros_impuestos'] as $tax) {
            $taxNode = $xml->add($node, 'TotOtrosImp');
            $xml->text($taxNode, 'CodImp', (string) $tax['codigo']);
            $xml->text($taxNode, 'TotMntImp', (string) $tax['monto']);
        }
        $xml->text($node, 'TotMntTotal', (string) $total['total']);
    }

    /** @param array<string, mixed> $line */
    private static function appendLine(LibroXml $xml, array $line): void
    {
        $node = $xml->add($xml->envio, 'Detalle');
        $xml->text($node, 'TpoDoc', (string) $line['tipo']);
        $xml->text($node, 'NroDoc', (string) $line['folio']);
        if ($line['anulado']) {
            $xml->text($node, 'Anulado', 'A');
            return;
        }
        if ($line['tasa_iva'] !== null) {
            $xml->text($node, 'TasaImp', $line['tasa_iva']);
        }
        $xml->text($node, 'FchDoc', $line['fecha']);
        $xml->text($node, 'RUTDoc', $line['rut']);
        if ($line['razon_social'] !== '') {
            $xml->text($node, 'RznSoc', $line['razon_social']);
        }
        if ($line['incluir_referencia']) {
            $xml->text($node, 'TpoDocRef', (string) $line['tipo_ref']);
            $xml->text($node, 'FolioDocRef', (string) $line['folio_ref']);
        }
        if ($line['exento'] === 0 && $line['neto'] === 0 && $line['iva'] === 0) {
            // Documentos sin montos (p. ej. la NC que solo corrige texto y la ND que la anula): el SII
            // rechaza el detalle sin MntExe/MntNeto/MntIVA ("Falta [MntNeto MntExe MntIVA]").
            $xml->text($node, 'MntExe', '0');
            $xml->text($node, 'MntNeto', '0');
            $xml->text($node, 'MntIVA', '0');
        } else {
            $xml->amount($node, 'MntExe', $line['exento']);
            $xml->amount($node, 'MntNeto', $line['neto']);
            $xml->amount($node, 'MntIVA', $line['iva']);
        }
        foreach ($line['iva_no_recuperable'] as $noRec) {
            $noRecNode = $xml->add($node, 'IVANoRec');
            $xml->text($noRecNode, 'CodIVANoRec', (string) $noRec['codigo']);
            $xml->text($noRecNode, 'MntIVANoRec', (string) $noRec['monto']);
        }
        $xml->amount($node, 'IVAUsoComun', $line['iva_uso_comun']);
        foreach ($line['otros_impuestos'] as $tax) {
            $taxNode = $xml->add($node, 'OtrosImp');
            $xml->text($taxNode, 'CodImp', (string) $tax['codigo']);
            $xml->text($taxNode, 'TasaImp', $tax['tasa']);
            $xml->text($taxNode, 'MntImp', (string) $tax['monto']);
        }
        $xml->text($node, 'MntTotal', (string) $line['total']);
    }
}
