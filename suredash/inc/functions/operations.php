<?php
/**
 * Markup functions.
 *
 * @package SureDash
 * @since 0.0.2
 */

// Exit if accessed directly.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

use SureDashboard\Inc\Utils\Helper;

/**
 * Normalize a read-cache key: a post ID, or a named scope such as 'spaces' or 'forum:108'.
 *
 * @param int|string $key Post ID or named scope.
 * @return string
 * @since 1.13.2
 */
function sd_read_cache_key( $key ) {
	return is_numeric( $key ) ? (string) absint( $key ) : (string) $key;
}

/**
 * Get the current read-cache version of a post (or of a named scope such as 'spaces').
 *
 * The version lives in the object cache, never in the database. Any change to the post
 * sets a new version (see sd_read_cache_bump()), so data saved under an older version
 * is ignored on the next read.
 *
 * @param int|string $post_id Post ID or named scope.
 * @return string
 * @since 1.13.2
 */
function sd_read_cache_version( $post_id ) {
	$key     = 'ver:' . sd_read_cache_key( $post_id );
	$version = wp_cache_get( $key, SUREDASHBOARD_READ_CACHE_GROUP );

	if ( $version === false ) {
		$version = microtime();

		// Another request may have created the version first; use theirs. If the cache
		// cannot store it at all, keep this fresh version so no shared data matches it.
		if ( ! wp_cache_add( $key, $version, SUREDASHBOARD_READ_CACHE_GROUP, HOUR_IN_SECONDS ) ) {
			$existing = wp_cache_get( $key, SUREDASHBOARD_READ_CACHE_GROUP );
			$version  = $existing === false ? $version : $existing;
		}
	}

	return (string) $version;
}

/**
 * Set a new read-cache version for a post (or a named scope), so its cached reads are ignored from now on.
 *
 * Also hooked to term relationship changes, which pass the post ID first.
 *
 * @param int|string $post_id Post ID or named scope.
 * @return void
 * @since 1.13.2
 */
function sd_read_cache_bump( $post_id ): void {
	wp_cache_set( 'ver:' . sd_read_cache_key( $post_id ), microtime(), SUREDASHBOARD_READ_CACHE_GROUP, HOUR_IN_SECONDS );
}

/**
 * Set a new read-cache version when a post is saved, deleted or its cache is cleaned.
 *
 * A change to a space (create, status change, trash, delete) can change which space shows
 * a forum, so it also resets the cached forum-to-space answers.
 *
 * @param int           $post_id Post ID.
 * @param \WP_Post|null $post    Post object, when the hook passes one.
 * @return void
 * @since 1.13.2
 */
function sd_read_cache_bump_on_post_change( $post_id, $post = null ): void {
	sd_read_cache_bump( $post_id );

	$post_type = $post instanceof \WP_Post ? $post->post_type : get_post_type( $post_id );
	if ( $post_type === SUREDASHBOARD_POST_TYPE ) {
		sd_read_cache_bump( 'spaces' );
	}
}

/**
 * Set a new read-cache version when post meta is added, updated or deleted.
 *
 * @param int|array<int> $meta_ids  Meta ID(s), unused.
 * @param int            $object_id Post ID. 0 when one meta key is deleted from all posts.
 * @param string         $meta_key  Meta key.
 * @return void
 * @since 1.13.2
 */
function sd_read_cache_bump_on_meta_change( $meta_ids, $object_id, $meta_key = '' ): void {
	// A space's forum link changed, so the cached forum-to-space answers may be wrong.
	if ( $meta_key === 'feed_group_id' ) {
		sd_read_cache_bump( 'spaces' );
	}

	// No post ID when one key is deleted from all posts, see sd_read_cache_bump_on_meta_delete_all().
	if ( $object_id ) {
		sd_read_cache_bump( $object_id );
	}
}

