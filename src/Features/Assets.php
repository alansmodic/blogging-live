<?php
/**
 * Front-end asset registration.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive\Features;

use BloggingLive\Feature;

defined( 'ABSPATH' ) || exit;

final class Assets implements Feature {
	public const MODULE = '@blogging-live/view';

	private static bool $configured = false;

	public function register(): void {
		add_action( 'init', [ self::class, 'register_assets' ], 5 );
		add_action( 'wp_enqueue_scripts', [ self::class, 'maybe_enqueue' ], 20 );
	}

	public static function register_assets(): void {
		wp_register_style(
			'blogging-live',
			BLOGGING_LIVE_URL . 'assets/css/blogging-live.css',
			[],
			BLOGGING_LIVE_VERSION
		);

		wp_register_script_module(
			self::MODULE,
			BLOGGING_LIVE_URL . 'assets/js/view.js',
			[ '@wordpress/interactivity' ],
			BLOGGING_LIVE_VERSION
		);
	}

	public static function maybe_enqueue(): void {
		if ( ! is_singular() ) {
			return;
		}

		$post = get_queried_object();
		if ( ! $post instanceof \WP_Post ) {
			return;
		}

		if (
			get_post_meta( $post->ID, '_blogging_live_enabled', true )
			|| has_block( 'blogging-live/feed', $post )
			|| has_shortcode( $post->post_content, 'blogging-live' )
		) {
			self::enqueue();
		}
	}

	public static function enqueue(): void {
		if ( ! wp_style_is( 'blogging-live', 'registered' ) ) {
			self::register_assets();
		}

		wp_enqueue_style( 'blogging-live' );
		wp_enqueue_script_module( self::MODULE );

		if ( ! self::$configured ) {
			$config = [
				'strings' => [
					'oneNewUpdate'   => __( '1 new update', 'blogging-live' ),
					/* translators: %d: Number of new Blogging Live updates. */
					'manyNewUpdates' => __( '%d new updates', 'blogging-live' ),
					'loading'        => __( 'Loading updates…', 'blogging-live' ),
					'none'           => __( 'No additional updates.', 'blogging-live' ),
					'error'          => __( 'Updates could not be loaded. Please try again.', 'blogging-live' ),
				],
			];

			// Lets editors poll draft and private coverage. Logged-out pages are
			// edge-cached, so they never carry a nonce that could expire in the cache.
			if ( is_user_logged_in() ) {
				$config['nonce'] = wp_create_nonce( 'wp_rest' );
			}

			wp_interactivity_config( 'blogging-live', $config );
			self::$configured = true;
		}
	}
}
