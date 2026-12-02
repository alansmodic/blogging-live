<?php
/**
 * Event summaries, written by editors or generated with the WordPress AI Client.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive\Features;

use BloggingLive\EntryPresenter;
use BloggingLive\Feature;
use BloggingLive\Repositories\EntryRepository;
use WP_Error;
use WP_Post;

defined( 'ABSPATH' ) || exit;

final class Summary implements Feature {
	public const META_KEY = '_blogging_live_summary';

	/**
	 * Upper bound on the coverage text sent to the AI provider.
	 */
	private const SOURCE_LIMIT = 12000;

	public function __construct(
		private readonly EntryRepository $entries,
		private readonly EntryPresenter $presenter
	) {}

	public function register(): void {
		add_action( 'admin_enqueue_scripts', [ $this, 'enqueue' ] );
	}

	/**
	 * Whether this site can generate summaries: the AI Client exists (WordPress 7.0+)
	 * and AI is not disabled for the request.
	 */
	public function is_available(): bool {
		$available = function_exists( 'wp_ai_client_prompt' ) && function_exists( 'wp_supports_ai' ) && wp_supports_ai();

		/**
		 * Filters whether Blogging Live offers AI-generated summaries.
		 *
		 * @param bool $available Whether the WordPress AI Client is available.
		 */
		return (bool) apply_filters( 'blogging_live_ai_summary_enabled', $available );
	}

	/**
	 * Generate a summary of a Blogging Live's coverage.
	 */
	public function generate( int $blogging_live_id ): string|WP_Error {
		if ( ! $this->is_available() ) {
			return new WP_Error( 'blogging_live_ai_unavailable', __( 'AI features are not available on this site.', 'blogging-live' ), [ 'status' => 501 ] );
		}

		$source = $this->source_text( $blogging_live_id );
		if ( '' === $source ) {
			return new WP_Error( 'blogging_live_summary_empty', __( 'There are no published updates to summarize yet.', 'blogging-live' ), [ 'status' => 400 ] );
		}

		/**
		 * Filters the instruction given to the AI model when it summarizes coverage.
		 *
		 * @param string $instruction      System instruction.
		 * @param int    $blogging_live_id Blogging Live ID.
		 */
		$instruction = (string) apply_filters(
			'blogging_live_summary_instruction',
			'You summarize live news coverage for readers who just arrived. Write two to four plain sentences that state what has happened so far, most important first, in the language of the updates. Use only facts present in the updates. Do not add headings, lists, markdown, or commentary.',
			$blogging_live_id
		);

		$prompt = wp_ai_client_prompt( sprintf( "Event: %s\n\nUpdates, oldest first:\n\n%s", get_the_title( $blogging_live_id ), $source ) )
			->using_system_instruction( $instruction )
			->using_temperature( 0.2 )
			->using_max_tokens( 400 );

		if ( ! $prompt->is_supported_for_text_generation() ) {
			return new WP_Error( 'blogging_live_ai_unsupported', __( 'No connected AI provider can generate text. Connect one under Settings → Connectors.', 'blogging-live' ), [ 'status' => 501 ] );
		}

		$text = $prompt->generate_text();
		if ( is_wp_error( $text ) ) {
			return $text;
		}

		$summary = trim( sanitize_textarea_field( (string) $text ) );

		return '' !== $summary ? $summary : new WP_Error( 'blogging_live_summary_failed', __( 'The AI provider returned an empty summary.', 'blogging-live' ), [ 'status' => 502 ] );
	}

	/**
	 * Key events, or the latest updates when none is marked, as dated plain text.
	 */
	public function source_text( int $blogging_live_id ): string {
		$posts      = $this->entries->feed( $blogging_live_id, [ 'per_page' => 50 ] )['entries'];
		$key_events = array_filter( $posts, static fn( WP_Post $post ): bool => (bool) get_post_meta( $post->ID, '_blogging_live_is_key_event', true ) );
		$selected   = $key_events ? $key_events : array_slice( $posts, 0, 15 );
		$lines      = [];

		foreach ( array_reverse( $selected ) as $post ) {
			$data    = $this->presenter->present( $post, false );
			$heading = trim( $data['published_gmt'] . ' ' . $data['title'] );
			$lines[] = $heading . "\n" . $data['content']['text'];
		}

		$text = trim( implode( "\n\n", $lines ) );

		// Keep the most recent coverage when the text is too long.
		return mb_strlen( $text ) > self::SOURCE_LIMIT ? mb_substr( $text, -self::SOURCE_LIMIT ) : $text;
	}

	/**
	 * Load the "Generate with AI" button on the Blogging Live edit screen.
	 */
	public function enqueue( string $hook_suffix ): void {
		if ( ! in_array( $hook_suffix, [ 'post.php', 'post-new.php' ], true ) || ! $this->is_available() ) {
			return;
		}

		$screen = get_current_screen();
		if ( ! $screen || PostTypes::BLOGGING_LIVE_POST_TYPE !== $screen->post_type ) {
			return;
		}

		wp_enqueue_script(
			'blogging-live-summary',
			BLOGGING_LIVE_URL . 'assets/js/summary.js',
			[ 'wp-api-fetch', 'wp-i18n' ],
			BLOGGING_LIVE_VERSION,
			true
		);
		wp_set_script_translations( 'blogging-live-summary', 'blogging-live', BLOGGING_LIVE_DIR . '/languages' );
	}
}
