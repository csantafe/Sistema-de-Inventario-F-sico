<?php
/**
 * Utilidades compartidas: permisos, nonces, validaciones, ajustes y bitácora.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

const INVFACIL_DB_VERSION = '7.0';

// ========================================================================
// ESTADOS
// ========================================================================

/** Estados en los que un inventario ya fue levantado y cerrado. */
function invfacil_estados_cerrados() {
    return array( 'finalizado' );
}

function invfacil_estado_es_cerrado( $estado ) {
    return in_array( $estado, invfacil_estados_cerrados(), true );
}

/** Fragmento SQL seguro (valores fijos) para usar en IN (...). */
function invfacil_sql_estados_cerrados() {
    return "'" . implode( "','", invfacil_estados_cerrados() ) . "'";
}

// ========================================================================
// AJUSTES
// ========================================================================

function invfacil_get_option( $clave, $defecto = '' ) {
    $opciones = get_option( 'invfacil_settings', array() );
    return ( is_array( $opciones ) && isset( $opciones[ $clave ] ) ) ? $opciones[ $clave ] : $defecto;
}

/** Datos del encabezado de los formatos impresos (se configuran en Ajustes). */
function invfacil_datos_formato() {
    return array(
        'organizacion' => invfacil_get_option( 'organizacion', get_bloginfo( 'name' ) ),
        'codigo'       => invfacil_get_option( 'formato_codigo', '' ),
        'version'      => invfacil_get_option( 'formato_version', '1' ),
        'fecha'        => invfacil_get_option( 'formato_fecha', '' ),
    );
}

/** ¿Se exige un segundo conteo (reconteo) cuando hay diferencias? Activado por defecto. */
function invfacil_exigir_reconteo() {
    return invfacil_get_option( 'exigir_reconteo', '1' ) === '1';
}

/** Diferencia máxima que se considera redondeo y no una diferencia real de conteo. */
function invfacil_tolerancia_conteo() {
    $valor = floatval( invfacil_get_option( 'tolerancia_conteo', '0.3' ) );
    return (float) apply_filters( 'invfacil_tolerancia_conteo', max( 0, $valor ) );
}

// ========================================================================
// ROLES Y PERMISOS
// ========================================================================

function invfacil_tiene_rol( $roles, $user = null ) {
    $user = $user ? $user : wp_get_current_user();
    if ( ! $user || ! $user->exists() ) { return false; }
    return (bool) array_intersect( (array) $roles, (array) $user->roles );
}

function invfacil_es_admin( $user = null ) {
    return invfacil_tiene_rol( array( 'administrator', 'invfacil_admin' ), $user );
}

function invfacil_es_auditor( $user = null ) {
    return invfacil_tiene_rol( array( 'administrator', 'invfacil_auditor' ), $user );
}

/** Administradores y auditores pueden gestionar y consultar todo. */
function invfacil_puede_gestionar( $user = null ) {
    return invfacil_es_admin( $user ) || invfacil_es_auditor( $user );
}

function invfacil_puede_ver_conteo( $conteo ) {
    if ( ! is_user_logged_in() || ! $conteo ) { return false; }
    $uid = get_current_user_id();
    return invfacil_puede_gestionar()
        || intval( $conteo->verificador_id ) === $uid
        || intval( $conteo->jefe_id ) === $uid;
}

function invfacil_puede_ver_traslado( $traslado ) {
    if ( ! is_user_logged_in() || ! $traslado ) { return false; }
    return invfacil_puede_gestionar() || intval( $traslado->elaborador_id ) === get_current_user_id();
}

function invfacil_puede_ver_recepcion( $rec ) {
    if ( ! is_user_logged_in() || ! $rec ) { return false; }
    $uid = get_current_user_id();
    return invfacil_puede_gestionar()
        || intval( $rec->receptor_id ) === $uid
        || intval( $rec->entregador_id ) === $uid;
}

