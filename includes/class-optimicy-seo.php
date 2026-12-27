<?php
/**
 * Waar staan de SEO-titel en de meta-omschrijving op deze site?
 *
 * WordPress heeft daar zelf geen veld voor; in de praktijk beheert een
 * SEO-plugin het als postmeta. Welke dat is verschilt per site, dus dit is
 * bewust een uitwisselbaar stuk: een *bron* met vier methodes. Optimicy
 * praat met deze klasse en hoeft niet te weten wat eronder ligt.
 *
 * ---------------------------------------------------------------------
 * Waarom een adapter en niet gewoon een lijstje sleutels
 * ---------------------------------------------------------------------
 * Voor TamRank staat nog open of Optimicy op termijn via de agent-API van
 * TamRank Pro werkt (PAT's, dry-run, audit, rollback) in plaats van
 * rechtstreeks via postmeta. Dat besluit hangt aan een overleg, niet aan
 * code. Met deze opzet is het antwoord straks een extra bron-klasse en
 * geen verbouwing: `Optimicy_Seo_Bron_TamRank_Api` ernaast zetten, hem
 * voorrang geven in `bronnen()`, klaar.
 *
 * Tot die tijd schrijft de plugin gewoon de postmeta van TamRank, en
 * daarvoor is géén PAT en géén Pro nodig — deze code draait ín WordPress
 * en heeft zijn eigen authenticatie via het gedeelde geheim.
 */

defined( 'ABSPATH' ) || exit;

/**
 * Eén plek waar SEO-velden vandaan komen en heen gaan.
 */
interface Optimicy_Seo_Bron {

	/** Korte sleutel: 'tamrank', 'yoast', 'rankmath'. */
	public function naam(): string;

	/** Draait deze SEO-plugin hier? */
	public function actief(): bool;

	/**
	 * Huidige waarden.
	 *
	 * @return array{titel:?string,beschrijving:?string}
	 */
	public function lees( int $post_id ): array;

	/**
	 * Nieuwe waarden wegschrijven. `null` = dit veld niet aanraken.
	 *
	 * Geeft de vórige waarden terug, zodat de aanroeper een journaal kan
	 * bijhouden en het terugschrijven omkeerbaar blijft.
	 *
	 * @return array{titel:?string,beschrijving:?string}
	 */
	public function schrijf( int $post_id, ?string $titel, ?string $beschrijving ): array;
}

/**
 * Basis voor elke bron die het simpelweg als postmeta bewaart — en dat doen
 * ze alle drie. Een bron die het anders doet (een API, bijvoorbeeld)
 * implementeert de interface rechtstreeks.
 */
abstract class Optimicy_Seo_Bron_Meta implements Optimicy_Seo_Bron {

	/** @return array{titel:string,beschrijving:string} de postmeta-sleutels */
	abstract protected function sleutels(): array;

	public function lees( int $post_id ): array {
		$s = $this->sleutels();
		return array(
			'titel'        => $this->meta( $post_id, $s['titel'] ),
			'beschrijving' => $this->meta( $post_id, $s['beschrijving'] ),
		);
	}

	public function schrijf( int $post_id, ?string $titel, ?string $beschrijving ): array {
		$s      = $this->sleutels();
		$vorige = $this->lees( $post_id );

		if ( null !== $titel ) {
			update_post_meta( $post_id, $s['titel'], sanitize_text_field( $titel ) );
		}
		if ( null !== $beschrijving ) {
			update_post_meta( $post_id, $s['beschrijving'], sanitize_text_field( $beschrijving ) );
		}

		return $vorige;
	}

	/** Lege postmeta telt als "niet ingesteld", niet als lege titel. */
	private function meta( int $post_id, string $sleutel ): ?string {
		$w = get_post_meta( $post_id, $sleutel, true );
		return ( is_string( $w ) && '' !== $w ) ? $w : null;
	}
}