/**
 * Set a new read-cache version for every post that has a meta key about to be deleted from all posts.
 *
 * The delete_post_meta_by_key() function gives no post ID, so the posts are looked up before their rows go.
 * Not every object cache can flush one group, so each post gets its own new version instead.
 *
 * @param array<int> $meta_ids  Meta IDs, unused.
 * @param int        $object_id Post ID. 0 when one meta key is deleted from all posts.
 * @param string     $meta_key  Meta key.
 * @return void
 * @since 1.13.2
 */
function sd_read_cache_bump_on_meta_delete_all( $meta_ids, $object_id, $meta_key = '' ): void {
	if ( $object_id || $meta_key === '' ) {
		return;
	}

	$rows = sd_query()->select( 'post_id' )->from( 'postmeta' )->where( 'meta_key', $meta_key )->get( ARRAY_A );
	if ( ! is_array( $rows ) ) {
		return;
	}

	foreach ( array_unique( array_column( $rows, 'post_id' ) ) as $post_id ) {
		sd_read_cache_bump( $post_id );
	}
}

/**
 * Get the cached raw reads of a post.
 *
 * Data is stored with the version it was read under, in the same format as
 * wp_cache_get_salted() (WordPress 6.9), which is not available on older versions.
 *
 * @param int|string $post_id Post ID or named scope.
 * @param string     $version Version from sd_read_cache_version(), read before any SQL.
 * @return array<string, mixed> Cached reads ('meta', 'fields', 'exists', 'terms'), or an empty array.
 * @since 1.13.2
 */
function sd_read_cache_get( $post_id, $version ) {
	$cache = wp_cache_get( sd_read_cache_key( $post_id ), SUREDASHBOARD_READ_CACHE_GROUP );

	return is_array( $cache ) && isset( $cache['salt'] ) && $cache['salt'] === $version && is_array( $cache['data'] ?? null ) ? $cache['data'] : [];
}

/**
 * Save the cached raw reads of a post.
 *
 * Pass the version read before the SQL ran: if the post changed meanwhile, the saved
 * data then carries the old version and fails the next check instead of serving stale values.
 *
 * @param int|string           $post_id Post ID or named scope.
 * @param array<string, mixed> $data    Cached reads ('meta', 'fields', 'exists', 'terms').
 * @param string               $version Version from sd_read_cache_version(), read before the SQL.
 * @return void
 * @since 1.13.2
 */
function sd_read_cache_set( $post_id, $data, $version ): void {
	wp_cache_set(
		sd_read_cache_key( $post_id ),
		[
			'data' => $data,
			'salt' => $version,
		],
		SUREDASHBOARD_READ_CACHE_GROUP,
		HOUR_IN_SECONDS
	);
}

/**
 * Check if a post exists.
 *
 * @param int $post_id Post ID.
 * @return bool
 */
function sd_post_exists( $post_id ) {
	$version = sd_read_cache_version( $post_id );
	$cache   = sd_read_cache_get( $post_id, $version );

	if ( isset( $cache['exists'] ) ) {
		return $cache['exists'];
	}

	$cache['exists'] = boolval( sd_query()->select( 'ID' )->from( 'posts' )->where( 'ID', $post_id )->get() );
	sd_read_cache_set( $post_id, $cache, $version );

	return $cache['exists'];
}

/**
 * Check if a post is published.
 *
 * @param int $post_id Post ID.
 * @return bool
 * @since 1.0.0
 */
function sd_is_post_publish( $post_id ) {
	return boolval( sd_query()->select( 'post_status' )->from( 'posts' )->where( 'ID', $post_id )->where( 'post_status', 'publish' )->get() );
}

/**
 * Check if a specific comment exists and is not deleted.
 *
 * @param int $comment_id Comment ID.
 * @return bool
 */
function sd_specific_comment_exists( $comment_id ) {
	return (bool) sd_query()
		->select( 'comment_ID' )
		->from( 'comments' )
		->where( 'comment_ID', $comment_id )
		->where( 'comment_approved', '!=', 'trash' )
		->limit( 1 )
		->get();
}

