# Inventario y Traslados Fácil (v7.0)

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

## Firma electrónica (AZSign) — opcional
Viene **desactivada**. Se activa en *Ajustes → Inventario Fácil*. Sin AZSign, el inventario queda en estado
`finalizado` y se puede descargar el PDF y el TXT para el ERP. Las credenciales pueden definirse en `wp-config.php`:

```php
define('INVFACIL_AZSIGN_ENABLED', true);
define('INVFACIL_AZSIGN_APLICATIVO', '...');
define('INVFACIL_AZSIGN_PASSWORD', '...');
define('INVFACIL_AZSIGN_CUENTA', '...');
define('INVFACIL_AZSIGN_GRUPO', '...');
// Solo si el sitio está detrás de un proxy propio y se confía en X-Forwarded-For:
// define('INVFACIL_CONFIAR_PROXY', true);
```
