<?php
/**
 * Shortcodes del front (pensados para uso en celular):
 *  [elaborar_inventario]  [historico_inventarios]  [crear_traslado]
 *  [panel_admin_inventario]  [panel_auditor_inventario]
 *  [recepcion_pedidos]  [mis_traslados]  [mis_recepciones]
 *  (+ [panel_conversiones] en public/conversiones.php)
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

/** Mensaje estándar dentro del contenedor del plugin. */
function invfacil_pantalla_aviso( $texto, $tipo = 'warn' ) {
    return '<div class="invf">' . invfacil_aviso( esc_html( $texto ), $tipo ) . '</div>';
}

function invfacil_post( $clave, $defecto = '' ) {
    return isset( $_POST[ $clave ] ) ? wp_unslash( $_POST[ $clave ] ) : $defecto;
}

// ========================================================================
// SHORTCODE 1: VERIFICADOR [elaborar_inventario]
// ========================================================================
add_shortcode( 'elaborar_inventario', 'invfacil_shortcode_elaborar' );

function invfacil_shortcode_elaborar() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }
    $usuario = wp_get_current_user();
    if ( ! invfacil_tiene_rol( 'invfacil_verificador', $usuario ) ) { return invfacil_pantalla_aviso( 'Esta sección es solo para Verificadores.' ); }

    global $wpdb;
    $t_conteos  = $wpdb->prefix . 'invfacil_conteos';
    $t_items    = $wpdb->prefix . 'invfacil_conteo_items';
    $t_puntos   = $wpdb->prefix . 'invfacil_puntos';
    $t_prod_erp = $wpdb->prefix . 'invfacil_productos_erp';
    $mensaje    = '';

    static $procesado = false;

    if ( isset( $_POST['invfacil_enviar_firma'], $_POST['conteo_id'] ) && ! $procesado ) {
        $procesado = true;
        $conteo_id = absint( $_POST['conteo_id'] );

        // Solo el verificador asignado puede enviar su propio conteo pendiente.
        $conteo = $wpdb->get_row( $wpdb->prepare(
            "SELECT * FROM $t_conteos WHERE id = %d AND verificador_id = %d AND estado = 'pendiente'", $conteo_id, $usuario->ID
        ) );

        if ( ! invfacil_nonce_valido( 'conteo' ) ) {
            $mensaje = invfacil_aviso( '<strong>La sesión del formulario expiró.</strong> Recargue la página y envíe de nuevo; sus datos están guardados en el borrador del celular.', 'warn' );
        } elseif ( ! $conteo ) {
            $mensaje = invfacil_aviso( '<strong>Error:</strong> la asignación ya fue procesada o no le corresponde.', 'error' );
        } else {
            // Los ítems existentes llegan empaquetados en JSON (evita el límite max_input_vars).
            $items_post = array();
            if ( ! empty( $_POST['maleta_json'] ) && strlen( $_POST['maleta_json'] ) < 3000000 ) {
                $decod = json_decode( wp_unslash( $_POST['maleta_json'] ), true );
                if ( is_array( $decod ) ) { $items_post = $decod; }
            } elseif ( ! empty( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
                $items_post = wp_unslash( $_POST['items'] );
            }

            $wpdb->query( 'START TRANSACTION' );

            foreach ( $items_post as $item_id => $datos ) {
                if ( ! is_array( $datos ) ) { continue; }
                $item_db = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_items WHERE id = %d AND conteo_id = %d", absint( $item_id ), $conteo_id ) );
                if ( ! $item_db ) { continue; }

                $cant_contada = invfacil_parse_cantidad( isset( $datos['cantidad'] ) ? $datos['cantidad'] : 0 );
                $obs          = isset( $datos['observaciones'] ) ? sanitize_textarea_field( $datos['observaciones'] ) : '';
                $norm         = invfacil_normalizar_conteo( $item_db, $cant_contada, isset( $datos['unidad_conteo'] ) ? sanitize_text_field( $datos['unidad_conteo'] ) : '', $obs );

                $wpdb->update( $t_items, array(
                    'unidad_conteo'     => $norm['unidad'],
                    'cantidad'          => $norm['cantidad'],
                    'fecha_vencimiento' => invfacil_parse_fecha( isset( $datos['fecha_vencimiento'] ) ? $datos['fecha_vencimiento'] : '' ),
                    'observaciones'     => $norm['observaciones'],
                ), array( 'id' => $item_db->id, 'conteo_id' => $conteo_id ) );
            }

            if ( ! empty( $_POST['nuevos_items'] ) && is_array( $_POST['nuevos_items'] ) ) {
                foreach ( array_slice( wp_unslash( $_POST['nuevos_items'] ), 0, 200 ) as $nuevo ) {
                    if ( ! is_array( $nuevo ) || empty( $nuevo['nombre_producto'] ) ) { continue; }
                    $datos_prod = invfacil_resolver_producto_nuevo( sanitize_text_field( $nuevo['nombre_producto'] ), $t_prod_erp );
                    if ( ! $datos_prod ) { continue; }
                    $codigo = $datos_prod['codigo'];
                    $nombre = $datos_prod['nombre'];

                    $unidad   = sanitize_text_field( isset( $nuevo['unidad_conteo'] ) ? $nuevo['unidad_conteo'] : 'Unidad' );
                    $cantidad = invfacil_parse_cantidad( isset( $nuevo['cantidad'] ) ? $nuevo['cantidad'] : 0 );
                    $obs      = isset( $nuevo['observaciones'] ) ? sanitize_textarea_field( $nuevo['observaciones'] ) : '';
                    $fecha    = invfacil_parse_fecha( isset( $nuevo['fecha_vencimiento'] ) ? $nuevo['fecha_vencimiento'] : '' );

                    // Sin código (no está en la base del ERP), se identifica por su nombre para no duplicarlo.
                    if ( $codigo !== '' ) {
                        $existe = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $t_items WHERE conteo_id = %d AND codigo = %s", $conteo_id, $codigo ) );
                    } else {
                        $existe = $wpdb->get_row( $wpdb->prepare( "SELECT id FROM $t_items WHERE conteo_id = %d AND codigo = '' AND nombre_producto = %s", $conteo_id, $nombre ) );
                    }
                    if ( $existe ) {
                        // Evita duplicar: si el producto ya está en la lista, se actualiza lo contado.
                        $wpdb->update( $t_items, array( 'cantidad' => $cantidad, 'unidad_conteo' => $unidad, 'fecha_vencimiento' => $fecha, 'observaciones' => $obs ), array( 'id' => $existe->id ) );
                    } else {
                        $wpdb->insert( $t_items, array(
                            'conteo_id' => $conteo_id, 'codigo' => $codigo, 'nombre_producto' => $nombre,
                            'cantidad_esperada' => 0, 'unidad_sistema' => $unidad, 'unidad_conteo' => $unidad,
                            'cantidad' => $cantidad, 'fecha_vencimiento' => $fecha, 'observaciones' => $obs,
                        ) );
                    }
                }
            }

            $cerrar = true;
            if ( invfacil_exigir_reconteo() && intval( $conteo->intento ) === 1 ) {
                $diferencias = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t_items WHERE conteo_id = %d AND ROUND(cantidad, 2) != ROUND(cantidad_esperada, 2)", $conteo_id ) );
                if ( $diferencias > 0 ) {
                    $wpdb->update( $t_conteos, array( 'intento' => 2 ), array( 'id' => $conteo_id ) );
                    $cerrar  = false;
                    $mensaje = invfacil_aviso( '<strong>⚠️ SE REQUIERE RECONTEO</strong><br>Se detectaron diferencias. Verifique las cantidades de los productos en pantalla.', 'warn' );
                }
            }
            $wpdb->query( 'COMMIT' );

            if ( $cerrar ) {
                $res = invfacil_cerrar_inventario( $conteo_id );
                if ( $res['ok'] ) {
                    invfacil_registrar_bitacora( "Finalizó el inventario #$conteo_id (Intento: {$conteo->intento})" );
                    $mensaje = invfacil_aviso( '<strong>¡Inventario terminado!</strong><br>' . esc_html( $res['mensaje'] ), 'ok' );
                } else {
                    $mensaje = invfacil_aviso( '<strong>No se pudo cerrar el inventario.</strong><br>' . esc_html( $res['mensaje'] ), 'error' );
                }
            }
            $mensaje .= invfacil_script_limpiar_historial();
            // Borra el borrador local del celular solo cuando el servidor ya recibió todo.
            $mensaje .= '<script>try{localStorage.removeItem("invfacil_borrador_' . (int) $conteo_id . '");}catch(e){}</script>';
        }
    }

    $pendiente = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE verificador_id = %d AND estado = 'pendiente' ORDER BY id ASC LIMIT 1", $usuario->ID ) );

    if ( ! $pendiente ) {
        return '<div class="invf">' . $mensaje . '<div class="invf-vacio"><div class="invf-vacio-ico">✅</div><strong>No tiene inventarios pendientes.</strong><br>¡Buen trabajo!</div></div>';
    }

    $info_punto = $wpdb->get_row( $wpdb->prepare( "SELECT nombre_punto FROM $t_puntos WHERE id = %d", $pendiente->punto_id ) );
    $sede       = $info_punto ? $info_punto->nombre_punto : 'Sede Desconocida';

    if ( intval( $pendiente->intento ) === 2 ) {
        $items_pend   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE conteo_id = %d AND ROUND(cantidad, 2) != ROUND(cantidad_esperada, 2) ORDER BY nombre_producto ASC", $pendiente->id ) );
        $instrucciones = '<strong>⚠️ Reconteo requerido:</strong> verifique únicamente estos productos.';
    } else {
        $items_pend   = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_items WHERE conteo_id = %d ORDER BY nombre_producto ASC", $pendiente->id ) );
        $instrucciones = '<strong>Instrucciones:</strong> cuente físicamente e ingrese la cantidad. Botella de 750 ML equivale a 24 tragos; botella de 700 ML, 20 tragos. <em>(Puede usar coma o punto para los decimales.)</em>';
    }

    $productos_erp = $wpdb->get_results( "SELECT codigo, nombre FROM $t_prod_erp ORDER BY nombre ASC" );
    $unidades_base = array( 'Unidad', 'Gramo', 'Libra', 'Kilo', 'Mililitro', 'Litro' );

    ob_start();
    ?>
    <div class="invf invf-conteo" data-conteo="<?php echo esc_attr( $pendiente->id ); ?>">
        <?php echo $mensaje; ?>
        <header class="invf-hero">
            <span class="invf-hero-label">Punto de atención</span>
            <h2 class="invf-hero-title"><?php echo esc_html( $sede ); ?></h2>
            <span class="invf-chip">Intento <?php echo intval( $pendiente->intento ); ?> · <?php echo count( $items_pend ); ?> producto<?php echo count( $items_pend ) === 1 ? '' : 's'; ?></span>
        </header>
        <div class="invf-nota"><?php echo wp_kses( $instrucciones, array( 'strong' => array(), 'em' => array() ) ); ?></div>

        <div class="invf-sticky">
            <input type="search" id="buscador-inventario" class="invf-input" data-invf-filtro=".invf-producto" placeholder="🔍 Buscar producto..." autocomplete="off" aria-label="Buscar producto">
        </div>

        <form method="post" action="" id="form-conteo" data-invf-conteo>
            <?php echo invfacil_campo_nonce( 'conteo' ); ?>
            <input type="hidden" name="conteo_id" value="<?php echo esc_attr( $pendiente->id ); ?>">
            <input type="hidden" name="intento_actual" value="<?php echo esc_attr( $pendiente->intento ); ?>">

            <button type="button" class="invf-btn invf-btn-ghost invf-btn-block" id="btn-agregar-producto">➕ Agregar producto no listado</button>
            <div id="contenedor-nuevos-productos"></div>

            <div id="contenedor-items-existentes">
            <?php if ( $items_pend ) : foreach ( $items_pend as $item ) : ?>
                <article class="invf-producto" data-nombre="<?php echo esc_attr( mb_strtolower( $item->nombre_producto . ' ' . $item->codigo ) ); ?>">
                    <input type="hidden" name="items[<?php echo (int) $item->id; ?>][codigo]" value="<?php echo esc_attr( $item->codigo ); ?>">
                    <h3 class="invf-producto-titulo"><?php echo esc_html( $item->nombre_producto ); ?></h3>
                    <?php if ( $item->codigo !== '' ) : ?><span class="invf-producto-codigo"><?php echo esc_html( $item->codigo ); ?></span><?php endif; ?>

                    <div class="invf-row">
                        <div class="invf-col invf-col-2">
                            <label class="invf-label">Cantidad contada <span class="invf-req">*</span></label>
                            <div class="invf-cant-wrap">
                                <input class="invf-input invf-input-cant" type="text" inputmode="decimal" pattern="[0-9.,]+" title="Solo números, puntos o comas" name="items[<?php echo (int) $item->id; ?>][cantidad]" required value="<?php echo esc_attr( floatval( $item->cantidad ) ); ?>" data-invf-cero>
                                <button type="button" class="invf-btn invf-btn-ghost invf-btn-sumar" data-invf-sumar title="El mismo producto está en otra parte: sume la cantidad encontrada">➕ Sumar</button>
                            </div>
                        </div>
                        <div class="invf-col">
                            <label class="invf-label">Unidad <span class="invf-req">*</span></label>
                            <select class="invf-select" name="items[<?php echo (int) $item->id; ?>][unidad_conteo]" required>
                                <?php echo invfacil_generar_opciones_unidad( $item->unidad_sistema, $item->unidad_conteo ); // phpcs:ignore WordPress.Security.EscapeOutput ?>
                            </select>
                        </div>
                    </div>
                    <label class="invf-label">Fecha de vencimiento</label>
                    <input class="invf-input" type="date" name="items[<?php echo (int) $item->id; ?>][fecha_vencimiento]" value="<?php echo esc_attr( $item->fecha_vencimiento ); ?>">
                    <label class="invf-label">Observaciones</label>
                    <textarea class="invf-textarea" name="items[<?php echo (int) $item->id; ?>][observaciones]" rows="2"><?php echo esc_textarea( $item->observaciones ); ?></textarea>
                </article>
            <?php endforeach; else : ?>
                <div class="inv-msj-warn">No hay productos precargados o ya no existen diferencias.</div>
            <?php endif; ?>
            </div>

            <template id="tpl-nuevo-producto">
                <article class="invf-producto invf-producto-nuevo" data-nombre="nuevo">
                    <h3 class="invf-producto-titulo">✨ Producto no listado</h3>
                    <label class="invf-label">Producto <span class="invf-req">*</span></label>
                    <input class="invf-input" type="text" name="nuevos_items[__IDX__][nombre_producto]" list="lista_prod_erp" required placeholder="Código - Nombre (buscar en el ERP)" autocomplete="off">
                    <div class="invf-row">
                        <div class="invf-col invf-col-2">
                            <label class="invf-label">Cantidad contada <span class="invf-req">*</span></label>
                            <div class="invf-cant-wrap">
                                <input class="invf-input invf-input-cant" type="text" inputmode="decimal" pattern="[0-9.,]+" name="nuevos_items[__IDX__][cantidad]" required value="0" data-invf-cero>
                                <button type="button" class="invf-btn invf-btn-ghost invf-btn-sumar" data-invf-sumar title="El mismo producto está en otra parte: sume la cantidad encontrada">➕ Sumar</button>
                            </div>
                        </div>
                        <div class="invf-col">
                            <label class="invf-label">Unidad <span class="invf-req">*</span></label>
                            <select class="invf-select" name="nuevos_items[__IDX__][unidad_conteo]" required>
                                <option value="">Elija…</option>
                                <?php foreach ( $unidades_base as $u ) : ?><option value="<?php echo esc_attr( $u ); ?>"><?php echo esc_html( $u ); ?></option><?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                    <label class="invf-label">Fecha de vencimiento</label>
                    <input class="invf-input" type="date" name="nuevos_items[__IDX__][fecha_vencimiento]">
                    <label class="invf-label">Observaciones</label>
                    <textarea class="invf-textarea" name="nuevos_items[__IDX__][observaciones]" rows="2"></textarea>
                    <button type="button" class="invf-btn invf-btn-danger invf-btn-sm" data-invf-quitar>❌ Quitar</button>
                </article>
            </template>
            <datalist id="lista_prod_erp"><?php foreach ( $productos_erp as $p ) : ?><option value="<?php echo esc_attr( $p->codigo . ' - ' . $p->nombre ); ?>"><?php endforeach; ?></datalist>

            <div class="invf-barra-envio">
                <button type="submit" class="invf-btn invf-btn-primary invf-btn-block invf-btn-lg inv-btn-enviar">Guardar / Verificar inventario</button>
            </div>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// SHORTCODE 2: JEFE DE PUNTO [historico_inventarios]
// ========================================================================
add_shortcode( 'historico_inventarios', 'invfacil_shortcode_historico' );

function invfacil_shortcode_historico() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }
    $usuario = wp_get_current_user();
    if ( ! invfacil_tiene_rol( 'invfacil_jefe', $usuario ) ) { return invfacil_pantalla_aviso( 'Solo los Jefes de Punto pueden ver esta sección.' ); }

    global $wpdb;
    $t_conteos = $wpdb->prefix . 'invfacil_conteos';
    $t_puntos  = $wpdb->prefix . 'invfacil_puntos';
    $historicos = $wpdb->get_results( $wpdb->prepare(
        "SELECT c.*, p.nombre_punto FROM $t_conteos c LEFT JOIN $t_puntos p ON p.id = c.punto_id WHERE c.jefe_id = %d AND c.estado IN (" . invfacil_sql_estados_cerrados() . ") ORDER BY c.fecha_asignacion DESC LIMIT 200",
        $usuario->ID
    ) );

    ob_start();
    ?>
    <div class="invf">
        <h2 class="invf-h2">Inventarios terminados</h2>
        <p class="invf-muted">Bienvenido, <?php echo esc_html( $usuario->display_name ); ?>. Aquí puede descargar los documentos oficiales.</p>
        <?php if ( $historicos ) : foreach ( $historicos as $h ) : ?>
            <article class="invf-tarjeta">
                <div class="invf-tarjeta-info">
                    <h3><?php echo esc_html( $h->nombre_punto ? $h->nombre_punto : 'Sede desconocida' ); ?></h3>
                    <p><?php echo esc_html( date_i18n( 'd/m/Y', strtotime( $h->fecha_asignacion ) ) ); ?></p>
                </div>
                <a href="<?php echo esc_url( add_query_arg( 'descargar_pdf_inventario', $h->id, home_url( '/' ) ) ); ?>" class="invf-btn invf-btn-primary" target="_blank" rel="noopener">📥 PDF</a>
            </article>
        <?php endforeach; else : ?>
            <div class="invf-vacio">No hay inventarios terminados para su revisión aún.</div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// SHORTCODE 3: TRASLADOS [crear_traslado]
