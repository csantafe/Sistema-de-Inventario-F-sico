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

            <?php submit_button(); ?>
        </form>
    </div>
    <?php
}
