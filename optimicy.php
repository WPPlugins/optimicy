<?php
/**
 * Plugin Name:       Optimicy
 * Plugin URI:        https://optimicy.com
 * Description:       Connects this site to Optimicy: reads pages, posts and their SEO fields, and writes optimised texts back.
 * Version: 0.6.0
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Optimicy
 * License:           GPL-2.0-or-later
 * Text Domain:       optimicy
 * Domain Path:       /languages
 *
 * ---------------------------------------------------------------------
 * Hoe de koppeling werkt
 * ---------------------------------------------------------------------
 * De klant klikt één keer op Koppelen. Wat er dan gebeurt:
 *
 *   1. Deze plugin maakt een geheim van 64 hex-tekens en bewaart het.
 *   2. Hij meldt zich server-naar-server aan bij Optimicy en stuurt dat
 *      geheim mee. Het gaat dus nooit door de browser van de klant.
 *   3. Optimicy geeft een kortlevende code terug; wij sturen de browser
 *      daarheen. De klant kiest daar zijn project.
 *   4. Optimicy belt deze site terug op /wp-json/optimicy/v1/ping met het
 *      geheim. Klopt dat, dan is bewezen dat de aanmelding echt van deze
 *      site kwam — dat is onze vervanger van Shopify's OAuth-dans. Houdt
 *      een firewall die aanroep tegen, dan vraagt Optimicy een gewone
 *      pagina op met `?optimicy_bewijs=<nonce>` en antwoorden wij met een
 *      handtekening (zie `Optimicy_Koppeling::beantwoord_bewijs()`).
 *   5. De klant komt terug in wp-admin.
 *
 * Het werk daarna gaat langs twee wegen, allebei met datzelfde geheim.
 * Optimicy belt deze site rechtstreeks (meteen klaar); lukt dat niet, dan
 * zet het een opdracht klaar en haalt deze site die zelf op, uitgaand, elke
 * vijf minuten (`Optimicy_Contact`). Wordfence en consorten houden het
 * eerste soms tegen, het tweede vrijwel nooit.
 */

defined( 'ABSPATH' ) || exit;

define( 'OPTIMICY_VERSIE', '0.6.0' );
define( 'OPTIMICY_BESTAND', __FILE__ );
define( 'OPTIMICY_PAD', plugin_dir_path( __FILE__ ) );

/**
 * Waar Optimicy draait. Te overschrijven in wp-config.php voor een
 * testomgeving:
 *
 *     define( 'OPTIMICY_APP_URL', 'https://mijn-tunnel.example/' );
 */
if ( ! defined( 'OPTIMICY_APP_URL' ) ) {
	define( 'OPTIMICY_APP_URL', 'https://app.optimicy.com' );
}

/** Optienamen — op één plek zodat verwijderen compleet blijft. */
const OPTIMICY_OPT_GEHEIM     = 'optimicy_geheim';
const OPTIMICY_OPT_KOPPELING  = 'optimicy_koppeling';
const OPTIMICY_OPT_CONTACT    = 'optimicy_contact';
const OPTIMICY_OPT_TE_MELDEN  = 'optimicy_te_melden';

require_once OPTIMICY_PAD . 'includes/class-optimicy-seo.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-planning.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-artikel.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-schrijfvoorstel.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-koppeling.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-rest.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-contact.php';
require_once OPTIMICY_PAD . 'includes/class-optimicy-instellingen.php';

add_action(
	'plugins_loaded',
	static function () {
		/* Eerst: het paginabewijs antwoordt vóór het thema en stopt dan. */
		Optimicy_Koppeling::beantwoord_bewijs();
		Optimicy_Rest::start();
		Optimicy_Contact::start();
		Optimicy_Planning::start();
		if ( is_admin() ) {
			Optimicy_Instellingen::start();
		}
	}
);

/**
 * Bij deactiveren laten we het geheim staan: de klant zet de plugin vaak
 * even uit om iets te proberen, en dan is het vervelend als de koppeling
 * weg is. Bij verwijderen ruimt uninstall.php alles op.
 */
register_deactivation_hook(
	__FILE__,
	static function () {
		/* Het geheim blijft, het contact niet: een uitgezette plugin hoort
		 * niet elke vijf minuten bij Optimicy aan te kloppen. Bij weer
		 * aanzetten plant `Optimicy_Contact::plan()` het vanzelf opnieuw in. */
		Optimicy_Contact::stop();
	}
);
