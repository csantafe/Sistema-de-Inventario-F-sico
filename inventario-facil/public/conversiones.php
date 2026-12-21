<?php
/**
 * Diccionario de conversiones de unidades y su aplicación al conteo.
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Guarda (o actualiza si ya existe) una conversión. */
function invfacil_guardar_conversion( $unidad_toma, $unidad_erp, $factor ) {
    global $wpdb;
    $tabla = $wpdb->prefix . 'invfacil_conversiones';

    $unidad_toma = strtoupper( trim( sanitize_text_field( $unidad_toma ) ) );
    $unidad_erp  = strtoupper( trim( sanitize_text_field( $unidad_erp ) ) );
    $factor      = invfacil_parse_numero( $factor );

    if ( $unidad_toma === '' || $unidad_erp === '' || $factor <= 0 ) { return false; }

    $id = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $tabla WHERE unidad_toma = %s AND unidad_erp = %s LIMIT 1", $unidad_toma, $unidad_erp ) );
    if ( $id ) {
        $wpdb->update( $tabla, array( 'factor' => $factor ), array( 'id' => $id ) );
    } else {
        $wpdb->insert( $tabla, array( 'unidad_toma' => $unidad_toma, 'unidad_erp' => $unidad_erp, 'factor' => $factor ) );
    }
    return true;
}

// ========================================================================
// [panel_conversiones]
// ========================================================================
add_shortcode( 'panel_conversiones', 'invfacil_shortcode_panel_conversiones' );

