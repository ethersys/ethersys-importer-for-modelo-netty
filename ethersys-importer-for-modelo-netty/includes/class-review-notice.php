<?php
/**
 * Ethersys Importer For Modelo Netty
 *
 * @package Ethersys\NettyImport
 *
 * SPDX-License-Identifier: GPL-2.0-or-later
 * Copyright (C) 2026 Ethersys
 *
 * This program is free software; you can redistribute it and/or modify it
 * under the terms of the GNU General Public License, version 2 or later.
 * See the LICENSE file or https://www.gnu.org/licenses/gpl-2.0.html
 */

declare(strict_types=1);

namespace Ethersys\NettyImport;

defined( 'ABSPATH' ) || exit;

/**
 * Bandeau d'invitation à laisser un avis sur WordPress.org.
 *
 * Affiché après THRESHOLD imports ayant réellement traité le flux (action
 * `eimn_after_import`, qui exclut les 304 « non modifié » et les échecs),
 * uniquement sur l'accueil de l'admin et la page du plugin, pour les
 * utilisateurs `manage_options`. L'état (report, fait) est propre à chaque
 * utilisateur (user meta) ; le compteur d'imports est propre au site (option).
 */
final class ReviewNotice {
	public const OPT_COUNT     = 'eimn_successful_imports';
	public const META_STATE    = 'eimn_review_notice';
	public const THRESHOLD     = 10;
	public const SNOOZE_DAYS   = 30;
	public const MAX_SNOOZES   = 3;
	public const ACTION        = 'eimn_review_notice';
	public const AJAX_ACTION   = 'eimn_review_notice_dismiss';
	public const NONCE         = 'eimn_review_notice';
	public const SCREENS       = [ 'dashboard', 'toplevel_page_eimn-import' ];
	public const REVIEW_URL    = 'https://wordpress.org/support/plugin/ethersys-importer-for-modelo-netty/reviews/';
	private const NOTICE_ID    = 'eimn-review-notice';
	private const CAPABILITY   = 'manage_options';
	private const REVIEW_HOST  = 'wordpress.org';
	private const DEFAULT_RATE = 5;

	public static function init(): void {
		add_action( 'eimn_after_import', [ __CLASS__, 'increment_count' ] );
		add_action( 'admin_notices', [ __CLASS__, 'render' ] );
		add_action( 'admin_enqueue_scripts', [ __CLASS__, 'enqueue_assets' ] );
		add_action( 'admin_post_' . self::ACTION, [ __CLASS__, 'handle_choice' ] );
		add_action( 'wp_ajax_' . self::AJAX_ACTION, [ __CLASS__, 'handle_ajax_dismiss' ] );
	}

	public static function increment_count(): void {
		update_option( self::OPT_COUNT, self::get_count() + 1, false );
	}

	public static function get_count(): int {
		return (int) get_option( self::OPT_COUNT, 0 );
	}

	/**
	 * @return array{status:string,snoozed_until:int,snoozes:int}
	 */
	public static function get_state( int $user_id ): array {
		$raw = get_user_meta( $user_id, self::META_STATE, true );
		$raw = is_array( $raw ) ? $raw : [];
		return [
			'status'        => (string) ( $raw['status'] ?? '' ),
			'snoozed_until' => (int) ( $raw['snoozed_until'] ?? 0 ),
			'snoozes'       => (int) ( $raw['snoozes'] ?? 0 ),
		];
	}

	public static function should_display( int $user_id, string $screen_id ): bool {
		if ( ! in_array( $screen_id, self::SCREENS, true ) ) {
			return false;
		}
		if ( ! user_can( $user_id, self::CAPABILITY ) ) {
			return false;
		}
		if ( self::get_count() < self::THRESHOLD ) {
			return false;
		}
		$state = self::get_state( $user_id );
		if ( 'done' === $state['status'] || $state['snoozes'] >= self::MAX_SNOOZES ) {
			return false;
		}
		return $state['snoozed_until'] <= time();
	}

