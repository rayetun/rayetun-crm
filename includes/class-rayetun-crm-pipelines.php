<?php
/**
 * Pipelines and stages model.
 *
 * A pipeline is an ordered set of stages that deals move through. A site can
 * have as many pipelines as it needs.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repository for pipelines and their stages.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Pipelines {

	/**
	 * Returns all pipelines, each with its ordered stages.
	 *
	 * @since 1.0.0
	 *
	 * @return array[]
	 */
	public static function all() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT * FROM %i ORDER BY sort ASC, id ASC', Rayetun_CRM_DB::table( 'pipelines' ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::format_pipeline( $row );
		}

		return $out;
	}

	/**
	 * Returns one pipeline with its stages, or null.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Pipeline ID.
	 * @return array|null
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Rayetun_CRM_DB::table( 'pipelines' ), (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $row ? self::format_pipeline( $row ) : null;
	}

	/**
	 * Returns the default pipeline's ID (creating a fallback only if none exist).
	 *
	 * @since 1.0.0
	 *
	 * @return int
	 */
	public static function default_pipeline_id() {
		global $wpdb;

		$table = Rayetun_CRM_DB::table( 'pipelines' );
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i ORDER BY is_default DESC, sort ASC, id ASC LIMIT 1', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $id;
	}

	/**
	 * Returns the ordered stages for a pipeline.
	 *
	 * @since 1.0.0
	 *
	 * @param int $pipeline_id Pipeline ID.
	 * @return array[]
	 */
	public static function stages( $pipeline_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT * FROM %i WHERE pipeline_id = %d ORDER BY sort ASC, id ASC',
			Rayetun_CRM_DB::table( 'stages' ),
			(int) $pipeline_id
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::format_stage( $row );
		}

		return $out;
	}

	/**
	 * Whether a stage belongs to a pipeline.
	 *
	 * @since 1.0.0
	 *
	 * @param int $stage_id    Stage ID.
	 * @param int $pipeline_id Pipeline ID.
	 * @return bool
	 */
	public static function stage_in_pipeline( $stage_id, $pipeline_id ) {
		global $wpdb;

		return (bool) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT id FROM %i WHERE id = %d AND pipeline_id = %d',
			Rayetun_CRM_DB::table( 'stages' ),
			(int) $stage_id,
			(int) $pipeline_id
		) );
	}

	/**
	 * Creates a pipeline, with the default stages or a copy of another
	 * pipeline's stages.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Added `$args` with `copy_from`.
	 *
	 * @param string $name Pipeline name.
	 * @param array  $args {
	 *     Optional.
	 *
	 *     @type int $copy_from Copy the stages (names, colours, order, Won and
	 *                          Lost) of this pipeline. Default 0: the default stages.
	 * }
	 * @return int|WP_Error New pipeline ID, or WP_Error (e.g. no name).
	 */
	public static function create( $name, array $args = array() ) {
		global $wpdb;

		$name  = sanitize_text_field( wp_unslash( $name ) );
		$table = Rayetun_CRM_DB::table( 'pipelines' );

		if ( '' === $name ) {
			return new WP_Error( 'rayetun_crm_pipeline_name_required', __( 'A pipeline name is required.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$copy_from = isset( $args['copy_from'] ) ? absint( $args['copy_from'] ) : 0;
		$source    = array();
		if ( $copy_from ) {
			if ( ! self::get( $copy_from ) ) {
				return new WP_Error( 'rayetun_crm_pipeline_not_found', __( 'The pipeline to copy stages from was not found.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$source = self::stages( $copy_from );
		}

		$next_sort = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COALESCE(MAX(sort),0)+1 FROM %i', $table ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$wpdb->insert( $table, array( 'name' => $name, 'is_default' => 0, 'sort' => $next_sort, 'created' => current_time( 'mysql' ) ), array( '%s', '%d', '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$pipeline_id = (int) $wpdb->insert_id;
		if ( ! $pipeline_id ) {
			return new WP_Error( 'rayetun_crm_pipeline_not_saved', __( 'Could not save the pipeline.', 'rayetun-crm' ), array( 'status' => 500 ) );
		}

		if ( $source ) {
			self::copy_stages( $pipeline_id, $source );
		} else {
			self::seed_stages( $pipeline_id );
		}

		return $pipeline_id;
	}

	/**
	 * Counts the open deals (not in a Won or Lost stage) in each pipeline.
	 *
	 * @since 1.2.0
	 *
	 * @return array<int,int> Map of pipeline ID => open deal count.
	 */
	public static function open_counts() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT d.pipeline_id, COUNT(*) AS c FROM %i d INNER JOIN %i s ON s.id = d.stage_id WHERE s.is_won = 0 AND s.is_lost = 0 GROUP BY d.pipeline_id',
			Rayetun_CRM_DB::table( 'deals' ),
			Rayetun_CRM_DB::table( 'stages' )
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[ (int) $row->pipeline_id ] = (int) $row->c;
		}

		return $out;
	}

	/**
	 * Copies a list of stages into a pipeline.
	 *
	 * @since 1.2.0
	 *
	 * @param int     $pipeline_id Target pipeline ID.
	 * @param array[] $stages      Stages as `stages()` returns them.
	 * @return void
	 */
	private static function copy_stages( $pipeline_id, array $stages ) {
		global $wpdb;

		$table = Rayetun_CRM_DB::table( 'stages' );
		foreach ( array_values( $stages ) as $i => $stage ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$table,
				array(
					'pipeline_id' => (int) $pipeline_id,
					'name'        => $stage['name'],
					'color'       => $stage['color'],
					'sort'        => $i,
					'is_won'      => $stage['is_won'] ? 1 : 0,
					'is_lost'     => $stage['is_lost'] ? 1 : 0,
				),
				array( '%d', '%s', '%s', '%d', '%d', '%d' )
			);
		}
	}

	/**
	 * Seeds a new pipeline with the default stage set.
	 *
	 * @since 1.0.0
	 *
	 * @param int $pipeline_id Pipeline ID.
	 * @return void
	 */
	private static function seed_stages( $pipeline_id ) {
		global $wpdb;

		$stages = array(
			array( __( 'New Lead', 'rayetun-crm' ), '#6b7280', 0, 0, 0 ),
			array( __( 'Qualified', 'rayetun-crm' ), '#3b82f6', 1, 0, 0 ),
			array( __( 'Proposal Sent', 'rayetun-crm' ), '#8b5cf6', 2, 0, 0 ),
			array( __( 'Negotiation', 'rayetun-crm' ), '#f59e0b', 3, 0, 0 ),
			array( __( 'Won', 'rayetun-crm' ), '#22c55e', 4, 1, 0 ),
			array( __( 'Lost', 'rayetun-crm' ), '#ef4444', 5, 0, 1 ),
		);

		$table = Rayetun_CRM_DB::table( 'stages' );

		foreach ( $stages as $stage ) {
			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$table,
				array(
					'pipeline_id' => $pipeline_id,
					'name'        => $stage[0],
					'color'       => $stage[1],
					'sort'        => $stage[2],
					'is_won'      => $stage[3],
					'is_lost'     => $stage[4],
				),
				array( '%d', '%s', '%s', '%d', '%d', '%d' )
			);
		}
	}

	/**
	 * Shapes a raw pipeline row (with stages).
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Raw row.
	 * @return array
	 */
	private static function format_pipeline( $row ) {
		return array(
			'id'         => (int) $row->id,
			'name'       => $row->name,
			'is_default' => (bool) $row->is_default,
			'stages'     => self::stages( (int) $row->id ),
		);
	}

	/**
	 * Shapes a raw stage row.
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Raw row.
	 * @return array
	 */
	private static function format_stage( $row ) {
		return array(
			'id'          => (int) $row->id,
			'pipeline_id' => (int) $row->pipeline_id,
			'name'        => $row->name,
			'color'       => $row->color,
			'sort'        => (int) $row->sort,
			'is_won'      => (bool) $row->is_won,
			'is_lost'     => (bool) $row->is_lost,
		);
	}
}
