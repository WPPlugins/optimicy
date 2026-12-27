<?php
/**
 * De tweede weg: deze site meldt zich zelf bij Optimicy (vanaf 0.3.0).
 *
 * Tot en met 0.2.2 liep al het werk van Optimicy naar deze site. Dat is
 * binnenkomend verkeer vanaf een Google Cloud-adres naar een REST-route
 * zonder ingelogde gebruiker, en precies dat houden Wordfence, Solid
 * Security, Sucuri en hostingfirewalls tegen. Uitgaand verkeer vanaf deze
 * site laten ze vrijwel altijd door; het aanmelden werkte daarom altijd al.
 *
 * Dus draaien we het om. Optimicy probeert nog steeds eerst rechtstreeks
 * (dat is meteen klaar). Lukt dat niet, dan zet het een opdracht klaar, en
 * die halen wij hier op:
 *
 *   · elke vijf minuten via WP-Cron, zolang er een geheim is;
 *   · bij het openen van Instellingen → Optimicy (kort);
 *   · met de knop "Nu bijwerken".
 *
 * Vanaf 0.6.0 gaat er ook mee wat er in WordPress veranderde aan de datum of
 * status van berichten die Optimicy maakte (`Optimicy_Planning`). Zo'n
 * wijziging gaat meteen weg, aan het eind van dezelfde aanvraag en zonder
 * erop te wachten (`meld_los()`); als terugval staat er een extra contact
 * ingepland. En Optimicy kan ons wekken (`/wek`) als er in de kalender iets
 * veranderde; dan volgt dit contact meteen.
 *
 * Het contact is tegelijk de ping: versies en SEO-plugin gaan mee. Het werk
 * zelf doen we met dezelfde functies als de REST-endpoints
 * (`Optimicy_Rest::inhoud_pagina()` en `::schrijf_seo()`).
 *
 * Per beurt is er een tijdsbudget (standaard 20 seconden): een site op
 * gedeelde hosting heeft vaak 30 seconden PHP-tijd, en een catalogus van
 * duizenden berichten mag best over een paar beurten verdeeld worden.
 * Optimicy onthoudt welke pagina er als volgende moet.
 */

defined( 'ABSPATH' ) || exit;

class Optimicy_Contact {

	/** De WP-Cron-haak, en het eigen interval van vijf minuten. */
	const CRON_HAAK = 'optimicy_contact';
	const INTERVAL  = 'optimicy_vijf_minuten';

	/** Seconden per beurt: vanuit WP-Cron en de knop, en bij het openen van het scherm. */
	const BUDGET        = 20;
	const BUDGET_SCHERM = 8;

	/** Gewekt door Optimicy: die wacht hierop, dus kort. */
	const BUDGET_WEK = 6;

	/** Hoe lang een beurt een andere buitensluit; ruim boven het budget. */
	const SLOT_SECONDEN = 60;

	/** Een uitslag die we niet kwijt konden, bewaren we hooguit zo lang. */
	const MELDING_BEWAAR = DAY_IN_SECONDS;

	public static function start(): void {
		add_filter( 'cron_schedules', array( __CLASS__, 'interval' ) );
		add_action( self::CRON_HAAK, array( __CLASS__, 'cron' ) );
		add_action( Optimicy_Planning::CRON_NU, array( __CLASS__, 'cron' ) );
		/* Bij elke paginaweergave nagaan of het contact ingepland staat. De
		 * activatiehook draait niet bij een update van de plugin, dus een
		 * site die van 0.2.2 bijwerkt zou anders nooit contact leggen. */
		add_action( 'init', array( __CLASS__, 'plan' ) );
	}

	/** @param array $schemas */
	public static function interval( $schemas ): array {
		$schemas                   = is_array( $schemas ) ? $schemas : array();
		$schemas[ self::INTERVAL ] = array(
			'interval' => 5 * MINUTE_IN_SECONDS,
			'display'  => __( 'Every five minutes (Optimicy)', 'optimicy' ),
		);
		return $schemas;
	}

	/**
	 * Zelfherstellend inplannen: met een geheim hoort het contact er te
	 * staan, zonder niet. Goedkoop genoeg voor elke aanvraag, want
	 * `wp_next_scheduled` leest alleen de al geladen cron-optie.
	 */
	public static function plan(): void {
		$gepland = wp_next_scheduled( self::CRON_HAAK );
		if ( '' !== Optimicy_Koppeling::geheim() ) {
			if ( ! $gepland ) {
				wp_schedule_event( time() + MINUTE_IN_SECONDS, self::INTERVAL, self::CRON_HAAK );
			}
		} elseif ( $gepland ) {
			self::stop();
		}
	}

