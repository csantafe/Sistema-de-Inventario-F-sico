<?php
/**
 * Conexión directa (SQL Server) con el ERP SEVEN: traer existencias de una
 * bodega y enviar el ajuste de un conteo ya finalizado.
 *
 * IMPORTANTE: esto requiere que el servidor donde corre WordPress tenga
 * instalado el driver de PHP para SQL Server (pdo_sqlsrv). Sin conexión real
 * a SEVEN, nada de este archivo se pudo probar contra el servidor real.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Cifra un texto (ej. la contraseña de SEVEN) para guardarlo en Ajustes. */
function invfacil_seven_cifrar( $texto ) {
    $texto = (string) $texto;
    if ( $texto === '' || ! function_exists( 'openssl_encrypt' ) ) { return $texto === '' ? '' : base64_encode( $texto ); }
    $clave = hash( 'sha256', wp_salt( 'auth' ), true );
    $iv    = openssl_random_pseudo_bytes( 16 );
    $cifrado = openssl_encrypt( $texto, 'aes-256-cbc', $clave, OPENSSL_RAW_DATA, $iv );
    if ( $cifrado === false ) { return ''; }
    return base64_encode( $iv . $cifrado );
}

/** Descifra lo que guardó invfacil_seven_cifrar(). */
function invfacil_seven_descifrar( $valor ) {
    $valor = (string) $valor;
    if ( $valor === '' || ! function_exists( 'openssl_decrypt' ) ) { return ''; }
    $datos = base64_decode( $valor, true );
    if ( $datos === false || strlen( $datos ) <= 16 ) { return ''; }
    $iv      = substr( $datos, 0, 16 );
    $cifrado = substr( $datos, 16 );
    $clave   = hash( 'sha256', wp_salt( 'auth' ), true );
    $texto   = openssl_decrypt( $cifrado, 'aes-256-cbc', $clave, OPENSSL_RAW_DATA, $iv );
    return $texto === false ? '' : $texto;
}

/**
 * Abre una conexión PDO a SEVEN con los datos guardados en Ajustes.
 * Soporta dos formas de conectar, elegida en Ajustes ("seven_tipo"):
 *  - 'sqlsrv': driver nativo de SQL Server (pdo_sqlsrv), para un servidor propio
 *    donde se pueda instalar ese driver.
 *  - 'odbc': PDO + ODBC con FreeTDS, para hostings compartidos (ej. Hostinger)
 *    que no permiten instalar pdo_sqlsrv pero sí traen pdo_odbc con un DSN
 *    definido en un archivo .odbc.ini que el administrador del hosting arma
 *    una sola vez (ver la sección de Ajustes para las instrucciones).
 *
 * Devuelve un PDO o un WP_Error explicando qué falta o qué falló.
 */