/** Corta la ejecución de una pantalla de wp-admin si el usuario no puede gestionar. */
function invfacil_exigir_gestion_admin() {
    if ( ! is_user_logged_in() || ! invfacil_puede_gestionar() ) {
        wp_die( esc_html__( 'No tienes permisos suficientes para acceder a esta página.', 'inventario-facil' ), '', array( 'response' => 403 ) );
    }
}

// ========================================================================
// NONCES
// ========================================================================

function invfacil_campo_nonce( $accion ) {
    return '<input type="hidden" name="invfacil_nonce" value="' . esc_attr( wp_create_nonce( 'invfacil_' . $accion ) ) . '">';
}

/** Verifica el nonce enviado por POST o GET. */
function invfacil_nonce_valido( $accion ) {
    $nonce = '';
    if ( isset( $_REQUEST['invfacil_nonce'] ) ) {
        $nonce = sanitize_text_field( wp_unslash( $_REQUEST['invfacil_nonce'] ) );
    }
    return $nonce !== '' && wp_verify_nonce( $nonce, 'invfacil_' . $accion ) !== false;
}

/** URL de acción por GET protegida con nonce. */
function invfacil_url_accion( $accion, $args = array(), $base = '' ) {
    $base = $base ? $base : ( is_admin() ? admin_url( 'admin.php' ) : remove_query_arg( array( 'borrar', 'anular', 'del_punto', 'borrar_conv', 'invfacil_nonce' ) ) );
    return esc_url( wp_nonce_url( add_query_arg( $args, $base ), 'invfacil_' . $accion, 'invfacil_nonce' ) );
}

// ========================================================================
// MENSAJES
// ========================================================================

function invfacil_aviso( $texto, $tipo = 'ok' ) {
    $clases = array( 'ok' => 'inv-msj-ok', 'warn' => 'inv-msj-warn', 'error' => 'inv-msj-error' );
    $clase  = isset( $clases[ $tipo ] ) ? $clases[ $tipo ] : $clases['ok'];
    return '<div class="' . esc_attr( $clase ) . '" role="status">' . wp_kses_post( $texto ) . '</div>';
}

/** Evita reenvíos del formulario al recargar la página. */
function invfacil_script_limpiar_historial( $quitar_query = false ) {
    $url = $quitar_query ? 'window.location.href.split("?")[0]' : 'window.location.href';
    return '<script>if (window.history.replaceState) { window.history.replaceState(null, null, ' . $url . '); }</script>';
}

// ========================================================================
// VALIDACIONES
// ========================================================================

/**
 * Convierte "1,5", "1.5", "1.234,56" o "1,234.56" en float.
 */
function invfacil_parse_numero( $valor ) {
    $limpio = preg_replace( '/[^\d.,-]/', '', (string) $valor );
    if ( $limpio === '' || $limpio === '-' ) { return 0.0; }

    $ultimo_punto = strrpos( $limpio, '.' );
    $ultima_coma  = strrpos( $limpio, ',' );

    if ( $ultimo_punto !== false && $ultima_coma !== false ) {
        if ( $ultima_coma > $ultimo_punto ) {
            $limpio = str_replace( '.', '', $limpio );
            $limpio = str_replace( ',', '.', $limpio );
        } else {
            $limpio = str_replace( ',', '', $limpio );
        }
    } else {
        $limpio = str_replace( ',', '.', $limpio );
    }
    return floatval( $limpio );
}

/** Cantidad no negativa y acotada. */
function invfacil_parse_cantidad( $valor ) {
    $n = invfacil_parse_numero( $valor );
    if ( $n < 0 ) { $n = 0; }
    if ( $n > 99999999 ) { $n = 99999999; }
    return round( $n, 4 );
}

/** Acepta solo fechas Y-m-d reales; si no, devuelve null. */
function invfacil_parse_fecha( $valor ) {
    $valor = sanitize_text_field( (string) $valor );
    if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $valor ) ) { return null; }
    $partes = explode( '-', $valor );
    return checkdate( (int) $partes[1], (int) $partes[2], (int) $partes[0] ) ? $valor : null;
}