	/** Bij deactiveren, ontkoppelen en verwijderen. */
	public static function stop(): void {
		wp_clear_scheduled_hook( self::CRON_HAAK );
		wp_clear_scheduled_hook( Optimicy_Planning::CRON_NU );
	}

	public static function cron(): void {
		self::bijwerken( self::BUDGET );
	}

	/**
	 * Wat we van het laatste contact weten, voor het beheerscherm.
	 *
	 * @return array{op?:string,gelukt?:bool,fout?:string|null,verbinding?:string|null,opdrachten?:int}
	 */
	public static function laatste(): array {
		$c = get_option( OPTIMICY_OPT_CONTACT, array() );
		return is_array( $c ) ? $c : array();
	}

	/**
	 * Eén beurt: contact leggen en uitvoeren wat er klaarligt, zolang het
	 * budget het toelaat.
	 *
	 * @return true|WP_Error Een fout met een boodschap die de klant mag zien.
	 */
	public static function bijwerken( int $budget ) {
		if ( '' === Optimicy_Koppeling::geheim() ) {
			return new WP_Error( 'optimicy_geen_geheim', __( 'This site is not connected to Optimicy.', 'optimicy' ) );
		}
		if ( ! self::pak_slot() ) {
			return new WP_Error( 'optimicy_bezig', __( 'A sync with Optimicy is already running. Please try again in a minute.', 'optimicy' ) );
		}

		try {
			$deadline = microtime( true ) + $budget;
			$antwoord = self::stuur(
				'/contact',
				array( 'site' => home_url() ) + Optimicy_Rest::visitekaartje() + array( 'wijzigingen' => Optimicy_Planning::te_melden() ),
				min( 8, $budget )
			);

			if ( is_wp_error( $antwoord ) ) {
				return self::noteer_fout(
					sprintf(
						/* translators: %s: error message of the HTTP request */
						__( 'Optimicy cannot be reached from this server (%s).', 'optimicy' ),
						$antwoord->get_error_message()
					)
				);
			}
			if ( 200 !== $antwoord['code'] || ! is_array( $antwoord['data'] ) ) {
				return self::noteer_fout(
					sprintf(
						/* translators: %d: HTTP status */
						__( 'Optimicy responded with status %d.', 'optimicy' ),
						$antwoord['code']
					)
				);
			}

			$data = $antwoord['data'];

			/* Optimicy kent ons (niet meer): losgemaakt aan die kant, of nooit
			 * afgemaakt. Dachten wij gekoppeld te zijn, dan vergeten we het;
			 * zitten we nog in de aanmeldfase, dan wachten we gewoon af. */
			if ( empty( $data['gekoppeld'] ) ) {
				if ( Optimicy_Koppeling::is_gekoppeld() ) {
					Optimicy_Koppeling::vergeet();
					return new WP_Error( 'optimicy_losgemaakt', __( 'Optimicy no longer recognises this connection. Please connect the site again.', 'optimicy' ) );
				}
				self::noteer( true, null, null, 0 );
				return true;
			}

			/* Het koppelen kan langs het paginabewijs gegaan zijn, en dan
			 * hoorden we het hier voor het eerst. */
			$project = isset( $data['project'] ) && is_string( $data['project'] ) ? sanitize_text_field( $data['project'] ) : '';
			$status  = Optimicy_Koppeling::status();
			if ( ! Optimicy_Koppeling::is_gekoppeld() || ( $status['project'] ?? '' ) !== $project ) {
				Optimicy_Koppeling::noteer_gekoppeld( $project );
			}

			/* Wat Optimicy van onze wijzigingen ontving, hoeft niet nog eens.
			 * Een oudere Optimicy bevestigt niets; dan blijven ze een week staan. */
			Optimicy_Planning::bevestig( $data['wijzigingenOntvangen'] ?? null );

			$opdrachten = isset( $data['opdrachten'] ) && is_array( $data['opdrachten'] ) ? $data['opdrachten'] : array();
			$verbinding = isset( $data['verbinding'] ) && is_string( $data['verbinding'] ) ? $data['verbinding'] : null;
			self::noteer( true, null, $verbinding, count( $opdrachten ) );

			/* Eerst wat er nog gemeld moest worden, dan het nieuwe werk. Wat
			 * in de achterstand stond is al uitgevoerd, ook als Optimicy het
			 * in dit antwoord nog als open meestuurde (onze melding kwam pas
			 * daarna aan): dat slaan we over. */
			$al_gedaan = self::meld_achterstand( $deadline );
			self::voer_uit( $opdrachten, $deadline, $al_gedaan );
			/* WordPress zet geplande berichten live via WP-Cron; op een stille
			 * site kan dat te laat gebeuren ("missed schedule"). Wat van ons
			 * daardoor bleef liggen, zetten we nu alsnog live. Pas ná de
			 * opdrachten: trok de gebruiker het in de kalender net in, of
			 * verzette hij het, dan gaat dat voor. */
			Optimicy_Planning::haal_gemist_in();
			return true;
		} finally {
			self::geef_slot();
		}
	}