/**
 * Get all space data.
 *
 * @param int $space_id Space ID.
 * @return object
 * @since 0.0.2
 */
function sd_get_all_post_data( $space_id ) {
	$result = sd_query()->select( 'p.ID,p.post_title,p.post_content,p.post_excerpt,p.post_name,p.post_date,p.post_modified,p.post_author,p.comment_count,p.post_status,p.guid,JSON_OBJECTAGG(pm.meta_key, pm.meta_value) AS metadata' )->from( 'posts AS p' )->leftJoin( 'postmeta AS pm', 'p.ID', '=', 'pm.post_id' )->where( 'p.ID', $space_id )->group_by( 'p.ID' )->get( ARRAY_A );

	// Extract the first result (if any).
	$response = is_array( $result ) && isset( $result[0] ) ? $result[0] : [];

	if ( ! empty( $response ) && is_array( $response ) ) {
		$metadata             = [];
		$response['metadata'] = json_decode( $response['metadata'] ?? '{}', true );

		if ( ! empty( $response['metadata'] ) ) {
			foreach ( $response['metadata'] as $meta_key => $meta_value ) {
				$metadata[ $meta_key ] = maybe_unserialize( $meta_value );
			}

			$response['metadata'] = $metadata;
		}
	}

	return $response;
}

/**
 * Get a post instance.
 *
 * @param int $post_id Post ID.
 * @return \WP_Post|object|WP_Error|null
 * @since 0.0.2
 */
function sd_get_post( $post_id ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		return get_post( $post_id );
	}

	$version = sd_read_cache_version( $post_id );
	$cache   = sd_read_cache_get( $post_id, $version );

	// A post already known to be missing needs no query.
	if ( isset( $cache['exists'] ) && ! $cache['exists'] ) {
		return null;
	}

	// One query: an empty result means the post does not exist. The full row is not cached,
	// WordPress keeps its own copy of post rows.
	$post = sd_query()->select( '*' )->from( 'posts' )->where( 'ID', $post_id )->get();
	$post = is_array( $post ) && isset( $post[0] ) ? $post[0] : null;

	if ( ! isset( $cache['exists'] ) ) {
		$cache['exists'] = $post !== null;
		sd_read_cache_set( $post_id, $cache, $version );
	}

	return $post;
}

/**
 * Get posts.
 *
 * @param array<string, mixed> $args Query arguments.
 *
 * @return array<int, array<string, mixed>|int>.
 * @since 1.0.0
 */
function sd_get_posts( $args = [] ) {

	if ( ! Helper::bypass_wp_interfere() ) {
		$posts = get_posts( $args );
		// Convert WP_Post objects to arrays for consistency.
		return array_map(
			static function ( $post ) {
				if ( is_object( $post ) ) {
					return get_object_vars( $post );
				}
				// Return as-is if it's already a scalar (e.g., when 'fields' => 'ids').
				return $post;
			},
			$posts
		);
	}

	$defaults = [
		'post_type'      => 'post',
		'post_status'    => 'publish',
		'posts_per_page' => 5,
		'orderby'        => 'post_date',
		'order'          => 'DESC',
		'tax_query'      => [],
		'select'         => '*',
	];

	$args = wp_parse_args( $args, $defaults );

	// Compatibility to return all posts.
	$args['posts_per_page'] = $args['posts_per_page'] === -1 ? null : $args['posts_per_page'];

	$query = sd_query()
		->select( $args['select'] )
		->from( 'posts AS p' )
		->where( 'p.post_status', '=', $args['post_status'] );

	// Handle post type(s).
	if ( is_array( $args['post_type'] ) ) {
		$query->where( 'p.post_type', 'IN', $args['post_type'] );
	} else {
		$query->where( 'p.post_type', '=', $args['post_type'] );
	}

	// Optional author exclusion.
	if ( ! empty( $args['author__not_in'] ) && is_array( $args['author__not_in'] ) ) {
		$query->where( 'p.post_author', 'NOT IN', $args['author__not_in'] );
	}

	// Handle tax query.
	if ( ! empty( $args['tax_query'] ) && is_array( $args['tax_query'] ) ) {
		foreach ( $args['tax_query'] as $tax_query ) {
			if ( ! empty( $tax_query['taxonomy'] ) && ! empty( $tax_query['field'] ) && ! empty( $tax_query['terms'] ) ) {
				$query->join( 'term_relationships AS tr', 'p.ID', '=', 'tr.object_id' )
					->join( 'term_taxonomy AS tt', 'tr.term_taxonomy_id', '=', 'tt.term_taxonomy_id' )
					->where( 'tt.taxonomy', '=', $tax_query['taxonomy'] )
					->where( 'tt.term_id', '=', $tax_query['terms'] );
			}
		}
	}

	// Handle meta query.
	if ( ! empty( $args['meta_query'] ) && is_array( $args['meta_query'] ) ) {
		foreach ( $args['meta_query'] as $meta_query ) {
			if ( ! empty( $meta_query['key'] ) && ! empty( $meta_query['value'] ) ) {
				$query->join( 'postmeta AS pm', 'p.ID', '=', 'pm.post_id' )
					->where( 'pm.meta_key', '=', $meta_query['key'] )
					->where( 'pm.meta_value', $meta_query['compare'], $meta_query['value'] );
			}
		}
	}

	// Optional order and limit.
	$query->order_by( $args['orderby'], $args['order'] );
	$query->limit( $args['posts_per_page'] );

	return $query->get( ARRAY_A );
}

