<?php
/**
 * De publicatiedatum van berichten die Optimicy maakte, in beide richtingen
 * (vanaf 0.6.0).
 *
 * Optimicy → WordPress: een tekst die op de contentkalender een datum in de
 * toekomst heeft, komt hier als gepland bericht (`future`) binnen
 * (`Optimicy_Artikel::ontvang()` met een planning). Verzet iemand de datum in
 * de kalender, dan komt er een planningsopdracht (`verzet()`) bij het
 * eerstvolgende contact.
 *
 * WordPress → Optimicy: verandert de klant hier de datum of de status (ook
 * het live gaan van een gepland bericht door WP-Cron), dan onthouden we dat
 * in een optie en sturen het mee met het eerstvolgende contact. Dat contact
 * plannen we meteen in (`optimicy_contact_nu`), zodat het niet op de
 * vijf-minutenronde hoeft te wachten.
 *
 * Wie wint: de laatste wijziging. Optimicy stuurt mee wanneer de gebruiker de
 * datum in de kalender verzette; wij bewaren wanneer de klant hier de datum
 * of status veranderde (`_optimicy_wp_gewijzigd_op`). Is dat later, dan
 * blijft het hier zoals het is. Een gepubliceerd bericht verzet Optimicy
 * nooit.
 *
 * Geen pingpong: wat wij zelf schrijven (`$zelf`) melden we niet als
 * wijziging van de klant; het resultaat gaat al als uitslag van de opdracht
 * terug.
 *
 * Alles in UTC: `post_date_gmt` is de waarheid, `post_date` rekent
 * WordPress' eigen `get_date_from_gmt()` uit in de tijdzone van de site
 * (zomertijd inbegrepen).
 */

defined( 'ABSPATH' ) || exit;

class Optimicy_Planning {

	/** Optie met de wijzigingen die nog naar Optimicy moeten, per artikelsleutel. */
	const OPTIE = 'optimicy_wijzigingen';

	/** Het contact dat we na een wijziging meteen inplannen. */
	const CRON_NU = 'optimicy_contact_nu';

	/** Hooguit zoveel wijzigingen bewaren en per contact meesturen. */
	const MAX_WIJZIGINGEN = 50;

	/** Een wijziging die Optimicy een week niet bevestigde, laten we los. */
	const BEWAAR = WEEK_IN_SECONDS;

	/**
	 * Zo ver moet een geplande datum minstens vooruit liggen. WordPress
	 * publiceert een `future`-bericht met een datum binnen een minuut meteen;
	 * dat mag nooit per ongeluk gebeuren.
	 */
	const MIN_VOORUIT = 5 * MINUTE_IN_SECONDS;

	/** Statussen die Optimicy mag verzetten. Al het andere laten we staan. */
	const VERZETBAAR = array( 'draft', 'future' );

	/** True terwijl deze plugin zelf schrijft: dat is geen wijziging van de klant. */
	private static $zelf = false;

	/** Of deze aanvraag de melding aan Optimicy al heeft ingepland (eenmaal per aanvraag). */
	private static $gemeld = false;

	public static function start(): void {
		add_action( 'post_updated', array( __CLASS__, 'na_bijwerken' ), 10, 3 );
		add_action( 'transition_post_status', array( __CLASS__, 'na_overgang' ), 10, 3 );
	}

	/** Voer `$doe` uit als schrijfactie van Optimicy zelf. */
	public static function als_optimicy( callable $doe ) {
		self::$zelf = true;
		try {
			return $doe();
		} finally {
			self::$zelf = false;
		}
	}

	/* -------------------------------------------------------------- */
	/* WordPress → Optimicy                                            */
	/* -------------------------------------------------------------- */

	/** De datum veranderde (editor, snel bewerken, REST). */
	public static function na_bijwerken( $id, $na, $voor ): void {
		if ( ! $na instanceof WP_Post || ! $voor instanceof WP_Post ) {
			return;
		}
		if ( $na->post_date_gmt === $voor->post_date_gmt && $na->post_status === $voor->post_status ) {
			return;
		}
		self::noteer( $na );
	}

	/** De status veranderde, ook het live gaan van een gepland bericht. */
	public static function na_overgang( $nieuw, $oud, $post ): void {
		if ( $nieuw === $oud || ! $post instanceof WP_Post ) {
			return;
		}
		self::noteer( $post );
	}

