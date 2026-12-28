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

    global $wpdb;
    $conteo_id = absint( $_GET['enviar_seven'] );
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';
    $volver    = remove_query_arg( array( 'enviar_seven', 'invfacil_nonce' ), wp_get_referer() ? wp_get_referer() : admin_url( 'admin.php?page=invfacil-historico' ) );

    $conteo = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo ) { wp_die( 'Inventario no encontrado.', '', array( 'response' => 404 ) ); }
    if ( ! invfacil_estado_es_cerrado( $conteo->estado ) ) {
        wp_die( 'El inventario aún no ha sido terminado.', '', array( 'response' => 409 ) );
    }

    $punto = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_puntos WHERE id = %d", $conteo->punto_id ) );
    if ( ! $punto || trim( (string) $punto->bodega_seven ) === '' ) {
        wp_die( 'Esta sede no tiene configurado un código de bodega de SEVEN (en Puntos de Atención).', '', array( 'response' => 409 ) );
    }

    // Solo ítems con código real de ERP (los "sin código" quedan solo en el PDF) y que aún no se hayan enviado con éxito.
    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM $t_items WHERE conteo_id = %d AND codigo != '' AND estado_seven != 'enviado'", $conteo_id
    ) );

    if ( empty( $items ) ) {
        wp_safe_redirect( add_query_arg( array( 'seven_info' => 'nada' ), $volver ) );
        exit;
    }

    $items_validos      = array();
    $sin_codigo_interno = array();
    foreach ( $items as $it ) {
        if ( trim( (string) $it->codigo_interno ) === '' ) {
            $sin_codigo_interno[] = $it;
            continue;
        }
        $items_validos[] = array(
            'id'             => (int) $it->id,
            'codigo_interno' => $it->codigo_interno,
            'uni_codi_seven' => $it->uni_codi_seven,
            'cantidad'       => $it->cantidad,
        );
    }

    $resultados = ! empty( $items_validos ) ? invfacil_seven_enviar_ajuste( $punto->bodega_seven, $items_validos ) : array();

    if ( is_wp_error( $resultados ) ) {
        wp_die( esc_html( $resultados->get_error_message() ), 'No se pudo enviar a SEVEN', array( 'response' => 502 ) );
    }

    $ok = 0;
    $fallidos = 0;
    foreach ( $resultados as $item_id => $r ) {
        if ( $r['ok'] ) {
            $wpdb->update( $t_items, array( 'estado_seven' => 'enviado', 'error_seven' => null ), array( 'id' => $item_id ) );
            $ok++;
        } else {
            $wpdb->update( $t_items, array( 'estado_seven' => 'error', 'error_seven' => $r['error'] ), array( 'id' => $item_id ) );
            $fallidos++;
        }
    }
    foreach ( $sin_codigo_interno as $it ) {
        $wpdb->update( $t_items, array(
            'estado_seven' => 'error',
            'error_seven'  => 'No se conoce el código interno (PRO_CONT) de este producto en SEVEN. Vuelva a traer las existencias de SEVEN para esta sede e intente de nuevo.',
        ), array( 'id' => $it->id ) );
        $fallidos++;
    }

    $wpdb->update( $t_conteos, array( 'fecha_envio_seven' => current_time( 'mysql' ) ), array( 'id' => $conteo_id ) );
    invfacil_registrar_bitacora( "Envió a SEVEN el Inventario ID: #$conteo_id ($ok producto(s) OK, $fallidos con error)" );

    wp_safe_redirect( add_query_arg( array( 'seven_ok' => $ok, 'seven_fallidos' => $fallidos ), $volver ) );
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
