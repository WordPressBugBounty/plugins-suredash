<?php
/**
 * Promotions registry.
 *
 * Defines time-boxed, user-facing promotions (sales, offers, campaign
 * messages) shown inside the SureDash admin app. Like {@see Releases}, every
 * entry is code-defined (no DB storage of content), but promotions are gated
 * by a date window instead of a plugin version, so a campaign appears and
 * disappears on its own without a plugin update.
 *
 * Other plugins (e.g. SureDash Pro) append their own entries through the
 * `suredash_promotions` filter.
 *
 * @package SureDash
 * @since 1.13.2
 */

namespace SureDashboard\Inc\Modules\Announcements;

defined( 'ABSPATH' ) || exit;

/**
 * Static promotions registry.
 *
 * @since 1.13.2
 */
class Promotions {
	/**
	 * Return the full list of promotion entries (active or not).
	 *
	 * Window, audience and dismissal filtering happen in
	 * {@see Announcements::get_promotion_for_dashboard()}.
	 *
	 * Entry schema:
	 *
	 *     [
	 *         'id'         => 'suredash-bfcm-2026',   // Required. Unique, stable. Also the dismissal key.
	 *         'subtype'    => 'sale',                 // Optional. sale|info. Defaults to info.
	 *         'timezone'   => 'America/Los_Angeles',  // Optional. PHP timezone the dates are in. Defaults to UTC.
	 *         'starts_at'  => '2026-11-16 00:00:00',  // Required. Y-m-d H:i:s, inclusive.
	 *         'ends_at'    => '2026-12-06 23:59:59',  // Required. Y-m-d H:i:s, inclusive.
	 *         'placements' => [                       // Required. One entry per UI slot.
	 *             [
	 *                 'slot'     => 'top_bar',        // top_bar|upgrade_card.
	 *                 'audience' => 'all',            // all|free|pro. Defaults to all.
	 *                 // ...slot-specific content, see below.
	 *             ],
	 *         ],
	 *     ]
	 *
	 * `top_bar` content:
	 *
	 *     'badge' => 'Live now',
	 *     'items' => [                                // Scrolling segments.
	 *         [                                       // A segment is a list of styled text parts.
	 *             [ 'text' => 'Up to 60% OFF', 'style' => 'accent' ],
	 *             [ 'text' => 'SureDash Pro' ],
	 *         ],
	 *     ],
	 *     'cta'   => [ 'label' => 'Grab the Deal', 'url' => 'https://…' ],
	 *
	 * Part `style` keys: plain (default), bold, accent, strike.
	 *
	 * `upgrade_card` content:
	 *
	 *     'ribbon'         => 'Black Friday',
	 *     'discount_badge' => '33% OFF',
	 *     'price'          => '$599',
	 *     'regular_price'  => '$899',
	 *     'price_note'     => 'lifetime',
	 *     'savings'        => 'Save $300',
	 *     'plan'           => "Creator's Suite",
	 *     'plan_details'   => 'SureDash, SureMembers, …',
	 *     'cta'            => [ 'label' => 'Upgrade Now', 'url' => 'https://…' ],
	 *     'countdown'      => 'Black Friday price ends in', // Optional. Followed by the time left.
	 *
	 * @since 1.13.2
	 * @return array<int, array<string, mixed>>
	 */
	public static function get_structure(): array {
		$bfcm_link = static function ( string $medium ): string {
			return add_query_arg(
				[
					'utm_source'   => 'suredash-dashboard',
					'utm_medium'   => $medium,
					'utm_campaign' => 'bfcm-2026',
				],
				SUREDASHBOARD_UPGRADE_LINK
			);
		};

		/**
		 * Promotion entries defined for the free SureDash plugin.
		 *
		 * Past entries can be removed in any later release; an expired entry
		 * is never shown.
		 *
		 * @var array<int, array<string, mixed>> $promotions
		 */
		$promotions = [
			[
				'id'         => 'suredash-bfcm-2026',
				'subtype'    => 'sale',
				// Matches suredash.com/pricing: "Valid: 16 Nov - 06 Dec 2026", Pacific Time.
				'timezone'   => 'America/Los_Angeles',
				'starts_at'  => '2026-11-16 00:00:00',
				'ends_at'    => '2026-12-06 23:59:59',
				'placements' => [
					[
						'slot'     => 'top_bar',
						'audience' => 'all',
						'badge'    => __( 'Live now', 'suredash' ),
						'items'    => [
							[
								[
									'text'  => __( 'Black Friday Super Sale', 'suredash' ),
									'style' => 'bold',
								],
							],
							[
								[
									'text'  => __( 'Up to 60% OFF', 'suredash' ),
									'style' => 'accent',
								],
								[ 'text' => __( 'every SureDash plan', 'suredash' ) ],
							],
							[
								[
									'text'  => __( 'Starter', 'suredash' ),
									'style' => 'bold',
								],
								[
									'text'  => '$69',
									'style' => 'accent',
								],
								[
									'text'  => '$99',
									'style' => 'strike',
								],
								[ 'text' => __( 'first year', 'suredash' ) ],
							],
							[
								[
									'text'  => __( 'Pro', 'suredash' ),
									'style' => 'bold',
								],
								[
									'text'  => '$129',
									'style' => 'accent',
								],
								[
									'text'  => '$199',
									'style' => 'strike',
								],
								[ 'text' => __( 'first year', 'suredash' ) ],
							],
							[
								[
									'text'  => __( 'Business', 'suredash' ),
									'style' => 'bold',
								],
								[
									'text'  => '$169',
									'style' => 'accent',
								],
								[
									'text'  => '$299',
									'style' => 'strike',
								],
								[ 'text' => __( 'first year', 'suredash' ) ],
								[ 'text' => __( 'or', 'suredash' ) ],
								[
									'text'  => '$399',
									'style' => 'accent',
								],
								[
									'text'  => '$999',
									'style' => 'strike',
								],
								[ 'text' => __( 'lifetime', 'suredash' ) ],
							],
							[
								[
									'text'  => __( "Creator's Suite", 'suredash' ),
									'style' => 'bold',
								],
								[
									'text'  => '$189',
									'style' => 'accent',
								],
								[
									'text'  => '$299',
									'style' => 'strike',
								],
								[ 'text' => __( 'first year', 'suredash' ) ],
								[ 'text' => __( 'or', 'suredash' ) ],
								[
									'text'  => '$599',
									'style' => 'accent',
								],
								[
									'text'  => '$899',
									'style' => 'strike',
								],
								[ 'text' => __( 'lifetime', 'suredash' ) ],
							],
							[
								[
									'text'  => __( 'Agency Suite', 'suredash' ),
									'style' => 'bold',
								],
								[
									'text'  => '$279',
									'style' => 'accent',
								],
								[
									'text'  => '$449',
									'style' => 'strike',
								],
								[ 'text' => __( 'first year', 'suredash' ) ],
								[ 'text' => __( 'or', 'suredash' ) ],
								[
									'text'  => '$799',
									'style' => 'accent',
								],
								[
									'text'  => '$1,299',
									'style' => 'strike',
								],
								[ 'text' => __( 'lifetime', 'suredash' ) ],
							],
						],
						'cta'      => [
							'label' => __( 'Grab the Deal', 'suredash' ),
							'url'   => $bfcm_link( 'top-bar' ),
						],
					],
					[
						'slot'           => 'upgrade_card',
						'audience'       => 'free',
						'ribbon'         => __( 'Black Friday', 'suredash' ),
						'discount_badge' => __( '33% OFF', 'suredash' ),
						'price'          => '$599',
						'regular_price'  => '$899',
						'price_note'     => __( 'lifetime', 'suredash' ),
						'savings'        => __( 'Save $300', 'suredash' ),
						'plan'           => __( "Creator's Suite", 'suredash' ),
						'plan_details'   => __( 'SureDash, SureMembers, Presto Player & Presto Capture Pro · Up to 10 sites', 'suredash' ),
						'cta'            => [
							'label' => __( 'Upgrade Now', 'suredash' ),
							'url'   => $bfcm_link( 'upgrade-card' ),
						],
						'countdown'      => __( 'Black Friday price ends in', 'suredash' ),
					],
				],
			],
		];

		/**
		 * Filter the promotion entries shown in the SureDash admin app.
		 *
		 * Other plugins should append their own WHOLE entries (own `id`,
		 * window and placements).
		 *
		 * @since 1.13.2
		 * @param array<int, array<string, mixed>> $promotions Promotion entries.
		 */
		$promotions = apply_filters( Announcements::PROMOTIONS_FILTER, $promotions );

		return is_array( $promotions ) ? $promotions : [];
	}
}
