<?php

declare(strict_types=1);

namespace SiiDte\Document;

use SiiDte\Exceptions\SiiException;

/**
 * Valida DTE y sobres contra los esquemas SII fijados por SHA-256.
 *
 * La validación XSD no verifica firmas, timbres, autenticidad del CAF ni reglas tributarias.
 */
final class SiiSchemaValidator
{
    private const MAX_XML_BYTES = 5242880;

    /** @var array<string, array{directory: string, schema: string, root: string, namespace: string, files: list<string>}> */
    private const PROFILES = [
        'dte' => [
            'directory' => 'dte',
            'schema'    => 'DTE_v10.xsd',
            'root'      => 'DTE',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['DTE_v10.xsd', 'SiiTypes_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
        'envio_dte' => [
            'directory' => 'dte',
            'schema'    => 'EnvioDTE_v10.xsd',
            'root'      => 'EnvioDTE',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['EnvioDTE_v10.xsd', 'DTE_v10.xsd', 'SiiTypes_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
        'envio_boleta' => [
            'directory' => 'envio_bol',
            'schema'    => 'EnvioBOLETA_v11.xsd',
            'root'      => 'EnvioBOLETA',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['EnvioBOLETA_v11.xsd', 'xmldsignature_v10.xsd'],
        ],
        'libro_cv' => [
            'directory' => 'libro_cv',
            'schema'    => 'LibroCV_v10.xsd',
            'root'      => 'LibroCompraVenta',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['LibroCV_v10.xsd', 'LceCoCertif_v10.xsd', 'LceCal_v10.xsd', 'LceSiiTypes_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
        'libro_guia' => [
            'directory' => 'libro_guia',
            'schema'    => 'LibroGuia_v10.xsd',
            'root'      => 'LibroGuia',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['LibroGuia_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
        'respuesta_envio' => [
            'directory' => 'intercambio',
            'schema'    => 'RespuestaEnvioDTE_v10.xsd',
            'root'      => 'RespuestaDTE',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['RespuestaEnvioDTE_v10.xsd', 'SiiTypes_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
        'envio_recibos' => [
            'directory' => 'intercambio',
            'schema'    => 'EnvioRecibos_v10.xsd',
            'root'      => 'EnvioRecibos',
            'namespace' => 'http://www.sii.cl/SiiDte',
            'files'     => ['EnvioRecibos_v10.xsd', 'Recibos_v10.xsd', 'SiiTypes_v10.xsd', 'xmldsignature_v10.xsd'],
        ],
    ];

    /** @var array<string, string> */
    private const SCHEMA_SHA256 = [
        'DTE_v10.xsd'           => '85518401b7dddac1bc0b7b99646a1ce353a4afa645344ea5f10af3a2e6676b37',
        'EnvioDTE_v10.xsd'      => '33ea8dd38c895c359dddbcd21feb5acf8a4717f7f67524a6b0dd9a83d76920eb',
        'SiiTypes_v10.xsd'      => 'ce9a84bde70aa9d0f9269d99acd3b0ea81d868022517ac31064b6cdfa0c45bdf',
        'xmldsignature_v10.xsd' => '427e3225cd379ae92bae464b892dbf964665af92d453ac61774cffab38b95edb',
        'EnvioBOLETA_v11.xsd'  => 'e0fbbaf70b0ac8ea2c0ac2310edac41bdd3773cef20fccf6d97e5b92ebeedaa9',
        'LibroCV_v10.xsd'       => '0ac02a666287c8b80c54843a71315a3bd5ecca7338551cf5981c5895c9d41c48',
        'LceCoCertif_v10.xsd'   => '3fc1c20b35e916a427a4800f8bbc3616489833784372f5bce9d3c121ca9fbde8',
        'LceCal_v10.xsd'        => 'f0477fdf1ef69c25e3d59c979a42f6fcec048cd9c4b304fe9ac7dd74375d3fdd',
        'LceSiiTypes_v10.xsd'   => 'fa6da99ee7a7f39fc7bcd6d75a0cb0e560699f224fbcb204dd9935cd752e95a1',
        // Copia parcheada del XSD oficial: Signature como ds:Signature (ver schemas/README.md).
        'LibroGuia_v10.xsd'     => 'f048a29ef04d11fac862b6bc229fe12d104e4fb0c4cd4fdb3439449b535305e1',
        'RespuestaEnvioDTE_v10.xsd' => '89d1102d2d78133af077651c574a4386299d2a3c3b406f8fe9f16884f27f4f68',
        'EnvioRecibos_v10.xsd'  => '876865a1eb60def5c0109f9568ef4b6dca9301143efcbc727ab4ccc001f604e3',
        'Recibos_v10.xsd'       => '20eaf6f76fa966b90bf2a7bd17f8b373a7fcb6c60f97aae11377cb2999c57605',
    ];

    private readonly string $schemaDirectory;

    public function __construct(?string $schemaDirectory = null)
    {
        $this->schemaDirectory = $schemaDirectory
            ?? dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'schemas' . DIRECTORY_SEPARATOR . 'sii';
    }

    /** @param string $profile Perfil XSD: dte, envio_dte, envio_boleta, libro_cv, libro_guia, respuesta_envio o envio_recibos. */
    public function validate(string $xml, string $profile): void
    {
        $definition = self::PROFILES[$profile] ?? null;
        if ($definition === null) {
            throw new SiiException('Perfil XSD SII no reconocido.');
        }

        if (strlen($xml) > self::MAX_XML_BYTES) {
            throw new SiiException('El XML supera el límite local de 5 MiB.');
        }

        if (preg_match('/<!\s*DOCTYPE\b/i', $xml) === 1) {
            throw new SiiException('No se permiten declaraciones DTD en el XML.');
        }

        $previousErrorMode = libxml_use_internal_errors(true);
        libxml_clear_errors();

        try {
            $document = new \DOMDocument();
            $document->resolveExternals = false;
            $document->substituteEntities = false;

            if (!$document->loadXML($xml, LIBXML_NONET)) {
                throw new SiiException($this->diagnostic('El XML está mal formado'));
            }

            if ($document->doctype !== null) {
                throw new SiiException('No se permiten declaraciones DTD en el XML.');
            }

            $root = $document->documentElement;
            if ($root === null || $root->localName !== $definition['root'] || $root->namespaceURI !== $definition['namespace']) {
                throw new SiiException('La raíz XML no corresponde al perfil XSD seleccionado.');
            }

            $schemaPath = $this->verifiedSchemaPath($definition);
            if (!$document->schemaValidate($schemaPath, LIBXML_NONET)) {
                throw new SiiException($this->diagnostic('El XML no cumple el esquema XSD SII fijado'));
            }
        } finally {
            libxml_clear_errors();
            libxml_use_internal_errors($previousErrorMode);
        }
    }

    /**
     * @param array{directory: string, schema: string, root: string, namespace: string, files: list<string>} $definition
     */
    private function verifiedSchemaPath(array $definition): string
    {
        if (is_link($this->schemaDirectory)) {
            throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
        }

        $directory = realpath($this->schemaDirectory);
        if ($directory === false || !is_dir($directory)) {
            throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
        }

        $directoryPrefix = rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        $profilePath = $directoryPrefix . $definition['directory'];
        if (is_link($profilePath)) {
            throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
        }

        $profileDirectory = realpath($profilePath);
        if ($profileDirectory === false || !is_dir($profileDirectory)) {
            throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
        }

        $profilePrefix = rtrim($profileDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR;
        if (strncasecmp($profilePrefix, $directoryPrefix, strlen($directoryPrefix)) !== 0) {
            throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
        }

        foreach ($definition['files'] as $file) {
            $path = $profilePrefix . $file;
            $realPath = realpath($path);
            $expectedHash = self::SCHEMA_SHA256[$file] ?? null;

            if (
                $expectedHash === null
                || !is_file($path)
                || is_link($path)
                || $realPath === false
                || strncasecmp($realPath, $profilePrefix, strlen($profilePrefix)) !== 0
                || !hash_equals($expectedHash, (string) hash_file('sha256', $realPath))
            ) {
                throw new SiiException('Los esquemas XSD SII no están disponibles o su integridad no pudo verificarse.');
            }
        }

        return $profilePrefix . $definition['schema'];
    }

    private function diagnostic(string $summary): string
    {
        $error = libxml_get_errors()[0] ?? null;
        if (!$error instanceof \LibXMLError) {
            return $summary . '.';
        }

        return sprintf('%s (línea %d, columna %d, código %d).', $summary, $error->line, $error->column, $error->code);
    }
}
