<?php
/**
 * De enige pagina die de klant ziet: Instellingen → Optimicy.
 *
 * Eén knop. Geen sleutels om te plakken, geen velden om in te vullen — dat
 * is het hele punt van de koppeling zoals die is ontworpen. Wat er verder
 * staat is diagnostiek, en die is er voor het geval het níet lukt.
 */

defined( 'ABSPATH' ) || exit;

class Optimicy_Instellingen {

	const PAGINA = 'optimicy';

	public static function start(): void {
		add_action( 'admin_menu', array( __CLASS__, 'menu' ) );
		add_action( 'admin_enqueue_scripts', array( __CLASS__, 'stijl' ) );
		add_action( 'admin_post_optimicy_koppelen', array( __CLASS__, 'koppelen' ) );
		add_action( 'admin_post_optimicy_ontkoppelen', array( __CLASS__, 'ontkoppelen' ) );
		add_action( 'admin_post_optimicy_bijwerken', array( __CLASS__, 'bijwerken' ) );
	}

	public static function menu(): void {
		add_options_page(
			__( 'Optimicy', 'optimicy' ),
			__( 'Optimicy', 'optimicy' ),
			'manage_options',
			self::PAGINA,
			array( __CLASS__, 'toon' )
		);
	}

	/* -------------------------------------------------------------- */
	/* Acties                                                          */
	/* -------------------------------------------------------------- */

	/**
	 * Koppelen: aanmelden bij Optimicy en de klant doorsturen.
	 *
	 * De nonce en de rechtencontrole zijn hier geen formaliteit — zonder
	 * zou een link van buitenaf deze site aan andermans project kunnen
	 * laten aanmelden.
	 */
	public static function koppelen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'optimicy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'optimicy_koppelen' );