/**
 * Get post meta.
 *
 * @param int    $post_id Post ID.
 * @param string $key Meta key.
 * @param bool   $single Return single value.
 * @return mixed
 * @since 0.0.2
 */
function sd_get_post_meta( $post_id, $key = '', $single = false ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		return get_post_meta( $post_id, $key, $single );
	}

	$key     = (string) $key;
	$version = sd_read_cache_version( $post_id );
	$cache   = sd_read_cache_get( $post_id, $version );

	if ( isset( $cache['meta'] ) && array_key_exists( $key, $cache['meta'] ) ) {
		$raw_values = $cache['meta'][ $key ];
	} else {
		$meta       = sd_query()->select( 'meta_value' )->from( 'postmeta' )->where( 'post_id', $post_id )->matchWhere( 'meta_key', $key )->get( ARRAY_A );
		$raw_values = is_array( $meta ) ? array_column( $meta, 'meta_value' ) : [];

		// Large values (page builder data) stay out of the cache so each save stays small.
		if ( strlen( implode( '', $raw_values ) ) <= SUREDASHBOARD_READ_CACHE_MAX_BYTES ) {
			$cache['meta'][ $key ] = $raw_values;
			sd_read_cache_set( $post_id, $cache, $version );
		}
	}

	// If we want a single value, return the first result.
	if ( $single ) {
		return isset( $raw_values[0] ) ? maybe_unserialize( $raw_values[0] ) : '';
	}

	// Return array of all values.
	$values = [];
	foreach ( $raw_values as $raw_value ) {
		if ( isset( $raw_value ) ) {
			$values[] = maybe_unserialize( $raw_value );
		}
	}

	return $values;
}

/**
 * Load the meta of many posts with one query, so later sd_get_post_meta(),
 * get_post_meta() and metadata_exists() calls for them read from memory.
 *
 * Use it before a loop that reads meta post by post.
 *
 * @param array<int|string> $post_ids Post IDs.
 * @param array<string>     $keys     Keys the loop will read. Keys a post does not have are saved as empty,
 *                                    so reading them runs no query either (only with "bypass WP interactions" on).
 * @return void
 * @since 1.13.5
 */
