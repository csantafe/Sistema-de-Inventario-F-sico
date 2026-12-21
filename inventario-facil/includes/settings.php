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
    $limpio['azsign_activo']    = ( isset( $entrada['azsign_activo'] ) && $entrada['azsign_activo'] === '1' ) ? '1' : '0';
    $limpio['azsign_url']       = isset( $entrada['azsign_url'] ) ? esc_url_raw( trim( $entrada['azsign_url'] ), array( 'https' ) ) : '';
    $limpio['azsign_aplicativo'] = isset( $entrada['azsign_aplicativo'] ) ? sanitize_text_field( $entrada['azsign_aplicativo'] ) : '';
    $limpio['azsign_cuenta']    = isset( $entrada['azsign_cuenta'] ) ? sanitize_text_field( $entrada['azsign_cuenta'] ) : '';
    $limpio['azsign_grupo']     = isset( $entrada['azsign_grupo'] ) ? sanitize_text_field( $entrada['azsign_grupo'] ) : '';

    // La contraseña no se muestra en el formulario: si llega vacía se conserva la guardada.
    if ( isset( $entrada['azsign_password'] ) && trim( $entrada['azsign_password'] ) !== '' ) {
        $limpio['azsign_password'] = sanitize_text_field( $entrada['azsign_password'] );
    } else {
        $limpio['azsign_password'] = isset( $actual['azsign_password'] ) ? $actual['azsign_password'] : '';
    }

    $tolerancia = isset( $entrada['tolerancia_conteo'] ) ? floatval( str_replace( ',', '.', $entrada['tolerancia_conteo'] ) ) : 0.3;
    $limpio['tolerancia_conteo'] = (string) min( 5, max( 0, $tolerancia ) );

    return $limpio;
}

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

    $por_constante = defined( 'INVFACIL_AZSIGN_ENABLED' );
    ?>
    <div class="wrap">
        <h1>Inventario Fácil — Ajustes</h1>
        <?php settings_errors(); ?>
        <form method="post" action="options.php">
            <?php settings_fields( 'invfacil_ajustes' ); ?>

            <h2 class="title">Firma electrónica (AZSign)</h2>
            <p>La firma electrónica es <strong>opcional</strong>. Si está desactivada, los inventarios se cierran y quedan listos para descargar en PDF y TXT/CSV sin enviarse a ningún servicio externo. Esta opción no cambia el flujo del verificador en el celular.</p>

            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row">Estado</th>
                    <td>
                        <label>
                            <input type="checkbox" name="invfacil_settings[azsign_activo]" value="1" <?php checked( invfacil_azsign_activo() ); ?> <?php disabled( $por_constante ); ?>>
                            Enviar los inventarios terminados a AZSign para firma
                        </label>
                        <?php if ( $por_constante ) : ?>
                            <p class="description">Definido por la constante <code>INVFACIL_AZSIGN_ENABLED</code> en wp-config.php.</p>
                        <?php endif; ?>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="azsign_url">URL del servicio</label></th>
                    <td><input type="url" id="azsign_url" class="regular-text" name="invfacil_settings[azsign_url]" value="<?php echo esc_attr( $v( 'azsign_url', 'https://azsign.analitica.com.co/WebServices/SOAP/' ) ); ?>" placeholder="https://…"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="azsign_aplicativo">ID del aplicativo</label></th>
                    <td><input type="text" id="azsign_aplicativo" class="regular-text" autocomplete="off" name="invfacil_settings[azsign_aplicativo]" value="<?php echo esc_attr( $v( 'azsign_aplicativo' ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="azsign_password">Contraseña del aplicativo</label></th>
                    <td>
                        <input type="password" id="azsign_password" class="regular-text" autocomplete="new-password" name="invfacil_settings[azsign_password]" value="" placeholder="<?php echo $v( 'azsign_password' ) !== '' ? '•••••••• (guardada)' : ''; ?>">
                        <p class="description">Déjela vacía para conservar la actual.</p>
                    </td>
                </tr>
                <tr>
                    <th scope="row"><label for="azsign_cuenta">ID de la cuenta</label></th>
                    <td><input type="text" id="azsign_cuenta" class="regular-text" autocomplete="off" name="invfacil_settings[azsign_cuenta]" value="<?php echo esc_attr( $v( 'azsign_cuenta' ) ); ?>"></td>
                </tr>
                <tr>
                    <th scope="row"><label for="azsign_grupo">ID del grupo</label></th>
                    <td><input type="text" id="azsign_grupo" class="regular-text" autocomplete="off" name="invfacil_settings[azsign_grupo]" value="<?php echo esc_attr( $v( 'azsign_grupo' ) ); ?>"></td>
                </tr>
            </table>
            <p class="description">Para mayor seguridad puede definir las credenciales en <code>wp-config.php</code> con las constantes <code>INVFACIL_AZSIGN_APLICATIVO</code>, <code>INVFACIL_AZSIGN_PASSWORD</code>, <code>INVFACIL_AZSIGN_CUENTA</code> y <code>INVFACIL_AZSIGN_GRUPO</code>; tienen prioridad sobre estos campos.</p>

            <h2 class="title">Conteo</h2>
            <table class="form-table" role="presentation">
                <tr>
                    <th scope="row"><label for="tolerancia_conteo">Tolerancia de redondeo</label></th>
                    <td>
                        <input type="number" step="0.01" min="0" max="5" id="tolerancia_conteo" class="small-text" name="invfacil_settings[tolerancia_conteo]" value="<?php echo esc_attr( $v( 'tolerancia_conteo', '0.3' ) ); ?>">
                        <p class="description">Diferencias iguales o menores a este valor entre lo contado y lo esperado se toman como coincidencia. Use 0 para exigir cantidades exactas.</p>
                    </td>
                </tr>
            </table>

            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}
