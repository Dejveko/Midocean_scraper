<?php
/**
 * [laptop_torbe] – tablica laptop torbi iz CPT-a, čitana preko ACF polja.
 *
 * Atributi:
 *   limit   broj proizvoda (default -1 = svi)
 *   orderby naziv | cijena | zaliha (default naziv)
 */

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

add_action( 'wp_enqueue_scripts', function () {
	wp_register_style( 'mlt', MLT_URL . 'assets/midocean-laptop-torbe.css', array(), MLT_VERSION );

	// Single proizvod i arhiva koriste isti CSS, a ne pokreću shortcode.
	if ( is_singular( MLT_CPT ) || is_post_type_archive( MLT_CPT ) ) {
		wp_enqueue_style( 'mlt' );
	}
} );

/** Cijena u forintima, ili "Na upit" za proizvode bez fiksne cijene. */
function mlt_cijena( $huf ) {
	return $huf ? number_format( (float) $huf, 0, ',', '.' ) . ' Ft' : 'Na upit';
}

add_shortcode( 'laptop_torbe', function ( $atts ) {
	$atts = shortcode_atts(
		array(
			'limit'   => -1,
			'orderby' => 'naziv',
		),
		$atts,
		'laptop_torbe'
	);

	wp_enqueue_style( 'mlt' );

	$args = array(
		'post_type'      => MLT_CPT,
		'post_status'    => 'publish',
		'posts_per_page' => (int) $atts['limit'],
	);

	switch ( $atts['orderby'] ) {
		case 'cijena':
			$args['meta_key'] = 'mlt_cijena_huf';
			$args['orderby']  = 'meta_value_num';
			$args['order']    = 'ASC';
			break;
		case 'zaliha':
			$args['meta_key'] = 'mlt_zaliha';
			$args['orderby']  = 'meta_value_num';
			$args['order']    = 'DESC';
			break;
		default:
			$args['orderby'] = 'title';
			$args['order']   = 'ASC';
	}

	$query = new WP_Query( $args );

	ob_start();
	?>
	<div class="mlt-wrap">
		<header class="mlt-header">
			<h2>Laptop torbe</h2>
			<p>Aktualna ponuda s midocean.com &middot; <strong><?php echo (int) $query->found_posts; ?></strong> proizvoda</p>
		</header>

		<?php if ( ! $query->have_posts() ) : ?>
			<p class="mlt-greska">Trenutno nema dostupnih proizvoda.</p>
		<?php else : ?>
			<table class="mlt-table">
				<thead>
					<tr>
						<th>Slika</th><th>Proizvod</th><th>Šifra</th>
						<th>Materijal</th><th>Cijena</th><th>Zaliha</th><th></th>
					</tr>
				</thead>
				<tbody>
				<?php
				while ( $query->have_posts() ) :
					$query->the_post();
					$pid    = get_the_ID();
					$naziv  = get_the_title();
					$opis   = get_post_meta( $pid, 'mlt_opis', true );
					$sifra  = get_post_meta( $pid, 'mlt_sifra', true );
					$mat    = get_post_meta( $pid, 'mlt_materijal', true );
					$img    = get_post_meta( $pid, 'mlt_slika_url', true );
					$url    = get_post_meta( $pid, 'mlt_proizvod_url', true );
					$huf    = get_post_meta( $pid, 'mlt_cijena_huf', true );
					$zaliha = get_post_meta( $pid, 'mlt_zaliha', true );
					$ima_zalihu = ( '' !== $zaliha && null !== $zaliha );
					?>
					<tr>
						<td>
							<?php if ( $img ) : ?>
								<img src="<?php echo esc_url( $img ); ?>" alt="<?php echo esc_attr( $naziv ); ?>" loading="lazy">
							<?php endif; ?>
						</td>
						<td>
							<div class="mlt-naziv"><?php echo esc_html( $naziv ); ?></div>
							<?php if ( $opis ) : ?><div class="mlt-opis"><?php echo esc_html( $opis ); ?></div><?php endif; ?>
						</td>
						<td class="mlt-sifra"><?php echo esc_html( $sifra ); ?></td>
						<td><?php echo $mat ? esc_html( $mat ) : '—'; ?></td>
						<td class="mlt-cijena"><?php echo esc_html( mlt_cijena( $huf ) ); ?></td>
						<td>
							<?php if ( ! $ima_zalihu ) : ?>
								<span class="mlt-badge mlt-upit">Po narudžbi</span>
							<?php elseif ( (float) $zaliha > 0 ) : ?>
								<span class="mlt-badge mlt-ima"><?php echo esc_html( number_format( (float) $zaliha, 0, ',', '.' ) ); ?> kom</span>
							<?php else : ?>
								<span class="mlt-badge mlt-nema">Rasprodano</span>
							<?php endif; ?>
						</td>
						<td>
							<?php if ( $url ) : ?>
								<a class="mlt-btn" href="<?php echo esc_url( $url ); ?>" target="_blank" rel="noopener">Otvori &rarr;</a>
							<?php endif; ?>
						</td>
					</tr>
				<?php endwhile; ?>
				</tbody>
			</table>
		<?php endif; ?>

		<footer class="mlt-footer">Izvor: midocean.com &middot; osvježeno <?php echo esc_html( wp_date( 'd.m.Y. H:i' ) ); ?> h</footer>
	</div>
	<?php
	wp_reset_postdata();
	return ob_get_clean();
} );
