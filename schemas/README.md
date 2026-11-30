# Esquemas oficiales SII

Los XSD oficiales descargados están incluidos en `schemas/sii/dte/` y `schemas/sii/envio_bol/`. La validación falla cerrada si falta un archivo o no coincide exactamente su SHA-256; no se descargan esquemas durante la ejecución.

Los ZIP se publican en la [página oficial de Formato XML del SII](https://www.sii.cl/servicios_online/3532-formato_xml-3811.html):

- DTE: <https://www.sii.cl/factura_electronica/factura_mercado/schema_dte.zip>
- Boletas: <https://www.sii.cl/factura_electronica/factura_mercado/schema_envio_bol.zip>

La página no asigna versión a estos ZIP. Para hacer reproducible el contenido observado, el validador fija los hashes SHA-256 de cada archivo extraído. Las huellas se calcularon sobre los miembros de los ZIP oficiales consultados el 2026-11-15:

| Archivo | SHA-256 |
| :--- | :--- |
| `dte/DTE_v10.xsd` | `85518401b7dddac1bc0b7b99646a1ce353a4afa645344ea5f10af3a2e6676b37` |
| `dte/EnvioDTE_v10.xsd` | `33ea8dd38c895c359dddbcd21feb5acf8a4717f7f67524a6b0dd9a83d76920eb` |
| `dte/SiiTypes_v10.xsd` | `ce9a84bde70aa9d0f9269d99acd3b0ea81d868022517ac31064b6cdfa0c45bdf` |
| `dte/xmldsignature_v10.xsd` | `427e3225cd379ae92bae464b892dbf964665af92d453ac61774cffab38b95edb` |
| `envio_bol/EnvioBOLETA_v11.xsd` | `e0fbbaf70b0ac8ea2c0ac2310edac41bdd3773cef20fccf6d97e5b92ebeedaa9` |
| `envio_bol/xmldsignature_v10.xsd` | `427e3225cd379ae92bae464b892dbf964665af92d453ac61774cffab38b95edb` |

Dependencias identificadas en `schema_dte.zip`: `dte/EnvioDTE_v10.xsd` incluye `DTE_v10.xsd` y `xmldsignature_v10.xsd`; `dte/DTE_v10.xsd` incluye `SiiTypes_v10.xsd` y `xmldsignature_v10.xsd`. `schema_envio_bol.zip` contiene `envio_bol/EnvioBOLETA_v11.xsd` y `xmldsignature_v10.xsd`.

Los archivos corresponden a los ZIP indicados en las fuentes y están dispuestos en sus directorios de perfil para que se resuelvan las dependencias relativas. `SiiSchemaValidator` comprueba el hash de todos los archivos requeridos y valida con acceso de red deshabilitado. La aceptación XSD solo confirma estructura: no acredita que las muestras sean DTE válidos, ni verifica firma, TED, FRMA, reglas tributarias, certificación o aceptación del SII.
## Libros electrónicos

Esquemas de los libros de compra y venta (IECV) y del libro de guías de despacho, descargados el 2026-11-30:

- Libros de compra y venta: <https://www.sii.cl/factura_electronica/schema_iecv.zip> → `libro_cv/`
- Libro de guías: <https://www.sii.cl/factura_electronica/schema_lgd.zip> → `libro_guia/`

| Archivo | SHA-256 |
| :--- | :--- |
| `libro_cv/LibroCV_v10.xsd` | `0ac02a666287c8b80c54843a71315a3bd5ecca7338551cf5981c5895c9d41c48` |
| `libro_cv/LceCoCertif_v10.xsd` | `3fc1c20b35e916a427a4800f8bbc3616489833784372f5bce9d3c121ca9fbde8` |
| `libro_cv/LceCal_v10.xsd` | `f0477fdf1ef69c25e3d59c979a42f6fcec048cd9c4b304fe9ac7dd74375d3fdd` |
| `libro_cv/LceSiiTypes_v10.xsd` | `fa6da99ee7a7f39fc7bcd6d75a0cb0e560699f224fbcb204dd9935cd752e95a1` |
| `libro_cv/xmldsignature_v10.xsd` | `427e3225cd379ae92bae464b892dbf964665af92d453ac61774cffab38b95edb` |
| `libro_guia/LibroGuia_v10.xsd` (parcheado) | `f048a29ef04d11fac862b6bc229fe12d104e4fb0c4cd4fdb3439449b535305e1` |
| `libro_guia/xmldsignature_v10.xsd` | `427e3225cd379ae92bae464b892dbf964665af92d453ac61774cffab38b95edb` |

**`LibroGuia_v10.xsd` está parcheado.** El original (SHA-256 `316b36122d58c999dd1fb8285c1a43009609d1f50b9d605d3d85afd4070fe949`, versión del 20-01-2004) declara `Signature` como elemento local del namespace `http://www.sii.cl/SiiDte`, por lo que ninguna firma XMLDSig real (namespace `http://www.w3.org/2000/09/xmldsig#`) valida contra él. La copia incluida cambia solo eso: declara `xmlns:ds`, importa `xmldsignature_v10.xsd` y usa `<xs:element ref="ds:Signature">`, igual que `LibroCV_v10.xsd`. El resto del esquema queda idéntico.
