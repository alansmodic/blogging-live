<?php
/**
 * Abilities API integration.
 *
 * Exposes Blogging Live operations to the Abilities API (WordPress 6.9+), so
 * REST clients, the command palette, MCP servers, and AI agents can read and
 * run live coverage with the same permission checks as the editor.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive\Features;

use BloggingLive\EntryPresenter;
use BloggingLive\Feature;
use BloggingLive\Repositories\BloggingLiveRepository;
use BloggingLive\Repositories\EntryRepository;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Abilities implements Feature {
	public const CATEGORY = 'blogging-live';

	public function __construct(
		private readonly BloggingLiveRepository $blogging_lives,
		private readonly EntryRepository $entries,
		private readonly EntryPresenter $presenter,
		private readonly Summary $summary
	) {}

	public function register(): void {
		add_action( 'wp_abilities_api_categories_init', [ $this, 'register_category' ] );
		add_action( 'wp_abilities_api_init', [ $this, 'register_abilities' ] );
	}

	public function register_category(): void {
		wp_register_ability_category(
			self::CATEGORY,
			[
				'label'       => __( 'Blogging Live', 'blogging-live' ),
				'description' => __( 'Read and run live coverage: events, updates, and their status.', 'blogging-live' ),
			]
		);
	}

	public function register_abilities(): void {
		$this->register_ability(
			'blogging-live/get-blogging-live',
			[
				'label'               => __( 'Get Blogging Live', 'blogging-live' ),
				'description'         => __( 'Returns a Blogging Live event, by its ID or its host post ID, with its status, coverage times, summary, and latest updates as plain text.', 'blogging-live' ),
				'input_schema'        => [
					'type'       => 'object',
					'properties' => [
						'id'       => [
							'type'        => 'integer',
							'description' => __( 'Blogging Live ID. Use this or post_id.', 'blogging-live' ),
							'minimum'     => 1,
						],
						'post_id'  => [
							'type'        => 'integer',
							'description' => __( 'ID of the post that hosts the Blogging Live. Use this or id.', 'blogging-live' ),
							'minimum'     => 1,
						],
						'per_page' => [
							'type'        => 'integer',
							'description' => __( 'Number of latest updates to include.', 'blogging-live' ),
							'minimum'     => 0,
							'maximum'     => 50,
							'default'     => 10,
						],
					],
				],
				'output_schema'       => $this->blogging_live_schema(),
				'permission_callback' => fn( mixed $input ): bool => $this->can_view( $this->resolve_id( $input ) ),
				'execute_callback'    => [ $this, 'get_blogging_live' ],
				'annotations'         => [
					'readonly'   => true,
					'idempotent' => true,
				],
			]
		);

		$this->register_ability(
			'blogging-live/add-entry',
			[
				'label'                 => __( 'Add Blogging Live update', 'blogging-live' ),
				'description'           => __( 'Publishes a new update to a Blogging Live, or saves it as a draft. Content can be text or inline HTML, where blank lines separate paragraphs, or block markup.', 'blogging-live' ),
				'required_capabilities' => [ 'edit_blogging_live_entries' ],
				'input_schema'          => [
					'type'                 => 'object',
					'required'             => [ 'blogging_live_id', 'content' ],
					'additionalProperties' => false,
					'properties'           => [
						'blogging_live_id' => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'content'          => [
							'type'      => 'string',
							'minLength' => 1,
						],
						'title'            => [ 'type' => 'string' ],
						'status'           => [
							'type'    => 'string',
							'enum'    => [ 'publish', 'draft' ],
							'default' => 'publish',
						],
						'is_pinned'        => [ 'type' => 'boolean' ],
						'is_key_event'     => [ 'type' => 'boolean' ],
					],
				],
				'output_schema'         => $this->entry_result_schema(),
				'permission_callback'   => [ $this, 'can_add_entry' ],
				'execute_callback'      => [ $this, 'add_entry' ],
				'annotations'           => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => false,
				],
			]
		);

		$this->register_ability(
			'blogging-live/update-entry',
			[
				'label'                 => __( 'Update Blogging Live update', 'blogging-live' ),
				'description'           => __( 'Edits an existing Blogging Live update: its content, title, status, pinned flag, or key-event flag. Omitted fields are left unchanged.', 'blogging-live' ),
				'required_capabilities' => [ 'edit_blogging_live_entries' ],
				'input_schema'          => [
					'type'                 => 'object',
					'required'             => [ 'id' ],
					'additionalProperties' => false,
					'properties'           => [
						'id'           => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'content'      => [
							'type'      => 'string',
							'minLength' => 1,
						],
						'title'        => [ 'type' => 'string' ],
						'status'       => [
							'type' => 'string',
							'enum' => [ 'publish', 'draft' ],
						],
						'is_pinned'    => [ 'type' => 'boolean' ],
						'is_key_event' => [ 'type' => 'boolean' ],
					],
				],
				'output_schema'         => $this->entry_result_schema(),
				'permission_callback'   => [ $this, 'can_update_entry' ],
				'execute_callback'      => [ $this, 'update_entry' ],
				'annotations'           => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				],
			]
		);

		$this->register_ability(
			'blogging-live/set-status',
			[
				'label'                 => __( 'Set Blogging Live status', 'blogging-live' ),
				'description'           => __( 'Sets the event status of a Blogging Live: scheduled, live, or ended. Readers poll for updates while it is live and stop once it has ended.', 'blogging-live' ),
				'required_capabilities' => [ 'edit_blogging_lives' ],
				'input_schema'          => [
					'type'                 => 'object',
					'required'             => [ 'id', 'status' ],
					'additionalProperties' => false,
					'properties'           => [
						'id'     => [
							'type'    => 'integer',
							'minimum' => 1,
						],
						'status' => [
							'type' => 'string',
							'enum' => array_keys( BloggingLiveRepository::status_labels() ),
						],
					],
				],
				'output_schema'         => $this->blogging_live_schema(),
				'permission_callback'   => fn( mixed $input ): bool => $this->can_edit_blogging_live( $this->resolve_id( $input ) ),
				'execute_callback'      => [ $this, 'set_status' ],
				'annotations'           => [
					'readonly'    => false,
					'destructive' => false,
					'idempotent'  => true,
				],
			]
		);

		if ( $this->summary->is_available() ) {
			$this->register_ability(
				'blogging-live/generate-summary',
				[
					'label'                 => __( 'Generate Blogging Live summary', 'blogging-live' ),
					'description'           => __( 'Writes a short recap of a Blogging Live from its key events, or its latest updates when none is marked, with the site\'s AI provider. Returns it for review; saves it as the event summary only when save is true.', 'blogging-live' ),
					'required_capabilities' => [ 'edit_blogging_lives' ],
					'input_schema'          => [
						'type'                 => 'object',
						'required'             => [ 'id' ],
						'additionalProperties' => false,
						'properties'           => [
							'id'   => [
								'type'    => 'integer',
								'minimum' => 1,
							],
							'save' => [
								'type'        => 'boolean',
								'description' => __( 'Save the summary on the Blogging Live, where readers see it. By default it is only returned, for an editor to review.', 'blogging-live' ),
								'default'     => false,
							],
						],
					],
					'output_schema'         => [
						'type'       => 'object',
						'properties' => [
							'summary' => [ 'type' => 'string' ],
							'saved'   => [ 'type' => 'boolean' ],
						],
					],
					'permission_callback'   => fn( mixed $input ): bool => $this->can_edit_blogging_live( $this->resolve_id( $input ) ),
					'execute_callback'      => [ $this, 'generate_summary' ],
					'annotations'           => [
						'readonly'    => false,
						'destructive' => false,
						'idempotent'  => false,
					],
				]
			);
		}
	}

	/**
	 * @return array<string, mixed>|WP_Error
	 */
	public function get_blogging_live( mixed $input ): array|WP_Error {
		$blogging_live_id = $this->resolve_id( $input );
		if ( ! $this->blogging_lives->find( $blogging_live_id ) ) {
			return $this->not_found();
		}

		$per_page = is_array( $input ) && isset( $input['per_page'] ) ? absint( $input['per_page'] ) : 10;

		return $this->blogging_live_data( $blogging_live_id, $per_page );
	}

	/**
	 * Permission callbacks also receive raw input: before WordPress 7.2 the REST
	 * controller checks permissions before validating the input.
	 */
	public function can_add_entry( mixed $input ): bool {
		$input            = is_array( $input ) ? $input : [];
		$blogging_live_id = absint( $input['blogging_live_id'] ?? 0 );
		$capability       = 'draft' === ( $input['status'] ?? 'publish' ) ? 'edit_blogging_live_entries' : 'publish_blogging_live_entries';

		return current_user_can( $capability ) && $this->can_edit_blogging_live( $blogging_live_id );
	}

	/**
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function add_entry( array $input ): array|WP_Error {
		$blogging_live_id = absint( $input['blogging_live_id'] );
		if ( ! $this->blogging_lives->find( $blogging_live_id ) ) {
			return $this->not_found();
		}

		$entry_id = wp_insert_post(
			wp_slash(
				[
					'post_type'    => PostTypes::ENTRY_POST_TYPE,
					'post_status'  => 'draft' === ( $input['status'] ?? 'publish' ) ? 'draft' : 'publish',
					'post_parent'  => $blogging_live_id,
					'post_title'   => sanitize_text_field( (string) ( $input['title'] ?? '' ) ),
					'post_content' => self::to_blocks( (string) $input['content'] ),
					'post_author'  => get_current_user_id(),
					// Written before save hooks fire, so blogging_live_entry_published
					// listeners see the flags and the entry is refreshed once.
					'meta_input'   => [ '_blogging_live_author_ids' => [ get_current_user_id() ] ] + $this->flag_meta( $input ),
				]
			),
			true
		);

		if ( is_wp_error( $entry_id ) ) {
			return $entry_id;
		}

		return $this->entry_result( $entry_id );
	}

	public function can_update_entry( mixed $input ): bool {
		$input    = is_array( $input ) ? $input : [];
		$entry_id = absint( $input['id'] ?? 0 );
		$entry    = get_post( $entry_id );

		if ( ! $entry instanceof WP_Post || PostTypes::ENTRY_POST_TYPE !== $entry->post_type || ! current_user_can( 'edit_post', $entry_id ) ) {
			return false;
		}

		return 'publish' !== ( $input['status'] ?? '' ) || current_user_can( 'publish_blogging_live_entries' );
	}

	/**
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function update_entry( array $input ): array|WP_Error {
		$entry_id = absint( $input['id'] );
		$postarr  = [ 'ID' => $entry_id ];

		if ( isset( $input['content'] ) ) {
			$postarr['post_content'] = self::to_blocks( (string) $input['content'] );
		}
		if ( isset( $input['title'] ) ) {
			$postarr['post_title'] = sanitize_text_field( (string) $input['title'] );
		}
		if ( isset( $input['status'] ) ) {
			$postarr['post_status'] = 'draft' === $input['status'] ? 'draft' : 'publish';
		}

		if ( count( $postarr ) > 1 ) {
			// Flags go in the same save, so lifecycle hooks see them.
			$postarr['meta_input'] = $this->flag_meta( $input );
			$result                = wp_update_post( wp_slash( $postarr ), true );
			if ( is_wp_error( $result ) ) {
				return $result;
			}
		} else {
			// Flag-only changes are refreshed once at shutdown by Lifecycle.
			foreach ( $this->flag_meta( $input ) as $key => $value ) {
				update_post_meta( $entry_id, $key, $value );
			}
		}

		return $this->entry_result( $entry_id );
	}

	/**
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function set_status( array $input ): array|WP_Error {
		$blogging_live_id = absint( $input['id'] );
		if ( ! $this->blogging_lives->find( $blogging_live_id ) ) {
			return $this->not_found();
		}

		update_post_meta( $blogging_live_id, '_blogging_live_status', (string) $input['status'] );

		return $this->blogging_live_data( $blogging_live_id, 0 );
	}

	/**
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, mixed>|WP_Error
	 */
	public function generate_summary( array $input ): array|WP_Error {
		$blogging_live_id = absint( $input['id'] );
		if ( ! $this->blogging_lives->find( $blogging_live_id ) ) {
			return $this->not_found();
		}

		$summary = $this->summary->generate( $blogging_live_id );
		if ( is_wp_error( $summary ) ) {
			return $summary;
		}

		$save = ! empty( $input['save'] );
		if ( $save ) {
			update_post_meta( $blogging_live_id, Summary::META_KEY, $summary );
		}

		return [
			'summary' => $summary,
			'saved'   => $save,
		];
	}

	/**
	 * Convert plain text to paragraph blocks; block markup passes through.
	 */
	public static function to_blocks( string $content ): string {
		if ( has_blocks( $content ) ) {
			return $content;
		}

		$paragraphs = preg_split( '/\R\s*\R/', trim( $content ) );
		$blocks     = [];

		foreach ( (array) $paragraphs as $paragraph ) {
			$paragraph = trim( (string) $paragraph );
			if ( '' !== $paragraph ) {
				$blocks[] = "<!-- wp:paragraph -->\n<p>" . nl2br( $paragraph, false ) . "</p>\n<!-- /wp:paragraph -->";
			}
		}

		return implode( "\n\n", $blocks );
	}

	/**
	 * Register an ability with the arguments the running WordPress version supports.
	 *
	 * Every ability is available over REST to users who pass its permission
	 * checks. Only read-only abilities are public, which also offers them to MCP
	 * and AI clients; sites opt write abilities in by setting meta.public with
	 * the blogging_live_ability_args filter.
	 *
	 * @param array<string, mixed> $args Ability arguments, with annotations at the top level.
	 */
	private function register_ability( string $name, array $args ): void {
		$args['category'] = self::CATEGORY;
		$args['meta']     = [
			'annotations'  => $args['annotations'],
			'show_in_rest' => true,
		];
		unset( $args['annotations'] );

		if ( self::supports_public_flag() ) {
			$args['meta']['public'] = ! empty( $args['meta']['annotations']['readonly'] );
		}

		/**
		 * Filters the arguments of a Blogging Live ability before it is registered.
		 * Return an empty array to skip the ability.
		 *
		 * @param array<string, mixed> $args Ability arguments.
		 * @param string               $name Ability name.
		 */
		$args = (array) apply_filters( 'blogging_live_ability_args', $args, $name );

		if ( ! $args ) {
			return;
		}

		// Remove arguments this version does not know; the permission callbacks
		// make the same checks as required_capabilities.
		if ( ! self::supports_public_flag() ) {
			unset( $args['meta']['public'] );
		}
		if ( ! self::ability_class_has( 'method', 'get_required_capabilities' ) ) {
			unset( $args['required_capabilities'] );
		}

		wp_register_ability( $name, $args );
	}

	/**
	 * Whether abilities accept the meta.public flag (added in WordPress 7.1).
	 *
	 * The marker is an internal constant, so the version check keeps the flag on
	 * 7.1+ should core rename it; the constant also covers backports.
	 */
	private static function supports_public_flag(): bool {
		global $wp_version;

		return self::ability_class_has( 'constant', 'DEFAULT_PUBLIC' ) || version_compare( (string) $wp_version, '7.1-alpha', '>=' );
	}

	/**
	 * Feature-detect the running WP_Ability class. Reflection is used because
	 * the marker constant is protected.
	 *
	 * @param 'method'|'constant' $kind Member kind.
	 */
	private static function ability_class_has( string $kind, string $name ): bool {
		if ( ! class_exists( 'WP_Ability' ) ) {
			return false;
		}

		$class = new \ReflectionClass( 'WP_Ability' );

		return 'method' === $kind ? $class->hasMethod( $name ) : $class->hasConstant( $name );
	}

	private function resolve_id( mixed $input ): int {
		if ( ! is_array( $input ) ) {
			return 0;
		}

		if ( ! empty( $input['id'] ) ) {
			return absint( $input['id'] );
		}

		if ( ! empty( $input['post_id'] ) ) {
			$blogging_live = $this->blogging_lives->find_for_host( absint( $input['post_id'] ) );
			return $blogging_live ? $blogging_live->ID : 0;
		}

		return 0;
	}

	private function can_view( int $blogging_live_id ): bool {
		return $blogging_live_id > 0 && null !== $this->blogging_lives->find( $blogging_live_id ) && $this->blogging_lives->can_view( $blogging_live_id );
	}

	private function can_edit_blogging_live( int $blogging_live_id ): bool {
		return $blogging_live_id > 0 && null !== $this->blogging_lives->find( $blogging_live_id ) && current_user_can( 'edit_post', $blogging_live_id );
	}

	/**
	 * Entry flag meta present in the input.
	 *
	 * @param array<string, mixed> $input Prepared input.
	 * @return array<string, bool>
	 */
	private function flag_meta( array $input ): array {
		$meta = [];
		if ( isset( $input['is_pinned'] ) ) {
			$meta['_blogging_live_is_pinned'] = (bool) $input['is_pinned'];
		}
		if ( isset( $input['is_key_event'] ) ) {
			$meta['_blogging_live_is_key_event'] = (bool) $input['is_key_event'];
		}
		return $meta;
	}

	/**
	 * @return array<string, mixed>
	 */
	private function blogging_live_data( int $blogging_live_id, int $per_page ): array {
		$status  = $this->blogging_lives->status( $blogging_live_id );
		$host_id = $this->blogging_lives->host_id( $blogging_live_id );
		$entries = [];

		if ( $per_page > 0 ) {
			foreach ( $this->entries->feed( $blogging_live_id, [ 'per_page' => $per_page ] )['entries'] as $entry ) {
				$data      = $this->presenter->present( $entry, false );
				$entries[] = [
					'id'            => $data['id'],
					'title'         => (string) $data['title'],
					'text'          => (string) $data['content']['text'],
					'published_gmt' => (string) $data['published_gmt'],
					'is_pinned'     => (bool) $data['is_pinned'],
					'is_key_event'  => (bool) $data['is_key_event'],
					'permalink'     => (string) $data['permalink'],
				];
			}
		}

		return [
			'id'                 => $blogging_live_id,
			'title'              => get_the_title( $blogging_live_id ),
			'host_id'            => $host_id,
			'host_url'           => $host_id ? (string) get_permalink( $host_id ) : '',
			'status'             => $status,
			'status_label'       => BloggingLiveRepository::status_labels()[ $status ],
			'is_public'          => $this->blogging_lives->is_public( $blogging_live_id ),
			'summary'            => (string) get_post_meta( $blogging_live_id, Summary::META_KEY, true ),
			'coverage_start_gmt' => (string) get_post_meta( $blogging_live_id, '_blogging_live_start_gmt', true ),
			'coverage_end_gmt'   => (string) get_post_meta( $blogging_live_id, '_blogging_live_end_gmt', true ),
			'last_updated_gmt'   => (string) get_post_meta( $blogging_live_id, '_blogging_live_last_updated_gmt', true ),
			'entries'            => $entries,
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function entry_result( int $entry_id ): array {
		$entry = get_post( $entry_id );

		return [
			'id'               => $entry_id,
			'blogging_live_id' => $entry ? absint( $entry->post_parent ) : 0,
			'status'           => $entry ? $entry->post_status : '',
			'is_pinned'        => (bool) get_post_meta( $entry_id, '_blogging_live_is_pinned', true ),
			'is_key_event'     => (bool) get_post_meta( $entry_id, '_blogging_live_is_key_event', true ),
			'edit_url'         => (string) get_edit_post_link( $entry_id, 'raw' ),
		];
	}

	private function not_found(): WP_Error {
		return new WP_Error( 'blogging_live_not_found', __( 'Blogging Live not found.', 'blogging-live' ), [ 'status' => 404 ] );
	}

	/**
	 * @return array<string, mixed>
	 */
	private function blogging_live_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'                 => [ 'type' => 'integer' ],
				'title'              => [ 'type' => 'string' ],
				'host_id'            => [ 'type' => 'integer' ],
				'host_url'           => [ 'type' => 'string' ],
				'status'             => [ 'type' => 'string' ],
				'status_label'       => [ 'type' => 'string' ],
				'is_public'          => [ 'type' => 'boolean' ],
				'summary'            => [ 'type' => 'string' ],
				'coverage_start_gmt' => [ 'type' => 'string' ],
				'coverage_end_gmt'   => [ 'type' => 'string' ],
				'last_updated_gmt'   => [ 'type' => 'string' ],
				'entries'            => [
					'type'  => 'array',
					'items' => [
						'type'       => 'object',
						'properties' => [
							'id'            => [ 'type' => 'integer' ],
							'title'         => [ 'type' => 'string' ],
							'text'          => [ 'type' => 'string' ],
							'published_gmt' => [ 'type' => 'string' ],
							'is_pinned'     => [ 'type' => 'boolean' ],
							'is_key_event'  => [ 'type' => 'boolean' ],
							'permalink'     => [ 'type' => 'string' ],
						],
					],
				],
			],
		];
	}

	/**
	 * @return array<string, mixed>
	 */
	private function entry_result_schema(): array {
		return [
			'type'       => 'object',
			'properties' => [
				'id'               => [ 'type' => 'integer' ],
				'blogging_live_id' => [ 'type' => 'integer' ],
				'status'           => [ 'type' => 'string' ],
				'is_pinned'        => [ 'type' => 'boolean' ],
				'is_key_event'     => [ 'type' => 'boolean' ],
				'edit_url'         => [ 'type' => 'string' ],
			],
		];
	}
}