function sd_prime_post_meta( $post_ids, $keys = [] ): void {
	$post_ids = array_values( array_unique( array_filter( array_map( 'absint', (array) $post_ids ) ) ) );
	if ( empty( $post_ids ) ) {
		return;
	}

	$bypass = Helper::bypass_wp_interfere();

	// Read the versions before the SQL, as sd_get_post_meta() does, so a post that changes meanwhile is not cached stale.
	$versions = [];
	if ( $bypass ) {
		foreach ( $post_ids as $post_id ) {
			$versions[ $post_id ] = sd_read_cache_version( $post_id );
		}
	}

	// One query for all posts. get_post_meta() and metadata_exists() read from this cache.
	update_meta_cache( 'post', $post_ids );

	if ( ! $bypass ) {
		return;
	}

	// Cache only the keys asked for, and save only when one was missing: with Redis or Memcached each save is a network write.
	foreach ( $post_ids as $post_id ) {
		$all_meta = wp_cache_get( $post_id, 'post_meta' );
		$all_meta = is_array( $all_meta ) ? $all_meta : [];
		$cache    = sd_read_cache_get( $post_id, $versions[ $post_id ] );
		$changed  = false;

		foreach ( array_unique( (array) $keys ) as $key ) {
			if ( isset( $cache['meta'] ) && array_key_exists( $key, $cache['meta'] ) ) {
				continue;
			}

			$raw_values = isset( $all_meta[ $key ] ) ? array_values( (array) $all_meta[ $key ] ) : [];

			// Large values (page builder data) stay out of the cache, the same as in sd_get_post_meta().
			if ( strlen( implode( '', $raw_values ) ) <= SUREDASHBOARD_READ_CACHE_MAX_BYTES ) {
				$cache['meta'][ $key ] = $raw_values;
				$changed               = true;
			}
		}

		if ( $changed ) {
			sd_read_cache_set( $post_id, $cache, $versions[ $post_id ] );
		}
	}
}

/**
 * Update post meta.
 *
 * @param int    $post_id Post ID.
 * @param string $meta_key Meta key.
 * @param mixed  $meta_value Meta value.
 * @return bool|int
 * @since 0.0.2
 */
function sd_update_post_meta( $post_id, $meta_key, $meta_value ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		return update_post_meta( $post_id, $meta_key, $meta_value );
	}

	// Clear any existing cache for this post's meta.
	wp_cache_delete( $post_id, 'post_meta' );

	$meta_key   = wp_unslash( $meta_key );
	$meta_value = wp_unslash( $meta_value );
	$meta_value = sanitize_meta( $meta_key, $meta_value, 'post' );

	$meta = sd_query()->select( 'meta_value' )->from( 'postmeta' )->where( 'post_id', $post_id )->matchWhere( 'meta_key', $meta_key )->get( ARRAY_A );

	if ( ! $meta ) {
		$result = add_post_meta( $post_id, $meta_key, $meta_value );
		// Clear cache after insert.
		wp_cache_delete( $post_id, 'post_meta' );
		clean_post_cache( $post_id );
		return $result !== false;
	}

	$meta_value = maybe_serialize( $meta_value );

	$result = sd_query()->table( 'postmeta' )->where( 'post_id', $post_id )->matchWhere( 'meta_key', $meta_key )->update( [ 'meta_value' => $meta_value ] );

	// Clear cache after update to ensure fresh data.
	wp_cache_delete( $post_id, 'post_meta' );
	clean_post_cache( $post_id );

	// Return true if update was successful, false otherwise.
	return $result !== false;
}

/**
 * Create a post.
 *
 * @param array<mixed> $post_data Post data.
 * @return int|WP_Error
 * @since 0.0.2
 * @phpstan-ignore-next-line
 */
function sd_wp_insert_post( $post_data ) {
	// Using native WordPress function because this function is performing multiple for managing post data, guid, post meta, etc.
	return wp_insert_post( $post_data );
}

/**
 * Get user meta.
 *
 * @param int    $user_id User ID.
 * @param string $meta_key Meta key.
 * @param bool   $single Return single value.
 * @return mixed
 */
function sd_get_user_meta( $user_id, $meta_key, $single ) {
	// We are not replacing the native WordPress function because native function is already optimized and well performing.
	return get_user_meta( $user_id, $meta_key, $single );
}