	/* -------------------------------------------------------------- */
	/* Opdrachten                                                      */
	/* -------------------------------------------------------------- */

	/** @param string[] $overslaan Opdrachten die al uitgevoerd zijn. */
	private static function voer_uit( array $opdrachten, float $deadline, array $overslaan ): void {
		foreach ( $opdrachten as $o ) {
			if ( microtime( true ) >= $deadline ) {
				return;
			}
			if ( ! is_array( $o ) || empty( $o['id'] ) || ! is_string( $o['id'] ) || in_array( $o['id'], $overslaan, true ) ) {
				continue;
			}
			if ( 'seo' === ( $o['soort'] ?? '' ) ) {
				self::seo_opdracht( $o, $deadline );
			} elseif ( 'artikel' === ( $o['soort'] ?? '' ) ) {
				$uit = Optimicy_Artikel::ontvang( is_array( $o['artikel'] ?? null ) ? $o['artikel'] : array(), is_array( $o['planning'] ?? null ) ? $o['planning'] : null );
				if ( is_wp_error( $uit ) && 'optimicy_artikel_bezig' === $uit->get_error_code() ) continue;
				$melding = ( is_wp_error( $uit ) ? array( 'fout' => $uit->get_error_message() ) : array( 'artikel' => $uit ) ) + self::versie_van( $o );
				self::bewaar_melding( $o['id'], $melding );
				self::meld( $o['id'], $melding, self::resterend( $deadline ) );
			} elseif ( 'planning' === ( $o['soort'] ?? '' ) ) {
				/* Een nieuwe publicatiedatum uit de kalender. Wordt het bericht
				 * net bewerkt, dan de volgende beurt opnieuw. */
				$uit = Optimicy_Planning::verzet( $o['planning'] ?? null );
				if ( is_wp_error( $uit ) && 'optimicy_planning_bezig' === $uit->get_error_code() ) continue;
				$melding = ( is_wp_error( $uit ) ? array( 'fout' => $uit->get_error_message() ) : array( 'planning' => $uit ) ) + self::versie_van( $o );
				self::bewaar_melding( $o['id'], $melding );
				self::meld( $o['id'], $melding, self::resterend( $deadline ) );
			} elseif ( 'catalogus' === ( $o['soort'] ?? '' ) ) {
				self::catalogus_opdracht( $o, $deadline );
			}
		}
	}

	/**
	 * Welke planningsversie we uitvoerden. Optimicy sluit de opdracht alleen
	 * als dat de versie is die er nu staat; kwam er intussen een nieuwere bij,
	 * dan krijgen we die bij het volgende contact.
	 */
	private static function versie_van( array $o ): array {
		if ( ! is_array( $o['planning'] ?? null ) ) {
			return array();
		}
		$v = $o['planning']['gewijzigdOp'] ?? null;
		return array( 'planningVersie' => is_string( $v ) ? $v : null );
	}

	/**
	 * SEO-velden schrijven, met dezelfde functie als het `/seo`-endpoint.
	 *
	 * De uitslag gaat eerst in een optie en dan pas naar Optimicy. Raakt de
	 * melding onderweg zoek, dan sturen we hem de volgende beurt opnieuw en
	 * schrijven we niet nog een keer: de vorige waarden die het journaal
	 * nodig heeft staan alleen in deze eerste uitslag.
	 */
	private static function seo_opdracht( array $o, float $deadline ): void {
		$id = $o['id'];
		if ( isset( self::achterstand()[ $id ] ) ) {
			return;
		}

		$uitkomst = Optimicy_Rest::schrijf_seo( isset( $o['items'] ) ? $o['items'] : array() );
		$melding  = is_wp_error( $uitkomst )
			? array( 'fout' => $uitkomst->get_error_message() )
			: array(
				'bron'      => $uitkomst['bron'],
				'uitslagen' => $uitkomst['uitslagen'],
			);
		self::bewaar_melding( $id, $melding );
		self::meld( $id, $melding, self::resterend( $deadline ) );
	}

