<?php
/**
 * Block Bindings sources.
 *
 * Lets themes and editors connect core blocks (paragraph, heading, button,
 * post date, and others) to live coverage data in the Site Editor, without
 * a custom block or template override:
 *
 * - `blogging-live/event`: the Blogging Live of the current post (its host),
 *   or the current post when it is a Blogging Live container.
 * - `blogging-live/entry`: the current post when it is a Blogging Live update.
 *
 * Example: a paragraph bound to the event status.
 *
 *     <!-- wp:paragraph {"metadata":{"bindings":{"content":{"source":"blogging-live/event","args":{"key":"status_label"}}}}} -->
 *     <p></p>
 *     <!-- /wp:paragraph -->
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive\Features;

use BloggingLive\EntryPresenter;
use BloggingLive\Feature;
use BloggingLive\Repositories\BloggingLiveRepository;
use WP_Block;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class BlockBindings implements Feature {
	public const EVENT_SOURCE = 'blogging-live/event';
	public const ENTRY_SOURCE = 'blogging-live/entry';

	public function __construct(
		private readonly BloggingLiveRepository $blogging_lives,
		private readonly EntryPresenter $presenter
	) {}

	public function register(): void {
		add_action( 'init', [ $this, 'register_sources' ] );
	}

	public function register_sources(): void {
		register_block_bindings_source(
			self::EVENT_SOURCE,
			[
				'label'              => __( 'Blogging Live event', 'blogging-live' ),
				'get_value_callback' => [ $this, 'event_value' ],
				'uses_context'       => [ 'postId' ],
			]
		);

		register_block_bindings_source(
			self::ENTRY_SOURCE,
			[
				'label'              => __( 'Blogging Live update', 'blogging-live' ),
				'get_value_callback' => [ $this, 'entry_value' ],
				'uses_context'       => [ 'postId' ],
			]
		);
	}

	/**
	 * Keys: title, status, status_label, summary, last_updated, coverage_start,
	 * coverage_end (dates are ISO 8601, for the Date block), and url.
	 *
	 * @param array<string, mixed> $source_args Binding arguments.
	 */
	public function event_value( array $source_args, WP_Block $block ): ?string {
		$post_id = absint( $block->context['postId'] ?? get_the_ID() );
		$post    = $post_id ? get_post( $post_id ) : null;

		if ( ! $post instanceof WP_Post ) {
			return null;
		}

		$blogging_live = PostTypes::BLOGGING_LIVE_POST_TYPE === $post->post_type ? $post : $this->blogging_lives->find_for_host( $post_id );

		if ( ! $blogging_live || ! $this->blogging_lives->can_view( $blogging_live->ID ) ) {
			return null;
		}

		$status  = $this->blogging_lives->status( $blogging_live->ID );
		$host_id = $this->blogging_lives->host_id( $blogging_live->ID );

		return match ( (string) ( $source_args['key'] ?? '' ) ) {
			'title'          => esc_html( get_the_title( $blogging_live ) ),
			'status'         => $status,
			'status_label'   => esc_html( BloggingLiveRepository::status_labels()[ $status ] ),
			'summary'        => esc_html( (string) get_post_meta( $blogging_live->ID, Summary::META_KEY, true ) ),
			'last_updated'   => self::iso_date( (string) get_post_meta( $blogging_live->ID, '_blogging_live_last_updated_gmt', true ) ),
			'coverage_start' => self::iso_date( (string) get_post_meta( $blogging_live->ID, '_blogging_live_start_gmt', true ) ),
			'coverage_end'   => self::iso_date( (string) get_post_meta( $blogging_live->ID, '_blogging_live_end_gmt', true ) ),
			'url'            => $host_id ? (string) get_permalink( $host_id ) . '#blogging-live-' . $blogging_live->ID : null,
			default          => null,
		};
	}

	/**
	 * Keys: title, authors (comma-separated names), published (ISO 8601),
	 * published_text, and url.
	 *
	 * @param array<string, mixed> $source_args Binding arguments.
	 */
	public function entry_value( array $source_args, WP_Block $block ): ?string {
		$entry = get_post( absint( $block->context['postId'] ?? get_the_ID() ) );

		if (
			! $entry instanceof WP_Post
			|| PostTypes::ENTRY_POST_TYPE !== $entry->post_type
			|| ! ( 'publish' === $entry->post_status || current_user_can( 'edit_post', $entry->ID ) )
			|| ! $this->blogging_lives->can_view( absint( $entry->post_parent ) )
		) {
			return null;
		}

		$data = $this->presenter->present( $entry, false );

		return match ( (string) ( $source_args['key'] ?? '' ) ) {
			'title'          => esc_html( (string) $data['title'] ),
			'authors'        => esc_html( implode( ', ', wp_list_pluck( $data['authors'], 'name' ) ) ),
			'published'      => (string) $data['published_gmt'],
			'published_text' => esc_html( (string) $data['published_text'] ),
			'url'            => (string) $data['permalink'],
			default          => null,
		};
	}

	private static function iso_date( string $gmt ): ?string {
		$timestamp = $gmt ? strtotime( $gmt . ' UTC' ) : false;
		return $timestamp ? gmdate( 'c', $timestamp ) : null;
	}
}