	private static function noteer( WP_Post $post ): void {
		if ( self::$zelf || 'post' !== $post->post_type ) {
			return;
		}
		$sleutel = get_post_meta( $post->ID, '_optimicy_artikel', true );
		if ( ! is_string( $sleutel ) || ! preg_match( '/^[a-f0-9]{64}$/D', $sleutel ) ) {
			return;
		}
		$nu = gmdate( 'Y-m-d\TH:i:s\Z' );
		update_post_meta( $post->ID, '_optimicy_wp_gewijzigd_op', $nu );

		$alle             = self::te_melden_alle();
		$alle[ $sleutel ] = self::stand( $post ) + array( 'gewijzigdOp' => $nu );
		if ( count( $alle ) > self::MAX_WIJZIGINGEN * 4 ) {
			uasort( $alle, static function ( $a, $b ) { return strcmp( $b['gewijzigdOp'], $a['gewijzigdOp'] ); } );
			$alle = array_slice( $alle, 0, self::MAX_WIJZIGINGEN * 4, true );
		}
		update_option( self::OPTIE, $alle, false );

		if ( '' === Optimicy_Koppeling::geheim() ) {
			return;
		}
		/* Meteen melden, aan het eind van deze aanvraag (dan staan alle
		 * wijzigingen van deze aanvraag erin) en zonder erop te wachten. */
		if ( ! self::$gemeld ) {
			self::$gemeld = true;
			add_action( 'shutdown', array( 'Optimicy_Contact', 'meld_los' ), 100 );
		}
		/* Terugval: komt die melding niet aan, dan gaat het contact bij de
		 * eerstvolgende aanvraag aan deze site. */
		if ( ! wp_next_scheduled( self::CRON_NU ) ) {
			wp_schedule_single_event( time(), self::CRON_NU );
		}
	}

	/**
	 * Geplande berichten van Optimicy waarvan het moment voorbij is maar die
	 * nog niet live staan, omdat WP-Cron op deze site te laat liep. WordPress
	 * zelf zet ze live met `check_and_publish_future_post()`; dat doen wij
	 * hier ook, met dezelfde functie (die controleert zelf de datum). Hooguit
	 * tien per keer; alleen berichten die Optimicy maakte.
	 */
	public static function haal_gemist_in(): int {
		if ( ! function_exists( 'check_and_publish_future_post' ) ) {
			return 0;
		}
		$gemist = get_posts(
			array(
				'post_type'   => 'post',
				'post_status' => 'future',
				'meta_key'    => '_optimicy_artikel',
				'numberposts' => 10,
				'fields'      => 'ids',
				'date_query'  => array( array( 'column' => 'post_date_gmt', 'before' => gmdate( 'Y-m-d H:i:s', time() - MINUTE_IN_SECONDS ) ) ),
			)
		);
		foreach ( $gemist as $id ) {
			check_and_publish_future_post( (int) $id );
		}
		return count( $gemist );
	}

	/** @return array<string,array> */
	private static function te_melden_alle(): array {
		$w = get_option( self::OPTIE, array() );
		return is_array( $w ) ? $w : array();
	}

	/**
	 * Wat er met het volgende contact meegaat: de nieuwste eerst, en wat een
	 * week onbevestigd bleef niet meer.
	 *
	 * @return array[]
	 */
	public static function te_melden(): array {
		$alle  = self::te_melden_alle();
		$grens = gmdate( 'Y-m-d\TH:i:s\Z', time() - self::BEWAAR );
		$alle  = array_filter( $alle, static function ( $w ) use ( $grens ) { return is_array( $w ) && ( $w['gewijzigdOp'] ?? '' ) >= $grens; } );
		uasort( $alle, static function ( $a, $b ) { return strcmp( $b['gewijzigdOp'], $a['gewijzigdOp'] ); } );
		return array_values( array_slice( $alle, 0, self::MAX_WIJZIGINGEN ) );
	}