// ========================================================================
add_shortcode( 'crear_traslado', 'invfacil_shortcode_crear_traslado' );

function invfacil_shortcode_crear_traslado() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }

    global $wpdb;
    $usuario      = wp_get_current_user();
    $t_bodegas    = $wpdb->prefix . 'invfacil_bodegas';
    $t_prod_erp   = $wpdb->prefix . 'invfacil_productos_erp';
    $t_traslados  = $wpdb->prefix . 'invfacil_traslados';
    $t_tras_items = $wpdb->prefix . 'invfacil_traslado_items';
    $mensaje      = '';
    $form         = array( 'motivo' => '', 'origen' => 0, 'destino' => 0, 'nombre_entrega' => '', 'nombre_recibe' => '' );

    static $procesado = false;

    if ( isset( $_POST['invfacil_cerrar_traslado'] ) && ! $procesado ) {
        $procesado = true;

        $origen_id  = absint( invfacil_post( 'bodega_origen', 0 ) );
        $destino_id = absint( invfacil_post( 'bodega_destino', 0 ) );
        $motivo     = sanitize_text_field( invfacil_post( 'motivo' ) );
        $nombre_e   = sanitize_text_field( invfacil_post( 'nombre_entrega' ) );
        $nombre_v   = sanitize_text_field( invfacil_post( 'nombre_recibe' ) );
        $firma_e    = invfacil_validar_firma( invfacil_post( 'firma_entrega_b64' ) );
        $firma_v    = invfacil_validar_firma( invfacil_post( 'firma_verifica_b64' ) );
        $form       = array( 'motivo' => $motivo, 'origen' => $origen_id, 'destino' => $destino_id, 'nombre_entrega' => $nombre_e, 'nombre_recibe' => $nombre_v );

        $n_origen  = $wpdb->get_var( $wpdb->prepare( "SELECT nombre_bodega FROM $t_bodegas WHERE id = %d", $origen_id ) );
        $n_destino = $wpdb->get_var( $wpdb->prepare( "SELECT nombre_bodega FROM $t_bodegas WHERE id = %d", $destino_id ) );

        // Productos: se valida y se normaliza antes de guardar nada.
        $lineas = array();
        $crudos = ( isset( $_POST['productos'] ) && is_array( $_POST['productos'] ) ) ? array_slice( wp_unslash( $_POST['productos'] ), 0, 300 ) : array();
        foreach ( $crudos as $prod ) {
            if ( ! is_array( $prod ) || empty( $prod['info'] ) ) { continue; }
            $info     = explode( ' - ', sanitize_text_field( $prod['info'] ), 2 );
            $codigo   = trim( $info[0] );
            $nombre   = isset( $info[1] ) ? trim( $info[1] ) : '';
            $cantidad = invfacil_parse_cantidad( isset( $prod['cantidad'] ) ? $prod['cantidad'] : 0 );
            $unidad   = sanitize_text_field( isset( $prod['unidad'] ) ? $prod['unidad'] : '' );
            if ( $codigo === '' || $cantidad <= 0 ) { continue; }

            $oficial = $wpdb->get_var( $wpdb->prepare( "SELECT nombre FROM $t_prod_erp WHERE codigo = %s", $codigo ) );
            if ( $oficial ) { $nombre = $oficial; }
            $lineas[] = array( 'codigo' => $codigo, 'nombre' => $nombre, 'cantidad' => $cantidad, 'unidad' => $unidad !== '' ? $unidad : 'Unidad' );
        }

        $error = '';
        if ( ! invfacil_nonce_valido( 'traslado' ) )                { $error = 'La sesión del formulario expiró. Recargue la página e intente de nuevo.'; }
        elseif ( ! $n_origen || ! $n_destino )                      { $error = 'Seleccione una bodega de origen y una de destino válidas.'; }
        elseif ( $origen_id === $destino_id )                       { $error = 'La bodega de origen y la de destino no pueden ser la misma.'; }
        elseif ( $motivo === '' )                                   { $error = 'Indique el motivo del traslado.'; }
        elseif ( empty( $lineas ) )                                 { $error = 'Agregue al menos un producto con cantidad mayor que cero.'; }
        elseif ( $nombre_e === '' || $nombre_v === '' )             { $error = 'Los nombres de quien entrega y de quien recibe son obligatorios.'; }
        elseif ( ! $firma_e || ! $firma_v )                         { $error = 'Ambas firmas son obligatorias.'; }

        if ( $error !== '' ) {
            $mensaje = invfacil_aviso( '⚠️ Operación denegada: ' . esc_html( $error ), 'warn' );
        } else {
            $wpdb->query( 'START TRANSACTION' );
            $ok = $wpdb->insert( $t_traslados, array(
                'bodega_origen_id'      => $origen_id,
                'bodega_destino_id'     => $destino_id,
                'bodega_origen_nombre'  => $n_origen,
                'bodega_destino_nombre' => $n_destino,
                'motivo'                => $motivo,
                'tipo_salida'           => '510 TRASLADO SALIDA ENTRE BODEGAS',
                'tipo_entrada'          => '501 TRASLADO ENTRADA ENTRE BODEGAS',
                'fecha_traslado'        => current_time( 'mysql' ),
                'estado'                => 'pendiente_erp',
                'elaborador_id'         => $usuario->ID,
                'firma_entrega'         => $firma_e,
                'firma_verifica'        => $firma_v,
                'nombre_entrega'        => $nombre_e,
                'nombre_recibe'         => $nombre_v,
            ) );
            $traslado_id = (int) $wpdb->insert_id;

            if ( $ok && $traslado_id ) {
                foreach ( $lineas as $l ) {
                    $ok = $ok && false !== $wpdb->insert( $t_tras_items, array(
                        'traslado_id' => $traslado_id, 'producto_codigo' => $l['codigo'], 'producto_nombre' => $l['nombre'],
                        'cantidad' => $l['cantidad'], 'unidad_medida' => $l['unidad'],
                    ) );
                }
            }

            if ( $ok && $traslado_id ) {
                $wpdb->query( 'COMMIT' );
                invfacil_registrar_bitacora( "Elaboró el Traslado ID: #TR-$traslado_id (De '$n_origen' a '$n_destino')" );
                $url_pdf = add_query_arg( 'descargar_pdf_traslado', $traslado_id, home_url( '/' ) );
                return '<div class="invf"><div class="invf-exito"><div class="invf-vacio-ico">✅</div><h2 class="invf-h2">Traslado #TR-' . $traslado_id . ' guardado y firmado</h2>'
                    . '<a class="invf-btn invf-btn-primary invf-btn-block invf-btn-lg" target="_blank" rel="noopener" href="' . esc_url( $url_pdf ) . '">📄 Ver / descargar PDF</a>'
                    . '<a class="invf-btn invf-btn-ghost invf-btn-block" href="' . esc_url( remove_query_arg( array_keys( $_GET ) ) ) . '">➕ Crear otro traslado</a></div>'
                    . invfacil_script_limpiar_historial() . '</div>';
            }
            $wpdb->query( 'ROLLBACK' );
            $mensaje = invfacil_aviso( 'No se pudo guardar el traslado. Intente de nuevo.', 'error' );
        }
    }

    $bodegas       = $wpdb->get_results( "SELECT id, nombre_bodega FROM $t_bodegas ORDER BY nombre_bodega ASC" );
    $productos_erp = $wpdb->get_results( "SELECT codigo, nombre FROM $t_prod_erp ORDER BY nombre ASC" );

    ob_start();
    ?>
    <div class="invf">
        <?php echo $mensaje; ?>
        <h2 class="invf-h2">Crear traslado de inventario</h2>

        <form method="post" action="" id="formTraslado" data-invf-firmas data-invf-bloquear="Generando traslado…">
            <?php echo invfacil_campo_nonce( 'traslado' ); ?>

            <section class="invf-card">
                <h3 class="invf-h3"><span class="invf-paso">1</span> Origen y destino</h3>
                <label class="invf-label" for="bodega_origen">510 · Traslado salida (origen)</label>
                <select class="invf-select" id="bodega_origen" name="bodega_origen" required>
                    <option value="">Seleccione la bodega…</option>
                    <?php foreach ( $bodegas as $b ) : ?><option value="<?php echo (int) $b->id; ?>" <?php selected( $form['origen'], (int) $b->id ); ?>><?php echo esc_html( $b->nombre_bodega ); ?></option><?php endforeach; ?>
                </select>
                <label class="invf-label" for="bodega_destino">501 · Traslado entrada (destino)</label>
                <select class="invf-select" id="bodega_destino" name="bodega_destino" required>
                    <option value="">Seleccione la bodega…</option>
                    <?php foreach ( $bodegas as $b ) : ?><option value="<?php echo (int) $b->id; ?>" <?php selected( $form['destino'], (int) $b->id ); ?>><?php echo esc_html( $b->nombre_bodega ); ?></option><?php endforeach; ?>
                </select>
                <label class="invf-label" for="motivo">Motivo</label>
                <input class="invf-input" type="text" id="motivo" name="motivo" required maxlength="200" placeholder="Ej: Traslado por reabastecimiento" value="<?php echo esc_attr( $form['motivo'] ); ?>">
            </section>

            <section class="invf-card">
                <h3 class="invf-h3"><span class="invf-paso">2</span> Productos a trasladar</h3>
                <div id="traslado-items-container" data-invf-filas>
                    <div class="invf-fila-producto">
                        <label class="invf-label">Producto (código - nombre)</label>
                        <input class="invf-input" type="text" name="productos[0][info]" list="lista_productos_erp" required autocomplete="off">
                        <div class="invf-row">
                            <div class="invf-col"><label class="invf-label">Cantidad</label><input class="invf-input" type="text" inputmode="decimal" pattern="[0-9.,]+" name="productos[0][cantidad]" required></div>
                            <div class="invf-col"><label class="invf-label">Unidad</label><input class="invf-input" type="text" name="productos[0][unidad]" list="lista_unidades" required></div>
                        </div>
                    </div>
                </div>
                <button type="button" class="invf-btn invf-btn-ghost invf-btn-block" id="btn-agregar-fila">➕ Agregar otro producto</button>
                <template id="tpl-fila-traslado">
                    <div class="invf-fila-producto">
                        <label class="invf-label">Producto (código - nombre)</label>
                        <input class="invf-input" type="text" name="productos[__IDX__][info]" list="lista_productos_erp" required autocomplete="off">
                        <div class="invf-row">
                            <div class="invf-col"><label class="invf-label">Cantidad</label><input class="invf-input" type="text" inputmode="decimal" pattern="[0-9.,]+" name="productos[__IDX__][cantidad]" required></div>
                            <div class="invf-col"><label class="invf-label">Unidad</label><input class="invf-input" type="text" name="productos[__IDX__][unidad]" list="lista_unidades" required></div>
                        </div>
                        <button type="button" class="invf-btn invf-btn-danger invf-btn-sm" data-invf-quitar>❌ Quitar</button>
                    </div>
                </template>
            </section>

            <section class="invf-card">
                <h3 class="invf-h3"><span class="invf-paso">3</span> Firmas</h3>
                <p class="invf-muted">Ambas firmas y nombres son obligatorios para generar el PDF oficial.</p>
                <input type="hidden" name="firma_entrega_b64" value="">
                <input type="hidden" name="firma_verifica_b64" value="">

                <div class="invf-firma">
                    <h4 class="invf-h4">✍️ Quien entrega</h4>
                    <input class="invf-input" type="text" name="nombre_entrega" required maxlength="120" placeholder="Nombre completo" value="<?php echo esc_attr( $form['nombre_entrega'] ); ?>" autocomplete="name">
                    <canvas class="invf-pad" data-invf-pad="firma_entrega_b64" aria-label="Firma de quien entrega"></canvas>
                    <button type="button" class="invf-btn invf-btn-ghost invf-btn-sm" data-invf-limpiar>🧹 Limpiar firma</button>
                </div>
                <div class="invf-firma">
                    <h4 class="invf-h4">✍️ Quien recibe</h4>
                    <input class="invf-input" type="text" name="nombre_recibe" required maxlength="120" placeholder="Nombre completo" value="<?php echo esc_attr( $form['nombre_recibe'] ); ?>">
                    <canvas class="invf-pad" data-invf-pad="firma_verifica_b64" aria-label="Firma de quien recibe"></canvas>
                    <button type="button" class="invf-btn invf-btn-ghost invf-btn-sm" data-invf-limpiar>🧹 Limpiar firma</button>
                </div>
            </section>

            <div class="invf-barra-envio">
                <button type="submit" name="invfacil_cerrar_traslado" value="1" class="invf-btn invf-btn-success invf-btn-block invf-btn-lg">✅ Generar y firmar traslado</button>
            </div>

            <datalist id="lista_productos_erp"><?php foreach ( $productos_erp as $p ) : ?><option value="<?php echo esc_attr( $p->codigo . ' - ' . $p->nombre ); ?>"><?php endforeach; ?></datalist>
            <datalist id="lista_unidades"><option value="Unidad"><option value="Gramo"><option value="Libra"><option value="Kilo"><option value="Mililitro"><option value="Litro"></datalist>
        </form>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// PANELES [panel_admin_inventario] y [panel_auditor_inventario]