	/**
	 * De inhoud pagina voor pagina aanleveren, met dezelfde functie als het
	 * `/inhoud`-endpoint, tot het budget op is of Optimicy zegt dat het klaar
	 * is. Optimicy zegt ook bij welke pagina we verder moeten; niet af is
	 * dus geen probleem, dan gaat de volgende beurt verder.
	 */
	private static function catalogus_opdracht( array $o, float $deadline ): void {
		$pagina = max( 1, (int) ( $o['volgendePagina'] ?? 1 ) );
		$per    = (int) ( $o['perPagina'] ?? Optimicy_Rest::INHOUD_MAX_PER_PAGINA );

		while ( microtime( true ) < $deadline ) {
			$inhoud = Optimicy_Rest::inhoud_pagina( '', $pagina, $per );
			if ( is_wp_error( $inhoud ) ) {
				$melding = array( 'fout' => $inhoud->get_error_message() );
				self::bewaar_melding( $o['id'], $melding );
				self::meld( $o['id'], $melding, self::resterend( $deadline ) );
				return;
			}

			$antwoord = self::stuur(
				'/inhoud',
				array(
					'site'     => home_url(),
					'opdracht' => $o['id'],
				) + $inhoud,
				self::resterend( $deadline )
			);
			if ( is_wp_error( $antwoord ) || ! is_array( $antwoord['data'] ) ) {
				return;
			}
			if ( ! empty( $antwoord['data']['klaar'] ) ) {
				return;
			}
			/* 200 = volgende pagina, 409 = er ontbrak er een en Optimicy zegt
			 * welke. Al het andere: stoppen, de volgende beurt ziet verder. */
			if ( ! in_array( $antwoord['code'], array( 200, 409 ), true ) || ! isset( $antwoord['data']['volgendePagina'] ) ) {
				return;
			}
			$pagina = max( 1, (int) $antwoord['data']['volgendePagina'] );
		}
	}

	/* -------------------------------------------------------------- */
	/* Uitslagen die nog naar Optimicy moeten                          */
	/* -------------------------------------------------------------- */

	/** @return array<string,array{op:int,melding:array}> */
	private static function achterstand(): array {
		$a = get_option( OPTIMICY_OPT_TE_MELDEN, array() );
		return is_array( $a ) ? $a : array();
	}

	private static function bewaar_melding( string $id, array $melding ): void {
		$a        = self::achterstand();
		$a[ $id ] = array(
			'op'      => time(),
			'melding' => $melding,
		);
		update_option( OPTIMICY_OPT_TE_MELDEN, $a, false );
	}

	private static function vergeet_melding( string $id ): void {
		$a = self::achterstand();
		unset( $a[ $id ] );
		update_option( OPTIMICY_OPT_TE_MELDEN, $a, false );
	}

	/**
	 * Eén uitslag naar Optimicy. Weg uit de achterstand zodra Optimicy hem
	 * heeft of zegt dat hij er niets mee kan (een 4xx: onbekende of al
	 * afgesloten opdracht). Bij geen verbinding, 429 of een serverfout
	 * blijft hij staan voor de volgende beurt.
	 */
	private static function meld( string $id, array $melding, int $timeout ): void {
		$antwoord = self::stuur(
			'/uitslag',
			array(
				'site'     => home_url(),
				'opdracht' => $id,
			) + $melding,
			$timeout
		);
		if ( is_wp_error( $antwoord ) || 429 === $antwoord['code'] || $antwoord['code'] >= 500 ) {
			return;
		}
		self::vergeet_melding( $id );
	}

	/**
	 * Alles uit de achterstand nog eens melden.
	 *
	 * @return string[] De opdrachten die in de achterstand stonden.
	 */
	private static function meld_achterstand( float $deadline ): array {
		$achterstand = self::achterstand();
		foreach ( $achterstand as $id => $regel ) {
			if ( microtime( true ) >= $deadline ) {
				break;
			}
			if ( ! is_array( $regel ) || ( (int) ( $regel['op'] ?? 0 ) ) < time() - self::MELDING_BEWAAR ) {
				self::vergeet_melding( (string) $id );
				continue;
			}
			self::meld( (string) $id, (array) $regel['melding'], self::resterend( $deadline ) );
		}
		return array_map( 'strval', array_keys( $achterstand ) );
	}

