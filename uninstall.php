<?php
/**
 * Verwijderen ruimt alles op — inclusief het gedeelde geheim.
 *
 * Deactiveren doet dat bewust níet (zie optimicy.php): een plugin even
 * uitzetten hoort de koppeling niet te slopen. Verwijderen is een andere
 * handeling en betekent wél weg.
 *
 * Net als bij losmaken in het beheerscherm melden we het eerst aan
 * Optimicy. Zonder dat bericht blijft de site daar als gekoppeld staan
 * terwijl er hier niets meer draait. Het geheim is het bewijs, dus dit moet
 * vóór het opruimen.
 *
 * De plugincode is hier niet geladen — WordPress voert dit bestand kaal uit
 * — dus de constanten staan er los in. De standaard-URL is dezelfde als in
 * `optimicy.php`; een site die hem daar overschrijft doet dat in
 * `wp-config.php` en die is hier wél geladen.
 */

defined( 'WP_UNINSTALL_PLUGIN' ) || exit;

$optimicy_geheim = get_option( 'optimicy_geheim', '' );

if ( is_string( $optimicy_geheim ) && '' !== $optimicy_geheim ) {
	$optimicy_app = defined( 'OPTIMICY_APP_URL' )
		? OPTIMICY_APP_URL
		: 'https://app.optimicy.com';

	wp_remote_post(
		rtrim( $optimicy_app, '/' ) . '/api/koppelingen/wordpress/losgemaakt',
		array(
			'timeout' => 8,
			'headers' => array(
				'Content-Type'      => 'application/json',
				'X-Optimicy-Geheim' => $optimicy_geheim,
			),
			'body'    => wp_json_encode( array( 'site' => home_url() ) ),
		)
	);
}

delete_option( 'optimicy_geheim' );
delete_option( 'optimicy_koppeling' );
delete_option( 'optimicy_contact' );
delete_option( 'optimicy_te_melden' );
delete_option( 'optimicy_slot' );
delete_option( 'optimicy_wijzigingen' );

/* Het contact via WP-Cron (vanaf 0.3.0). Deactiveren haalde het al weg,
 * maar een site kan de plugin ook verwijderen zonder eerst te deactiveren. */
wp_clear_scheduled_hook( 'optimicy_contact' );
wp_clear_scheduled_hook( 'optimicy_contact_nu' );
