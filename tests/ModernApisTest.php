<?php
/**
 * Interactivity markup, block bindings, summaries, and entity fields.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

use BloggingLive\Features\BlockBindings;
use BloggingLive\Features\EntityFields;
use BloggingLive\Features\Frontend;
use BloggingLive\Features\Summary;
use BloggingLive\Tests\TestCase;

final class ModernApisTest extends TestCase {
	public function test_render_adds_interactivity_directives(): void {
		[ $host_id ] = $this->create_blogging_live();

		$html = do_shortcode( '[blogging-live post_id="' . $host_id . '"]' );
		$tags = new WP_HTML_Tag_Processor( $html );

		$this->assertTrue( $tags->next_tag( [ 'class_name' => 'blogging-live' ] ) );
		$this->assertSame( 'blogging-live', $tags->get_attribute( 'data-wp-interactive' ) );
		$context = json_decode( (string) $tags->get_attribute( 'data-wp-context' ), true );
		$this->assertSame( 'scheduled', $context['status'] );
		$this->assertTrue( $context['olderHidden'] );

		$this->assertTrue( $tags->next_tag( [ 'class_name' => 'blogging-live__new-updates' ] ) );
		$this->assertSame( 'actions.showPending', $tags->get_attribute( 'data-wp-on--click' ) );
		$this->assertTrue( $tags->next_tag( [ 'class_name' => 'blogging-live__load-older' ] ) );
		$this->assertSame( 'actions.loadOlder', $tags->get_attribute( 'data-wp-on--click' ) );
	}

	public function test_directives_apply_to_overridden_templates_by_class_name(): void {
		$html = Frontend::add_directives(
			'<div class="custom blogging-live" data-endpoint="/feed"><em class="blogging-live__message"></em></div>',
			[ 'status' => 'live' ]
		);

		$this->assertStringContainsString( 'data-wp-interactive="blogging-live"', $html );
		$this->assertStringContainsString( 'data-wp-text="context.message"', $html );
	}

	public function test_summary_is_rendered_escaped(): void {
		[ $host_id, $blogging_live_id ] = $this->create_blogging_live();
		// The meta sanitizer strips tags; quotes survive it and must be escaped on output.
		update_post_meta( $blogging_live_id, Summary::META_KEY, 'Polls <b>closed</b> "early".' );

		$html = do_shortcode( '[blogging-live post_id="' . $host_id . '"]' );

		$this->assertStringContainsString( '<p class="blogging-live__summary">Polls closed &quot;early&quot;.</p>', $html );
	}

	public function test_summary_source_prefers_key_events(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$this->create_entry( $blogging_live_id, [ 'post_content' => 'Routine update.' ] );
		$key_id = $this->create_entry( $blogging_live_id, [ 'post_content' => 'Winner declared.' ] );
		update_post_meta( $key_id, '_blogging_live_is_key_event', true );

		$summary = $this->summary();
		$source  = $summary->source_text( $blogging_live_id );

		$this->assertStringContainsString( 'Winner declared.', $source );
		$this->assertStringNotContainsString( 'Routine update.', $source );
	}

	public function test_summary_reports_when_ai_is_unavailable(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		add_filter( 'blogging_live_ai_summary_enabled', '__return_false' );

		$result = $this->summary()->generate( $blogging_live_id );

		$this->assertWPError( $result );
		$this->assertSame( 'blogging_live_ai_unavailable', $result->get_error_code() );
	}

	public function test_event_binding_hides_private_coverage(): void {
		[ $host_id, $blogging_live_id ] = $this->create_blogging_live();
		update_post_meta( $blogging_live_id, '_blogging_live_status', 'live' );
		$bindings = $this->bindings();

		$this->assertSame( 'Live', $bindings->event_value( [ 'key' => 'status_label' ], $this->block_for( $host_id ) ) );
		$this->assertNull( $bindings->event_value( [ 'key' => 'unknown' ], $this->block_for( $host_id ) ) );

		[ $draft_host_id ] = $this->create_blogging_live( 'draft' );
		wp_set_current_user( 0 );
		$this->assertNull( $bindings->event_value( [ 'key' => 'status_label' ], $this->block_for( $draft_host_id ) ) );
	}

	public function test_entry_binding_returns_dates_for_the_date_block(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$entry_id               = $this->create_entry( $blogging_live_id, [ 'post_date_gmt' => '2026-11-03 20:00:00' ] );

		$this->assertSame( '2026-11-03T20:00:00+00:00', $this->bindings()->entry_value( [ 'key' => 'published' ], $this->block_for( $entry_id ) ) );
	}

	public function test_entity_fields_registered_on_supported_versions(): void {
		if ( ! function_exists( 'wp_get_registered_entity_fields' ) ) {
			$this->markTestSkipped( 'The Entity Fields API requires WordPress 7.2 or later.' );
		}

		$ids = wp_list_pluck( wp_get_registered_entity_fields( 'postType', 'blogging_live_entry' ), 'id' );
		$this->assertContains( 'blogging_live_is_pinned', $ids );
		$this->assertContains( 'blogging_live_parent', $ids );
		$this->assertContains( 'blogging_live_enabled', wp_list_pluck( wp_get_registered_entity_fields( 'postType', 'post' ), 'id' ) );
		$this->assertTrue( EntityFields::is_supported() );
	}

	public function test_theme_can_opt_out_of_entity_fields(): void {
		if ( ! function_exists( 'wp_get_registered_entity_fields' ) ) {
			$this->markTestSkipped( 'The Entity Fields API requires WordPress 7.2 or later.' );
		}

		// The registry fills once per request, and only while it fires
		// wp_entity_fields_api_init itself, so reset it to make the next read
		// run the plugin's callbacks with a filter added after plugins_loaded,
		// as a theme would.
		$instance = new ReflectionProperty( 'WP_Entity_Fields_Registry', 'instance' );
		$instance->setValue( null, null );
		add_filter( 'blogging_live_use_entity_fields', '__return_false' );

		try {
			$entry_ids = wp_list_pluck( wp_get_registered_entity_fields( 'postType', 'blogging_live_entry' ), 'id' );
			$host_ids  = wp_list_pluck( wp_get_registered_entity_fields( 'postType', 'post' ), 'id' );

			$this->assertNotContains( 'blogging_live_is_pinned', $entry_ids );
			$this->assertNotContains( 'blogging_live_parent', $entry_ids );
			$this->assertNotContains( 'blogging_live_enabled', $host_ids );
			// Editor passes this to editor.js, which then renders its own controls.
			$this->assertFalse( EntityFields::is_supported() );
		} finally {
			remove_filter( 'blogging_live_use_entity_fields', '__return_false' );
			$instance->setValue( null, null );
		}
	}

	private function summary(): Summary {
		$entries = new BloggingLive\Repositories\EntryRepository( new BloggingLive\Features\Cache() );
		return new Summary( $entries, new BloggingLive\EntryPresenter() );
	}

	private function bindings(): BlockBindings {
		return new BlockBindings( new BloggingLive\Repositories\BloggingLiveRepository(), new BloggingLive\EntryPresenter() );
	}

	private function block_for( int $post_id ): WP_Block {
		$block = new WP_Block(
			[
				'blockName'    => 'core/paragraph',
				'attrs'        => [],
				'innerBlocks'  => [],
				'innerHTML'    => '<p></p>',
				'innerContent' => [ '<p></p>' ],
			]
		);

		// Core passes postId to bound blocks; set it directly for the unit under test.
		$block->context = [ 'postId' => $post_id ];

		return $block;
	}
}