	/**
	 * Enregistre le choix de l'utilisateur : « later » (report) ou « done » (définitif).
	 */
	public static function record_choice( int $user_id, string $choice ): void {
		$state = self::get_state( $user_id );
		if ( 'later' === $choice ) {
			$state['snoozes']      += 1;
			$state['snoozed_until'] = time() + self::SNOOZE_DAYS * DAY_IN_SECONDS;
		} else {
			$state['status'] = 'done';
		}
		update_user_meta( $user_id, self::META_STATE, $state );
	}

	/**
	 * URL du formulaire d'avis WordPress.org, note pré-remplie (1 à 5).
	 */
	public static function review_url( int $rate ): string {
		if ( $rate < 1 || $rate > 5 ) {
			$rate = self::DEFAULT_RATE;
		}
		return self::REVIEW_URL . '?rate=' . $rate . '#new-post';
	}

	private static function current_screen_id(): string {
		$screen = function_exists( 'get_current_screen' ) ? get_current_screen() : null;
		return $screen ? (string) $screen->id : '';
	}

	private static function choice_url( string $choice, int $rate = 0 ): string {
		$args = [
			'action' => self::ACTION,
			'choice' => $choice,
		];
		if ( $rate > 0 ) {
			$args['rate'] = $rate;
		}
		return wp_nonce_url( add_query_arg( $args, admin_url( 'admin-post.php' ) ), self::NONCE );
	}

	public static function render(): void {
		if ( ! self::should_display( get_current_user_id(), self::current_screen_id() ) ) {
			return;
		}

		$count = self::get_count();
		$name  = '<strong>' . esc_html__( 'Ethersys Importer for Modelo Netty', 'ethersys-importer-for-modelo-netty' ) . '</strong>';

		echo '<div id="' . esc_attr( self::NOTICE_ID ) . '" class="notice notice-info is-dismissible">';
		echo '<p>';
		printf(
			/* translators: 1: plugin name (HTML), 2: number of successful imports. */
			esc_html( _n( '%1$s a déjà réalisé %2$s import de votre flux. S’il vous fait gagner du temps, un avis sur WordPress.org nous aiderait beaucoup.', '%1$s a déjà réalisé %2$s imports de votre flux. S’il vous fait gagner du temps, un avis sur WordPress.org nous aiderait beaucoup.', $count, 'ethersys-importer-for-modelo-netty' ) ),
			$name, // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- plugin name escaped above, wrapped in <strong>.
			esc_html( number_format_i18n( $count ) )
		);
		echo '</p>';

		echo '<p class="eimn-review-actions">';
		echo '<span class="eimn-review-stars" role="group" aria-label="' . esc_attr__( 'Laisser un avis sur WordPress.org', 'ethersys-importer-for-modelo-netty' ) . '">';
		for ( $rate = 1; $rate <= 5; $rate++ ) {
			$label = sprintf(
				/* translators: %d: rating, from 1 to 5 stars. */
				_n( 'Noter %d étoile sur 5 sur WordPress.org', 'Noter %d étoiles sur 5 sur WordPress.org', $rate, 'ethersys-importer-for-modelo-netty' ),
				$rate
			);
			echo '<a class="eimn-review-star dashicons dashicons-star-filled" data-eimn-review="1" target="_blank" rel="noopener noreferrer" href="' . esc_url( self::choice_url( 'review', $rate ) ) . '" aria-label="' . esc_attr( $label ) . '"></a>';
		}
		echo '</span>';
		echo ' <span class="eimn-review-sep" aria-hidden="true">|</span> ';
		echo '<a href="' . esc_url( self::choice_url( 'later' ) ) . '">' . esc_html__( 'Plus tard', 'ethersys-importer-for-modelo-netty' ) . '</a>';
		echo ' <span class="eimn-review-sep" aria-hidden="true">|</span> ';
		echo '<a href="' . esc_url( self::choice_url( 'done' ) ) . '">' . esc_html__( 'Déjà fait', 'ethersys-importer-for-modelo-netty' ) . '</a>';
		echo '</p>';
		echo '</div>';
	}

