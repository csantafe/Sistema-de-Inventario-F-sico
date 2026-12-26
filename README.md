# Inventario y Traslados Fácil (v7.1)

Plugin de WordPress para inventarios físicos, traslados y recepciones ERP, pensado para usarse desde el celular.

## Shortcodes
| Shortcode | Rol |
|---|---|
| `[elaborar_inventario]` | Verificador: conteo, reconteo y respaldo |
| `[historico_inventarios]` | Jefe de punto: PDFs de inventarios terminados |
| `[crear_traslado]`, `[mis_traslados]` | Traslados con doble firma en pantalla |
| `[recepcion_pedidos]`, `[mis_recepciones]` | Recepción de pedidos XML con doble firma |
| `[panel_admin_inventario]`, `[panel_auditor_inventario]` | Administración y bitácora |
| `[panel_conversiones]` | Diccionario de conversión de unidades |
| `[inventario_login]` | Formulario de ingreso (también aparece solo en cada pantalla si no hay sesión) |

## Firmas y documentos
Las firmas se dibujan en la pantalla del celular y quedan incrustadas en los PDF; no hay servicios externos de firma.
Al terminar un inventario queda en estado `finalizado`, con PDF y TXT para el ERP.
El encabezado de los formatos (organización, código, versión, fecha) se configura en *Ajustes → Inventario Fácil*.
