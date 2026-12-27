<?php
/** Version-bound updates to existing pages. Complex page structures remain in WordPress. */
defined( 'ABSPATH' ) || exit;

class Optimicy_Schrijfvoorstel {

	public static function bron( int $id ) {
		$p = get_post( $id );
		if ( ! $p || ! in_array( $p->post_status, array( 'publish', 'draft', 'pending', 'private', 'future' ), true ) || ! in_array( $p->post_type, array( 'post', 'page' ), true ) ) return new WP_Error( 'optimicy_bestemming', 'Deze bestemming wordt niet ondersteund.', array( 'status' => 409 ) );
		$adapter = Optimicy_Seo::actieve_bron();
		$seo = $adapter ? $adapter->lees( $id ) : array( 'titel' => null, 'beschrijving' => null );
		// Only simple classic text can be replaced as a whole. Never flatten blocks, media, forms or builder data.
		$ondersteund = ! preg_match( '/<!--\s*wp:|\[[a-zA-Z]|<(?:img|iframe|form|input|video|audio|table|script|style|div|section)\b/i', $p->post_content ) &&
			! get_post_meta( $id, '_elementor_edit_mode', true ) && ! get_post_meta( $id, '_et_pb_use_builder', true );
		$basis = array( $p->post_title, $p->post_content, $p->post_status, $p->post_name, $p->post_modified_gmt, $seo, get_post_meta( $id, '_wp_page_template', true ) );
		return array( 'postId' => $id, 'url' => get_permalink( $id ), 'status' => $p->post_status, 'hash' => hash( 'sha256', wp_json_encode( $basis ) ),
			'titel' => $p->post_title, 'html' => $p->post_content, 'metaTitel' => $seo['titel'], 'metaOmschrijving' => $seo['beschrijving'], 'inhoudOndersteund' => $ondersteund );
	}

	public static function toepassen( int $id, array $data ) {
		foreach ( array( 'sleutel', 'bronHash', 'tekstVersie' ) as $key ) if ( ! is_string( $data[$key] ?? null ) || ! preg_match( '/^[a-f0-9]{64}$/D', $data[$key] ) ) return new WP_Error( 'optimicy_versie', 'Ongeldige versie.', array( 'status' => 400 ) );
		if ( ! in_array( $data['soort'] ?? '', array( 'tekst', 'metadata' ), true ) || ! is_string( $data['html'] ?? null ) || strlen( $data['html'] ) > 800000 || ! is_string( $data['titel'] ?? null ) || ! is_string( $data['metaTitel'] ?? null ) || ! is_string( $data['metaOmschrijving'] ?? null ) ) return new WP_Error( 'optimicy_invoer', 'Ongeldig voorstel.', array( 'status' => 400 ) );
		$receipt_key = 'optimicy_voorstel_' . $data['sleutel'];
		$receipt = get_option( $receipt_key );
		if ( is_array( $receipt ) ) return $receipt['postId'] === $id && $receipt['versie'] === $data['tekstVersie'] ? $receipt : new WP_Error( 'optimicy_conflict', 'Ontvangst hoort bij een andere versie.', array( 'status' => 409 ) );
		$slot = 'optimicy_pagina_slot_' . $id;
		// No expired-lock takeover during a potentially running write. Recovery is deliberately explicit.
		if ( ! add_option( $slot, time(), '', false ) ) return new WP_Error( 'optimicy_bezig', 'Deze pagina wordt al bijgewerkt.', array( 'status' => 409 ) );
		try {
			if ( ! function_exists( 'wp_check_post_lock' ) && is_readable( ABSPATH . 'wp-admin/includes/post.php' ) ) require_once ABSPATH . 'wp-admin/includes/post.php';
			$bron = self::bron( $id );
			if ( is_wp_error( $bron ) ) return $bron;
			if ( ! hash_equals( $bron['hash'], $data['bronHash'] ) || ( function_exists( 'wp_check_post_lock' ) && wp_check_post_lock( $id ) ) ) return new WP_Error( 'optimicy_gewijzigd', 'De pagina is gewijzigd of wordt bewerkt. Beoordeel een nieuw voorstel.', array( 'status' => 409 ) );
			if ( 'tekst' === $data['soort'] && ! $bron['inhoudOndersteund'] ) return new WP_Error( 'optimicy_opbouw', 'Deze opbouw moet in WordPress worden bewerkt.', array( 'status' => 409 ) );
			$adapter = Optimicy_Seo::actieve_bron();
			if ( ! $adapter || count( Optimicy_Seo::gevonden() ) !== 1 ) return new WP_Error( 'optimicy_seo', 'Selecteer één ondersteunde SEO-plugin.', array( 'status' => 409 ) );
			$titel = sanitize_text_field( $data['titel'] );
			$html = wp_kses_post( preg_replace( '/^\s*<h1\b[^>]*>.*?<\/h1>\s*/is', '', $data['html'] ) );
			if ( 'tekst' === $data['soort'] && ( '' === $titel || strlen( trim( wp_strip_all_tags( $html ) ) ) < 20 ) ) return new WP_Error( 'optimicy_leeg', 'Het voorstel bevat geen volledige tekst.', array( 'status' => 400 ) );
			// Store source and SEO values before any mutation; post revisions alone omit SEO meta.
			if ( ! add_post_meta( $id, '_optimicy_voorstel_backup', array( 'sleutel' => $data['sleutel'], 'bron' => $bron, 'op' => gmdate( 'c' ) ) ) ) return new WP_Error( 'optimicy_backup', 'De oorspronkelijke versie kon niet worden bewaard.', array( 'status' => 503 ) );
			if ( 'tekst' === $data['soort'] ) {
				$uit = wp_update_post( wp_slash( array( 'ID' => $id, 'post_title' => $titel, 'post_content' => $html ) ), true );
				if ( is_wp_error( $uit ) ) return $uit;
			}
			$meta_titel = sanitize_text_field( $data['metaTitel'] );
			$meta_omschrijving = sanitize_text_field( $data['metaOmschrijving'] );
			$adapter->schrijf( $id, $meta_titel, $meta_omschrijving );
			$na = self::bron( $id );
			if ( is_wp_error( $na ) || $na['metaTitel'] !== $meta_titel || $na['metaOmschrijving'] !== $meta_omschrijving || ( 'tekst' === $data['soort'] && ( $na['titel'] !== $titel || $na['html'] !== $html ) ) || $na['url'] !== $bron['url'] || $na['status'] !== $bron['status'] ) return new WP_Error( 'optimicy_onzeker', 'Controleer de opgeslagen tekst en SEO-velden in WordPress; de volledige wijziging is niet bevestigd.', array( 'status' => 409 ) );
			$receipt = array( 'postId' => $id, 'url' => $na['url'], 'status' => $na['status'], 'versie' => $data['tekstVersie'] );
			add_option( $receipt_key, $receipt, '', false );
			return $receipt;
		} finally { delete_option( $slot ); }
	}
}