	/**
	 * Styles (survol interactif des étoiles, CSS pur) et script de la croix,
	 * uniquement quand le bandeau est affiché.
	 */
	public static function enqueue_assets(): void {
		if ( ! self::should_display( get_current_user_id(), self::current_screen_id() ) ) {
			return;
		}

		// Toutes les étoiles sont pleines ; au survol, celles qui suivent l'étoile
		// survolée passent en gris (sélecteur ~), d'où l'effet de note 1 à 5.
		$css = '#' . self::NOTICE_ID . ' .eimn-review-actions{display:flex;align-items:center;gap:6px;flex-wrap:wrap}'
			. '#' . self::NOTICE_ID . ' .eimn-review-stars{display:inline-flex}'
			. '#' . self::NOTICE_ID . ' .eimn-review-star{color:#dba617;text-decoration:none;font-size:22px;width:24px;height:24px;box-shadow:none}'
			. '#' . self::NOTICE_ID . ' .eimn-review-star:hover~.eimn-review-star,'
			. '#' . self::NOTICE_ID . ' .eimn-review-star:focus~.eimn-review-star{color:#c3c4c7}'
			. '#' . self::NOTICE_ID . ' .eimn-review-sep{color:#c3c4c7}';
		wp_register_style( self::NOTICE_ID, false, [], EIMN_VERSION );
		wp_enqueue_style( self::NOTICE_ID );
		wp_add_inline_style( self::NOTICE_ID, $css );

		// La croix native (is-dismissible) ne fait que masquer le bandeau côté
		// navigateur : on enregistre un report, comme « Plus tard ». Un clic sur une
		// étoile ouvre l'avis dans un nouvel onglet et masque le bandeau ici.
		$config = wp_json_encode(
			[
				'ajaxUrl' => admin_url( 'admin-ajax.php' ),
				'action'  => self::AJAX_ACTION,
				'nonce'   => wp_create_nonce( self::NONCE ),
				'id'      => self::NOTICE_ID,
			]
		);
		$js     = '(function(c){document.addEventListener("click",function(e){'
			. 'var n=document.getElementById(c.id);if(!n||!n.contains(e.target)){return;}'
			. 'if(e.target.closest(".notice-dismiss")){'
			. 'var b=new URLSearchParams();b.append("action",c.action);b.append("_ajax_nonce",c.nonce);'
			. 'fetch(c.ajaxUrl,{method:"POST",credentials:"same-origin",body:b});}'
			. 'else if(e.target.closest("[data-eimn-review]")){n.style.display="none";}'
			. '});})(' . $config . ');';
		wp_register_script( self::NOTICE_ID, false, [], EIMN_VERSION, true );
		wp_enqueue_script( self::NOTICE_ID );
		wp_add_inline_script( self::NOTICE_ID, $js );
	}

	public static function handle_choice(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_die( esc_html__( 'Accès refusé.', 'ethersys-importer-for-modelo-netty' ) );
		}
		check_admin_referer( self::NONCE );

		// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce vérifié par check_admin_referer() ci-dessus.
		$choice = isset( $_GET['choice'] ) ? sanitize_key( wp_unslash( $_GET['choice'] ) ) : '';
		$user   = get_current_user_id();

		if ( 'review' === $choice ) {
			self::record_choice( $user, 'done' );
			// phpcs:ignore WordPress.Security.NonceVerification.Recommended -- nonce vérifié par check_admin_referer() ci-dessus.
			$rate = isset( $_GET['rate'] ) ? absint( wp_unslash( $_GET['rate'] ) ) : self::DEFAULT_RATE;
			// URL construite ici (hôte fixe) : autorise wordpress.org pour cette seule redirection.
			add_filter( 'allowed_redirect_hosts', [ __CLASS__, 'allow_review_host' ] );
			wp_safe_redirect( self::review_url( $rate ) );
			exit;
		}

		if ( 'later' === $choice || 'done' === $choice ) {
			self::record_choice( $user, $choice );
		}

		$back = wp_get_referer();
		wp_safe_redirect( $back ? $back : admin_url() );
		exit;
	}

	public static function handle_ajax_dismiss(): void {
		if ( ! current_user_can( self::CAPABILITY ) ) {
			wp_send_json_error( null, 403 );
		}
		check_ajax_referer( self::NONCE );
		self::record_choice( get_current_user_id(), 'later' );
		wp_send_json_success();
	}

	/**
	 * @param string[] $hosts
	 * @return string[]
	 */
	public static function allow_review_host( array $hosts ): array {
		$hosts[] = self::REVIEW_HOST;
		return $hosts;
	}
}