function invfacil_seven_conectar() {
    $tipo  = invfacil_get_option( 'seven_tipo', 'sqlsrv' );
    $user  = trim( (string) invfacil_get_option( 'seven_usuario' ) );
    $clave = invfacil_seven_descifrar( invfacil_get_option( 'seven_clave_cifrada' ) );
    $opciones_pdo = array(
        PDO::ATTR_ERRMODE            => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_EMULATE_PREPARES   => true, // asegura que los :parametros con nombre funcionen también por ODBC.
    );

    if ( $tipo === 'odbc' ) {
        if ( ! class_exists( 'PDO' ) || ! in_array( 'odbc', PDO::getAvailableDrivers(), true ) ) {
            return new WP_Error(
                'invfacil_seven_driver',
                'Este servidor no tiene habilitada la extensión PHP "pdo_odbc" (en Hostinger: hPanel → Avanzado → PHP Configuration → Extensiones → activar "odbc" y "pdo_odbc").'
            );
        }
        $dsn_nombre = trim( (string) invfacil_get_option( 'seven_odbc_dsn' ) );
        if ( $dsn_nombre === '' || $user === '' ) {
            return new WP_Error( 'invfacil_seven_config', 'Falta configurar la conexión ODBC a SEVEN en Ajustes (nombre del DSN o usuario).' );
        }
        try {
            return new PDO( "odbc:{$dsn_nombre}", $user, $clave, $opciones_pdo );
        } catch ( PDOException $e ) {
            return new WP_Error( 'invfacil_seven_conexion', 'No se pudo conectar a SEVEN por ODBC: ' . invfacil_utf8_seguro( $e->getMessage() ) );
        }
    }

    // Conexión directa por SQL Server (servidor propio, no hosting compartido).
    if ( ! class_exists( 'PDO' ) || ! in_array( 'sqlsrv', PDO::getAvailableDrivers(), true ) ) {
        return new WP_Error(
            'invfacil_seven_driver',
            'Este servidor no tiene instalado el driver de SQL Server para PHP (pdo_sqlsrv). Si el sitio está en Hostinger (u otro hosting compartido), use el modo de conexión "ODBC" en Ajustes en vez de este.'
        );
    }

    $host   = trim( (string) invfacil_get_option( 'seven_host' ) );
    $puerto = trim( (string) invfacil_get_option( 'seven_puerto', '1433' ) );
    $bd     = trim( (string) invfacil_get_option( 'seven_bd' ) );

    if ( $host === '' || $bd === '' || $user === '' ) {
        return new WP_Error( 'invfacil_seven_config', 'Falta configurar la conexión a SEVEN en Ajustes (servidor, base de datos o usuario).' );
    }

    try {
        $dsn = "sqlsrv:Server={$host},{$puerto};Database={$bd}";
        return new PDO( $dsn, $user, $clave, $opciones_pdo );
    } catch ( PDOException $e ) {
        return new WP_Error( 'invfacil_seven_conexion', 'No se pudo conectar a SEVEN: ' . invfacil_utf8_seguro( $e->getMessage() ) );
    }
}

/** Prueba la conexión configurada (botón "Probar conexión" en Ajustes). true si todo bien, WP_Error si no. */
function invfacil_seven_probar_conexion() {
    $pdo = invfacil_seven_conectar();
    if ( is_wp_error( $pdo ) ) { return $pdo; }
    try {
        $pdo->query( 'SELECT 1' );
        return true;
    } catch ( PDOException $e ) {
        return new WP_Error( 'invfacil_seven_conexion', 'Se conectó, pero la consulta de prueba falló: ' . invfacil_utf8_seguro( $e->getMessage() ) );
    }
}

/**
 * Trae de SEVEN las existencias de una bodega.
 * Devuelve un arreglo de filas con las claves que usa invfacil_crear_asignacion(),
 * o un WP_Error si no se pudo consultar.
 */