/**
 * Update user meta.
 *
 * @param int    $user_id User ID.
 * @param string $meta_key Meta key.
 * @param mixed  $meta_value Meta value.
 * @return bool|int
 */
function sd_update_user_meta( $user_id, $meta_key, $meta_value ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		return update_user_meta( $user_id, $meta_key, $meta_value );
	}

	// Clear any existing cache for this user's meta.
	wp_cache_delete( $user_id, 'user_meta' );

	$meta_key   = wp_unslash( $meta_key );
	$meta_value = wp_unslash( $meta_value );
	$meta_value = sanitize_meta( $meta_key, $meta_value, 'user' );

	$meta = sd_query()->select( 'meta_value' )->from( 'usermeta' )->where( 'user_id', $user_id )->matchWhere( 'meta_key', $meta_key )->get( ARRAY_A );

	if ( ! $meta ) {
		$result = add_user_meta( $user_id, $meta_key, $meta_value );
		// Clear cache after insert.
		wp_cache_delete( $user_id, 'user_meta' );
		clean_user_cache( $user_id );
		// Return true if insert was successful, false otherwise.
		return $result !== false;
	}

	$meta_value = maybe_serialize( $meta_value );

	$result = sd_query()->table( 'usermeta' )->where( 'user_id', $user_id )->matchWhere( 'meta_key', $meta_key )->update( [ 'meta_value' => $meta_value ] );

	// Clear cache after update to ensure fresh data.
	wp_cache_delete( $user_id, 'user_meta' );
	clean_user_cache( $user_id );

	// Return true if update was successful, false otherwise.
	return $result !== false && $result > 0;
}

/**
 * Update a user data.
 *
 * @param array{ID: int, user_pass?: string, user_nicename?: string, user_email?: string, display_name?: string, first_name?: string, last_name?: string, user_url?: string, description?: string, nickname?: string, role?: string, locale?: string, rich_editing?: string, syntax_highlighting?: string, comment_shortcuts?: string, admin_color?: string, show_admin_bar_front?: string, use_ssl?: bool} $user_data User data.
 * Using the wp_update_user function as it is because it handles a lot of things internally and also syncs user details with the database.
 * Case: SureCart customer user does not sync after SureDash profile update.
 * @return int|WP_Error
 * @since 0.0.2
 */
function sd_wp_update_user( $user_data ) {
	return wp_update_user( $user_data );
}

/**
 * Get the count of posts of a specific type.
 *
 * @param string $post_type Post type.
 * @return int
 * @since 1.0.0
 */
function sd_count_posts( $post_type = 'post' ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		return wp_count_posts( $post_type )->publish;
	}

	$count = sd_query()->select( 'COUNT(*) AS count' )->from( 'posts' )->where( 'post_type', $post_type )->where( 'post_status', 'in', [ 'publish', 'draft', 'pending', 'private' ] )->get( ARRAY_A );

	if ( ! $count || ! is_array( $count ) ) {
		return 0;
	}

	return absint( reset( $count )['count'] ?? 0 );
}

/**
 * Get a single post field (column) from the DB.
 *
 * @param int    $post_id Post ID.
 * @param string $field   The post column to retrieve (e.g. 'post_title', 'post_content').
 * @return mixed          The raw column value, or empty string if not found.
 * @since 1.0.0
 */
