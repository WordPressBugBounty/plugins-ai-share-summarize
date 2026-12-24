<?php
/**
 * Site Health test for SummarIA plugin
 *
 * Checks that a visitor without a session reaches the two public REST routes
 * the plugin needs: the one that counts clicks and, when the site offers it,
 * the one behind the "Generate AI summary" button. A security plugin that
 * closes the REST API to visitors leaves both dead without a word.
 *
 * @package AiShareSummarize
 * @since 2.10.2
 */

// Prevent direct access.
if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

/**
 * Site Health test
 */
class AyudaWP_AISS_Site_Health {

	/**
	 * Route the Site Health screen asks for the result
	 */
	const ROUTE = '/site-health/public-routes';

	/**
	 * Hook the test and its route
	 */
	public static function init() {
		add_filter( 'site_status_tests', array( __CLASS__, 'ayudawp_add_test' ) );
		add_action( 'rest_api_init', array( __CLASS__, 'ayudawp_register_route' ) );
	}

	/**
	 * Add the test to Site Health
	 *
	 * Asynchronous, like every core test that makes a request, so the screen
	 * does not wait for it.
	 *
	 * @param array $tests Site Health tests.
	 * @return array
	 */
	public static function ayudawp_add_test( $tests ) {
		$tests['async']['ayudawp_aiss_public_routes'] = array(
			'label'             => __( 'SummarIA for visitors', 'ai-share-summarize' ),
			'test'              => rest_url( AyudaWP_AISS_REST_API::API_NAMESPACE . self::ROUTE ),
			'has_rest'          => true,
			'async_direct_test' => array( __CLASS__, 'ayudawp_run_test' ),
		);
		return $tests;
	}

	/**
	 * Register the route that runs the test
	 */
	public static function ayudawp_register_route() {
		register_rest_route(
			AyudaWP_AISS_REST_API::API_NAMESPACE,
			self::ROUTE,
			array(
				'methods'             => 'GET',
				'callback'            => array( __CLASS__, 'ayudawp_run_test' ),
				'permission_callback' => array( __CLASS__, 'ayudawp_can_run_test' ),
			)
		);
	}

	/**
	 * Same capability as the Site Health screen
	 *
	 * @return bool
	 */
	public static function ayudawp_can_run_test() {
		return current_user_can( 'view_site_health_checks' );
	}

	/**
	 * Run the test
	 *
	 * @return array Result in the format of Site Health.
	 */
	public static function ayudawp_run_test() {
		$routes = array(
			'/track' => __( 'Clicks on the buttons are not counted.', 'ai-share-summarize' ),
		);

		$summary = ayudawp_aiss_get_summary_options();
		if ( ! empty( $summary['ai_summary_frontend_button'] ) ) {
			$routes['/summary/generate'] = __( 'The button that lets visitors generate the summary does nothing.', 'ai-share-summarize' );
		}

		$blocked = array();
		$unknown = '';
		foreach ( $routes as $route => $effect ) {
			$answer = self::ayudawp_ask_as_visitor( $route );
			if ( is_wp_error( $answer ) ) {
				$unknown = $answer->get_error_message();
			} elseif ( 0 !== $answer ) {
				$blocked[ $route ] = array(
					'code'   => $answer,
					'effect' => $effect,
				);
			}
		}

		$result = array(
			'label'       => __( 'Visitors can use everything in SummarIA', 'ai-share-summarize' ),
			'status'      => 'good',
			'badge'       => array(
				'label' => 'SummarIA',
				'color' => 'blue',
			),
			'description' => '<p>' . esc_html__( 'The addresses SummarIA needs answer to people who are not logged in.', 'ai-share-summarize' ) . '</p>',
			'actions'     => '',
			'test'        => 'ayudawp_aiss_public_routes',
		);

		if ( $blocked ) {
			$result['status'] = 'recommended';
			$result['label']  = __( 'Something on this site blocks SummarIA for visitors', 'ai-share-summarize' );
			$list             = '';
			foreach ( $blocked as $route => $data ) {
				$list .= '<li><code>' . esc_html( AyudaWP_AISS_REST_API::API_NAMESPACE . $route ) . '</code> ('
					/* translators: %d: HTTP response code, such as 401 */
					. esc_html( sprintf( __( 'response code %d', 'ai-share-summarize' ), $data['code'] ) )
					. '): ' . esc_html( $data['effect'] ) . '</li>';
			}
			$result['description'] = '<p>' . esc_html__( 'These addresses do not answer to people who are not logged in:', 'ai-share-summarize' ) . '</p>'
				. '<ul>' . $list . '</ul>'
				. '<p>' . esc_html__( 'It is usually a security plugin or a firewall that closes the REST API to visitors. Allow these addresses in its settings.', 'ai-share-summarize' ) . '</p>';
		} elseif ( '' !== $unknown ) {
			$result['status']      = 'recommended';
			$result['label']       = __( 'SummarIA could not check whether it works for visitors', 'ai-share-summarize' );
			$result['description'] = '<p>' . esc_html__( 'The site could not make a request to itself. The error was:', 'ai-share-summarize' ) . ' ' . esc_html( $unknown ) . '</p>';
		}

		return $result;
	}

	/**
	 * Ask one route as a visitor would
	 *
	 * With an empty body: each of these routes needs a parameter, so when it is
	 * within reach core answers "missing parameter" (400) before running it. No
	 * click is counted and no summary is generated. Anything that closes the
	 * REST API answers earlier, with its own code.
	 *
	 * @param string $route Route, starting with a slash.
	 * @return int|WP_Error 0 when the route is within reach, the response code
	 *                      when it is not, or the error of the request.
	 */
	private static function ayudawp_ask_as_visitor( $route ) {
		$response = wp_remote_post(
			rest_url( AyudaWP_AISS_REST_API::API_NAMESPACE . $route ),
			array(
				'timeout'   => 10,
				'headers'   => array( 'Content-Type' => 'application/json' ),
				'body'      => '{}',
				/** This filter is documented in wp-includes/class-wp-http-streams.php */
				'sslverify' => apply_filters( 'https_local_ssl_verify', false ), // phpcs:ignore WordPress.NamingConventions.PrefixAllGlobals.NonPrefixedHooknameFound -- Core filter, as in WP_Site_Health::can_perform_loopback().
			)
		);

		if ( is_wp_error( $response ) ) {
			return $response;
		}

		$data = json_decode( wp_remote_retrieve_body( $response ), true );
		if ( is_array( $data ) && isset( $data['code'] ) && 'rest_missing_callback_param' === $data['code'] ) {
			return 0;
		}

		return (int) wp_remote_retrieve_response_code( $response );
	}
}
