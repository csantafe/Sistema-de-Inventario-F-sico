<?php
/**
 * Generación de PDFs (FPDF). Un único constructor por documento, usado tanto
 * al crear el registro como al descargarlo después.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function invfacil_cargar_fpdf() {
    if ( ! class_exists( 'FPDF' ) ) {
        require_once plugin_dir_path( __FILE__ ) . 'fpdf/fpdf.php';
    }
}

/** Texto UTF-8 a la codificación que entiende FPDF (sin utf8_decode, obsoleto en PHP 8.2). */
function invfacil_pdf_txt( $texto ) {
    return mb_convert_encoding( (string) $texto, 'ISO-8859-1', 'UTF-8' );
}

function invfacil_pdf_corto( $texto, $max ) {
    $texto = (string) $texto;
    return mb_strlen( $texto ) > $max ? mb_substr( $texto, 0, $max ) . '...' : $texto;
}

/** Inserta una firma (data URI PNG ya validada) en el PDF. */
function invfacil_pdf_firma( $pdf, $data_uri, $x, $y, $w, $h ) {
    $firma = invfacil_validar_firma( $data_uri );
    if ( ! $firma ) { return; }

    $binario = base64_decode( substr( $firma, strlen( 'data:image/png;base64,' ) ), true );
    $tmp     = wp_tempnam( 'invfacil-firma' );
    if ( ! $tmp || $binario === false ) { return; }

    file_put_contents( $tmp, $binario );
    try {
        $pdf->Image( $tmp, $x, $y, $w, $h, 'PNG' );
    } catch ( Exception $e ) {
        // Una firma ilegible no debe impedir generar el documento.
    }
    @unlink( $tmp );
}

/** Encabezado institucional común a los formatos de traslado. */
function invfacil_pdf_encabezado_traslado( $pdf ) {
    $y = $pdf->GetY();
    $pdf->SetFont( 'Arial', 'B', 10 );
    $pdf->Cell( 35, 15, 'CLUB MILITAR', 1, 0, 'C' );
    $pdf->Cell( 80, 15, 'REPORTE TRASLADO DE INVENTARIOS', 1, 0, 'C' );
    $pdf->SetFont( 'Arial', '', 8 );
    $pdf->MultiCell( 50, 5, invfacil_pdf_txt( "CÓDIGO: AB-P10-F02\nVERSION: 1\nFECHA: 25/01/2022" ), 1, 'L' );
    $pdf->SetXY( $pdf->GetX(), $y + 15 );
}

// ========================================================================
// INVENTARIO FÍSICO
// ========================================================================

