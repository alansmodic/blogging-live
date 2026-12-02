<?php
/**
 * Entity Fields API integration (WordPress 7.2+).
 *
 * Registers the Blogging Live settings as fields of their post types, so they
 * appear in the editor inspector, which 7.2 builds with DataForm, and in Quick
 * Edit, instead of only in the plugin's sidebar panel. On earlier versions the
 * hooks never fire and assets/js/editor.js renders the controls itself.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive\Features;

use BloggingLive\Feature;

defined( 'ABSPATH' ) || exit;

final class EntityFields implements Feature {
	public const MODULE = '@blogging-live/fields';

	private const ORIGIN = 'blogging-live';

	public function register(): void {
		// The blogging_live_use_entity_fields filter is checked in each callback,
		// not here: this runs on plugins_loaded, before themes can add filters.
		if ( ! function_exists( 'wp_register_entity_fields' ) ) {
			return;
		}

		add_action( 'init', [ $this, 'register_module' ] );
		add_action( 'wp_entity_fields_api_init', [ $this, 'register_fields' ] );
		add_action( 'init', [ $this, 'add_view_config_filters' ], 30 );
	}

	/**
	 * Whether the settings are registered as entity fields: the Entity Fields API
	 * exists and the site has not opted out. Call it on init or later, so filters
	 * added by themes apply.
	 */
	public static function is_supported(): bool {
		/**
		 * Filters whether Blogging Live registers its settings as entity fields.
		 * Return false to keep the plugin's own sidebar controls on WordPress 7.2+.
		 *
		 * @param bool $supported Whether the Entity Fields API is available.
		 */
		return (bool) apply_filters( 'blogging_live_use_entity_fields', function_exists( 'wp_register_entity_fields' ) );
	}

	public function register_module(): void {
		wp_register_script_module( self::MODULE, BLOGGING_LIVE_URL . 'assets/js/fields.js', [], BLOGGING_LIVE_VERSION );
	}

	public function register_fields(): void {
		if ( ! self::is_supported() ) {
			return;
		}

		wp_register_entity_fields(
			self::ORIGIN,
			'postType',
			PostTypes::ENTRY_POST_TYPE,
			[
				[
					'id'            => 'blogging_live_parent',
					'type'          => 'integer',
					'label'         => __( 'Blogging Live', 'blogging-live' ),
					'description'   => __( 'Updates without a Blogging Live are saved as drafts.', 'blogging-live' ),
					'enableSorting' => false,
					'enableHiding'  => false,
				],
				[
					'id'            => 'blogging_live_is_pinned',
					'type'          => 'boolean',
					'label'         => __( 'Pin this update', 'blogging-live' ),
					'Edit'          => 'toggle',
					'enableSorting' => false,
				],
				[
					'id'            => 'blogging_live_is_key_event',
					'type'          => 'boolean',
					'label'         => __( 'Mark as a key event', 'blogging-live' ),
					'Edit'          => 'toggle',
					'enableSorting' => false,
				],
			],
			self::MODULE
		);

		foreach ( PostTypes::host_post_types() as $post_type ) {
			wp_register_entity_fields(
				self::ORIGIN,
				'postType',
				$post_type,
				[
					[
						'id'            => 'blogging_live_enabled',
						'type'          => 'boolean',
						'label'         => __( 'Enable Blogging Live', 'blogging-live' ),
						'description'   => __( 'Adds live coverage to this content. A Blogging Live container is created when it is saved.', 'blogging-live' ),
						'Edit'          => 'toggle',
						'enableSorting' => false,
					],
				],
				self::MODULE
			);
		}
	}

	public function add_view_config_filters(): void {
		if ( ! self::is_supported() ) {
			return;
		}

		add_filter( wp_get_entity_view_config_hook_name( 'postType', PostTypes::ENTRY_POST_TYPE ), [ $this, 'entry_view_config' ] );

		foreach ( PostTypes::host_post_types() as $post_type ) {
			add_filter( wp_get_entity_view_config_hook_name( 'postType', $post_type ), [ $this, 'host_view_config' ] );
		}
	}

	/**
	 * Show the entry fields in the inspector and Quick Edit.
	 *
	 * @param \WP_View_Config_Data $data View configuration.
	 */
	public function entry_view_config( $data ) {
		return $data->merge(
			[
				'form' => [ 'fields' => [ 'blogging_live_parent', 'blogging_live_is_pinned', 'blogging_live_is_key_event' ] ],
			],
			1
		);
	}

	/**
	 * Show the host field in the inspector and Quick Edit.
	 *
	 * @param \WP_View_Config_Data $data View configuration.
	 */
	public function host_view_config( $data ) {
		return $data->merge(
			[
				'form' => [ 'fields' => [ 'blogging_live_enabled' ] ],
			],
			1
		);
	}
}
