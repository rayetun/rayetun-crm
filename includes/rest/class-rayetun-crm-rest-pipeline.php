<?php
/**
 * Pipeline & deals REST controller.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Routes for pipelines, the Kanban board, and deals.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Rest_Pipeline {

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
			'/pipelines',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_pipelines' ),
					'permission_callback' => array( $this, 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'create_pipeline' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_pipeline' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_pipeline' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)/stages',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'save_stages' ),
				'permission_callback' => array( $this, 'can_manage' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)/board',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_board' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/pipelines/(?P<id>\d+)/analytics',
			array(
				'methods'             => WP_REST_Server::READABLE,
				'callback'            => array( $this, 'get_analytics' ),
				'permission_callback' => array( $this, 'can_view' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/deals',
			array(
				'methods'             => WP_REST_Server::CREATABLE,
				'callback'            => array( $this, 'create_deal' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/deals/(?P<id>\d+)',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_deal' ),
					'permission_callback' => array( $this, 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::EDITABLE,
					'callback'            => array( $this, 'update_deal' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
				array(
					'methods'             => WP_REST_Server::DELETABLE,
					'callback'            => array( $this, 'delete_deal' ),
					'permission_callback' => array( $this, 'can_manage' ),
				),
			)
		);

		register_rest_route(
			$this->namespace,
			'/deals/(?P<id>\d+)/move',
			array(
				'methods'             => WP_REST_Server::EDITABLE,
				'callback'            => array( $this, 'move_deal' ),
				'permission_callback' => array( $this, 'can_edit' ),
			)
		);

		register_rest_route(
			$this->namespace,
			'/deals/(?P<id>\d+)/activities',
			array(
				array(
					'methods'             => WP_REST_Server::READABLE,
					'callback'            => array( $this, 'get_deal_activities' ),
					'permission_callback' => array( $this, 'can_view' ),
				),
				array(
					'methods'             => WP_REST_Server::CREATABLE,
					'callback'            => array( $this, 'log_deal_activity' ),
					'permission_callback' => array( $this, 'can_edit' ),
				),
			)
		);
	}

	/**
	 * GET /deals/{id}/activities.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_deal_activities( WP_REST_Request $request ) {
		$id = (int) $request['id'];

		if ( ! Rayetun_CRM_Deals::get( $id ) ) {
			return new WP_Error( 'rayetun_crm_deal_not_found', __( 'Deal not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( Rayetun_CRM_Activities::for_deal( $id ) );
	}

	/**
	 * POST /deals/{id}/activities: logs an activity on a deal.
	 *
	 * The entry also goes on a linked contact's timeline: the contact_id in the
	 * body when it is linked to the deal, otherwise the deal's first contact.
	 * A deal without contacts gets a deal-only entry.
	 *
	 * @since 1.1.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function log_deal_activity( WP_REST_Request $request ) {
		$id   = (int) $request['id'];
		$deal = Rayetun_CRM_Deals::get( $id );

		if ( ! $deal ) {
			return new WP_Error( 'rayetun_crm_deal_not_found', __( 'Deal not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$body       = (array) $request->get_json_params();
		$linked     = wp_list_pluck( (array) $deal['contacts'], 'id' );
		$wanted     = isset( $body['contact_id'] ) ? absint( $body['contact_id'] ) : 0;
		$contact_id = in_array( $wanted, $linked, true ) ? $wanted : ( $linked ? (int) $linked[0] : 0 );

		$result = Rayetun_CRM_Activities::log_external( $contact_id, $id, $body );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$response = rest_ensure_response(
			array(
				'activity_id' => $result['activity_id'],
				'task'        => $result['task_id'] ? Rayetun_CRM_Tasks::get( $result['task_id'] ) : null,
				'contact_id'  => $contact_id,
				'items'       => Rayetun_CRM_Activities::for_deal( $id ),
			)
		);
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * View permission.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_view() {
		return current_user_can( Rayetun_CRM_Capabilities::VIEW );
	}

	/**
	 * Edit permission.
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_edit() {
		return current_user_can( Rayetun_CRM_Capabilities::EDIT );
	}

	/**
	 * Manage permission — required for destructive actions (deletion).
	 *
	 * @since 1.0.0
	 *
	 * @return bool
	 */
	public function can_manage() {
		return current_user_can( Rayetun_CRM_Capabilities::MANAGE );
	}

	/**
	 * GET /pipelines: all pipelines with their stages and open-deal counts.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Each pipeline has `open_count`.
	 *
	 * @return WP_REST_Response
	 */
	public function get_pipelines() {
		return rest_ensure_response( self::with_counts( Rayetun_CRM_Pipelines::all() ) );
	}

	/**
	 * Adds `open_count` to each pipeline.
	 *
	 * @since 1.2.0
	 *
	 * @param array[] $pipelines Pipelines.
	 * @return array[]
	 */
	private static function with_counts( array $pipelines ) {
		$counts = Rayetun_CRM_Pipelines::open_counts();
		foreach ( $pipelines as &$pipeline ) {
			$pipeline['open_count'] = isset( $counts[ $pipeline['id'] ] ) ? $counts[ $pipeline['id'] ] : 0;
		}
		unset( $pipeline );

		return $pipelines;
	}

	/**
	 * POST /pipelines: creates a pipeline (manage capability).
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Accepts `copy_from`; needs the manage capability.
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_pipeline( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		$id   = Rayetun_CRM_Pipelines::create(
			isset( $body['name'] ) ? (string) $body['name'] : '',
			array( 'copy_from' => isset( $body['copy_from'] ) ? absint( $body['copy_from'] ) : 0 )
		);

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$created  = self::with_counts( array( Rayetun_CRM_Pipelines::get( $id ) ) );
		$response = rest_ensure_response( $created[0] );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * PUT/PATCH /pipelines/{id}: rename, or make it the default (manage).
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_pipeline( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		$data = array();
		if ( array_key_exists( 'name', $body ) ) {
			$data['name'] = (string) $body['name'];
		}
		if ( array_key_exists( 'is_default', $body ) ) {
			$data['is_default'] = $body['is_default'];
		}

		$result = Rayetun_CRM_Pipelines::update( (int) $request['id'], $data );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$updated = self::with_counts( array( Rayetun_CRM_Pipelines::get( (int) $request['id'] ) ) );

		return rest_ensure_response( $updated[0] );
	}

	/**
	 * DELETE /pipelines/{id} (manage). Body: { deals: move|delete,
	 * pipeline_id, stage_map } when the pipeline has deals.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_pipeline( WP_REST_Request $request ) {
		$body = (array) $request->get_json_params();
		$args = array(
			'deals'       => isset( $body['deals'] ) ? (string) $body['deals'] : '',
			'pipeline_id' => isset( $body['pipeline_id'] ) ? absint( $body['pipeline_id'] ) : 0,
			'stage_map'   => isset( $body['stage_map'] ) && is_array( $body['stage_map'] ) ? $body['stage_map'] : array(),
		);

		$result = Rayetun_CRM_Pipelines::delete( (int) $request['id'], $args );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'deleted' => true ) + $result );
	}

	/**
	 * PUT /pipelines/{id}/stages (manage): saves the whole stage list.
	 * Body: { stages: [ { id, name, color, kind } ], reassign: { old: new } }.
	 *
	 * @since 1.2.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function save_stages( WP_REST_Request $request ) {
		$body     = (array) $request->get_json_params();
		$stages   = isset( $body['stages'] ) && is_array( $body['stages'] ) ? $body['stages'] : null;
		$reassign = isset( $body['reassign'] ) && is_array( $body['reassign'] ) ? $body['reassign'] : array();

		if ( null === $stages ) {
			return new WP_Error( 'rayetun_crm_stages_required', __( 'Send the list of stages.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$result = Rayetun_CRM_Pipelines::save_stages( (int) $request['id'], $stages, $reassign );
		if ( is_wp_error( $result ) ) {
			return $result;
		}

		$saved = self::with_counts( array( $result ) );

		return rest_ensure_response( $saved[0] );
	}

	/**
	 * GET /pipelines/{id}/board.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_board( WP_REST_Request $request ) {
		$board = Rayetun_CRM_Deals::board( (int) $request['id'] );

		if ( is_wp_error( $board ) ) {
			return $board;
		}

		return rest_ensure_response( $board );
	}

	/**
	 * GET /pipelines/{id}/analytics.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response
	 */
	public function get_analytics( WP_REST_Request $request ) {
		return rest_ensure_response( Rayetun_CRM_Deals::analytics( (int) $request['id'] ) );
	}

	/**
	 * POST /deals.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function create_deal( WP_REST_Request $request ) {
		$id = Rayetun_CRM_Deals::create( (array) $request->get_json_params() );

		if ( is_wp_error( $id ) ) {
			return $id;
		}

		$response = rest_ensure_response( Rayetun_CRM_Deals::get( $id ) );
		$response->set_status( 201 );

		return $response;
	}

	/**
	 * GET /deals/{id}.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function get_deal( WP_REST_Request $request ) {
		$deal = Rayetun_CRM_Deals::get( (int) $request['id'] );

		if ( ! $deal ) {
			return new WP_Error( 'rayetun_crm_deal_not_found', __( 'Deal not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		return rest_ensure_response( $deal );
	}

	/**
	 * PUT/PATCH /deals/{id}.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function update_deal( WP_REST_Request $request ) {
		$result = Rayetun_CRM_Deals::update( (int) $request['id'], (array) $request->get_json_params() );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( Rayetun_CRM_Deals::get( (int) $request['id'] ) );
	}

	/**
	 * DELETE /deals/{id}.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function delete_deal( WP_REST_Request $request ) {
		$result = Rayetun_CRM_Deals::delete( (int) $request['id'] );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( array( 'deleted' => true ) );
	}

	/**
	 * PUT/PATCH /deals/{id}/move.
	 *
	 * @since 1.0.0
	 *
	 * @param WP_REST_Request $request Request.
	 * @return WP_REST_Response|WP_Error
	 */
	public function move_deal( WP_REST_Request $request ) {
		$body     = (array) $request->get_json_params();
		$stage_id = isset( $body['stage_id'] ) ? (int) $body['stage_id'] : 0;

		$result = Rayetun_CRM_Deals::move( (int) $request['id'], $stage_id );

		if ( is_wp_error( $result ) ) {
			return $result;
		}

		return rest_ensure_response( Rayetun_CRM_Deals::get( (int) $request['id'] ) );
	}
}
