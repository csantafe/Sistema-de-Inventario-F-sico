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
            return new WP_Error( 'invfacil_seven_conexion', 'No se pudo conectar a SEVEN por ODBC: ' . $e->getMessage() );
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
        return new WP_Error( 'invfacil_seven_conexion', 'No se pudo conectar a SEVEN: ' . $e->getMessage() );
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
        return new WP_Error( 'invfacil_seven_conexion', 'Se conectó, pero la consulta de prueba falló: ' . $e->getMessage() );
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
                  AND BOD_CODI = :bodega';
        $stmt = $pdo->prepare( $sql );
        $stmt->bindValue( ':bodega', $bod_codi, PDO::PARAM_STR );
        $stmt->execute();

        $filas = array();
        while ( $fila = $stmt->fetch( PDO::FETCH_ASSOC ) ) {
            $unidad = trim( (string) $fila['UNI_INIC'] );
            $filas[] = array(
                'codigo'         => trim( (string) $fila['PRO_CODI'] ),
                'codigo_interno' => trim( (string) $fila['PRO_CONT'] ),
                'nombre'         => trim( (string) $fila['PRO_NOMB'] ),
                'cantidad'       => (float) $fila['EXP_CANT'],
                'uni_codi_seven' => trim( (string) $fila['UNI_CODI'] ),
                'unidad'         => $unidad !== '' ? ucfirst( mb_strtolower( $unidad ) ) : 'Unidad',
            );
        }
        return $filas;
    } catch ( PDOException $e ) {
        return new WP_Error( 'invfacil_seven_existencias', 'No se pudieron leer las existencias de SEVEN: ' . $e->getMessage() );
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

    $emp_codi = trim( (string) invfacil_get_option( 'seven_emp_codi' ) );

    $sql = "INSERT INTO dbo.IN_CCOFI VALUES (
        'A', 'SEVEN', GETDATE(), :emp_codi, NEXT VALUE FOR dbo.SEQ_IN_CCOFI,
        :bod_codi, 1, :uni_codi, :pro_cont, :cantidad,
        NULL, NULL, 0, 'C', 0, 2, 1, NULL, 'N', 0, 0, 0,
        YEAR(GETDATE()), MONTH(GETDATE()), DAY(GETDATE()), 0, 0, 0, NULL, NULL, NULL, NULL, NULL
    )";

    $resultados = array();
    foreach ( $items as $item ) {
        $cantidad_texto = number_format( (float) $item['cantidad'], 2, '.', '' );
        try {
            $stmt = $pdo->prepare( $sql );
            $stmt->bindValue( ':emp_codi', $emp_codi, PDO::PARAM_STR );
            $stmt->bindValue( ':bod_codi', (string) $bod_codi, PDO::PARAM_STR );
            $stmt->bindValue( ':uni_codi', (string) $item['uni_codi_seven'], PDO::PARAM_STR );
            $stmt->bindValue( ':pro_cont', (string) $item['codigo_interno'], PDO::PARAM_STR );
            $stmt->bindValue( ':cantidad', $cantidad_texto, PDO::PARAM_STR );
            $stmt->execute();
            $resultados[ $item['id'] ] = array( 'ok' => true, 'error' => '' );
        } catch ( PDOException $e ) {
            $resultados[ $item['id'] ] = array( 'ok' => false, 'error' => $e->getMessage() );
        }
    }
    return $resultados;
}
