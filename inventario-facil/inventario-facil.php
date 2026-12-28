<?php
/**
 * Plugin Name: Inventario y Traslados Fácil
 * Description: Control de inventarios y traslados para uso en dispositivos móviles, con bitácora de auditoría y firmas dibujadas en pantalla.
 * Version: 7.6
 * Author: Carlos Santafe
 * Text Domain: inventario-facil
 */

if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'INVFACIL_VERSION', '7.6' );
define( 'INVFACIL_DIR', plugin_dir_path( __FILE__ ) );

require_once INVFACIL_DIR . 'includes/helpers.php';
require_once INVFACIL_DIR . 'includes/seven-api.php';
require_once INVFACIL_DIR . 'includes/settings.php';
require_once INVFACIL_DIR . 'includes/login.php';
require_once INVFACIL_DIR . 'includes/pdf-builders.php';
require_once INVFACIL_DIR . 'includes/descargas.php';
require_once INVFACIL_DIR . 'includes/seven-envio.php';
require_once INVFACIL_DIR . 'admin/admin-inventario.php';
require_once INVFACIL_DIR . 'admin/admin-puntos.php';
require_once INVFACIL_DIR . 'admin/admin-historico.php';
require_once INVFACIL_DIR . 'admin/admin-bodegas.php';
require_once INVFACIL_DIR . 'admin/admin-traslados-historico.php';
require_once INVFACIL_DIR . 'admin/admin-bitacora.php';
require_once INVFACIL_DIR . 'public/conversiones.php';
require_once INVFACIL_DIR . 'public/shortcodes.php';

// ========================================================================
// ACTIVACIÓN, ROLES Y ESQUEMA DE BASE DE DATOS
// ========================================================================

/** Crea/actualiza los roles. Los roles operativos no necesitan manage_options. */
function invfacil_configurar_roles() {
    $roles = array(
        'invfacil_admin'       => array( 'Administrador de Módulos', array( 'read' => true ) ),
        'invfacil_jefe'        => array( 'Jefe de Punto', array( 'read' => true ) ),
        'invfacil_verificador' => array( 'Verificador de Inventarios', array( 'read' => true ) ),
        'invfacil_auditor'     => array( 'Auditor de Módulos', array( 'read' => true, 'ver_bitacora' => true ) ),
    );
    foreach ( $roles as $slug => $def ) {
        $rol = get_role( $slug );
        if ( ! $rol ) {
            add_role( $slug, $def[0], $def[1] );
            continue;
        }
        // Migración de seguridad: versiones anteriores daban manage_options (control de ajustes del sitio).
        if ( $rol->has_cap( 'manage_options' ) ) { $rol->remove_cap( 'manage_options' ); }
    }
}

