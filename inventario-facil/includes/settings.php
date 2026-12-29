<?php
/**
 * Pantalla de ajustes: Ajustes > Inventario Fácil.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

function invfacil_registrar_ajustes() {
    register_setting( 'invfacil_ajustes', 'invfacil_settings', array(
        'type'              => 'array',
        'sanitize_callback' => 'invfacil_sanitizar_ajustes',
        'default'           => array(),
    ) );
}
add_action( 'admin_init', 'invfacil_registrar_ajustes' );

function invfacil_sanitizar_ajustes( $entrada ) {
    $actual = get_option( 'invfacil_settings', array() );
    $actual = is_array( $actual ) ? $actual : array();
    $entrada = is_array( $entrada ) ? $entrada : array();

    $limpio = array();
    $limpio['organizacion']   = isset( $entrada['organizacion'] ) ? sanitize_text_field( $entrada['organizacion'] ) : '';
    $limpio['formato_codigo'] = isset( $entrada['formato_codigo'] ) ? sanitize_text_field( $entrada['formato_codigo'] ) : '';
    $limpio['formato_version'] = isset( $entrada['formato_version'] ) ? sanitize_text_field( $entrada['formato_version'] ) : '';
    $limpio['formato_fecha']  = isset( $entrada['formato_fecha'] ) ? sanitize_text_field( $entrada['formato_fecha'] ) : '';

    $tolerancia = isset( $entrada['tolerancia_conteo'] ) ? floatval( str_replace( ',', '.', $entrada['tolerancia_conteo'] ) ) : 0.3;
    $limpio['tolerancia_conteo'] = (string) min( 5, max( 0, $tolerancia ) );

    $limpio['exigir_reconteo'] = ( isset( $entrada['exigir_reconteo'] ) && $entrada['exigir_reconteo'] === '1' ) ? '1' : '0';

    $limpio['seven_tipo']     = ( isset( $entrada['seven_tipo'] ) && $entrada['seven_tipo'] === 'odbc' ) ? 'odbc' : 'sqlsrv';
    $limpio['seven_host']     = isset( $entrada['seven_host'] ) ? sanitize_text_field( $entrada['seven_host'] ) : '';
    $limpio['seven_puerto']   = isset( $entrada['seven_puerto'] ) ? preg_replace( '/\D/', '', $entrada['seven_puerto'] ) : '';
    $limpio['seven_bd']       = isset( $entrada['seven_bd'] ) ? sanitize_text_field( $entrada['seven_bd'] ) : '';
    $limpio['seven_odbc_dsn'] = isset( $entrada['seven_odbc_dsn'] ) ? sanitize_text_field( $entrada['seven_odbc_dsn'] ) : '';
    $limpio['seven_usuario']  = isset( $entrada['seven_usuario'] ) ? sanitize_text_field( $entrada['seven_usuario'] ) : '';
    $limpio['seven_emp_codi'] = isset( $entrada['seven_emp_codi'] ) ? sanitize_text_field( $entrada['seven_emp_codi'] ) : '';

    // Ajuste adicional en IN_COFIN (requerido por algunos clientes de SEVEN, no todos).
    $limpio['seven_cofin_activo'] = ( isset( $entrada['seven_cofin_activo'] ) && $entrada['seven_cofin_activo'] === '1' ) ? '1' : '0';

    // Valores que el experto de SEVEN marca como "fijos", pero que pueden variar de un cliente de SEVEN a otro.
    $fijos_defecto = array(
        'seven_ccofi_ntag'     => '2',
        'seven_cofin_ubi_cont' => '91',
        'seven_cofin_lot_cont' => '0',
        'seven_cofin_ntag'     => '2',
        'seven_cofin_inre'     => 'R',
        'seven_cofin_taju'     => 'X',
        'seven_cofin_lot_esta' => 'A',
        'seven_cofin_origen'   => 'S',
        'seven_cofin_ite_cont' => '8',
        'seven_cofin_tru_cont' => '36',
    );
    foreach ( $fijos_defecto as $clave => $defecto ) {
        $limpio[ $clave ] = isset( $entrada[ $clave ] ) && $entrada[ $clave ] !== '' ? sanitize_text_field( $entrada[ $clave ] ) : $defecto;
    }

    // La contraseña se deja tal cual estaba si el campo llega vacío (el formulario nunca muestra la guardada).
    if ( isset( $entrada['seven_clave'] ) && $entrada['seven_clave'] !== '' ) {
        $limpio['seven_clave_cifrada'] = invfacil_seven_cifrar( $entrada['seven_clave'] );
    } else {
        $limpio['seven_clave_cifrada'] = isset( $actual['seven_clave_cifrada'] ) ? $actual['seven_clave_cifrada'] : '';
    }

    return $limpio;
}

/** AJAX: botón "Probar conexión" de SEVEN en Ajustes. Solo para quien gestiona. */
function invfacil_ajax_probar_seven() {
    check_ajax_referer( 'invfacil_probar_seven', 'nonce' );
    if ( ! invfacil_puede_gestionar() ) { wp_send_json_error( array( 'mensaje' => 'No tienes permiso.' ), 403 ); }

    $resultado = invfacil_seven_probar_conexion();
    if ( is_wp_error( $resultado ) ) {
        wp_send_json_error( array( 'mensaje' => $resultado->get_error_message() ) );
    }
    wp_send_json_success( array( 'mensaje' => 'Conexión exitosa con SEVEN.' ) );
}
add_action( 'wp_ajax_invfacil_probar_seven', 'invfacil_ajax_probar_seven' );

