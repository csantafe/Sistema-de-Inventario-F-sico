<?php
/**
 * Envío directo del ajuste de un conteo finalizado a SEVEN (botón "Enviar a
 * SEVEN" del histórico), y el informe de errores de cargue de ese envío.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Procesa el click en "Enviar a SEVEN": envía todos los productos pendientes de ese conteo. */
function invfacil_procesar_envio_seven() {
    if ( ! isset( $_GET['enviar_seven'] ) ) { return; }
    if ( ! is_user_logged_in() || ! invfacil_es_admin() ) { invfacil_descarga_denegada(); }
    if ( ! invfacil_nonce_valido( 'enviar_seven' ) ) {
        wp_die( 'La sesión del enlace expiró. Vuelva al histórico e intente de nuevo.', '', array( 'response' => 403 ) );
    }

    $conteo_id = absint( $_GET['enviar_seven'] );
    $volver    = remove_query_arg( array( 'enviar_seven', 'invfacil_nonce' ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=invfacil-historico' ) );

    $r = invfacil_seven_procesar_envio( $conteo_id );

    if ( 'error' === $r['estado'] ) {
        wp_die( esc_html( $r['mensaje'] ), 'No se pudo enviar a SEVEN', array( 'response' => 409 ) );
    }
    if ( 'nada' === $r['estado'] ) {
        wp_safe_redirect( add_query_arg( array( 'seven_info' => 'nada' ), $volver ) );
        exit;
    }

    wp_safe_redirect( add_query_arg( array( 'seven_ok' => $r['exito'], 'seven_fallidos' => $r['fallidos'] ), $volver ) );
    exit;
}
add_action( 'init', 'invfacil_procesar_envio_seven' );

/** Descarga el informe de errores de cargue de un envío a SEVEN. */
function invfacil_procesar_informe_seven() {
    if ( ! isset( $_GET['informe_seven'] ) ) { return; }
    invfacil_descarga_requiere_sesion();
    if ( ! invfacil_es_admin() ) { invfacil_descarga_denegada(); }

    global $wpdb;
    $conteo_id = absint( $_GET['informe_seven'] );
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';
    $errores   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE conteo_id = %d AND estado_seven = 'error'", $conteo_id ) );

    invfacil_registrar_bitacora( "Descargó el informe de errores de cargue a SEVEN del Inventario ID: #$conteo_id" );

    invfacil_limpiar_buffer();
    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="Informe_Errores_SEVEN_' . $conteo_id . '.txt"' );

    $salida = fopen( 'php://output', 'w' );
    fwrite( $salida, "Informe de errores de cargue a SEVEN - Inventario #$conteo_id\r\n" );
    fwrite( $salida, str_repeat( '-', 60 ) . "\r\n\r\n" );
    if ( empty( $errores ) ) {
        fwrite( $salida, "No hay productos con error en este momento.\r\n" );
    } else {
        foreach ( $errores as $e ) {
            fwrite( $salida, 'Código: ' . $e->codigo . ' - ' . $e->nombre_producto . "\r\n" );
            fwrite( $salida, 'Error: ' . $e->error_seven . "\r\n\r\n" );
        }
    }
    fclose( $salida );
    exit;
}
add_action( 'init', 'invfacil_procesar_informe_seven' );
