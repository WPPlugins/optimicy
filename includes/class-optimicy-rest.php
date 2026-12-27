<?php
/**
 * De endpoints die Optimicy aanroept, onder /wp-json/optimicy/v1/.
 *
 * Alles hier is afgeschermd met het gedeelde geheim uit de koppeling. Er
 * hangt bewust géén WordPress-inlog aan: Optimicy is een server, niet een
 * gebruiker, en heeft geen account op deze site.
 *
 * De endpoints, in drie groepen:
 *
 *   het koppelen zelf   ping · gekoppeld · ontkoppeld
 *   het werk            inhoud · seo · schrijfbron · schrijfvoorstel
 *   de wekker (0.6.0)   wek: leg nu contact, in plaats van over vijf minuten
 *
 * `wek` draagt geen gegevens en voert zelf niets uit: het start het gewone
 * contact (`Optimicy_Contact::bijwerken()`), zodat een wijziging in de
 * kalender meteen in WordPress staat. Blokkeert een firewall hem, dan doet
 * het vijf-minutencontact hetzelfde werk.
 *
 * `inhoud` leest, `seo` schrijft. Dat laatste is het enige endpoint dat
 * deze site verandert, dus het geeft van elke wijziging de vórige waarde
 * terug: Optimicy houdt daar een journaal van bij, zodat een verkeerde
 * massa-actie terug te draaien is.
 *
 * Het werk zelf zit in `inhoud_pagina()` en `schrijf_seo()`, los van de
 * REST-laag. Houdt een firewall Optimicy bij deze endpoints weg, dan haalt
 * `Optimicy_Contact` het werk op en voert het uit met precies dezelfde
 * functies; zo kunnen de twee wegen niet uit elkaar groeien.
 */

defined( 'ABSPATH' ) || exit;

class Optimicy_Rest {

	const NAMESPACE = 'optimicy/v1';

	/** De header waarin Optimicy het gedeelde geheim meestuurt. */
	const HEADER = 'X-Optimicy-Geheim';

	/**
	 * Hoeveel items er per aanvraag over de lijn gaan.
	 *
	 * Honderd is geen willekeurig getal: elke post kost twee postmeta-lezingen
	 * en een permalink, en een site op gedeelde hosting moet dat binnen zijn
	 * PHP-tijdslimiet afmaken. Optimicy bladert zelf door.
	 */
	const INHOUD_MAX_PER_PAGINA = 100;

	/** Zelfde rem op de schrijfkant als Shopify heeft: 250 per aanroep. */
	const SEO_MAX_ITEMS = 250;

	public static function start(): void {
		add_action( 'rest_api_init', array( __CLASS__, 'registreer' ) );
	}