function invfacil_seven_consultar_existencias( $bod_codi ) {
    $pdo = invfacil_seven_conectar();
    if ( is_wp_error( $pdo ) ) { return $pdo; }

    try {
        $sql = 'SELECT BOD_CODI, IN_PRODU.PRO_CONT, IN_PRODU.PRO_CODI, IN_PRODU.PRO_NOMB, EXP_CANT, IN_EXPRM.UNI_CODI, UNI_INIC
                FROM IN_EXPRM, IN_PRODU, IN_UNIME
                WHERE IN_EXPRM.EMP_CODI = IN_PRODU.EMP_CODI
                  AND IN_EXPRM.PRO_CONT = IN_PRODU.PRO_CONT
                  AND IN_UNIME.EMP_CODI = IN_EXPRM.EMP_CODI
                  AND IN_UNIME.UNI_CODI = IN_EXPRM.UNI_CODI
                  AND BOD_CODI = :bodega
                  AND IN_EXPRM.EXP_CANT <> 0';
        $stmt = $pdo->prepare( $sql );
        $stmt->bindValue( ':bodega', $bod_codi, PDO::PARAM_STR );
        $stmt->execute();

        // El driver ODBC/FreeTDS de SEVEN suele devolver texto en Windows-1252 (tildes, Ñ),
        // no en UTF-8; si se guarda tal cual, $wpdb->insert() lo rechaza y rompe la asignación.
        $filas = array();
        while ( $fila = $stmt->fetch( PDO::FETCH_ASSOC ) ) {
            $unidad = invfacil_utf8_seguro( trim( (string) $fila['UNI_INIC'] ) );
            $filas[] = array(
                'codigo'         => invfacil_utf8_seguro( trim( (string) $fila['PRO_CODI'] ) ),
                'codigo_interno' => invfacil_utf8_seguro( trim( (string) $fila['PRO_CONT'] ) ),
                'nombre'         => invfacil_utf8_seguro( trim( (string) $fila['PRO_NOMB'] ) ),
                'cantidad'       => (float) $fila['EXP_CANT'],
                'uni_codi_seven' => invfacil_utf8_seguro( trim( (string) $fila['UNI_CODI'] ) ),
                'unidad'         => $unidad !== '' ? ucfirst( mb_strtolower( $unidad ) ) : 'Unidad',
            );
        }
        return $filas;
    } catch ( PDOException $e ) {
        return new WP_Error( 'invfacil_seven_existencias', 'No se pudieron leer las existencias de SEVEN: ' . invfacil_utf8_seguro( $e->getMessage() ) );
    }
}

/**
 * Envía a SEVEN el ajuste de un conteo ya finalizado: un INSERT en IN_CCOFI por
 * cada producto. Se intenta cada producto por separado (no es todo-o-nada): si
 * uno falla, los demás igual se intentan, y se devuelve el detalle de cada uno.
 *
 * $items: arreglo de arreglos con 'id' (id del renglón en invfacil_conteo_items),
 * 'codigo_interno' (PRO_CONT), 'uni_codi_seven' (UNI_CODI) y 'cantidad'.
 *
 * Devuelve un arreglo [ id_item => array('ok' => bool, 'error' => string) ],
 * o un WP_Error si ni siquiera se pudo conectar.
 */
