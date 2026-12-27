<?php
/**
 * Receives approved writer drafts. A repeated delivery never creates a second post.
 *
 * Since 0.6.0 a delivery can carry a planning: with a publication moment (UTC) far enough ahead the post is
 * created as scheduled (`future`), otherwise as a draft. Optimicy only sends a planning to plugins that report
 * 0.6.0 or later; without one the reply keeps the 0.5.0 shape (`status: draft`), so an older app keeps working.
 */
defined( 'ABSPATH' ) || exit;

class Optimicy_Artikel {

	/** The post Optimicy created for this key, in any status. */
	public static function zoek( string $sleutel ): int {
		$gevonden = get_posts( array( 'post_type' => 'post', 'post_status' => array( 'draft', 'publish', 'pending', 'private', 'future', 'trash', 'auto-draft' ),
			'meta_key' => '_optimicy_artikel', 'meta_value' => $sleutel, 'numberposts' => 1, 'fields' => 'ids' ) );
		return $gevonden ? (int) $gevonden[0] : 0;
	}

	/**
	 * Validates and cleans an article payload.
	 *
	 * @return array{0:string,1:string}|WP_Error Title and HTML.
	 */
	public static function schoon( array $artikel ) {
		$sleutel = $artikel['sleutel'] ?? '';
		$versie  = $artikel['versie'] ?? '';
		if ( ! is_string( $sleutel ) || ! preg_match( '/^[a-f0-9]{64}$/D', $sleutel ) ||
			! is_string( $versie ) || ! preg_match( '/^[a-f0-9]{64}$/D', $versie ) ||
			'draft' !== ( $artikel['status'] ?? '' ) || ! is_string( $artikel['titel'] ?? null ) ||
			! is_string( $artikel['html'] ?? null ) || strlen( $artikel['html'] ) > 800000 ) {
			return new WP_Error( 'optimicy_artikel_ongeldig', 'Ongeldig schrijversconcept.' );
		}
		foreach ( array( 'metaTitel', 'metaOmschrijving' ) as $veld ) {
			if ( isset( $artikel[$veld] ) && ! is_string( $artikel[$veld] ) ) return new WP_Error( 'optimicy_meta_ongeldig', 'Ongeldige SEO-velden.' );
		}
		$titel = sanitize_text_field( $artikel['titel'] );
		// Themes render the post title as H1; retain the article's subheadings.
		$html = preg_replace( '/^\s*<h1\b[^>]*>.*?<\/h1>\s*/is', '', $artikel['html'] );
		$html = wp_kses_post( $html );
		if ( '' === trim( $titel ) || strlen( trim( wp_strip_all_tags( $html ) ) ) < 20 ) {
			return new WP_Error( 'optimicy_artikel_leeg', 'Dit concept bevat geen bruikbare tekst.' );
		}
		return array( $titel, $html );
	}

	/**
	 * Fingerprint of the text as Optimicy left it (`_optimicy_inhoud`). A different fingerprint later means the
	 * customer edited the post in WordPress, and then Optimicy never replaces or unschedules it.
	 */
	public static function vingerafdruk( string $titel, string $inhoud ): string {
		return hash( 'sha256', $titel . "\n" . $inhoud );
	}

	/** True when the post still holds the text Optimicy delivered. Unknown (older delivery) counts as edited. */
	public static function onaangeroerd( $post ): bool {
		$opgeslagen = (string) get_post_meta( $post->ID, '_optimicy_inhoud', true );
		return '' !== $opgeslagen && hash_equals( $opgeslagen, self::vingerafdruk( (string) $post->post_title, (string) $post->post_content ) );
	}

	/** Writes the SEO fields through the one active SEO plugin; returns a warning when that is not possible. */
	public static function schrijf_seo( int $id, array $artikel ): string {
		$bron = Optimicy_Seo::actieve_bron();
		if ( $bron && count( Optimicy_Seo::gevonden() ) === 1 ) {
			$bron->schrijf( $id, $artikel['metaTitel'] ?? null, $artikel['metaOmschrijving'] ?? null );
			return '';
		}
		return 'De tekst staat klaar in WordPress. Controleer de SEO-plugin: SEO-titel en omschrijving zijn apart bewaard, maar nog niet aan een SEO-plugin toegewezen.';
	}