/**
 * Valida una firma enviada como data URI PNG (canvas). Devuelve el data URI
 * normalizado o false si no es una imagen PNG válida y razonable.
 */
function invfacil_validar_firma( $data_uri ) {
    if ( ! is_string( $data_uri ) ) { return false; }
    $data_uri = trim( $data_uri );
    if ( strlen( $data_uri ) < 500 || strlen( $data_uri ) > 700000 ) { return false; }
    if ( ! preg_match( '#^data:image/png;base64,([A-Za-z0-9+/=]+)$#', $data_uri, $m ) ) { return false; }

    $binario = base64_decode( $m[1], true );
    if ( $binario === false ) { return false; }

    $info = @getimagesizefromstring( $binario );
    if ( ! $info || $info[2] !== IMAGETYPE_PNG ) { return false; }
    if ( $info[0] < 50 || $info[1] < 20 || $info[0] > 4000 || $info[1] > 4000 ) { return false; }

    return $data_uri;
}

/** Valida un archivo CSV/XML subido: error de carga, tamaño y extensión. */
function invfacil_validar_subida( $clave, $extensiones, $max_mb = 10 ) {
    if ( empty( $_FILES[ $clave ] ) || ! isset( $_FILES[ $clave ]['error'] ) ) {
        return new WP_Error( 'sin_archivo', 'No se recibió ningún archivo.' );
    }
    $f = $_FILES[ $clave ];
    if ( $f['error'] !== UPLOAD_ERR_OK ) {
        return new WP_Error( 'error_subida', 'Error al subir el archivo (código ' . intval( $f['error'] ) . ').' );
    }
    if ( $f['size'] <= 0 || $f['size'] > $max_mb * 1024 * 1024 ) {
        return new WP_Error( 'tamano', 'El archivo está vacío o supera los ' . intval( $max_mb ) . ' MB.' );
    }
    $ext = strtolower( pathinfo( sanitize_file_name( $f['name'] ), PATHINFO_EXTENSION ) );
    if ( ! in_array( $ext, (array) $extensiones, true ) ) {
        return new WP_Error( 'extension', 'Tipo de archivo no permitido. Se esperaba: ' . implode( ', ', (array) $extensiones ) . '.' );
    }
    if ( ! is_uploaded_file( $f['tmp_name'] ) ) {
        return new WP_Error( 'origen', 'Archivo de origen no válido.' );
    }
    return $f['tmp_name'];
}

/** Detecta el separador (coma, punto y coma o tabulador) de un CSV abierto. */
function invfacil_detectar_delimitador( $handle ) {
    $primera = fgets( $handle );
    rewind( $handle );
    if ( $primera === false ) { return ','; }
    if ( strpos( $primera, ';' ) !== false ) { return ';'; }
    if ( strpos( $primera, "\t" ) !== false ) { return "\t"; }
    return ',';
}

function invfacil_texto_utf8( $texto ) {
    $texto = preg_replace( '/^\xEF\xBB\xBF/', '', (string) $texto );
    $texto = mb_convert_encoding( trim( $texto ), 'UTF-8', 'UTF-8, ISO-8859-1, Windows-1252' );
    return sanitize_text_field( $texto );
}

/** Evita que una celda se interprete como fórmula al abrir el CSV en Excel. */
function invfacil_csv_seguro( $valor ) {
    $valor = (string) $valor;
    if ( $valor !== '' && strpos( "=+-@\t\r", $valor[0] ) !== false && ! is_numeric( $valor ) ) {
        return "'" . $valor;
    }
    return $valor;
}

// ========================================================================
// ORIGEN DE LA PETICIÓN / BITÁCORA
// ========================================================================