function invfacil_seven_enviar_ajuste( $bod_codi, $items ) {
    $pdo = invfacil_seven_conectar();
    if ( is_wp_error( $pdo ) ) { return $pdo; }

    $emp_codi     = trim( (string) invfacil_get_option( 'seven_emp_codi' ) );
    $cofin_activo = invfacil_get_option( 'seven_cofin_activo', '0' ) === '1';

    $sql_ccofi = "INSERT INTO dbo.IN_CCOFI VALUES (
        'A', 'SEVEN', GETDATE(), :emp_codi, :cco_cont,
        :bod_codi, :ntag, :uni_codi, :pro_cont, :cantidad,
        NULL, NULL, 0, 'C', 0, 2, 1, NULL, 'N', 0, 0, 0,
        YEAR(GETDATE()), MONTH(GETDATE()), DAY(GETDATE()), 0, 0, 0, NULL, NULL, NULL, NULL, NULL
    )";

    // IN_COFIN: registro adicional que algunos clientes de SEVEN requieren además del ajuste en IN_CCOFI.
    $sql_cofin = "INSERT INTO dbo.IN_COFIN VALUES (
        'A', 'SEVEN', GETDATE(), :emp_codi, :cofin_cont,
        :bod_codi, :ubi_cont, :lot_cont, :cofin_ntag, :uni_codi, :pro_cont,
        NULL, NULL, NULL, 0, :inre, 0, 2, 0, :taju, :lot_esta, :origen, :ite_cont, 0, 0,
        YEAR(GETDATE()), MONTH(GETDATE()), DAY(GETDATE()), 0.00000000, 0.00000000, 0.00000000, NULL, 0, NULL,
        NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL, NULL,
        0, :tru_cont, :bod_codi2, NULL, 0, NULL, NULL, NULL
    )";

    // Limita a solo la fila recién insertada (no a todo lo de la bodega, que tocaría envíos anteriores).
    $sql_update = "UPDATE IN_CCOFI SET COF_CLIB = EXP_CANT
        FROM IN_EXPRM, IN_CCOFI
        WHERE IN_EXPRM.EMP_CODI = IN_CCOFI.EMP_CODI
          AND IN_EXPRM.PRO_CONT = IN_CCOFI.PRO_CONT
          AND IN_EXPRM.UNI_CODI = IN_CCOFI.UNI_CODI
          AND IN_EXPRM.BOD_CODI = :bodega
          AND IN_CCOFI.CCO_CONT = :cco_cont";

    $resultados = array();
    foreach ( $items as $item ) {
        $cantidad_texto = number_format( (float) $item['cantidad'], 2, '.', '' );
        try {
            // Se pide la secuencia aparte (no inline en el INSERT) para poder usar el mismo
            // número al limitar el UPDATE final a esta fila y no a toda la bodega.
            $cco_cont = $pdo->query( 'SELECT NEXT VALUE FOR dbo.SEQ_IN_CCOFI' )->fetchColumn();

            $stmt = $pdo->prepare( $sql_ccofi );
            $stmt->bindValue( ':emp_codi', $emp_codi, PDO::PARAM_STR );
            $stmt->bindValue( ':cco_cont', $cco_cont, PDO::PARAM_STR );
            $stmt->bindValue( ':bod_codi', (string) $bod_codi, PDO::PARAM_STR );
            $stmt->bindValue( ':ntag', (string) invfacil_get_option( 'seven_ccofi_ntag', '2' ), PDO::PARAM_STR );
            $stmt->bindValue( ':uni_codi', (string) $item['uni_codi_seven'], PDO::PARAM_STR );
            $stmt->bindValue( ':pro_cont', (string) $item['codigo_interno'], PDO::PARAM_STR );
            $stmt->bindValue( ':cantidad', $cantidad_texto, PDO::PARAM_STR );
            $stmt->execute();

            if ( $cofin_activo ) {
                $cofin_cont = $pdo->query( 'SELECT NEXT VALUE FOR dbo.SEQ_IN_COFIN' )->fetchColumn();
                $stmt = $pdo->prepare( $sql_cofin );
                $stmt->bindValue( ':emp_codi', $emp_codi, PDO::PARAM_STR );
                $stmt->bindValue( ':cofin_cont', $cofin_cont, PDO::PARAM_STR );
                $stmt->bindValue( ':bod_codi', (string) $bod_codi, PDO::PARAM_STR );
                $stmt->bindValue( ':bod_codi2', (string) $bod_codi, PDO::PARAM_STR );
                $stmt->bindValue( ':ubi_cont', (string) invfacil_get_option( 'seven_cofin_ubi_cont', '91' ), PDO::PARAM_STR );
                $stmt->bindValue( ':lot_cont', (string) invfacil_get_option( 'seven_cofin_lot_cont', '0' ), PDO::PARAM_STR );
                $stmt->bindValue( ':cofin_ntag', (string) invfacil_get_option( 'seven_cofin_ntag', '2' ), PDO::PARAM_STR );
                $stmt->bindValue( ':uni_codi', (string) $item['uni_codi_seven'], PDO::PARAM_STR );
                $stmt->bindValue( ':pro_cont', (string) $item['codigo_interno'], PDO::PARAM_STR );
                $stmt->bindValue( ':inre', (string) invfacil_get_option( 'seven_cofin_inre', 'R' ), PDO::PARAM_STR );
                $stmt->bindValue( ':taju', (string) invfacil_get_option( 'seven_cofin_taju', 'X' ), PDO::PARAM_STR );
                $stmt->bindValue( ':lot_esta', (string) invfacil_get_option( 'seven_cofin_lot_esta', 'A' ), PDO::PARAM_STR );
                $stmt->bindValue( ':origen', (string) invfacil_get_option( 'seven_cofin_origen', 'S' ), PDO::PARAM_STR );
                $stmt->bindValue( ':ite_cont', (string) invfacil_get_option( 'seven_cofin_ite_cont', '8' ), PDO::PARAM_STR );
                $stmt->bindValue( ':tru_cont', (string) invfacil_get_option( 'seven_cofin_tru_cont', '36' ), PDO::PARAM_STR );
                $stmt->execute();
            }

            $stmt = $pdo->prepare( $sql_update );
            $stmt->bindValue( ':bodega', (string) $bod_codi, PDO::PARAM_STR );
            $stmt->bindValue( ':cco_cont', $cco_cont, PDO::PARAM_STR );
            $stmt->execute();

            $resultados[ $item['id'] ] = array( 'ok' => true, 'error' => '' );
        } catch ( PDOException $e ) {
            $resultados[ $item['id'] ] = array( 'ok' => false, 'error' => invfacil_utf8_seguro( $e->getMessage() ) );
        }
    }
    return $resultados;
}