/** @return FPDF|null */
function invfacil_pdf_inventario( $conteo_id ) {
    global $wpdb;
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';

    $conteo = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo ) { return null; }

    $punto     = $wpdb->get_row( $wpdb->prepare( "SELECT nombre_punto FROM $t_puntos WHERE id = %d", $conteo->punto_id ) );
    $productos = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE conteo_id = %d ORDER BY nombre_producto ASC", $conteo_id ) );
    $verif     = get_userdata( intval( $conteo->verificador_id ) );
    $jefe      = intval( $conteo->jefe_id ) > 0 ? get_userdata( intval( $conteo->jefe_id ) ) : false;

    invfacil_cargar_fpdf();
    $pdf = new FPDF( 'P', 'mm', 'A4' );
    $pdf->SetMargins( 25, 15, 12 );
    $pdf->SetAutoPageBreak( true, 15 );
    $pdf->AddPage();

    $pdf->SetFont( 'Arial', 'B', 15 );
    $pdf->Cell( 0, 10, invfacil_pdf_txt( 'REPORTE OFICIAL DE INVENTARIO FÍSICO' ), 0, 1, 'C' );
    $pdf->Ln( 3 );

    $datos = array(
        'Punto de Atención'        => $punto ? $punto->nombre_punto : 'Sede Desconocida',
        'Verificador (Elaboró)'    => $verif ? $verif->display_name : 'Usuario Borrado',
        'Jefe de Punto (Revisa)'   => $jefe ? $jefe->display_name : 'No Asignado',
        'Fecha de Levantamiento'   => date_i18n( 'd/m/Y H:i', strtotime( $conteo->fecha_asignacion ) ),
        'Inventario N.°'           => '#' . intval( $conteo->id ),
    );
    foreach ( $datos as $etiqueta => $valor ) {
        $pdf->SetFont( 'Arial', 'B', 10 );
        $pdf->Cell( 50, 7, invfacil_pdf_txt( $etiqueta . ':' ), 0, 0 );
        $pdf->SetFont( 'Arial', '', 10 );
        $pdf->Cell( 0, 7, invfacil_pdf_txt( $valor ), 0, 1 );
    }
    $pdf->Ln( 5 );

    // Anchos: 24 + 74 + 24 + 24 = 146 (ancho útil A4 con márgenes 25/12 = 173; deja espacio a la fecha)
    $cabecera = function () use ( $pdf ) {
        $pdf->SetFont( 'Arial', 'B', 8 );
        $pdf->SetFillColor( 226, 232, 240 );
        $pdf->Cell( 24, 7, 'CODIGO', 1, 0, 'C', true );
        $pdf->Cell( 70, 7, 'PRODUCTO', 1, 0, 'C', true );
        $pdf->Cell( 28, 7, 'CANTIDAD', 1, 0, 'C', true );
        $pdf->Cell( 25, 7, 'UNIDAD', 1, 0, 'C', true );
        $pdf->Cell( 26, 7, 'VENCE', 1, 1, 'C', true );
    };
    $cabecera();

    $pdf->SetFont( 'Arial', '', 8 );
    foreach ( $productos as $p ) {
        if ( $pdf->GetY() > 265 ) {
            $pdf->AddPage();
            $cabecera();
            $pdf->SetFont( 'Arial', '', 8 );
        }
        $pdf->Cell( 24, 7, invfacil_pdf_txt( invfacil_pdf_corto( $p->codigo, 14 ) ), 1, 0, 'C' );
        $pdf->Cell( 70, 7, invfacil_pdf_txt( invfacil_pdf_corto( $p->nombre_producto, 42 ) ), 1, 0, 'L' );
        $pdf->Cell( 28, 7, floatval( $p->cantidad ), 1, 0, 'C' );
        $pdf->Cell( 25, 7, invfacil_pdf_txt( invfacil_pdf_corto( $p->unidad_conteo, 14 ) ), 1, 0, 'C' );
        $pdf->Cell( 26, 7, ! empty( $p->fecha_vencimiento ) ? date_i18n( 'd/m/Y', strtotime( $p->fecha_vencimiento ) ) : '-', 1, 1, 'C' );

        if ( ! empty( $p->observaciones ) ) {
            $pdf->SetFont( 'Arial', 'I', 7 );
            $pdf->MultiCell( 173, 5, invfacil_pdf_txt( 'Observaciones: ' . $p->observaciones ), 1, 'L' );
            $pdf->SetFont( 'Arial', '', 8 );
        }
    }

    return $pdf;
}

// ========================================================================
// TRASLADO
// ========================================================================