	public static function registreer(): void {
		register_rest_route( self::NAMESPACE, '/schrijfbron/(?P<id>\d+)', array( 'methods' => 'GET', 'permission_callback' => array( __CLASS__, 'mag' ), 'callback' => function( $req ) { return Optimicy_Schrijfvoorstel::bron( (int) $req['id'] ); } ) );
		register_rest_route( self::NAMESPACE, '/schrijfvoorstel/(?P<id>\d+)', array( 'methods' => 'POST', 'permission_callback' => array( __CLASS__, 'mag' ), 'callback' => function( $req ) { return Optimicy_Schrijfvoorstel::toepassen( (int) $req['id'], (array) $req->get_json_params() ); } ) );
		register_rest_route(
			self::NAMESPACE,
			'/wek',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'wek' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/ping',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'ping' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/gekoppeld',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'gekoppeld' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
				'args'                => array(
					'project' => array(
						'type'     => 'string',
						'required' => true,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/ontkoppeld',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'ontkoppeld' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/inhoud',
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'inhoud' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
				'args'                => array(
					'soorten'    => array(
						'type'        => 'string',
						'required'    => false,
						'description' => 'Comma-separated post types; empty means all public ones.',
					),
					'pagina'     => array(
						'type'    => 'integer',
						'default' => 1,
					),
					'per_pagina' => array(
						'type'    => 'integer',
						'default' => self::INHOUD_MAX_PER_PAGINA,
					),
				),
			)
		);

		register_rest_route(
			self::NAMESPACE,
			'/seo',
			array(
				'methods'             => 'POST',
				'callback'            => array( __CLASS__, 'seo' ),
				'permission_callback' => array( __CLASS__, 'mag' ),
				'args'                => array(
					'items' => array(
						'type'     => 'array',
						'required' => true,
					),
				),
			)
		);
	}

	/**
	 * Toegangscontrole: kent de aanroeper het geheim?
	 *
	 * `hash_equals` vergelijkt in constante tijd, zodat je er niet teken
	 * voor teken achter kunt komen wat het geheim is. Zonder geheim op deze
	 * site (nog nooit gekoppeld) is er niets te vergelijken en gaat alles
	 * dicht — anders zou een lege string toegang geven.
	 */
	public static function mag( WP_REST_Request $req ) {
		$verwacht = Optimicy_Koppeling::geheim();
		if ( '' === $verwacht ) {
			return new WP_Error(
				'optimicy_niet_gekoppeld',
				__( 'This site is not connected to Optimicy.', 'optimicy' ),
				array( 'status' => 403 )
			);
		}

		$gegeven = (string) $req->get_header( self::HEADER );
		if ( '' === $gegeven || ! hash_equals( $verwacht, $gegeven ) ) {
			return new WP_Error(
				'optimicy_geen_toegang',
				__( 'Invalid or missing Optimicy secret.', 'optimicy' ),
				array( 'status' => 403 )
			);
		}
		return true;
	}

	/* -------------------------------------------------------------- */
	/* Het koppelen                                                    */
	/* -------------------------------------------------------------- */

	/**
	 * Het bewijs én het visitekaartje.
	 *
	 * Dat dit endpoint überhaupt antwoordt is het bewijs dat Optimicy zoekt:
	 * alleen deze site kent dit geheim. Wat erin staat is meteen bruikbaar —
	 * Optimicy bewaart het bij de koppeling en toont het in de instellingen.
	 */
	public static function wek(): WP_REST_Response {
		$uitkomst = Optimicy_Contact::bijwerken( Optimicy_Contact::BUDGET_WEK );
		return new WP_REST_Response(
			array(
				'gelukt' => true === $uitkomst,
				'fout'   => is_wp_error( $uitkomst ) ? $uitkomst->get_error_code() : null,
			),
			200
		);
	}

	public static function ping(): WP_REST_Response {
		return new WP_REST_Response( self::visitekaartje(), 200 );
	}

	/**
	 * Wat deze site over zichzelf vertelt: het antwoord op `/ping`, en
	 * hetzelfde in elk contact dat de plugin zelf legt.
	 */
	public static function visitekaartje(): array {
		return array(
			'optimicy'           => true,
			'siteNaam'           => get_bloginfo( 'name' ) ?: null,
			'wpVersie'           => get_bloginfo( 'version' ) ?: null,
			'pluginVersie'       => OPTIMICY_VERSIE,
			/* Waar we naartoe schrijven. */
			'seoPlugin'          => Optimicy_Seo::actieve_plugin(),
			/* Alles wat we vonden — zijn het er twee, dan vechten ze om
			 * de <head> en dat hoort Optimicy te kunnen melden. */
			'seoPluginsGevonden' => Optimicy_Seo::gevonden(),
		);
	}

	/**
	 * Optimicy meldt dat het koppelen gelukt is, en bij welk project.
	 *
	 * Dit is het sluitstuk: het bewijs liep server-naar-server, dus zonder
	 * dit bericht zou wp-admin blijven zeggen dat er niets gekoppeld is
	 * terwijl alles werkt. Dat het geheim klopt is hier al gecontroleerd,
	 * dus dit kan alleen van Optimicy komen.
	 */
	public static function gekoppeld( WP_REST_Request $req ): WP_REST_Response {
		Optimicy_Koppeling::noteer_gekoppeld( sanitize_text_field( (string) $req->get_param( 'project' ) ) );
		return new WP_REST_Response( array( 'gekoppeld' => true ), 200 );
	}

	/**
	 * Optimicy meldt dat de koppeling daar is losgemaakt.
	 *
	 * We vergeten dan alles, inclusief het geheim — dus dit endpoint sluit
	 * meteen zijn eigen deur. Dat is de bedoeling: opnieuw koppelen gaat via
	 * de knop in wp-admin, met een nieuw geheim.
	 */
	public static function ontkoppeld(): WP_REST_Response {
		Optimicy_Koppeling::vergeet();
		return new WP_REST_Response( array( 'ontkoppeld' => true ), 200 );
	}

	/* -------------------------------------------------------------- */
	/* Het werk                                                        */
	/* -------------------------------------------------------------- */

	/**
	 * Welke soorten inhoud Optimicy te zien krijgt.
	 *
	 * Openbare posttypes, want alleen wat een bezoeker kan opvragen heeft
	 * een SEO-titel nodig. Bijlagen vallen af: een mediabestand heeft geen
	 * meta-omschrijving die iets doet. Een site met eigen posttypes
	 * (`recept`, `vacature`) krijgt die er vanzelf bij, en wie dat niet wil
	 * knijpt het af:
	 *
	 *     add_filter( 'optimicy_soorten', fn( $s ) => array( 'post', 'page' ) );
	 *
	 * @return string[]
	 */
	public static function soorten(): array {
		$namen = get_post_types( array( 'public' => true ), 'names' );
		unset( $namen['attachment'] );

		/** @var string[] $gefilterd */
		$gefilterd = apply_filters( 'optimicy_soorten', array_values( $namen ) );
		return array_values( array_filter( array_map( 'sanitize_key', (array) $gefilterd ) ) );
	}

	/** Enkelvoudig label van een posttype, voor de lijst in Optimicy. */
	private static function soort_naam( string $soort ): string {
		$object = get_post_type_object( $soort );
		return $object && ! empty( $object->labels->singular_name )
			? (string) $object->labels->singular_name
			: $soort;
	}

	/**
	 * Berichten, pagina's en hun SEO-velden — pagina voor pagina.
	 *
	 * Bewust géén artikelinhoud: dit is de catalogus waarop Optimicy zijn
	 * SEO-oordeel bouwt, en die moet ook op een site met duizenden berichten
	 * binnen een normale tijdslimiet over de lijn kunnen. Wat er wél in zit
	 * is alles wat je nodig hebt om te zien wát er mis is: de titel zoals de
	 * bezoeker hem ziet, de SEO-titel en de meta-omschrijving.
	 *
	 * Concepten gaan mee, met hun status erbij en zonder URL — ze staan niet
	 * op internet, maar wie ze straks publiceert wil ze nu al kunnen
	 * voorbereiden.
	 */
	public static function inhoud( WP_REST_Request $req ) {
		$pagina = self::inhoud_pagina(
			(string) $req->get_param( 'soorten' ),
			(int) $req->get_param( 'pagina' ),
			(int) $req->get_param( 'per_pagina' )
		);
		return is_wp_error( $pagina ) ? $pagina : new WP_REST_Response( $pagina, 200 );
	}

	/**
	 * Eén pagina inhoud, voor het endpoint hierboven en voor een
	 * catalogus-opdracht die de plugin zelf aanlevert.
	 *
	 * @param string $soorten_param Kommagescheiden posttypes; leeg = alle openbare.
	 * @return array|WP_Error
	 */
	public static function inhoud_pagina( string $soorten_param, int $pagina, int $per ) {
		$beschikbaar = self::soorten();
		if ( ! $beschikbaar ) {
			return new WP_Error(
				'optimicy_geen_soorten',
				__( 'This site has no public post types.', 'optimicy' ),
				array( 'status' => 409 )
			);
		}

		$gevraagd = array_filter(
			array_map( 'sanitize_key', explode( ',', $soorten_param ) )
		);
		$soorten = $gevraagd ? array_values( array_intersect( $beschikbaar, $gevraagd ) ) : $beschikbaar;
		if ( ! $soorten ) {
			return new WP_Error(
				'optimicy_onbekende_soort',
				__( 'None of the requested post types exist on this site.', 'optimicy' ),
				array( 'status' => 400 )
			);
		}

		$per    = max( 1, min( $per > 0 ? $per : self::INHOUD_MAX_PER_PAGINA, self::INHOUD_MAX_PER_PAGINA ) );
		$pagina = max( 1, $pagina );

		$bron = Optimicy_Seo::actieve_bron();

		/* Op ID sorteren en niet op datum: de volgorde moet stabiel zijn
		 * terwijl Optimicy doorbladert. Wordt er tussendoor iets bewerkt,
		 * dan verspringt een datum-sortering en slaan we items over. */
		$query = new WP_Query(
			array(
				'post_type'              => $soorten,
				'post_status'            => array( 'publish', 'draft', 'pending', 'private', 'future' ),
				'posts_per_page'         => $per,
				'paged'                  => $pagina,
				'orderby'                => 'ID',
				'order'                  => 'ASC',
				'ignore_sticky_posts'    => true,
				'update_post_term_cache' => false,
			)
		);

		$items = array();
		foreach ( $query->posts as $post ) {
			$seo     = $bron ? $bron->lees( $post->ID ) : array(
				'titel'        => null,
				'beschrijving' => null,
			);
			$items[] = array(
				'id'              => $post->ID,
				'soort'           => $post->post_type,
				'soortNaam'       => self::soort_naam( $post->post_type ),
				'titel'           => get_the_title( $post ),
				'slug'            => $post->post_name,
				'status'          => $post->post_status,
				/* Een concept heeft geen adres dat iemand kan bezoeken. */
				'url'             => 'publish' === $post->post_status ? get_permalink( $post ) : null,
				'bijgewerktOp'    => $post->post_modified_gmt ? gmdate( 'c', strtotime( $post->post_modified_gmt . ' UTC' ) ) : null,
				'seoTitel'        => $seo['titel'],
				'seoBeschrijving' => $seo['beschrijving'],
			);
		}

		return array(
			'items'              => $items,
			'pagina'             => $pagina,
			'perPagina'          => $per,
			'totaal'             => (int) $query->found_posts,
			'paginas'            => (int) $query->max_num_pages,
			'soorten'            => $soorten,
			'beschikbareSoorten' => array_map(
				static fn( string $s ): array => array(
					'soort' => $s,
					'naam'  => self::soort_naam( $s ),
				),
				$beschikbaar
			),
			'seoPlugin'          => Optimicy_Seo::actieve_plugin(),
		);
	}

	/**
	 * SEO-titels en meta-omschrijvingen wegschrijven.
	 *
	 * Het enige endpoint dat deze site verandert. Drie dingen houden het
	 * omkeerbaar en voorspelbaar:
	 *
	 *   · `null` laat een veld met rust, `""` maakt het leeg. Zonder dat
	 *     onderscheid zou "alleen de omschrijving bijwerken" de titel wissen.
	 *   · Elke wijziging geeft de vórige waarde terug. Optimicy schrijft die
	 *     in zijn journaal; zonder dat zou dit een onomkeerbare massa-actie
	 *     op de site van een klant zijn.
	 *   · Elk item heeft zijn eigen uitslag. Eén post die niet meer bestaat
	 *     mag de andere 249 niet tegenhouden.
	 *   · Stuurt Optimicy mee wat het verwacht dat er nu staat
	 *     (`verwachtSeoTitel`, `verwachtSeoBeschrijving`), dan schrijft de
	 *     plugin alleen als dat klopt. Heeft de klant het veld intussen zelf
	 *     aangepast, dan blijft zijn tekst staan en krijgt Optimicy de
	 *     huidige waarde terug. Alleen de velden die geschreven worden tellen.
	 */
	public static function seo( WP_REST_Request $req ) {
		$uitkomst = self::schrijf_seo( $req->get_param( 'items' ) );
		return is_wp_error( $uitkomst ) ? $uitkomst : new WP_REST_Response( $uitkomst, 200 );
	}

	/**
	 * Het schrijven zelf, voor het endpoint hierboven en voor een
	 * seo-opdracht die de plugin zelf ophaalt. Zelfde controles, zelfde
	 * uitslagen: de verwachting beschermt ook hier tegen overschrijven wat
	 * de klant intussen aanpaste, en tegen twee keer schrijven.
	 *
	 * @param mixed $items De items zoals Optimicy ze stuurde.
	 * @return array|WP_Error `bron` en `uitslagen`.
	 */
	public static function schrijf_seo( $items ) {
		$bron = Optimicy_Seo::actieve_bron();
		if ( ! $bron ) {
			return new WP_Error(
				'optimicy_geen_seo_plugin',
				__( 'No supported SEO plugin is active on this site, so there is no field to write to.', 'optimicy' ),
				array( 'status' => 409 )
			);
		}

		if ( ! is_array( $items ) || ! $items ) {
			return new WP_Error(
				'optimicy_geen_items',
				__( 'No items received.', 'optimicy' ),
				array( 'status' => 400 )
			);
		}
		if ( count( $items ) > self::SEO_MAX_ITEMS ) {
			return new WP_Error(
				'optimicy_te_veel_items',
				sprintf(
					/* translators: %d: maximum number of items per request */
					__( 'At most %d items per request.', 'optimicy' ),
					self::SEO_MAX_ITEMS
				),
				array( 'status' => 400 )
			);
		}

		$soorten   = self::soorten();
		$uitslagen = array();

		foreach ( $items as $item ) {
			$id     = is_array( $item ) && isset( $item['id'] ) ? (int) $item['id'] : 0;
			$uitslag = array(
				'id'                   => $id,
				'gelukt'               => false,
				'fout'                 => null,
				'vorigeSeoTitel'       => null,
				'vorigeSeoBeschrijving' => null,
				'conflict'             => false,
				'huidigeSeoTitel'      => null,
				'huidigeSeoBeschrijving' => null,
			);

			$post = $id > 0 ? get_post( $id ) : null;
			if ( ! $post ) {
				$uitslag['fout'] = __( 'not found', 'optimicy' );
				$uitslagen[]     = $uitslag;
				continue;
			}

			/* Alleen naar inhoud schrijven die we ook uitleveren. Anders is
			 * dit een schrijfrecht op elke rij in wp_posts: revisies,
			 * menu-items, opgeslagen formulieren van een andere plugin. */
			if ( ! in_array( $post->post_type, $soorten, true ) ) {
				$uitslag['fout'] = __( 'this connection does not expose this type of content', 'optimicy' );
				$uitslagen[]     = $uitslag;
				continue;
			}

			$titel        = self::veld( $item, 'seoTitel' );
			$beschrijving = self::veld( $item, 'seoBeschrijving' );
			if ( null === $titel && null === $beschrijving ) {
				$uitslag['fout'] = __( 'nothing to write', 'optimicy' );
				$uitslagen[]     = $uitslag;
				continue;
			}

			$huidig = $bron->lees( $post->ID );
			if (
				( null !== $titel && ! self::klopt( $item, 'verwachtSeoTitel', $huidig['titel'] ) ) ||
				( null !== $beschrijving && ! self::klopt( $item, 'verwachtSeoBeschrijving', $huidig['beschrijving'] ) )
			) {
				$uitslag['fout']                   = __( 'changed on the site since it was fetched', 'optimicy' );
				$uitslag['conflict']               = true;
				$uitslag['huidigeSeoTitel']        = $huidig['titel'];
				$uitslag['huidigeSeoBeschrijving'] = $huidig['beschrijving'];
				$uitslagen[]                       = $uitslag;
				continue;
			}

			$vorige                            = $bron->schrijf( $post->ID, $titel, $beschrijving );
			$uitslag['gelukt']                 = true;
			$uitslag['vorigeSeoTitel']         = $vorige['titel'];
			$uitslag['vorigeSeoBeschrijving']  = $vorige['beschrijving'];
			/* Wat er nu echt staat: sanitize_text_field kan een tekst licht
			 * aanpassen, en Optimicy moet de volgende keer dít verwachten. */
			$na                                = $bron->lees( $post->ID );
			$uitslag['huidigeSeoTitel']        = $na['titel'];
			$uitslag['huidigeSeoBeschrijving'] = $na['beschrijving'];
			$uitslagen[]                       = $uitslag;
		}

		return array(
			'bron'      => $bron->naam(),
			'uitslagen' => $uitslagen,
		);
	}

	/**
	 * Klopt de verwachting van Optimicy met wat er nu staat?
	 *
	 * Geen verwachting meegestuurd = niet controleren (oudere Optimicy).
	 * Leeg en null betekenen allebei "niet ingesteld", net als bij lezen.
	 */
	private static function klopt( $item, string $sleutel, ?string $huidig ): bool {
		if ( ! is_array( $item ) || ! array_key_exists( $sleutel, $item ) ) {
			return true;
		}
		$verwacht = $item[ $sleutel ];
		if ( null !== $verwacht && ! is_scalar( $verwacht ) ) {
			return false;
		}
		return (string) $verwacht === (string) $huidig;
	}

	/**
	 * Eén veld uit een item: een string (ook een lege, dat betekent wissen)
	 * of null als het veld ontbreekt of expliciet null is.
	 */
	private static function veld( $item, string $sleutel ): ?string {
		if ( ! is_array( $item ) || ! array_key_exists( $sleutel, $item ) || null === $item[ $sleutel ] ) {
			return null;
		}
		return is_scalar( $item[ $sleutel ] ) ? (string) $item[ $sleutel ] : null;
	}
}