	/* -------------------------------------------------------------- */
	/* Hulpjes                                                         */
	/* -------------------------------------------------------------- */

	/**
	 * Een POST naar Optimicy met het geheim als legitimatie, net als
	 * `meld_los()`. Het geheim gaat alleen in de header mee, nooit in de
	 * body of een URL.
	 *
	 * @return array{code:int,data:mixed}|WP_Error
	 */
	private static function stuur( string $pad, array $lichaam, int $timeout ) {
		$antwoord = wp_remote_post(
			Optimicy_Koppeling::app_url() . '/api/koppelingen/wordpress' . $pad,
			array(
				'timeout' => max( 2, $timeout ),
				'headers' => array(
					'Content-Type'        => 'application/json',
					Optimicy_Rest::HEADER => Optimicy_Koppeling::geheim(),
				),
				'body'    => wp_json_encode( $lichaam ),
			)
		);
		if ( is_wp_error( $antwoord ) ) {
			return $antwoord;
		}
		return array(
			'code' => (int) wp_remote_retrieve_response_code( $antwoord ),
			'data' => json_decode( wp_remote_retrieve_body( $antwoord ), true ),
		);
	}

	/**
	 * Een wijziging meteen melden, zonder te wachten op het antwoord: de
	 * gebruiker die in WordPress opslaat merkt er niets van. Optimicy verwerkt
	 * de melding meteen; de bevestiging komt met het volgende contact (dat
	 * `Optimicy_Planning::noteer()` al heeft ingepland), en een melding die
	 * twee keer aankomt verandert de kalender maar één keer.
	 */
	public static function meld_los(): void {
		if ( '' === Optimicy_Koppeling::geheim() ) {
			return;
		}
		wp_remote_post(
			Optimicy_Koppeling::app_url() . '/api/koppelingen/wordpress/contact',
			array(
				'blocking' => false,
				'timeout'  => 1,
				'headers'  => array(
					'Content-Type'        => 'application/json',
					Optimicy_Rest::HEADER => Optimicy_Koppeling::geheim(),
				),
				'body'     => wp_json_encode( array( 'site' => home_url() ) + Optimicy_Rest::visitekaartje() + array( 'wijzigingen' => Optimicy_Planning::te_melden() ) ),
			)
		);
	}

	/** De tijd die er nog is, als time-out voor de volgende aanvraag (hooguit 15 s). */
	private static function resterend( float $deadline ): int {
		return (int) max( 2, min( 15, floor( $deadline - microtime( true ) ) ) );
	}

	private static function noteer( bool $gelukt, ?string $fout, ?string $verbinding, int $opdrachten ): void {
		update_option(
			OPTIMICY_OPT_CONTACT,
			array(
				'op'         => gmdate( 'c' ),
				'gelukt'     => $gelukt,
				'fout'       => $fout,
				'verbinding' => $verbinding,
				'opdrachten' => $opdrachten,
			),
			false
		);
	}

	private static function noteer_fout( string $fout ): WP_Error {
		$vorige = self::laatste();
		self::noteer( false, $fout, $vorige['verbinding'] ?? null, 0 );
		return new WP_Error( 'optimicy_contact_mislukt', $fout );
	}

	/**
	 * Eén beurt tegelijk: WP-Cron en het beheerscherm kunnen elkaar
	 * kruisen, en twee keer dezelfde opdracht uitvoeren moet niet.
	 * `add_option` faalt als de optie al bestaat, dus dat is ons slot; een
	 * slot van een beurt die halverwege stierf vervalt na een minuut.
	 */
	private static function pak_slot(): bool {
		if ( add_option( 'optimicy_slot', time(), '', false ) ) {
			return true;
		}
		$sinds = (int) get_option( 'optimicy_slot', 0 );
		if ( $sinds < time() - self::SLOT_SECONDEN ) {
			delete_option( 'optimicy_slot' );
			return add_option( 'optimicy_slot', time(), '', false );
		}
		return false;
	}

	private static function geef_slot(): void {
		delete_option( 'optimicy_slot' );
	}
}