	/**
	 * Optimicy bevestigde deze wijzigingen. Alleen weg als er intussen geen
	 * nieuwere voor hetzelfde bericht kwam.
	 */
	public static function bevestig( $ontvangen ): void {
		if ( ! is_array( $ontvangen ) || ! $ontvangen ) {
			return;
		}
		$alle  = self::te_melden_alle();
		$grens = gmdate( 'Y-m-d\TH:i:s\Z', time() - self::BEWAAR );
		foreach ( $ontvangen as $o ) {
			$sleutel = is_array( $o ) && is_string( $o['sleutel'] ?? null ) ? $o['sleutel'] : '';
			if ( isset( $alle[ $sleutel ] ) && ( $alle[ $sleutel ]['gewijzigdOp'] ?? '' ) === ( $o['gewijzigdOp'] ?? null ) ) {
				unset( $alle[ $sleutel ] );
			}
		}
		$alle = array_filter( $alle, static function ( $w ) use ( $grens ) { return is_array( $w ) && ( $w['gewijzigdOp'] ?? '' ) >= $grens; } );
		update_option( self::OPTIE, $alle, false );
	}

	/**
	 * Hoe een bericht er nu voor staat, in UTC. Een concept zonder vaste
	 * datum heeft `0000-00-00 00:00:00` als GMT-datum: dan is er geen
	 * publicatiedatum.
	 */
	public static function stand( WP_Post $post ): array {
		$gmt = (string) $post->post_date_gmt;
		$op  = ( '' === $gmt || 0 === strpos( $gmt, '0000-00-00' ) ) ? null : str_replace( ' ', 'T', $gmt ) . 'Z';
		return array(
			'sleutel'      => (string) get_post_meta( $post->ID, '_optimicy_artikel', true ),
			'postId'       => (int) $post->ID,
			'status'       => (string) $post->post_status,
			'publicatieOp' => $op,
			'url'          => 'publish' === $post->post_status ? ( get_permalink( $post ) ?: null ) : null,
			/* De tekstversie die hier staat, zodat Optimicy weet of een nieuwere tekst nog mee moet. */
			'versie'       => (string) get_post_meta( $post->ID, '_optimicy_artikel_versie', true ) ?: null,
		);
	}

	/* -------------------------------------------------------------- */
	/* Optimicy → WordPress                                            */
	/* -------------------------------------------------------------- */

	/**
	 * Een geldig UTC-moment uit Optimicy dat ver genoeg vooruit ligt, als
	 * timestamp; anders null.
	 */
	public static function moment( $iso ): ?int {
		if ( ! is_string( $iso ) || ! preg_match( '/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?Z$/D', $iso ) ) {
			return null;
		}
		$ts = strtotime( $iso );
		return ( false === $ts || $ts < time() + self::MIN_VOORUIT ) ? null : $ts;
	}

	/** De velden voor `wp_insert_post`/`wp_update_post` om op dat moment te publiceren. */
	public static function datumvelden( int $ts ): array {
		$gmt = gmdate( 'Y-m-d H:i:s', $ts );
		return array(
			'post_status'   => 'future',
			'post_date_gmt' => $gmt,
			'post_date'     => get_date_from_gmt( $gmt ),
			'edit_date'     => true,
		);
	}

