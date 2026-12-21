<?php
/**
 * Integración OPCIONAL con AZSign (firma electrónica).
 *
 * Solo se usa cuando está activada en Ajustes > Inventario Fácil.
 * Las credenciales se leen de las opciones del plugin o de constantes
 * definidas en wp-config.php (recomendado), nunca del código.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** ¿Están completas las credenciales mínimas? */
function invfacil_azsign_configurado() {
    foreach ( array( 'url', 'aplicativo', 'password', 'cuenta', 'grupo' ) as $clave ) {
        if ( trim( (string) invfacil_azsign_credencial( $clave ) ) === '' ) { return false; }
    }
    return true;
}

/** Ejecuta una llamada SOAP. Devuelve array(code, response, error). */
function invfacil_azsign_llamar( $xml, $soap_action ) {
    $url = esc_url_raw( invfacil_azsign_credencial( 'url' ) );
    if ( strpos( $url, 'https://' ) !== 0 ) {
        return array( 'code' => 0, 'response' => '', 'error' => 'La URL de AZSign debe usar HTTPS.' );
    }

    $respuesta = wp_remote_post( $url, array(
        'timeout'   => 60,
        'sslverify' => true,
        'headers'   => array(
            'Content-Type'  => 'text/xml; charset=utf-8',
            'SOAPAction'    => $soap_action,
            'Authorization' => 'Basic ' . base64_encode( invfacil_azsign_credencial( 'aplicativo' ) . ':' . invfacil_azsign_credencial( 'password' ) ),
        ),
        'body'      => $xml,
    ) );

    if ( is_wp_error( $respuesta ) ) {
        return array( 'code' => 0, 'response' => '', 'error' => $respuesta->get_error_message() );
    }

    return array(
        'code'     => (int) wp_remote_retrieve_response_code( $respuesta ),
        'response' => wp_remote_retrieve_body( $respuesta ),
        'error'    => '',
    );
}

function invfacil_xml_attr( $valor ) {
    return htmlspecialchars( (string) $valor, ENT_QUOTES | ENT_XML1, 'UTF-8' );
}

/**
 * Envía el PDF a AZSign para firma de verificador y jefe de punto.
 *
 * @return array{code:int,response:string,error:string,acuerdo_id:string,ok:bool}
 */
