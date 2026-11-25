<?php
/**
 * Portals CPTs Initialize.
 *
 * @package SureDash
 */

namespace SureDashboard\Core;

use SureDashboard\Inc\Traits\Get_Instance;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class CPTs.
 */
class CPTs {
	use Get_Instance;

	/**
	 * Option holding the signature of the rewrite rules from the last flush.
	 *
	 * @since 1.13.0
	 */
	public const REWRITE_SIGNATURE_OPTION = 'suredash_rewrite_signature';

	/**
	 * Whether an Action Scheduler job is running, whatever runner started it.
	 *
	 * @since 1.13.3
	 * @var bool
	 */
	private $doing_background_job = false;

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->initialize_hooks();
	}

	/**
	 * Init Hooks.
	 *
	 * @since 1.0.0
	 * @return void
	 */
	public function initialize_hooks(): void {
		$this->register_all_cpt();
		add_action( 'wp_loaded', [ $this, 'maybe_flush_rewrite_rules' ] );

		// Private community: keep SureDash posts out of every secondary query a guest can reach.
		add_action( 'pre_get_posts', [ $this, 'hide_private_post_types' ] );
		add_filter( 'posts_where', [ $this, 'exclude_private_post_types_where' ], 10, 2 );

		// Background jobs (email notifications) run with no logged-in user and must still see posts.
		add_action( 'action_scheduler_before_execute', [ $this, 'start_background_job' ] );
		add_action( 'action_scheduler_after_execute', [ $this, 'end_background_job' ] );
		add_action( 'action_scheduler_failed_execution', [ $this, 'end_background_job' ] );
	}

	/**
	 * Mark the start of an Action Scheduler job.
	 *
	 * @since 1.13.3
	 * @return void
	 */
	public function start_background_job(): void {
		$this->doing_background_job = true;
	}

	/**
	 * Mark the end of an Action Scheduler job.
	 *
	 * @since 1.13.3
	 * @return void
	 */
	public function end_background_job(): void {
		$this->doing_background_job = false;
	}

	/**
	 * Remove SureDash post types from a query that asks for them by name.
	 *
	 * Runs for `suppress_filters` queries (get_posts()) too, which skip posts_where.
	 *
	 * @param \WP_Query $query Query instance.
	 * @since 1.13.3
	 * @return void
	 */
	public function hide_private_post_types( $query ): void {
		// The is_main_query() check repeats the one in should_hide_private_post_types() for the VIP PreGetPosts sniff.
		if ( $query->is_main_query() || ! $this->should_hide_private_post_types( $query ) ) {
			return;
		}

		$post_type = $query->get( 'post_type' );

		// 'any' already skips SureDash types (they are `exclude_from_search`).
		if ( $post_type === 'any' ) {
			return;
		}

		if ( empty( $post_type ) ) {
			// WordPress fills an empty post_type from the queried taxonomy, so a SureDash
			// taxonomy query returns SureDash posts even when posts_where is skipped.
			$queried_taxonomies = $query->tax_query instanceof \WP_Tax_Query ? array_keys( $query->tax_query->queried_terms ) : [];
			if ( ! array_intersect( $queried_taxonomies, [ SUREDASHBOARD_TAXONOMY, SUREDASHBOARD_FEED_TAXONOMY ] ) ) {
				return;
			}
		} else {
			$requested = (array) $post_type;
			$allowed   = array_values( array_diff( $requested, suredash_private_post_types() ) );

			if ( count( $allowed ) === count( $requested ) ) {
				return;
			}

			if ( ! empty( $allowed ) ) {
				$query->set( 'post_type', $allowed );
				return;
			}
		}

		// Only SureDash posts were asked for: return nothing. WP_Query lets p, page_id and
		// attachment_id override post__in, and get_posts() skips posts_where, so clear them too.
		$query->set( 'post__in', [ 0 ] );
		$query->set( 'p', 0 );
		$query->set( 'page_id', 0 );
		$query->set( 'attachment_id', 0 );
	}

	/**
	 * Exclude SureDash post types at SQL level, whatever the query asked for.
	 *
	 * Covers 'any', taxonomy queries, author archives and queries changed by other plugins.
	 *
	 * @param string    $where WHERE clause.
	 * @param \WP_Query $query Query instance.
	 * @since 1.13.3
	 * @return string
	 */
	public function exclude_private_post_types_where( $where, $query ) {
		if ( ! $this->should_hide_private_post_types( $query ) ) {
			return $where;
		}

		global $wpdb;

		$types        = suredash_private_post_types();
		$placeholders = implode( ', ', array_fill( 0, count( $types ), '%s' ) );

		// phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare -- Placeholders are built above.
		return $where . $wpdb->prepare( " AND {$wpdb->posts}.post_type NOT IN ( {$placeholders} )", $types );
	}

	/**
	 * Flush rewrite rules only when the registered rules changed.
	 *
	 * The stored rules go stale when a portal slug, a post type, an endpoint, a
	 * content type or the plugin version changes, which shows as 404s on portal pages (#691).
	 * Flushing on every request fixed that but wrote the rules to the database
	 * on every page load. Instead, hash the rules registered on this request and
	 * flush once when the hash differs from the one saved with the last flush.
	 *
	 * @since 1.13.0
	 * @return void
	 */
	public function maybe_flush_rewrite_rules(): void {
		global $wp_rewrite;

		if ( ! $wp_rewrite instanceof \WP_Rewrite ) {
			return;
		}

		// Only SureDash's own rules: other plugins may add theirs in some
		// contexts only, which would change the hash between requests. Every
		// portal rule targets the portal post type; `suredash-resource-id` is
		// the Pro resource download rule.
		$own_rule_pattern = '/post_type=' . preg_quote( SUREDASHBOARD_POST_TYPE, '/' ) . '(&|$)|suredash-resource-id=/';
		$own_rules        = array_filter(
			$wp_rewrite->extra_rules_top + $wp_rewrite->extra_rules,
			static function( $target ) use ( $own_rule_pattern ) {
				return is_string( $target ) && preg_match( $own_rule_pattern, $target );
			}
		);
		$own_permastructs = array_intersect_key(
			$wp_rewrite->extra_permastructs,
			array_flip( [ SUREDASHBOARD_POST_TYPE, SUREDASHBOARD_TAXONOMY, SUREDASHBOARD_FEED_POST_TYPE, SUREDASHBOARD_FEED_TAXONOMY, SUREDASHBOARD_SUB_CONTENT_POST_TYPE ] )
		);

		$signature = md5(
			(string) wp_json_encode(
				[
					SUREDASHBOARD_VER,
					defined( 'SUREDASH_PRO_VER' ) ? SUREDASH_PRO_VER : '',
					$wp_rewrite->permalink_structure,
					$own_rules,
					$own_permastructs,
					// Content type slugs feed the rewrite_rules_array filter in RewriteRules.
					suredash_all_content_types( true ),
				]
			)
		);

		// A missing rules option is rebuilt by WordPress itself on the next
		// request, and it is empty by design with plain permalinks.
		// Missing or changed SureDash rules are repaired even when the signature
		// matches: another plugin may have flushed on a request without SureDash.
		$saved_signature = get_option( self::REWRITE_SIGNATURE_OPTION );
		$rules_missing   = $this->own_rules_missing( $own_rules );
		if ( $saved_signature === $signature && ! $rules_missing ) {
			return;
		}

		// A cleared signature (settings save, activation) rebuilds now, so new
		// slugs work on first load. Other changes wait for a wp-admin page: a front
		// end request can lack plugins (per-page loaders), and a flush would drop
		// their rules.
		$signature_cleared = $saved_signature === false;
		$is_admin_page     = is_admin() && ! wp_doing_ajax();
		if ( ! $signature_cleared && ! $is_admin_page && ! $rules_missing ) {
			return;
		}

		flush_rewrite_rules( false );
		update_option( self::REWRITE_SIGNATURE_OPTION, $signature, true );
	}

	/**
	 * Register CPT routes.
	 *
	 * @since 1.0.0
	 */
	public function register_all_cpt(): void {
		$codes_namespace = 'SureDashboard\Core\CPT\\';

		$controllers = [
			$codes_namespace . 'Portal',
			$codes_namespace . 'Posts',
			$codes_namespace . 'Content',
		];

		foreach ( $controllers as $controller ) {
			$instance = $controller::get_instance();
			if ( method_exists( $instance, 'create_cpt_n_taxonomy' ) ) {
				$instance->create_cpt_n_taxonomy();
			}
		}
	}

	/**
	 * Whether this query must not return SureDash posts.
	 *
	 * True for a guest on a private community, on front-end, REST and AJAX requests
	 * (guests reach admin-ajax.php through `wp_ajax_nopriv_*` handlers).
	 * The main query is left to Renderer::redirect_to_login(), which sends the
	 * guest to the login page, so shared post links still land after login.
	 * Admin screens, cron, WP-CLI and Action Scheduler jobs are left alone:
	 * background jobs such as email notifications run without a logged-in
	 * user and must still see posts.
	 *
	 * @param mixed $query Query to check.
	 * @since 1.13.3
	 * @return bool
	 */
	private function should_hide_private_post_types( $query ): bool {
		if ( ! $query instanceof \WP_Query || $query->is_main_query() ) {
			return false;
		}

		if ( ( is_admin() && ! wp_doing_ajax() ) || wp_doing_cron() || ( defined( 'WP_CLI' ) && WP_CLI ) || $this->doing_background_job ) {
			return false;
		}

		/**
		 * Filters whether a query hides SureDash posts from the current visitor.
		 *
		 * Lets a guest flow that must read SureDash posts before login (for example
		 * a webhook or a registration callback) opt out for its own query.
		 *
		 * @since 1.13.3
		 *
		 * @param bool      $hide  True to hide SureDash posts from this query.
		 * @param \WP_Query $query Query instance.
		 */
		return (bool) apply_filters( 'suredash_hide_private_post_types', ! suredash_community_accessible(), $query );
	}

	/**
	 * Whether any of SureDash's own rules is missing from the stored rules, or
	 * stored with a different target.
	 *
	 * @param array<string, string> $own_rules SureDash rules registered on this request.
	 * @return bool
	 * @since 1.13.0
	 */
	private function own_rules_missing( $own_rules ): bool {
		$stored_rules = get_option( 'rewrite_rules' );
		if ( ! is_array( $stored_rules ) ) {
			return false;
		}

		return ! empty( array_diff_assoc( $own_rules, $stored_rules ) );
	}
}
