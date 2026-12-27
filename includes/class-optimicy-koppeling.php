<?php
/**
 * De koppeling: het geheim, de aanmelding en wat we van Optimicy weten.
 *
 * Het geheim is het enige dat deze site en Optimicy delen. Het staat in
 * `wp_options` en verlaat de site maar op één manier: in de POST-body van
 * de aanmelding, server-naar-server over HTTPS. Het komt nooit in een URL,
 * een redirect, een formulierveld of de HTML. Daarna gaat het alleen nog
 * als legitimatie in een header naar Optimicy (losmaken, contact).
 */

defined( 'ABSPATH' ) || exit;

class Optimicy_Koppeling {

	/** Het gedeelde geheim, of een leeg string als er nog geen is. */
	public static function geheim(): string {
		$g = get_option( OPTIMICY_OPT_GEHEIM, '' );
		return is_string( $g ) ? $g : '';
	}

	/**
	 * Maakt een nieuw geheim aan en bewaart het. Draait bij elke poging tot
	 * koppelen: een nieuwe poging hoort een nieuw geheim te krijgen, zodat
	 * een halverwege afgebroken koppeling niets bruikbaars achterlaat.
	 */
	public static function vernieuw_geheim(): string {
		$geheim = bin2hex( random_bytes( 32 ) );
		update_option( OPTIMICY_OPT_GEHEIM, $geheim, false );
		return $geheim;
	}

	/** Wat we van de koppeling weten (project, wanneer). Leeg = niet gekoppeld. */
	public static function status(): array {
		$s = get_option( OPTIMICY_OPT_KOPPELING, array() );
		return is_array( $s ) ? $s : array();
	}

	public static function is_gekoppeld(): bool {
		$s = self::status();
		return ! empty( $s['gekoppeld'] );
	}

	public static function noteer_gekoppeld( string $project ): void {
		update_option(
			OPTIMICY_OPT_KOPPELING,
			array(
				'gekoppeld'    => true,
				'project'      => $project,
				'gekoppeld_op' => gmdate( 'c' ),
			),
			false
		);
	}

	/**
	 * Alles over de koppeling weg, ook het contact: zonder geheim heeft
	 * dat geen zin meer, en een achtergebleven uitslag hoort bij een
	 * koppeling die er niet meer is.
	 */
	public static function vergeet(): void {
		delete_option( OPTIMICY_OPT_KOPPELING );
		delete_option( OPTIMICY_OPT_GEHEIM );
		delete_option( OPTIMICY_OPT_CONTACT );
		delete_option( OPTIMICY_OPT_TE_MELDEN );
		delete_option( Optimicy_Planning::OPTIE );
		Optimicy_Contact::stop();
	}

	/**
	 * Het paginabewijs: de tweede weg om te bewijzen dat deze site het
	 * geheim kent.
	 *
	 * Bij het koppelen belt Optimicy eerst `/wp-json/optimicy/v1/ping`. Houdt
	 * een firewall dat tegen, dan vraagt Optimicy een gewone pagina op:
	 * `https://site/?optimicy_bewijs=<nonce>`. Die laten firewalls door, want
	 * dat doen bezoekers ook. Wij antwoorden met
	 * `HMAC-SHA256(geheim, "optimicy-bewijs:" + nonce)` en verder niets.
	 *
	 *   · Het geheim zelf gaat niet over de lijn, alleen een handtekening
	 *     over een nonce die Optimicy koos. Het voorvoegsel zorgt dat die
	 *     handtekening nergens anders voor door kan gaan.
	 *   · Dit adres is openbaar, dus geen sitenaam, geen versies.
	 *   · Alleen met een geheim, en alleen met een nonce van de juiste vorm;
	 *     anders gaat de pagina gewoon door zoals altijd.
	 *   · Zo vroeg mogelijk (bij `plugins_loaded`, vóór het thema), met
	 *     `no-store` en `noindex`: een paginacache mag dit niet bewaren en
	 *     een zoekmachine niet opnemen. De unieke nonce doet de rest.
	 */
	public static function beantwoord_bewijs(): void {
		if ( ! isset( $_GET['optimicy_bewijs'] ) || ! is_string( $_GET['optimicy_bewijs'] ) ) { // phpcs:ignore WordPress.Security.NonceVerification.Recommended -- dit ís het bewijs
			return;
		}
		$nonce = (string) $_GET['optimicy_bewijs']; // phpcs:ignore WordPress.Security.ValidatedSanitizedInput, WordPress.Security.NonceVerification.Recommended -- streng gecontroleerd hieronder
		if ( ! preg_match( '/^[A-Za-z0-9_-]{32,64}$/', $nonce ) ) {
			return;
		}
		$geheim = self::geheim();
		if ( '' === $geheim ) {
			return;
		}

		if ( ! defined( 'DONOTCACHEPAGE' ) ) {
			define( 'DONOTCACHEPAGE', true ); // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedConstantFound -- standaardconstante voor cacheplugins.
		}
		if ( ! headers_sent() ) {
			status_header( 200 );
			header( 'Content-Type: text/plain; charset=utf-8' );
			header( 'Cache-Control: no-store, no-cache, must-revalidate, max-age=0' );
			header( 'X-Robots-Tag: noindex, nofollow' );
		}
		echo hash_hmac( 'sha256', 'optimicy-bewijs:' . $nonce, $geheim ); // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- 64 hex-tekens
		exit;
	}

