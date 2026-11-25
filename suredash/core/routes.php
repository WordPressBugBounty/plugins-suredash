<?php
/**
 * Define the REST API routes.
 *
 * @package SureDash
 */

namespace SureDashboard\Core;

use SureDashboard\Core\Routers\Backend as BackendRoute;
use SureDashboard\Core\Routers\Dashboard as DashboardRoute;
use SureDashboard\Core\Routers\Emails;
use SureDashboard\Core\Routers\Misc as MiscRoute;
use SureDashboard\Core\Routers\Onboarding;
use SureDashboard\Core\Routers\Search as SearchRoute;
use SureDashboard\Core\Routers\Social_Logins;
use SureDashboard\Core\Routers\User as UserRoute;
use SureDashboard\Inc\Services\Router;
use SureDashboard\Inc\Traits\Get_Instance;
use SureDashboard\Inc\Utils\Helper;

if ( ! defined( 'ABSPATH' ) ) {
	exit; // Exit if accessed directly.
}

/**
 * Class CPTs.
 */
class Routes {
	use Get_Instance;

	/**
	 * SureDash post types whose core REST, search and comment responses follow SureDash access rules.
	 *
	 * @since 1.13.3
	 */
	private const SUREDASH_POST_TYPES = [ SUREDASHBOARD_POST_TYPE, SUREDASHBOARD_FEED_POST_TYPE, SUREDASHBOARD_SUB_CONTENT_POST_TYPE ];

	/**
	 * Constructor
	 *
	 * @since 1.0.0
	 */
	public function __construct() {
		$this->initialize_actions();

		add_action(
			'rest_api_init',
			static function (): void {
				if ( method_exists( Router::get_instance(), 'registerRoutes' ) ) {
					Router::get_instance()->registerRoutes();
				}
			}
		);

		// Filter restricted content from frontend REST search results.
		add_filter( 'rest_post_dispatch', [ $this, 'filter_search_results' ], 10, 3 );

		// Apply private community and post protection to the core portal, community-post and community-content REST routes.
		// Priority 9 runs before core's `_fields` trimming, so every item still carries its ID.
		add_filter( 'rest_post_dispatch', [ $this, 'filter_community_post_results' ], 9, 3 );
		add_filter( 'rest_post_dispatch', [ $this, 'filter_community_comment_results' ], 9, 3 );

		// Blank comments on SureDash posts the viewer cannot read. This sees the comment itself, so `_fields`, embeds and batch requests cannot skip it.
		add_filter( 'rest_prepare_comment', [ $this, 'hide_unreadable_comment' ], 10, 3 );
	}

	/**
	 * Init Hooks.
	 *
	 * @return void
	 * @since 1.0.0
	 */
	public function initialize_actions(): void {
		$this->register_rest_routes();
	}

	/**
	 * Return the rest response.
	 *
	 * @param mixed $response The response.
	 * @param int   $status The status code.
	 * @return \WP_Error|\WP_REST_Response
	 */
	public static function rest_response( $response, $status = 200 ) {
		if ( empty( $response ) ) {
			return new \WP_Error( 'no_space_found', __( 'Oops! Something wrong here...', 'suredash' ), [ 'status' => 404 ] );
		}

		// A handler that already built a WP_REST_Response owns its status code
		// (e.g. 400 for rejected input) — overwriting it here would turn every
		// handler error into a 200 the client reads as success.
		if ( $response instanceof \WP_REST_Response ) {
			return $response;
		}

		$response = rest_ensure_response( $response );

		// Only call set_status if the response is a WP_REST_Response instance.
		if ( $response instanceof \WP_REST_Response ) {
			$response->set_status( $status );
		}

		return $response;
	}

