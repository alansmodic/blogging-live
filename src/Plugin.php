<?php
/**
 * Main plugin coordinator.
 *
 * @package BloggingLive
 */

declare(strict_types=1);

namespace BloggingLive;

use BloggingLive\Features\Abilities;
use BloggingLive\Features\Admin;
use BloggingLive\Features\Assets;
use BloggingLive\Features\BlockBindings;
use BloggingLive\Features\Blocks;
use BloggingLive\Features\Cache;
use BloggingLive\Features\Capabilities;
use BloggingLive\Features\Editor;
use BloggingLive\Features\EntityFields;
use BloggingLive\Features\Frontend;
use BloggingLive\Features\Lifecycle;
use BloggingLive\Features\Metadata;
use BloggingLive\Features\PostTypes;
use BloggingLive\Features\RestApi;
use BloggingLive\Features\Seo;
use BloggingLive\Features\Settings;
use BloggingLive\Features\Summary;
use BloggingLive\Repositories\EntryRepository;
use BloggingLive\Repositories\BloggingLiveRepository;
use BloggingLive\Templates\TemplateLoader;

defined( 'ABSPATH' ) || exit;

final class Plugin {
	private static ?self $instance = null;

	/**
	 * Registered features.
	 *
	 * @var Feature[]
	 */
	private array $features = [];

	public static function instance(): self {
		if ( null === self::$instance ) {
			self::$instance = new self();
			self::$instance->boot();
		}

		return self::$instance;
	}

	private function boot(): void {
		load_plugin_textdomain( 'blogging-live', false, dirname( plugin_basename( BLOGGING_LIVE_FILE ) ) . '/languages' );

		$cache          = new Cache();
		$blogging_lives = new BloggingLiveRepository();
		$entries        = new EntryRepository( $cache );
		$templates      = new TemplateLoader();
		$presenter      = new EntryPresenter();
		$frontend       = new Frontend( $blogging_lives, $entries, $templates, $presenter );
		$summary        = new Summary( $entries, $presenter );
		$this->features = [
			new PostTypes(),
			new Metadata(),
			new Capabilities(),
			new Settings(),
			$cache,
			new Lifecycle( $blogging_lives, $entries, $cache ),
			new Admin( $blogging_lives ),
			new Editor( $blogging_lives ),
			new Assets(),
			$frontend,
			new Blocks( $frontend ),
			new RestApi( $blogging_lives, $entries, $frontend ),
			new Seo( $blogging_lives, $entries, $presenter ),
			$summary,
			new Abilities( $blogging_lives, $entries, $presenter, $summary ),
			new EntityFields(),
			new BlockBindings( $blogging_lives, $presenter ),
		];

		foreach ( $this->features as $feature ) {
			$feature->register();
		}

		do_action( 'blogging_live_loaded', $this );
	}

	public static function activate(): void {
		PostTypes::register_post_types();
		Capabilities::add_roles_caps();
		Settings::add_defaults();
		// Activation only, and required for self-hosted installs; on VIP this is
		// a no-op because activation hooks do not fire and rewrite rules are
		// flushed automatically on deploy.
		flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules
	}

	public static function deactivate(): void {
		flush_rewrite_rules(); // phpcs:ignore WordPressVIPMinimum.Functions.RestrictedFunctions.flush_rewrite_rules_flush_rewrite_rules -- Deactivation only; see activate().
	}
}
