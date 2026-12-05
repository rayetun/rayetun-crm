<?php
/**
 * Activities & notes model and event logger.
 *
 * Stores a timeline entry per contact interaction: manual notes plus automatic
 * system events (contact created, status changed). Also subscribes to the
 * contact lifecycle actions so logging stays decoupled from the model.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repository and logger for the activities timeline.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Activities {

	/**
	 * Subscribes the logger to contact lifecycle actions.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function register() {
		add_action( 'rayetun_crm_contact_created', array( __CLASS__, 'on_contact_created' ), 10, 2 );
		add_action( 'rayetun_crm_contact_updated', array( __CLASS__, 'on_contact_updated' ), 10, 3 );
		add_action( 'rayetun_crm_contacts_merged', array( __CLASS__, 'on_contacts_merged' ), 10, 2 );
	}

	/**
	 * Channels an activity logged by hand can use.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public static function channels() {
		return array( 'email', 'linkedin', 'phone', 'video', 'upwork', 'other' );
	}

	/**
	 * Directions of a logged activity: sent by me, received from them, or a
	 * call or meeting that was held (a two-way conversation).
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public static function directions() {
		return array( 'sent', 'received', 'held' );
	}

	/**
	 * Entry types a user wrote by hand and may therefore delete. System events
	 * (created, status changes, emails, orders, merges) stay as an audit trail.
	 *
	 * @since 1.1.0
	 *
	 * @return string[]
	 */
	public static function deletable_types() {
		return array( 'note', 'logged_activity' );
	}

	/**
	 * Records a timeline entry.
	 *
	 * @since 1.0.0
	 *
	 * @since 1.1.0 Added the `$created` parameter.
	 *
	 * @param int    $contact_id Contact ID.
	 * @param string $type       Entry type: note|created|status_changed|logged_activity|...
	 * @param array  $data       Type-specific payload.
	 * @param int    $deal_id    Optional related deal ID.
	 * @param string $created    Optional local 'Y-m-d H:i:s' time the event happened. Default now.
	 * @return int Inserted activity ID (0 on failure).
	 */
	public static function log( $contact_id, $type, array $data = array(), $deal_id = 0, $created = '' ) {
		global $wpdb;

		$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			Rayetun_CRM_DB::table( 'activities' ),
			array(
				'contact_id' => (int) $contact_id,
				'deal_id'    => (int) $deal_id,
				'type'       => sanitize_key( $type ),
				'data'       => wp_json_encode( $data ),
				'user_id'    => get_current_user_id(),
				'created'    => '' !== $created ? $created : current_time( 'mysql' ),
			),
			array( '%d', '%d', '%s', '%s', '%d', '%s' )
		);

		return (int) $wpdb->insert_id;
	}

	/**
	 * Logs an activity that happened outside WordPress (an email from Gmail, a
	 * LinkedIn message, a call), optionally with a follow-up task.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $contact_id Contact ID, or 0 for a deal-only entry.
	 * @param int   $deal_id    Related deal ID, or 0.
	 * @param array $input {
	 *     Raw input.
	 *
	 *     @type string $channel        One of channels().
	 *     @type string $direction      One of directions().
	 *     @type string $summary        One-line summary.
	 *     @type string $occurred_at    Local 'Y-m-d H:i[:s]' (or with a T). Default now.
	 *     @type int    $follow_up_days Create a follow-up task this many days after the activity.
	 *     @type string $follow_up_date Or a follow-up date, 'Y-m-d'. Takes precedence over days.
	 * }
	 * @return array{activity_id:int,task_id:int}|WP_Error
	 */
	public static function log_external( $contact_id, $deal_id, array $input ) {
		$contact_id = (int) $contact_id;
		$deal_id    = (int) $deal_id;
		$contact    = $contact_id ? Rayetun_CRM_Contacts::get( $contact_id ) : null;
		$deal       = $deal_id ? Rayetun_CRM_Deals::get( $deal_id ) : null;

		if ( $contact_id && ! $contact ) {
			return new WP_Error( 'rayetun_crm_not_found', __( 'Contact not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}
		if ( $deal_id && ! $deal ) {
			return new WP_Error( 'rayetun_crm_deal_not_found', __( 'Deal not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}
		if ( ! $contact && ! $deal ) {
			return new WP_Error( 'rayetun_crm_activity_target', __( 'Choose a contact or a deal for this activity.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$channel = isset( $input['channel'] ) ? sanitize_key( $input['channel'] ) : '';
		if ( ! in_array( $channel, self::channels(), true ) ) {
			return new WP_Error( 'rayetun_crm_activity_channel', __( 'Choose a channel.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$direction = isset( $input['direction'] ) ? sanitize_key( $input['direction'] ) : '';
		if ( ! in_array( $direction, self::directions(), true ) ) {
			return new WP_Error( 'rayetun_crm_activity_direction', __( 'Choose whether you sent it, received it, or held a call.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$summary = isset( $input['summary'] ) ? sanitize_text_field( wp_unslash( $input['summary'] ) ) : '';
		$summary = function_exists( 'mb_substr' ) ? mb_substr( $summary, 0, 255 ) : substr( $summary, 0, 255 );

		$now      = current_time( 'mysql' );
		$occurred = $now;
		if ( isset( $input['occurred_at'] ) && '' !== trim( (string) $input['occurred_at'] ) ) {
			$occurred = self::parse_datetime( $input['occurred_at'] );
			if ( '' === $occurred ) {
				return new WP_Error( 'rayetun_crm_activity_date', __( 'Enter a valid date and time.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			// A minute of grace for clock drift between the browser and the server.
			if ( strtotime( $occurred ) > strtotime( $now ) + MINUTE_IN_SECONDS ) {
				return new WP_Error( 'rayetun_crm_activity_future', __( 'The date can’t be in the future. Use “Follow up in” to plan the next step.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
		}

		$due = '';
		if ( ! empty( $input['follow_up_date'] ) ) {
			$date = sanitize_text_field( wp_unslash( $input['follow_up_date'] ) );
			if ( ! preg_match( '/^\d{4}-\d{2}-\d{2}$/', $date ) || ! checkdate( (int) substr( $date, 5, 2 ), (int) substr( $date, 8, 2 ), (int) substr( $date, 0, 4 ) ) ) {
				return new WP_Error( 'rayetun_crm_activity_follow_up', __( 'Enter a valid follow-up date.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			$due = $date;
		} elseif ( ! empty( $input['follow_up_days'] ) ) {
			$days = absint( $input['follow_up_days'] );
			if ( $days < 1 || $days > 365 ) {
				return new WP_Error( 'rayetun_crm_activity_follow_up', __( 'Follow up in 1 to 365 days.', 'rayetun-crm' ), array( 'status' => 400 ) );
			}
			// Counted from the day the activity happened: "day 4 after sending".
			$due = gmdate( 'Y-m-d', strtotime( substr( $occurred, 0, 10 ) . ' 12:00:00 +' . $days . ' days' ) );
		}

		$data = array(
			'channel'     => $channel,
			'direction'   => $direction,
			'summary'     => $summary,
			'occurred_at' => $occurred,
		);

		$task_id = 0;
		if ( '' !== $due ) {
			$task_id = Rayetun_CRM_Tasks::create(
				array(
					'contact_id' => $contact_id,
					'deal_id'    => $deal_id,
					'type'       => 'follow_up',
					/* translators: %s: contact or deal name. */
					'title'      => sprintf( __( 'Follow up: %s', 'rayetun-crm' ), $contact ? $contact['full_name'] : $deal['title'] ),
					'notes'      => $summary,
					// 9am rather than midnight, so it is "due today" that morning, not overdue.
					'due'        => $due . ' 09:00:00',
				)
			);
			$task_id = is_wp_error( $task_id ) ? 0 : (int) $task_id;
			if ( $task_id ) {
				$data['task_id'] = $task_id;
			}
		}

		$activity_id = self::log( $contact_id, 'logged_activity', $data, $deal_id, $occurred );
		if ( ! $activity_id ) {
			return new WP_Error( 'rayetun_crm_activity_failed', __( 'Could not log the activity.', 'rayetun-crm' ), array( 'status' => 500 ) );
		}

		if ( $contact_id ) {
			self::refresh_contact_dates( $contact_id );
		}

		/**
		 * Fires after an activity done outside WordPress is logged by hand.
		 *
		 * @since 1.1.0
		 *
		 * @param int   $activity_id Activity ID.
		 * @param int   $contact_id  Contact ID (0 for a deal-only entry).
		 * @param array $data        channel, direction, summary, occurred_at, and task_id when a follow-up was created.
		 * @param int   $deal_id     Related deal ID, or 0.
		 */
		do_action( 'rayetun_crm_activity_logged', $activity_id, $contact_id, $data, $deal_id );

		return array(
			'activity_id' => $activity_id,
			'task_id'     => $task_id,
		);
	}

	/**
	 * Fetches one raw activity row.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Activity ID.
	 * @return object|null
	 */
	public static function get_row( $id ) {
		global $wpdb;

		return $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Rayetun_CRM_DB::table( 'activities' ), (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Deletes a note or a logged activity. System events cannot be deleted.
	 *
	 * Anyone who can edit may delete their own entries; deleting someone
	 * else's needs the manage capability. A follow-up task created with the
	 * entry is kept: it may already have been edited or done.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Activity ID.
	 * @return true|WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;

		$row = self::get_row( $id );
		if ( ! $row ) {
			return new WP_Error( 'rayetun_crm_activity_not_found', __( 'Activity not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		if ( ! in_array( $row->type, self::deletable_types(), true ) ) {
			return new WP_Error( 'rayetun_crm_activity_locked', __( 'Automatic timeline entries can’t be deleted.', 'rayetun-crm' ), array( 'status' => 403 ) );
		}

		if ( (int) $row->user_id !== get_current_user_id() && ! current_user_can( Rayetun_CRM_Capabilities::MANAGE ) ) {
			return new WP_Error( 'rayetun_crm_activity_forbidden', __( 'Only an administrator can delete someone else’s entry.', 'rayetun-crm' ), array( 'status' => 403 ) );
		}

		$wpdb->delete( Rayetun_CRM_DB::table( 'activities' ), array( 'id' => (int) $row->id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( (int) $row->contact_id ) {
			self::refresh_contact_dates( (int) $row->contact_id );
		}

		/**
		 * Fires after a note or logged activity is deleted.
		 *
		 * @since 1.1.0
		 *
		 * @param int    $id  Activity ID.
		 * @param object $row The deleted row.
		 */
		do_action( 'rayetun_crm_activity_deleted', (int) $row->id, $row );

		return true;
	}

	/**
	 * Recomputes a contact's last_contacted and last_reply from its logged
	 * activities. "Sent" counts as contacted, "received" as a reply, and a
	 * held call or meeting as both.
	 *
	 * Emails sent through WordPress are not counted: they include every
	 * wp_mail() to the contact (order receipts, password resets), not just
	 * outreach.
	 *
	 * @since 1.1.0
	 *
	 * @param int $contact_id Contact ID.
	 * @return void
	 */
	public static function refresh_contact_dates( $contact_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT created, data FROM %i WHERE contact_id = %d AND type = %s',
			Rayetun_CRM_DB::table( 'activities' ),
			(int) $contact_id,
			'logged_activity'
		) );

		$contacted = '';
		$reply     = '';
		foreach ( (array) $rows as $row ) {
			$data      = json_decode( (string) $row->data, true );
			$direction = is_array( $data ) && isset( $data['direction'] ) ? $data['direction'] : '';
			if ( in_array( $direction, array( 'sent', 'held' ), true ) && $row->created > $contacted ) {
				$contacted = $row->created;
			}
			if ( in_array( $direction, array( 'received', 'held' ), true ) && $row->created > $reply ) {
				$reply = $row->created;
			}
		}

		$latest = max( $contacted, $reply );

		// NULL can't be passed through wpdb::update() formats, so NULLIF turns '' into NULL.
		$wpdb->query( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"UPDATE %i SET last_contacted = NULLIF( %s, '' ), last_reply = NULLIF( %s, '' ), last_activity = GREATEST( last_activity, %s ) WHERE id = %d",
			Rayetun_CRM_DB::table( 'contacts' ),
			$contacted,
			$reply,
			'' !== $latest ? $latest : '0000-00-00 00:00:00',
			(int) $contact_id
		) );
	}

	/**
	 * Recomputes the kept contact's dates after a merge moved activities to it.
	 *
	 * @since 1.1.0
	 *
	 * @param int $kept_id   Kept contact ID.
	 * @param int $merged_id Removed contact ID (unused).
	 * @return void
	 */
	public static function on_contacts_merged( $kept_id, $merged_id ) {
		unset( $merged_id );
		self::refresh_contact_dates( (int) $kept_id );
	}

	/**
	 * Parses a local date-time from a form ('Y-m-d H:i[:s]' or with a T).
	 *
	 * @since 1.1.0
	 *
	 * @param string $value Raw value.
	 * @return string 'Y-m-d H:i:s', or '' when invalid.
	 */
	private static function parse_datetime( $value ) {
		$value = str_replace( 'T', ' ', trim( sanitize_text_field( wp_unslash( (string) $value ) ) ) );

		if ( ! preg_match( '/^(\d{4})-(\d{2})-(\d{2})(?: (\d{2}):(\d{2})(?::(\d{2}))?)?$/', $value, $m ) ) {
			return '';
		}
		if ( ! checkdate( (int) $m[2], (int) $m[3], (int) $m[1] ) ) {
			return '';
		}

		$hour   = isset( $m[4] ) ? (int) $m[4] : 0;
		$minute = isset( $m[5] ) ? (int) $m[5] : 0;
		$second = isset( $m[6] ) ? (int) $m[6] : 0;
		if ( $hour > 23 || $minute > 59 || $second > 59 ) {
			return '';
		}

		return sprintf( '%s-%s-%s %02d:%02d:%02d', $m[1], $m[2], $m[3], $hour, $minute, $second );
	}

	/**
	 * Returns a contact's timeline, newest first.
	 *
	 * @since 1.0.0
	 *
	 * @param int $contact_id Contact ID.
	 * @param int $page       1-based page. Default 1.
	 * @param int $per_page   Rows per page. Default 30.
	 * @return array{items: array, total: int}
	 */
	public static function for_contact( $contact_id, $page = 1, $per_page = 30 ) {
		global $wpdb;

		$table    = Rayetun_CRM_DB::table( 'activities' );
		$per_page = min( 100, max( 1, (int) $per_page ) );
		$offset   = ( max( 1, (int) $page ) - 1 ) * $per_page;

		$total = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE contact_id = %d', $table, (int) $contact_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT * FROM %i WHERE contact_id = %d ORDER BY created DESC, id DESC LIMIT %d OFFSET %d',
			$table,
			(int) $contact_id,
			$per_page,
			$offset
		) );

		$items = array();
		foreach ( (array) $rows as $row ) {
			$items[] = self::format( $row );
		}

		return array(
			'items' => $items,
			'total' => $total,
		);
	}

	/**
	 * Returns a deal's activities (entries logged on the deal, with or without
	 * a contact), newest first.
	 *
	 * @since 1.1.0
	 *
	 * @param int $deal_id Deal ID.
	 * @param int $limit   Max rows. Default 30.
	 * @return array[]
	 */
	public static function for_deal( $deal_id, $limit = 30 ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT * FROM %i WHERE deal_id = %d ORDER BY created DESC, id DESC LIMIT %d',
			Rayetun_CRM_DB::table( 'activities' ),
			(int) $deal_id,
			min( 100, max( 1, (int) $limit ) )
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = self::format( $row );
		}

		return $out;
	}

	/**
	 * Returns the most recent activities across all contacts, with names.
	 *
	 * @since 1.0.0
	 *
	 * @param int $limit Max rows. Default 8.
	 * @return array[]
	 */
	public static function recent( $limit = 8 ) {
		global $wpdb;

		$limit = min( 50, max( 1, (int) $limit ) );

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT * FROM %i WHERE contact_id > 0 ORDER BY created DESC, id DESC LIMIT %d',
			Rayetun_CRM_DB::table( 'activities' ),
			$limit
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$contact           = Rayetun_CRM_Contacts::get( (int) $row->contact_id );
			$item              = self::format( $row );
			$item['contact_id']   = (int) $row->contact_id;
			$item['contact_name'] = $contact ? $contact['full_name'] : '';
			$out[]             = $item;
		}

		return $out;
	}

	/**
	 * Adds a manual note to a contact.
	 *
	 * @since 1.0.0
	 *
	 * @param int    $contact_id Contact ID.
	 * @param string $content    Note text.
	 * @return int|WP_Error Activity ID, or WP_Error when empty.
	 */
	public static function add_note( $contact_id, $content ) {
		$content = sanitize_textarea_field( wp_unslash( $content ) );

		if ( '' === trim( $content ) ) {
			return new WP_Error( 'rayetun_crm_empty_note', __( 'A note cannot be empty.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		return self::log( $contact_id, 'note', array( 'content' => $content ) );
	}

	/**
	 * Logs a contact-created event.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $contact_id Contact ID.
	 * @param array $fields     Inserted fields (unused).
	 * @return void
	 */
	public static function on_contact_created( $contact_id, $fields ) {
		unset( $fields );
		self::log( $contact_id, 'created' );
	}

	/**
	 * Logs a status change when a contact is updated.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $contact_id Contact ID.
	 * @param array $changes    Changed fields.
	 * @param array $previous   Previous contact state.
	 * @return void
	 */
	public static function on_contact_updated( $contact_id, $changes, $previous ) {
		if ( isset( $changes['status'] ) && $changes['status'] !== $previous['status'] ) {
			self::log(
				$contact_id,
				'status_changed',
				array(
					'from' => $previous['status'],
					'to'   => $changes['status'],
				)
			);
		}
	}

	/**
	 * Shapes a raw activity row for output.
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Raw row.
	 * @return array
	 */
	private static function format( $row ) {
		$data   = json_decode( (string) $row->data, true );
		$author = $row->user_id ? get_userdata( (int) $row->user_id ) : null;

		return array(
			'id'         => (int) $row->id,
			'type'       => $row->type,
			'data'       => is_array( $data ) ? $data : array(),
			'author'     => $author ? $author->display_name : '',
			'contact_id' => (int) $row->contact_id,
			'deal_id'    => (int) $row->deal_id,
			'deletable'  => self::can_delete_row( $row ),
			'created'    => $row->created,
		);
	}

	/**
	 * Whether the current user may delete an activity row.
	 *
	 * @since 1.1.0
	 *
	 * @param object $row Raw row.
	 * @return bool
	 */
	private static function can_delete_row( $row ) {
		if ( ! in_array( $row->type, self::deletable_types(), true ) || ! current_user_can( Rayetun_CRM_Capabilities::EDIT ) ) {
			return false;
		}

		return (int) $row->user_id === get_current_user_id() || current_user_can( Rayetun_CRM_Capabilities::MANAGE );
	}
}
