<?php
/**
 * Administracija: ručno osvježavanje kataloga (gumb pod izbornikom "Laptop torbe").
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'admin_menu', function () {
	add_submenu_page(
		'edit.php?post_type=' . MLT_CPT,
		'Osvježi katalog',
		'Osvježi katalog',
		'manage_options',
		'mlt-sync',
		'mlt_render_sync_page'
	);
} );

function mlt_render_sync_page() {
	if ( ! current_user_can( 'manage_options' ) ) {
		return;
	}

	$msg = '';
	if ( isset( $_POST['mlt_sync'] ) && check_admin_referer( 'mlt_sync_now' ) ) {
		list( $created, $updated, $error ) = mlt_sync_torbe();
		if ( $error ) {
			$msg = '<div class="notice notice-error"><p>' . esc_html( $error ) . '</p></div>';
		} else {
			$msg = '<div class="notice notice-success"><p>' . sprintf(
				'Sinkronizacija gotova: %d novih, %d ažuriranih proizvoda.',
				(int) $created,
				(int) $updated
			) . '</p></div>';
		}
	}

	$next  = wp_next_scheduled( 'mlt_refresh' );
	$count = wp_count_posts( MLT_CPT );
	?>
	<div class="wrap">
		<h1>Osvježi midocean katalog</h1>
		<?php echo $msg; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped ?>
		<p>Trenutno objavljenih torbi: <strong><?php echo (int) ( $count->publish ?? 0 ); ?></strong>.</p>
		<p>Sljedeće automatsko osvježavanje:
			<strong><?php echo $next ? esc_html( wp_date( 'd.m.Y. H:i', $next ) ) : 'nije zakazano'; ?></strong>
			(inače jednom dnevno putem WP-Cron).
		</p>
		<form method="post">
			<?php wp_nonce_field( 'mlt_sync_now' ); ?>
			<p>
				<button type="submit" name="mlt_sync" value="1" class="button button-primary">
					Dohvati svježu ponudu sada
				</button>
			</p>
		</form>
	</div>
	<?php
}
