<?php
/**
 * Abilities API integration (v2.9.0)
 *
 * Registers the plugin's abilities so AI agents, MCP clients and automation
 * tools can read summaries and click analytics, and write summaries, on
 * WordPress 6.9 and later. On older versions the two hooks below never fire
 * and nothing is registered.
 *
 * Every ability is gated in its permission callback, which is the one place
 * all channels go through (core REST route, MCP adapter, direct PHP calls):
 * - per-post abilities ask for `edit_post` on that post, the same check as
 *   the editor panel and the /summary/regenerate route, so an agent can do
 *   nothing its user could not do from the editor;
 * - site-wide abilities (coverage, platforms, analytics) ask for
 *   `manage_options`, the same check as the analytics screen;
 * - the four that write also go through the
 *   `ayudawp_aiss_can_write_via_abilities` filter, so a site can keep the
 *   reads and turn the writes off.
 *
 * @package AI_Share_Summarize
 * @since 2.9.0
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Abilities class
 *
 * @since 2.9.0
 */
class AyudaWP_AISS_Abilities {

	/**
	 * Prefix of every ability name.
	 */
	const PREFIX = 'ayudawp-aiss';

	/**
	 * Ability category slug.
	 */
	const CATEGORY = 'ayudawp-aiss';

	/**
	 * Most posts a list can return in one call.
	 */
	const MAX_LIST = 100;

	/**
	 * Longest summary set-summary accepts, in characters.
	 */
	const MAX_SUMMARY_LENGTH = 5000;

	/**
	 * Hook the registration
	 *
	 * @since 2.9.0
	 */
	public static function init() {
		add_action( 'wp_abilities_api_categories_init', array( __CLASS__, 'register_category' ) );
		add_action( 'wp_abilities_api_init', array( __CLASS__, 'register_abilities' ) );
	}

	/**
	 * Register the category
	 *
	 * @since 2.9.0
	 */
	public static function register_category() {
		if ( ! function_exists( 'wp_register_ability_category' ) ) {
			return;
		}

		wp_register_ability_category(
			self::CATEGORY,
			array(
				'label'       => __( 'AI Summaries & Share Buttons', 'ai-share-summarize' ),
				'description' => __( 'Read and write the AI summaries of posts, and read the clicks on the share buttons.', 'ai-share-summarize' ),
			)
		);
	}

	/**
	 * Register the eleven abilities
	 *
	 * @since 2.9.0
	 */
	public static function register_abilities() {
		if ( ! function_exists( 'wp_register_ability' ) ) {
			return;
		}

		foreach ( self::definitions() as $slug => $args ) {
			$args['category'] = self::CATEGORY;
			wp_register_ability( self::PREFIX . '/' . $slug, $args );
		}
	}