	/**
	 * Get SureDash routes.
	 *
	 * @return array<string, array<string, array<int, callable>>>
	 */
	public function get_suredash_routes(): array {
		return apply_filters(
			'suredash_rest_routes',
			[
				'/submit-topic/'                     => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'submit_post' ],
					'permission_callback' => 'user',
				],
				'/load-more-posts/'                  => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'load_more_posts' ],
					'permission_callback' => ! Helper::get_option( 'hidden_community' ) ? false : 'user',
				],
				'/load-more-comments/'               => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'load_more_comments' ],
					'permission_callback' => ! Helper::get_option( 'hidden_community' ) ? false : 'user',
				],
				'bookmark-item'                      => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'bookmark_item' ],
					'permission_callback' => 'user',
				],
				'update-user-profile'                => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'update_user_profile' ],
					'permission_callback' => 'user',
				],
				'send-test-email'                    => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'send_test_email' ],
					'permission_callback' => 'admin',
				],
				'post-quick-view'                    => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'post_quick_view' ],
					'permission_callback' => ! Helper::get_option( 'hidden_community' ) ? false : 'user',
				],
				'entity-reaction'                    => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'entity_reaction' ],
					'permission_callback' => 'user',
				],
				'summarize-post'                     => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'summarize_post' ],
					'permission_callback' => 'user',
				],
				'search-user'                        => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'search_user' ],
					'permission_callback' => 'user',
				],
				'search'                             => [
					'method'              => 'GET',
					'callback'            => [ SearchRoute::get_instance(), 'handle' ],
					// Public — server-side enforces visibility_scope so
					// guests only see content with no access restrictions.
					'permission_callback' => '',
					'args'                => [
						'q'         => [
							'required'          => true,
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_text_field',
						],
						'type'      => [
							'default'           => 'all',
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						],
						'page'      => [
							'default'           => 1,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'per_page'  => [
							'default'           => 5,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
						'orderby'   => [
							'default'           => 'date',
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						],
						'order'     => [
							'default'           => 'desc',
							'type'              => 'string',
							'sanitize_callback' => 'sanitize_key',
						],
						'portal_id' => [
							'default'           => 0,
							'type'              => 'integer',
							'sanitize_callback' => 'absint',
						],
					],
				],
				'post-reactor-data'                  => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'post_reactor_data' ],
					'permission_callback' => 'user',
				],
				'submit-comment'                     => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'submit_comment' ],
					'permission_callback' => 'user',
				],
				'edit-comment'                       => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'edit_comment' ],
					'permission_callback' => 'user',
				],
				'delete-comment/(?P<id>\d+)'         => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'delete_comment' ],
					'permission_callback' => 'user',
				],
				'edit-post'                          => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'edit_post' ],
					'permission_callback' => 'user',
				],
				'get-post/(?P<id>\d+)'               => [
					'method'              => 'GET',
					'callback'            => [ MiscRoute::get_instance(), 'get_post' ],
					'permission_callback' => 'user',
				],
				'delete-post/(?P<id>\d+)'            => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'delete_post' ],
					'permission_callback' => 'user',
				],
				'get-unread-counts'                  => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'get_unread_counts' ],
					'permission_callback' => 'user',
				],
				'mark-space-read'                    => [
					'method'              => 'POST',
					'callback'            => [ MiscRoute::get_instance(), 'mark_space_read' ],
					'permission_callback' => 'user',
				],
				'oembed'                             => [
					'method'              => 'GET',
					'callback'            => [ MiscRoute::get_instance(), 'get_oembed' ],
					'permission_callback' => 'user',
				],
				// Public: returns only the access group's configured restriction message/page (never the
				// locked item's real content), so guests/logged-out visitors see the same locked popup
				// as members instead of a failed request.
				'/restricted-preview/'               => [
					'method'              => 'GET',
					'callback'            => [ MiscRoute::get_instance(), 'get_restricted_preview' ],
					'permission_callback' => '',
				],

				// Calls which does not required callback permission_callback.
				'block-login'                        => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'block_login' ],
					'permission_callback' => '',
				],
				'block-login-forgot-password'        => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'block_login_forgot_password' ],
					'permission_callback' => '',
				],
				'block-register'                     => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'block_register' ],
					'permission_callback' => '',
				],
				'register-unique-username-and-email' => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'register_unique_username_and_email' ],
					'permission_callback' => '',
				],
				'login-form-facebook'                => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'login_form_facebook' ],
					'permission_callback' => '',
				],
				'login-form-google'                  => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'login_form_google' ],
					'permission_callback' => '',
				],
				'register-form-google'               => [
					'method'              => 'POST',
					'callback'            => [ Social_Logins::get_instance(), 'register_form_google' ],
					'permission_callback' => '',
				],
				// Backend Rest API's.
				'create-space'                       => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'create_space' ],
					'permission_callback' => 'admin',
				],
				'check-duplicate-space'              => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'check_duplicate_space_endpoint' ],
					'permission_callback' => 'admin',
				],
				'delete-space'                       => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'delete_space' ],
					'permission_callback' => 'admin',
				],
				'delete-sub-content'                 => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'delete_community_content' ],
					'permission_callback' => 'admin',
				],
				'create-space-group'                 => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'create_space_group' ],
					'permission_callback' => 'admin',
				],
				'update-space-group'                 => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_space_group' ],
					'permission_callback' => 'admin',
				],
				'delete-space-group'                 => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'delete_space_group' ],
					'permission_callback' => 'admin',
				],
				'update-item-order-by-group'         => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_item_order_by_group' ],
					'permission_callback' => 'admin',
				],
				'update-group-order'                 => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_group_order' ],
					'permission_callback' => 'admin',
				],
				'update-group-term'                  => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_group_term' ],
					'permission_callback' => 'admin',
				],
				'get-posts-list'                     => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_posts_list' ],
					'permission_callback' => 'admin',
				],
				'get-community-posts-list'           => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_community_posts_list' ],
					'permission_callback' => 'admin',
				],
				'get-post-meta'                      => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_post_meta' ],
					'permission_callback' => 'admin',
				],
				'get-post-content'                   => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_post_content' ],
					'permission_callback' => 'admin',
				],
				'get-group-meta'                     => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_group_meta' ],
					'permission_callback' => 'admin',
				],
				'get-internal-categories-list'       => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_internal_categories_list' ],
					'permission_callback' => 'admin',
				],
				'get-internal-category-posts'        => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_internal_category_posts' ],
					'permission_callback' => 'admin',
				],
				'save-settings'                      => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'save_settings' ],
					'permission_callback' => 'admin',
				],
				'update-user-notifications'          => [
					'method'              => 'POST',
					'callback'            => [ UserRoute::get_instance(), 'update_notifications' ],
					'permission_callback' => 'user',
				],
				'get-notifications'                  => [
					'method'              => 'GET',
					'callback'            => [ UserRoute::get_instance(), 'get_notifications' ],
					'permission_callback' => 'user',
				],
				'update-user-data'                   => [
					'method'              => 'POST',
					'callback'            => [ UserRoute::get_instance(), 'update_user_data' ],
					'permission_callback' => 'admin',
				],
				'dismiss-announcement'               => [
					'method'              => 'POST',
					'callback'            => [ \SureDashboard\Inc\Modules\Announcements\Announcements::get_instance(), 'mark_seen' ],
					'permission_callback' => 'admin',
				],
				'skip-onboarding'                    => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'skip_onboarding' ],
					'permission_callback' => 'admin',
				],
				'complete-onboarding'                => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'complete_onboarding' ],
					'permission_callback' => 'admin',
				],
				'process-onboarding'                 => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'process_onboarding' ],
					'permission_callback' => 'admin',
				],
				'ai-generate-portal'                 => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'ai_generate_portal' ],
					'permission_callback' => 'admin',
				],
				'ai-discover-credentials'            => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'ai_discover_credentials' ],
					'permission_callback' => 'admin',
				],
				'activate-plugin'                    => [
					'method'              => 'POST',
					'callback'            => [ Onboarding::get_instance(), 'activate_plugin' ],
					'permission_callback' => 'admin',
				],
				'content-action'                     => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'content_action' ],
					'permission_callback' => 'admin',
				],
				'duplicate-content'                  => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'duplicate_content' ],
					'permission_callback' => 'admin',
				],
				'get-compatible-spaces'              => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_compatible_spaces' ],
					'permission_callback' => 'admin',
				],
				'content-bulk-action'                => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'content_bulk_action' ],
					'permission_callback' => 'admin',
				],
				'dashboard-data'                     => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_dashboard_data' ],
					'permission_callback' => 'admin',
				],
				'member-stats'                       => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_member_stats' ],
					'permission_callback' => 'admin',
				],
				'posts-stats'                        => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_posts_stats' ],
					'permission_callback' => 'admin',
				],
				'comments-stats'                     => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_comments_stats' ],
					'permission_callback' => 'admin',
				],
				'update-comment-status'              => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_comment_status' ],
					'permission_callback' => 'admin',
				],
				'update-comment-status-bulk'         => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_comment_status_bulk' ],
					'permission_callback' => 'admin',
				],
				'/users'                             => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_users' ],
					'permission_callback' => 'admin',
				],
				'/access-groups'                     => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_access_groups' ],
					'permission_callback' => 'user',
				],
				'/users/(?P<id>\d+)'                 => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_user' ],
					'permission_callback' => 'admin',
				],
				'/users/(?P<id>\d+)/posts'           => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_user_posts' ],
					'permission_callback' => 'admin',
				],
				'/users/(?P<id>\d+)/comments'        => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_user_comments' ],
					'permission_callback' => 'admin',
				],
				'/icons/'                            => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_icon_library' ],
					'permission_callback' => 'admin',
				],
				// Email notification routes.
				'email-triggers'                     => [
					'method'              => 'GET',
					'callback'            => [ Emails::get_instance(), 'get_email_triggers' ],
					'permission_callback' => 'admin',
				],
				'email-triggers/add'                 => [
					'method'              => 'POST',
					'callback'            => [ Emails::get_instance(), 'add_email_trigger' ],
					'permission_callback' => 'admin',
				],
				'email-triggers/status'              => [
					'method'              => 'POST',
					'callback'            => [ Emails::get_instance(), 'update_trigger_status' ],
					'permission_callback' => 'admin',
				],
				'email-triggers/template'            => [
					'method'              => 'POST',
					'callback'            => [ Emails::get_instance(), 'update_trigger_template' ],
					'permission_callback' => 'admin',
				],
				'email-triggers/delete'              => [
					'method'              => 'POST',
					'callback'            => [ Emails::get_instance(), 'delete_email_trigger' ],
					'permission_callback' => 'admin',
				],
				'email-triggers/bulk-delete'         => [
					'method'              => 'POST',
					'callback'            => [ Emails::get_instance(), 'bulk_delete_email_triggers' ],
					'permission_callback' => 'admin',
				],
				'/emojis/'                           => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'get_emoji_library' ],
					'permission_callback' => 'admin',
				],
				'create-post-for-space'              => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'create_post_for_space' ],
					'permission_callback' => 'admin',
				],
				'update-content-settings'            => [
					'method'              => 'POST',
					'callback'            => [ BackendRoute::get_instance(), 'update_content_settings' ],
					'permission_callback' => 'admin',
				],
				'get-preview-url'                    => [
					'method'              => 'GET',
					'callback'            => [ BackendRoute::get_instance(), 'get_preview_url' ],
					'permission_callback' => 'admin',
				],
				// Dashboard routes.
				'learn-dismiss'                      => [
					'method'              => 'POST',
					'callback'            => [ DashboardRoute::get_instance(), 'dismiss_learn' ],
					'permission_callback' => 'admin',
				],
			]
		);
	}

	/**
	 * Register REST API routes.
	 *
	 * @return void
	 */
	public function register_rest_routes(): void {
		$sd_routes = $this->get_suredash_routes();

		foreach ( $sd_routes as $route => $route_data ) {
			$method              = $route_data['method'] ?? 'POST';
			$callback            = $route_data['callback'] ?? null;
			$permission_callback = $route_data['permission_callback'] ?? '';
			$args                = $route_data['args'] ?? [];
			$this->register_route( $method, $route, $callback, $permission_callback, $args ); // @phpstan-ignore-line
		}
	}

	/**
	 * Register route.
	 *
	 * @param string       $method Method.
	 * @param string       $route Route.
	 * @param array        $callback Callback.
	 * @param bool         $permission_callback Permission callback.
	 * @param array<mixed> $args Route arguments.
	 * @return void
	 * @since 0.0.2
	 * @phpstan-ignore-next-line
	 */
	public function register_route( $method, $route, $callback, $permission_callback = '', $args = [] ): void {
		sd_route()->addRoute(
			$method,
			$route,
			static function ( $request ) use ( $callback ) {
				// @phpstan-ignore-next-line
				return self::rest_response( call_user_func_array( $callback, [ $request ] ) );
			},
			$permission_callback, // @phpstan-ignore-line
			$args
		);
	}

	/**
	 * Filter restricted content from WordPress REST search results.
	 *
	 * Removes SureDash posts that the current user cannot access (protected
	 * by visibility_scope or SureMembers access groups) from the core
	 * /wp/v2/search endpoint response. Admins see all results.
	 *
	 * @param \WP_REST_Response $result  Response object.
	 * @param \WP_REST_Server   $server  Server instance.
	 * @param \WP_REST_Request  $request Request used to generate the response.
	 * @return \WP_REST_Response Filtered response.
	 * @since 1.8.1
	 */
	public function filter_search_results( $result, $server, $request ) {
		// Only filter post results of the core search endpoint; term and post-format IDs can match post IDs. Case-insensitive, as core matches REST routes case-insensitively.
		if ( stripos( $request->get_route(), '/wp/v2/search' ) !== 0 || $result->is_error() || $request['type'] !== 'post' ) {
			return $result;
		}

		// Admins see everything.
		if ( function_exists( 'suredash_is_user_manager' ) && suredash_is_user_manager() ) {
			return $result;
		}

		$data     = $result->get_data();
		$filtered = [];

		foreach ( $data as $item ) {
			// `subtype` is missing when `_fields` leaves it out, so check every ID. is_post_hidden() passes non-SureDash posts through.
			$post_id = absint( $item['id'] ?? 0 );
			if ( $post_id && $this->is_post_hidden( $post_id ) ) {
				continue;
			}

			$filtered[] = $item;
		}

		$result->set_data( $filtered );

		// Update total count in headers.
		$result->header( 'X-WP-Total', (string) count( $filtered ) );

		return $result;
	}

	/**
	 * Apply the private community and post protection rules to the core /wp/v2/portal, /wp/v2/community-post and /wp/v2/community-content routes.
	 *
	 * @param \WP_REST_Response $result  Response object.
	 * @param \WP_REST_Server   $server  Server instance.
	 * @param \WP_REST_Request  $request Request object.
	 * @return \WP_REST_Response Filtered response.
	 * @since 1.12.3
	 */
	public function filter_community_post_results( $result, $server, $request ) {
		if ( ! in_array( $request->get_method(), [ 'GET', 'HEAD' ], true ) || $result->is_error() ) {
			return $result;
		}

		$routes = array_filter( array_map( 'rest_get_route_for_post_type_items', self::SUREDASH_POST_TYPES ) );

		// Case-insensitive, as core matches REST routes case-insensitively.
		if ( ! $routes || ! preg_match( '#^(' . implode( '|', array_map( 'preg_quote', $routes ) ) . ')(/|$)#i', $request->get_route() ) || suredash_is_user_manager() ) {
			return $result;
		}

		$forbidden = rest_convert_error_to_response( new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'suredash' ), [ 'status' => rest_authorization_required_code() ] ) );

		if ( ! suredash_community_accessible() ) {
			return $forbidden;
		}

		$data = $result->get_data();

		// Single item. Check the post core served: core loads $request['id'], where a query or JSON `id` outranks the URL one. A HEAD response has no body.
		if ( isset( $request->get_url_params()['id'] ) ) {
			$item_id = absint( $data['id'] ?? $request['id'] );
			if ( ! $item_id || $this->is_post_hidden( $item_id ) ) {
				return $forbidden;
			}

			return $result;
		}

		// Collection.
		if ( is_array( $data ) ) {
			$filtered = array_values(
				array_filter(
					$data,
					function ( $item ) {
						return ! $this->is_post_hidden( absint( $item['id'] ?? 0 ) );
					}
				)
			);

			$result->set_data( $filtered );
		}

		return $result;
	}

	/**
	 * Replace a core REST comment with a hidden marker when its SureDash post is not readable by the viewer.
	 * Comments on other post types are left to core.
	 *
	 * @param \WP_REST_Response $response Prepared comment response.
	 * @param \WP_Comment       $comment  Comment object.
	 * @param \WP_REST_Request  $request  Request object.
	 * @return \WP_REST_Response Original response, or the hidden marker.
	 * @since 1.12.3
	 */
	public function hide_unreadable_comment( $response, $comment, $request ) {
		// Reads only. A write response must reflect the write, not turn into an error after it happened.
		if ( $request->get_method() !== 'GET' || suredash_is_user_manager() || ! $this->is_post_hidden( absint( $comment->comment_post_ID ) ) ) {
			return $response;
		}

		return new \WP_REST_Response( [ 'suredash_hidden' => true ] );
	}

	/**
	 * Remove hidden comments from /wp/v2/comments lists, and refuse a hidden single comment.
	 *
	 * @param \WP_REST_Response $result  Response object.
	 * @param \WP_REST_Server   $server  Server instance.
	 * @param \WP_REST_Request  $request Request object.
	 * @return \WP_REST_Response Filtered response.
	 * @since 1.12.3
	 */
	public function filter_community_comment_results( $result, $server, $request ) {
		if ( stripos( $request->get_route(), '/wp/v2/comments' ) !== 0 || $request->get_method() !== 'GET' || $result->is_error() ) {
			return $result;
		}

		$data = $result->get_data();

		// Single comment.
		if ( ! empty( $data['suredash_hidden'] ) ) {
			return rest_convert_error_to_response( new \WP_Error( 'rest_forbidden', __( 'Sorry, you are not allowed to do that.', 'suredash' ), [ 'status' => rest_authorization_required_code() ] ) );
		}

		// Collection.
		if ( is_array( $data ) && wp_is_numeric_array( $data ) ) {
			$visible = static function ( $item ) {
				return empty( $item['suredash_hidden'] );
			};

			$result->set_data( array_values( array_filter( $data, $visible ) ) );
		}

		return $result;
	}

	/**
	 * Whether this SureDash post, and its comments, must be hidden from the current viewer. Cached per post for the request.
	 *
	 * @param int $post_id Post ID.
	 * @return bool
	 * @since 1.12.3
	 */
	private function is_post_hidden( $post_id ) {
		static $hidden = [];

		$key = get_current_user_id() . ':' . $post_id;
		if ( ! isset( $hidden[ $key ] ) ) {
			$post_type      = get_post_type( $post_id );
			$hidden[ $key ] = in_array( $post_type, self::SUREDASH_POST_TYPES, true )
				&& ( ! suredash_community_accessible() || suredash_is_post_protected( $post_id )
					|| ( ! suredash_can_read_post( $post_id ) && ! current_user_can( 'edit_post', $post_id ) )
					|| ( $post_type !== SUREDASHBOARD_POST_TYPE && ! empty( suredash_sm_item_action( $post_id ) ) )
					|| $this->is_parent_space_hidden( $post_id, $post_type ) );
		}

		return $hidden[ $key ];
	}

	/**
	 * Whether the space a feed post belongs to, or the course or space a lesson, resource or event belongs to,
	 * is hidden from the current viewer. A lesson is checked against both its course and its space.
	 * An unreadable (draft, private or password protected) parent always hides the item; otherwise a
	 * SureMembers per-item exception ('show') keeps the item open, as on the frontend.
	 *
	 * @param int    $post_id   Post ID.
	 * @param string $post_type Post type.
	 * @return bool
	 * @since 1.13.3
	 */
	private function is_parent_space_hidden( $post_id, $post_type ) {
		if ( $post_type === SUREDASHBOARD_FEED_POST_TYPE ) {
			$space_ids = [ sd_get_space_id_by_post( $post_id ) ];
		} elseif ( $post_type === SUREDASHBOARD_SUB_CONTENT_POST_TYPE ) {
			$space_ids = [ sd_get_post_meta( $post_id, 'belong_to_course', true ), sd_get_post_meta( $post_id, 'space_id', true ) ];
		} else {
			return false;
		}

		$item_shown = null;
		foreach ( array_unique( array_filter( array_map( 'absint', $space_ids ) ) ) as $space_id ) {
			if ( get_post_type( $space_id ) !== SUREDASHBOARD_POST_TYPE ) {
				continue;
			}

			if ( ! suredash_can_read_post( $space_id ) ) {
				return true;
			}

			if ( $this->is_post_hidden( $space_id ) ) {
				$item_shown = $item_shown ?? suredash_sm_item_state( $post_id ) === 'show';
				if ( ! $item_shown ) {
					return true;
				}
			}
		}

		return false;
	}
}