	/**
	 * @param array|null $planning Since 0.6.0: `publicatieOp` (UTC ISO or null for a draft).
	 * @return array|WP_Error
	 */
	public static function ontvang( array $artikel, $planning = null ) {
		$schoon = self::schoon( $artikel );
		if ( is_wp_error( $schoon ) ) return $schoon;
		list( $titel, $html ) = $schoon;
		$sleutel = $artikel['sleutel'];
		$versie  = $artikel['versie'];

		// A unique option locks competing cron/request deliveries. Expired locks
		// are removed only if their exact value still matches the one read.
		$slot = 'optimicy_artikel_slot_' . $sleutel;
		$oud  = get_option( $slot );
		if ( $oud && (int) $oud < time() - 300 ) {
			global $wpdb;
			// Atomic: only remove the lock if it still holds the stale value we read, so two requests cannot both take over. delete_option() cannot compare the value; the options cache is cleared below.
			// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->query( $wpdb->prepare( "DELETE FROM {$wpdb->options} WHERE option_name = %s AND option_value = %s", $slot, (string) $oud ) );
			wp_cache_delete( $slot, 'options' );
		}
		if ( ! add_option( $slot, (string) time(), '', false ) ) {
			return new WP_Error( 'optimicy_artikel_bezig', 'Deze tekst wordt al verwerkt. Probeer straks opnieuw.' );
		}
		try {
			$id = self::zoek( $sleutel );
			if ( $id ) {
				if ( get_post_meta( $id, '_optimicy_artikel_versie', true ) !== $versie ) {
					return new WP_Error( 'optimicy_artikel_bestaat', 'Dit artikel staat al in WordPress. Bewerk het daar verder.' );
				}
				// The user may have edited, rescheduled or published it since delivery. Never overwrite it.
				return self::antwoord( $id, get_post_meta( $id, '_optimicy_artikel_waarschuwing', true ) ?: '', $planning );
			}
			// Only a moment at least five minutes ahead becomes `future`: WordPress publishes an earlier one at once.
			$moment = is_array( $planning ) ? Optimicy_Planning::moment( $planning['publicatieOp'] ?? null ) : null;
			$datum  = null !== $moment ? Optimicy_Planning::datumvelden( $moment ) : array( 'post_status' => 'draft' );
			$id = Optimicy_Planning::als_optimicy( static function () use ( $datum, $titel, $html, $sleutel, $versie, $artikel ) {
				return wp_insert_post( wp_slash( $datum + array( 'post_type' => 'post',
				'post_title' => $titel, 'post_content' => $html,
				'meta_input' => array( '_optimicy_artikel' => $sleutel, '_optimicy_artikel_versie' => $versie,
					'_optimicy_artikel_waarschuwing' => 'De tekst is opgeslagen. Controleer de SEO-velden: de overdracht daarvan is nog niet bevestigd.',
					'_optimicy_meta_titel' => sanitize_text_field( $artikel['metaTitel'] ?? '' ),
					'_optimicy_meta_omschrijving' => sanitize_text_field( $artikel['metaOmschrijving'] ?? '' ) ),
				) ), true );
			} );
			if ( is_wp_error( $id ) ) return $id;
			if ( ! $id ) return new WP_Error( 'optimicy_artikel_opslaan', 'WordPress kon het concept niet opslaan.' );
			if ( null !== $moment ) update_post_meta( $id, '_optimicy_planning_op', $datum['post_date_gmt'] );
			// What WordPress actually stored, so a later edit by the customer is recognisable.
			$opgeslagen = get_post( $id );
			update_post_meta( $id, '_optimicy_inhoud', self::vingerafdruk( (string) ( $opgeslagen->post_title ?? $titel ), (string) ( $opgeslagen->post_content ?? $html ) ) );
			$waarschuwing = self::schrijf_seo( (int) $id, $artikel );
			update_post_meta( $id, '_optimicy_artikel_waarschuwing', $waarschuwing );
			return self::antwoord( (int) $id, $waarschuwing, $planning );
		} finally {
			delete_option( $slot );
		}
	}

	/**
	 * The reply for Optimicy. With a planning (0.6.0 app) the actual status, publication moment and live URL;
	 * without one the 0.5.0 shape, which an older app validates as `draft`.
	 */
	private static function antwoord( int $id, string $waarschuwing, $planning ): array {
		$post = is_array( $planning ) ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return array( 'postId' => $id, 'status' => 'draft', 'waarschuwing' => $waarschuwing );
		}
		$stand = Optimicy_Planning::stand( $post );
		return array( 'postId' => $id, 'status' => $stand['status'], 'publicatieOp' => $stand['publicatieOp'], 'url' => $stand['url'], 'waarschuwing' => $waarschuwing );
	}
}