function invfacil_menu_ajustes() {
    add_options_page( 'Inventario Fácil', 'Inventario Fácil', 'manage_options', 'invfacil-ajustes', 'invfacil_pantalla_ajustes' );
}
add_action( 'admin_menu', 'invfacil_menu_ajustes' );

function invfacil_pantalla_ajustes() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'No tienes permisos suficientes para acceder a esta página.', '', array( 'response' => 403 ) );
    }

    $o = get_option( 'invfacil_settings', array() );
    $o = is_array( $o ) ? $o : array();
    $v = function ( $clave, $defecto = '' ) use ( $o ) { return isset( $o[ $clave ] ) ? $o[ $clave ] : $defecto; };

    ?>
    <div class="wrap">
        <h1>Inventario Fácil — Ajustes</h1>
        <?php settings_errors(); ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'invfacil_ajustes' ); ?>

            <h2 class="title">Encabezado de los documentos</h2>
            <p>Estos datos aparecen en los PDF y exportaciones de traslados.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="organizacion">Nombre de la organización</label></th>
                    <td><input type="text" id="organizacion" class="regular-text" name="invfacil_settings[organizacion]" value="<?php echo esc_attr( $v( 'organizacion', get_bloginfo( 'name' ) ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="formato_codigo">Código del formato</label></th>
                    <td><input type="text" id="formato_codigo" class="regular-text" name="invfacil_settings[formato_codigo]" value="<?php echo esc_attr( $v( 'formato_codigo' ) ); ?>" placeholder="Opcional"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="formato_version">Versión del formato</label></th>
                    <td><input type="text" id="formato_version" class="small-text" name="invfacil_settings[formato_version]" value="<?php echo esc_attr( $v( 'formato_version', '1' ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="formato_fecha">Fecha del formato</label></th>
                    <td><input type="text" id="formato_fecha" class="regular-text" name="invfacil_settings[formato_fecha]" value="<?php echo esc_attr( $v( 'formato_fecha' ) ); ?>" placeholder="Ej: 01/01/2027"></td>
                </tr>
            </table>

            <h2 class="title">Conteo</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="tolerancia_conteo">Tolerancia de redondeo</label></th>
                    <td>
                        <input type="number" step="0.01" min="0" max="5" id="tolerancia_conteo" class="small-text" name="invfacil_settings[tolerancia_conteo]" value="<?php echo esc_attr( $v( 'tolerancia_conteo', '0.3' ) ); ?>">
                        <p class="description">Diferencias iguales o menores a este valor entre lo contado y lo esperado se toman como coincidencia. Use 0 para exigir cantidades exactas.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Segundo conteo (reconteo)</th>
                    <td>
                        <label>
                            <input type="checkbox" name="invfacil_settings[exigir_reconteo]" value="1" <?php checked( invfacil_exigir_reconteo() ); ?>>
                            Exigir un reconteo cuando el conteo inicial no coincide con lo esperado
                        </label>
                        <p class="description">Si la desmarca, el inventario se da por terminado en el primer conteo aunque haya diferencias con lo esperado en el sistema.</p>
                    </td>
                </tr>
            </table>

            <h2 class="title">Conexión directa con SEVEN</h2>
            <p>Para traer existencias y enviar el ajuste del conteo directo a la base de datos de SEVEN (SQL Server), sin pasar por archivos manuales.</p>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Tipo de conexión</th>
                    <td>
                        <label style="margin-right:20px;"><input type="radio" name="invfacil_settings[seven_tipo]" value="sqlsrv" id="seven_tipo_sqlsrv" <?php checked( $v( 'seven_tipo', 'sqlsrv' ), 'sqlsrv' ); ?>> SQL Server directo (servidor propio, ej. en la red del club)</label><br>
                        <label><input type="radio" name="invfacil_settings[seven_tipo]" value="odbc" id="seven_tipo_odbc" <?php checked( $v( 'seven_tipo', 'sqlsrv' ), 'odbc' ); ?>> ODBC (hosting compartido, ej. Hostinger)</label>
                    </td>
                </tr>
                <tr class="invf-seven-sqlsrv">
                    <th scope="row"><label for="seven_host">Servidor / host</label></th>
                    <td><input type="text" id="seven_host" class="regular-text" name="invfacil_settings[seven_host]" value="<?php echo esc_attr( $v( 'seven_host' ) ); ?>" placeholder="Ej: 192.168.1.10 o seven.miclub.local"></td>
                </tr>
                <tr class="invf-seven-sqlsrv">
                    <th scope="row"><label for="seven_puerto">Puerto</label></th>
                    <td><input type="text" id="seven_puerto" class="small-text" name="invfacil_settings[seven_puerto]" value="<?php echo esc_attr( $v( 'seven_puerto', '1433' ) ); ?>"></td>
                </tr>
                <tr class="invf-seven-sqlsrv">
                    <th scope="row"><label for="seven_bd">Base de datos</label></th>
                    <td><input type="text" id="seven_bd" class="regular-text" name="invfacil_settings[seven_bd]" value="<?php echo esc_attr( $v( 'seven_bd' ) ); ?>"></td>
                </tr>
                <tr class="invf-seven-odbc">
                    <th scope="row"><label for="seven_odbc_dsn">Nombre del DSN (ODBC)</label></th>
                    <td>
                        <input type="text" id="seven_odbc_dsn" class="regular-text" name="invfacil_settings[seven_odbc_dsn]" value="<?php echo esc_attr( $v( 'seven_odbc_dsn' ) ); ?>" placeholder="Ej: mssql_odbc">
                        <p class="description">
                            Es el nombre de la sección que se crea <strong>una sola vez</strong> en un archivo <code>.odbc.ini</code> en la raíz del hosting (en Hostinger: Administrador de archivos, en la carpeta raíz de la cuenta, no dentro de WordPress), con algo así:
                            <br><code>[mssql_odbc]<br>Driver = FreeTDS<br>Server = (host o IP del servidor de SEVEN)<br>Port = 1433<br>Database = (nombre de la base de datos)</code>
                            <br>Además hay que activar las extensiones PHP <code>odbc</code> y <code>pdo_odbc</code> en el panel de hosting (en Hostinger: hPanel → Avanzado → PHP Configuration → Extensiones). El usuario y la contraseña de abajo se usan igual en ambos modos.
                        </p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="seven_usuario">Usuario SQL</label></th>
                    <td><input type="text" id="seven_usuario" class="regular-text" name="invfacil_settings[seven_usuario]" value="<?php echo esc_attr( $v( 'seven_usuario' ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="seven_clave">Contraseña SQL</label></th>
                    <td>
                        <input type="password" id="seven_clave" class="regular-text" name="invfacil_settings[seven_clave]" value="" autocomplete="new-password" placeholder="<?php echo $v( 'seven_clave_cifrada' ) !== '' ? '•••••••• (ya guardada, deje vacío para no cambiarla)' : ''; ?>">
                        <p class="description">Se guarda cifrada. Déjela vacía para conservar la que ya está guardada.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="seven_emp_codi">Código de empresa (EMP_CODI)</label></th>
                    <td><input type="text" id="seven_emp_codi" class="small-text" name="invfacil_settings[seven_emp_codi]" value="<?php echo esc_attr( $v( 'seven_emp_codi' ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="seven_cofin_activo">Registro adicional en IN_COFIN</label></th>
                    <td>
                        <label><input type="checkbox" id="seven_cofin_activo" name="invfacil_settings[seven_cofin_activo]" value="1" <?php checked( $v( 'seven_cofin_activo', '0' ), '1' ); ?>> Este cliente de SEVEN requiere además crear un registro en <code>IN_COFIN</code> al enviar un ajuste (algunos clientes de SEVEN lo piden, otros no).</label>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Valores fijos avanzados</th>
                    <td>
                        <p class="description">El experto de SEVEN dice que estos valores son fijos, pero pueden cambiar de un cliente de SEVEN a otro. No los toque salvo que el experto le indique otros.</p>
                        <table class="form-table" style="margin-top:0;">
                            <tr><th scope="row"><label for="seven_ccofi_ntag">IN_CCOFI.COF_NTAG</label></th><td><input type="text" id="seven_ccofi_ntag" class="small-text" name="invfacil_settings[seven_ccofi_ntag]" value="<?php echo esc_attr( $v( 'seven_ccofi_ntag', '2' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_ubi_cont">IN_COFIN.UBI_CONT</label></th><td><input type="text" id="seven_cofin_ubi_cont" class="small-text" name="invfacil_settings[seven_cofin_ubi_cont]" value="<?php echo esc_attr( $v( 'seven_cofin_ubi_cont', '91' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_lot_cont">IN_COFIN.LOT_CONT</label></th><td><input type="text" id="seven_cofin_lot_cont" class="small-text" name="invfacil_settings[seven_cofin_lot_cont]" value="<?php echo esc_attr( $v( 'seven_cofin_lot_cont', '0' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_ntag">IN_COFIN.COF_NTAG</label></th><td><input type="text" id="seven_cofin_ntag" class="small-text" name="invfacil_settings[seven_cofin_ntag]" value="<?php echo esc_attr( $v( 'seven_cofin_ntag', '2' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_inre">IN_COFIN.COF_INRE</label></th><td><input type="text" id="seven_cofin_inre" class="small-text" name="invfacil_settings[seven_cofin_inre]" value="<?php echo esc_attr( $v( 'seven_cofin_inre', 'R' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_taju">IN_COFIN.COF_TAJU</label></th><td><input type="text" id="seven_cofin_taju" class="small-text" name="invfacil_settings[seven_cofin_taju]" value="<?php echo esc_attr( $v( 'seven_cofin_taju', 'X' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_lot_esta">IN_COFIN.LOT_ESTA</label></th><td><input type="text" id="seven_cofin_lot_esta" class="small-text" name="invfacil_settings[seven_cofin_lot_esta]" value="<?php echo esc_attr( $v( 'seven_cofin_lot_esta', 'A' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_origen">IN_COFIN.COF_ORIG</label></th><td><input type="text" id="seven_cofin_origen" class="small-text" name="invfacil_settings[seven_cofin_origen]" value="<?php echo esc_attr( $v( 'seven_cofin_origen', 'S' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_ite_cont">IN_COFIN.ITE_CONT</label></th><td><input type="text" id="seven_cofin_ite_cont" class="small-text" name="invfacil_settings[seven_cofin_ite_cont]" value="<?php echo esc_attr( $v( 'seven_cofin_ite_cont', '8' ) ); ?>"></td></tr>
                            <tr><th scope="row"><label for="seven_cofin_tru_cont">IN_COFIN.TRU_CONT</label></th><td><input type="text" id="seven_cofin_tru_cont" class="small-text" name="invfacil_settings[seven_cofin_tru_cont]" value="<?php echo esc_attr( $v( 'seven_cofin_tru_cont', '36' ) ); ?>"></td></tr>
                        </table>
                    </td>
                </tr>
                <tr>
                    <th scope="row">Probar</th>
                    <td>
                        <button type="button" id="invf-probar-seven" class="button">Probar conexión</button>
                        <span id="invf-probar-seven-resultado" style="margin-left:10px;"></span>
                        <p class="description">Guarde los cambios antes de probar, para que la prueba use los datos más recientes.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
    </div>
    <script>
    (function () {
        function actualizarFilasSeven() {
            var esOdbc = document.getElementById('seven_tipo_odbc') && document.getElementById('seven_tipo_odbc').checked;
            document.querySelectorAll('.invf-seven-sqlsrv').forEach(function (fila) { fila.style.display = esOdbc ? 'none' : ''; });
            document.querySelectorAll('.invf-seven-odbc').forEach(function (fila) { fila.style.display = esOdbc ? '' : 'none'; });
        }
        ['seven_tipo_sqlsrv', 'seven_tipo_odbc'].forEach(function (id) {
            var el = document.getElementById(id);
            if (el) { el.addEventListener('change', actualizarFilasSeven); }
        });
        actualizarFilasSeven();
    })();
    (function () {
        var btn = document.getElementById('invf-probar-seven');
        if (!btn) { return; }
        btn.addEventListener('click', function () {
            var resultado = document.getElementById('invf-probar-seven-resultado');
            resultado.textContent = 'Probando…';
            var datos = new FormData();
            datos.append('action', 'invfacil_probar_seven');
            datos.append('nonce', <?php echo wp_json_encode( wp_create_nonce( 'invfacil_probar_seven' ) ); ?>);
            fetch( <?php echo wp_json_encode( admin_url( 'admin-ajax.php' ) ); ?>, { method: 'POST', body: datos, credentials: 'same-origin' } )
                .then(function (r) { return r.json(); })
                .then(function (datos) {
                    resultado.style.color = datos.success ? '#1a7f37' : '#d63638';
                    resultado.textContent = (datos.data && datos.data.mensaje) ? datos.data.mensaje : 'Sin respuesta.';
                })
                .catch(function () {
                    resultado.style.color = '#d63638';
                    resultado.textContent = 'No se pudo hacer la prueba (error de red).';
                });
        });
    })();
    </script>
    <?php
}
