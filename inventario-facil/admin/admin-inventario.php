<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

function invfacil_pantalla_admin() {
    invfacil_exigir_gestion_admin();

    global $wpdb;
    $tabla_conteos  = $wpdb->prefix . 'invfacil_conteos';
    $tabla_items    = $wpdb->prefix . 'invfacil_conteo_items';
    $tabla_puntos   = $wpdb->prefix . 'invfacil_puntos';
    $tabla_prod_erp = $wpdb->prefix . 'invfacil_productos_erp';
    $mensaje  = '';
    $expirado = '<div class="notice notice-warning"><p>La sesión del formulario expiró. Recargue la página e intente de nuevo.</p></div>';
    $es_post  = ( 'POST' === $_SERVER['REQUEST_METHOD'] );

    // A. Carga de base maestra
    if ( $es_post && isset($_POST['cargar_maestra']) ) {
        $archivo = invfacil_validar_subida( 'csv_maestra', array('csv','txt'), 20 );
        if ( ! invfacil_nonce_valido('admin_inv') ) { $mensaje .= $expirado; }
        elseif ( is_wp_error($archivo) ) { $mensaje .= '<div class="notice notice-error"><p>' . esc_html($archivo->get_error_message()) . '</p></div>'; }
        else {
            $filas = invfacil_leer_csv_productos( $archivo );
            $wpdb->query('START TRANSACTION');
            if ( isset($_POST['reemplazar_maestra']) ) { $wpdb->query("DELETE FROM $tabla_prod_erp"); }
            foreach ( $filas as $f ) {
                $wpdb->query( $wpdb->prepare("REPLACE INTO $tabla_prod_erp (codigo, nombre) VALUES (%s, %s)", $f['codigo'], $f['nombre']) );
            }
            $wpdb->query('COMMIT');
            $mensaje .= '<div class="notice notice-success is-dismissible"><p><strong>Base Maestra Actualizada:</strong> ' . count($filas) . ' productos.</p></div>';
            invfacil_registrar_bitacora('Actualizó la Base Maestra de Productos (' . count($filas) . ' ítems)');
        }
    }

    // B. Asignar inventario
    if ( $es_post && isset($_POST['invfacil_asignar']) ) {
        $punto_id       = absint($_POST['punto_id']);
        $verificador_id = absint($_POST['verificador_id']);
        $jefe_id        = absint($_POST['jefe_id']);
        $archivo        = invfacil_validar_subida( 'csv_productos', array('csv','txt'), 20 );
        $nombre_punto   = $wpdb->get_var( $wpdb->prepare("SELECT nombre_punto FROM $tabla_puntos WHERE id = %d", $punto_id) );

        if ( ! invfacil_nonce_valido('admin_inv') ) { $mensaje .= $expirado; }
        elseif ( ! $nombre_punto || ! invfacil_tiene_rol('invfacil_verificador', get_userdata($verificador_id)) || ! invfacil_tiene_rol('invfacil_jefe', get_userdata($jefe_id)) ) {
            $mensaje .= '<div class="notice notice-warning"><p>Seleccione una sede, un verificador y un jefe de punto válidos.</p></div>';
        } elseif ( is_wp_error($archivo) ) {
            $mensaje .= '<div class="notice notice-error"><p>' . esc_html($archivo->get_error_message()) . '</p></div>';
        } else {
            $filas = invfacil_leer_csv_productos( $archivo );
            if ( empty($filas) ) {
                $mensaje .= '<div class="notice notice-warning"><p>El archivo no contiene productos válidos.</p></div>';
            } else {
                $error_bd = '';
                $conteo_id = invfacil_crear_asignacion( $punto_id, $verificador_id, $jefe_id, $filas, $error_bd );
                if ( $conteo_id ) {
                    $mensaje .= '<div class="notice notice-success is-dismissible"><p>Asignación creada y enviada al Verificador (' . count($filas) . ' productos).</p></div>';
                    $v_user = get_userdata($verificador_id);
                    invfacil_registrar_bitacora("Asignó inventario al verificador '" . ($v_user ? $v_user->display_name : '') . "' para la sede '$nombre_punto'");
                } else {
                    $mensaje .= '<div class="notice notice-error"><p>No se pudo crear la asignación.' . ( $error_bd !== '' ? ' (' . esc_html( $error_bd ) . ')' : '' ) . '</p></div>';
                }
            }
        }
    }

    // B2. Traer existencias directo de SEVEN y asignar (sin archivo)
    if ( $es_post && isset($_POST['invfacil_asignar_seven']) ) {
        $punto_id       = absint($_POST['punto_id']);
        $verificador_id = absint($_POST['verificador_id']);
        $jefe_id        = absint($_POST['jefe_id']);
        $punto          = $wpdb->get_row( $wpdb->prepare("SELECT * FROM $tabla_puntos WHERE id = %d", $punto_id) );

        if ( ! invfacil_nonce_valido('admin_inv') ) { $mensaje .= $expirado; }
        elseif ( ! $punto || ! invfacil_tiene_rol('invfacil_verificador', get_userdata($verificador_id)) || ! invfacil_tiene_rol('invfacil_jefe', get_userdata($jefe_id)) ) {
            $mensaje .= '<div class="notice notice-warning"><p>Seleccione una sede, un verificador y un jefe de punto válidos.</p></div>';
        } elseif ( trim( (string) $punto->bodega_seven ) === '' ) {
            $mensaje .= '<div class="notice notice-warning"><p>Esta sede no tiene configurado un código de bodega de SEVEN. Agréguelo en Puntos de Atención.</p></div>';
        } else {
            $filas = invfacil_seven_consultar_existencias( $punto->bodega_seven );
            if ( is_wp_error( $filas ) ) {
                $mensaje .= '<div class="notice notice-error"><p>' . esc_html( $filas->get_error_message() ) . '</p></div>';
            } elseif ( empty( $filas ) ) {
                $mensaje .= '<div class="notice notice-warning"><p>SEVEN no devolvió productos para esa bodega.</p></div>';
            } else {
                // Guarda/actualiza la base maestra con el código interno y la unidad de SEVEN de cada producto.
                foreach ( $filas as $f ) {
                    $wpdb->query( $wpdb->prepare(
                        "REPLACE INTO $tabla_prod_erp (codigo, nombre, codigo_interno, uni_codi_seven) VALUES (%s, %s, %s, %s)",
                        $f['codigo'], $f['nombre'], $f['codigo_interno'], $f['uni_codi_seven']
                    ) );
                }
                $error_bd = '';
                $conteo_id = invfacil_crear_asignacion( $punto_id, $verificador_id, $jefe_id, $filas, $error_bd );
                if ( $conteo_id ) {
                    $mensaje .= '<div class="notice notice-success is-dismissible"><p>Existencias traídas de SEVEN y asignación creada (' . count($filas) . ' productos).</p></div>';
                    $v_user = get_userdata($verificador_id);
                    invfacil_registrar_bitacora("Trajo existencias de SEVEN (bodega {$punto->bodega_seven}) y asignó inventario al verificador '" . ($v_user ? $v_user->display_name : '') . "' para la sede '{$punto->nombre_punto}'");
                } else {
                    $mensaje .= '<div class="notice notice-error"><p>No se pudo crear la asignación.' . ( $error_bd !== '' ? ' (' . esc_html( $error_bd ) . ')' : '' ) . '</p></div>';
                }
            }
        }
    }

    // C. Actualización, borrado y anulación
    if ( $es_post && isset($_POST['invfacil_actualizar']) ) {
        if ( ! invfacil_nonce_valido('admin_inv') ) { $mensaje .= $expirado; }
        else {
            $conteo_id_edit = absint($_POST['conteo_id']);
            $wpdb->query( $wpdb->prepare(
                "UPDATE $tabla_conteos SET verificador_id = %d, jefe_id = %d WHERE id = %d AND estado = 'pendiente'",
                absint($_POST['verificador_id']), absint($_POST['jefe_id']), $conteo_id_edit
            ) );
            invfacil_registrar_bitacora("Modificó la asignación de inventario #$conteo_id_edit");
            $mensaje .= '<div class="notice notice-success is-dismissible"><p>Asignación actualizada.</p></div>';
        }
    }

    if ( isset($_GET['borrar']) ) {
        if ( ! invfacil_nonce_valido('admin_conteo') ) { $mensaje .= $expirado; }
        else {
            $borrar_id = absint($_GET['borrar']);
            $estado = $wpdb->get_var( $wpdb->prepare("SELECT estado FROM $tabla_conteos WHERE id = %d", $borrar_id) );
            if ( ! $estado || invfacil_estado_es_cerrado($estado) ) {
                $mensaje .= '<div class="notice notice-warning"><p>Los inventarios terminados no se pueden borrar.</p></div>';
            } else {
                $wpdb->delete($tabla_items, array('conteo_id' => $borrar_id));
                $wpdb->delete($tabla_conteos, array('id' => $borrar_id));
                invfacil_registrar_bitacora("Borró el registro de inventario #$borrar_id");
                $mensaje .= '<div class="notice notice-success is-dismissible"><p>Registro borrado.</p></div>';
            }
        }
    }

    if ( isset($_GET['anular']) ) {
        if ( ! invfacil_nonce_valido('admin_conteo') ) { $mensaje .= $expirado; }
        else {
            $anular_id = absint($_GET['anular']);
            $wpdb->query( $wpdb->prepare("UPDATE $tabla_conteos SET estado = 'anulado' WHERE id = %d AND estado = 'pendiente'", $anular_id) );
            invfacil_registrar_bitacora("Anuló la asignación de inventario #$anular_id");
            $mensaje .= '<div class="notice notice-success is-dismissible"><p>Asignación anulada.</p></div>';
        }
    }

    // Consultas para la vista
    $puntos        = $wpdb->get_results("SELECT * FROM $tabla_puntos ORDER BY nombre_punto ASC");
    $verificadores = get_users( array('role' => 'invfacil_verificador') );
    $jefes         = get_users( array('role' => 'invfacil_jefe') );
    $conteos       = $wpdb->get_results("SELECT * FROM $tabla_conteos WHERE estado NOT IN (" . invfacil_sql_estados_cerrados() . ") ORDER BY fecha_asignacion DESC LIMIT 300");
    $total_maestra = $wpdb->get_var("SELECT COUNT(*) FROM $tabla_prod_erp");
    $nonce_campo   = invfacil_campo_nonce('admin_inv');

    ?>
    <style>
        .inv-wrap { max-width: 1000px; margin-top: 20px; font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; }
        .inv-card { background: #fff; border: 1px solid #ccd0d4; border-radius: 8px; padding: 25px; box-shadow: 0 2px 4px rgba(0,0,0,0.04); margin-bottom: 30px; }
        .inv-card h2 { margin-top: 0; font-size: 20px; border-bottom: 2px solid #f0f0f1; padding-bottom: 15px; margin-bottom: 20px; }
        .inv-row { display: flex; gap: 20px; margin-bottom: 15px; flex-wrap: wrap;}
        .inv-col { flex: 1; min-width: 200px; }
        .inv-label { display: block; font-weight: 600; margin-bottom: 5px; color: #2c3338; }
        .inv-select, .inv-input { width: 100%; padding: 8px; border-radius: 4px; border: 1px solid #8c8f94; }
        .inv-table th { background: #f6f7f7; padding: 12px; text-align: left; border-bottom: 1px solid #ccd0d4; }
        .inv-table td { padding: 12px; border-bottom: 1px solid #f0f0f1; vertical-align: middle; }
        .badge-pendiente { background: #fdf2cd; color: #856404; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 12px;}
        .badge-anulado { background: #f8d7da; color: #721c24; padding: 4px 8px; border-radius: 4px; font-weight: bold; font-size: 12px;}
    </style>

    <div class="wrap inv-wrap">
        <h1 style="font-size: 28px; margin-bottom: 20px;">Control de Inventarios</h1>
        <?php echo wp_kses_post($mensaje); ?>

        <div class="inv-card" style="border-left: 5px solid #007cba;">
            <h2>📚 Base Maestra Consolidada</h2>
            <form method="post" enctype="multipart/form-data" class="inv-row" style="align-items: center;">
                <?php echo $nonce_campo; ?>
                <div class="inv-col"><input type="file" name="csv_maestra" accept=".csv,.txt" required class="inv-input"></div>
                <div class="inv-col" style="flex: 0.8;"><label><input type="checkbox" name="reemplazar_maestra" value="1"> Reemplazar lista</label></div>
                <div class="inv-col" style="flex: 0.5;"><button type="submit" name="cargar_maestra" class="button button-primary">Cargar</button></div>
            </form>
            <p style="margin-top:10px; font-size:13px; color:#666;">Total productos: <strong><?php echo $total_maestra; ?></strong></p>
        </div>

        <?php if ( isset($_GET['editar']) ) : 
            $edit_id = absint($_GET['editar']);
            $conteo_a_editar = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tabla_conteos WHERE id = %d", $edit_id));
            if($conteo_a_editar):
        ?>
            <div class="inv-card" style="border-top: 4px solid #d63638;">
                <h2>✏️ Modificar Asignación #<?php echo (int) $edit_id; ?></h2>
                <form method="post" action="?page=invfacil-admin">
                    <?php echo $nonce_campo; ?>
                    <input type="hidden" name="conteo_id" value="<?php echo (int) $edit_id; ?>">
                    <div class="inv-row">
                        <div class="inv-col">
                            <label class="inv-label">Verificador</label>
                            <select name="verificador_id" class="inv-select" required>
                                <?php foreach ( $verificadores as $v ) { echo '<option value="' . (int) $v->ID . '"' . ( isset($conteo_a_editar) ? selected($conteo_a_editar->verificador_id, $v->ID, false) : '' ) . '>' . esc_html(invfacil_nombre_usuario($v)) . '</option>'; } ?>
                            </select>
                        </div>
                        <div class="inv-col">
                            <label class="inv-label">Jefe de Punto</label>
                            <select name="jefe_id" class="inv-select" required>
                                <?php foreach ( $jefes as $j ) { echo '<option value="' . (int) $j->ID . '"' . ( isset($conteo_a_editar) ? selected($conteo_a_editar->jefe_id, $j->ID, false) : '' ) . '>' . esc_html(invfacil_nombre_usuario($j)) . '</option>'; } ?>
                            </select>
                        </div>
                    </div>
                    <div style="margin-top: 20px;">
                        <button type="submit" name="invfacil_actualizar" class="button button-primary">Actualizar</button>
                        <a href="?page=invfacil-admin" class="button">Cancelar</a>
                    </div>
                </form>
            </div>
        <?php endif; else: ?>
            
            <div class="inv-card">
                <h2>📋 Nueva Asignación de Inventario</h2>
                <form method="post" enctype="multipart/form-data">
                    <?php echo $nonce_campo; ?>
                    <div class="inv-row">
                        <div class="inv-col">
                            <label class="inv-label">Punto de Atención</label>
                            <select name="punto_id" class="inv-select" required>
                                <option value="">-- Seleccionar --</option>
                                <?php foreach ( $puntos as $p ) echo '<option value="' . (int) $p->id . '">' . esc_html($p->nombre_punto) . '</option>'; ?>
                            </select>
                        </div>
                        <div class="inv-col">
                            <label class="inv-label">Archivo CSV <span style="font-weight:400;color:#666;">(o use el botón "Traer de SEVEN" sin archivo)</span></label>
                            <input type="file" name="csv_productos" accept=".csv,.txt" class="inv-input">
                        </div>
                    </div>
                    <div class="inv-row">
                        <div class="inv-col">
                            <label class="inv-label">Verificador</label>
                            <select name="verificador_id" class="inv-select" required>
                                <option value="">-- Seleccionar --</option>
                                <?php foreach ( $verificadores as $v ) { echo '<option value="' . (int) $v->ID . '"' . ( isset($conteo_a_editar) ? selected($conteo_a_editar->verificador_id, $v->ID, false) : '' ) . '>' . esc_html(invfacil_nombre_usuario($v)) . '</option>'; } ?>
                            </select>
                        </div>
                        <div class="inv-col">
                            <label class="inv-label">Jefe de Punto</label>
                            <select name="jefe_id" class="inv-select" required>
                                <option value="">-- Seleccionar --</option>
                                <?php foreach ( $jefes as $j ) { echo '<option value="' . (int) $j->ID . '"' . ( isset($conteo_a_editar) ? selected($conteo_a_editar->jefe_id, $j->ID, false) : '' ) . '>' . esc_html(invfacil_nombre_usuario($j)) . '</option>'; } ?>
                            </select>
                        </div>
                    </div>
                    <button type="submit" name="invfacil_asignar" class="button button-primary" style="margin-top:15px;">Crear asignación con el archivo CSV</button>
                    <button type="submit" name="invfacil_asignar_seven" formnovalidate class="button button-secondary" style="margin-top:15px;">🔗 Traer existencias de SEVEN y crear asignación</button>
                    <p style="margin-top:10px; font-size:13px; color:#666;">"Traer de SEVEN" solo funciona si la sede tiene configurado su código de bodega (en Puntos de Atención) y si ya se configuró la conexión a SEVEN en Ajustes.</p>
                </form>
            </div>
        <?php endif; ?>

        <div class="inv-card">
            <h2>📊 Inventarios en Proceso</h2>
            <table class="inv-table" style="width:100%; border-collapse: collapse;">
                <thead>
                    <tr><th>Fecha</th><th>Punto</th><th>Verificador</th><th>Estado</th><th>Acciones</th></tr>
                </thead>
                <tbody>
                    <?php if($conteos): foreach($conteos as $c): 
                                                $pto = $wpdb->get_row($wpdb->prepare("SELECT nombre_punto FROM $tabla_puntos WHERE id = %d", $c->punto_id));
                        $v_user = get_userdata(intval($c->verificador_id));
                    ?>
                    <tr>
                        <td><?php echo date('d/m/Y', strtotime($c->fecha_asignacion)); ?></td>
                        <td><strong><?php echo $pto ? esc_html($pto->nombre_punto) : 'N/A'; ?></strong></td>
                        <td><?php echo $v_user ? esc_html($v_user->display_name) : 'N/A'; ?></td>
                        <td><?php if ($c->estado === 'anulado') : ?><span class="badge-anulado">Anulado</span><?php else : ?><span class="badge-pendiente">Intento <?php echo (int) $c->intento; ?></span><?php endif; ?></td>
                        <td>
                            <?php if ($c->estado === 'pendiente') : ?><a href="?page=invfacil-admin&editar=<?php echo (int) $c->id; ?>" class="button button-small">Editar</a><?php endif; ?>
                            <a href="<?php echo invfacil_url_accion('admin_conteo', array('page' => 'invfacil-admin', 'borrar' => $c->id), admin_url('admin.php')); ?>" style="color: #d63638; margin-left:10px; font-size:12px;" onclick="return confirm('¿Borrar?');">Borrar</a>
                        </td>
                    </tr>
                    <?php endforeach; else: ?>
                    <tr><td colspan="5" style="text-align:center;">No hay asignaciones activas.</td></tr>
                    <?php endif; ?>
                </tbody>
            </table>
        </div>
    </div>
    <?php
}