function invfacil_ip_cliente() {
    $ip = isset( $_SERVER['REMOTE_ADDR'] ) ? sanitize_text_field( wp_unslash( $_SERVER['REMOTE_ADDR'] ) ) : '';
    // Solo se confía en X-Forwarded-For si el sitio lo declara (detrás de un proxy propio).
    if ( defined( 'INVFACIL_CONFIAR_PROXY' ) && INVFACIL_CONFIAR_PROXY && ! empty( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) {
        $lista = explode( ',', sanitize_text_field( wp_unslash( $_SERVER['HTTP_X_FORWARDED_FOR'] ) ) );
        $candidata = trim( $lista[0] );
        if ( filter_var( $candidata, FILTER_VALIDATE_IP ) ) { $ip = $candidata; }
    }
    return filter_var( $ip, FILTER_VALIDATE_IP ) ? $ip : '0.0.0.0';
}

function invfacil_registrar_bitacora( $accion ) {
    if ( ! is_user_logged_in() ) { return; }

    global $wpdb;
    $tabla = $wpdb->prefix . 'invfacil_bitacora';
    $user  = wp_get_current_user();

    $wpdb->insert( $tabla, array(
        'usuario'    => $user->user_login,
        'rol'        => implode( ', ', $user->roles ),
        'ip'         => invfacil_ip_cliente(),
        'accion'     => sanitize_text_field( $accion ),
        'fecha_hora' => current_time( 'mysql' ),
    ) );
}

/** Nombre legible de un usuario (nombre y apellido, o display_name). */
/**
 * Resuelve un producto escrito a mano por el verificador ("Agregar producto no listado").
 * Solo se reconoce como código de la base ERP cuando el texto empieza por un código real
 * (formato "codigo - nombre" existente en la base maestra); el nombre oficial de la base
 * reemplaza lo que el usuario haya escrito después del guion. En cualquier otro caso el
 * producto queda SIN código (se cuenta y aparece en el PDF, pero no se exporta al TXT
 * del ERP, que exige un código válido).
 *
 * @return array{codigo:string,nombre:string}|false
 */
function invfacil_resolver_producto_nuevo( $texto, $tabla_erp ) {
    global $wpdb;
    $texto = trim( (string) $texto );
    if ( $texto === '' ) { return false; }

    $codigo = '';
    $nombre = $texto;

    if ( strpos( $texto, ' - ' ) !== false ) {
        $cod_tentativo = trim( explode( ' - ', $texto, 2 )[0] );
        $oficial = $cod_tentativo !== '' ? $wpdb->get_var( $wpdb->prepare( "SELECT nombre FROM $tabla_erp WHERE codigo = %s", $cod_tentativo ) ) : null;
        if ( $oficial ) {
            $codigo = $cod_tentativo;
            $nombre = $oficial;
        }
    }

    return $nombre !== '' ? array( 'codigo' => $codigo, 'nombre' => $nombre ) : false;
}

/**
 * Mapa de factores de conversión entre unidades, para usarlo en el front (botón "Sumar").
 * Misma tabla y convención de mayúsculas que usa invfacil_normalizar_conteo():
 * { UNIDAD_ERP: { UNIDAD_TOMA: factor } }.
 */
function invfacil_conversiones_mapa() {
    global $wpdb;
    $tabla = $wpdb->prefix . 'invfacil_conversiones';
    $filas = $wpdb->get_results( "SELECT unidad_erp, unidad_toma, factor FROM $tabla" );
    $mapa  = array();
    if ( $filas ) {
        foreach ( $filas as $f ) {
            $mapa[ $f->unidad_erp ][ $f->unidad_toma ] = (float) $f->factor;
        }
    }
    return $mapa;
}

/**
 * Crea una asignación de inventario (conteo) y sus ítems a partir de un arreglo
 * de filas ya limpias. Lo usan tanto la carga manual de CSV como el traer
 * existencias directo de SEVEN, para no duplicar la lógica de inserción.
 *
 * Cada fila de $filas trae al menos 'codigo', 'nombre', 'cantidad' y 'unidad';
 * si viene de SEVEN también trae 'codigo_interno' (PRO_CONT) y 'uni_codi_seven'
 * (UNI_CODI), que se guardan para poder enviar el ajuste de vuelta más tarde.
 *
 * $error (opcional, por referencia) recibe el último error de BD si falló,
 * para poder mostrárselo al usuario en vez de un mensaje genérico.
 *
 * @return int|false El id del conteo creado, o false si algo falló (se revierte todo).
 */
function invfacil_crear_asignacion( $punto_id, $verificador_id, $jefe_id, $filas, &$error = null ) {
    global $wpdb;
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';

    $wpdb->query( 'START TRANSACTION' );
    $ok = false !== $wpdb->insert( $t_conteos, array(
        'punto_id' => $punto_id, 'verificador_id' => $verificador_id, 'jefe_id' => $jefe_id,
        'fecha_asignacion' => current_time( 'mysql' ), 'estado' => 'pendiente', 'intento' => 1,
    ) );
    $conteo_id = (int) $wpdb->insert_id;

    foreach ( $filas as $f ) {
        if ( ! $ok ) { break; }
        $ok = false !== $wpdb->insert( $t_items, array(
            'conteo_id'          => $conteo_id,
            'codigo'             => $f['codigo'],
            'codigo_interno'     => isset( $f['codigo_interno'] ) ? $f['codigo_interno'] : '',
            'nombre_producto'    => invfacil_utf8_seguro( $f['nombre'] ),
            'cantidad_esperada'  => $f['cantidad'],
            'unidad_sistema'     => $f['unidad'],
            'uni_codi_seven'     => isset( $f['uni_codi_seven'] ) ? $f['uni_codi_seven'] : '',
            'cantidad_ingresada' => 0,
            'unidad_conteo'      => $f['unidad'],
            'cantidad'           => 0,
        ) );
    }

    if ( $ok && $conteo_id ) {
        $wpdb->query( 'COMMIT' );
        return $conteo_id;
    }
    $error = $wpdb->last_error;
    $wpdb->query( 'ROLLBACK' );
    return false;
}

/**
 * Convierte a UTF-8 válido un texto que puede venir en otra codificación
 * (por ejemplo, nombres de SEVEN leídos por ODBC/FreeTDS, que suelen llegar
 * en Windows-1252/Latin-1 y rompen $wpdb->insert si se guardan tal cual).
 * Si el texto ya es UTF-8 válido, lo devuelve sin cambios.
 */
function invfacil_utf8_seguro( $valor ) {
    $valor = (string) $valor;
    if ( $valor === '' ) { return $valor; }
    if ( function_exists( 'mb_check_encoding' ) && mb_check_encoding( $valor, 'UTF-8' ) ) {
        return $valor;
    }
    if ( function_exists( 'mb_convert_encoding' ) ) {
        $convertido = @mb_convert_encoding( $valor, 'UTF-8', 'Windows-1252' );
        if ( is_string( $convertido ) && $convertido !== '' ) { return $convertido; }
    }
    if ( function_exists( 'iconv' ) ) {
        $convertido = @iconv( 'Windows-1252', 'UTF-8//IGNORE', $valor );
        if ( is_string( $convertido ) ) { return $convertido; }
    }
    // Último recurso: quitar los bytes que no forman UTF-8 válido para no romper el insert.
    return function_exists( 'mb_convert_encoding' ) ? mb_convert_encoding( $valor, 'UTF-8', 'UTF-8' ) : preg_replace( '/[\x80-\xFF]/', '', $valor );
}

function invfacil_nombre_usuario( $user ) {
    if ( ! $user ) { return ''; }
    $nombre = trim( $user->first_name . ' ' . $user->last_name );
    return $nombre !== '' ? $nombre : $user->display_name;
}