	/**
	 * Every ability, keyed by the part of its name after the prefix
	 *
	 * @since 2.9.0
	 * @return array<string,array> Arguments for wp_register_ability(), without the category.
	 */
	public static function definitions() {
		$post_id_input = array(
			'type'        => 'integer',
			'minimum'     => 1,
			'description' => __( 'ID of the post.', 'ai-share-summarize' ),
		);
		$days_input    = array(
			'type'        => 'integer',
			'minimum'     => 0,
			'maximum'     => 3650,
			'default'     => 30,
			'description' => __( 'Number of days to look back: the period runs from that many days ago to today, both included, as on the analytics screen. 0 means all the data there is. Default 30.', 'ai-share-summarize' ),
		);
		$period_output = array(
			'period_start' => array(
				'type'        => 'string',
				'description' => __( 'First day of the period (Y-m-d, site time zone).', 'ai-share-summarize' ),
			),
			'period_end'   => array(
				'type'        => 'string',
				'description' => __( 'Last day of the period (Y-m-d, site time zone).', 'ai-share-summarize' ),
			),
		);
		$summary_state = array(
			'post_id'  => array( 'type' => 'integer' ),
			'summary'  => array(
				'type'        => 'string',
				'description' => __( 'The stored summary as plain text. Empty when the post has none.', 'ai-share-summarize' ),
			),
			'items'    => array(
				'type'        => 'array',
				'items'       => array( 'type' => 'string' ),
				'description' => __( 'The summary split the way readers see it: one item per line in list mode, one per sentence otherwise.', 'ai-share-summarize' ),
			),
			'provider' => array(
				'type'        => 'string',
				'enum'        => array( '', 'wp_ai_client', 'extractive', 'manual' ),
				'description' => __( 'Who wrote the summary: wp_ai_client (the site\'s AI provider), extractive (sentences picked from the post, no AI), manual (a person) or empty when there is none.', 'ai-share-summarize' ),
			),
		);
		$platform_row  = array(
			'type'       => 'object',
			'properties' => array(
				'key'    => array( 'type' => 'string' ),
				'name'   => array( 'type' => 'string' ),
				'group'  => array(
					'type' => 'string',
					'enum' => array( 'ai', 'social', 'action' ),
				),
				'clicks' => array( 'type' => 'integer' ),
			),
		);
		$post_row      = array(
			'type'       => 'object',
			'properties' => array(
				'post_id' => array(
					'type'        => 'integer',
					'description' => __( 'ID of the post. 0 for clicks made outside a post, such as the home page or an archive.', 'ai-share-summarize' ),
				),
				'title'   => array( 'type' => 'string' ),
				'url'     => array( 'type' => 'string' ),
				'clicks'  => array( 'type' => 'integer' ),
			),
		);

		return array(
			'get-summary'          => array(
				'label'               => __( 'Get post summary', 'ai-share-summarize' ),
				'description'         => __( 'Returns the AI summary stored for a post, who wrote it, whether it is up to date with the current content, and whether the summary is shown on that post at all (content type enabled, post not excluded, post long enough).', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'post_id' => $post_id_input ),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$summary_state,
						array(
							'title'              => array( 'type' => 'string' ),
							'post_type'          => array( 'type' => 'string' ),
							'status'             => array( 'type' => 'string' ),
							'up_to_date'         => array(
								'type'        => 'boolean',
								'description' => __( 'False when the title or the text changed after the summary was generated. Always true for a summary written by a person.', 'ai-share-summarize' ),
							),
							'shown'              => array(
								'type'        => 'boolean',
								'description' => __( 'Whether the summary is shown on this post: content type enabled for summaries and post not excluded.', 'ai-share-summarize' ),
							),
							'excluded_summary'   => array( 'type' => 'boolean' ),
							'excluded_buttons'   => array( 'type' => 'boolean' ),
							'excluded_noindex'   => array(
								'type'        => 'boolean',
								'description' => __( 'Whether the post is left out because the SEO plugin marks it noindex and the site excludes those.', 'ai-share-summarize' ),
							),
							'too_short'          => array(
								'type'        => 'boolean',
								'description' => __( 'Whether the post has fewer words than the minimum for an automatic summary.', 'ai-share-summarize' ),
							),
							'generating'         => array(
								'type'        => 'boolean',
								'description' => __( 'Whether a generation for this post is running or queued right now.', 'ai-share-summarize' ),
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_summary' ),
				'permission_callback' => array( __CLASS__, 'can_edit_post' ),
				'meta'                => self::read_meta(),
			),
			'get-summary-coverage' => array(
				'label'               => __( 'Get summary coverage', 'ai-share-summarize' ),
				'description'         => __( 'For each content type with summaries enabled, counts the published posts, how many have a summary and who wrote them, and how many are excluded, and lists the most recent published posts with no summary yet. Use it to find what is missing, then call generate-summary one post at a time.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_type'     => array(
							'type'        => 'string',
							'description' => __( 'Limit the counts to this content type. It must have summaries enabled.', 'ai-share-summarize' ),
						),
						'missing_limit' => array(
							'type'        => 'integer',
							'minimum'     => 0,
							'maximum'     => self::MAX_LIST,
							'default'     => 20,
							'description' => __( 'How many posts without a summary to list per content type. Default 20.', 'ai-share-summarize' ),
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'mode'       => array(
							'type'        => 'string',
							'description' => __( 'How the site generates summaries: ai_fallback, ai_only, extractive_only or disabled.', 'ai-share-summarize' ),
						),
						'post_types' => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'post_type'    => array( 'type' => 'string' ),
									'published'    => array( 'type' => 'integer' ),
									'with_summary' => array( 'type' => 'integer' ),
									'by_provider'  => array(
										'type'                 => 'object',
										'additionalProperties' => array( 'type' => 'integer' ),
									),
									'excluded'     => array( 'type' => 'integer' ),
									'missing'      => array(
										'type'  => 'array',
										'items' => array(
											'type'       => 'object',
											'properties' => array(
												'post_id' => array( 'type' => 'integer' ),
												'title'   => array( 'type' => 'string' ),
											),
										),
									),
								),
							),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_summary_coverage' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'list-platforms'       => array(
				'label'               => __( 'List share buttons', 'ai-share-summarize' ),
				'description'         => __( 'Lists every share button the plugin offers, its group (AI assistant, social network or browser action), whether it is enabled in the content block and in the floating bar, and, for AI assistants, whether the assistant receives the prompt in its address or the reader has to paste it.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'floating_bar' => array(
							'type'        => 'boolean',
							'description' => __( 'Whether the floating bar is shown anywhere on the site.', 'ai-share-summarize' ),
						),
						'platforms'    => array(
							'type'  => 'array',
							'items' => array(
								'type'       => 'object',
								'properties' => array(
									'key'             => array( 'type' => 'string' ),
									'name'            => array( 'type' => 'string' ),
									'group'           => array(
										'type' => 'string',
										'enum' => array( 'ai', 'social', 'action' ),
									),
									'in_content'      => array( 'type' => 'boolean' ),
									'in_floating_bar' => array( 'type' => 'boolean' ),
									'prompt_in_url'   => array(
										'type'        => array( 'boolean', 'null' ),
										'description' => __( 'For AI assistants: true when the prompt arrives already written, false when it is copied for the reader to paste. Null for the other buttons.', 'ai-share-summarize' ),
									),
								),
							),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_list_platforms' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'get-click-stats'      => array(
				'label'               => __( 'Get share click totals', 'ai-share-summarize' ),
				'description'         => __( 'Returns the total clicks on the share buttons in a period, how many buttons and posts got them, and the same figures for the previous period of the same length.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'days' => $days_input ),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$period_output,
						array(
							'total_clicks'     => array( 'type' => 'integer' ),
							'unique_platforms' => array( 'type' => 'integer' ),
							'unique_posts'     => array( 'type' => 'integer' ),
							'previous'         => array(
								'type'        => array( 'object', 'null' ),
								'description' => __( 'The previous period of the same length. Null when days is 0.', 'ai-share-summarize' ),
							),
							'change_percent'   => array(
								'type'        => array( 'number', 'null' ),
								'description' => __( 'Change in total clicks against the previous period, in percent. Null when there is no previous period or it had no clicks.', 'ai-share-summarize' ),
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_click_stats' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'get-top-content'      => array(
				'label'               => __( 'Get most shared posts', 'ai-share-summarize' ),
				'description'         => __( 'Lists the posts with the most clicks on the share buttons in a period. When the VigIA plugin is active, each post also carries how many times AI crawlers read it in the same period.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'days'  => $days_input,
						'limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_LIST,
							'default' => 10,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$period_output,
						array(
							'vigia_active' => array( 'type' => 'boolean' ),
							'items'        => array(
								'type'  => 'array',
								'items' => array(
									'type'       => 'object',
									'properties' => array_merge(
										$post_row['properties'],
										array(
											'ai_crawls' => array(
												'type'        => array( 'integer', 'null' ),
												'description' => __( 'AI crawler visits recorded by VigIA. Null when VigIA is not active.', 'ai-share-summarize' ),
											),
										)
									),
								),
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_top_content' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'get-top-platforms'    => array(
				'label'               => __( 'Get most clicked share buttons', 'ai-share-summarize' ),
				'description'         => __( 'Lists the share buttons by clicks in a period. Given a button key, it also lists the posts that button was clicked from.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'days'        => $days_input,
						'limit'       => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => 50,
							'default' => 20,
						),
						'platform'    => array(
							'type'        => 'string',
							'enum'        => array_keys( ayudawp_aiss_get_available_buttons() ),
							'description' => __( 'Button key, as list-platforms returns it, to also list the posts it was clicked from.', 'ai-share-summarize' ),
						),
						'posts_limit' => array(
							'type'    => 'integer',
							'minimum' => 1,
							'maximum' => self::MAX_LIST,
							'default' => 20,
						),
					),
					'additionalProperties' => false,
					'default'              => array(),
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$period_output,
						array(
							'platforms' => array(
								'type'  => 'array',
								'items' => $platform_row,
							),
							'posts'     => array(
								'type'        => array( 'array', 'null' ),
								'items'       => $post_row,
								'description' => __( 'Posts the given button was clicked from. Null when no button was given.', 'ai-share-summarize' ),
							),
							'has_more'  => array(
								'type'        => 'boolean',
								'description' => __( 'Whether more posts than posts_limit were clicked from that button.', 'ai-share-summarize' ),
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_top_platforms' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'get-post-clicks'      => array(
				'label'               => __( 'Get share clicks of a post', 'ai-share-summarize' ),
				'description'         => __( 'Returns the clicks on the share buttons of one post in a period, broken down by button.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => $post_id_input,
						'days'    => $days_input,
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$period_output,
						array(
							'post_id'      => array( 'type' => 'integer' ),
							'title'        => array( 'type' => 'string' ),
							'total_clicks' => array( 'type' => 'integer' ),
							'platforms'    => array(
								'type'  => 'array',
								'items' => $platform_row,
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_get_post_clicks' ),
				'permission_callback' => array( __CLASS__, 'can_manage' ),
				'meta'                => self::read_meta(),
			),
			'generate-summary'     => array(
				'label'               => __( 'Generate post summary', 'ai-share-summarize' ),
				'description'         => __( 'Generates the summary of one post and stores it. With method "site" it follows the site settings, which may call the site\'s AI provider and spend its quota; with "extractive" it picks sentences from the post and never calls the AI. A summary already up to date is returned as it is unless force is true. A summary written by a person is never replaced unless overwrite_manual is true.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id'          => $post_id_input,
						'method'           => array(
							'type'        => 'string',
							'enum'        => array( 'site', 'extractive' ),
							'default'     => 'site',
							'description' => __( 'site: follow the site settings (may use AI). extractive: never call the AI. Default site.', 'ai-share-summarize' ),
						),
						'force'            => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Generate again even when the summary is up to date with the content. Default false.', 'ai-share-summarize' ),
						),
						'overwrite_manual' => array(
							'type'        => 'boolean',
							'default'     => false,
							'description' => __( 'Allow replacing a summary written by a person. Default false.', 'ai-share-summarize' ),
						),
					),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array_merge(
						$summary_state,
						array(
							'generated' => array(
								'type'        => 'boolean',
								'description' => __( 'False when the stored summary was already up to date and was returned without generating.', 'ai-share-summarize' ),
							),
						)
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_generate_summary' ),
				'permission_callback' => array( __CLASS__, 'can_write_post' ),
				'meta'                => self::write_meta( true, false, true ),
			),
			'set-summary'          => array(
				'label'               => __( 'Set post summary', 'ai-share-summarize' ),
				'description'         => __( 'Stores a summary written by hand for one post, replacing the current one. It is marked as written by a person, so automatic generation leaves it alone. Plain text only: markup is removed. In list mode, write one point per line.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => $post_id_input,
						'summary' => array(
							'type'        => 'string',
							'minLength'   => 1,
							'maxLength'   => self::MAX_SUMMARY_LENGTH,
							'description' => __( 'The summary, as plain text.', 'ai-share-summarize' ),
						),
					),
					'required'             => array( 'post_id', 'summary' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => $summary_state,
				),
				'execute_callback'    => array( __CLASS__, 'execute_set_summary' ),
				'permission_callback' => array( __CLASS__, 'can_write_post' ),
				'meta'                => self::write_meta( true, true, false ),
			),
			'delete-summary'       => array(
				'label'               => __( 'Delete post summary', 'ai-share-summarize' ),
				'description'         => __( 'Deletes the stored summary of one post. The plugin may generate a new one automatically the next time the post is saved; to keep the post without a summary, exclude it with set-post-exclusion instead.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array( 'post_id' => $post_id_input ),
					'required'             => array( 'post_id' ),
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post_id' => array( 'type' => 'integer' ),
						'deleted' => array(
							'type'        => 'boolean',
							'description' => __( 'False when the post had no summary to delete.', 'ai-share-summarize' ),
						),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_delete_summary' ),
				'permission_callback' => array( __CLASS__, 'can_write_post' ),
				'meta'                => self::write_meta( true, true, false ),
			),
			'set-post-exclusion'   => array(
				'label'               => __( 'Exclude or include a post', 'ai-share-summarize' ),
				'description'         => __( 'Hides or shows the share buttons, the summary, or both, on one post. These are the two exclusion boxes of the editor panel. Pass only what should change.', 'ai-share-summarize' ),
				'input_schema'        => array(
					'type'                 => 'object',
					'properties'           => array(
						'post_id' => $post_id_input,
						'buttons' => array(
							'type'        => 'boolean',
							'description' => __( 'True to hide the share buttons on this post, false to show them.', 'ai-share-summarize' ),
						),
						'summary' => array(
							'type'        => 'boolean',
							'description' => __( 'True to hide the summary on this post, false to show it.', 'ai-share-summarize' ),
						),
					),
					'required'             => array( 'post_id' ),
					'minProperties'        => 2,
					'additionalProperties' => false,
				),
				'output_schema'       => array(
					'type'       => 'object',
					'properties' => array(
						'post_id'          => array( 'type' => 'integer' ),
						'excluded_buttons' => array( 'type' => 'boolean' ),
						'excluded_summary' => array( 'type' => 'boolean' ),
					),
				),
				'execute_callback'    => array( __CLASS__, 'execute_set_post_exclusion' ),
				'permission_callback' => array( __CLASS__, 'can_write_post' ),
				'meta'                => self::write_meta( false, true, false ),
			),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Meta and permissions
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Meta of the read abilities
	 *
	 * `public` makes them discoverable to REST, MCP and agents on WP 7.1;
	 * `show_in_rest` says the same on 6.9 and 7.0, which do not know
	 * `public` (WP 7.1 resolves `show_in_rest ?? public`,
	 * wp-includes/abilities-api/class-wp-ability.php:370 in 7.1.5). Listing an
	 * ability is not calling it: every call goes through its permission
	 * callback. The annotations tell an MCP client how much ceremony a call
	 * deserves; `openWorldHint` is false because they answer from this site's
	 * own database.
	 *
	 * @since 2.9.0
	 * @return array
	 */
	private static function read_meta() {
		return array(
			'public'       => true,
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'      => true,
				'destructive'   => false,
				'idempotent'    => true,
				'openWorldHint' => false,
			),
		);
	}

	/**
	 * Meta of the write abilities
	 *
	 * Destructive means it may take away or replace what is there, not that it
	 * is important. The core REST route picks the HTTP method from these
	 * annotations (POST, or DELETE when destructive and idempotent,
	 * class-wp-rest-abilities-v1-run-controller.php:110-116 in 7.1.5).
	 *
	 * @since 2.9.0
	 * @param bool $destructive Whether it may replace or remove existing data.
	 * @param bool $idempotent  Whether repeating the same call changes nothing more.
	 * @param bool $open_world  Whether it may call an outside service (the AI provider).
	 * @return array
	 */
	private static function write_meta( $destructive, $idempotent, $open_world ) {
		return array(
			'public'       => true,
			'show_in_rest' => true,
			'annotations'  => array(
				'readonly'      => false,
				'destructive'   => (bool) $destructive,
				'idempotent'    => (bool) $idempotent,
				'openWorldHint' => (bool) $open_world,
			),
		);
	}

	/**
	 * Permission of the site-wide read abilities
	 *
	 * The analytics screen and its REST routes ask for the same
	 * (AyudaWP_AISS_REST_API::ayudawp_check_admin_permission()). The clicks
	 * table belongs to the site, so a subsite administrator only reads that
	 * subsite's.
	 *
	 * @since 2.9.0
	 * @return bool
	 */
	public static function can_manage() {
		return current_user_can( 'manage_options' );
	}

	/**
	 * Permission of the per-post read ability
	 *
	 * `edit_post` on that very post, the check of the editor panel and of the
	 * /summary/regenerate route. Input has already been validated against the
	 * schema when this runs (WP_Ability::execute(), class-wp-ability.php:828-836
	 * in 7.1.5), so post_id is a positive integer; for a post that does not
	 * exist, map_meta_cap() denies, and the caller learns nothing about it.
	 *
	 * @since 2.9.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_edit_post( $input = null ) {
		$post_id = self::post_id_from( $input );
		return $post_id > 0 && current_user_can( 'edit_post', $post_id );
	}

	/**
	 * Permission of the per-post write abilities
	 *
	 * can_edit_post() and then the switch for writes. A bool and not a
	 * WP_Error: WP_Ability::execute() replaces any permission error with its
	 * own generic one and raises _doing_it_wrong() with the message
	 * (class-wp-ability.php:838-851 in 7.1.5), so an error buys the caller
	 * nothing.
	 *
	 * @since 2.9.0
	 * @param mixed $input Ability input.
	 * @return bool
	 */
	public static function can_write_post( $input = null ) {
		if ( ! self::can_edit_post( $input ) ) {
			return false;
		}

		/**
		 * Whether the abilities that write may be used.
		 *
		 * Return false to keep the read abilities and turn off
		 * generate-summary, set-summary, delete-summary and
		 * set-post-exclusion on every channel (REST, MCP, PHP). The
		 * capability check still applies when this returns true.
		 *
		 * @since 2.9.0
		 * @param bool $allowed Whether writes are allowed. Default true.
		 */
		return (bool) apply_filters( 'ayudawp_aiss_can_write_via_abilities', true );
	}

	/*
	 * ---------------------------------------------------------------------
	 * Read abilities
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Execute get-summary
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_get_summary( $input = array() ) {
		$post = get_post( self::post_id_from( $input ) );
		if ( ! ( $post instanceof WP_Post ) ) {
			return self::no_post_error();
		}

		$state    = self::summary_state( $post->ID );
		$provider = $state['provider'];

		return array_merge(
			$state,
			array(
				'title'            => (string) $post->post_title,
				'post_type'        => (string) $post->post_type,
				'status'           => (string) $post->post_status,
				'up_to_date'       => 'manual' === $provider || ( '' !== $provider && ! AyudaWP_AISS_AI_Summary::should_regenerate( $post->ID, $post ) ),
				'shown'            => ayudawp_aiss_is_summary_active() && ayudawp_aiss_should_apply_summary( $post->ID ),
				'excluded_summary' => AyudaWP_AISS_Meta_Box::ayudawp_is_summary_excluded( $post->ID ),
				'excluded_buttons' => AyudaWP_AISS_Meta_Box::ayudawp_is_post_excluded( $post->ID ),
				'excluded_noindex' => ayudawp_aiss_is_noindex_excluded( $post->ID ),
				'too_short'        => AyudaWP_AISS_AI_Summary::is_below_minimum( $post ),
				'generating'       => self::is_generating( $post->ID ),
			)
		);
	}

	/**
	 * Execute get-summary-coverage
	 *
	 * Two columns per query and only published posts, so a site with tens of
	 * thousands of entries costs four cheap queries per content type and no
	 * post objects (rule «Un metadato de muchas entradas» of the shared
	 * CLAUDE.md). The noindex exclusion depends on the SEO plugin, post by
	 * post, so «excluded» counts the editor box only; get-summary tells the
	 * rest for a given post.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_get_summary_coverage( $input = array() ) {
		global $wpdb;

		$input   = is_array( $input ) ? $input : array();
		$types   = ayudawp_aiss_get_summary_post_types();
		$missing = isset( $input['missing_limit'] ) ? (int) $input['missing_limit'] : 20;

		if ( isset( $input['post_type'] ) ) {
			if ( ! in_array( $input['post_type'], $types, true ) ) {
				return new WP_Error(
					'ayudawp_aiss_type_not_enabled',
					__( 'Summaries are not enabled for that content type.', 'ai-share-summarize' )
				);
			}
			$types = array( $input['post_type'] );
		}

		$rows = array();
		foreach ( $types as $type ) {
			// phpcs:disable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching -- read-only counts for an agent, two columns over core tables; caching them would serve stale coverage right after a generate-summary call.
			$published = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = %s AND post_status = 'publish'",
					$type
				)
			);

			$providers = $wpdb->get_results(
				$wpdb->prepare(
					"SELECT COALESCE(pr.meta_value, '') AS provider, COUNT(DISTINCT p.ID) AS total
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s AND s.meta_value <> ''
					LEFT JOIN {$wpdb->postmeta} pr ON pr.post_id = p.ID AND pr.meta_key = %s
					WHERE p.post_type = %s AND p.post_status = 'publish'
					GROUP BY provider",
					AyudaWP_AISS_AI_Summary::META_SUMMARY,
					AyudaWP_AISS_AI_Summary::META_PROVIDER,
					$type
				),
				ARRAY_A
			);

			$excluded = (int) $wpdb->get_var(
				$wpdb->prepare(
					"SELECT COUNT(DISTINCT p.ID)
					FROM {$wpdb->posts} p
					INNER JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s AND e.meta_value NOT IN ('', '0')
					WHERE p.post_type = %s AND p.post_status = 'publish'",
					AyudaWP_AISS_Meta_Box::META_KEY_SUMMARY,
					$type
				)
			);

			$missing_rows = array();
			if ( $missing > 0 ) {
				$missing_rows = $wpdb->get_results(
					$wpdb->prepare(
						"SELECT p.ID AS post_id, p.post_title AS title
						FROM {$wpdb->posts} p
						LEFT JOIN {$wpdb->postmeta} s ON s.post_id = p.ID AND s.meta_key = %s
						LEFT JOIN {$wpdb->postmeta} e ON e.post_id = p.ID AND e.meta_key = %s
						WHERE p.post_type = %s AND p.post_status = 'publish'
						AND ( s.meta_value IS NULL OR s.meta_value = '' )
						AND ( e.meta_value IS NULL OR e.meta_value IN ('', '0') )
						GROUP BY p.ID, p.post_title, p.post_date
						ORDER BY p.post_date DESC, p.ID DESC
						LIMIT %d",
						AyudaWP_AISS_AI_Summary::META_SUMMARY,
						AyudaWP_AISS_Meta_Box::META_KEY_SUMMARY,
						$type,
						$missing
					),
					ARRAY_A
				);
			}
			// phpcs:enable WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			$by_provider  = array();
			$with_summary = 0;
			foreach ( (array) $providers as $row ) {
				$count                                      = (int) $row['total'];
				$by_provider[ (string) $row['provider'] ] = $count;
				$with_summary                              += $count;
			}

			$rows[] = array(
				'post_type'    => (string) $type,
				'published'    => $published,
				'with_summary' => $with_summary,
				'by_provider'  => (object) $by_provider,
				'excluded'     => $excluded,
				'missing'      => array_map(
					static function ( $row ) {
						return array(
							'post_id' => (int) $row['post_id'],
							'title'   => (string) $row['title'],
						);
					},
					(array) $missing_rows
				),
			);
		}

		return array(
			'mode'       => ayudawp_aiss_get_summary_mode(),
			'post_types' => $rows,
		);
	}

	/**
	 * Execute list-platforms
	 *
	 * @since 2.9.0
	 * @param array $input Validated input (none).
	 * @return array
	 */
	public static function execute_list_platforms( $input = array() ) {
		unset( $input );

		$options = get_option( 'ayudawp_aiss_options' );
		$options = is_array( $options ) ? $options : array();

		$in_content = ayudawp_aiss_get_content_ordered_buttons( $options );
		$bar_on     = ! empty( ayudawp_aiss_get_placements( 'floating_bar_placements' ) );
		$in_bar     = $bar_on ? ayudawp_aiss_get_floating_bar_buttons( $options ) : array();
		$copy       = ayudawp_aiss_get_copy_prompt_buttons();

		$platforms = array();
		foreach ( ayudawp_aiss_get_available_buttons() as $key => $name ) {
			$group       = self::platform_group( $key );
			$platforms[] = array(
				'key'             => (string) $key,
				'name'            => (string) $name,
				'group'           => $group,
				'in_content'      => in_array( $key, $in_content, true ),
				'in_floating_bar' => in_array( $key, $in_bar, true ),
				'prompt_in_url'   => 'ai' === $group ? ! in_array( $key, $copy, true ) : null,
			);
		}

		return array(
			'floating_bar' => $bar_on,
			'platforms'    => $platforms,
		);
	}

	/**
	 * Execute get-click-stats
	 *
	 * Same period and same comparison as the analytics screen
	 * (AyudaWP_AISS_REST_API::ayudawp_get_date_range() and its «previous»
	 * comparison), so the figures match what the site owner sees.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function execute_get_click_stats( $input = array() ) {
		$days  = self::days_from( $input );
		$range = self::date_range( $days );
		$now   = self::stats_row( AyudaWP_AISS_Database::ayudawp_get_stats( $range[0], $range[1] ) );

		$previous = null;
		$change   = null;
		if ( $days > 0 ) {
			$prev_end   = gmdate( 'Y-m-d', strtotime( $range[0] . ' -1 day' ) );
			// The current period runs from $days days ago to today, both
			// included, as on the analytics screen: $days + 1 days. The previous
			// one is as long (AyudaWP_AISS_Rest_API::ayudawp_get_compare_date_range()).
			$prev_start = gmdate( 'Y-m-d', strtotime( $prev_end . ' -' . $days . ' days' ) );
			$previous   = array_merge(
				array(
					'period_start' => $prev_start,
					'period_end'   => $prev_end,
				),
				self::stats_row( AyudaWP_AISS_Database::ayudawp_get_stats( $prev_start, $prev_end ) )
			);
			if ( $previous['total_clicks'] > 0 ) {
				$change = round( ( $now['total_clicks'] - $previous['total_clicks'] ) * 100 / $previous['total_clicks'], 1 );
			}
		}

		return array_merge(
			array(
				'period_start' => $range[0],
				'period_end'   => $range[1],
			),
			$now,
			array(
				'previous'       => $previous,
				'change_percent' => $change,
			)
		);
	}

	/**
	 * Execute get-top-content
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function execute_get_top_content( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$range = self::date_range( self::days_from( $input ) );
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 10;
		$rows  = AyudaWP_AISS_Database::ayudawp_get_top_content( $range[0], $range[1], max( 1, min( self::MAX_LIST, $limit ) ), 0 );

		$vigia  = class_exists( 'VigIA_Database' );
		$crawls = array();
		if ( $vigia && ! empty( $rows ) ) {
			$crawls = AyudaWP_AISS_Database::ayudawp_get_vigia_crawls_for_posts( wp_list_pluck( $rows, 'post_id' ), $range[0], $range[1] );
		}

		$items = array();
		foreach ( (array) $rows as $row ) {
			$item              = self::post_row( $row );
			$item['ai_crawls'] = $vigia ? ( isset( $crawls[ $item['post_id'] ] ) ? (int) $crawls[ $item['post_id'] ] : 0 ) : null;
			$items[]           = $item;
		}

		return array(
			'period_start' => $range[0],
			'period_end'   => $range[1],
			'vigia_active' => $vigia,
			'items'        => $items,
		);
	}

	/**
	 * Execute get-top-platforms
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function execute_get_top_platforms( $input = array() ) {
		$input = is_array( $input ) ? $input : array();
		$range = self::date_range( self::days_from( $input ) );
		$limit = isset( $input['limit'] ) ? (int) $input['limit'] : 20;
		$rows  = AyudaWP_AISS_Database::ayudawp_get_top_platforms( $range[0], $range[1], max( 1, min( 50, $limit ) ), 0 );

		$platforms = array();
		foreach ( (array) $rows as $row ) {
			$platforms[] = self::platform_row( (string) $row['platform'], (int) $row['click_count'] );
		}

		$posts    = null;
		$has_more = false;
		if ( isset( $input['platform'] ) && array_key_exists( $input['platform'], ayudawp_aiss_get_available_buttons() ) ) {
			$posts_limit = isset( $input['posts_limit'] ) ? max( 1, min( self::MAX_LIST, (int) $input['posts_limit'] ) ) : 20;
			$post_rows   = AyudaWP_AISS_Database::ayudawp_get_platform_posts( $input['platform'], $range[0], $range[1], $posts_limit );
			$has_more    = count( $post_rows ) > $posts_limit;
			$posts       = array_map( array( __CLASS__, 'post_row' ), array_slice( (array) $post_rows, 0, $posts_limit ) );
		}

		return array(
			'period_start' => $range[0],
			'period_end'   => $range[1],
			'platforms'    => $platforms,
			'posts'        => $posts,
			'has_more'     => $has_more,
		);
	}

	/**
	 * Execute get-post-clicks
	 *
	 * Answers for a post that no longer exists too: its clicks stay in the
	 * table, and the caller already has manage_options.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array
	 */
	public static function execute_get_post_clicks( $input = array() ) {
		$post_id = self::post_id_from( $input );
		$range   = self::date_range( self::days_from( $input ) );
		$rows    = AyudaWP_AISS_Database::ayudawp_get_post_platforms( $post_id, $range[0], $range[1] );

		$platforms = array();
		$total     = 0;
		foreach ( (array) $rows as $row ) {
			$clicks      = (int) $row['click_count'];
			$total      += $clicks;
			$platforms[] = self::platform_row( (string) $row['platform'], $clicks );
		}

		$post = get_post( $post_id );

		return array(
			'period_start' => $range[0],
			'period_end'   => $range[1],
			'post_id'      => $post_id,
			'title'        => $post instanceof WP_Post ? (string) $post->post_title : '',
			'total_clicks' => $total,
			'platforms'    => $platforms,
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Write abilities
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Execute generate-summary
	 *
	 * The checks that keep an agent from spending the site's AI quota for
	 * nothing, in order: summaries off, a post where the summary is not shown,
	 * a summary written by a person, a generation already in flight (the same
	 * lock the automatic path uses, AyudaWP_AISS_AI_Summary::maybe_generate()),
	 * and an up-to-date summary without force. Too short is refused by run()
	 * before any provider call. One post per call on purpose: a batch would
	 * spend in one request what nobody saw coming, and would time out.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_generate_summary( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = self::post_id_from( $input );
		$post    = get_post( $post_id );
		if ( ! ( $post instanceof WP_Post ) ) {
			return self::no_post_error();
		}

		// The schema lets "true" and "false" through as strings, and only the
		// REST route of WordPress 7.1 turns them into booleans: a direct
		// execute(), as an MCP server makes, and 6.9 and 7.0 pass them as they
		// come, where ! empty( 'false' ) is true.
		$force       = isset( $input['force'] ) && rest_sanitize_boolean( $input['force'] );
		$extractive  = isset( $input['method'] ) && 'extractive' === $input['method'];
		$overwrite   = isset( $input['overwrite_manual'] ) && rest_sanitize_boolean( $input['overwrite_manual'] );
		$provider    = (string) get_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_PROVIDER, true );
		$was_current = '' !== $provider && 'manual' !== $provider && ! AyudaWP_AISS_AI_Summary::should_regenerate( $post_id, $post );

		if ( ! ayudawp_aiss_is_summary_active() ) {
			return new WP_Error( 'ayudawp_aiss_summary_disabled', __( 'Summaries are turned off on this site.', 'ai-share-summarize' ) );
		}
		if ( ! ayudawp_aiss_should_apply_summary( $post_id ) ) {
			return new WP_Error( 'ayudawp_aiss_summary_not_shown', __( 'The summary is not shown on this post: its content type does not have summaries enabled, or the post is excluded.', 'ai-share-summarize' ) );
		}
		if ( 'manual' === $provider && ! $overwrite ) {
			return new WP_Error( 'ayudawp_aiss_manual_summary', __( 'This summary was written by a person. Pass overwrite_manual to replace it.', 'ai-share-summarize' ) );
		}
		if ( self::is_generating( $post_id ) ) {
			return new WP_Error( 'ayudawp_aiss_generation_in_progress', __( 'A summary for this post is already being generated. Try again in a few minutes.', 'ai-share-summarize' ) );
		}

		if ( $was_current && ! $force ) {
			return array_merge( self::summary_state( $post_id ), array( 'generated' => false ) );
		}

		// Same lock as the automatic path, so a save or the self-heal does not
		// start a second paid generation meanwhile; run() releases it.
		set_transient( AyudaWP_AISS_AI_Summary::LOCK_PREFIX . $post_id, time(), 5 * MINUTE_IN_SECONDS );

		// Forced: a manual summary has to be replaced even though its hash
		// may still match, and an outdated one is regenerated either way.
		$result = AyudaWP_AISS_AI_Summary::run( $post_id, true, $extractive );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return array_merge( self::summary_state( $post_id ), array( 'generated' => true ) );
	}

	/**
	 * Execute set-summary
	 *
	 * Stored the way the classic meta box stores it (class-meta-box.php,
	 * ayudawp_save_meta_box()): sanitize_textarea_field(), which keeps the
	 * newlines of list mode, and provider «manual». The hash is not touched,
	 * as there. Whoever calls this may lack unfiltered_html; the text is
	 * printed through esc_html() item by item
	 * (AyudaWP_AISS_AI_Summary::get_summary_html()), and the harness
	 * abilities.php writes «< div id=x class=y>» through here and checks
	 * the front (rule 26).
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_set_summary( $input = array() ) {
		$post_id = self::post_id_from( $input );
		if ( ! ( get_post( $post_id ) instanceof WP_Post ) ) {
			return self::no_post_error();
		}

		/*
		 * Only where the summary applies, like the meta box and the REST meta
		 * (AyudaWP_AISS_AI_Summary::register_meta()). A summary written on any
		 * other type would show nowhere today and appear the day that type is
		 * enabled, long after anyone remembers writing it.
		 */
		if ( ! in_array( get_post_type( $post_id ), ayudawp_aiss_get_summary_post_types(), true ) ) {
			return new WP_Error(
				'ayudawp_aiss_type_not_enabled',
				__( 'Summaries are not enabled for that content type.', 'ai-share-summarize' )
			);
		}

		$text = isset( $input['summary'] ) && is_string( $input['summary'] ) ? sanitize_textarea_field( $input['summary'] ) : '';
		if ( '' === trim( $text ) ) {
			return new WP_Error( 'ayudawp_aiss_empty_summary', __( 'The summary is empty once markup is removed. To remove a summary, use delete-summary.', 'ai-share-summarize' ) );
		}

		update_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_SUMMARY, $text );
		update_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_PROVIDER, 'manual' );
		self::touch_post( $post_id, 'manual' );

		return self::summary_state( $post_id );
	}

	/**
	 * Execute delete-summary
	 *
	 * The three metas, as the classic meta box does when its textarea is
	 * emptied: the hash too, or should_regenerate() would see no change and
	 * the automatic path would never fill the summary again.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_delete_summary( $input = array() ) {
		$post_id = self::post_id_from( $input );
		if ( ! ( get_post( $post_id ) instanceof WP_Post ) ) {
			return self::no_post_error();
		}

		$had = '' !== (string) get_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_SUMMARY, true );

		delete_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_SUMMARY );
		delete_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_PROVIDER );
		delete_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_HASH );

		if ( $had ) {
			self::touch_post( $post_id, '' );
		}

		return array(
			'post_id' => $post_id,
			'deleted' => $had,
		);
	}

	/**
	 * Execute set-post-exclusion
	 *
	 * Same values as the classic meta box: '1' to exclude, no meta to include.
	 *
	 * @since 2.9.0
	 * @param array $input Validated input.
	 * @return array|WP_Error
	 */
	public static function execute_set_post_exclusion( $input = array() ) {
		$input   = is_array( $input ) ? $input : array();
		$post_id = self::post_id_from( $input );
		if ( ! ( get_post( $post_id ) instanceof WP_Post ) ) {
			return self::no_post_error();
		}

		$keys = array(
			'buttons' => AyudaWP_AISS_Meta_Box::META_KEY,
			'summary' => AyudaWP_AISS_Meta_Box::META_KEY_SUMMARY,
		);

		$changed = false;
		foreach ( $keys as $field => $meta_key ) {
			if ( ! isset( $input[ $field ] ) ) {
				continue;
			}
			$changed = true;
			// "true" as a string, see execute_generate_summary().
			if ( rest_sanitize_boolean( $input[ $field ] ) ) {
				update_post_meta( $post_id, $meta_key, '1' );
			} else {
				delete_post_meta( $post_id, $meta_key );
			}
		}

		if ( ! $changed ) {
			return new WP_Error( 'ayudawp_aiss_nothing_to_change', __( 'Pass buttons, summary or both.', 'ai-share-summarize' ) );
		}

		clean_post_cache( $post_id );

		return array(
			'post_id'          => $post_id,
			'excluded_buttons' => AyudaWP_AISS_Meta_Box::ayudawp_is_post_excluded( $post_id ),
			'excluded_summary' => AyudaWP_AISS_Meta_Box::ayudawp_is_summary_excluded( $post_id ),
		);
	}

	/*
	 * ---------------------------------------------------------------------
	 * Helpers
	 * ---------------------------------------------------------------------
	 */

	/**
	 * Post ID from the input, 0 when missing or not positive
	 *
	 * @since 2.9.0
	 * @param mixed $input Ability input.
	 * @return int
	 */
	private static function post_id_from( $input ) {
		if ( ! is_array( $input ) || ! isset( $input['post_id'] ) || ! is_numeric( $input['post_id'] ) ) {
			return 0;
		}
		return max( 0, (int) $input['post_id'] );
	}

	/**
	 * Days from the input, 30 when missing
	 *
	 * @since 2.9.0
	 * @param mixed $input Ability input.
	 * @return int
	 */
	private static function days_from( $input ) {
		if ( ! is_array( $input ) || ! isset( $input['days'] ) || ! is_numeric( $input['days'] ) ) {
			return 30;
		}
		return max( 0, min( 3650, (int) $input['days'] ) );
	}

	/**
	 * First and last day of the period, as the analytics screen computes them
	 *
	 * Clicks are stored in site time (current_time( 'mysql' ),
	 * class-database.php), so the days are in site time too.
	 *
	 * @since 2.9.0
	 * @param int $days Days to look back; 0 for everything.
	 * @return array{0:string,1:string} Start and end, Y-m-d.
	 */
	private static function date_range( $days ) {
		$end   = wp_date( 'Y-m-d' );
		$start = 0 === $days ? '2020-01-01' : wp_date( 'Y-m-d', strtotime( '-' . $days . ' days' ) );
		return array( $start, $end );
	}

	/**
	 * Totals of a stats query as integers
	 *
	 * @since 2.9.0
	 * @param array $row Row from AyudaWP_AISS_Database::ayudawp_get_stats().
	 * @return array
	 */
	private static function stats_row( $row ) {
		$row = is_array( $row ) ? $row : array();
		return array(
			'total_clicks'     => isset( $row['total_clicks'] ) ? (int) $row['total_clicks'] : 0,
			'unique_platforms' => isset( $row['unique_platforms'] ) ? (int) $row['unique_platforms'] : 0,
			'unique_posts'     => isset( $row['unique_posts'] ) ? (int) $row['unique_posts'] : 0,
		);
	}

	/**
	 * A post row of the analytics, with the post's current title and address
	 *
	 * The title stored with each click is the one the post had then; the
	 * current one is shown when the post still exists.
	 *
	 * @since 2.9.0
	 * @param array $row Row with post_id, post_title and click_count.
	 * @return array
	 */
	public static function post_row( $row ) {
		$post_id = isset( $row['post_id'] ) ? (int) $row['post_id'] : 0;
		$post    = $post_id > 0 ? get_post( $post_id ) : null;
		$url     = $post instanceof WP_Post ? get_permalink( $post ) : false;

		return array(
			'post_id' => $post_id,
			'title'   => $post instanceof WP_Post ? (string) $post->post_title : ( isset( $row['post_title'] ) ? (string) $row['post_title'] : '' ),
			'url'     => is_string( $url ) ? $url : '',
			'clicks'  => isset( $row['click_count'] ) ? (int) $row['click_count'] : 0,
		);
	}

	/**
	 * A platform row of the analytics
	 *
	 * @since 2.9.0
	 * @param string $key    Button key as stored with the click.
	 * @param int    $clicks Clicks.
	 * @return array
	 */
	private static function platform_row( $key, $clicks ) {
		$names = ayudawp_aiss_get_available_buttons();
		return array(
			'key'    => $key,
			'name'   => isset( $names[ $key ] ) ? (string) $names[ $key ] : $key,
			'group'  => self::platform_group( $key ),
			'clicks' => (int) $clicks,
		);
	}

	/**
	 * Group of a button: an AI assistant, a social network or a browser action
	 *
	 * The Google preferred source button counts as an action: it opens a
	 * Google tool, it shares nothing.
	 *
	 * @since 2.9.0
	 * @param string $key Button key.
	 * @return string 'ai', 'social' or 'action'.
	 */
	private static function platform_group( $key ) {
		if ( in_array( $key, ayudawp_aiss_get_ai_buttons(), true ) ) {
			return 'ai';
		}
		if ( 'google_preferred' === $key || in_array( $key, ayudawp_aiss_get_action_buttons(), true ) ) {
			return 'action';
		}
		return 'social';
	}

	/**
	 * Stored summary of a post, as the abilities return it
	 *
	 * @since 2.9.0
	 * @param int $post_id Post ID.
	 * @return array post_id, summary, items, provider.
	 */
	private static function summary_state( $post_id ) {
		$summary  = (string) get_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_SUMMARY, true );
		$provider = (string) get_post_meta( $post_id, AyudaWP_AISS_AI_Summary::META_PROVIDER, true );
		// The output schema is a closed list; anything else (no summary, or a
		// value written by hand through the REST meta) is reported as unknown.
		if ( '' === $summary || ! in_array( $provider, array( 'wp_ai_client', 'extractive', 'manual' ), true ) ) {
			$provider = '';
		}

		return array(
			'post_id'  => (int) $post_id,
			'summary'  => $summary,
			'items'    => AyudaWP_AISS_AI_Summary::get_summary_items( $summary ),
			'provider' => $provider,
		);
	}

	/**
	 * Whether a generation for the post is running or queued
	 *
	 * The test of AyudaWP_AISS_AI_Summary::maybe_generate(): a lock younger
	 * than LOCK_RESCUE_AGE, or any lock with its event still in the queue. An
	 * older lock with nothing queued is an orphan and does not count.
	 *
	 * @since 2.9.0
	 * @param int $post_id Post ID.
	 * @return bool
	 */
	private static function is_generating( $post_id ) {
		$lock = get_transient( AyudaWP_AISS_AI_Summary::LOCK_PREFIX . $post_id );
		if ( ! $lock ) {
			return false;
		}
		return ( time() - (int) $lock ) < AyudaWP_AISS_AI_Summary::LOCK_RESCUE_AGE
			|| false !== wp_next_scheduled( AyudaWP_AISS_AI_Summary::CRON_HOOK, array( (int) $post_id ) );
	}

	/**
	 * Purge caches after a summary changes outside a post save
	 *
	 * A save fires the hooks page caches listen to; an ability saves no post.
	 * Same two steps as the end of AyudaWP_AISS_AI_Summary::run().
	 *
	 * @since 2.9.0
	 * @param int    $post_id  Post ID.
	 * @param string $provider New provider: 'manual', or '' when deleted.
	 */
	private static function touch_post( $post_id, $provider ) {
		clean_post_cache( $post_id );

		/** This action is documented in includes/class-ai-summary.php */
		do_action( 'ayudawp_aiss_summary_generated', $post_id, $provider );
	}

	/**
	 * Error for a post that does not exist
	 *
	 * Only reachable from PHP calls that skip the permission check; through
	 * WP_Ability::execute() the edit_post check denies first.
	 *
	 * @since 2.9.0
	 * @return WP_Error
	 */
	private static function no_post_error() {
		return new WP_Error( 'ayudawp_aiss_no_post', __( 'Post not found.', 'ai-share-summarize' ) );
	}
}