/**
 * TamRank SEO.
 *
 * Dezelfde sleutels die TamRank's eigen migrators vanuit Yoast en Rank Math
 * vullen, dus wat wij schrijven is precies wat TamRank zelf zou schrijven.
 */
class Optimicy_Seo_Bron_TamRank extends Optimicy_Seo_Bron_Meta {

	public function naam(): string {
		return 'tamrank';
	}

	public function actief(): bool {
		return defined( 'TAM_RANK_VERSION' );
	}

	protected function sleutels(): array {
		return array(
			'titel'        => '_tam_rank_meta_title',
			'beschrijving' => '_tam_rank_meta_description',
		);
	}
}

/** Yoast SEO. */
class Optimicy_Seo_Bron_Yoast extends Optimicy_Seo_Bron_Meta {

	public function naam(): string {
		return 'yoast';
	}

	public function actief(): bool {
		return defined( 'WPSEO_VERSION' ) || class_exists( 'WPSEO_Options' );
	}

	protected function sleutels(): array {
		return array(
			'titel'        => '_yoast_wpseo_title',
			'beschrijving' => '_yoast_wpseo_metadesc',
		);
	}
}

/** Rank Math. */
class Optimicy_Seo_Bron_RankMath extends Optimicy_Seo_Bron_Meta {

	public function naam(): string {
		return 'rankmath';
	}

	public function actief(): bool {
		return defined( 'RANK_MATH_VERSION' ) || class_exists( 'RankMath' );
	}

	protected function sleutels(): array {
		return array(
			'titel'        => 'rank_math_title',
			'beschrijving' => 'rank_math_description',
		);
	}
}

/**
 * De registratie: wie is er en wie wint.
 */
class Optimicy_Seo {

	/**
	 * Alle bekende bronnen, op volgorde van voorrang.
	 *
	 * TamRank eerst. Niet uit voorkeur maar omdat een site die TamRank
	 * draait zijn meta's dáár beheert; naar Yoast schrijven zou dan niets
	 * zichtbaars doen.
	 *
	 * @return Optimicy_Seo_Bron[]
	 */
	public static function bronnen(): array {
		return array(
			new Optimicy_Seo_Bron_TamRank(),
			new Optimicy_Seo_Bron_Yoast(),
			new Optimicy_Seo_Bron_RankMath(),
		);
	}

	/**
	 * De bron waar we naar schrijven, of null als er geen SEO-plugin draait.
	 *
	 * Te overschrijven wanneer de voorrang op een site niet klopt:
	 *
	 *     add_filter( 'optimicy_seo_bron', fn() => 'yoast' );
	 */
	public static function actieve_bron(): ?Optimicy_Seo_Bron {
		$bronnen = self::bronnen();

		/** @var string|null $gekozen */
		$gekozen = apply_filters( 'optimicy_seo_bron', null );
		if ( is_string( $gekozen ) && '' !== $gekozen ) {
			foreach ( $bronnen as $bron ) {
				if ( $bron->naam() === $gekozen && $bron->actief() ) {
					return $bron;
				}
			}
		}

		foreach ( $bronnen as $bron ) {
			if ( $bron->actief() ) {
				return $bron;
			}
		}
		return null;
	}

	/** Naam van de actieve bron, of 'geen'. */
	public static function actieve_plugin(): string {
		$bron = self::actieve_bron();
		return $bron ? $bron->naam() : 'geen';
	}

	/**
	 * Álle SEO-plugins die hier draaien, niet alleen de winnende.
	 *
	 * Optimicy toont dit, want twee actieve SEO-plugins is een echt
	 * probleem op een site: ze zetten allebei meta-tags in de <head> en de
	 * eigenaar ziet dan niet welke wint. Dat willen we kunnen melden in
	 * plaats van er stilzwijgend één te kiezen.
	 *
	 * @return string[]
	 */
	public static function gevonden(): array {
		$namen = array();
		foreach ( self::bronnen() as $bron ) {
			if ( $bron->actief() ) {
				$namen[] = $bron->naam();
			}
		}
		return $namen;
	}
}