function sd_get_post_field( $post_id, $field = 'post_title' ) {
	// If we’re not bypassing WP’s default, just use get_post_field().
	if ( ! Helper::bypass_wp_interfere() ) {
		return get_post_field( $field, $post_id );
	}

	$version = sd_read_cache_version( $post_id );
	$cache   = sd_read_cache_get( $post_id, $version );

	if ( isset( $cache['fields'] ) && array_key_exists( $field, $cache['fields'] ) ) {
		return $cache['fields'][ $field ];
	}

	// Otherwise query the posts table directly.
	$row = sd_query()
		->select( $field )
		->from( 'posts' )
		->where( 'ID', '=', $post_id )
		->get( ARRAY_A );

	// Return the first row's value for the specified field, or an empty string if not found.
	$row   = is_array( $row ) ? reset( $row ) : false;
	$value = is_array( $row ) && isset( $row[ $field ] ) ? $row[ $field ] : '';

	// Large values (long post content) stay out of the cache so each save stays small.
	if ( strlen( (string) $value ) <= SUREDASHBOARD_READ_CACHE_MAX_BYTES ) {
		$cache['fields'][ $field ] = $value;
		sd_read_cache_set( $post_id, $cache, $version );
	}

	return $value;
}

/**
 * Get post categories of passed taxonomy, associated with a post.
 *
 * @param int    $post_id Post ID.
 * @param string $taxonomy Taxonomy name.
 * @return array<int>
 * @since 1.0.0
 */
function sd_get_post_categories( $post_id, $taxonomy ) {
	if ( ! Helper::bypass_wp_interfere() ) {
		$terms = get_the_terms( $post_id, $taxonomy );
		if ( is_wp_error( $terms ) || empty( $terms ) ) {
			return [];
		}
		return array_map(
			static function ( $term ) {
				return absint( $term->term_id );
			},
			$terms
		);
	}

	// Validate inputs.
	if ( ! $post_id || empty( $taxonomy ) ) {
		return [];
	}

	// Check if taxonomy exists.
	if ( ! taxonomy_exists( $taxonomy ) ) {
		return [];
	}

	$version = sd_read_cache_version( $post_id );
	$cache   = sd_read_cache_get( $post_id, $version );

	if ( isset( $cache['terms'][ $taxonomy ] ) ) {
		return $cache['terms'][ $taxonomy ];
	}

	$terms = sd_query()->select( 't.term_id' )->from( 'terms AS t' )->join( 'term_taxonomy AS tt', 't.term_id', '=', 'tt.term_id' )->join( 'term_relationships AS tr', 'tr.term_taxonomy_id', '=', 'tt.term_taxonomy_id' )->where( 'tr.object_id', $post_id )->where( 'tt.taxonomy', $taxonomy )->get( ARRAY_A );

	$terms = is_array( $terms ) ? $terms : [];
	$terms = array_map(
		static function ( $term ) {
			return absint( $term['term_id'] );
		},
		$terms
	);

	$terms = array_values( $terms );

	// Term relationship hooks give the post a new version when its terms change.
	$cache['terms'][ $taxonomy ] = $terms;
	sd_read_cache_set( $post_id, $cache, $version );

	return $terms;
}

/**
 * Get the space ID by post ID.
 *
 * @param int $post_id Post ID.
 * @return bool|array<int>
 * @since 1.0.0
 */
function sd_get_feed_space_by_post( $post_id ) {
	$post_type = sd_get_post_field( $post_id, 'post_type' );
	if ( $post_type !== SUREDASHBOARD_FEED_POST_TYPE ) {
		return false;
	}

	$forums_assigned = sd_get_post_categories( $post_id, SUREDASHBOARD_FEED_TAXONOMY );

	if ( empty( $forums_assigned ) || ! is_array( $forums_assigned ) ) {
		return false;
	}

	$posts = [];

	// Forum-to-space answers depend on the spaces, not on this post, so they use the shared
	// 'spaces' version, which changes whenever a space or any feed_group_id meta changes.
	$use_cache      = Helper::bypass_wp_interfere();
	$spaces_version = $use_cache ? sd_read_cache_version( 'spaces' ) : '';

	foreach ( $forums_assigned as $forum_id ) {
		$cache_key = 'forum:' . absint( $forum_id );

		if ( $use_cache ) {
			$cached = sd_read_cache_get( $cache_key, $spaces_version );
			if ( isset( $cached['spaces'] ) ) {
				$posts = array_merge( $posts, $cached['spaces'] );
				continue;
			}
		}

		$space_ids    = [];
		$forum_spaces = sd_get_posts(
			[
				'post_type'  => [ SUREDASHBOARD_POST_TYPE ],
				'select'     => 'p.ID',
				'meta_query' => [
					[
						'key'     => 'feed_group_id',
						'value'   => $forum_id,
						'compare' => '=',
					],
				],
			]
		);

		if ( ! empty( $forum_spaces ) && is_array( $forum_spaces ) ) {
			foreach ( $forum_spaces as $post ) {
				if ( empty( $post['ID'] ) ) {
					continue;
				}
				$space_ids[] = absint( $post['ID'] );
			}
		}

		if ( $use_cache ) {
			sd_read_cache_set( $cache_key, [ 'spaces' => $space_ids ], $spaces_version );
		}

		$posts = array_merge( $posts, $space_ids );
	}

	return $posts;
}