// ========================================================================
add_shortcode( 'panel_admin_inventario', function () { return invfacil_render_panel_full( 'admin' ); } );
add_shortcode( 'panel_auditor_inventario', function () { return invfacil_render_panel_full( 'auditor' ); } );

/** Lee un CSV de productos (código, nombre[, cantidad, unidad]) y devuelve las filas ya limpias. */
function invfacil_leer_csv_productos( $ruta, $max_filas = 20000 ) {
    $filas  = array();
    $handle = fopen( $ruta, 'r' );
    if ( ! $handle ) { return $filas; }
    $delimitador = invfacil_detectar_delimitador( $handle );
    $vistos = array();
    while ( ( $d = fgetcsv( $handle, 10000, $delimitador ) ) !== false && count( $filas ) < $max_filas ) {
        if ( ! isset( $d[0], $d[1] ) ) { continue; }
        $cod = invfacil_texto_utf8( $d[0] );
        $nom = invfacil_texto_utf8( $d[1] );
        if ( $cod === '' || $nom === '' || in_array( mb_strtolower( $cod ), array( 'codigo', 'código', 'código bodega', 'codigo bodega' ), true ) ) { continue; }
        if ( isset( $vistos[ $cod ] ) ) { continue; }
        $vistos[ $cod ] = true;
        $unidad = ( isset( $d[3] ) && trim( $d[3] ) !== '' ) ? ucfirst( mb_strtolower( invfacil_texto_utf8( $d[3] ) ) ) : 'Unidad';
        $filas[] = array( 'codigo' => $cod, 'nombre' => $nom, 'cantidad' => isset( $d[2] ) ? invfacil_parse_cantidad( $d[2] ) : 0, 'unidad' => $unidad );
    }
    fclose( $handle );
    return $filas;
}