/** @return FPDF|null */
function invfacil_pdf_traslado( $traslado_id ) {
    global $wpdb;
    $t_tras  = $wpdb->prefix . 'invfacil_traslados';
    $t_items = $wpdb->prefix . 'invfacil_traslado_items';

    $t = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_tras WHERE id = %d", $traslado_id ) );
    if ( ! $t ) { return null; }
    $items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE traslado_id = %d", $traslado_id ) );

    $n_origen  = ! empty( $t->bodega_origen_nombre ) ? $t->bodega_origen_nombre : 'Bodega No Identificada';
    $n_destino = ! empty( $t->bodega_destino_nombre ) ? $t->bodega_destino_nombre : 'Bodega No Identificada';

    invfacil_cargar_fpdf();
    $pdf = new FPDF( 'P', 'mm', 'A4' );
    $pdf->SetMargins( 35, 10, 10 );
    $pdf->AddPage();
    invfacil_pdf_encabezado_traslado( $pdf );

    $pdf->Ln( 5 );
    $pdf->SetFont( 'Arial', 'B', 9 );
    $pdf->Cell( 25, 8, 'MOTIVO:', 1, 0, 'C' );
    $pdf->SetFont( 'Arial', '', 9 );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( invfacil_pdf_corto( ! empty( $t->motivo ) ? $t->motivo : 'Traslado Interno', 48 ) ), 1, 0, 'L' );
    $pdf->SetFont( 'Arial', 'B', 9 );
    $pdf->Cell( 20, 8, 'FECHA:', 1, 0, 'C' );
    $pdf->SetFont( 'Arial', '', 9 );
    $pdf->Cell( 30, 8, date_i18n( 'd/m/Y', strtotime( $t->fecha_traslado ) ), 1, 1, 'C' );

    $pdf->Ln( 5 );
    $pdf->SetFont( 'Arial', 'B', 9 );
    $pdf->Cell( 165, 8, 'MOVIMIENTO DE SALIDA', 1, 1, 'C' );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( $t->tipo_salida ), 1, 0, 'C' );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( $t->tipo_entrada ), 1, 1, 'C' );
    $pdf->SetFont( 'Arial', '', 8 );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( invfacil_pdf_corto( $n_origen, 42 ) ), 1, 0, 'C' );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( invfacil_pdf_corto( $n_destino, 42 ) ), 1, 1, 'C' );

    $cabecera = function () use ( $pdf ) {
        $pdf->SetFont( 'Arial', 'B', 8 );
        $pdf->Cell( 25, 8, 'CODIGO', 1, 0, 'C' );
        $pdf->Cell( 70, 8, 'PRODUCTO', 1, 0, 'C' );
        $pdf->Cell( 15, 8, 'CANT.', 1, 0, 'C' );
        $pdf->Cell( 25, 8, 'UND.MEDIDA', 1, 0, 'C' );
        $pdf->Cell( 30, 8, 'TOTAL', 1, 1, 'C' );
        $pdf->SetFont( 'Arial', '', 8 );
    };
    $pdf->Ln( 5 );
    $cabecera();
    foreach ( $items as $p ) {
        if ( $pdf->GetY() > 245 ) { $pdf->AddPage(); $cabecera(); }
        $pdf->Cell( 25, 8, invfacil_pdf_txt( $p->producto_codigo ), 1, 0, 'C' );
        $pdf->Cell( 70, 8, invfacil_pdf_txt( invfacil_pdf_corto( $p->producto_nombre, 40 ) ), 1, 0, 'L' );
        $pdf->Cell( 15, 8, floatval( $p->cantidad ), 1, 0, 'C' );
        $pdf->Cell( 25, 8, invfacil_pdf_txt( $p->unidad_medida ), 1, 0, 'C' );
        $pdf->Cell( 30, 8, '', 1, 1, 'C' );
    }

    if ( $pdf->GetY() > 240 ) { $pdf->AddPage(); }
    $pdf->Ln( 10 );
    $x = $pdf->GetX();
    $y = $pdf->GetY();

    $pdf->SetFont( 'Arial', 'B', 9 );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( 'FIRMA DE QUIEN ENTREGA:' ), 0, 0, 'C' );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( 'FIRMA DE QUIEN RECIBE:' ), 0, 1, 'C' );
    invfacil_pdf_firma( $pdf, $t->firma_entrega, $x + 15, $y + 8, 50, 20 );
    invfacil_pdf_firma( $pdf, $t->firma_verifica, $x + 82.5 + 15, $y + 8, 50, 20 );

    $pdf->SetXY( $x, $y + 30 );
    $pdf->SetFont( 'Arial', '', 10 );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( 'Entregado por: ' . ( ! empty( $t->nombre_entrega ) ? $t->nombre_entrega : 'No Especificado' ) ), 'T', 0, 'C' );
    $pdf->Cell( 82.5, 8, invfacil_pdf_txt( 'Recibido por: ' . ( ! empty( $t->nombre_recibe ) ? $t->nombre_recibe : 'No Especificado' ) ), 'T', 1, 'C' );

    return $pdf;
}