	/**
	 * Meldt aan Optimicy dat deze site is losgemaakt.
	 *
	 * Zonder dit bericht is het losmaken eenzijdig: WordPress vergeet de
	 * koppeling, Optimicy blijft de site als gekoppeld tonen en blijft hem
	 * aanroepen tot er een 403 terugkomt. Andersom belt Optimicy ons wél af
	 * (`/ontkoppeld`), dus dit is de ontbrekende helft van hetzelfde paar.
	 *
	 * Het geheim is hier tegelijk het bewijs: alleen deze site kent het, dus
	 * Optimicy hoeft er geen sessie bij te hebben. Aanroepen dus vóór
	 * `vergeet()`, anders is er niets meer om je mee te legitimeren.
	 *
	 * Best-effort en met een korte tijdslimiet: is Optimicy onbereikbaar,
	 * dan gaat het losmaken hier gewoon door. De klant heeft erom gevraagd,
	 * en een site die het geheim weggooit is hoe dan ook los.
	 */
	public static function meld_los(): void {
		$geheim = self::geheim();
		if ( '' === $geheim ) {
			return;
		}

		wp_remote_post(
			self::app_url() . '/api/koppelingen/wordpress/losgemaakt',
			array(
				'timeout' => 8,
				'headers' => array(
					'Content-Type'         => 'application/json',
					Optimicy_Rest::HEADER  => $geheim,
				),
				'body'    => wp_json_encode( array( 'site' => home_url() ) ),
			)
		);
	}

	/** De basis van onze REST-namespace op deze site. */
	public static function rest_basis(): string {
		return rtrim( rest_url( 'optimicy/v1' ), '/' );
	}

	/** De pagina waar de klant weer moet uitkomen. */
	public static function terug_url(): string {
		return admin_url( 'options-general.php?page=optimicy' );
	}

	/** Optimicy's basis-URL, zonder slash aan het eind. */
	public static function app_url(): string {
		return rtrim( OPTIMICY_APP_URL, '/' );
	}

	/**
	 * Stap 1 en 2 van het koppelen: aanmelden bij Optimicy en de URL
	 * teruggeven waar de klant heen moet.
	 *
	 * `$project` en `$retour` zijn alleen gevuld als het koppelen in
	 * Optimicy begon: dan gaf Optimicy ze mee in de link naar dit
	 * beheerscherm en sturen we ze onveranderd terug, zodat de klant daar
	 * zijn project niet nog eens hoeft te kiezen en daarna weer uitkomt waar
	 * hij begon. Het zijn aanwijzingen, geen sleutels — Optimicy controleert
	 * ze opnieuw tegen de ingelogde gebruiker.
	 *
	 * Geeft een WP_Error terug met een boodschap die aan de klant getoond
	 * mag worden — dit is de plek waar de meeste dingen misgaan (site niet
	 * bereikbaar, Optimicy plat, verkeerde app-URL), dus die boodschappen
	 * moeten bruikbaar zijn.
	 */
	public static function meld_aan( string $project = '', string $retour = '' ) {
		$geheim = self::vernieuw_geheim();

		$lichaam = array(
			'site'   => home_url(),
			'rest'   => self::rest_basis(),
			'geheim' => $geheim,
			'terug'  => self::terug_url(),
		);
		if ( '' !== $project ) {
			$lichaam['project'] = $project;
		}
		if ( '' !== $retour ) {
			$lichaam['retour'] = $retour;
		}

		$antwoord = wp_remote_post(
			self::app_url() . '/api/koppelingen/wordpress/aanmelden',
			array(
				'timeout' => 15,
				'headers' => array( 'Content-Type' => 'application/json' ),
				'body'    => wp_json_encode( $lichaam ),
			)
		);

		if ( is_wp_error( $antwoord ) ) {
			return new WP_Error(
				'optimicy_onbereikbaar',
				sprintf(
					/* translators: %s: error message of the HTTP request */
					__( 'Optimicy cannot be reached from this server (%s). Check that the site is allowed to make outgoing requests.', 'optimicy' ),
					$antwoord->get_error_message()
				)
			);
		}

		$code_http = wp_remote_retrieve_response_code( $antwoord );
		$data      = json_decode( wp_remote_retrieve_body( $antwoord ), true );

		if ( 200 !== $code_http || ! is_array( $data ) || empty( $data['code'] ) ) {
			$fout = is_array( $data ) && ! empty( $data['fout'] ) ? $data['fout'] : __( 'unknown error', 'optimicy' );
			return new WP_Error(
				'optimicy_aanmelden_mislukt',
				sprintf(
					/* translators: 1: HTTP status, 2: error message from Optimicy */
					__( 'Optimicy refused the registration (%1$d: %2$s).', 'optimicy' ),
					$code_http,
					$fout
				)
			);
		}

		return self::app_url() . '/wordpress/koppelen?code=' . rawurlencode( $data['code'] );
	}
}