function invfacil_render_panel_full( $modo = 'admin' ) {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }
    if ( $modo === 'admin' && ! invfacil_es_admin() )    { return invfacil_pantalla_aviso( 'Acceso denegado.' ); }
    if ( $modo === 'auditor' && ! invfacil_es_auditor() ) { return invfacil_pantalla_aviso( 'Acceso denegado.' ); }

    global $wpdb;
    $t_puntos   = $wpdb->prefix . 'invfacil_puntos';
    $t_conteos  = $wpdb->prefix . 'invfacil_conteos';
    $t_items    = $wpdb->prefix . 'invfacil_conteo_items';
    $t_erp      = $wpdb->prefix . 'invfacil_productos_erp';
    $t_bitacora = $wpdb->prefix . 'invfacil_bitacora';
    $mensaje    = '';
    $expirado   = invfacil_aviso( 'La sesión del formulario expiró. Recargue la página e intente de nuevo.', 'warn' );

    static $procesado = false;
    $es_post = ( 'POST' === $_SERVER['REQUEST_METHOD'] ) && ! $procesado;

    // ---- Crear punto -----------------------------------------------------
    if ( $es_post && isset( $_POST['invfacil_crear_punto'] ) ) {
        $procesado = true;
        $nombre = sanitize_text_field( invfacil_post( 'nombre_punto' ) );
        $jefe   = absint( invfacil_post( 'jefe_id', 0 ) );
        $bodega_seven = sanitize_text_field( invfacil_post( 'bodega_seven' ) );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( $nombre === '' || ! invfacil_tiene_rol( 'invfacil_jefe', get_userdata( $jefe ) ) ) { $mensaje = invfacil_aviso( '⚠️ Indique un nombre y un jefe de punto válido.', 'warn' ); }
        else {
            $wpdb->insert( $t_puntos, array( 'nombre_punto' => $nombre, 'jefe_id' => $jefe, 'bodega_seven' => $bodega_seven ) );
            invfacil_registrar_bitacora( "Creó el punto de atención '$nombre'" );
            $mensaje = invfacil_aviso( '✅ Punto de atención creado.' );
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Guardar bodega SEVEN de un punto --------------------------------
    if ( $es_post && isset( $_POST['invfacil_guardar_bodega_seven'] ) ) {
        $procesado = true;
        $id = absint( invfacil_post( 'punto_id', 0 ) );
        $bodega_seven = sanitize_text_field( invfacil_post( 'bodega_seven' ) );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        else {
            $wpdb->update( $t_puntos, array( 'bodega_seven' => $bodega_seven ), array( 'id' => $id ) );
            invfacil_registrar_bitacora( "Actualizó la bodega SEVEN del punto #$id" );
            $mensaje = invfacil_aviso( '✅ Bodega de SEVEN actualizada.' );
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Eliminar punto --------------------------------------------------
    if ( $es_post && isset( $_POST['del_punto'] ) ) {
        $procesado = true;
        $id = absint( $_POST['del_punto'] );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t_conteos WHERE punto_id = %d", $id ) ) > 0 ) {
            $mensaje = invfacil_aviso( '⚠️ No se puede eliminar una sede que ya tiene inventarios registrados.', 'warn' );
        } else {
            $wpdb->delete( $t_puntos, array( 'id' => $id ) );
            invfacil_registrar_bitacora( "Eliminó el punto de atención #$id" );
            $mensaje = invfacil_aviso( '✅ Punto eliminado.' );
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Base maestra ----------------------------------------------------
    if ( $es_post && isset( $_POST['cargar_maestra'] ) ) {
        $procesado = true;
        $archivo = invfacil_validar_subida( 'csv_maestra', array( 'csv', 'txt' ), 20 );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( is_wp_error( $archivo ) ) { $mensaje = invfacil_aviso( esc_html( $archivo->get_error_message() ), 'error' ); }
        else {
            $filas = invfacil_leer_csv_productos( $archivo );
            if ( empty( $filas ) ) {
                $mensaje = invfacil_aviso( '⚠️ No se encontraron productos válidos (se esperan columnas Código y Nombre).', 'warn' );
            } else {
                $wpdb->query( 'START TRANSACTION' );
                if ( isset( $_POST['reemplazar_maestra'] ) ) { $wpdb->query( "DELETE FROM $t_erp" ); }
                foreach ( $filas as $f ) {
                    $wpdb->query( $wpdb->prepare( "REPLACE INTO $t_erp (codigo, nombre) VALUES (%s, %s)", $f['codigo'], $f['nombre'] ) );
                }
                $wpdb->query( 'COMMIT' );
                invfacil_registrar_bitacora( 'Actualizó la Base Maestra desde el Frontend (' . count( $filas ) . ' ítems)' );
                $mensaje = invfacil_aviso( '✅ Base maestra actualizada: ' . count( $filas ) . ' productos.' );
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Asignar inventario ---------------------------------------------
    if ( $es_post && isset( $_POST['invfacil_asignar'] ) ) {
        $procesado = true;
        $punto_id = absint( invfacil_post( 'punto_id', 0 ) );
        $verif_id = absint( invfacil_post( 'verificador_id', 0 ) );
        $jefe_id  = absint( invfacil_post( 'jefe_id', 0 ) );
        $archivo  = invfacil_validar_subida( 'csv_productos', array( 'csv', 'txt' ), 20 );
        $punto    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_puntos WHERE id = %d", $punto_id ) );

        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( ! $punto || ! invfacil_tiene_rol( 'invfacil_verificador', get_userdata( $verif_id ) ) || ! invfacil_tiene_rol( 'invfacil_jefe', get_userdata( $jefe_id ) ) ) {
            $mensaje = invfacil_aviso( '⚠️ Seleccione una sede, un verificador y un jefe de punto válidos.', 'warn' );
        } elseif ( is_wp_error( $archivo ) ) { $mensaje = invfacil_aviso( esc_html( $archivo->get_error_message() ), 'error' ); }
        else {
            $filas = invfacil_leer_csv_productos( $archivo );
            $hace_30 = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 30 );
            $duplicado = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t_conteos WHERE punto_id = %d AND verificador_id = %d AND fecha_asignacion > %s", $punto_id, $verif_id, $hace_30 ) );

            if ( empty( $filas ) ) {
                $mensaje = invfacil_aviso( '⚠️ El archivo no contiene productos válidos (Código, Nombre, Cantidad, Unidad).', 'warn' );
            } elseif ( $duplicado ) {
                $mensaje = invfacil_aviso( '⚠️ Ya creó una asignación idéntica hace unos segundos. Se bloqueó el duplicado.', 'warn' );
            } else {
                $error_bd  = '';
                $conteo_id = invfacil_crear_asignacion( $punto_id, $verif_id, $jefe_id, $filas, $error_bd );
                if ( $conteo_id ) {
                    invfacil_registrar_bitacora( "Asignó inventario desde Frontend para la sede '{$punto->nombre_punto}' (" . count( $filas ) . ' productos)' );
                    $mensaje = invfacil_aviso( '✅ Asignación creada y enviada al verificador (' . count( $filas ) . ' productos).' );
                } else {
                    $mensaje = invfacil_aviso( 'No se pudo crear la asignación. Intente de nuevo.' . ( $error_bd !== '' ? ' (' . esc_html( $error_bd ) . ')' : '' ), 'error' );
                }
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Traer existencias de SEVEN y asignar -----------------------------
    if ( $es_post && isset( $_POST['invfacil_asignar_seven'] ) ) {
        $procesado = true;
        $punto_id = absint( invfacil_post( 'punto_id', 0 ) );
        $verif_id = absint( invfacil_post( 'verificador_id', 0 ) );
        $jefe_id  = absint( invfacil_post( 'jefe_id', 0 ) );
        $punto    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_puntos WHERE id = %d", $punto_id ) );

        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( ! $punto || ! invfacil_tiene_rol( 'invfacil_verificador', get_userdata( $verif_id ) ) || ! invfacil_tiene_rol( 'invfacil_jefe', get_userdata( $jefe_id ) ) ) {
            $mensaje = invfacil_aviso( '⚠️ Seleccione una sede, un verificador y un jefe de punto válidos.', 'warn' );
        } elseif ( trim( (string) $punto->bodega_seven ) === '' ) {
            $mensaje = invfacil_aviso( '⚠️ Esta sede no tiene configurado un código de bodega de SEVEN (BOD_CODI). Edítelo en "Sedes".', 'warn' );
        } else {
            $hace_30   = gmdate( 'Y-m-d H:i:s', current_time( 'timestamp' ) - 30 );
            $duplicado = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t_conteos WHERE punto_id = %d AND verificador_id = %d AND fecha_asignacion > %s", $punto_id, $verif_id, $hace_30 ) );
            $filas     = invfacil_seven_consultar_existencias( $punto->bodega_seven );

            if ( $duplicado ) {
                $mensaje = invfacil_aviso( '⚠️ Ya creó una asignación idéntica hace unos segundos. Se bloqueó el duplicado.', 'warn' );
            } elseif ( is_wp_error( $filas ) ) {
                $mensaje = invfacil_aviso( esc_html( $filas->get_error_message() ), 'error' );
            } elseif ( empty( $filas ) ) {
                $mensaje = invfacil_aviso( '⚠️ SEVEN no devolvió existencias para esa bodega.', 'warn' );
            } else {
                foreach ( $filas as $f ) {
                    $wpdb->query( $wpdb->prepare(
                        "REPLACE INTO $t_erp (codigo, nombre, codigo_interno, uni_codi_seven) VALUES (%s, %s, %s, %s)",
                        $f['codigo'], $f['nombre'], $f['codigo_interno'], $f['uni_codi_seven']
                    ) );
                }
                $error_bd  = '';
                $conteo_id = invfacil_crear_asignacion( $punto_id, $verif_id, $jefe_id, $filas, $error_bd );
                if ( $conteo_id ) {
                    invfacil_registrar_bitacora( "Asignó inventario desde Frontend (existencias de SEVEN) para la sede '{$punto->nombre_punto}' (" . count( $filas ) . ' productos)' );
                    $mensaje = invfacil_aviso( '✅ Existencias traídas de SEVEN y asignación creada (' . count( $filas ) . ' productos).' );
                } else {
                    $mensaje = invfacil_aviso( 'No se pudo crear la asignación. Intente de nuevo.' . ( $error_bd !== '' ? ' (' . esc_html( $error_bd ) . ')' : '' ), 'error' );
                }
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Enviar a SEVEN (histórico) ---------------------------------------
    if ( $es_post && isset( $_POST['invfacil_enviar_seven'] ) && $modo === 'admin' ) {
        $procesado = true;
        $conteo_id = absint( $_POST['invfacil_enviar_seven'] );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        else {
            $r = invfacil_seven_procesar_envio( $conteo_id );
            if ( 'error' === $r['estado'] ) {
                $mensaje = invfacil_aviso( '⚠️ ' . esc_html( $r['mensaje'] ), 'error' );
            } else {
                $mensaje = invfacil_aviso( ( $r['fallidos'] > 0 ? '⚠️ ' : '✅ ' ) . esc_html( $r['mensaje'] ), $r['fallidos'] > 0 ? 'warn' : 'ok' );
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Rescate offline -------------------------------------------------
    if ( $es_post && isset( $_POST['invfacil_rescatar_offline'] ) ) {
        $procesado = true;
        $conteo_id = absint( invfacil_post( 'conteo_rescate_id', 0 ) );
        $archivo   = invfacil_validar_subida( 'csv_respaldo', array( 'csv', 'txt' ), 10 );
        $conteo    = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_conteos WHERE id = %d AND estado = 'pendiente'", $conteo_id ) );

        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        elseif ( ! $conteo || is_wp_error( $archivo ) || ! ( $handle = fopen( $archivo, 'r' ) ) ) {
            $mensaje = invfacil_aviso( '⚠️ Error al leer el archivo o la asignación ya no está pendiente.', 'warn' );
        } else {
            $primera   = fgets( $handle );
            $delim     = ( strpos( $primera, ';' ) !== false ) ? ';' : ',';
            rewind( $handle );
            $es_js     = ( strpos( $primera, 'ID_Item' ) !== false );
            fgetcsv( $handle, 10000, $delim ); // encabezado

            $intento_csv = 0;
            $filas = array();
            while ( ( $d = fgetcsv( $handle, 10000, $delim ) ) !== false && count( $filas ) < 20000 ) {
                if ( count( $d ) < 2 ) { continue; }
                if ( $es_js ) {
                    if ( $intento_csv === 0 && isset( $d[7] ) ) { $intento_csv = intval( trim( $d[7] ) ); }
                    $filas[] = array(
                        'id' => intval( preg_replace( '/\xEF\xBB\xBF/', '', trim( $d[0] ) ) ),
                        'codigo' => sanitize_text_field( trim( $d[1] ) ), 'nombre' => sanitize_text_field( trim( isset( $d[2] ) ? $d[2] : '' ) ),
                        'cantidad' => invfacil_parse_cantidad( isset( $d[3] ) ? $d[3] : 0 ),
                        'unidad' => sanitize_text_field( trim( isset( $d[4] ) ? $d[4] : 'Unidad' ) ),
                        'fecha' => invfacil_parse_fecha( isset( $d[5] ) ? $d[5] : '' ),
                        'obs' => sanitize_textarea_field( trim( isset( $d[6] ) ? $d[6] : '' ) ),
                    );
                } else {
                    $cod = sanitize_text_field( preg_replace( '/\xEF\xBB\xBF/', '', trim( $d[0] ) ) );
                    if ( $cod !== '' ) {
                        $filas[] = array( 'id' => 0, 'codigo' => $cod, 'nombre' => sanitize_text_field( isset( $d[2] ) ? trim( $d[2] ) : '' ),
                            'cantidad' => invfacil_parse_cantidad( isset( $d[5] ) ? $d[5] : 0 ), 'unidad' => 'Unidad', 'fecha' => null, 'obs' => '' );
                    }
                }
            }
            fclose( $handle );
            if ( $intento_csv === 0 ) { $intento_csv = 1; }

            if ( $es_js && $intento_csv === 1 && intval( $conteo->intento ) === 2 ) {
                $mensaje = invfacil_aviso( '⚠️ <strong>Operación denegada:</strong> este respaldo es del intento 1, pero el servidor ya había recibido esos datos. El verificador debe completar el reconteo en su pantalla.', 'warn' );
            } elseif ( $es_js && $intento_csv === 2 && intval( $conteo->intento ) === 1 ) {
                $mensaje = invfacil_aviso( '⚠️ <strong>Archivo inválido:</strong> es un respaldo del intento 2 para un inventario que está en el intento 1.', 'warn' );
            } else {
                $wpdb->query( 'START TRANSACTION' );
                foreach ( $filas as $f ) {
                    if ( $f['id'] > 0 ) {
                        $wpdb->update( $t_items, array( 'cantidad' => $f['cantidad'], 'unidad_conteo' => $f['unidad'], 'fecha_vencimiento' => $f['fecha'], 'observaciones' => $f['obs'] ), array( 'id' => $f['id'], 'conteo_id' => $conteo_id ) );
                    } elseif ( $f['codigo'] !== '' ) {
                        $existe = $wpdb->get_var( $wpdb->prepare( "SELECT id FROM $t_items WHERE conteo_id = %d AND codigo = %s", $conteo_id, $f['codigo'] ) );
                        if ( $existe ) {
                            $wpdb->update( $t_items, array( 'cantidad' => $f['cantidad'] ), array( 'id' => $existe ) );
                        } else {
                            $wpdb->insert( $t_items, array( 'conteo_id' => $conteo_id, 'codigo' => $f['codigo'], 'nombre_producto' => $f['nombre'], 'cantidad_esperada' => 0, 'unidad_sistema' => $f['unidad'], 'unidad_conteo' => $f['unidad'], 'cantidad' => $f['cantidad'] ) );
                        }
                    }
                }

                $cerrar = true;
                if ( invfacil_exigir_reconteo() && intval( $conteo->intento ) === 1 ) {
                    $dif = $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t_items WHERE conteo_id = %d AND ROUND(cantidad, 2) != ROUND(cantidad_esperada, 2)", $conteo_id ) );
                    if ( $dif > 0 ) {
                        $wpdb->update( $t_conteos, array( 'intento' => 2 ), array( 'id' => $conteo_id ) );
                        $cerrar  = false;
                        $mensaje = invfacil_aviso( '✅ Datos procesados. ⚠️ Hay diferencias: el inventario pasó a reconteo (intento 2).', 'warn' );
                    }
                }
                $wpdb->query( 'COMMIT' );

                if ( $cerrar ) {
                    $res = invfacil_cerrar_inventario( $conteo_id );
                    if ( $res['ok'] ) {
                        invfacil_registrar_bitacora( "Rescate manual finalizó el inventario #$conteo_id (Intento: {$conteo->intento})" );
                        $mensaje = invfacil_aviso( '✅ Datos procesados. Inventario cuadrado y cerrado. ' . esc_html( $res['mensaje'] ) );
                    } else {
                        $mensaje = invfacil_aviso( esc_html( $res['mensaje'] ), 'error' );
                    }
                }
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Anular / borrar -------------------------------------------------
    if ( $es_post && isset( $_POST['anular'] ) ) {
        $procesado = true;
        $id = absint( $_POST['anular'] );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        else {
            $wpdb->query( $wpdb->prepare( "UPDATE $t_conteos SET estado = 'anulado' WHERE id = %d AND estado = 'pendiente'", $id ) );
            invfacil_registrar_bitacora( "Anuló la asignación de inventario #$id" );
            $mensaje = invfacil_aviso( '⚠️ Asignación anulada.', 'warn' );
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    if ( $es_post && isset( $_POST['borrar'] ) ) {
        $procesado = true;
        $id = absint( $_POST['borrar'] );
        if ( ! invfacil_nonce_valido( 'panel' ) ) { $mensaje = $expirado; }
        else {
            $estado = $wpdb->get_var( $wpdb->prepare( "SELECT estado FROM $t_conteos WHERE id = %d", $id ) );
            if ( ! $estado || invfacil_estado_es_cerrado( $estado ) ) {
                $mensaje = invfacil_aviso( '⚠️ Los inventarios terminados no se pueden borrar.', 'warn' );
            } else {
                $wpdb->delete( $t_items, array( 'conteo_id' => $id ) );
                $wpdb->delete( $t_conteos, array( 'id' => $id ) );
                invfacil_registrar_bitacora( "Borró el registro de inventario #$id (estado: $estado)" );
                $mensaje = invfacil_aviso( '✅ Registro borrado.' );
            }
        }
        $mensaje .= invfacil_script_limpiar_historial();
    }

    // ---- Datos para la vista --------------------------------------------
    $puntos     = $wpdb->get_results( "SELECT * FROM $t_puntos ORDER BY nombre_punto ASC" );
    $jefes      = get_users( array( 'role' => 'invfacil_jefe' ) );
    $verifs     = get_users( array( 'role' => 'invfacil_verificador' ) );
    $nombres_pt = array();
    foreach ( $puntos as $p ) { $nombres_pt[ $p->id ] = $p->nombre_punto; }
    $pendientes = $wpdb->get_results( "SELECT * FROM $t_conteos WHERE estado = 'pendiente' ORDER BY fecha_asignacion ASC" );
    $historico  = $wpdb->get_results( "SELECT * FROM $t_conteos ORDER BY fecha_asignacion DESC LIMIT 100" );
    $logs       = ( $modo === 'auditor' ) ? $wpdb->get_results( "SELECT * FROM $t_bitacora ORDER BY fecha_hora DESC LIMIT 100" ) : array();
    $total_maestra = (int) $wpdb->get_var( "SELECT COUNT(*) FROM $t_erp" );

    ob_start();
    ?>
    <div class="invf">
        <?php echo $mensaje; ?>
        <nav class="invf-tabs" role="tablist">
            <button type="button" class="invf-tab is-active" data-invf-tab="tab-inventarios" role="tab">📋 Inventarios</button>
            <button type="button" class="invf-tab" data-invf-tab="tab-puntos" role="tab">📍 Puntos</button>
            <button type="button" class="invf-tab" data-invf-tab="tab-historico" role="tab">📂 Histórico</button>
            <?php if ( $modo === 'auditor' ) : ?><button type="button" class="invf-tab" data-invf-tab="tab-bitacora" role="tab">🕵️ Bitácora</button><?php endif; ?>
        </nav>

        <div id="tab-inventarios" class="invf-panel is-active">
            <section class="invf-card invf-accent-green">
                <h2 class="invf-h2">📚 1. Base maestra (diccionario)</h2>
                <form method="post" enctype="multipart/form-data" data-invf-bloquear="Cargando…">
                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                    <label class="invf-label">Archivo CSV general</label>
                    <input class="invf-input invf-file" type="file" name="csv_maestra" accept=".csv,.txt" required>
                    <label class="invf-check"><input type="checkbox" name="reemplazar_maestra" value="1"> Reemplazar lista actual</label>
                    <button type="submit" name="cargar_maestra" value="1" class="invf-btn invf-btn-success invf-btn-block">Cargar base</button>
                </form>
                <p class="invf-muted">Productos en el sistema: <strong><?php echo $total_maestra; ?></strong></p>
            </section>

            <section class="invf-card invf-accent-blue">
                <h2 class="invf-h2">📋 2. Asignar inventario a una sede</h2>
                <form method="post" enctype="multipart/form-data" data-invf-bloquear="Asignando…">
                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                    <label class="invf-label">Punto de atención (sede)</label>
                    <select class="invf-select" name="punto_id" required>
                        <option value="">Seleccionar sede…</option>
                        <?php foreach ( $puntos as $p ) : ?><option value="<?php echo (int) $p->id; ?>"><?php echo esc_html( $p->nombre_punto ); ?></option><?php endforeach; ?>
                    </select>
                    <label class="invf-label">Archivo base de la sede (CSV)</label>
                    <input class="invf-input invf-file" type="file" name="csv_productos" accept=".csv,.txt">
                    <p class="invf-muted">No es necesario si va a usar "Traer existencias de SEVEN" abajo.</p>
                    <label class="invf-label">Verificador asignado</label>
                    <select class="invf-select" name="verificador_id" required>
                        <option value="">Seleccionar verificador…</option>
                        <?php foreach ( $verifs as $v ) : ?><option value="<?php echo (int) $v->ID; ?>"><?php echo esc_html( invfacil_nombre_usuario( $v ) ); ?></option><?php endforeach; ?>
                    </select>
                    <label class="invf-label">Jefe de punto asignado</label>
                    <select class="invf-select" name="jefe_id" required>
                        <option value="">Seleccionar jefe…</option>
                        <?php foreach ( $jefes as $j ) : ?><option value="<?php echo (int) $j->ID; ?>"><?php echo esc_html( invfacil_nombre_usuario( $j ) ); ?></option><?php endforeach; ?>
                    </select>
                    <button type="submit" name="invfacil_asignar" value="1" class="invf-btn invf-btn-primary invf-btn-block">Generar asignación con el archivo CSV</button>
                    <button type="submit" name="invfacil_asignar_seven" value="1" formnovalidate class="invf-btn invf-btn-success invf-btn-block">🔗 Traer existencias de SEVEN y crear asignación</button>
                </form>
            </section>

            <section class="invf-card invf-accent-red">
                <h2 class="invf-h2">🆘 3. Cargar respaldo offline</h2>
                <p class="invf-muted">Úselo solo si el verificador descargó el respaldo en la bodega al quedarse sin internet.</p>
                <form method="post" enctype="multipart/form-data" data-invf-bloquear="Procesando respaldo…">
                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                    <label class="invf-label">Inventario atascado (pendiente)</label>
                    <select class="invf-select" name="conteo_rescate_id" required>
                        <option value="">Seleccione el inventario…</option>
                        <?php foreach ( $pendientes as $cp ) : ?>
                            <option value="<?php echo (int) $cp->id; ?>">ID #<?php echo (int) $cp->id; ?> · <?php echo esc_html( isset( $nombres_pt[ $cp->punto_id ] ) ? $nombres_pt[ $cp->punto_id ] : 'Sede' ); ?> (intento <?php echo (int) $cp->intento; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <label class="invf-label">Archivo de respaldo (.csv)</label>
                    <input class="invf-input invf-file" type="file" name="csv_respaldo" accept=".csv,.txt" required>
                    <button type="submit" name="invfacil_rescatar_offline" value="1" class="invf-btn invf-btn-danger invf-btn-block">Subir y verificar datos</button>
                </form>
            </section>
        </div>

        <div id="tab-puntos" class="invf-panel">
            <section class="invf-card invf-accent-amber">
                <h2 class="invf-h2">📍 Crear sede / punto de atención</h2>
                <form method="post" data-invf-bloquear="Agregando…">
                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                    <label class="invf-label">Nombre de la sede</label>
                    <input class="invf-input" type="text" name="nombre_punto" placeholder="Ej: Sede Norte Principal" required maxlength="200">
                    <label class="invf-label">Jefe responsable</label>
                    <select class="invf-select" name="jefe_id" required>
                        <option value="">Asignar jefe…</option>
                        <?php foreach ( $jefes as $j ) : ?><option value="<?php echo (int) $j->ID; ?>"><?php echo esc_html( invfacil_nombre_usuario( $j ) ); ?></option><?php endforeach; ?>
                    </select>
                    <label class="invf-label">Código de bodega en SEVEN (BOD_CODI)</label>
                    <input class="invf-input" type="text" name="bodega_seven" placeholder="Ej: 13" maxlength="50">
                    <button type="submit" name="invfacil_crear_punto" value="1" class="invf-btn invf-btn-warn invf-btn-block">Agregar sede</button>
                </form>
            </section>

            <h3 class="invf-h3">Sedes registradas</h3>
            <div class="invf-table-wrap">
                <table class="invf-table">
                    <thead><tr><th>ID</th><th>Nombre</th><th>Jefe responsable</th><th>Bodega SEVEN (BOD_CODI)</th><th class="invf-right">Acciones</th></tr></thead>
                    <tbody>
                    <?php foreach ( $puntos as $p ) : $jefe = get_userdata( intval( $p->jefe_id ) ); ?>
                        <tr>
                            <td data-label="ID">#<?php echo (int) $p->id; ?></td>
                            <td data-label="Nombre"><strong><?php echo esc_html( $p->nombre_punto ); ?></strong></td>
                            <td data-label="Jefe"><?php echo $jefe ? esc_html( invfacil_nombre_usuario( $jefe ) ) : '<span class="invf-text-danger">No asignado</span>'; ?></td>
                            <td data-label="Bodega SEVEN">
                                <form method="post" class="invf-inline">
                                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                                    <input type="hidden" name="punto_id" value="<?php echo (int) $p->id; ?>">
                                    <input class="invf-input" style="width:90px;display:inline-block;" type="text" name="bodega_seven" value="<?php echo esc_attr( $p->bodega_seven ); ?>" placeholder="BOD_CODI" maxlength="50">
                                    <button type="submit" name="invfacil_guardar_bodega_seven" value="1" class="invf-btn invf-btn-ghost invf-btn-sm">Guardar</button>
                                </form>
                            </td>
                            <td data-label="Acciones" class="invf-right">
                                <form method="post" class="invf-inline" data-confirmar="¿Eliminar la sede definitivamente?">
                                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                                    <input type="hidden" name="del_punto" value="<?php echo (int) $p->id; ?>">
                                    <button type="submit" class="invf-btn invf-btn-danger invf-btn-sm">Eliminar</button>
                                </form>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $puntos ) ) : ?><tr><td colspan="5" class="invf-empty">No hay sedes creadas.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <div id="tab-historico" class="invf-panel">
            <h2 class="invf-h2">📂 Histórico (últimos 100)</h2>
            <div class="invf-filtros">
                <div>
                    <label class="invf-label" for="filtro-sede-hist">Sede</label>
                    <select class="invf-select" id="filtro-sede-hist" data-invf-hist>
                        <option value="">Todas las sedes</option>
                        <?php foreach ( $puntos as $p ) : ?><option value="<?php echo esc_attr( mb_strtolower( $p->nombre_punto ) ); ?>"><?php echo esc_html( $p->nombre_punto ); ?></option><?php endforeach; ?>
                    </select>
                </div>
                <div>
                    <label class="invf-label" for="filtro-fecha-hist">Fecha</label>
                    <input class="invf-input" type="date" id="filtro-fecha-hist" data-invf-hist>
                </div>
            </div>

            <div class="invf-table-wrap">
                <table class="invf-table">
                    <thead><tr><th>Fecha</th><th>Sede</th><th>Verificador</th><th>Estado</th><th>Acciones</th></tr></thead>
                    <tbody>
                    <?php foreach ( $historico as $h ) :
                        $sede   = isset( $nombres_pt[ $h->punto_id ] ) ? $nombres_pt[ $h->punto_id ] : '';
                        $v_user = get_userdata( intval( $h->verificador_id ) );
                        $cerrado = invfacil_estado_es_cerrado( $h->estado );
                        $tiene_bodega_seven = false;
                        $pendientes_seven   = 0;
                        $fallidos_seven     = 0;
                        if ( $cerrado && $modo === 'admin' ) {
                            $pto_seven = $wpdb->get_row( $wpdb->prepare( "SELECT bodega_seven FROM $t_puntos WHERE id = %d", $h->punto_id ) );
                            $tiene_bodega_seven = $pto_seven && trim( (string) $pto_seven->bodega_seven ) !== '';
                            if ( $tiene_bodega_seven ) {
                                $pendientes_seven = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t_items WHERE conteo_id = %d AND codigo != '' AND estado_seven != 'enviado'", $h->id ) );
                                $fallidos_seven   = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM $t_items WHERE conteo_id = %d AND estado_seven = 'error'", $h->id ) );
                            }
                        }
                    ?>
                        <tr class="invf-fila-hist" data-sede="<?php echo esc_attr( mb_strtolower( $sede ) ); ?>" data-fecha="<?php echo esc_attr( gmdate( 'Y-m-d', strtotime( $h->fecha_asignacion ) ) ); ?>">
                            <td data-label="Fecha" class="fecha-pc-local" data-fechaserver="<?php echo esc_attr( $h->fecha_asignacion ); ?>"><?php echo esc_html( date_i18n( 'd/m/Y H:i', strtotime( $h->fecha_asignacion ) ) ); ?></td>
                            <td data-label="Sede"><strong><?php echo esc_html( $sede !== '' ? $sede : 'Sede eliminada' ); ?></strong></td>
                            <td data-label="Verificador"><?php echo $v_user ? esc_html( $v_user->display_name ) : 'Usuario borrado'; ?></td>
                            <td data-label="Estado">
                                <?php if ( $h->estado === 'pendiente' ) : ?><span class="invf-badge invf-badge-warn">En progreso (intento <?php echo (int) $h->intento; ?>)</span>
                                <?php elseif ( $h->estado === 'finalizado' ) : ?><span class="invf-badge invf-badge-ok">Finalizado</span>
                                <?php else : ?><span class="invf-badge invf-badge-danger">Anulado</span><?php endif; ?>
                            </td>
                            <td data-label="Acciones">
                                <?php if ( $cerrado ) : ?>
                                    <div class="invf-acciones">
                                        <a class="invf-btn invf-btn-ghost invf-btn-sm" target="_blank" rel="noopener" href="<?php echo esc_url( add_query_arg( 'descargar_pdf_inventario', $h->id, home_url( '/' ) ) ); ?>">📄 PDF</a>
                                        <a class="invf-btn invf-btn-ghost invf-btn-sm" href="<?php echo esc_url( add_query_arg( 'exportar_csv_erp', $h->id, home_url( '/' ) ) ); ?>">📊 TXT ERP</a>
                                        <?php if ( $tiene_bodega_seven ) : ?>
                                            <?php if ( $pendientes_seven > 0 ) : ?>
                                                <form method="post" class="invf-inline" data-confirmar="¿Enviar este conteo directo a SEVEN?">
                                                    <?php echo invfacil_campo_nonce( 'panel' ); ?>
                                                    <input type="hidden" name="invfacil_enviar_seven" value="<?php echo (int) $h->id; ?>">
                                                    <button type="submit" class="invf-btn invf-btn-primary invf-btn-sm">🔗 Enviar a SEVEN<?php if ( $h->fecha_envio_seven ) : ?> (reintentar)<?php endif; ?></button>
                                                </form>
                                            <?php elseif ( $h->fecha_envio_seven ) : ?>
                                                <span class="invf-badge invf-badge-ok">✅ Enviado a SEVEN</span>
                                            <?php endif; ?>
                                            <?php if ( $fallidos_seven > 0 ) : ?>
                                                <a class="invf-btn invf-btn-danger invf-btn-sm" href="<?php echo esc_url( add_query_arg( 'informe_seven', $h->id, home_url( '/' ) ) ); ?>">⚠️ Informe de errores (<?php echo $fallidos_seven; ?>)</a>
                                            <?php endif; ?>
                                        <?php endif; ?>
                                    </div>
                                <?php else : ?>
                                    <div class="invf-acciones">
                                    <?php if ( $h->estado === 'pendiente' ) : ?>
                                        <form method="post" class="invf-inline" data-confirmar="¿Anular esta asignación?">
                                            <?php echo invfacil_campo_nonce( 'panel' ); ?><input type="hidden" name="anular" value="<?php echo (int) $h->id; ?>">
                                            <button type="submit" class="invf-btn invf-btn-warn invf-btn-sm">Anular</button>
                                        </form>
                                    <?php endif; ?>
                                        <form method="post" class="invf-inline" data-confirmar="¿Borrar definitivamente este registro y sus productos?">
                                            <?php echo invfacil_campo_nonce( 'panel' ); ?><input type="hidden" name="borrar" value="<?php echo (int) $h->id; ?>">
                                            <button type="submit" class="invf-btn invf-btn-danger invf-btn-sm">Borrar</button>
                                        </form>
                                    </div>
                                <?php endif; ?>
                            </td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $historico ) ) : ?><tr><td colspan="5" class="invf-empty">No hay inventarios registrados.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>

        <?php if ( $modo === 'auditor' ) : ?>
        <div id="tab-bitacora" class="invf-panel">
            <h2 class="invf-h2">🕵️ Bitácora de auditoría</h2>
            <div class="invf-table-wrap">
                <table class="invf-table">
                    <thead><tr><th>Fecha / hora</th><th>Usuario y rol</th><th>IP</th><th>Acción</th></tr></thead>
                    <tbody>
                    <?php foreach ( $logs as $l ) : ?>
                        <tr>
                            <td data-label="Fecha"><?php echo esc_html( date_i18n( 'd/m/Y H:i:s', strtotime( $l->fecha_hora ) ) ); ?></td>
                            <td data-label="Usuario"><strong><?php echo esc_html( $l->usuario ); ?></strong><br><small class="invf-muted"><?php echo esc_html( str_replace( 'invfacil_', '', $l->rol ) ); ?></small></td>
                            <td data-label="IP"><code><?php echo esc_html( $l->ip ); ?></code></td>
                            <td data-label="Acción"><?php echo esc_html( $l->accion ); ?></td>
                        </tr>
                    <?php endforeach; ?>
                    <?php if ( empty( $logs ) ) : ?><tr><td colspan="4" class="invf-empty">La bitácora está vacía.</td></tr><?php endif; ?>
                    </tbody>
                </table>
            </div>
        </div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// SHORTCODE 4: RECEPCIÓN DE PEDIDOS XML [recepcion_pedidos]
// ========================================================================
add_shortcode( 'recepcion_pedidos', 'invfacil_shortcode_recepcion_pedidos' );

/** Extrae el valor de un campo <Field Name="X"> de un fragmento XML del ERP. */
function invfacil_xml_campo( $xml, $nombre ) {
    if ( preg_match( '/<Field Name="' . preg_quote( $nombre, '/' ) . '"[^>]*>.*?<Value>([^<]*)<\/Value>/s', $xml, $m ) ) {
        return trim( html_entity_decode( $m[1], ENT_QUOTES | ENT_XML1, 'UTF-8' ) );
    }
    return '';
}

/** Cantidad ya recibida de un producto de un pedido. */
function invfacil_cantidad_recibida( $nume_erp, $codigo ) {
    global $wpdb;
    $t_rec    = $wpdb->prefix . 'invfacil_recepciones';
    $t_rec_it = $wpdb->prefix . 'invfacil_recepcion_items';
    return floatval( $wpdb->get_var( $wpdb->prepare(
        "SELECT SUM(it.cant_entregada) FROM $t_rec_it it INNER JOIN $t_rec r ON it.recepcion_id = r.id WHERE r.nume_erp = %s AND it.codigo = %s", $nume_erp, $codigo
    ) ) );
}

function invfacil_shortcode_recepcion_pedidos() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }

    global $wpdb;
    $usuario    = wp_get_current_user();
    $t_xml_ped  = $wpdb->prefix . 'invfacil_xml_pedidos';
    $t_xml_it   = $wpdb->prefix . 'invfacil_xml_items';
    $t_rec      = $wpdb->prefix . 'invfacil_recepciones';
    $t_rec_it   = $wpdb->prefix . 'invfacil_recepcion_items';
    $mensaje    = '';
    $expirado   = invfacil_aviso( 'La sesión del formulario expiró. Recargue la página e intente de nuevo.', 'warn' );

    // ACCIÓN 1: cargar el XML a la base de datos
    if ( isset( $_POST['cargar_xml_bd'] ) ) {
        $archivo = invfacil_validar_subida( 'xml_pedido', array( 'xml' ), 5 );
        if ( ! invfacil_nonce_valido( 'recepcion' ) ) { $mensaje = $expirado; }
        elseif ( is_wp_error( $archivo ) ) { $mensaje = invfacil_aviso( esc_html( $archivo->get_error_message() ), 'error' ); }
        else {
            $contenido = file_get_contents( $archivo );
            $nume_erp  = absint( invfacil_xml_campo( $contenido, 'SOLNUSO1' ) );

            if ( $nume_erp <= 0 ) {
                $mensaje = invfacil_aviso( '⚠️ Archivo inválido: no se detectó un número ERP válido.', 'warn' );
            } elseif ( $wpdb->get_var( $wpdb->prepare( "SELECT nume_erp FROM $t_xml_ped WHERE nume_erp = %s", $nume_erp ) ) ) {
                $mensaje = invfacil_aviso( "⚠️ El documento #$nume_erp ya había sido cargado. Búsquelo en la sección de recepción.", 'warn' );
            } else {
                $wpdb->query( 'START TRANSACTION' );
                $ori = invfacil_xml_campo( $contenido, 'BODNOMB1' );
                $des = invfacil_xml_campo( $contenido, 'BODNOMB2' );
                $wpdb->insert( $t_xml_ped, array(
                    'nume_erp' => $nume_erp, 'bodega_origen' => sanitize_text_field( $ori !== '' ? $ori : 'Desconocida' ),
                    'bodega_destino' => sanitize_text_field( $des !== '' ? $des : 'Desconocida' ), 'fecha_carga' => current_time( 'mysql' ),
                ) );
                preg_match_all( '/<Details Level="2">(.*?)<\/Details>/s', $contenido, $detalles );
                $n = 0;
                foreach ( $detalles[1] as $detalle ) {
                    $cod = sanitize_text_field( invfacil_xml_campo( $detalle, 'PROCODI1' ) );
                    if ( $cod === '' ) { continue; }
                    $wpdb->insert( $t_xml_it, array(
                        'nume_erp' => $nume_erp, 'codigo' => $cod,
                        'nombre' => sanitize_text_field( invfacil_xml_campo( $detalle, 'PRONOMB1' ) ),
                        'unidad' => sanitize_text_field( invfacil_xml_campo( $detalle, 'UNIINIC1' ) ),
                        'cant_solicitada' => invfacil_parse_cantidad( invfacil_xml_campo( $detalle, 'DSOCASO1' ) ),
                    ) );
                    $n++;
                }
                if ( $n === 0 ) {
                    $wpdb->query( 'ROLLBACK' );
                    $mensaje = invfacil_aviso( '⚠️ El XML no contiene productos.', 'warn' );
                } else {
                    $wpdb->query( 'COMMIT' );
                    invfacil_registrar_bitacora( "Cargó el XML del pedido ERP #$nume_erp ($n productos)" );
                    $mensaje = invfacil_aviso( "✅ Documento #$nume_erp cargado ($n productos). Ya puede buscarlo." );
                }
            }
        }
    }

    // ACCIÓN 2: guardar la recepción final con firmas
    if ( isset( $_POST['guardar_recepcion_final'] ) ) {
        $nume_erp      = sanitize_text_field( invfacil_post( 'nume_erp' ) );
        $entregador_id = absint( invfacil_post( 'entregador_id', 0 ) );
        $nombre_recibe = sanitize_text_field( invfacil_post( 'nombre_recibe' ) );
        $firma_e       = invfacil_validar_firma( invfacil_post( 'firma_entrega_b64' ) );
        $firma_v       = invfacil_validar_firma( invfacil_post( 'firma_verifica_b64' ) );
        $pedido        = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_xml_ped WHERE nume_erp = %s", $nume_erp ) );

        // Cantidades: se toman de la base de datos, nunca de campos ocultos del formulario.
        $lineas = array();
        if ( $pedido && isset( $_POST['items'] ) && is_array( $_POST['items'] ) ) {
            foreach ( wp_unslash( $_POST['items'] ) as $item ) {
                if ( ! is_array( $item ) || empty( $item['codigo'] ) ) { continue; }
                $codigo = sanitize_text_field( $item['codigo'] );
                $px     = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_xml_it WHERE nume_erp = %s AND codigo = %s LIMIT 1", $nume_erp, $codigo ) );
                if ( ! $px ) { continue; }
                $pendiente = floatval( $px->cant_solicitada ) - invfacil_cantidad_recibida( $nume_erp, $codigo );
                $entregada = min( invfacil_parse_cantidad( isset( $item['entregada'] ) ? $item['entregada'] : 0 ), max( 0, $pendiente ) );
                if ( $entregada > 0 ) { $lineas[] = array( 'px' => $px, 'cantidad' => $entregada ); }
            }
        }

        $error = '';
        if ( ! invfacil_nonce_valido( 'recepcion' ) )          { $error = 'La sesión del formulario expiró. Recargue la página.'; }
        elseif ( ! $pedido )                                   { $error = 'El pedido no existe en el sistema.'; }
        elseif ( ! get_userdata( $entregador_id ) )            { $error = 'Seleccione el funcionario que realiza la entrega.'; }
        elseif ( $nombre_recibe === '' )                       { $error = 'El nombre de quien recibe es obligatorio.'; }
        elseif ( empty( $lineas ) )                            { $error = 'Ingrese al menos una cantidad recibida mayor que cero.'; }
        elseif ( ! $firma_e || ! $firma_v )                    { $error = 'Ambas firmas son obligatorias.'; }

        if ( $error !== '' ) {
            $mensaje = invfacil_aviso( '⚠️ ' . esc_html( $error ), 'warn' );
        } else {
            $wpdb->query( 'START TRANSACTION' );
            $ok = $wpdb->insert( $t_rec, array(
                'nume_erp' => $nume_erp, 'bodega_origen' => $pedido->bodega_origen, 'bodega_destino' => $pedido->bodega_destino,
                'fecha_recepcion' => current_time( 'mysql' ), 'receptor_id' => $usuario->ID, 'entregador_id' => $entregador_id,
                'nombre_recibe' => $nombre_recibe, 'firma_entrega' => $firma_e, 'firma_verifica' => $firma_v, 'estado_erp' => 'pendiente_erp',
            ) );
            $recepcion_id = (int) $wpdb->insert_id;
            foreach ( $lineas as $l ) {
                $ok = $ok && false !== $wpdb->insert( $t_rec_it, array(
                    'recepcion_id' => $recepcion_id, 'codigo' => $l['px']->codigo, 'nombre' => $l['px']->nombre,
                    'unidad' => $l['px']->unidad, 'cant_entregada' => $l['cantidad'],
                ) );
            }
            if ( $ok && $recepcion_id ) {
                $wpdb->query( 'COMMIT' );
                invfacil_registrar_bitacora( "Registró la recepción del pedido ERP #$nume_erp (acta #$recepcion_id)" );
                $url_pdf = add_query_arg( 'descargar_pdf_recepcion', $recepcion_id, home_url( '/' ) );
                return '<div class="invf"><div class="invf-exito"><div class="invf-vacio-ico">✅</div><h2 class="invf-h2">Recepción guardada con doble firma</h2>'
                    . '<a class="invf-btn invf-btn-primary invf-btn-block invf-btn-lg" target="_blank" rel="noopener" href="' . esc_url( $url_pdf ) . '">📄 Descargar acta en PDF</a>'
                    . '<a class="invf-btn invf-btn-ghost invf-btn-block" href="' . esc_url( remove_query_arg( array_keys( $_GET ) ) ) . '">Volver</a></div>' . invfacil_script_limpiar_historial() . '</div>';
            }
            $wpdb->query( 'ROLLBACK' );
            $mensaje = invfacil_aviso( 'No se pudo guardar la recepción. Intente de nuevo.', 'error' );
        }
    }

    $mostrar_pedido = ( isset( $_POST['buscar_pedido'] ) || isset( $_POST['guardar_recepcion_final'] ) ) && ! isset( $_POST['cargar_xml_bd'] );
    $nume_buscado   = '';
    $pedido_bd      = null;
    if ( $mostrar_pedido ) {
        $nume_buscado = sanitize_text_field( invfacil_post( isset( $_POST['buscar_pedido'] ) ? 'nume_busqueda' : 'nume_erp' ) );
        if ( isset( $_POST['buscar_pedido'] ) && ! invfacil_nonce_valido( 'recepcion' ) ) { $mensaje .= $expirado; $mostrar_pedido = false; }
        else { $pedido_bd = $wpdb->get_row( $wpdb->prepare( "SELECT * FROM $t_xml_ped WHERE nume_erp = %s", $nume_buscado ) ); }
    }

    $usuarios = get_users( array( 'fields' => array( 'ID', 'display_name' ), 'orderby' => 'display_name' ) );

    ob_start();
    ?>
    <div class="invf">
        <h2 class="invf-h2">📦 Recepciones ERP</h2>
        <?php echo $mensaje; ?>

        <?php if ( ! $mostrar_pedido ) : ?>
            <section class="invf-card invf-accent-green">
                <h3 class="invf-h3">📁 1. Cargar documento XML</h3>
                <p class="invf-muted">Cargue el XML para que el pedido quede disponible.</p>
                <form method="post" enctype="multipart/form-data" data-invf-bloquear="Subiendo…">
                    <?php echo invfacil_campo_nonce( 'recepcion' ); ?>
                    <input class="invf-input invf-file" type="file" name="xml_pedido" accept=".xml" required>
                    <button type="submit" name="cargar_xml_bd" value="1" class="invf-btn invf-btn-success invf-btn-block">Subir y guardar</button>
                </form>
            </section>

            <section class="invf-card invf-accent-blue">
                <h3 class="invf-h3">🔍 2. Buscar y recibir</h3>
                <p class="invf-muted">Ingrese el número de la solicitud para reportar una entrega total o parcial.</p>
                <form method="post">
                    <?php echo invfacil_campo_nonce( 'recepcion' ); ?>
                    <input class="invf-input invf-input-lg" type="text" inputmode="numeric" name="nume_busqueda" placeholder="Ej: 2647" required>
                    <button type="submit" name="buscar_pedido" value="1" class="invf-btn invf-btn-primary invf-btn-block">Buscar pedido</button>
                </form>
            </section>

        <?php elseif ( ! $pedido_bd ) : ?>
            <div class="inv-msj-warn">⚠️ No se encontró el pedido #<?php echo esc_html( $nume_buscado ); ?>. Verifique que el XML se haya cargado antes.</div>
            <a href="<?php echo esc_url( remove_query_arg( array_keys( $_GET ) ) ); ?>" class="invf-btn invf-btn-ghost invf-btn-block">Volver</a>

        <?php else :
            $productos_xml = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM $t_xml_it WHERE nume_erp = %s", $nume_buscado ) ); ?>
            <form method="post" id="formRecepcion" data-invf-firmas data-invf-bloquear="Guardando recepción…">
                <?php echo invfacil_campo_nonce( 'recepcion' ); ?>
                <input type="hidden" name="nume_erp" value="<?php echo esc_attr( $nume_buscado ); ?>">
                <input type="hidden" name="firma_entrega_b64" value="">
                <input type="hidden" name="firma_verifica_b64" value="">

                <section class="invf-card invf-accent-blue">
                    <h3 class="invf-h3">Pedido ERP #<?php echo esc_html( $nume_buscado ); ?></h3>
                    <p class="invf-muted"><strong>De:</strong> <?php echo esc_html( $pedido_bd->bodega_origen ); ?><br><strong>Para:</strong> <?php echo esc_html( $pedido_bd->bodega_destino ); ?></p>
                    <label class="invf-label" for="entregador_id">Funcionario que realiza la entrega</label>
                    <select class="invf-select" id="entregador_id" name="entregador_id" required>
                        <option value="">Seleccionar funcionario…</option>
                        <?php foreach ( $usuarios as $u ) : ?><option value="<?php echo (int) $u->ID; ?>"><?php echo esc_html( $u->display_name ); ?></option><?php endforeach; ?>
                    </select>
                </section>

                <?php
                $hay_pendientes = false; $idx = 0;
                foreach ( $productos_xml as $px ) :
                    $pendiente = floatval( $px->cant_solicitada ) - invfacil_cantidad_recibida( $nume_buscado, $px->codigo );
                    if ( $pendiente <= 0 ) { continue; }
                    $hay_pendientes = true; ?>
                    <article class="invf-producto">
                        <h3 class="invf-producto-titulo"><?php echo esc_html( $px->nombre ); ?></h3>
                        <span class="invf-producto-codigo"><?php echo esc_html( $px->codigo ); ?> · <?php echo esc_html( $px->unidad ); ?></span>
                        <input type="hidden" name="items[<?php echo $idx; ?>][codigo]" value="<?php echo esc_attr( $px->codigo ); ?>">
                        <div class="invf-row">
                            <div class="invf-col"><label class="invf-label">Pendiente</label><div class="invf-valor-pend"><?php echo esc_html( $pendiente + 0 ); ?></div></div>
                            <div class="invf-col invf-col-2"><label class="invf-label">Cantidad real recibida</label>
                                <input class="invf-input invf-input-cant" type="number" inputmode="decimal" step="0.01" min="0" max="<?php echo esc_attr( $pendiente ); ?>" name="items[<?php echo $idx; ?>][entregada]" value="<?php echo esc_attr( $pendiente ); ?>" required></div>
                        </div>
                    </article>
                <?php $idx++; endforeach; ?>

                <?php if ( ! $hay_pendientes ) : ?>
                    <div class="inv-msj-ok">✅ El total de este pedido ya fue recibido en actas anteriores. No hay saldos pendientes.</div>
                    <a href="<?php echo esc_url( remove_query_arg( array_keys( $_GET ) ) ); ?>" class="invf-btn invf-btn-ghost invf-btn-block">Volver al buscador</a>
                <?php else : ?>
                    <section class="invf-card">
                        <h3 class="invf-h3">Firmas</h3>
                        <div class="invf-firma">
                            <h4 class="invf-h4">✍️ Quien entrega</h4>
                            <canvas class="invf-pad" data-invf-pad="firma_entrega_b64" aria-label="Firma de quien entrega"></canvas>
                            <button type="button" class="invf-btn invf-btn-ghost invf-btn-sm" data-invf-limpiar>🧹 Limpiar firma</button>
                        </div>
                        <div class="invf-firma">
                            <h4 class="invf-h4">✍️ Quien recibe</h4>
                            <input class="invf-input" type="text" name="nombre_recibe" required maxlength="120" placeholder="Nombre completo">
                            <canvas class="invf-pad" data-invf-pad="firma_verifica_b64" aria-label="Firma de quien recibe"></canvas>
                            <button type="button" class="invf-btn invf-btn-ghost invf-btn-sm" data-invf-limpiar>🧹 Limpiar firma</button>
                        </div>
                    </section>
                    <div class="invf-barra-envio">
                        <button type="submit" name="guardar_recepcion_final" value="1" class="invf-btn invf-btn-success invf-btn-block invf-btn-lg">✅ Validar doble firma y guardar</button>
                    </div>
                <?php endif; ?>
            </form>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

// ========================================================================
// HISTÓRICOS PERSONALES [mis_traslados] y [mis_recepciones]
// ========================================================================
add_shortcode( 'mis_traslados', 'invfacil_shortcode_mis_traslados' );

function invfacil_shortcode_mis_traslados() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }
    global $wpdb;
    $hist = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_traslados WHERE elaborador_id = %d ORDER BY fecha_traslado DESC LIMIT 200", get_current_user_id() ) );

    ob_start();
    ?>
    <div class="invf">
        <h2 class="invf-h2">Mis traslados</h2>
        <?php if ( $hist ) : foreach ( $hist as $h ) : ?>
            <article class="invf-tarjeta">
                <div class="invf-tarjeta-info">
                    <h3>#TR-<?php echo (int) $h->id; ?></h3>
                    <p><strong>De:</strong> <?php echo esc_html( $h->bodega_origen_nombre ); ?><br><strong>Para:</strong> <?php echo esc_html( $h->bodega_destino_nombre ); ?></p>
                    <p class="invf-muted"><?php echo esc_html( date_i18n( 'd/m/Y', strtotime( $h->fecha_traslado ) ) ); ?></p>
                </div>
                <a href="<?php echo esc_url( add_query_arg( 'descargar_pdf_traslado', $h->id, home_url( '/' ) ) ); ?>" class="invf-btn invf-btn-primary" target="_blank" rel="noopener">📄 PDF</a>
            </article>
        <?php endforeach; else : ?>
            <div class="invf-vacio">No ha creado traslados todavía.</div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}

add_shortcode( 'mis_recepciones', 'invfacil_shortcode_mis_recepciones' );

function invfacil_shortcode_mis_recepciones() {
    if ( ! is_user_logged_in() ) { return invfacil_pantalla_login(); }
    global $wpdb;
    $uid  = get_current_user_id();
    $hist = $wpdb->get_results( $wpdb->prepare( "SELECT * FROM {$wpdb->prefix}invfacil_recepciones WHERE receptor_id = %d OR entregador_id = %d ORDER BY fecha_recepcion DESC LIMIT 200", $uid, $uid ) );

    ob_start();
    ?>
    <div class="invf">
        <h2 class="invf-h2">Mis recepciones</h2>
        <?php if ( $hist ) : foreach ( $hist as $h ) : ?>
            <article class="invf-tarjeta">
                <div class="invf-tarjeta-info">
                    <h3>Pedido ERP <?php echo esc_html( $h->nume_erp ); ?></h3>
                    <p><strong>De:</strong> <?php echo esc_html( $h->bodega_origen ); ?><br><strong>Para:</strong> <?php echo esc_html( $h->bodega_destino ); ?></p>
                    <p class="invf-muted"><?php echo esc_html( date_i18n( 'd/m/Y', strtotime( $h->fecha_recepcion ) ) ); ?></p>
                </div>
                <a href="<?php echo esc_url( add_query_arg( 'descargar_pdf_recepcion', $h->id, home_url( '/' ) ) ); ?>" class="invf-btn invf-btn-primary" target="_blank" rel="noopener">📄 PDF</a>
            </article>
        <?php endforeach; else : ?>
            <div class="invf-vacio">No ha firmado recepciones todavía.</div>
        <?php endif; ?>
    </div>
    <?php
    return ob_get_clean();
}