// ========================================================================
// RECEPCIÓN ERP
// ========================================================================

/** @return FPDF|null */
function invfacil_pdf_recepcion( $recepcion_id ) {
    global $wpdb;
    $t_rec    = $wpdb->prefix . 'invfacil_recepciones';
    $t_rec_it = $wpdb->prefix . 'invfacil_recepcion_items';
    $t_xml_it = $wpdb->prefix . 'invfacil_xml_items';

    $rec = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_rec WHERE id = %d", $recepcion_id ) );
    if ( ! $rec ) { return null; }

    invfacil_cargar_fpdf();
    $pdf = new FPDF( 'P', 'mm', 'A4' );
    $pdf->SetMargins( 15, 15, 15 );
    $pdf->AddPage();

    $pdf->SetFont( 'Arial', 'B', 12 );
    $pdf->Cell( 0, 10, invfacil_pdf_txt( 'ACTA DE RECEPCIÓN DE SOLICITUDES VARIAS (TRASLADO)' ), 1, 1, 'C' );
    $pdf->Ln( 5 );
    $pdf->SetFont( 'Arial', '', 10 );
    $pdf->Cell( 180, 8, invfacil_pdf_txt( 'Bodega Origen: ' . $rec->bodega_origen ), 1, 1, 'L' );
    $pdf->Cell( 180, 8, invfacil_pdf_txt( 'Bodega Destino: ' . $rec->bodega_destino ), 1, 1, 'L' );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'Número (Número ERP): ' . $rec->nume_erp ), 1, 0, 'L' );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'Fecha Recepción: ' . date_i18n( 'd/m/Y H:i', strtotime( $rec->fecha_recepcion ) ) ), 1, 1, 'L' );

    $cabecera = function () use ( $pdf ) {
        $pdf->SetFont( 'Arial', 'B', 8 );
        $pdf->Cell( 20, 8, 'CODIGO', 1, 0, 'C' );
        $pdf->Cell( 75, 8, 'PRODUCTO', 1, 0, 'C' );
        $pdf->Cell( 25, 8, 'SOLICITADO', 1, 0, 'C' );
        $pdf->Cell( 30, 8, 'ENTREGADO', 1, 0, 'C' );
        $pdf->Cell( 30, 8, 'FALTANTE', 1, 1, 'C' );
        $pdf->SetFont( 'Arial', '', 8 );
    };
    $pdf->Ln( 5 );
    $cabecera();

    $items = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_rec_it WHERE recepcion_id = %d", $recepcion_id ) );
    foreach ( $items as $p ) {
        if ( $pdf->GetY() > 245 ) { $pdf->AddPage(); $cabecera(); }

        $solicitada = $wpdb->get_var( $wpdb->prepare( "SELECT cant_solicitada FROM $t_xml_it WHERE nume_erp = %s AND codigo = %s", $rec->nume_erp, $p->codigo ) );
        $entregado_historico = $wpdb->get_var( $wpdb->prepare(
            "SELECT SUM(it.cant_entregada) FROM $t_rec_it it INNER JOIN $t_rec r ON it.recepcion_id = r.id WHERE r.nume_erp = %s AND it.codigo = %s AND r.id <= %d",
            $rec->nume_erp, $p->codigo, $recepcion_id
        ) );
        $faltante = max( 0, floatval( $solicitada ) - floatval( $entregado_historico ) );

        $pdf->Cell( 20, 8, invfacil_pdf_txt( $p->codigo ), 1, 0, 'C' );
        $pdf->Cell( 75, 8, invfacil_pdf_txt( invfacil_pdf_corto( $p->nombre, 42 ) ), 1, 0, 'L' );
        $pdf->Cell( 25, 8, floatval( $solicitada ) . ' ' . invfacil_pdf_txt( $p->unidad ), 1, 0, 'C' );
        $pdf->Cell( 30, 8, floatval( $p->cant_entregada ), 1, 0, 'C' );
        $pdf->Cell( 30, 8, $faltante, 1, 1, 'C' );
    }

    if ( $pdf->GetY() > 235 ) { $pdf->AddPage(); }
    $pdf->Ln( 15 );
    $x = $pdf->GetX();
    $y = $pdf->GetY();

    $pdf->SetFont( 'Arial', 'B', 10 );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'FIRMA DE QUIEN ENTREGA:' ), 0, 0, 'C' );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'FIRMA DE QUIEN VERIFICA / RECIBE:' ), 0, 1, 'C' );
    invfacil_pdf_firma( $pdf, $rec->firma_entrega, $x + 15, $y + 8, 60, 25 );
    invfacil_pdf_firma( $pdf, $rec->firma_verifica, $x + 90 + 15, $y + 8, 60, 25 );

    $entregador = get_userdata( intval( $rec->entregador_id ) );
    $pdf->SetXY( $x, $y + 35 );
    $pdf->SetFont( 'Arial', '', 10 );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'Entregado por: ' . ( $entregador ? $entregador->display_name : 'No Asignado' ) ), 'T', 0, 'C' );
    $pdf->Cell( 90, 8, invfacil_pdf_txt( 'Recibido por: ' . ( ! empty( $rec->nombre_recibe ) ? $rec->nombre_recibe : 'No Especificado' ) ), 'T', 1, 'C' );

    return $pdf;
}

