<?php
/**
 * Abilities API tests (WordPress 6.9+).
 *
 * @package BloggingLive
 */

declare(strict_types=1);

use BloggingLive\Features\Abilities;
use BloggingLive\Tests\TestCase;

final class AbilitiesTest extends TestCase {
	public function set_up(): void {
		parent::set_up();

		if ( ! function_exists( 'wp_get_ability' ) ) {
			$this->markTestSkipped( 'The Abilities API requires WordPress 6.9 or later.' );
		}
	}

	public function test_abilities_are_registered_in_their_category(): void {
		foreach ( [ 'get-blogging-live', 'add-entry', 'update-entry', 'set-status' ] as $name ) {
			$ability = wp_get_ability( 'blogging-live/' . $name );
			$this->assertNotNull( $ability, $name );
			$this->assertSame( Abilities::CATEGORY, $ability->get_category() );
		}
	}

	public function test_get_blogging_live_by_host_respects_visibility(): void {
		[ $host_id, $blogging_live_id ] = $this->create_blogging_live( 'draft' );
		$this->create_entry( $blogging_live_id, [ 'post_title' => 'First' ] );
		$ability = wp_get_ability( 'blogging-live/get-blogging-live' );

		$result = $ability->execute( [ 'post_id' => $host_id ] );
		$this->assertIsArray( $result );
		$this->assertSame( $blogging_live_id, $result['id'] );
		$this->assertSame( 'First', $result['entries'][0]['title'] );
		$this->assertFalse( $result['is_public'] );

		// Readers cannot see coverage under a draft host.
		wp_set_current_user( 0 );
		$this->assertWPError( $ability->execute( [ 'post_id' => $host_id ] ) );
	}

	public function test_add_entry_publishes_plain_text_as_paragraph_blocks(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();

		$result = wp_get_ability( 'blogging-live/add-entry' )->execute(
			[
				'blogging_live_id' => $blogging_live_id,
				'title'            => 'Turnout',
				'content'          => "Turnout is up.\n\nCounting continues.",
				'is_key_event'     => true,
			]
		);

		$this->assertIsArray( $result );
		$this->assertSame( 'publish', $result['status'] );
		$this->assertTrue( $result['is_key_event'] );

		$entry = get_post( $result['id'] );
		$this->assertSame( $blogging_live_id, $entry->post_parent );
		$this->assertSame( 2, substr_count( $entry->post_content, '<!-- wp:paragraph -->' ) );
	}

	public function test_add_entry_requires_publish_capability_to_publish(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$ability                = wp_get_ability( 'blogging-live/add-entry' );
		$author_id              = self::factory()->user->create( [ 'role' => 'author' ] );
		$input                  = [
			'blogging_live_id' => $blogging_live_id,
			'content'          => 'Update',
		];

		// Authors receive no Blogging Live capabilities by default.
		wp_set_current_user( $author_id );
		$this->assertWPError( $ability->execute( $input ) );

		wp_set_current_user( 0 );
		$this->assertWPError( $ability->execute( $input ) );
	}

	public function test_update_entry_changes_only_given_fields(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$entry_id               = $this->create_entry( $blogging_live_id, [ 'post_title' => 'Original' ] );

		$result = wp_get_ability( 'blogging-live/update-entry' )->execute(
			[
				'id'        => $entry_id,
				'is_pinned' => true,
			]
		);

		$this->assertIsArray( $result );
		$this->assertTrue( $result['is_pinned'] );
		$this->assertSame( 'Original', get_post( $entry_id )->post_title );
	}

	public function test_set_status(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$ability                = wp_get_ability( 'blogging-live/set-status' );

		$result = $ability->execute(
			[
				'id'     => $blogging_live_id,
				'status' => 'live',
			]
		);
		$this->assertSame( 'live', $result['status'] );
		$this->assertSame( 'live', get_post_meta( $blogging_live_id, '_blogging_live_status', true ) );

		$this->assertWPError(
			$ability->execute(
				[
					'id'     => $blogging_live_id,
					'status' => 'paused',
				]
			)
		);
	}

	public function test_add_entry_flags_are_saved_before_publish_hooks(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$seen                   = [];
		$listener               = static function ( int $entry_id ) use ( &$seen ): void {
			$seen[] = [
				(bool) get_post_meta( $entry_id, '_blogging_live_is_key_event', true ),
				get_post_meta( $entry_id, '_blogging_live_author_ids', true ),
			];
		};
		add_action( 'blogging_live_entry_published', $listener );

		wp_get_ability( 'blogging-live/add-entry' )->execute(
			[
				'blogging_live_id' => $blogging_live_id,
				'content'          => 'Winner declared.',
				'is_key_event'     => true,
			]
		);
		remove_action( 'blogging_live_entry_published', $listener );

		$this->assertSame( [ [ true, [ $this->editor_id ] ] ], $seen );
	}

	public function test_only_read_abilities_are_public(): void {
		// Gate on the version, not on the flag: if detection breaks on 7.1+, this must fail.
		if ( version_compare( $GLOBALS['wp_version'], '7.1-alpha', '<' ) ) {
			$this->markTestSkipped( 'The public ability flag requires WordPress 7.1 or later.' );
		}

		$meta = wp_get_ability( 'blogging-live/get-blogging-live' )->get_meta();
		$this->assertArrayHasKey( 'public', $meta );
		$this->assertTrue( $meta['public'] );
		foreach ( [ 'add-entry', 'update-entry', 'set-status' ] as $name ) {
			$this->assertFalse( wp_get_ability( 'blogging-live/' . $name )->get_meta()['public'], $name );
		}
	}

	public function test_update_entry_with_post_fields_and_flags_refreshes_once(): void {
		[ , $blogging_live_id ] = $this->create_blogging_live();
		$entry_id               = $this->create_entry( $blogging_live_id );
		$changes                = 0;
		// Count only this entry: refreshes queued by earlier tests can flush here too.
		$count = static function ( int $changed_id ) use ( &$changes, $entry_id ): void {
			if ( $changed_id === $entry_id ) {
				++$changes;
			}
		};
		add_action( 'blogging_live_entry_changed', $count );

		$result = wp_get_ability( 'blogging-live/update-entry' )->execute(
			[
				'id'        => $entry_id,
				'title'     => 'Corrected',
				'is_pinned' => true,
			]
		);
		// The meta change queued a shutdown refresh; the save must have cleared it.
		$this->flush_pending_refreshes();
		remove_action( 'blogging_live_entry_changed', $count );

		$this->assertTrue( $result['is_pinned'] );
		$this->assertSame( 'Corrected', get_post( $entry_id )->post_title );
		$this->assertSame( 1, $changes );
	}

	public function test_to_blocks_keeps_block_markup(): void {
		$blocks = '<!-- wp:heading --><h2>Result</h2><!-- /wp:heading -->';
		$this->assertSame( $blocks, Abilities::to_blocks( $blocks ) );
	}
}
