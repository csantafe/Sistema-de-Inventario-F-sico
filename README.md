# Inventario y Traslados Fácil (v7.6)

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

## Integración directa con SEVEN (opcional)
En *Ajustes → Inventario Fácil* se puede configurar la conexión al SQL Server de SEVEN (tipo de conexión, servidor/puerto/base de datos o DSN de ODBC, usuario, contraseña y código de empresa), con un botón para probarla.
Cada *Punto de Atención* puede llevar su código de bodega de SEVEN (`BOD_CODI`), tanto desde wp-admin (*Puntos de Atención*) como desde el panel de front-end (`[panel_admin_inventario]`, pestaña *Puntos*). Con eso:
- En *Nueva Asignación* (wp-admin y el panel de front-end) se puede usar "Traer existencias de SEVEN" en vez de subir un CSV: trae las existencias y crea la asignación directamente.
- En el *Histórico* (wp-admin y el panel de front-end, solo para el modo administrador), un inventario ya terminado puede enviarse con el botón "Enviar a SEVEN": inserta el ajuste de cada producto directamente en `IN_CCOFI`. Se intenta producto por producto (no todo-o-nada); si alguno falla, los demás igual se envían y queda disponible un informe de errores de cargue para ese inventario, con la opción de reintentar solo los que fallaron.
- El archivo .txt sigue existiendo como respaldo, no como el mecanismo principal de carga.

Esto requiere que el servidor donde corre WordPress tenga instalado el driver de PHP para SQL Server: `pdo_sqlsrv` (servidor propio) o `pdo_odbc` con FreeTDS y un DSN configurado en `.odbc.ini` (hosting compartido como Hostinger, donde `pdo_sqlsrv` no está disponible). Si falta el driver elegido, el plugin lo indica claramente en vez de fallar en silencio.