// ========================================================================
// Cierre de un inventario (compartido por el verificador y el rescate offline)
// ========================================================================

/**
 * Cierra un inventario cuyo conteo ya cuadra (o ya pasó por reconteo).
 * Con AZSign activo lo envía a firmar; sin AZSign lo deja finalizado.
 *
 * @return array{ok:bool,estado:string,mensaje:string}
 */
function invfacil_cerrar_inventario( $conteo_id ) {
    global $wpdb;
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';

    $conteo = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo || $conteo->estado !== 'pendiente' ) {
        return array( 'ok' => false, 'estado' => '', 'mensaje' => 'La asignación ya fue procesada o eliminada.' );
    }

    if ( ! invfacil_azsign_activo() ) {
        $wpdb->update( $t_conteos, array( 'estado' => 'finalizado' ), array( 'id' => $conteo_id ) );
        return array( 'ok' => true, 'estado' => 'finalizado', 'mensaje' => 'Inventario terminado. El PDF y el archivo para el ERP ya están disponibles.' );
    }

    $pdf = invfacil_pdf_inventario( $conteo_id );
    if ( ! $pdf ) {
        return array( 'ok' => false, 'estado' => '', 'mensaje' => 'No se pudo generar el PDF del inventario.' );
    }

    $punto  = $wpdb->get_row( $wpdb->prepare( "SELECT nombre_punto FROM $t_puntos WHERE id = %d", $conteo->punto_id ) );
    $verif  = get_userdata( intval( $conteo->verificador_id ) );
    $jefe   = intval( $conteo->jefe_id ) > 0 ? get_userdata( intval( $conteo->jefe_id ) ) : false;
    $sede   = $punto ? $punto->nombre_punto : 'Sede Desconocida';

    $r = invfacil_enviar_azsign(
        base64_encode( $pdf->Output( 'S' ) ),
        $verif ? $verif->user_email : '', $verif ? $verif->display_name : '',
        $jefe ? $jefe->user_email : '', $jefe ? $jefe->display_name : '',
        $sede
    );

    if ( ! $r['ok'] ) {
        // El inventario queda pendiente para poder reintentar sin perder el conteo.
        return array( 'ok' => false, 'estado' => '', 'mensaje' => 'No se pudo enviar a AZSign: ' . $r['error'] . ' Los datos quedaron guardados; intente de nuevo.' );
    }

    $wpdb->update( $t_conteos, array( 'estado' => 'enviado_azsign', 'azsign_acuerdo_id' => $r['acuerdo_id'] ), array( 'id' => $conteo_id ) );
    return array( 'ok' => true, 'estado' => 'enviado_azsign', 'mensaje' => 'Inventario terminado y enviado a AZSign para firmas.' );
}