function invfacil_enviar_azsign( $pdf_base64, $email_verificador, $nombre_verificador, $email_jefe, $nombre_jefe, $nombre_punto ) {
    $vacio = array( 'code' => 0, 'response' => '', 'error' => '', 'acuerdo_id' => '', 'ok' => false );

    if ( ! invfacil_azsign_activo() ) {
        $vacio['error'] = 'La firma electrónica está desactivada.';
        return $vacio;
    }
    if ( ! invfacil_azsign_configurado() ) {
        $vacio['error'] = 'Faltan credenciales de AZSign en los ajustes.';
        return $vacio;
    }
    if ( ! is_email( $email_verificador ) || ! is_email( $email_jefe ) ) {
        $vacio['error'] = 'El verificador y el jefe de punto necesitan un correo válido para firmar.';
        return $vacio;
    }

    $nombre_documento = 'Inventario_' . sanitize_title( $nombre_punto ) . '.pdf';
    $fecha_actual     = current_time( 'Y-m-d H:i:s' );

    $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/" xmlns:soap-enc="http://schemas.xmlsoap.org/soap/encoding/">
<soap:Header/>
<soap:Body>
    <azs:Acuerdo xmlns:azs="http://www.analitica.com.co/AZSign/Esquemas" xmlns:xsi="http://www.w3.org/2001/XMLSchema-instance"
        Cuenta="' . invfacil_xml_attr( invfacil_azsign_credencial( 'cuenta' ) ) . '" Grupo="' . invfacil_xml_attr( invfacil_azsign_credencial( 'grupo' ) ) . '" Aplicativo="' . invfacil_xml_attr( invfacil_azsign_credencial( 'aplicativo' ) ) . '"
        Nombre="' . invfacil_xml_attr( 'Inventario Físico - ' . $nombre_punto ) . '" TipoFirma="E" Estado="1-P">
        <GruposPartcipantes>
            <Grupo Nombre="Verificador" Orden="0" Rol="F">
                <Participante Email="' . invfacil_xml_attr( $email_verificador ) . '" Nombre="' . invfacil_xml_attr( $nombre_verificador ) . '"/>
            </Grupo>
            <Grupo Nombre="Jefe de Punto" Orden="1" Rol="F">
                <Participante Email="' . invfacil_xml_attr( $email_jefe ) . '" Nombre="' . invfacil_xml_attr( $nombre_jefe ) . '"/>
            </Grupo>
        </GruposPartcipantes>
        <Mensaje>' . invfacil_xml_attr( 'Por favor, revise y firme el inventario físico realizado el ' . $fecha_actual . ' para el punto ' . $nombre_punto . '.' ) . '</Mensaje>
        <Documentos>
            <Documento Nombre="' . invfacil_xml_attr( $nombre_documento ) . '" TipoMime="application/pdf">' . $pdf_base64 . '</Documento>
        </Documentos>
    </azs:Acuerdo>
</soap:Body>
</soap:Envelope>';

    $r = invfacil_azsign_llamar( $xml, 'urn:#Acuerdo' );

    $acuerdo_id = '';
    if ( $r['error'] === '' && preg_match( '/AcuerdoId="([^"]+)"/i', $r['response'], $m ) ) {
        $acuerdo_id = sanitize_text_field( $m[1] );
    }

    if ( $r['error'] === '' && ( $r['code'] < 200 || $r['code'] >= 300 ) ) {
        $r['error'] = 'AZSign respondió con el código HTTP ' . $r['code'] . '.';
    }
    if ( $r['error'] === '' && $acuerdo_id === '' ) {
        $r['error'] = 'AZSign no devolvió un identificador de acuerdo.';
    }

    $r['acuerdo_id'] = $acuerdo_id;
    $r['ok']         = ( $r['error'] === '' );
    return $r;
}

/** Descarga desde AZSign el PDF firmado de un documento. */
function invfacil_obtener_pdf_azsign( $documento_id ) {
    if ( ! invfacil_azsign_activo() || ! invfacil_azsign_configurado() ) {
        return array( 'exito' => false, 'error_raw' => 'La firma electrónica no está activa o configurada.' );
    }

    $documento_id = trim( $documento_id );

    // AZSign solo acepta Cuenta, Aplicativo y DocumentoId aquí. No agregar Grupo.
    $xml = '<?xml version="1.0" encoding="UTF-8"?>
<soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/">
  <soap:Body>
    <azs:SolicitarDocumento xmlns:azs="http://www.analitica.com.co/AZSign/Esquemas"
        Cuenta="' . invfacil_xml_attr( invfacil_azsign_credencial( 'cuenta' ) ) . '" Aplicativo="' . invfacil_xml_attr( invfacil_azsign_credencial( 'aplicativo' ) ) . '" DocumentoId="' . invfacil_xml_attr( $documento_id ) . '"/>
  </soap:Body>
</soap:Envelope>';

    $r = invfacil_azsign_llamar( $xml, '"urn:#SolicitarDocumento"' );

    if ( $r['error'] === '' && preg_match( '/<[^:>]*:?DocumentoPDF_Base64[^>]*>(.*?)<\/[^:>]*:?DocumentoPDF_Base64>/is', $r['response'], $m ) ) {
        return array( 'exito' => true, 'pdf' => $m[1] );
    }

    return array( 'exito' => false, 'error_raw' => 'Código HTTP: ' . $r['code'] . ( $r['error'] ? ' - ' . $r['error'] : '' ) );
}