/**
 * Check the specific post belongs to which space.
 *
 * @param int    $post_id Post ID.
 * @param string $func_caller Function name to call.
 * @return bool|int
 * @since 1.0.0
 */
function sd_get_space_id_by_post( $post_id, $func_caller = 'sd_get_feed_space_by_post' ) {
	if ( ! $post_id || ! is_callable( $func_caller ) ) {
		return false;
	}

	$posts = call_user_func( $func_caller, $post_id );
	if ( ! $posts || ! is_array( $posts ) ) {
		return false;
	}

	$posts = array_values( $posts );
	$posts = array_unique( $posts );
	$posts = array_map( 'absint', $posts );

	return $posts[0] ?? 0;
}

/**
 * Get space ID for resource library posts.
 *
 * @param int $post_id Post ID.
 * @return array<int>|false
 * @since 1.3.0
 */
function sd_get_content_space_by_post( $post_id ) {
	$post_type = sd_get_post_field( $post_id, 'post_type' );
	if ( $post_type !== SUREDASHBOARD_SUB_CONTENT_POST_TYPE ) {
		return false;
	}

	$space_id = sd_get_post_meta( $post_id, 'space_id', true );
	if ( empty( $space_id ) ) {
		return false;
	}

	return [ absint( $space_id ) ];
}

/**
 * Get the location data for an event.
 *
 * Returns a normalized array describing where the event takes place.
 * Use this anywhere the location needs to be rendered or inspected
 * (frontend templates, emails, ICS exports, REST responses, etc.).
 *
 * Shape of the returned array:
 * - type:        '' | 'in_person' | 'tbd' | 'online'
 * - has_value:   bool — true when type is set with meaningful data
 * - join_link:   string — populated only for 'online' (from existing event_joining_link meta)
 * - address:     string — populated only for 'in_person'
 *
 * Back-compat: if no event_location_type is stored but an event_joining_link exists,
 * the event is implicitly treated as 'online'.
 *
 * @param int $event_id Event (community-content) post ID.
 * @return array<string, mixed>
 */
function sd_get_event_location( $event_id ) {
	$event_id = absint( $event_id );

	$result = [
		'type'      => '',
		'has_value' => false,
		'join_link' => '',
		'address'   => '',
	];

	if ( ! $event_id ) {
		return $result;
	}

	$type      = (string) sd_get_post_meta( $event_id, 'event_location_type', true );
	$join_link = (string) sd_get_post_meta( $event_id, 'event_joining_link', true );

	// Back-compat: pre-existing events with a join link but no explicit type.
	if ( $type === '' && $join_link !== '' ) {
		$type = 'online';
	}

	$result['type'] = $type;

	switch ( $type ) {
		case 'online':
			$result['join_link'] = $join_link;
			$result['has_value'] = $join_link !== '';
			break;

		case 'in_person':
			$address             = (string) sd_get_post_meta( $event_id, 'event_location_address', true );
			$result['address']   = $address;
			$result['has_value'] = $address !== '';
			break;

		case 'tbd':
			$result['has_value'] = true;
			break;
	}

	return $result;
}
