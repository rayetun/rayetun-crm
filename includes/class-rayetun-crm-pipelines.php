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
	 * Renames a pipeline or makes it the default.
	 *
	 * @since 1.2.0
	 *
	 * @param int   $id   Pipeline ID.
	 * @param array $data {
	 *     Optional.
	 *
	 *     @type string $name       New name.
	 *     @type bool   $is_default True makes this the default pipeline (and
	 *                              no other). False is ignored: choose another
	 *                              default instead.
	 * }
	 * @return true|WP_Error
	 */
	public static function update( $id, array $data ) {
		global $wpdb;

		$id = (int) $id;
		if ( ! self::get( $id ) ) {
			return new WP_Error( 'rayetun_crm_pipeline_not_found', __( 'Pipeline not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$table = Rayetun_CRM_DB::table( 'pipelines' );

		if ( array_key_exists( 'name', $data ) ) {
			$name = sanitize_text_field( wp_unslash( (string) $data['name'] ) );
			if ( '' === $name ) {
				return new WP_Error( 'rayetun_crm_pipeline_name_required', __( 'A pipeline name is required.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$wpdb->update( $table, array( 'name' => $name ), array( 'id' => $id ), array( '%s' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		if ( ! empty( $data['is_default'] ) && true === rest_sanitize_boolean( $data['is_default'] ) ) {
			$wpdb->query( $wpdb->prepare( 'UPDATE %i SET is_default = IF( id = %d, 1, 0 )', $table, $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return true;
	}

	/**
	 * Deletes a pipeline and its stages.
	 *
	 * The default pipeline and the last remaining pipeline can't be deleted.
	 * A pipeline with deals needs a choice: move them to another pipeline
	 * (stage by stage, through `Rayetun_CRM_Deals::move_to_pipeline()`, so
	 * each move is logged and fires the stage hooks), or delete them with
	 * `Rayetun_CRM_Deals::delete()`.
	 *
	 * @since 1.2.0
	 *
	 * @param int   $id   Pipeline ID.
	 * @param array $args {
	 *     Required when the pipeline has deals.
	 *
	 *     @type string $deals       'move' or 'delete'.
	 *     @type int    $pipeline_id For 'move': the pipeline the deals go to.
	 *     @type int[]  $stage_map   For 'move': old stage ID => stage ID in that
	 *                               pipeline. Stages left out go to the stage
	 *                               with the same name, else the first stage of
	 *                               the same kind (Won, Lost), else the first
	 *                               open stage.
	 * }
	 * @return array|WP_Error { moved_deals, deleted_deals } counts.
	 */
	public static function delete( $id, array $args = array() ) {
		global $wpdb;

		$id       = (int) $id;
		$pipeline = self::get( $id );
		if ( ! $pipeline ) {
			return new WP_Error( 'rayetun_crm_pipeline_not_found', __( 'Pipeline not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}
		if ( $id === self::default_pipeline_id() ) {
			return new WP_Error( 'rayetun_crm_pipeline_is_default', __( 'The default pipeline can’t be deleted. Make another pipeline the default first.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$pipes = Rayetun_CRM_DB::table( 'pipelines' );
		$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i', $pipes ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $count <= 1 ) {
			return new WP_Error( 'rayetun_crm_pipeline_is_last', __( 'The last pipeline can’t be deleted.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$deal_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE pipeline_id = %d ORDER BY id ASC', Rayetun_CRM_DB::table( 'deals' ), $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$mode     = isset( $args['deals'] ) ? sanitize_key( $args['deals'] ) : '';
		$moved    = 0;
		$deleted  = 0;

		if ( $deal_ids ) {
			if ( 'move' === $mode ) {
				$target_id = isset( $args['pipeline_id'] ) ? absint( $args['pipeline_id'] ) : 0;
				$target    = $target_id && $target_id !== $id ? self::get( $target_id ) : null;
				if ( ! $target ) {
					return new WP_Error( 'rayetun_crm_pipeline_move_target', __( 'Choose another pipeline for the deals.', 'rayetun-crm' ), array( 'status' => 400 ) );
				}

				$map = array();
				foreach ( (array) ( isset( $args['stage_map'] ) ? $args['stage_map'] : array() ) as $from => $to ) {
					$from = absint( $from );
					$to   = absint( $to );
					if ( ! self::stage_in_pipeline( $from, $id ) ) {
						continue;
					}
					if ( ! self::stage_in_pipeline( $to, $target_id ) ) {
						return new WP_Error( 'rayetun_crm_pipeline_move_stage', __( 'Each stage must map to a stage in the pipeline the deals go to.', 'rayetun-crm' ), array( 'status' => 400 ) );
					}
					$map[ $from ] = $to;
				}
				foreach ( $pipeline['stages'] as $stage ) {
					if ( ! isset( $map[ $stage['id'] ] ) ) {
						$map[ $stage['id'] ] = self::matching_stage( $stage, $target['stages'] );
					}
				}

				foreach ( $deal_ids as $deal_id ) {
					$deal   = Rayetun_CRM_Deals::get( $deal_id );
					$to     = $deal && isset( $map[ $deal['stage_id'] ] ) ? $map[ $deal['stage_id'] ] : self::matching_stage( array(), $target['stages'] );
					$result = Rayetun_CRM_Deals::move_to_pipeline( $deal_id, $target_id, $to );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					++$moved;
				}
			} elseif ( 'delete' === $mode ) {
				foreach ( $deal_ids as $deal_id ) {
					$result = Rayetun_CRM_Deals::delete( $deal_id );
					if ( is_wp_error( $result ) ) {
						return $result;
					}
					++$deleted;
				}
			} else {
				return new WP_Error(
					'rayetun_crm_pipeline_has_deals',
					sprintf(
						/* translators: %d: number of deals. */
						_n( 'This pipeline has %d deal. Move it to another pipeline or delete it first.', 'This pipeline has %d deals. Move them to another pipeline or delete them first.', count( $deal_ids ), 'rayetun-crm' ),
						count( $deal_ids )
					),
					array( 'status' => 400, 'deals' => count( $deal_ids ) )
				);
			}
		}

		$wpdb->delete( Rayetun_CRM_DB::table( 'stages' ), array( 'pipeline_id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$wpdb->delete( $pipes, array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'moved_deals'   => $moved,
			'deleted_deals' => $deleted,
		);
	}

	/**
	 * Saves a pipeline's whole stage list in one go: renames, colours, order,
	 * Open / Won / Lost, new stages and deleted stages.
	 *
	 * Rules: at least one Open, one Won and one Lost stage, and every stage
	 * needs a name. Stages left out of the list are deleted; one that still
	 * has deals needs a `$reassign` target (a stage of this pipeline that is
	 * kept), and its deals move there through `Rayetun_CRM_Deals::move()`,
	 * which logs the move and fires the stage hooks. Nothing is saved when a
	 * rule fails.
	 *
	 * @since 1.2.0
	 *
	 * @param int     $id       Pipeline ID.
	 * @param array[] $stages   Stages in order: { id (0 or absent for a new
	 *                          stage), name, color ('#rrggbb'), kind
	 *                          ('open', 'won' or 'lost') }.
	 * @param int[]   $reassign Deleted stage ID => stage ID its deals move to.
	 * @return array|WP_Error The pipeline with its saved stages.
	 */
	public static function save_stages( $id, array $stages, array $reassign = array() ) {
		global $wpdb;

		$id       = (int) $id;
		$pipeline = self::get( $id );
		if ( ! $pipeline ) {
			return new WP_Error( 'rayetun_crm_pipeline_not_found', __( 'Pipeline not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$current = array();
		foreach ( $pipeline['stages'] as $stage ) {
			$current[ $stage['id'] ] = $stage;
		}

		// Normalize and check the list.
		$clean = array();
		$seen  = array();
		$kinds = array( 'open' => 0, 'won' => 0, 'lost' => 0 );
		foreach ( array_values( $stages ) as $stage ) {
			$stage    = (array) $stage;
			$stage_id = isset( $stage['id'] ) ? absint( $stage['id'] ) : 0;
			if ( $stage_id && ! isset( $current[ $stage_id ] ) ) {
				return new WP_Error( 'rayetun_crm_bad_stage', __( 'A stage in the list is not in this pipeline.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			if ( $stage_id && isset( $seen[ $stage_id ] ) ) {
				return new WP_Error( 'rayetun_crm_bad_stage', __( 'A stage is in the list twice.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$name = isset( $stage['name'] ) ? sanitize_text_field( wp_unslash( (string) $stage['name'] ) ) : '';
			if ( '' === $name ) {
				return new WP_Error( 'rayetun_crm_stage_name_required', __( 'Every stage needs a name.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$kind = isset( $stage['kind'] ) ? sanitize_key( $stage['kind'] ) : 'open';
			if ( ! isset( $kinds[ $kind ] ) ) {
				$kind = 'open';
			}
			$color = isset( $stage['color'] ) ? sanitize_hex_color( (string) $stage['color'] ) : '';
			if ( ! $color ) {
				$color = $stage_id ? $current[ $stage_id ]['color'] : '#6b7280';
			}

			++$kinds[ $kind ];
			$seen[ $stage_id ] = true;
			$clean[]           = array(
				'id'    => $stage_id,
				'name'  => $name,
				'color' => $color,
				'kind'  => $kind,
			);
		}

		if ( ! $kinds['open'] || ! $kinds['won'] || ! $kinds['lost'] ) {
			return new WP_Error( 'rayetun_crm_stage_kinds', __( 'A pipeline needs at least one Open stage, one Won stage and one Lost stage.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		// Deleted stages: their deals need a kept stage to go to.
		$kept    = array_filter( wp_list_pluck( $clean, 'id' ) );
		$deals   = Rayetun_CRM_DB::table( 'deals' );
		$removed = array();
		foreach ( $current as $stage_id => $stage ) {
			if ( in_array( $stage_id, $kept, true ) ) {
				continue;
			}
			$deal_ids = array_map( 'intval', (array) $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE stage_id = %d AND pipeline_id = %d ORDER BY id ASC', $deals, $stage_id, $id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$to       = isset( $reassign[ $stage_id ] ) ? absint( $reassign[ $stage_id ] ) : 0;
			if ( $deal_ids && ! in_array( $to, $kept, true ) ) {
				return new WP_Error(
					'rayetun_crm_stage_has_deals',
					sprintf(
						/* translators: 1: stage name, 2: number of deals. */
						_n( 'The stage "%1$s" has %2$d deal. Choose a stage to move it to before deleting the stage.', 'The stage "%1$s" has %2$d deals. Choose a stage to move them to before deleting the stage.', count( $deal_ids ), 'rayetun-crm' ),
						$stage['name'],
						count( $deal_ids )
					),
					array( 'status' => 400, 'stage_id' => $stage_id, 'deals' => count( $deal_ids ) )
				);
			}
			$removed[ $stage_id ] = array( 'deals' => $deal_ids, 'to' => $to );
		}

		// Everything checks out: save.
		$table = Rayetun_CRM_DB::table( 'stages' );
		foreach ( $clean as $sort => $stage ) {
			$row = array(
				'name'    => $stage['name'],
				'color'   => $stage['color'],
				'sort'    => $sort,
				'is_won'  => 'won' === $stage['kind'] ? 1 : 0,
				'is_lost' => 'lost' === $stage['kind'] ? 1 : 0,
			);
			if ( $stage['id'] ) {
				$wpdb->update( $table, $row, array( 'id' => $stage['id'] ), array( '%s', '%s', '%d', '%d', '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			} else {
				$wpdb->insert( $table, array( 'pipeline_id' => $id ) + $row, array( '%d', '%s', '%s', '%d', '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			}
		}

		foreach ( $removed as $stage_id => $info ) {
			foreach ( $info['deals'] as $deal_id ) {
				$result = Rayetun_CRM_Deals::move( $deal_id, $info['to'] );
				if ( is_wp_error( $result ) ) {
					return $result;
				}
			}
			$wpdb->delete( $table, array( 'id' => $stage_id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return self::get( $id );
	}

	/**
	 * Picks the stage in `$targets` that best fits deals from `$stage`: the
	 * same name, else the first stage of the same kind (Won, Lost), else the
	 * first open stage.
	 *
	 * @since 1.2.0
	 *
	 * @param array   $stage   Stage as `stages()` returns it (may be empty).
	 * @param array[] $targets Stages of the other pipeline.
	 * @return int Stage ID, or 0 when `$targets` is empty.
	 */
	public static function matching_stage( array $stage, array $targets ) {
		$name = isset( $stage['name'] ) ? strtolower( trim( $stage['name'] ) ) : '';
		foreach ( $targets as $target ) {
			if ( '' !== $name && strtolower( trim( $target['name'] ) ) === $name ) {
				return (int) $target['id'];
			}
		}
		foreach ( array( 'is_won', 'is_lost' ) as $flag ) {
			if ( ! empty( $stage[ $flag ] ) ) {
				foreach ( $targets as $target ) {
					if ( $target[ $flag ] ) {
						return (int) $target['id'];
					}
				}
			}
		}
		foreach ( $targets as $target ) {
			if ( ! $target['is_won'] && ! $target['is_lost'] ) {
				return (int) $target['id'];
			}
		}

		return $targets ? (int) $targets[0]['id'] : 0;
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