/**
 * Procesa el envío a SEVEN de un conteo ya finalizado: valida que esté cerrado
 * y que la sede tenga bodega de SEVEN, envía cada producto pendiente (los ya
 * enviados con éxito no se repiten) y deja el resultado guardado por ítem.
 *
 * La usan tanto el botón del histórico en wp-admin como el del panel de
 * front-end, para no duplicar esta lógica en los dos lugares.
 *
 * @return array{estado:string,mensaje:string,exito:int,fallidos:int}
 *         estado es 'error' (no se pudo ni intentar), 'nada' (no había nada
 *         pendiente) o 'procesado' (se intentó enviar, exito/fallidos cuentan).
 */
function invfacil_seven_procesar_envio( $conteo_id ) {
    global $wpdb;
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_items   = $wpdb->prefix . 'invfacil_conteo_items';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';

    $conteo = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d", $conteo_id ) );
    if ( ! $conteo ) {
        return array( 'estado' => 'error', 'mensaje' => 'Inventario no encontrado.', 'exito' => 0, 'fallidos' => 0 );
    }
    if ( ! invfacil_estado_es_cerrado( $conteo->estado ) ) {
        return array( 'estado' => 'error', 'mensaje' => 'El inventario aún no ha sido terminado.', 'exito' => 0, 'fallidos' => 0 );
    }

    $punto = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_puntos WHERE id = %d", $conteo->punto_id ) );
    if ( ! $punto || trim( (string) $punto->bodega_seven ) === '' ) {
        return array( 'estado' => 'error', 'mensaje' => 'Esta sede no tiene configurado un código de bodega de SEVEN.', 'exito' => 0, 'fallidos' => 0 );
    }

    // Solo ítems con código real de ERP (los "sin código" quedan solo en el PDF) y que aún no se hayan enviado con éxito.
    $items = $wpdb->get_results( $wpdb->prepare(
        "SELECT * FROM $t_items WHERE conteo_id = %d AND codigo != '' AND estado_seven != 'enviado'", $conteo_id
    ) );

    if ( empty( $items ) ) {
        return array( 'estado' => 'nada', 'mensaje' => 'No había productos pendientes por enviar a SEVEN.', 'exito' => 0, 'fallidos' => 0 );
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
        return array( 'estado' => 'error', 'mensaje' => $resultados->get_error_message(), 'exito' => 0, 'fallidos' => 0 );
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

    $mensaje = "Envío a SEVEN: $ok producto(s) cargados correctamente";
    $mensaje .= $fallidos > 0 ? ", $fallidos con error (descargue el informe de errores de cargue)." : '.';

    return array( 'estado' => 'procesado', 'mensaje' => $mensaje, 'exito' => $ok, 'fallidos' => $fallidos );
}