function invfacil_shortcode_panel_conversiones() {
    if ( ! is_user_logged_in() ) {
        return invfacil_aviso( 'Debes iniciar sesión para administrar las conversiones.', 'warn' );
    }
    if ( ! invfacil_puede_gestionar() ) {
        return invfacil_aviso( 'No tienes permisos para administrar las conversiones.', 'warn' );
    }

    global $wpdb;
    $tabla   = $wpdb->prefix . 'invfacil_conversiones';
    $mensaje = '';
    $accion  = false;

    if ( isset( $_POST['borrar_conv'] ) ) {
        if ( invfacil_nonce_valido( 'conversiones' ) ) {
            $wpdb->delete( $tabla, array( 'id' => absint( $_POST['borrar_conv'] ) ) );
            invfacil_registrar_bitacora( 'Eliminó una conversión de unidades (#' . absint( $_POST['borrar_conv'] ) . ')' );
            $mensaje = invfacil_aviso( 'Conversión eliminada correctamente.' );
        } else {
            $mensaje = invfacil_aviso( 'La sesión del formulario expiró. Intente de nuevo.', 'warn' );
        }
        $accion = true;
    }

    if ( isset( $_POST['guardar_conversion_manual'] ) ) {
        if ( ! invfacil_nonce_valido( 'conversiones' ) ) {
            $mensaje = invfacil_aviso( 'La sesión del formulario expiró. Intente de nuevo.', 'warn' );
        } elseif ( invfacil_guardar_conversion(
            isset( $_POST['unidad_toma'] ) ? wp_unslash( $_POST['unidad_toma'] ) : '',
            isset( $_POST['unidad_erp'] ) ? wp_unslash( $_POST['unidad_erp'] ) : '',
            isset( $_POST['factor'] ) ? wp_unslash( $_POST['factor'] ) : ''
        ) ) {
            invfacil_registrar_bitacora( 'Guardó una conversión de unidades manualmente' );
            $mensaje = invfacil_aviso( 'Conversión guardada con éxito.' );
        } else {
            $mensaje = invfacil_aviso( 'Verifica que los campos no estén vacíos y que el factor sea mayor que cero.', 'error' );
        }
        $accion = true;
    }

    if ( isset( $_POST['subir_csv_conversiones'] ) ) {
        $accion = true;
        $archivo = invfacil_validar_subida( 'archivo_csv', array( 'csv', 'txt' ), 5 );
        if ( ! invfacil_nonce_valido( 'conversiones' ) ) {
            $mensaje = invfacil_aviso( 'La sesión del formulario expiró. Intente de nuevo.', 'warn' );
        } elseif ( is_wp_error( $archivo ) ) {
            $mensaje = invfacil_aviso( esc_html( $archivo->get_error_message() ), 'error' );
        } elseif ( ( $handle = fopen( $archivo, 'r' ) ) === false ) {
            $mensaje = invfacil_aviso( 'Error al leer el archivo CSV.', 'error' );
        } else {
            $delimitador = invfacil_detectar_delimitador( $handle );
            $fila = 0; $guardadas = 0;
            while ( ( $datos = fgetcsv( $handle, 1000, $delimitador ) ) !== false ) {
                $fila++;
                if ( $fila === 1 || count( $datos ) < 3 ) { continue; }
                if ( invfacil_guardar_conversion( invfacil_texto_utf8( $datos[0] ), invfacil_texto_utf8( $datos[1] ), $datos[2] ) ) { $guardadas++; }
            }
            fclose( $handle );
            invfacil_registrar_bitacora( "Carga masiva de conversiones ($guardadas filas)" );
            $mensaje = invfacil_aviso( "Carga masiva completada. Se guardaron $guardadas conversiones." );
        }
    }

    $conversiones = $wpdb->get_results( "SELECT * FROM $tabla ORDER BY unidad_erp ASC, unidad_toma ASC" );

    ob_start();
    ?>
    <div class="invf">
        <div class="invf-card invf-accent-blue">
            <h2 class="invf-h2">⚙️ Conversiones de unidades</h2>
            <?php echo $mensaje; ?>

            <div class="invf-grid-2">
                <form method="post" class="invf-subcard">
                    <?php echo invfacil_campo_nonce( 'conversiones' ); ?>
                    <h3 class="invf-h3">Agregar manualmente</h3>
                    <label class="invf-label" for="conv-toma">Unidad de toma <small>(ej: GRAMO (Frasco 500g))</small></label>
                    <input class="invf-input" id="conv-toma" type="text" name="unidad_toma" required maxlength="100">
                    <label class="invf-label" for="conv-erp">Unidad ERP <small>(destino, ej: UNIDAD)</small></label>
                    <input class="invf-input" id="conv-erp" type="text" name="unidad_erp" required maxlength="100">
                    <label class="invf-label" for="conv-factor">Factor de conversión <small>(ej: 0.002)</small></label>
                    <input class="invf-input" id="conv-factor" type="text" inputmode="decimal" name="factor" required>
                    <button type="submit" name="guardar_conversion_manual" class="invf-btn invf-btn-primary invf-btn-block">Guardar conversión</button>
                </form>

                <form method="post" enctype="multipart/form-data" class="invf-subcard">
                    <?php echo invfacil_campo_nonce( 'conversiones' ); ?>
                    <h3 class="invf-h3">Carga masiva (CSV)</h3>
                    <p class="invf-muted">Tres columnas: <strong>Unidad toma</strong>, <strong>Unidad ERP</strong> y <strong>Factor</strong>. La primera fila (encabezados) se ignora. Si la conversión ya existe, se actualiza.</p>
                    <input class="invf-input invf-file" type="file" name="archivo_csv" accept=".csv,.txt" required>
                    <button type="submit" name="subir_csv_conversiones" class="invf-btn invf-btn-success invf-btn-block">Subir archivo</button>
                </form>
            </div>
        </div>

        <div class="invf-card">
            <h3 class="invf-h3">📋 Diccionario actual</h3>
            <div class="invf-table-wrap">
                <table class="invf-table">
                    <thead><tr><th>Unidad de toma</th><th>Unidad ERP</th><th>Factor</th><th class="invf-right">Acción</th></tr></thead>
                    <tbody>
                    <?php if ( empty( $conversiones ) ) : ?>
                        <tr><td colspan="4" class="invf-empty">No hay conversiones registradas.</td></tr>
                    <?php else : foreach ( $conversiones as $c ) : ?>
                        <tr>
                            <td data-label="Unidad de toma"><strong><?php echo esc_html( $c->unidad_toma ); ?></strong></td>
                            <td data-label="Unidad ERP"><?php echo esc_html( $c->unidad_erp ); ?></td>
                            <td data-label="Factor"><code><?php echo esc_html( $c->factor + 0 ); ?></code></td>
                            <td data-label="Acción" class="invf-right">
                                <form method="post" class="invf-inline" data-confirmar="¿Seguro que deseas borrar esta conversión?">
                                    <?php echo invfacil_campo_nonce( 'conversiones' ); ?>
                                    <input type="hidden" name="borrar_conv" value="<?php echo esc_attr( $c->id ); ?>">
                                    <button type="submit" class="invf-btn invf-btn-danger invf-btn-sm">Eliminar</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// OPCIONES DE UNIDAD PARA EL CONTEO
// ========================================================================
function invfacil_generar_opciones_unidad( $unidad_erp_esperada, $unidad_seleccionada = '' ) {
    global $wpdb;
    $tabla = $wpdb->prefix . 'invfacil_conversiones';

    $unidad_erp = strtoupper( trim( (string) $unidad_erp_esperada ) );
    if ( $unidad_erp === '' ) { $unidad_erp = 'UNIDAD'; }

    $conversiones = $wpdb->get_col( $wpdb->prepare( "SELECT unidad_toma FROM $tabla WHERE unidad_erp = %s ORDER BY unidad_toma ASC", $unidad_erp ) );

    $unidades = array( $unidad_erp );
    foreach ( $conversiones as $u ) {
        if ( strtoupper( trim( $u ) ) !== $unidad_erp ) { $unidades[] = $u; }
    }

    $sel = strtoupper( trim( (string) $unidad_seleccionada ) );
    if ( $sel !== '' && ! in_array( $sel, array_map( 'strtoupper', array_map( 'trim', $unidades ) ), true ) ) {
        array_unshift( $unidades, $unidad_seleccionada );
    }

    $html = '';
    foreach ( $unidades as $u ) {
        $marcada = ( strtoupper( trim( $u ) ) === $sel ) || ( $sel === '' && strtoupper( trim( $u ) ) === $unidad_erp );
        $html .= '<option value="' . esc_attr( $u ) . '"' . ( $marcada ? ' selected' : '' ) . '>' . esc_html( $u ) . '</option>';
    }
    return $html;
}

/**
 * Convierte lo contado a la unidad del sistema y aplica la tolerancia de redondeo.
 *
 * @return array{cantidad:float,unidad:string,observaciones:string}
 */
function invfacil_normalizar_conteo( $item_db, $cantidad_contada, $unidad_contada, $observaciones = '' ) {
    global $wpdb;
    $tabla_conv = $wpdb->prefix . 'invfacil_conversiones';
    $tolerancia = invfacil_tolerancia_conteo();

    $unidad_esperada = strtoupper( trim( (string) $item_db->unidad_sistema ) );
    if ( $unidad_esperada === '' ) { $unidad_esperada = 'UNIDAD'; }
    $esperada       = floatval( $item_db->cantidad_esperada );
    $unidad_contada = strtoupper( trim( (string) $unidad_contada ) );
    $unidad_final   = $unidad_contada !== '' ? $unidad_contada : $unidad_esperada;
    $cantidad       = $cantidad_contada;

    if ( $unidad_contada !== '' && $unidad_contada !== $unidad_esperada ) {
        $factor = $wpdb->get_var( $wpdb->prepare( "SELECT factor FROM $tabla_conv WHERE unidad_toma = %s AND unidad_erp = %s LIMIT 1", $unidad_contada, $unidad_esperada ) );
        if ( $factor ) {
            $cantidad     = $cantidad_contada * floatval( $factor );
            $unidad_final = $unidad_esperada;
            $nota         = '[Auto-Conversión: Físicamente se contó ' . ( $cantidad_contada + 0 ) . ' ' . $unidad_contada . ']';
            $observaciones = trim( $observaciones ) === '' ? $nota : $observaciones . ' | ' . $nota;
        }
    }

    if ( $unidad_final === $unidad_esperada ) {
        $diferencia = abs( $cantidad - $esperada );
        if ( $diferencia > 0 && $diferencia <= $tolerancia ) { $cantidad = $esperada; }
    }

    return array(
        'cantidad'      => round( $cantidad, 3 ),
        'unidad'        => $unidad_final,
        'observaciones' => $observaciones,
    );
}
