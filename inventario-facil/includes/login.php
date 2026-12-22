<?php
/**
 * Inicio de sesión en el front: [inventario_login]
 * Las pantallas del plugin muestran este mismo formulario cuando no hay sesión.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** URL de la página actual (para volver a ella después de iniciar sesión). */
function invfacil_url_actual() {
    global $wp;
    if ( isset( $wp->request ) ) {
        return home_url( add_query_arg( array(), $wp->request ) );
    }
    return home_url( '/' );
}

/** Formulario de ingreso con el aspecto del plugin. */
function invfacil_pantalla_login( $redirigir = '' ) {
    if ( is_user_logged_in() ) {
        return '<div class="invf">' . invfacil_aviso( 'Ya inició sesión. <a href="' . esc_url( wp_logout_url( invfacil_url_actual() ) ) . '">Cerrar sesión</a>', 'ok' ) . '</div>';
    }
    $redirigir = $redirigir ? $redirigir : invfacil_url_actual();
    $fallo     = isset( $_GET['invfacil_login'] ) && $_GET['invfacil_login'] === 'fallo';

    ob_start();
    ?>
    <div class="invf invf-login">
        <section class="invf-card invf-accent-blue">
            <h2 class="invf-h2">Ingresar al sistema</h2>
            <p class="invf-muted">Use el usuario y la contraseña que le entregó el administrador.</p>
            <?php if ( $fallo ) { echo invfacil_aviso( 'Usuario o contraseña incorrectos. Intente de nuevo.', 'error' ); } ?>
            <form method="post" action="<?php echo esc_url( site_url( 'wp-login.php', 'login_post' ) ); ?>" data-invf-bloquear="Ingresando…">
                <label class="invf-label" for="invf-user">Usuario o correo</label>
                <input class="invf-input" type="text" id="invf-user" name="log" autocomplete="username" autocapitalize="none" required>
                <label class="invf-label" for="invf-pass">Contraseña</label>
                <input class="invf-input" type="password" id="invf-pass" name="pwd" autocomplete="current-password" required>
                <label class="invf-check"><input type="checkbox" name="rememberme" value="forever"> Mantener la sesión iniciada</label>
                <input type="hidden" name="redirect_to" value="<?php echo esc_url( $redirigir ); ?>">
                <input type="hidden" name="invfacil_front" value="1">
                <button type="submit" class="invf-btn invf-btn-primary invf-btn-block invf-btn-lg">Ingresar</button>
            </form>
            <p class="invf-muted" style="margin-top:14px;text-align:center;"><a href="<?php echo esc_url( wp_lostpassword_url( $redirigir ) ); ?>">¿Olvidó su contraseña?</a></p>
        </section>
    </div>
    <?php
    return ob_get_clean();
}

add_shortcode( 'inventario_login', function () {
    return invfacil_pantalla_login();
} );

/** Si el ingreso falla desde una página del sitio, vuelve a ella con un aviso (no a wp-login.php). */
function invfacil_login_fallido( $usuario ) {
    if ( empty( $_POST['invfacil_front'] ) ) { return; }
    $destino = isset( $_POST['redirect_to'] ) ? wp_validate_redirect( esc_url_raw( wp_unslash( $_POST['redirect_to'] ) ), home_url( '/' ) ) : home_url( '/' );
    wp_safe_redirect( add_query_arg( 'invfacil_login', 'fallo', remove_query_arg( 'invfacil_login', $destino ) ) );
    exit;
}
add_action( 'wp_login_failed', 'invfacil_login_fallido' );

/** Campos vacíos: WordPress no dispara wp_login_failed, así que se controla aparte. */
function invfacil_login_vacio( $user, $usuario, $clave ) {
    if ( ! empty( $_POST['invfacil_front'] ) && ( $usuario === '' || $clave === '' ) ) {
        invfacil_login_fallido( $usuario );
    }
    return $user;
}
add_filter( 'authenticate', 'invfacil_login_vacio', 40, 3 );
