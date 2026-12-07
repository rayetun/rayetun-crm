<?php
/**
 * Dashboard and report aggregation.
 *
 * Read-only rollups over contacts, deals, tasks and activities for the
 * Dashboard widgets and the Reports charts, including the stage-history
 * funnel.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Aggregate queries for dashboards and reports.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Reports {

	/**
	 * Builds the dashboard payload.
	 *
	 * "Open pipeline" and "Revenue this month" add up every pipeline. The
	 * "Pipeline value by stage" card shows one pipeline.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Totals across all pipelines; `$pipeline_id` for the stage card.
	 *
	 * @param int $pipeline_id Optional. Pipeline for the stage card. Default
	 *                         (or when it doesn't exist) the default pipeline.
	 * @return array
	 */
	public static function dashboard( $pipeline_id = 0 ) {
		$pipeline_id = self::pipeline_or_default( $pipeline_id );
		$analytics   = Rayetun_CRM_Deals::totals();

		$now       = current_time( 'mysql' );
		$week_ago  = gmdate( 'Y-m-d H:i:s', strtotime( $now ) - ( 7 * DAY_IN_SECONDS ) );
		$two_weeks = gmdate( 'Y-m-d H:i:s', strtotime( $now ) - ( 14 * DAY_IN_SECONDS ) );

		$hot = array();
		foreach ( Rayetun_CRM_Contacts::query( array( 'orderby' => 'lead_score', 'order' => 'DESC', 'per_page' => 5 ) )['items'] as $c ) {
			$hot[] = array(
				'id'         => $c['id'],
				'full_name'  => $c['full_name'],
				'email'      => $c['email'],
				'lead_score' => $c['lead_score'],
				'heat'       => $c['heat'],
			);
		}

		return array(
			'currency'           => $analytics['currency'],
			'leads_this_week'    => self::contacts_created_between( $week_ago, $now ),
			'leads_last_week'    => self::contacts_created_between( $two_weeks, $week_ago ),
			'open_pipeline'      => $analytics['open_value'],
			'open_deals'         => $analytics['open_count'],
			'revenue_this_month' => $analytics['won_this_month_value'],
			'won_this_month'     => $analytics['won_this_month_count'],
			'pipeline_count'     => $analytics['pipeline_count'],
			'tasks'              => Rayetun_CRM_Tasks::counts(),
			'hot_leads'          => $hot,
			'pipeline_id'        => $pipeline_id,
			'pipeline_stages'    => self::pipeline_stage_values( $pipeline_id ),
			'recent_activity'    => Rayetun_CRM_Activities::recent( 8 ),
		);
	}

	/**
	 * Returns the pipeline ID if that pipeline exists, else the default's.
	 *
	 * @since 1.2.0
	 *
	 * @param int $pipeline_id Pipeline ID, or 0.
	 * @return int
	 */
	private static function pipeline_or_default( $pipeline_id ) {
		$pipeline_id = absint( $pipeline_id );
		if ( $pipeline_id && Rayetun_CRM_Pipelines::get( $pipeline_id ) ) {
			return $pipeline_id;
		}

		return Rayetun_CRM_Pipelines::default_pipeline_id();
	}

	/**
	 * Counts contacts created within a datetime range.
	 *
	 * @since 1.0.0
	 *
	 * @param string $from Inclusive lower bound (mysql datetime).
	 * @param string $to   Exclusive upper bound (mysql datetime).
	 * @return int
	 */
	private static function contacts_created_between( $from, $to ) {
		global $wpdb;

		return (int) $wpdb->get_var( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT COUNT(*) FROM %i WHERE created >= %s AND created < %s',
			Rayetun_CRM_DB::table( 'contacts' ),
			$from,
			$to
		) );
	}

	/**
	 * Returns per-stage deal value/count for a pipeline.
	 *
	 * @since 1.0.0
	 *
	 * @param int $pipeline_id Pipeline ID.
	 * @return array[]
	 */
	private static function pipeline_stage_values( $pipeline_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT stage_id, COUNT(*) AS c, COALESCE(SUM(value),0) AS v FROM %i WHERE pipeline_id = %d GROUP BY stage_id',
			Rayetun_CRM_DB::table( 'deals' ),
			(int) $pipeline_id
		) );

		$totals = array();
		foreach ( (array) $rows as $row ) {
			$totals[ (int) $row->stage_id ] = array( 'count' => (int) $row->c, 'value' => (float) $row->v );
		}

		$stages = array();
		foreach ( Rayetun_CRM_Pipelines::stages( $pipeline_id ) as $stage ) {
			$stages[] = array(
				'name'   => $stage['name'],
				'color'  => $stage['color'],
				'count'  => isset( $totals[ $stage['id'] ] ) ? $totals[ $stage['id'] ]['count'] : 0,
				'value'  => isset( $totals[ $stage['id'] ] ) ? $totals[ $stage['id'] ]['value'] : 0,
				'is_won' => $stage['is_won'],
				'is_lost'=> $stage['is_lost'],
			);
		}

		return $stages;
	}

	/**
	 * Contacts created per period over the recent past.
	 *
	 * @since 1.0.0
	 *
	 * @param string $period 'week' or 'month'.
	 * @return array[] List of { label, count }.
	 */
	public static function contacts_over_time( $period = 'week' ) {
		global $wpdb;

		$table  = Rayetun_CRM_DB::table( 'contacts' );
		$series = array();

		if ( 'month' === $period ) {
			$buckets = 6;
			for ( $i = $buckets - 1; $i >= 0; $i-- ) {
				$start = gmdate( 'Y-m-01 00:00:00', strtotime( "-$i months", strtotime( current_time( 'Y-m-01' ) . ' 00:00:00' ) ) );
				$end   = gmdate( 'Y-m-01 00:00:00', strtotime( '+1 month', strtotime( $start ) ) );
				$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created >= %s AND created < %s', $table, $start, $end ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$series[] = array( 'label' => gmdate( 'M Y', strtotime( $start ) ), 'count' => $count );
			}
		} else {
			$buckets = 8;
			$now_ts  = strtotime( current_time( 'mysql' ) );
			for ( $i = $buckets - 1; $i >= 0; $i-- ) {
				$start = gmdate( 'Y-m-d 00:00:00', $now_ts - ( ( $i + 1 ) * 7 - 1 ) * DAY_IN_SECONDS );
				$end   = gmdate( 'Y-m-d 00:00:00', $now_ts - ( $i * 7 - 1 ) * DAY_IN_SECONDS );
				$count = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE created >= %s AND created < %s', $table, $start, $end ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$series[] = array( 'label' => gmdate( 'M j', strtotime( $start ) ), 'count' => $count );
			}
		}

		return $series;
	}

	/**
	 * Lead-source breakdown by contact count.
	 *
	 * @since 1.0.0
	 *
	 * @return array[] List of { label, value }.
	 */
	public static function source_breakdown() {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT CASE WHEN source = '' THEN %s ELSE source END AS label, COUNT(*) AS value FROM %i GROUP BY label ORDER BY value DESC LIMIT 8",
			__( 'Unknown', 'rayetun-crm' ),
			Rayetun_CRM_DB::table( 'contacts' )
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array( 'label' => $row->label, 'value' => (int) $row->value );
		}

		return $out;
	}

	/**
	 * Deals per stage now, and win/loss, for one pipeline.
	 *
	 * @since 1.0.0
	 * @since 1.2.0 Added `$pipeline_id`.
	 *
	 * @param int $pipeline_id Optional. Pipeline ID. Default (or when it
	 *                         doesn't exist) the default pipeline.
	 * @return array
	 */
	public static function pipeline_report( $pipeline_id = 0 ) {
		$pipeline_id = self::pipeline_or_default( $pipeline_id );
		$stages      = self::pipeline_stage_values( $pipeline_id );
		$analytics   = Rayetun_CRM_Deals::analytics( $pipeline_id );

		return array(
			'pipeline_id' => $pipeline_id,
			'stages'      => $stages,
			'won'         => $analytics['won_count'],
			'lost'        => $analytics['lost_count'],
			'win_rate'    => $analytics['win_rate'],
		);
	}

	/**
	 * Funnel report: how many deals reached each open stage of a pipeline.
	 *
	 * "Reached" means the highest open stage in the deal's stage history (by
	 * stage order), so a deal counts under that stage and every open stage
	 * before it. A deal that is or was Won counts under every open stage. A
	 * Lost stage adds nothing: a deal that went Replied, then Lost counts up to
	 * Replied only. Won and Lost are returned as separate totals.
	 *
	 * With a split, each deal is grouped by its first linked contact (lowest
	 * contact ID): by the contact's tags (a deal can be in several groups) or
	 * by a select-type contact field.
	 *
	 * @since 1.1.0
	 *
	 * @param array $args {
	 *     Optional. Report arguments.
	 *
	 *     @type int    $pipeline Pipeline ID. Default the default pipeline.
	 *     @type string $split    '' (none), 'tag' or 'field:{field_key}'.
	 *     @type string $from     Deals created on or after this date, 'Y-m-d'.
	 *     @type string $to       Deals created on or before this date, 'Y-m-d'.
	 * }
	 * @return array|WP_Error
	 */
	public static function funnel( array $args = array() ) {
		global $wpdb;

		$pipeline_id = isset( $args['pipeline'] ) ? absint( $args['pipeline'] ) : 0;
		if ( ! $pipeline_id ) {
			$pipeline_id = Rayetun_CRM_Pipelines::default_pipeline_id();
		}
		$pipeline = Rayetun_CRM_Pipelines::get( $pipeline_id );
		if ( ! $pipeline ) {
			return new WP_Error( 'rayetun_crm_pipeline_not_found', __( 'Pipeline not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$from = isset( $args['from'] ) ? trim( (string) $args['from'] ) : '';
		$to   = isset( $args['to'] ) ? trim( (string) $args['to'] ) : '';
		foreach ( array( $from, $to ) as $date ) {
			if ( '' !== $date && ! self::is_date( $date ) ) {
				return new WP_Error( 'rayetun_crm_bad_date', __( 'Dates must be in the format YYYY-MM-DD.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
		}
		if ( '' !== $from && '' !== $to && $from > $to ) {
			return new WP_Error( 'rayetun_crm_bad_range', __( 'The start date is after the end date.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		// Split: none, tag, or a select-type contact field.
		$split = isset( $args['split'] ) ? trim( (string) $args['split'] ) : '';
		$field = null;
		if ( 'none' === $split ) {
			$split = '';
		}
		if ( '' !== $split && 'tag' !== $split ) {
			$key = 0 === strpos( $split, 'field:' ) ? sanitize_key( substr( $split, 6 ) ) : '';
			foreach ( Rayetun_CRM_Custom_Fields::definitions( 'contact' ) as $def ) {
				if ( '' !== $key && $def['field_key'] === $key && 'select' === $def['type'] ) {
					$field = $def;
					break;
				}
			}
			if ( ! $field ) {
				return new WP_Error( 'rayetun_crm_bad_split', __( 'Split by a tag or by a contact field of the "select" type.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$split = 'field:' . $field['field_key'];
		}

		// Stages: open ones in board order, plus the Won and Lost sets.
		$open = array();
		$rank = array();
		$won  = array();
		$lost = array();
		foreach ( $pipeline['stages'] as $stage ) {
			if ( $stage['is_won'] ) {
				$won[ (int) $stage['id'] ] = true;
			} elseif ( $stage['is_lost'] ) {
				$lost[ (int) $stage['id'] ] = true;
			} else {
				$rank[ (int) $stage['id'] ] = count( $open );
				$open[]                     = $stage;
			}
		}
		$top = count( $open ) - 1;

		$lower = '' !== $from ? $from . ' 00:00:00' : '1000-01-01 00:00:00';
		$upper = '' !== $to ? $to . ' 23:59:59' : '9999-12-31 23:59:59';

		$deals = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT id, stage_id, created FROM %i WHERE pipeline_id = %d AND created >= %s AND created <= %s',
			Rayetun_CRM_DB::table( 'deals' ),
			$pipeline_id,
			$lower,
			$upper
		) );

		// Every stage each deal has been in: its history plus its current stage.
		$visited = array();
		foreach ( (array) $deals as $deal ) {
			$visited[ (int) $deal->id ] = array( (int) $deal->stage_id );
		}

		$history = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT a.deal_id, a.data FROM %i a INNER JOIN %i d ON d.id = a.deal_id
			WHERE a.type = 'deal_stage' AND d.pipeline_id = %d AND d.created >= %s AND d.created <= %s",
			Rayetun_CRM_DB::table( 'activities' ),
			Rayetun_CRM_DB::table( 'deals' ),
			$pipeline_id,
			$lower,
			$upper
		) );
		foreach ( (array) $history as $row ) {
			$data = json_decode( (string) $row->data, true );
			if ( isset( $visited[ (int) $row->deal_id ], $data['to_stage'] ) ) {
				$visited[ (int) $row->deal_id ][] = (int) $data['to_stage'];
			}
		}

		// Per deal: highest open stage reached (-1 for none) and outcome.
		$since       = get_option( 'rayetun_crm_stage_history_since', '' );
		$approximate = 0;
		$results     = array();
		foreach ( (array) $deals as $deal ) {
			$reached = -1;
			foreach ( $visited[ (int) $deal->id ] as $stage_id ) {
				if ( isset( $won[ $stage_id ] ) ) {
					$reached = $top;
				} elseif ( isset( $rank[ $stage_id ] ) ) {
					$reached = max( $reached, $rank[ $stage_id ] );
				}
			}

			$results[ (int) $deal->id ] = array(
				'reached' => $reached,
				'won'     => isset( $won[ (int) $deal->stage_id ] ),
				'lost'    => isset( $lost[ (int) $deal->stage_id ] ),
			);

			if ( $since && $deal->created < $since ) {
				$approximate++;
			}
		}

		// Groups.
		$groups = array();
		if ( '' !== $split ) {
			$keys   = self::funnel_group_keys( array_keys( $results ), $field );
			$order  = array();
			$labels = array();

			if ( $field ) {
				foreach ( $field['options'] as $option ) {
					$order[ 'v:' . $option ]  = count( $order );
					$labels[ 'v:' . $option ] = $option;
				}
			}

			$members = array();
			foreach ( $results as $deal_id => $result ) {
				foreach ( $keys[ $deal_id ] as $key => $label ) {
					$members[ $key ][] = $result;
					$labels[ $key ]    = $label;
				}
			}

			uksort(
				$members,
				static function ( $a, $b ) use ( $order, $labels ) {
					// Field options first, in their own order; then other values
					// and tags by name; "No value" / "No tag", then "No contact".
					$weight = static function ( $k ) use ( $order ) {
						if ( isset( $order[ $k ] ) ) {
							return array( 0, $order[ $k ] );
						}
						if ( 'none' === $k ) {
							return array( 2, 0 );
						}
						if ( 'no_contact' === $k ) {
							return array( 3, 0 );
						}
						return array( 1, 0 );
					};
					$wa = $weight( $a );
					$wb = $weight( $b );
					if ( $wa !== $wb ) {
						return $wa < $wb ? -1 : 1;
					}
					return strnatcasecmp( $labels[ $a ], $labels[ $b ] );
				}
			);

			foreach ( $members as $key => $list ) {
				$groups[] = self::funnel_group( $key, $labels[ $key ], $list, $open );
			}
		}

		return array(
			'pipeline'    => array(
				'id'   => (int) $pipeline['id'],
				'name' => $pipeline['name'],
			),
			'split'       => '' !== $split ? $split : 'none',
			'split_label' => 'tag' === $split ? __( 'Tag', 'rayetun-crm' ) : ( $field ? $field['label'] : '' ),
			'from'        => $from,
			'to'          => $to,
			'since'       => $since ? $since : null,
			'approximate' => $approximate,
			'overlap'     => 'tag' === $split,
			'total'       => self::funnel_group( 'all', __( 'All deals', 'rayetun-crm' ), array_values( $results ), $open ),
			'groups'      => $groups,
		);
	}

	/**
	 * Works out the split group(s) of each deal from its first linked contact.
	 *
	 * @since 1.1.0
	 *
	 * @param int[]      $deal_ids Deal IDs.
	 * @param array|null $field    Select field definition, or null to split by tag.
	 * @return array<int,array<string,string>> Map of deal ID => [ group key => label ].
	 */
	private static function funnel_group_keys( array $deal_ids, $field ) {
		global $wpdb;

		$keys  = array();
		$first = array();
		foreach ( $deal_ids as $deal_id ) {
			$keys[ $deal_id ] = array( 'no_contact' => __( 'No contact', 'rayetun-crm' ) );
		}

		foreach ( array_chunk( $deal_ids, 500 ) as $chunk ) {
			$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
				'SELECT deal_id, MIN(contact_id) AS contact_id FROM %i WHERE deal_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ') GROUP BY deal_id', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
				array_merge( array( Rayetun_CRM_DB::table( 'deal_contacts' ) ), $chunk )
			) );
			foreach ( (array) $rows as $row ) {
				$first[ (int) $row->deal_id ] = (int) $row->contact_id;
			}
		}

		// What each first contact is grouped under.
		$by_contact  = array();
		$contact_ids = array_values( array_unique( $first ) );
		foreach ( array_chunk( $contact_ids, 500 ) as $chunk ) {
			if ( $field ) {
				$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					'SELECT entity_id AS contact_id, value AS label FROM %i WHERE field_id = %d AND entity_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( Rayetun_CRM_DB::table( 'custom_field_values' ), (int) $field['id'] ), $chunk )
				) );
			} else {
				$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.PreparedSQLPlaceholders.UnfinishedPrepare
					'SELECT ct.contact_id, t.name AS label, t.slug FROM %i ct INNER JOIN %i t ON t.id = ct.tag_id WHERE ct.contact_id IN (' . implode( ',', array_fill( 0, count( $chunk ), '%d' ) ) . ')', // phpcs:ignore WordPress.DB.PreparedSQL.InterpolatedNotPrepared
					...array_merge( array( Rayetun_CRM_DB::table( 'contact_tags' ), Rayetun_CRM_DB::table( 'tags' ) ), $chunk )
				) );
			}
			foreach ( (array) $rows as $row ) {
				$label = trim( (string) $row->label );
				if ( '' === $label ) {
					continue;
				}
				$key                                         = $field ? 'v:' . $label : 't:' . $row->slug;
				$by_contact[ (int) $row->contact_id ][ $key ] = $label;
			}
		}

		$none = $field ? __( 'No value', 'rayetun-crm' ) : __( 'No tag', 'rayetun-crm' );
		foreach ( $first as $deal_id => $contact_id ) {
			$keys[ $deal_id ] = ! empty( $by_contact[ $contact_id ] ) ? $by_contact[ $contact_id ] : array( 'none' => $none );
		}

		return $keys;
	}

	/**
	 * Builds one funnel row set from per-deal results.
	 *
	 * @since 1.1.0
	 *
	 * @param string  $key     Group key.
	 * @param string  $label   Group label.
	 * @param array[] $results Per-deal { reached, won, lost }.
	 * @param array[] $open    Open stages in order.
	 * @return array { key, label, deals, steps: [ { stage_id, name, color, count, rate } ], won, lost }
	 */
	private static function funnel_group( $key, $label, array $results, array $open ) {
		$steps    = array();
		$previous = null;
		foreach ( $open as $i => $stage ) {
			$count = 0;
			foreach ( $results as $result ) {
				if ( $result['reached'] >= $i ) {
					$count++;
				}
			}
			$steps[]  = array(
				'stage_id' => (int) $stage['id'],
				'name'     => $stage['name'],
				'color'    => $stage['color'],
				'count'    => $count,
				// Conversion from the previous stage, in percent; null for the first stage.
				'rate'     => null === $previous ? null : ( $previous > 0 ? (int) round( $count / $previous * 100 ) : 0 ),
			);
			$previous = $count;
		}

		return array(
			'key'   => $key,
			'label' => $label,
			'deals' => count( $results ),
			'steps' => $steps,
			'won'   => count( array_filter( wp_list_pluck( $results, 'won' ) ) ),
			'lost'  => count( array_filter( wp_list_pluck( $results, 'lost' ) ) ),
		);
	}

	/**
	 * Whether a string is a real 'Y-m-d' date.
	 *
	 * @since 1.1.0
	 *
	 * @param string $date Date string.
	 * @return bool
	 */
	private static function is_date( $date ) {
		return (bool) preg_match( '/^(\d{4})-(\d{2})-(\d{2})$/', $date, $m ) && checkdate( (int) $m[2], (int) $m[3], (int) $m[1] );
	}
}
