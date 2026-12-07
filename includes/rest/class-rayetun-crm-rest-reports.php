<?php
/**
 * Dashboard & reports REST controller.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Read-only routes for the dashboard and report datasets.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Rest_Reports {

	/**
	 * REST namespace.
	 *
	 * @var string
	 */
	private $namespace;

	/**
	 * Constructor.
	 *
	 * @since 1.0.0
	 *
	 * @param string $namespace REST namespace.
	 */
	public function __construct( $namespace ) {
		$this->namespace = $namespace;
	}

	/**
	 * Registers routes.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public function register_routes() {
		register_rest_route(
			$this->namespace,
			'/dashboard',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_dashboard' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'pipeline' => array( 'type' => 'integer', 'minimum' => 0, 'sanitize_callback' => 'absint' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/reports/contacts-over-time',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_contacts_over_time' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'period' => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_key' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/reports/sources',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_sources' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/reports/pipeline',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_pipeline_report' ),
				'permission_callback' => array( $this, 'can_view' ),
				'args'                => array(
					'pipeline' => array( 'type' => 'integer', 'minimum' => 0, 'sanitize_callback' => 'absint' ),
				),
			)
		);

		if ( Rayetun_CRM_Modules::is_enabled( 'pipeline' ) ) {
			register_rest_route(
				$this->namespace,
				'/reports/funnel',
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_funnel' ),
					'permission_callback' => array( $this, 'can_view' ),
					'args'                => array(
						'pipeline' => array( 'type' => 'integer', 'minimum' => 0, 'sanitize_callback' => 'absint' ),
						'split'    => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
						'from'     => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
						'to'       => array( 'type' => 'string', 'sanitize_callback' => 'sanitize_text_field' ),
					),
				)
			);
		}
	}

	/**
	 * Permission callback.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_view() {
		return current_user_can( Rayetun_CRM_Capabilities::VIEW );
	}

	/**
	 * GET /dashboard?pipeline=.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Accepts `pipeline` for the stage card.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_dashboard( WP_REST_Request $request ) {
		return rest_ensure_response( Rayetun_CRM_Reports::dashboard( (int) $request['pipeline'] ) );
	}

	/**
	 * GET /reports/contacts-over-time.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_contacts_over_time( WP_REST_Request $request ) {
		$period = ( 'month' === (string) $request['period'] ) ? 'month' : 'week';
		return rest_ensure_response( Rayetun_CRM_Reports::contacts_over_time( $period ) );
	}

	/**
	 * GET /reports/sources.
	 *
	 * @since 1.0.0
	 *
	 * @return WP_REST_Response
	 */
	public function get_sources() {
		return rest_ensure_response( Rayetun_CRM_Reports::source_breakdown() );
	}

	/**
	 * GET /reports/pipeline?pipeline=.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Accepts `pipeline`.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_pipeline_report( WP_REST_Request $request ) {
		return rest_ensure_response( Rayetun_CRM_Reports::pipeline_report( (int) $request['pipeline'] ) );
	}

	/**
	 * GET /reports/funnel?pipeline=&split=tag|field:{key}&from=&to=.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_funnel( WP_REST_Request $request ) {
		$result = Rayetun_CRM_Reports::funnel(
			array(
				'pipeline' => (int) $request['pipeline'],
				'split'    => (string) $request['split'],
				'from'     => (string) $request['from'],
				'to'       => (string) $request['to'],
			)
		);

		return is_wp_error( $result ) ? $result : rest_ensure_response( $result );
	}
}