function invfacil_crear_tablas() {
    global $wpdb;
    $c = $wpdb->get_charset_collate();
    $p = $wpdb->prefix;
    require_once ABSPATH . 'wp-admin/includes/upgrade.php';

    $tablas = array();

    $tablas[] = "CREATE TABLE {$p}invfacil_puntos (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      nombre_punto varchar(255) NOT NULL,
      jefe_id bigint(20) NOT NULL,
      bodega_seven varchar(50) DEFAULT '' NOT NULL,
      PRIMARY KEY  (id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_conteos (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      punto_id mediumint(9) NOT NULL,
      verificador_id bigint(20) NOT NULL,
      jefe_id bigint(20) NOT NULL,
      fecha_asignacion datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
      estado varchar(50) DEFAULT 'pendiente' NOT NULL,
      intento int(11) DEFAULT 1 NOT NULL,
      fecha_envio_seven datetime DEFAULT NULL,
      PRIMARY KEY  (id),
      KEY verificador_estado (verificador_id,estado),
      KEY jefe_estado (jefe_id,estado)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_conteo_items (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      conteo_id mediumint(9) NOT NULL,
      codigo varchar(100) DEFAULT '' NOT NULL,
      codigo_interno varchar(100) DEFAULT '' NOT NULL,
      nombre_producto varchar(255) NOT NULL,
      cantidad_esperada float DEFAULT 0 NOT NULL,
      unidad_sistema varchar(50) DEFAULT 'Unidad' NOT NULL,
      uni_codi_seven varchar(20) DEFAULT '' NOT NULL,
      cantidad_ingresada float DEFAULT 0 NOT NULL,
      unidad_conteo varchar(50) DEFAULT 'Unidad' NOT NULL,
      cantidad float DEFAULT 0,
      fecha_vencimiento date DEFAULT NULL,
      observaciones text DEFAULT NULL,
      estado_seven varchar(20) DEFAULT '' NOT NULL,
      error_seven text DEFAULT NULL,
      PRIMARY KEY  (id),
      KEY conteo_id (conteo_id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_bodegas (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      nombre_bodega varchar(255) NOT NULL,
      responsable_id bigint(20) NOT NULL,
      PRIMARY KEY  (id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_productos_erp (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      codigo varchar(100) NOT NULL,
      nombre varchar(255) NOT NULL,
      codigo_interno varchar(100) DEFAULT '' NOT NULL,
      uni_codi_seven varchar(20) DEFAULT '' NOT NULL,
      PRIMARY KEY  (id),
      UNIQUE KEY codigo (codigo)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_traslados (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      bodega_origen_id mediumint(9) NOT NULL,
      bodega_destino_id mediumint(9) NOT NULL,
      bodega_origen_nombre varchar(255) DEFAULT '' NOT NULL,
      bodega_destino_nombre varchar(255) DEFAULT '' NOT NULL,
      motivo varchar(255) DEFAULT '' NOT NULL,
      tipo_salida varchar(255) NOT NULL,
      tipo_entrada varchar(255) NOT NULL,
      fecha_traslado datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
      estado varchar(50) DEFAULT 'pendiente_erp' NOT NULL,
      elaborador_id bigint(20) NOT NULL,
      nombre_entrega varchar(255) DEFAULT '' NOT NULL,
      nombre_recibe varchar(255) DEFAULT '' NOT NULL,
      firma_entrega longtext,
      firma_verifica longtext,
      PRIMARY KEY  (id),
      KEY elaborador_id (elaborador_id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_traslado_items (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      traslado_id mediumint(9) NOT NULL,
      producto_codigo varchar(100) NOT NULL,
      producto_nombre varchar(255) NOT NULL,
      cantidad float NOT NULL,
      unidad_medida varchar(50) NOT NULL,
      PRIMARY KEY  (id),
      KEY traslado_id (traslado_id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_bitacora (
      id bigint(20) NOT NULL AUTO_INCREMENT,
      usuario varchar(255) NOT NULL,
      rol varchar(100) NOT NULL,
      ip varchar(100) NOT NULL,
      accion text NOT NULL,
      fecha_hora datetime NOT NULL,
      PRIMARY KEY  (id),
      KEY fecha_hora (fecha_hora)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_recepciones (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      nume_erp varchar(50) NOT NULL,
      bodega_origen varchar(255) NOT NULL,
      bodega_destino varchar(255) NOT NULL,
      fecha_recepcion datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
      receptor_id bigint(20) NOT NULL,
      entregador_id bigint(20) DEFAULT 0 NOT NULL,
      nombre_recibe varchar(255) DEFAULT '' NOT NULL,
      firma_entrega longtext NOT NULL,
      firma_verifica longtext NOT NULL,
      estado_erp varchar(50) DEFAULT 'pendiente_erp' NOT NULL,
      PRIMARY KEY  (id),
      KEY nume_erp (nume_erp)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_recepcion_items (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      recepcion_id mediumint(9) NOT NULL,
      codigo varchar(100) NOT NULL,
      nombre varchar(255) NOT NULL,
      unidad varchar(50) NOT NULL,
      cant_entregada float NOT NULL,
      PRIMARY KEY  (id),
      KEY recepcion_id (recepcion_id)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_xml_pedidos (
      nume_erp varchar(50) NOT NULL,
      bodega_origen varchar(255) NOT NULL,
      bodega_destino varchar(255) NOT NULL,
      fecha_carga datetime DEFAULT CURRENT_TIMESTAMP NOT NULL,
      PRIMARY KEY  (nume_erp)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_xml_items (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      nume_erp varchar(50) NOT NULL,
      codigo varchar(100) NOT NULL,
      nombre varchar(255) NOT NULL,
      unidad varchar(50) NOT NULL,
      cant_solicitada float NOT NULL,
      PRIMARY KEY  (id),
      KEY nume_erp (nume_erp)
    ) $c;";

    $tablas[] = "CREATE TABLE {$p}invfacil_conversiones (
      id mediumint(9) NOT NULL AUTO_INCREMENT,
      unidad_toma varchar(100) NOT NULL,
      unidad_erp varchar(100) NOT NULL,
      factor decimal(16,8) NOT NULL,
      PRIMARY KEY  (id),
      KEY unidades (unidad_erp,unidad_toma)
    ) $c;";

    foreach ( $tablas as $sql ) { dbDelta( $sql ); }
}

function invfacil_activar_plugin() {
    invfacil_configurar_roles();
    invfacil_crear_tablas();

    // Migración v7: se eliminó la integración externa de firma.
    global $wpdb;
    $wpdb->query( "UPDATE {$wpdb->prefix}invfacil_conteos SET estado = 'finalizado' WHERE estado = 'enviado_azsign'" );
    $o = get_option( 'invfacil_settings', array() );
    if ( is_array( $o ) ) {
        foreach ( array_keys( $o ) as $k ) { if ( strpos( $k, 'azsign_' ) === 0 ) { unset( $o[ $k ] ); } }
        update_option( 'invfacil_settings', $o );
    }
    update_option( 'invfacil_db_version', INVFACIL_VERSION );
}
register_activation_hook( __FILE__, 'invfacil_activar_plugin' );

/** Actualiza roles y tablas solo cuando cambia la versión (no en cada carga de wp-admin). */
function invfacil_verificar_version() {
    if ( get_option( 'invfacil_db_version' ) !== INVFACIL_VERSION ) {
        invfacil_activar_plugin();
    }
}
add_action( 'admin_init', 'invfacil_verificar_version' );

// ========================================================================
// MENÚ DE ADMINISTRACIÓN
// ========================================================================
function invfacil_menu_admin() {
    if ( invfacil_puede_gestionar() ) {
        add_menu_page( 'Inventario Fácil', 'Inventarios', 'read', 'invfacil-admin', 'invfacil_pantalla_admin', 'dashicons-clipboard', 6 );
        add_submenu_page( 'invfacil-admin', 'Puntos de Atención', 'Puntos de Atención', 'read', 'invfacil-puntos', 'invfacil_pantalla_puntos' );
        add_submenu_page( 'invfacil-admin', 'Histórico Inventarios', 'Histórico', 'read', 'invfacil-historico', 'invfacil_pantalla_historico' );

        add_menu_page( 'Traslados ERP', 'Traslados ERP', 'read', 'invfacil-traslados-hist', 'invfacil_pantalla_traslados_historico', 'dashicons-migrate', 7 );
        add_submenu_page( 'invfacil-traslados-hist', 'Bodegas y Productos', 'Configuración Traslados', 'read', 'invfacil-bodegas', 'invfacil_pantalla_bodegas' );
        add_submenu_page( 'invfacil-traslados-hist', 'Recepciones ERP', 'Recepciones ERP', 'read', 'invfacil-recepciones', 'invfacil_pantalla_recepciones_historico' );
    }

    if ( invfacil_es_auditor() ) {
        add_submenu_page( 'invfacil-admin', 'Bitácora de Auditoría', '🕵️ Bitácora (Auditor)', 'read', 'invfacil-bitacora', 'invfacil_pantalla_bitacora' );
    }
}
add_action( 'admin_menu', 'invfacil_menu_admin' );

/** Los verificadores y jefes trabajan solo desde el celular (sitio público), no en wp-admin. */
function invfacil_bloquear_backend_operativos() {
    if ( is_admin() && ! wp_doing_ajax() && ! wp_doing_cron() ) {
        if ( invfacil_tiene_rol( array( 'invfacil_verificador', 'invfacil_jefe' ) ) ) {
            wp_safe_redirect( home_url() );
            exit;
        }
    }
}
add_action( 'admin_init', 'invfacil_bloquear_backend_operativos' );

// ========================================================================
// RECURSOS DEL FRONT (CSS + JS móvil)
// ========================================================================
function invfacil_cargar_recursos() {
    if ( is_admin() ) { return; }

    $css = INVFACIL_DIR . 'assets/css/invfacil-styles.css';
    $js  = INVFACIL_DIR . 'assets/js/invfacil-front.js';

    wp_enqueue_style( 'invfacil-main-styles', plugin_dir_url( __FILE__ ) . 'assets/css/invfacil-styles.css', array(), file_exists( $css ) ? filemtime( $css ) : INVFACIL_VERSION );
    wp_enqueue_script( 'invfacil-front', plugin_dir_url( __FILE__ ) . 'assets/js/invfacil-front.js', array(), file_exists( $js ) ? filemtime( $js ) : INVFACIL_VERSION, true );
    if ( is_user_logged_in() ) {
        wp_localize_script( 'invfacil-front', 'invfacil_ajax', array(
            'url'   => admin_url( 'admin-ajax.php' ),
            'nonce' => wp_create_nonce( 'invfacil_js_log' ),
        ) );
        wp_localize_script( 'invfacil-front', 'invfacil_conversiones', invfacil_conversiones_mapa() );
    }
}
add_action( 'wp_enqueue_scripts', 'invfacil_cargar_recursos' );

// ========================================================================
// REGISTRO DE ERRORES JAVASCRIPT (solo usuarios con sesión)
// ========================================================================
add_action( 'wp_ajax_invfacil_log_js_error', 'invfacil_guardar_error_js' );

function invfacil_guardar_error_js() {
    check_ajax_referer( 'invfacil_js_log', 'nonce' );

    if ( isset( $_POST['error_msg'] ) ) {
        $mensaje = substr( sanitize_text_field( wp_unslash( $_POST['error_msg'] ) ), 0, 300 );
        $agente  = isset( $_SERVER['HTTP_USER_AGENT'] ) ? substr( sanitize_text_field( wp_unslash( $_SERVER['HTTP_USER_AGENT'] ) ), 0, 200 ) : 'Desconocido';

        // Carpeta propia en uploads, sin acceso web directo.
        $up  = wp_upload_dir();
        $dir = trailingslashit( $up['basedir'] ) . 'invfacil-logs';
        if ( ! is_dir( $dir ) ) {
            wp_mkdir_p( $dir );
            file_put_contents( $dir . '/.htaccess', "Require all denied\nDeny from all\n" );
            file_put_contents( $dir . '/index.php', "<?php // Silence is golden.\n" );
        }
        $archivo = $dir . '/js-errores.log';
        if ( file_exists( $archivo ) && filesize( $archivo ) > 524288 ) {
            @rename( $archivo, $dir . '/js-errores-' . gmdate( 'Ymd-His' ) . '.log' );
        }
        $linea = '[' . gmdate( 'Y-m-d H:i:s' ) . '] user#' . get_current_user_id() . ' ' . $mensaje . ' | ' . $agente . "\n";
        file_put_contents( $archivo, $linea, FILE_APPEND | LOCK_EX );
    }
    wp_die();
}