		/* Alleen gevuld als het koppelen in Optimicy begon; zie toon(). */
		$project = isset( $_POST['optimicy_start'] ) ? sanitize_key( wp_unslash( $_POST['optimicy_start'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- schoon_retour() laat alleen een eigen pad door.
		$retour  = isset( $_POST['optimicy_retour'] ) ? self::schoon_retour( wp_unslash( $_POST['optimicy_retour'] ) ) : '';

		$doel = Optimicy_Koppeling::meld_aan( $project, $retour );
		if ( is_wp_error( $doel ) ) {
			self::terug_met_fout( $doel->get_error_message() );
		}

		// Naar Optimicy, een externe host: alleen die erbij toestaan.
		add_filter( 'allowed_redirect_hosts', array( __CLASS__, 'sta_optimicy_toe' ) );
		wp_safe_redirect( $doel );
		exit;
	}

	/** De host van Optimicy, voor `wp_safe_redirect()` hierboven. */
	public static function sta_optimicy_toe( array $hosts ): array {
		$host = wp_parse_url( OPTIMICY_APP_URL, PHP_URL_HOST );
		if ( $host ) {
			$hosts[] = $host;
		}
		return $hosts;
	}

	public static function ontkoppelen(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'optimicy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'optimicy_ontkoppelen' );

		/* Eerst afmelden, dán vergeten: het geheim is het bewijs waarmee we
		 * ons bij Optimicy legitimeren, en na `vergeet()` is het weg. */
		Optimicy_Koppeling::meld_los();
		Optimicy_Koppeling::vergeet();
		wp_safe_redirect( add_query_arg( 'optimicy_bericht', 'ontkoppeld', Optimicy_Koppeling::terug_url() ) );
		exit;
	}

	/**
	 * "Nu bijwerken": meteen contact met Optimicy, en uitvoeren wat er
	 * klaarligt, in plaats van te wachten op de volgende cronbeurt. Handig
	 * op een site waar WP-Cron weinig draait omdat er weinig bezoek is.
	 */
	public static function bijwerken(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			wp_die( esc_html__( 'Access denied.', 'optimicy' ), '', array( 'response' => 403 ) );
		}
		check_admin_referer( 'optimicy_bijwerken' );

		$uitkomst = Optimicy_Contact::bijwerken( Optimicy_Contact::BUDGET );
		if ( is_wp_error( $uitkomst ) ) {
			set_transient( 'optimicy_fout_' . get_current_user_id(), $uitkomst->get_error_message(), 60 );
			wp_safe_redirect( add_query_arg( 'optimicy_bericht', 'bijwerken-fout', Optimicy_Koppeling::terug_url() ) );
			exit;
		}
		wp_safe_redirect( add_query_arg( 'optimicy_bericht', 'bijgewerkt', Optimicy_Koppeling::terug_url() ) );
		exit;
	}

	/**
	 * Het terugkeerpad zoals Optimicy het meegaf, of leeg.
	 *
	 * We sturen dit onveranderd terug naar Optimicy, dus het moet een pad
	 * op die app zijn en geen volledige URL: anders is dit een handige plek
	 * om iemand ergens anders heen te sturen. Optimicy controleert het aan
	 * zijn kant nog een keer.
	 */
	private static function schoon_retour( string $waarde ): string {
		$waarde = trim( $waarde );
		if ( '' === $waarde || '/' !== $waarde[0] || 0 === strpos( $waarde, '//' ) ) {
			return '';
		}
		return preg_match( '#^/[A-Za-z0-9\-._~!$&\'()*+,;=:@%/?]*$#', $waarde ) ? $waarde : '';
	}

	private static function terug_met_fout( string $bericht ): void {
		set_transient( 'optimicy_fout_' . get_current_user_id(), $bericht, 60 );
		wp_safe_redirect( add_query_arg( 'optimicy_bericht', 'fout', Optimicy_Koppeling::terug_url() ) );
		exit;
	}

	/* -------------------------------------------------------------- */
	/* Het scherm                                                      */
	/* -------------------------------------------------------------- */

	/**
	 * Onze stijl, en alleen op onze eigen pagina.
	 *
	 * Dit draait in het beheerscherm van iemand anders. Een plugin die de
	 * hele admin herkleurt is een plugin die je uitzet.
	 */
	public static function stijl( string $haak ): void {
		if ( 'settings_page_' . self::PAGINA !== $haak ) {
			return;
		}
		wp_enqueue_style(
			'optimicy-admin',
			plugins_url( 'assets/optimicy-admin.css', OPTIMICY_BESTAND ),
			array(),
			OPTIMICY_VERSIE
		);
	}

	public static function toon(): void {
		if ( ! current_user_can( 'manage_options' ) ) {
			return;
		}

		// phpcs:disable WordPress.Security.NonceVerification.Recommended -- dit scherm leest alleen wat het toont; het koppelen zelf gaat via een formulier met nonce.
		$bericht = isset( $_GET['optimicy_bericht'] ) ? sanitize_key( wp_unslash( $_GET['optimicy_bericht'] ) ) : '';

		/* Wie dit scherm opent wil weten hoe het ervoor staat, dus eerst even
		 * contact: kort, zodat het scherm niet blijft hangen als Optimicy
		 * traag is. Niet als dat net gebeurde (de knop "Nu bijwerken" komt
		 * hier terug), en niet zonder geheim. Dit doet ook wat er klaarligt,
		 * en kan de koppeling laten vervallen als Optimicy hem niet meer
		 * kent; daarom vóór het lezen van de status. */
		$contact = Optimicy_Contact::laatste();
		$recent  = ! empty( $contact['op'] ) && strtotime( $contact['op'] ) > time() - MINUTE_IN_SECONDS;
		/* Wel een geheim maar nog niet gekoppeld: de klant komt waarschijnlijk
		 * net terug van het koppelscherm. Ging het bewijs via de gewone pagina,
		 * dan horen we pas bij dit contact dat het gelukt is; een contact van
		 * vlak daarvoor (nog in de aanmeldfase, of mislukt) zegt daar niets
		 * over. Dan dus altijd even vragen. */
		if ( ! Optimicy_Koppeling::is_gekoppeld() ) {
			$recent = false;
		}
		if ( '' !== Optimicy_Koppeling::geheim() && ! $recent ) {
			Optimicy_Contact::bijwerken( Optimicy_Contact::BUDGET_SCHERM );
			$contact = Optimicy_Contact::laatste();
		}

		$status    = Optimicy_Koppeling::status();
		$gekoppeld = Optimicy_Koppeling::is_gekoppeld();

		/* Kwam de klant hier vanuit Optimicy, dan staat zijn project in de
		 * URL. Er gebeurt daar niets automatisch mee: hij klikt hier zelf op
		 * Verbinden. Zonder die klik zou een link van buitenaf deze site
		 * kunnen laten aanmelden, en dat vernieuwt het geheim — een al
		 * gekoppelde site zou daar zomaar los van raken. */
		$start  = isset( $_GET['optimicy_start'] ) ? sanitize_key( wp_unslash( $_GET['optimicy_start'] ) ) : '';
		// phpcs:ignore WordPress.Security.ValidatedSanitizedInput.InputNotSanitized -- schoon_retour() laat alleen een eigen pad door.
		$retour = isset( $_GET['optimicy_retour'] ) ? self::schoon_retour( wp_unslash( $_GET['optimicy_retour'] ) ) : '';

		// phpcs:enable WordPress.Security.NonceVerification.Recommended

		$seo      = Optimicy_Seo::actieve_plugin();
		$gevonden = Optimicy_Seo::gevonden();
		?>
		<div class="wrap optimicy-wrap">
			<h1><?php esc_html_e( 'Optimicy', 'optimicy' ); ?></h1>

			<img
				class="optimicy-lockup"
				src="<?php echo esc_url( plugins_url( 'assets/optimicy-lockup.svg', OPTIMICY_BESTAND ) ); ?>"
				alt="<?php esc_attr_e( 'Optimicy', 'optimicy' ); ?>"
			>

			<div class="optimicy-kaart">
				<?php if ( 'fout' === $bericht ) : ?>
					<?php $fout = get_transient( 'optimicy_fout_' . get_current_user_id() ); ?>
					<?php delete_transient( 'optimicy_fout_' . get_current_user_id() ); ?>
					<div class="optimicy-melding optimicy-melding--fout">
						<strong><?php esc_html_e( 'Connecting failed.', 'optimicy' ); ?></strong>
						<?php if ( $fout ) : ?>
							<br><span class="optimicy-stil"><?php echo esc_html( $fout ); ?></span>
						<?php endif; ?>
					</div>
				<?php elseif ( 'ontkoppeld' === $bericht ) : ?>
					<div class="optimicy-melding optimicy-melding--goed">
						<?php esc_html_e( 'The connection has been removed.', 'optimicy' ); ?>
					</div>
				<?php elseif ( 'bijgewerkt' === $bericht ) : ?>
					<div class="optimicy-melding optimicy-melding--goed">
						<?php esc_html_e( 'Synced with Optimicy.', 'optimicy' ); ?>
					</div>
				<?php elseif ( 'bijwerken-fout' === $bericht ) : ?>
					<?php $fout = get_transient( 'optimicy_fout_' . get_current_user_id() ); ?>
					<?php delete_transient( 'optimicy_fout_' . get_current_user_id() ); ?>
					<div class="optimicy-melding optimicy-melding--fout">
						<strong><?php esc_html_e( 'Syncing failed.', 'optimicy' ); ?></strong>
						<?php if ( $fout ) : ?>
							<br><span class="optimicy-stil"><?php echo esc_html( $fout ); ?></span>
						<?php endif; ?>
					</div>
				<?php endif; ?>

				<div class="optimicy-eyebrow"><?php esc_html_e( 'Connection', 'optimicy' ); ?></div>

				<?php if ( $gekoppeld ) : ?>
					<h2><?php esc_html_e( 'This site is connected to Optimicy', 'optimicy' ); ?></h2>

					<div class="optimicy-status">
						<span class="optimicy-stip optimicy-stip--aan"></span>
						<?php
						if ( ! empty( $status['project'] ) ) {
							printf(
								/* translators: %s: name of the Optimicy project */
								esc_html__( 'Connected to %s', 'optimicy' ),
								esc_html( $status['project'] )
							);
						} else {
							esc_html_e( 'Connected', 'optimicy' );
						}
						?>
					</div>

					<p><?php esc_html_e( 'Optimicy reads content from this site and writes optimised texts back to it.', 'optimicy' ); ?></p>

					<?php self::toon_contact( $contact ); ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="optimicy_bijwerken">
						<?php wp_nonce_field( 'optimicy_bijwerken' ); ?>
						<button type="submit" class="optimicy-knop optimicy-knop--rand">
							<?php esc_html_e( 'Sync now', 'optimicy' ); ?>
						</button>
					</form>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="optimicy_ontkoppelen">
						<?php wp_nonce_field( 'optimicy_ontkoppelen' ); ?>
						<button type="submit" class="optimicy-knop optimicy-knop--rand">
							<?php esc_html_e( 'Disconnect', 'optimicy' ); ?>
						</button>
					</form>
				<?php else : ?>
					<h2><?php esc_html_e( 'Connect this site to your project', 'optimicy' ); ?></h2>

					<div class="optimicy-status">
						<span class="optimicy-stip"></span>
						<?php esc_html_e( 'Not connected yet', 'optimicy' ); ?>
					</div>

					<p><?php esc_html_e( 'You log in to Optimicy and choose your project. There is nothing to copy or fill in; you do need an existing Optimicy account.', 'optimicy' ); ?></p>
					<p class="optimicy-stil">
						<?php esc_html_e( 'No Optimicy account yet?', 'optimicy' ); ?>
						<a href="https://optimicy.com/pricing" target="_blank" rel="noopener noreferrer"><?php esc_html_e( 'See the plans', 'optimicy' ); ?></a>
					</p>

					<?php if ( '' !== $start ) : ?>
						<div class="optimicy-chip">
							<span class="optimicy-vlek" aria-hidden="true"></span>
							<span>
								<?php
								printf(
									/* translators: %s: name of the Optimicy project */
									esc_html__( 'Optimicy wants to connect this site to %s', 'optimicy' ),
									'<code>' . esc_html( $start ) . '</code>'
								);
								?>
							</span>
						</div>
					<?php endif; ?>

					<form method="post" action="<?php echo esc_url( admin_url( 'admin-post.php' ) ); ?>">
						<input type="hidden" name="action" value="optimicy_koppelen">
						<?php if ( '' !== $start ) : ?>
							<input type="hidden" name="optimicy_start" value="<?php echo esc_attr( $start ); ?>">
						<?php endif; ?>
						<?php if ( '' !== $retour ) : ?>
							<input type="hidden" name="optimicy_retour" value="<?php echo esc_attr( $retour ); ?>">
						<?php endif; ?>
						<?php wp_nonce_field( 'optimicy_koppelen' ); ?>
						<button type="submit" class="optimicy-knop">
							<?php esc_html_e( 'Connect to Optimicy', 'optimicy' ); ?>
						</button>
					</form>
				<?php endif; ?>
			</div>

			<div class="optimicy-kaart">
				<h3><?php esc_html_e( 'Details', 'optimicy' ); ?></h3>
				<p class="optimicy-stil">
					<?php esc_html_e( 'Useful if connecting fails. Optimicy first tries to reach this site directly at the address below; if a security plugin blocks that, the site fetches the work from Optimicy itself.', 'optimicy' ); ?>
				</p>
				<table class="optimicy-gegevens">
					<tbody>
						<tr>
							<th><?php esc_html_e( 'Optimicy', 'optimicy' ); ?></th>
							<td><code><?php echo esc_html( Optimicy_Koppeling::app_url() ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'This site', 'optimicy' ); ?></th>
							<td><code><?php echo esc_html( home_url() ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'REST endpoint', 'optimicy' ); ?></th>
							<td><code><?php echo esc_html( Optimicy_Koppeling::rest_basis() ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'SEO fields', 'optimicy' ); ?></th>
							<td>
								<?php
								if ( 'geen' === $seo ) {
									esc_html_e( 'No SEO plugin found.', 'optimicy' );
									echo '<span class="optimicy-stil">' . esc_html__( 'Without one, Optimicy cannot read or write SEO titles and meta descriptions.', 'optimicy' ) . '</span>';
								} else {
									printf(
										/* translators: %s: name of the SEO plugin */
										esc_html__( 'Optimicy writes to %s.', 'optimicy' ),
										'<code>' . esc_html( $seo ) . '</code>'
									);
								}

								/* Twee actieve SEO-plugins zetten allebei meta-tags in de
								 * <head>. Welke wint hangt af van hook-volgorde, en dat is
								 * niets om stilzwijgend overheen te bouwen. */
								if ( count( $gevonden ) > 1 ) {
									/* Elk item apart ontsmetten en dán aan elkaar plakken:
									 * esc_html over de hele string zou de tags ertussen als
									 * tekst tonen. */
									$lijst = '<code>' . implode( '</code>, <code>', array_map( 'esc_html', $gevonden ) ) . '</code>';
									echo '<span class="optimicy-stil"><span class="optimicy-let-op">' . esc_html__( 'Note:', 'optimicy' ) . '</span> ';
									printf(
										/* translators: %s: comma-separated list of SEO plugins */
										esc_html__( 'several are active (%s). Each adds meta tags to your pages; deactivate one, otherwise there is no telling which one Google sees.', 'optimicy' ),
										$lijst // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- per item ontsmet hierboven
									);
									echo '</span>';
								}
								?>
							</td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Plugin version', 'optimicy' ); ?></th>
							<td><code><?php echo esc_html( OPTIMICY_VERSIE ); ?></code></td>
						</tr>
						<tr>
							<th><?php esc_html_e( 'Contact', 'optimicy' ); ?></th>
							<td>
								<?php
								$volgende = wp_next_scheduled( Optimicy_Contact::CRON_HAAK );
								if ( $volgende ) {
									printf(
										/* translators: %s: time until the next contact, e.g. "3 minutes" */
										esc_html__( 'Every five minutes via WP-Cron; the next one in %s.', 'optimicy' ),
										esc_html( human_time_diff( time(), max( time(), (int) $volgende ) ) )
									);
								} else {
									esc_html_e( 'Not scheduled (starts after connecting).', 'optimicy' );
								}
								?>
							</td>
						</tr>
					</tbody>
				</table>
			</div>
		</div>
		<?php
	}

	/**
	 * Hoe het contact met Optimicy ervoor staat: wanneer, langs welke weg,
	 * en of er nog iets klaarligt.
	 *
	 * @param array $contact Zie `Optimicy_Contact::laatste()`.
	 */
	private static function toon_contact( array $contact ): void {
		if ( empty( $contact['op'] ) ) {
			echo '<p class="optimicy-stil">' . esc_html__( 'No contact with Optimicy yet.', 'optimicy' ) . '</p>';
			return;
		}

		$geleden = sprintf(
			/* translators: %s: duration, e.g. "3 minutes" */
			__( '%s ago', 'optimicy' ),
			human_time_diff( (int) strtotime( $contact['op'] ), time() )
		);

		echo '<p class="optimicy-stil">';
		if ( empty( $contact['gelukt'] ) ) {
			printf(
				/* translators: 1: how long ago, 2: the error message */
				esc_html__( 'Last contact failed (%1$s): %2$s', 'optimicy' ),
				esc_html( $geleden ),
				esc_html( (string) ( $contact['fout'] ?? '' ) )
			);
		} else {
			printf(
				/* translators: %s: how long ago */
				esc_html__( 'Last contact with Optimicy: %s.', 'optimicy' ),
				esc_html( $geleden )
			);
			echo ' ';
			if ( 'via-plugin' === ( $contact['verbinding'] ?? '' ) ) {
				esc_html_e( 'Optimicy cannot reach this site directly (often a security plugin or firewall), so this site fetches the work itself.', 'optimicy' );
			} elseif ( 'rechtstreeks' === ( $contact['verbinding'] ?? '' ) ) {
				esc_html_e( 'Optimicy reaches this site directly.', 'optimicy' );
			}
			if ( ! empty( $contact['opdrachten'] ) ) {
				echo ' ';
				printf(
					/* translators: %d: number of tasks */
					esc_html( _n( '%d queued task was picked up.', '%d queued tasks were picked up.', (int) $contact['opdrachten'], 'optimicy' ) ),
					(int) $contact['opdrachten']
				);
			}
		}
		echo '</p>';
	}
}