	/**
	 * Een planningsopdracht uit de kalender. Drie gevallen:
	 *
	 *   · `publicatieOp` is een moment: inplannen (`future`) of verzetten;
	 *   · `publicatieOp` is null: terug naar concept ("Klaar voor publicatie"
	 *     vervallen of ingetrokken, of van de kalender gehaald);
	 *   · met `artikel`: de goedgekeurde tekst. Wijkt die af van wat er staat,
	 *     dan gaat hij eerst in het bericht.
	 *
	 * De regels:
	 *
	 *   · een live (of privé) bericht raakt Optimicy nooit aan, ook niet als
	 *     WP-Cron het precies nu publiceert: de status gaat alleen om met een
	 *     voorwaarde op de status van dat moment (`zet_status()`);
	 *   · verzette de klant het hier later, dan blijft het zoals de klant het zette;
	 *   · terug naar concept mag altijd (de tekst blijft zoals hij is), en de
	 *     datum gaat dan los, zoals bij elk concept zonder vaste datum;
	 *   · van concept naar gepland, of een nieuwe tekst erin, alleen als wat er
	 *     staat nog Optimicy's tekst is (`Optimicy_Artikel::onaangeroerd()`), of
	 *     precies de goedgekeurde tekst. Anders reden `tekst-aangepast`: de klant
	 *     plant het hier zelf in.
	 *
	 * Geeft altijd de stand terug, met `toegepast` en zo nodig de reden.
	 *
	 * @return array|WP_Error
	 */
	public static function verzet( $planning ) {
		$p       = is_array( $planning ) ? $planning : array();
		$sleutel = $p['sleutel'] ?? '';
		$sinds   = $p['gewijzigdOp'] ?? '';
		if ( ! is_string( $sleutel ) || ! preg_match( '/^[a-f0-9]{64}$/D', $sleutel ) || ! is_string( $sinds ) || false === strtotime( $sinds ) ) {
			return new WP_Error( 'optimicy_planning_ongeldig', __( 'Invalid scheduling task.', 'optimicy' ) );
		}
		$id   = Optimicy_Artikel::zoek( $sleutel );
		$post = $id ? get_post( $id ) : null;
		if ( ! $post instanceof WP_Post ) {
			return new WP_Error( 'optimicy_planning_onbekend', __( 'This post no longer exists in WordPress.', 'optimicy' ) );
		}
		$wp_gewijzigd = (string) get_post_meta( $id, '_optimicy_wp_gewijzigd_op', true );
		$uit          = function ( WP_Post $p, bool $toegepast, ?string $reden ) use ( $wp_gewijzigd ) {
			return self::stand( $p ) + array(
				'toegepast'   => $toegepast,
				'reden'       => $reden,
				'gewijzigdOp' => '' !== $wp_gewijzigd ? $wp_gewijzigd : null,
			);
		};

		if ( in_array( $post->post_status, array( 'publish', 'private' ), true ) ) {
			return $uit( $post, false, 'gepubliceerd' );
		}
		if ( ! in_array( $post->post_status, self::VERZETBAAR, true ) ) {
			return $uit( $post, false, 'status' );
		}
		if ( '' !== $wp_gewijzigd && strtotime( $wp_gewijzigd ) > strtotime( $sinds ) ) {
			return $uit( $post, false, 'wordpress-nieuwer' );
		}

		$artikel = is_array( $p['artikel'] ?? null ) ? $p['artikel'] : null;
		if ( $artikel && ( $artikel['sleutel'] ?? '' ) !== $sleutel ) {
			return new WP_Error( 'optimicy_planning_ongeldig', __( 'Invalid scheduling task.', 'optimicy' ) );
		}
		$schoon = $artikel ? Optimicy_Artikel::schoon( $artikel ) : null;
		if ( is_wp_error( $schoon ) ) {
			return $schoon;
		}

		if ( ! isset( $p['publicatieOp'] ) ) {
			/* Terug naar concept. Een concept blijft een concept. */
			if ( 'future' !== $post->post_status ) {
				return $uit( $post, true, null );
			}
			$doel   = 'draft';
			$velden = array( 'post_status' => 'draft', 'post_date_gmt' => '0000-00-00 00:00:00' );
			$tekst  = null;
		} else {
			$ts = self::moment( $p['publicatieOp'] );
			if ( null === $ts ) {
				return $uit( $post, false, 'voorbij' );
			}
			$doel   = 'future';
			$velden = self::datumvelden( $ts );
			/* Precies de goedgekeurde tekst staat er al (ook bij een bericht van vóór de vingerafdruk). */
			$zelfde = $schoon && (string) $post->post_title === $schoon[0] && (string) $post->post_content === $schoon[1];
			$eigen  = Optimicy_Artikel::onaangeroerd( $post ) || $zelfde;
			$nieuw  = $artikel && ( $artikel['versie'] ?? '' ) !== get_post_meta( $id, '_optimicy_artikel_versie', true ) && ! $zelfde;
			if ( ( 'draft' === $post->post_status || $nieuw ) && ! $eigen ) {
				return $uit( $post, false, 'tekst-aangepast' );
			}
			$tekst = $nieuw ? $schoon : null;
			if ( $tekst ) {
				$velden += array( 'post_title' => $tekst[0], 'post_content' => $tekst[1] );
			}
			if ( ! $tekst && 'future' === $post->post_status && $post->post_date_gmt === $velden['post_date_gmt'] ) {
				return $uit( $post, true, null );
			}
		}

		/* Iemand heeft het bericht nu open: zijn opslaan zou onze wijziging weer
		 * overschrijven. De volgende beurt opnieuw. */
		if ( ! function_exists( 'wp_check_post_lock' ) && is_readable( ABSPATH . 'wp-admin/includes/post.php' ) ) {
			require_once ABSPATH . 'wp-admin/includes/post.php';
		}
		if ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $id ) ) {
			return new WP_Error( 'optimicy_planning_bezig', __( 'This post is being edited in WordPress.', 'optimicy' ) );
		}

		/* Eerst de status, met een voorwaarde op de status van zojuist: heeft
		 * WP-Cron het bericht intussen gepubliceerd, dan verandert er niets. */
		$van = $post->post_status;
		if ( ! self::zet_status( $id, $van, $doel, $velden ) ) {
			$nu = get_post( $id );
			return $nu instanceof WP_Post && in_array( $nu->post_status, array( 'publish', 'private' ), true )
				? $uit( $nu, false, 'gepubliceerd' )
				: new WP_Error( 'optimicy_planning_onzeker', __( 'WordPress did not confirm the new publication date.', 'optimicy' ) );
		}

		/* Daarna de rest via WordPress zelf, zodat andere plugins (caches, SEO)
		 * het zien. Het bericht staat nu al in de doelstatus, en een gepland
		 * bericht ligt minstens vijf minuten vooruit: WP-Cron kan er nu niet meer
		 * tussen komen. */
		$resultaat = self::als_optimicy(
			static function () use ( $id, $velden, $doel, $van ) {
				$r = wp_update_post( wp_slash( array( 'ID' => $id ) + $velden ), true );
				if ( ! is_wp_error( $r ) && $doel !== $van ) {
					wp_transition_post_status( $doel, $van, get_post( $id ) );
				}
				return $r;
			}
		);
		if ( is_wp_error( $resultaat ) ) {
			return $resultaat;
		}
		$na = get_post( $id );
		if ( ! $na || $doel !== $na->post_status || ( 'future' === $doel && $na->post_date_gmt !== $velden['post_date_gmt'] )
			|| ( $tekst && $na->post_title !== $tekst[0] ) ) {
			return new WP_Error( 'optimicy_planning_onzeker', __( 'WordPress did not confirm the new publication date.', 'optimicy' ) );
		}
		if ( 'future' === $doel ) {
			update_post_meta( $id, '_optimicy_planning_op', $velden['post_date_gmt'] );
		} else {
			delete_post_meta( $id, '_optimicy_planning_op' );
		}
		if ( $tekst || ( $artikel && ! Optimicy_Artikel::onaangeroerd( $na ) ) ) {
			/* Nieuwe tekst erin, of de goedgekeurde tekst stond er al: vanaf nu herkenbaar als die van Optimicy. */
			update_post_meta( $id, '_optimicy_inhoud', Optimicy_Artikel::vingerafdruk( (string) $na->post_title, (string) $na->post_content ) );
		}
		if ( $artikel && ! $tekst && isset( $zelfde ) && $zelfde ) {
			update_post_meta( $id, '_optimicy_artikel_versie', $artikel['versie'] );
		}
		if ( $tekst ) {
			update_post_meta( $id, '_optimicy_artikel_versie', $artikel['versie'] );
			update_post_meta( $id, '_optimicy_meta_titel', sanitize_text_field( $artikel['metaTitel'] ?? '' ) );
			update_post_meta( $id, '_optimicy_meta_omschrijving', sanitize_text_field( $artikel['metaOmschrijving'] ?? '' ) );
			update_post_meta( $id, '_optimicy_artikel_waarschuwing', Optimicy_Artikel::schrijf_seo( $id, $artikel ) );
		}
		return $uit( $na, true, null );
	}

	/**
	 * De status (en datum) zetten met een voorwaarde op de huidige status, in
	 * één UPDATE: tussen lezen en schrijven kan WP-Cron een gepland bericht
	 * publiceren, en dat mag nooit worden teruggedraaid.
	 */
	private static function zet_status( int $id, string $van, string $naar, array $velden ): bool {
		global $wpdb;
		$set = array( 'post_status' => $naar, 'post_date_gmt' => $velden['post_date_gmt'] );
		if ( 'future' === $naar ) {
			$set['post_date'] = $velden['post_date'];
		}
		// Atomic compare-and-set: change the status only if it is still $van, so a concurrent edit in WordPress is never overwritten. wp_update_post() cannot express that condition; the post cache is cleared below.
		// phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$rijen = $wpdb->update( $wpdb->posts, $set, array( 'ID' => $id, 'post_status' => $van ) );
		clean_post_cache( $id );
		if ( 1 === $rijen ) {
			return true;
		}
		/* Nul rijen kan ook betekenen: er stond al precies dit. */
		$nu = get_post( $id );
		return $nu instanceof WP_Post && $naar === $nu->post_status && $nu->post_date_gmt === $velden['post_date_gmt'];
	}
}
