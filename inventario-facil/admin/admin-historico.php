<?php
if ( ! defined( 'ABSPATH' ) ) { exit; }

function invfacil_pantalla_historico() {
    invfacil_exigir_gestion_admin();
    global $wpdb;
    $tabla_conteos = $wpdb->prefix . 'invfacil_conteos';
    $tabla_puntos  = $wpdb->prefix . 'invfacil_puntos';

    // Obtener los inventarios que ya fueron elaborados (cerrados)
    $historicos = $wpdb->get_results("SELECT * FROM $tabla_conteos WHERE estado IN (" . invfacil_sql_estados_cerrados() . ") ORDER BY fecha_asignacion DESC LIMIT 500");
    $tabla_items = $wpdb->prefix . 'invfacil_conteo_items';
    ?>
    <div class="wrap" style="max-width: 1000px; margin-top: 20px;">
        <h1 style="font-size: 28px; font-weight: 600; margin-bottom: 10px;">Histórico de Inventarios</h1>
        <p style="font-size: 16px;">Aquí se muestran los inventarios elaborados. Puede descargar el PDF, <strong>exportar los datos para su ERP</strong> o enviarlos directo a SEVEN.</p>

        <?php if ( isset( $_GET['seven_ok'] ) || isset( $_GET['seven_fallidos'] ) ) :
            $ok = absint( $_GET['seven_ok'] ?? 0 );
            $fallidos = absint( $_GET['seven_fallidos'] ?? 0 );
        ?>
            <div class="notice <?php echo $fallidos > 0 ? 'notice-warning' : 'notice-success'; ?> is-dismissible">
                <p>Envío a SEVEN: <strong><?php echo $ok; ?></strong> producto(s) cargados correctamente<?php if ( $fallidos > 0 ) : ?>, <strong><?php echo $fallidos; ?></strong> con error (vea el informe de errores de cargue en la fila correspondiente)<?php endif; ?>.</p>
            </div>
        <?php elseif ( isset( $_GET['seven_info'] ) && $_GET['seven_info'] === 'nada' ) : ?>
            <div class="notice notice-info is-dismissible"><p>No había productos pendientes por enviar a SEVEN en ese inventario.</p></div>
        <?php endif; ?>

        <div style="background: #fff; border: 1px solid #ccd0d4; border-radius: 8px; padding: 25px; box-shadow: 0 2px 4px rgba(0,0,0,0.04); margin-top: 20px;">
            <?php if($historicos): ?>
                <table style="width: 100%; border-collapse: collapse; font-size: 14px;">
                    <thead>
                        <tr style="background-color: #f6f7f7; color: #1d2327;">
                            <th style="padding: 15px; border-bottom: 1px solid #e2e4e7; text-align: left;">Estado</th>
                            <th style="padding: 15px; border-bottom: 1px solid #e2e4e7; text-align: left;">Punto / Sede</th>
                            <th style="padding: 15px; border-bottom: 1px solid #e2e4e7; text-align: left;">Verificador</th>
                            <th style="padding: 15px; border-bottom: 1px solid #e2e4e7; text-align: left;">Jefe Responsable</th>
                            <th style="padding: 15px; border-bottom: 1px solid #e2e4e7; text-align: center;">Acciones</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach($historicos as $h):
                            $pto = $wpdb->get_row($wpdb->prepare("SELECT * FROM $tabla_puntos WHERE id = %d", $h->punto_id));
                            $v_user = get_userdata($h->verificador_id);
                            $j_user = get_userdata($h->jefe_id);

                            $tiene_bodega_seven = $pto && trim( (string) $pto->bodega_seven ) !== '';
                            $pendientes_seven = (int) $wpdb->get_var( $wpdb->prepare(
                                "SELECT COUNT(*) FROM $tabla_items WHERE conteo_id = %d AND codigo != '' AND estado_seven != 'enviado'", $h->id
                            ) );
                            $fallidos_seven = (int) $wpdb->get_var( $wpdb->prepare(
                                "SELECT COUNT(*) FROM $tabla_items WHERE conteo_id = %d AND estado_seven = 'error'", $h->id
                            ) );
                        ?>
                        <tr>
                            <td style="padding: 15px; border-bottom: 1px solid #e2e4e7; font-size: 11px; color: #666;">Finalizado</td>
                            <td style="padding: 15px; border-bottom: 1px solid #e2e4e7;"><strong><?php echo $pto ? esc_html($pto->nombre_punto) : 'N/A'; ?></strong></td>
                            <td style="padding: 15px; border-bottom: 1px solid #e2e4e7;"><?php echo $v_user ? esc_html($v_user->display_name) : 'N/A'; ?></td>
                            <td style="padding: 15px; border-bottom: 1px solid #e2e4e7;"><?php echo $j_user ? esc_html($j_user->display_name) : 'N/A'; ?></td>
                            <td style="padding: 15px; border-bottom: 1px solid #e2e4e7; width: 240px;">

                                <a href="<?php echo esc_url(add_query_arg('exportar_csv_erp', $h->id, home_url('/'))); ?>" class="button button-primary" style="width: 100%; text-align: center; margin-bottom: 8px; background: #135e96; border-color: #135e96;">📊 Exportar Datos (CSV)</a>

                                <a href="<?php echo esc_url(add_query_arg('descargar_pdf_inventario', $h->id, home_url('/'))); ?>" class="button" target="_blank" style="width: 100%; text-align: center; margin-bottom: 8px;">📄 Descargar PDF</a>

                                <?php if ( $tiene_bodega_seven ) : ?>
                                    <?php if ( $pendientes_seven > 0 ) : ?>
                                        <a href="<?php echo invfacil_url_accion('enviar_seven', array('page' => 'invfacil-historico', 'enviar_seven' => $h->id), admin_url('admin.php')); ?>" class="button" style="width: 100%; text-align: center; margin-bottom: 4px; background:#2271b1; color:#fff;" onclick="return confirm('¿Enviar este conteo directo a SEVEN?');">🔗 Enviar a SEVEN<?php if ( $h->fecha_envio_seven ) : ?> (reintentar)<?php endif; ?></a>
                                    <?php elseif ( $h->fecha_envio_seven ) : ?>
                                        <span style="display:block; text-align:center; font-size:11px; color:#1a7f37; margin-bottom:4px;">✅ Enviado a SEVEN</span>
                                    <?php endif; ?>
                                    <?php if ( $fallidos_seven > 0 ) : ?>
                                        <a href="<?php echo esc_url(add_query_arg('informe_seven', $h->id, home_url('/'))); ?>" class="button" style="width: 100%; text-align: center; color:#d63638;">⚠️ Informe de errores (<?php echo $fallidos_seven; ?>)</a>
                                    <?php endif; ?>
                                <?php endif; ?>

                            </td>
                        </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p style="text-align: center; color: #666;">No hay inventarios terminados todavía.</p>
            <?php endif; ?>
        </div>
    </div>
    <?php
}