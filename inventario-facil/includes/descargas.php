<?php
/**
 * Descargas: PDF y archivos de exportación. Cada una exige sesión iniciada
 * y que el usuario tenga relación con el documento (o permiso de gestión).
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function invfacil_descarga_denegada() {
    wp_die( 'No tienes permiso para acceder a este documento.', 'Acceso denegado', array( 'response' => 403 ) );
}

function invfacil_descarga_requiere_sesion() {
    if ( ! is_user_logged_in() ) {
        wp_die( 'Debe iniciar sesión para descargar.', 'Sesión requerida', array( 'response' => 401 ) );
    }
}

function invfacil_limpiar_buffer() {
    while ( ob_get_level() > 0 ) { ob_end_clean(); }
}

// ------------------------------------------------------------------------
// PDF del inventario físico
// ------------------------------------------------------------------------
function invfacil_procesar_descarga_pdf() {
    if ( ! isset( $_GET['descargar_pdf_inventario'] ) ) { return; }
    invfacil_descarga_requiere_sesion();

    global $wpdb;
    $conteo_id = absint( $_GET['descargar_pdf_inventario'] );
    $conteo    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo ) { wp_die( 'Inventario no encontrado.', '', array( 'response' => 404 ) ); }
    if ( ! invfacil_puede_ver_conteo( $conteo ) ) { invfacil_descarga_denegada(); }

    $pdf = invfacil_pdf_inventario( $conteo_id );
    if ( ! $pdf ) { wp_die( 'No se pudo generar el PDF.' ); }

    invfacil_registrar_bitacora( "Descargó el PDF del Inventario ID: #$conteo_id" );
    invfacil_limpiar_buffer();
    $pdf->Output( 'D', 'Inventario_Oficial_' . $conteo_id . '.pdf' );
    exit;
}
add_action( 'init', 'invfacil_procesar_descarga_pdf' );

// ------------------------------------------------------------------------
// TXT para el ERP (inventario)
// ------------------------------------------------------------------------
function invfacil_procesar_exportacion_csv() {
    if ( ! isset( $_GET['exportar_csv_erp'] ) ) { return; }
    invfacil_descarga_requiere_sesion();

    global $wpdb;
    $conteo_id = absint( $_GET['exportar_csv_erp'] );
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';

    $conteo = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo ) { wp_die( 'Inventario no encontrado.', '', array( 'response' => 404 ) ); }
    if ( ! invfacil_puede_ver_conteo( $conteo ) ) { invfacil_descarga_denegada(); }
    if ( ! invfacil_estado_es_cerrado( $conteo->estado ) ) {
        wp_die( 'El inventario aún no ha sido terminado.', '', array( 'response' => 409 ) );
    }

    $punto       = $wpdb->get_row( $wpdb->prepare( "SELECT nombre_punto FROM $t_puntos WHERE id = %d", $conteo->punto_id ) );
    $nombre_sede = $punto ? $punto->nombre_punto : 'Sede Desconocida';
    $codigo_bodega_erp = mb_substr( trim( $nombre_sede ), 0, 4 );
    $productos   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE conteo_id = %d", $conteo_id ) );

    invfacil_registrar_bitacora( "Exportó a TXT (Formato ERP) el Inventario ID: #$conteo_id de la sede $nombre_sede" );

    invfacil_limpiar_buffer();
    nocache_headers();
    header( 'Content-Type: text/plain; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="Inventario_ERP_' . $conteo_id . '.txt"' );

    $salida = fopen( 'php://output', 'w' );
    foreach ( $productos as $p ) {
        $codigo = trim( (string) $p->codigo );
        // Un producto contado sin código de ERP no se puede exportar al ERP: queda solo en el PDF.
        if ( $codigo === '' ) { continue; }
        // SEVEN se trabaja por ahora con 2 decimales en la cantidad exportada (a confirmar con el administrador de SEVEN).
        $cantidad    = number_format( floatval( $p->cantidad ), 2, '.', '' );
        $observacion = trim( str_replace( array( "\r", "\n", "\t" ), ' ', (string) $p->observaciones ) );
        fwrite( $salida, $codigo_bodega_erp . "\t0\t" . $codigo . "\t0\t.\t" . $cantidad . "\t" . $observacion . "\t\r\n" );
    }
    fclose( $salida );
    exit;
}
add_action( 'init', 'invfacil_procesar_exportacion_csv' );

// ------------------------------------------------------------------------
// PDF del traslado
// ------------------------------------------------------------------------
function invfacil_procesar_descarga_pdf_traslado() {
    if ( ! isset( $_GET['descargar_pdf_traslado'] ) ) { return; }
    invfacil_descarga_requiere_sesion();

    global $wpdb;
    $id = absint( $_GET['descargar_pdf_traslado'] );
    $t  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_traslados WHERE id = %d", $id ) );
    if ( ! $t ) { wp_die( 'Traslado no encontrado.', '', array( 'response' => 404 ) ); }
    if ( ! invfacil_puede_ver_traslado( $t ) ) { invfacil_descarga_denegada(); }

    $pdf = invfacil_pdf_traslado( $id );
    invfacil_registrar_bitacora( "Visualizó el PDF del Traslado #TR-$id (De '{$t->bodega_origen_nombre}' a '{$t->bodega_destino_nombre}')" );
    invfacil_limpiar_buffer();
    $pdf->Output( 'I', 'Traslado_' . $id . '.pdf' );
    exit;
}
add_action( 'init', 'invfacil_procesar_descarga_pdf_traslado' );

// ------------------------------------------------------------------------
// CSV del traslado (solo gestión)
// ------------------------------------------------------------------------
function invfacil_procesar_exportacion_csv_traslado() {
    if ( ! isset( $_GET['exportar_csv_traslado'] ) ) { return; }
    invfacil_descarga_requiere_sesion();
    if ( ! invfacil_puede_gestionar() ) { invfacil_descarga_denegada(); }

    global $wpdb;
    $id = absint( $_GET['exportar_csv_traslado'] );
    $t  = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_traslados WHERE id = %d", $id ) );
    if ( ! $t ) { wp_die( 'Traslado no encontrado.', '', array( 'response' => 404 ) ); }

    $items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_traslado_items WHERE traslado_id = %d", $id ) );

    invfacil_registrar_bitacora( "Exportó a Excel el Traslado #TR-$id (De '{$t->bodega_origen_nombre}' a '{$t->bodega_destino_nombre}')" );

    invfacil_limpiar_buffer();
    nocache_headers();
    header( 'Content-Type: text/csv; charset=utf-8' );
    header( 'Content-Disposition: attachment; filename="Traslado_ERP_' . $id . '_' . gmdate( 'Ymd_Hi' ) . '.csv"' );

    $salida = fopen( 'php://output', 'w' );
    fwrite( $salida, "\xEF\xBB\xBF" );
    $f = invfacil_datos_formato();
    fputcsv( $salida, array( invfacil_csv_seguro( mb_strtoupper( $f['organizacion'] ) ), '', 'REPORTE TRASLADO DE INVENTARIOS', '', '', '', 'CODIGO: ' . invfacil_csv_seguro( $f['codigo'] ) ) );
    fputcsv( $salida, array() );
    fputcsv( $salida, array( 'TRASLADO INTERNO', '', '', 'FECHA:', date_i18n( 'd/m/Y H:i', strtotime( $t->fecha_traslado ) ) ) );
    fputcsv( $salida, array() );
    fputcsv( $salida, array( 'MOVIMIENTO DE SALIDA' ) );
    fputcsv( $salida, array( $t->tipo_salida, '', '', $t->tipo_entrada ) );
    fputcsv( $salida, array( invfacil_csv_seguro( $t->bodega_origen_nombre ), '', '', invfacil_csv_seguro( $t->bodega_destino_nombre ) ) );
    fputcsv( $salida, array() );
    fputcsv( $salida, array( 'CODIGO', 'PRODUCTO', 'CANT.', 'UND.MEDIDA', 'DEVOLUCION', 'TOTAL' ) );
    foreach ( $items as $item ) {
        fputcsv( $salida, array( invfacil_csv_seguro( $item->producto_codigo ), invfacil_csv_seguro( $item->producto_nombre ), $item->cantidad, $item->unidad_medida, '', '' ) );
    }
    fclose( $salida );
    exit;
}
add_action( 'init', 'invfacil_procesar_exportacion_csv_traslado' );

// ------------------------------------------------------------------------
// PDF de la recepción
// ------------------------------------------------------------------------
function invfacil_procesar_descarga_pdf_recepcion() {
    if ( ! isset( $_GET['descargar_pdf_recepcion'] ) ) { return; }
    invfacil_descarga_requiere_sesion();

    global $wpdb;
    $id  = absint( $_GET['descargar_pdf_recepcion'] );
    $rec = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_recepciones WHERE id = %d", $id ) );
    if ( ! $rec ) { wp_die( 'Recepción no encontrada.', '', array( 'response' => 404 ) ); }
    if ( ! invfacil_puede_ver_recepcion( $rec ) ) { invfacil_descarga_denegada(); }

    $pdf = invfacil_pdf_recepcion( $id );
    invfacil_registrar_bitacora( "Visualizó el Acta de Recepción ERP #{$rec->nume_erp}" );
    invfacil_limpiar_buffer();
    $pdf->Output( 'I', 'Recepcion_ERP_' . $rec->nume_erp . '.pdf' );
    exit;
}
add_action( 'init', 'invfacil_procesar_descarga_pdf_recepcion' );
