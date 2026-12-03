<?php
/**
 * Contacts data model.
 *
 * Encapsulates all database access for contacts, their tags and the light
 * company records derived from the company field. Every query is built with
 * $wpdb->prepare() using %i identifier placeholders for table names; tags live
 * in a join table for indexable filtering.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Repository for contact records.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Contacts {

	/**
	 * Allowed contact statuses.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public static function statuses() {
		return array( 'lead', 'prospect', 'client', 'inactive', 'archived' );
	}

	/**
	 * Columns that list queries may be ordered by.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	private static function sortable() {
		return array( 'first_name', 'last_name', 'email', 'status', 'source', 'lead_score', 'created', 'last_activity', 'last_contacted', 'last_reply' );
	}

	/**
	 * Queries contacts with search, filtering, sorting and pagination.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args {
	 *     Optional. Query arguments.
	 *
	 *     @type string $search        Term matched against name, email, company, website and LinkedIn.
	 *     @type string $status        Restrict to a status.
	 *     @type int    $tag_id        Restrict to contacts carrying this tag.
	 *     @type bool   $missing_email Only contacts without an email address.
	 *     @type int    $no_reply_days Only contacts last contacted at least this many days
	 *                                 ago with no reply since. 0 = off.
	 *     @type string $orderby  Column to sort by. Default 'created'.
	 *     @type string $order    ASC or DESC. Default 'DESC'.
	 *     @type int    $page     1-based page number. Default 1.
	 *     @type int    $per_page Rows per page (1-100). Default 25.
	 * }
	 * @return array {
	 *     @type array $items Formatted contact rows.
	 *     @type int   $total Total rows matching the filters.
	 * }
	 */
	public static function query( array $args = array() ) {
		global $wpdb;

		$table    = Rayetun_CRM_DB::table( 'contacts' );
		$c_tags   = Rayetun_CRM_DB::table( 'contact_tags' );
		$defaults = array(
			'search'        => '',
			'status'        => '',
			'tag_id'        => 0,
			'missing_email' => false,
			'no_reply_days' => 0,
			'orderby'       => 'created',
			'order'         => 'DESC',
			'page'          => 1,
			'per_page'      => 25,
		);
		$args     = wp_parse_args( $args, $defaults );

		$where  = array( '1=1' );
		$params = array();

		if ( '' !== $args['search'] ) {
			$like    = '%' . $wpdb->esc_like( $args['search'] ) . '%';
			$where[] = '( c.first_name LIKE %s OR c.last_name LIKE %s OR c.email LIKE %s OR c.website LIKE %s OR c.linkedin LIKE %s'
				. ' OR c.company_id IN ( SELECT co.id FROM %i co WHERE co.name LIKE %s ) )';
			array_push( $params, $like, $like, $like, $like, $like, Rayetun_CRM_DB::table( 'companies' ), $like );
		}

		if ( in_array( $args['status'], self::statuses(), true ) ) {
			$where[]  = 'c.status = %s';
			$params[] = $args['status'];
		}

		if ( ! empty( $args['missing_email'] ) ) {
			$where[] = "( c.email IS NULL OR c.email = '' )";
		}

		$no_reply_days = min( 365, absint( $args['no_reply_days'] ) );
		if ( $no_reply_days > 0 ) {
			$where[]  = '( c.last_contacted IS NOT NULL AND c.last_contacted <= %s AND ( c.last_reply IS NULL OR c.last_reply < c.last_contacted ) )';
			$params[] = gmdate( 'Y-m-d H:i:s', strtotime( current_time( 'mysql' ) ) - $no_reply_days * DAY_IN_SECONDS );
		}

		$has_tag = $args['tag_id'] > 0;

		// FROM clause with %i table identifiers; join only when filtering by tag.
		$from      = 'FROM %i c';
		$from_args = array( $table );
		if ( $has_tag ) {
			$from        = 'FROM %i c INNER JOIN %i ct ON ct.contact_id = c.id';
			$from_args[] = $c_tags;
		}

		$tag_where = '';
		$tag_args  = array();
		if ( $has_tag ) {
			$tag_where  = ' AND ct.tag_id = %d';
			$tag_args[] = (int) $args['tag_id'];
		}

		$where_sql = implode( ' AND ', $where );

		$orderby = in_array( $args['orderby'], self::sortable(), true ) ? $args['orderby'] : 'created';
		$asc     = ( 'ASC' === strtoupper( (string) $args['order'] ) );

		$per_page = min( 100, max( 1, (int) $args['per_page'] ) );
		$page     = max( 1, (int) $args['page'] );
		$offset   = ( $page - 1 ) * $per_page;

		// Total count. $count_sql is assembled only from literal SQL fragments
		// and %i/%s/%d placeholders (built above); every user-supplied value is
		// passed through $count_args to $wpdb->prepare(). PHPCS cannot trace the
		// conditional assembly, so the prepared-SQL sniff is suppressed here.
		$count_sql  = "SELECT COUNT(DISTINCT c.id) $from WHERE $where_sql$tag_where";
		$count_args = array_merge( $from_args, $params, $tag_args );
		$total      = (int) $wpdb->get_var( $wpdb->prepare( $count_sql, $count_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// Page of rows. Same guarantees as the count query: the ORDER BY column
		// is a validated identifier passed as %i, and the direction is a
		// hardcoded literal chosen from a boolean — no user input in the string.
		$list_sql  = "SELECT DISTINCT c.* $from WHERE $where_sql$tag_where ORDER BY %i " . ( $asc ? 'ASC' : 'DESC' ) . ' LIMIT %d OFFSET %d';
		$list_args = array_merge( $from_args, $params, $tag_args, array( $orderby, $per_page, $offset ) );
		$rows      = $wpdb->get_results( $wpdb->prepare( $list_sql, $list_args ) ); // phpcs:ignore WordPress.DB.PreparedSQL.NotPrepared, PluginCheck.Security.DirectDB.UnescapedDBParameter, WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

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
	 * Fetches a single contact, formatted for output.
	 *
	 * @since 1.0.0
	 *
	 * @param int $id Contact ID.
	 * @return array|null Formatted contact, or null if not found.
	 */
	public static function get( $id ) {
		global $wpdb;

		$row = $wpdb->get_row( $wpdb->prepare( 'SELECT * FROM %i WHERE id = %d', Rayetun_CRM_DB::table( 'contacts' ), (int) $id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return $row ? self::format( $row ) : null;
	}

	/**
	 * Creates a contact. Rejects a duplicate email.
	 *
	 * Email is optional (since 1.1.0), but a contact needs at least one of:
	 * email, company, website or LinkedIn URL.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Raw, unsanitised input.
	 * @return int|WP_Error New contact ID, or WP_Error on failure.
	 */
	public static function create( array $data ) {
		global $wpdb;

		$fields = self::sanitize( $data );

		$invalid = self::invalid_email_error( $data, $fields['email'] );
		if ( $invalid ) {
			return $invalid;
		}

		if ( ! self::has_identity( $fields ) ) {
			return self::identity_error();
		}

		if ( '' !== $fields['email'] ) {
			$existing = self::id_by_email( $fields['email'] );
			if ( $existing ) {
				return self::duplicate_email_error( $existing );
			}
		}

		// Store a missing email as NULL: the UNIQUE key allows many NULLs but not many ''.
		$fields['email'] = '' !== $fields['email'] ? $fields['email'] : null;

		$now                     = current_time( 'mysql' );
		$fields['created']       = $now;
		$fields['updated']       = $now;
		$fields['last_activity'] = $now;
		$fields['owner_id']      = get_current_user_id();

		$ok = $wpdb->insert( Rayetun_CRM_DB::table( 'contacts' ), $fields, self::formats_for( $fields ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( false === $ok ) {
			return new WP_Error( 'rayetun_crm_insert_failed', __( 'Could not create the contact.', 'rayetun-crm' ), array( 'status' => 500 ) );
		}

		$id = (int) $wpdb->insert_id;

		$tag_changes = array(
			'added'   => array(),
			'removed' => array(),
		);
		if ( isset( $data['tags'] ) && is_array( $data['tags'] ) ) {
			$tag_changes = self::set_tags( $id, $data['tags'] );
		}

		if ( isset( $data['custom'] ) && is_array( $data['custom'] ) ) {
			Rayetun_CRM_Custom_Fields::save_values( $id, $data['custom'] );
		}

		/**
		 * Fires after a contact is created.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $id     New contact ID.
		 * @param array $fields Inserted, sanitised fields.
		 */
		do_action( 'rayetun_crm_contact_created', $id, $fields );
		self::fire_tag_hooks( $id, $tag_changes['added'], $tag_changes['removed'] );

		return $id;
	}

	/**
	 * Updates a contact.
	 *
	 * @since 1.0.0
	 *
	 * @param int   $id   Contact ID.
	 * @param array $data Raw, unsanitised input (partial allowed).
	 * @return true|WP_Error True on success, WP_Error otherwise.
	 */
	public static function update( $id, array $data ) {
		global $wpdb;

		$id      = (int) $id;
		$current = self::get( $id );

		if ( ! $current ) {
			return new WP_Error( 'rayetun_crm_not_found', __( 'Contact not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$fields = self::sanitize( $data );

		$invalid = self::invalid_email_error( $data, $fields['email'] );
		if ( $invalid ) {
			return $invalid;
		}

		if ( '' !== $fields['email'] && strtolower( $fields['email'] ) !== strtolower( $current['email'] ) ) {
			$existing = self::id_by_email( $fields['email'] );
			if ( $existing && $existing !== $id ) {
				return self::duplicate_email_error( $existing );
			}
		}

		// Only persist keys actually provided in the request.
		$update = array();
		foreach ( self::writable_keys() as $key ) {
			if ( array_key_exists( $key, $data ) ) {
				$update[ $key ] = $fields[ $key ];
			}
		}

		// The company arrives by name; sanitize() resolved it to company_id.
		if ( array_key_exists( 'company', $data ) && ! array_key_exists( 'company_id', $data ) ) {
			$update['company_id'] = $fields['company_id'];
		}

		// The contact must keep at least one identifier after the change.
		$after = array(
			'email'      => array_key_exists( 'email', $update ) ? $update['email'] : $current['email'],
			'company_id' => array_key_exists( 'company_id', $update ) ? $update['company_id'] : $current['company_id'],
			'website'    => array_key_exists( 'website', $update ) ? $update['website'] : $current['website'],
			'linkedin'   => array_key_exists( 'linkedin', $update ) ? $update['linkedin'] : $current['linkedin'],
		);
		if ( ! self::has_identity( $after ) ) {
			return self::identity_error();
		}

		if ( array_key_exists( 'email', $update ) && '' === $update['email'] ) {
			$update['email'] = null;
		}

		$update['updated'] = current_time( 'mysql' );

		if ( $update ) {
			$wpdb->update( Rayetun_CRM_DB::table( 'contacts' ), $update, array( 'id' => $id ), self::formats_for( $update ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		$tag_changes = array(
			'added'   => array(),
			'removed' => array(),
		);
		if ( isset( $data['tags'] ) && is_array( $data['tags'] ) ) {
			$tag_changes = self::set_tags( $id, $data['tags'] );
		}

		if ( isset( $data['custom'] ) && is_array( $data['custom'] ) ) {
			Rayetun_CRM_Custom_Fields::save_values( $id, $data['custom'] );
		}

		/**
		 * Fires after a contact is updated.
		 *
		 * @since 1.0.0
		 *
		 * @param int   $id       Contact ID.
		 * @param array $changes  Changed fields (may include 'updated').
		 * @param array $previous Previous contact state.
		 */
		do_action( 'rayetun_crm_contact_updated', $id, $update, $current );
		self::fire_tag_hooks( $id, $tag_changes['added'], $tag_changes['removed'] );

		return true;
	}

	/**
	 * Deletes a contact and everything stored about them.
	 *
	 * Removes the contact's tags, deal links, activities, tasks, email log,
	 * score events and custom-field values in one transaction. Deals linked to
	 * the contact are kept: they are business records and may involve other
	 * contacts. Companies are shared, so they are kept too.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Also removes the contact's related rows (they were left behind before).
	 *
	 * @param int $id Contact ID.
	 * @return true|WP_Error
	 */
	public static function delete( $id ) {
		global $wpdb;

		$id      = (int) $id;
		$contact = self::get( $id );

		if ( ! $contact ) {
			return new WP_Error( 'rayetun_crm_not_found', __( 'Contact not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ok = self::delete_related( $id )
			&& false !== $wpdb->delete( Rayetun_CRM_DB::table( 'contacts' ), array( 'id' => $id ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'rayetun_crm_delete_failed', __( 'Could not delete the contact. Nothing was changed.', 'rayetun-crm' ), array( 'status' => 500 ) );
		}

		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		/**
		 * Fires after a contact and their related rows are deleted.
		 *
		 * Add-ons that store their own per-contact data should remove it here.
		 *
		 * @since 1.1.0
		 *
		 * @param int   $id      Deleted contact ID.
		 * @param array $contact The contact as it was before deletion.
		 */
		do_action( 'rayetun_crm_contact_deleted', $id, $contact );

		return true;
	}

	/**
	 * Deletes every row that belongs to a contact, except the contact row.
	 *
	 * Runs inside the caller's transaction.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id Contact ID.
	 * @return bool False if any delete failed.
	 */
	private static function delete_related( $id ) {
		global $wpdb;

		foreach ( array( 'contact_tags', 'deal_contacts', 'activities', 'tasks', 'email_log', 'score_events' ) as $slug ) {
			if ( false === $wpdb->delete( Rayetun_CRM_DB::table( $slug ), array( 'contact_id' => $id ), array( '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				return false;
			}
		}

		// custom_field_values has no entity column, so a contact and a deal can
		// share an entity_id. Only remove values of contact fields.
		$deleted = $wpdb->query( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			$wpdb->prepare(
				"DELETE v FROM %i v INNER JOIN %i f ON f.id = v.field_id WHERE f.entity = 'contact' AND v.entity_id = %d",
				Rayetun_CRM_DB::table( 'custom_field_values' ),
				Rayetun_CRM_DB::table( 'custom_fields' ),
				$id
			)
		);

		return false !== $deleted;
	}

	/**
	 * Builds a CSV export of contacts matching the given filters.
	 *
	 * Includes standard columns plus one column per custom field.
	 *
	 * @since 1.0.0
	 *
	 * @param array $args Query filters (search, status, tag_id).
	 * @return string CSV text (CRLF line endings).
	 */
	public static function export_csv( array $args = array() ) {
		$defs = Rayetun_CRM_Custom_Fields::definitions( 'contact' );

		$headers = array( 'email', 'first_name', 'last_name', 'phone', 'company', 'website', 'linkedin', 'status', 'source', 'lead_score', 'star', 'tags', 'created', 'last_contacted', 'last_reply' );
		foreach ( $defs as $def ) {
			$headers[] = $def['label'];
		}

		$lines = array( self::csv_row( $headers ) );

		$page = 1;
		do {
			$res = self::query( array_merge( $args, array( 'page' => $page, 'per_page' => 100 ) ) );

			foreach ( $res['items'] as $c ) {
				$tags = implode( ', ', array_map( static function ( $t ) {
					return $t['name'];
				}, $c['tags'] ) );

				$row = array(
					$c['email'],
					$c['first_name'],
					$c['last_name'],
					$c['phone'],
					$c['company'],
					$c['website'],
					$c['linkedin'],
					$c['status'],
					$c['source'],
					$c['lead_score'],
					$c['star'] ? '1' : '0',
					$tags,
					$c['created'],
					(string) $c['last_contacted'],
					(string) $c['last_reply'],
				);

				foreach ( $defs as $def ) {
					$row[] = isset( $c['custom'][ $def['field_key'] ] ) ? $c['custom'][ $def['field_key'] ] : '';
				}

				$lines[] = self::csv_row( $row );
			}

			$page++;
		} while ( count( $res['items'] ) > 0 && ( ( $page - 1 ) * 100 ) < $res['total'] );

		return implode( "\r\n", $lines );
	}

	/**
	 * Escapes and joins one CSV row.
	 *
	 * @since 1.0.0
	 *
	 * @param array $fields Cell values.
	 * @return string
	 */
	private static function csv_row( array $fields ) {
		$cells = array();

		foreach ( $fields as $value ) {
			$value = (string) $value;
			if ( preg_match( '/[",\r\n]/', $value ) ) {
				$value = '"' . str_replace( '"', '""', $value ) . '"';
			}
			$cells[] = $value;
		}

		return implode( ',', $cells );
	}

	/**
	 * Imports an array of mapped rows, or checks them without saving.
	 *
	 * Each row is a map of contact field => value. Besides the contact fields
	 * it may carry:
	 * - `tags`: a string split into tags per `$options['tag_split']`;
	 * - `full_name`: split on the first space into first/last name, unless
	 *   those are mapped too;
	 * - `custom`: a map of custom field_key => value, checked against the
	 *   field; what happens to a value that doesn't fit is set per field in
	 *   `$options['mismatch']`. Keys `new:{n}` refer to `$options['new_fields']`;
	 * - `deal_title`: the deal title for this row, when deals are created.
	 *
	 * Duplicates match by email; a row without an email matches by website
	 * domain, then by company name. They are skipped or updated per
	 * $duplicate. On update, empty cells leave existing values alone.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Email is optional; custom fields, deals, per-row failures,
	 *              and `$options` (dry run, mismatch handling, tag splitting,
	 *              new text fields).
	 *
	 * @param array  $rows      Mapped rows.
	 * @param string $duplicate 'skip' or 'update'.
	 * @param array  $deal {
	 *     Optional. Create a deal for each new contact.
	 *
	 *     @type int    $pipeline_id Pipeline.
	 *     @type int    $stage_id    Stage in that pipeline.
	 *     @type string $title       Title pattern used when a row has no deal_title.
	 *                               Placeholders: {company}, {name}, {first_name},
	 *                               {last_name}, {website}, {email}. Default '{company}'.
	 *     @type float  $value       Deal value. Default 0.
	 *     @type string $currency    Currency symbol or code.
	 * }
	 * @param array  $options {
	 *     Optional.
	 *
	 *     @type bool     $dry_run    Check the rows and report, without saving anything. Default false.
	 *     @type string[] $mismatch   field_key => what to do with a value that doesn't fit the field:
	 *                                'skip' (don't import the row; the default), 'empty' (import
	 *                                the row without that value) or 'add' (select fields: add the
	 *                                value as a new option).
	 *     @type string   $tag_split  'comma' (default), 'semicolon' or 'none' (one tag per cell).
	 *     @type array[]  $new_fields Text fields to create first: list of {key: 'new:{n}', label}.
	 * }
	 * @return array|WP_Error {created, updated, skipped, errors, deals, failed, dry_run, issues,
	 *                        new_tags, new_tags_total, new_options, fields_created}. `failed` lists each rejected
	 *                        row as {row: 0-based index in $rows, reason}; `issues` lists, per
	 *                        field, the rows whose value didn't fit and what was done.
	 */
	public static function import_rows( array $rows, $duplicate = 'skip', array $deal = array(), array $options = array() ) {
		$deal = $deal ? self::import_deal_settings( $deal ) : array();
		if ( is_wp_error( $deal ) ) {
			return $deal;
		}

		$options = self::import_options( $options );
		if ( is_wp_error( $options ) ) {
			return $options;
		}

		$dry  = $options['dry_run'];
		$rows = array_values( $rows );
		$defs = array();
		foreach ( Rayetun_CRM_Custom_Fields::definitions( 'contact' ) as $def ) {
			$defs[ $def['field_key'] ] = $def;
		}

		// New text fields: created before the rows (not on a dry run), and
		// the rows' `new:{n}` keys renamed to the real field keys.
		$new_keys       = array();
		$fields_created = array();
		foreach ( $options['new_fields'] as $new ) {
			if ( $dry ) {
				$new_keys[ $new['key'] ] = '';
				continue;
			}
			$field_id = Rayetun_CRM_Custom_Fields::create_field( array( 'label' => $new['label'], 'type' => 'text', 'entity' => 'contact' ) );
			if ( is_wp_error( $field_id ) ) {
				return $field_id;
			}
			$def                     = Rayetun_CRM_Custom_Fields::get_definition( $field_id );
			$new_keys[ $new['key'] ] = $def['field_key'];
			$fields_created[]        = $def['label'];
		}

		// "Add as new options": collect every value that isn't an option yet.
		$new_options = array();
		foreach ( $options['mismatch'] as $key => $mode ) {
			if ( 'add' !== $mode || ! isset( $defs[ $key ] ) ) {
				continue;
			}
			$values = array();
			foreach ( $rows as $raw ) {
				if ( is_array( $raw ) && isset( $raw['custom'][ $key ] ) && is_scalar( $raw['custom'][ $key ] ) ) {
					$values[] = $raw['custom'][ $key ];
				}
			}
			$missing = Rayetun_CRM_Custom_Fields::missing_options( $defs[ $key ], $values );
			if ( ! $missing ) {
				continue;
			}
			if ( ! $dry ) {
				$missing = Rayetun_CRM_Custom_Fields::add_options( $defs[ $key ]['id'], $missing );
			}
			$new_options[ $key ] = $missing;
		}

		$created  = 0;
		$updated  = 0;
		$skipped  = 0;
		$deals    = 0;
		$failed   = array();
		$issues   = array();
		$new_tags = array();
		$seen     = array(
			'email'   => array(),
			'domain'  => array(),
			'company' => array(),
		);

		foreach ( $rows as $index => $raw ) {
			if ( ! is_array( $raw ) ) {
				$failed[] = array(
					'row'    => $index,
					'reason' => __( 'The row could not be read.', 'rayetun-crm' ),
				);
				continue;
			}

			$custom = isset( $raw['custom'] ) && is_array( $raw['custom'] ) ? $raw['custom'] : array();
			$title  = isset( $raw['deal_title'] ) && is_scalar( $raw['deal_title'] ) ? sanitize_text_field( wp_unslash( (string) $raw['deal_title'] ) ) : '';
			unset( $raw['custom'], $raw['deal_title'] );

			// Only non-empty cells: an update never wipes a value the file
			// simply doesn't have.
			$fields = array();
			foreach ( $raw as $key => $value ) {
				if ( is_scalar( $value ) && '' !== trim( (string) $value ) ) {
					$fields[ $key ] = trim( (string) $value );
				}
			}

			if ( isset( $fields['full_name'] ) ) {
				$parts = preg_split( '/\s+/', $fields['full_name'], 2 );
				if ( ! isset( $fields['first_name'] ) ) {
					$fields['first_name'] = $parts[0];
				}
				if ( ! isset( $fields['last_name'] ) && isset( $parts[1] ) ) {
					$fields['last_name'] = $parts[1];
				}
				unset( $fields['full_name'] );
			}

			if ( isset( $fields['tags'] ) ) {
				$fields['tags'] = self::split_import_tags( $fields['tags'], $options['tag_split'] );
			}

			$email_raw = isset( $fields['email'] ) ? $fields['email'] : '';
			$email     = sanitize_email( $email_raw );
			if ( '' !== $email_raw && ! is_email( $email ) ) {
				$failed[] = array(
					'row'    => $index,
					/* translators: %s: the email value from the file. */
					'reason' => sprintf( __( '“%s” is not a valid email address.', 'rayetun-crm' ), $email_raw ),
				);
				continue;
			}

			// Values for new text fields always fit. On a dry run there is no
			// field yet, so they are only counted as fine.
			$new_values = array();
			foreach ( $new_keys as $tmp => $real ) {
				$value = isset( $custom[ $tmp ] ) && is_scalar( $custom[ $tmp ] ) ? trim( sanitize_text_field( wp_unslash( (string) $custom[ $tmp ] ) ) ) : '';
				if ( '' !== $value && '' !== $real ) {
					$new_values[ $real ] = $value;
				}
				unset( $custom[ $tmp ] );
			}

			// Values added as options on a dry run aren't options yet: accept
			// them here, but keep them in the report so the choice can change.
			$checked = Rayetun_CRM_Custom_Fields::check_import_values( $custom );
			if ( $dry ) {
				foreach ( $checked['invalid'] as $key => $value ) {
					if ( isset( $new_options[ $key ] ) && in_array( strtolower( $value ), array_map( 'strtolower', $new_options[ $key ] ), true ) ) {
						self::note_import_issue( $issues, $defs[ $key ], $value, 'add' );
						unset( $checked['errors'][ $key ], $checked['invalid'][ $key ] );
					}
				}
			}

			$reject = array();
			foreach ( $checked['errors'] as $key => $message ) {
				$mode = isset( $options['mismatch'][ $key ] ) ? $options['mismatch'][ $key ] : 'skip';
				if ( 'empty' !== $mode ) {
					$mode     = 'skip';
					$reject[] = $message;
				}
				self::note_import_issue( $issues, $defs[ $key ], $checked['invalid'][ $key ], $mode );
			}
			if ( $reject ) {
				$failed[] = array(
					'row'    => $index,
					'reason' => implode( ' ', $reject ),
				);
				continue;
			}
			if ( $checked['values'] || $new_values ) {
				$fields['custom'] = array_merge( $checked['values'], $new_values );
			}

			$website  = isset( $fields['website'] ) ? $fields['website'] : '';
			$company  = isset( $fields['company'] ) ? $fields['company'] : '';
			$existing = self::match_for_import( $email, $website, $company );

			// A dry run saves nothing, so rows earlier in the file that would be
			// created have to be matched here instead of in the database.
			if ( ! $existing && $dry ) {
				$domain   = self::normalize_domain( $website );
				$existing = ( '' !== $email && isset( $seen['email'][ strtolower( $email ) ] ) )
					|| ( '' === $email && '' !== $domain && isset( $seen['domain'][ $domain ] ) )
					|| ( '' === $email && '' === $domain && '' !== $company && isset( $seen['company'][ strtolower( $company ) ] ) );
			}

			if ( $existing ) {
				if ( 'update' !== $duplicate ) {
					$skipped++;
					continue;
				}
				$result = $dry ? true : self::update( $existing, $fields );
				if ( is_wp_error( $result ) ) {
					$failed[] = array(
						'row'    => $index,
						'reason' => $result->get_error_message(),
					);
				} else {
					$updated++;
					self::note_new_tags( $new_tags, isset( $fields['tags'] ) ? $fields['tags'] : array() );
				}
				continue;
			}

			if ( $dry ) {
				if ( '' === $email && '' === $company && '' === $website && empty( $fields['linkedin'] ) ) {
					$failed[] = array(
						'row'    => $index,
						'reason' => self::identity_error()->get_error_message(),
					);
					continue;
				}
				$created++;
				$deals += $deal ? 1 : 0;
				$seen['email'][ strtolower( $email ) ]     = true;
				$seen['domain'][ self::normalize_domain( $website ) ] = true;
				$seen['company'][ strtolower( $company ) ] = true;
				unset( $seen['email'][''], $seen['domain'][''], $seen['company'][''] );
				self::note_new_tags( $new_tags, isset( $fields['tags'] ) ? $fields['tags'] : array() );
				continue;
			}

			$id = self::create( $fields );
			if ( is_wp_error( $id ) ) {
				$failed[] = array(
					'row'    => $index,
					'reason' => $id->get_error_message(),
				);
				continue;
			}
			$created++;

			if ( $deal ) {
				$deal_id = self::import_deal( $id, $deal, $title );
				if ( is_wp_error( $deal_id ) ) {
					$failed[] = array(
						'row'    => $index,
						/* translators: %s: reason the deal failed. */
						'reason' => sprintf( __( 'The contact was created, but not its deal: %s', 'rayetun-crm' ), $deal_id->get_error_message() ),
					);
				} else {
					$deals++;
				}
			}
		}

		$tag_list = array_values( array_filter( $new_tags ) );
		usort(
			$tag_list,
			function ( $a, $b ) {
				return $b['count'] - $a['count'];
			}
		);

		foreach ( $issues as $key => $issue ) {
			unset( $issues[ $key ]['seen'] );
		}

		return array(
			'created'        => $created,
			'updated'        => $updated,
			'skipped'        => $skipped,
			'errors'         => count( $failed ),
			'deals'          => $deals,
			'failed'         => $failed,
			'dry_run'        => $dry,
			'issues'         => array_values( $issues ),
			'new_tags'       => array_slice( $tag_list, 0, 30 ),
			'new_tags_total' => count( $tag_list ),
			'new_options'    => $new_options,
			'fields_created' => $fields_created,
		);
	}

	/**
	 * Validates and normalizes the options of an import.
	 *
	 * @since 1.1.0
	 *
	 * @param array $options Raw options (see import_rows()).
	 * @return array|WP_Error
	 */
	private static function import_options( array $options ) {
		$out = array(
			'dry_run'    => ! empty( $options['dry_run'] ),
			'mismatch'   => array(),
			'tag_split'  => 'comma',
			'new_fields' => array(),
		);

		if ( isset( $options['tag_split'] ) && in_array( $options['tag_split'], array( 'comma', 'semicolon', 'none' ), true ) ) {
			$out['tag_split'] = $options['tag_split'];
		}

		$defs = array();
		foreach ( Rayetun_CRM_Custom_Fields::definitions( 'contact' ) as $def ) {
			$defs[ $def['field_key'] ] = $def;
		}

		if ( isset( $options['mismatch'] ) && is_array( $options['mismatch'] ) ) {
			foreach ( $options['mismatch'] as $key => $mode ) {
				$key = sanitize_key( $key );
				if ( ! isset( $defs[ $key ] ) || ! in_array( $mode, array( 'skip', 'empty', 'add' ), true ) ) {
					continue;
				}
				// Only a select field has options to add to.
				$out['mismatch'][ $key ] = ( 'add' === $mode && 'select' !== $defs[ $key ]['type'] ) ? 'skip' : $mode;
			}
		}

		if ( isset( $options['new_fields'] ) && is_array( $options['new_fields'] ) ) {
			$labels = array();
			foreach ( $options['new_fields'] as $new ) {
				$key   = is_array( $new ) && isset( $new['key'] ) ? (string) $new['key'] : '';
				$label = is_array( $new ) && isset( $new['label'] ) ? trim( sanitize_text_field( wp_unslash( (string) $new['label'] ) ) ) : '';
				if ( ! preg_match( '/^new:\d+$/', $key ) ) {
					continue;
				}
				if ( '' === $label ) {
					return new WP_Error( 'rayetun_crm_import_field_label', __( 'Give each new field a name.', 'rayetun-crm' ), array( 'status' => 400 ) );
				}
				if ( Rayetun_CRM_Custom_Fields::find_by_label( $label ) || isset( $labels[ strtolower( $label ) ] ) ) {
					return new WP_Error(
						'rayetun_crm_import_field_exists',
						/* translators: %s: field name. */
						sprintf( __( 'There is already a field called “%s”. Choose that field for the column, or give the new field another name.', 'rayetun-crm' ), $label ),
						array( 'status' => 400 )
					);
				}
				$labels[ strtolower( $label ) ] = true;
				$out['new_fields'][]            = array(
					'key'   => $key,
					'label' => $label,
				);
			}
		}

		return $out;
	}

	/**
	 * Splits an imported tags cell.
	 *
	 * @since 1.1.0
	 *
	 * @param string $cell  The cell.
	 * @param string $split 'comma', 'semicolon' or 'none'.
	 * @return string[]
	 */
	private static function split_import_tags( $cell, $split ) {
		if ( 'none' === $split ) {
			$parts = array( $cell );
		} else {
			$parts = explode( 'semicolon' === $split ? ';' : ',', $cell );
		}

		return array_values( array_filter( array_map( 'trim', $parts ), 'strlen' ) );
	}

	/**
	 * Records a value that didn't fit its field, for the import report.
	 *
	 * @since 1.1.0
	 *
	 * @param array  $issues Report, by field_key (changed in place).
	 * @param array  $def    Field definition.
	 * @param string $value  The value as given.
	 * @param string $mode   What was done: 'skip', 'empty' or 'add'.
	 * @return void
	 */
	private static function note_import_issue( array &$issues, array $def, $value, $mode ) {
		$key = $def['field_key'];
		if ( ! isset( $issues[ $key ] ) ) {
			$issues[ $key ] = array(
				'field_key' => $key,
				'label'     => $def['label'],
				'type'      => $def['type'],
				'mode'      => $mode,
				'rows'      => 0,
				'values'    => 0,
				'examples'  => array(),
				'seen'      => array(),
			);
		}

		$issues[ $key ]['rows']++;
		$lower = strtolower( $value );
		if ( ! isset( $issues[ $key ]['seen'][ $lower ] ) ) {
			$issues[ $key ]['seen'][ $lower ] = true;
			$issues[ $key ]['values']++;
			if ( count( $issues[ $key ]['examples'] ) < 3 ) {
				$issues[ $key ]['examples'][] = $value;
			}
		}
	}

	/**
	 * Counts tags an import would create (ones that don't exist yet).
	 *
	 * @since 1.1.0
	 *
	 * @param array    $new_tags By slug: {name, count} for a new tag, null for one that
	 *                           exists (changed in place).
	 * @param string[] $names    The row's tags.
	 * @return void
	 */
	private static function note_new_tags( array &$new_tags, array $names ) {
		foreach ( array_unique( $names ) as $name ) {
			$name = sanitize_text_field( $name );
			$slug = sanitize_title( $name );
			if ( '' === $name || '' === $slug ) {
				continue;
			}
			if ( ! array_key_exists( $slug, $new_tags ) ) {
				$new_tags[ $slug ] = self::tag_for_name( $name, false ) ? null : array(
					'name'  => $name,
					'count' => 0,
				);
			}
			if ( null !== $new_tags[ $slug ] ) {
				$new_tags[ $slug ]['count']++;
			}
		}
	}

	/**
	 * Validates the "create a deal for each row" settings of an import.
	 *
	 * @since 1.1.0
	 *
	 * @param array $deal Raw settings.
	 * @return array|WP_Error Normalized settings.
	 */
	private static function import_deal_settings( array $deal ) {
		if ( ! Rayetun_CRM_Modules::is_enabled( 'pipeline' ) ) {
			return new WP_Error( 'rayetun_crm_pipeline_off', __( 'Turn on the Sales pipeline module to create deals on import.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$pipeline_id = isset( $deal['pipeline_id'] ) ? absint( $deal['pipeline_id'] ) : 0;
		$stage_id    = isset( $deal['stage_id'] ) ? absint( $deal['stage_id'] ) : 0;

		if ( ! $pipeline_id || ! Rayetun_CRM_Pipelines::get( $pipeline_id ) ) {
			return new WP_Error( 'rayetun_crm_import_pipeline', __( 'Choose a pipeline for the new deals.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}
		if ( ! Rayetun_CRM_Pipelines::stage_in_pipeline( $stage_id, $pipeline_id ) ) {
			return new WP_Error( 'rayetun_crm_import_stage', __( 'Choose a stage in that pipeline for the new deals.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$value = isset( $deal['value'] ) && '' !== $deal['value'] ? $deal['value'] : 0;
		if ( ! is_numeric( $value ) || $value < 0 ) {
			return new WP_Error( 'rayetun_crm_import_value', __( 'The deal value must be zero or more.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$title = isset( $deal['title'] ) ? sanitize_text_field( wp_unslash( (string) $deal['title'] ) ) : '';

		return array(
			'pipeline_id' => $pipeline_id,
			'stage_id'    => $stage_id,
			'title'       => '' !== trim( $title ) ? $title : '{company}',
			'value'       => (float) $value,
			'currency'    => isset( $deal['currency'] ) ? sanitize_text_field( wp_unslash( (string) $deal['currency'] ) ) : '',
		);
	}

	/**
	 * Creates the deal for a contact created by an import.
	 *
	 * @since 1.1.0
	 *
	 * @param int    $contact_id New contact ID.
	 * @param array  $deal       Normalized settings from import_deal_settings().
	 * @param string $title      The row's own deal title, or ''.
	 * @return int|WP_Error Deal ID.
	 */
	private static function import_deal( $contact_id, array $deal, $title ) {
		$contact = self::get( $contact_id );

		if ( '' === trim( $title ) ) {
			$title = strtr(
				$deal['title'],
				array(
					'{company}'    => $contact['company'],
					'{name}'       => $contact['full_name'],
					'{first_name}' => $contact['first_name'],
					'{last_name}'  => $contact['last_name'],
					'{website}'    => self::normalize_domain( $contact['website'] ),
					'{email}'      => $contact['email'],
				)
			);
		}
		$title = trim( $title );
		if ( '' === $title ) {
			$title = $contact['full_name'];
		}

		$args = array(
			'title'       => $title,
			'pipeline_id' => $deal['pipeline_id'],
			'stage_id'    => $deal['stage_id'],
			'value'       => $deal['value'],
			'contact_ids' => array( (int) $contact_id ),
		);
		if ( '' !== $deal['currency'] ) {
			$args['currency'] = $deal['currency'];
		}

		return Rayetun_CRM_Deals::create( $args );
	}

	/**
	 * Finds the existing contact an import row refers to: by email, or, when
	 * the row has none, by website domain and then by company name.
	 *
	 * @since 1.1.0
	 *
	 * @param string $email   Sanitized email, or ''.
	 * @param string $website Website from the row.
	 * @param string $company Company from the row.
	 * @return int Contact ID, or 0.
	 */
	private static function match_for_import( $email, $website, $company ) {
		if ( '' !== $email ) {
			return self::id_by_email( $email );
		}

		$similar = self::find_similar( $website, $company, 0 );
		foreach ( array( 'website', 'company' ) as $kind ) {
			$ids = array();
			foreach ( $similar as $contact ) {
				if ( $kind === $contact['match'] ) {
					$ids[] = (int) $contact['id'];
				}
			}
			if ( $ids ) {
				return min( $ids ); // The oldest, as a merge would keep.
			}
		}

		return 0;
	}

	/**
	 * Returns the contact ID matching an email, or 0. Public wrapper used by
	 * lead-capture integrations.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email Email address.
	 * @return int
	 */
	public static function find_by_email( $email ) {
		return self::id_by_email( sanitize_email( $email ) );
	}

	/**
	 * Returns a contact ID for an email, or 0.
	 *
	 * @since 1.0.0
	 *
	 * @param string $email Email address.
	 * @return int
	 */
	private static function id_by_email( $email ) {
		global $wpdb;

		if ( '' === (string) $email ) {
			return 0;
		}

		return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE email = %s', Rayetun_CRM_DB::table( 'contacts' ), $email ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Normalizes a URL or bare host to a comparable domain.
	 *
	 * "https://www.Example.com/about/" and "example.com" both become
	 * "example.com".
	 *
	 * @since 1.1.0
	 *
	 * @param string $url URL or host.
	 * @return string Lowercase host without "www.", or '' when there is none.
	 */
	public static function normalize_domain( $url ) {
		$url = strtolower( trim( (string) $url ) );

		if ( '' === $url ) {
			return '';
		}

		if ( ! preg_match( '#^[a-z][a-z0-9+.-]*://#', $url ) ) {
			$url = 'http://' . $url;
		}

		$host = (string) wp_parse_url( $url, PHP_URL_HOST );

		return preg_replace( '/^www\./', '', $host );
	}

	/**
	 * Finds contacts that may be the same organisation: the same website
	 * domain, or the same company name (exact, case-insensitive).
	 *
	 * Used to warn, not block, when a contact has no email to deduplicate on.
	 *
	 * @since 1.1.0
	 *
	 * @param string $website    Website URL or host.
	 * @param string $company    Company name.
	 * @param int    $exclude_id Contact to leave out (the one being edited).
	 * @return array[] Formatted contacts, each with a 'match' key ('website' or 'company').
	 */
	public static function find_similar( $website, $company, $exclude_id = 0 ) {
		global $wpdb;

		$table   = Rayetun_CRM_DB::table( 'contacts' );
		$domain  = self::normalize_domain( $website );
		$company = trim( (string) $company );
		$found   = array();

		if ( '' !== $domain ) {
			$rows = $wpdb->get_results( $wpdb->prepare( 'SELECT id, website FROM %i WHERE website LIKE %s AND id <> %d LIMIT 50', $table, '%' . $wpdb->esc_like( $domain ) . '%', (int) $exclude_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( (array) $rows as $row ) {
				if ( self::normalize_domain( $row->website ) === $domain ) {
					$found[ (int) $row->id ] = 'website';
				}
			}
		}

		if ( '' !== $company ) {
			// The column collation is case-insensitive, so = matches regardless of case.
			$ids = $wpdb->get_col( $wpdb->prepare( 'SELECT c.id FROM %i c INNER JOIN %i co ON co.id = c.company_id WHERE co.name = %s AND c.id <> %d LIMIT 10', $table, Rayetun_CRM_DB::table( 'companies' ), $company, (int) $exclude_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

			foreach ( $ids as $cid ) {
				if ( ! isset( $found[ (int) $cid ] ) ) {
					$found[ (int) $cid ] = 'company';
				}
			}
		}

		$out = array();
		foreach ( array_slice( $found, 0, 5, true ) as $cid => $match ) {
			$contact = self::get( $cid );
			if ( $contact ) {
				$contact['match'] = $match;
				$out[]            = $contact;
			}
		}

		return $out;
	}

	/**
	 * Describes what merging two contacts would do, without changing anything.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id       One contact.
	 * @param int $other_id The other contact.
	 * @return array|WP_Error {
	 *     @type array $keep   The contact that will be kept (the older one).
	 *     @type array $remove The contact that will be merged in and deleted.
	 *     @type array $moves  Counts of what moves: activities, tasks, deals, tags, emails.
	 * }
	 */
	public static function merge_preview( $id, $other_id ) {
		global $wpdb;

		$pair = self::merge_pair( $id, $other_id );
		if ( is_wp_error( $pair ) ) {
			return $pair;
		}

		list( $keep, $remove ) = $pair;

		$count = static function ( $slug ) use ( $wpdb, $remove ) {
			return (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE contact_id = %d', Rayetun_CRM_DB::table( $slug ), $remove['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		};

		// The "created" event is dropped in a merge, so it does not count as moving.
		$activities = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id = %d AND type <> 'created'", Rayetun_CRM_DB::table( 'activities' ), $remove['id'] ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return array(
			'keep'   => $keep,
			'remove' => $remove,
			'moves'  => array(
				'activities' => $activities,
				'tasks'      => $count( 'tasks' ),
				'deals'      => count( array_diff( self::deal_ids( $remove['id'] ), self::deal_ids( $keep['id'] ) ) ),
				'tags'       => count( array_diff( wp_list_pluck( $remove['tags'], 'id' ), wp_list_pluck( $keep['tags'], 'id' ) ) ),
				'emails'     => $count( 'email_log' ),
			),
		);
	}

	/**
	 * Merges two contacts into the older one, then deletes the newer one.
	 *
	 * Moves activities, tasks, email log and score events; adds the deal links
	 * and tags the kept contact lacks; and fills the kept contact's empty
	 * fields and custom fields from the other one. Values the kept contact
	 * already has are never overwritten, except that the higher lead score
	 * wins and an unsubscribe on either record is kept. Runs in one
	 * transaction, so a failure changes nothing.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id       One contact.
	 * @param int $other_id The other contact.
	 * @return int|WP_Error ID of the kept contact, or WP_Error.
	 */
	public static function merge( $id, $other_id ) {
		global $wpdb;

		$pair = self::merge_pair( $id, $other_id );
		if ( is_wp_error( $pair ) ) {
			return $pair;
		}

		list( $keep, $remove ) = $pair;

		$kid    = $keep['id'];
		$rid    = $remove['id'];
		$fill   = self::merge_fill( $keep, $remove );
		$custom = self::merge_custom_values( $kid, $rid );

		$wpdb->query( 'START TRANSACTION' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// The merged contact's "created" event would show as a second "Contact
		// created" on the kept timeline; the "merged" entry replaces it.
		$ok = false !== $wpdb->delete( Rayetun_CRM_DB::table( 'activities' ), array( 'contact_id' => $rid, 'type' => 'created' ), array( '%d', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		foreach ( array( 'activities', 'tasks', 'email_log', 'score_events' ) as $slug ) {
			$ok = $ok && false !== $wpdb->update( Rayetun_CRM_DB::table( $slug ), array( 'contact_id' => $kid ), array( 'contact_id' => $rid ), array( '%d' ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		foreach ( array_diff( self::deal_ids( $rid ), self::deal_ids( $kid ) ) as $deal_id ) {
			$ok = $ok && false !== $wpdb->insert( Rayetun_CRM_DB::table( 'deal_contacts' ), array( 'deal_id' => $deal_id, 'contact_id' => $kid ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		foreach ( array_diff( wp_list_pluck( $remove['tags'], 'id' ), wp_list_pluck( $keep['tags'], 'id' ) ) as $tag_id ) {
			$ok = $ok && false !== $wpdb->insert( Rayetun_CRM_DB::table( 'contact_tags' ), array( 'contact_id' => $kid, 'tag_id' => $tag_id ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		if ( $ok && $custom ) {
			Rayetun_CRM_Custom_Fields::save_values( $kid, $custom );
		}

		// Delete the merged contact before the kept one takes its email (UNIQUE key).
		$ok = $ok
			&& self::delete_related( $rid )
			&& false !== $wpdb->delete( Rayetun_CRM_DB::table( 'contacts' ), array( 'id' => $rid ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ok = $ok && false !== $wpdb->update( Rayetun_CRM_DB::table( 'contacts' ), $fill, array( 'id' => $kid ), self::formats_for( $fill ), array( '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		$ok = $ok && Rayetun_CRM_Activities::log(
			$kid,
			'merged',
			array(
				'from_id'    => $rid,
				'from_name'  => $remove['full_name'],
				'from_email' => $remove['email'],
			)
		) > 0;

		if ( ! $ok ) {
			$wpdb->query( 'ROLLBACK' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			return new WP_Error( 'rayetun_crm_merge_failed', __( 'Could not merge the contacts. Nothing was changed.', 'rayetun-crm' ), array( 'status' => 500 ) );
		}

		$wpdb->query( 'COMMIT' ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		/**
		 * Fires after two contacts are merged.
		 *
		 * Add-ons that store per-contact data should move it from $removed_id
		 * to $kept_id here.
		 *
		 * @since 1.1.0
		 *
		 * @param int   $kept_id    The contact that was kept.
		 * @param int   $removed_id The contact that was merged in and deleted.
		 * @param array $removed    The deleted contact as it was before the merge.
		 */
		do_action( 'rayetun_crm_contacts_merged', $kid, $rid, $remove );

		return $kid;
	}

	/**
	 * Loads two contacts for a merge and orders them: [ keep, remove ].
	 *
	 * The older contact (earlier `created`, then lower ID) is kept.
	 *
	 * @since 1.1.0
	 *
	 * @param int $id       One contact.
	 * @param int $other_id The other contact.
	 * @return array|WP_Error Array of two formatted contacts, or WP_Error.
	 */
	private static function merge_pair( $id, $other_id ) {
		if ( (int) $id === (int) $other_id ) {
			return new WP_Error( 'rayetun_crm_merge_self', __( 'A contact cannot be merged with itself.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$a = self::get( $id );
		$b = self::get( $other_id );

		if ( ! $a || ! $b ) {
			return new WP_Error( 'rayetun_crm_not_found', __( 'Contact not found.', 'rayetun-crm' ), array( 'status' => 404 ) );
		}

		$a_is_older = $a['created'] < $b['created'] || ( $a['created'] === $b['created'] && $a['id'] < $b['id'] );

		return $a_is_older ? array( $a, $b ) : array( $b, $a );
	}

	/**
	 * Column values the kept contact takes from the merged one.
	 *
	 * @since 1.1.0
	 *
	 * @param array $keep   Kept contact.
	 * @param array $remove Merged contact.
	 * @return array Column => value map (always includes 'updated').
	 */
	private static function merge_fill( array $keep, array $remove ) {
		$fill = array();

		foreach ( array( 'email', 'first_name', 'last_name', 'phone', 'website', 'linkedin', 'source' ) as $key ) {
			if ( '' === (string) $keep[ $key ] && '' !== (string) $remove[ $key ] ) {
				$fill[ $key ] = $remove[ $key ];
			}
		}

		if ( ! $keep['company_id'] && $remove['company_id'] ) {
			$fill['company_id'] = $remove['company_id'];
		}

		if ( $remove['lead_score'] > $keep['lead_score'] ) {
			$fill['lead_score'] = $remove['lead_score'];
		}

		if ( $remove['star'] && ! $keep['star'] ) {
			$fill['star'] = 1;
		}

		// An opt-out on either record must survive the merge.
		if ( 'unsubscribed' === $remove['email_status'] ) {
			$fill['email_status'] = 'unsubscribed';
		}

		if ( $remove['last_activity'] > $keep['last_activity'] ) {
			$fill['last_activity'] = $remove['last_activity'];
		}

		$fill['updated'] = current_time( 'mysql' );

		return $fill;
	}

	/**
	 * Custom-field values the kept contact takes from the merged one: only
	 * fields that are empty on the kept contact.
	 *
	 * @since 1.1.0
	 *
	 * @param int $kid Kept contact ID.
	 * @param int $rid Merged contact ID.
	 * @return array field_key => value.
	 */
	private static function merge_custom_values( $kid, $rid ) {
		$keep   = Rayetun_CRM_Custom_Fields::get_values( $kid );
		$remove = Rayetun_CRM_Custom_Fields::get_values( $rid );
		$fill   = array();

		foreach ( $remove as $key => $value ) {
			if ( '' !== (string) $value && ( ! isset( $keep[ $key ] ) || '' === (string) $keep[ $key ] ) ) {
				$fill[ $key ] = $value;
			}
		}

		return $fill;
	}

	/**
	 * Deal IDs linked to a contact.
	 *
	 * @since 1.1.0
	 *
	 * @param int $contact_id Contact ID.
	 * @return int[]
	 */
	private static function deal_ids( $contact_id ) {
		global $wpdb;

		return array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT deal_id FROM %i WHERE contact_id = %d', Rayetun_CRM_DB::table( 'deal_contacts' ), (int) $contact_id ) ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Applies a bulk action to a set of contacts.
	 *
	 * @since 1.0.0
	 *
	 * @param string $action One of: delete, status, tag.
	 * @param int[]  $ids    Contact IDs.
	 * @param string $value  Action value (status slug, or comma-separated tags).
	 * @return int|WP_Error Number of contacts affected, or WP_Error.
	 */
	public static function bulk( $action, array $ids, $value = '' ) {
		$ids = array_values( array_filter( array_map( 'absint', $ids ) ) );

		if ( empty( $ids ) ) {
			return new WP_Error( 'rayetun_crm_no_ids', __( 'No contacts were selected.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		$affected = 0;

		switch ( $action ) {
			case 'delete':
				foreach ( $ids as $id ) {
					if ( true === self::delete( $id ) ) {
						$affected++;
					}
				}
				break;

			case 'status':
				$status = sanitize_key( $value );
				if ( ! in_array( $status, self::statuses(), true ) ) {
					return new WP_Error( 'rayetun_crm_bad_status', __( 'Invalid status.', 'rayetun-crm' ), array( 'status' => 400 ) );
				}
				foreach ( $ids as $id ) {
					if ( true === self::update( $id, array( 'status' => $status ) ) ) {
						$affected++;
					}
				}
				break;

			case 'tag':
				$names = array_filter( array_map( 'trim', explode( ',', (string) $value ) ) );
				if ( empty( $names ) ) {
					return new WP_Error( 'rayetun_crm_no_tags', __( 'No tags were provided.', 'rayetun-crm' ), array( 'status' => 400 ) );
				}
				foreach ( $ids as $id ) {
					if ( self::get( $id ) ) {
						self::add_tags( $id, $names );
						$affected++;
					}
				}
				break;

			default:
				return new WP_Error( 'rayetun_crm_bad_action', __( 'Unknown bulk action.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		return $affected;
	}

	/**
	 * Writable contact columns (excludes id, timestamps, owner).
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	private static function writable_keys() {
		return array( 'email', 'first_name', 'last_name', 'phone', 'company_id', 'website', 'linkedin', 'status', 'source', 'lead_score', 'star', 'email_status' );
	}

	/**
	 * Sanitises raw input into a full column map.
	 *
	 * @since 1.0.0
	 *
	 * @param array $data Raw input.
	 * @return array Sanitised column => value map.
	 */
	private static function sanitize( array $data ) {
		$status = isset( $data['status'] ) ? sanitize_key( $data['status'] ) : 'lead';
		if ( ! in_array( $status, self::statuses(), true ) ) {
			$status = 'lead';
		}

		$company_id = isset( $data['company_id'] ) ? absint( $data['company_id'] ) : 0;
		if ( ! $company_id && ! empty( $data['company'] ) ) {
			$company_id = self::resolve_company( sanitize_text_field( wp_unslash( $data['company'] ) ) );
		}

		$email_status = isset( $data['email_status'] ) ? sanitize_key( $data['email_status'] ) : 'subscribed';
		if ( ! in_array( $email_status, array( 'subscribed', 'unsubscribed' ), true ) ) {
			$email_status = 'subscribed';
		}

		return array(
			'email'      => isset( $data['email'] ) ? sanitize_email( wp_unslash( $data['email'] ) ) : '',
			'first_name' => isset( $data['first_name'] ) ? sanitize_text_field( wp_unslash( $data['first_name'] ) ) : '',
			'last_name'  => isset( $data['last_name'] ) ? sanitize_text_field( wp_unslash( $data['last_name'] ) ) : '',
			'phone'      => isset( $data['phone'] ) ? sanitize_text_field( wp_unslash( $data['phone'] ) ) : '',
			'company_id' => $company_id,
			'website'    => isset( $data['website'] ) ? esc_url_raw( wp_unslash( $data['website'] ) ) : '',
			'linkedin'   => isset( $data['linkedin'] ) ? esc_url_raw( wp_unslash( $data['linkedin'] ) ) : '',
			'status'     => $status,
			'source'     => isset( $data['source'] ) ? sanitize_text_field( wp_unslash( $data['source'] ) ) : '',
			'lead_score' => isset( $data['lead_score'] ) ? (int) $data['lead_score'] : 0,
			'star'       => ! empty( $data['star'] ) ? 1 : 0,
			'email_status' => $email_status,
		);
	}

	/**
	 * Returns wpdb format specifiers matching the given column map.
	 *
	 * @since 1.0.0
	 *
	 * @param array $fields Column => value map.
	 * @return string[] Ordered format specifiers.
	 */
	private static function formats_for( array $fields ) {
		$int_cols = array( 'company_id', 'lead_score', 'star', 'owner_id' );
		$formats  = array();

		foreach ( array_keys( $fields ) as $key ) {
			$formats[] = in_array( $key, $int_cols, true ) ? '%d' : '%s';
		}

		return $formats;
	}

	/**
	 * Whether a contact has at least one identifier: email, company, website
	 * or LinkedIn URL.
	 *
	 * @since 1.1.0
	 *
	 * @param array $fields Column map with email, company_id, website, linkedin.
	 * @return bool
	 */
	private static function has_identity( array $fields ) {
		return '' !== (string) $fields['email']
			|| (int) $fields['company_id'] > 0
			|| '' !== (string) $fields['website']
			|| '' !== (string) $fields['linkedin'];
	}

	/**
	 * Error for a contact without any identifier.
	 *
	 * @since 1.1.0
	 *
	 * @return WP_Error
	 */
	private static function identity_error() {
		return new WP_Error( 'rayetun_crm_identity_required', __( 'Add at least an email, company, website or LinkedIn URL.', 'rayetun-crm' ), array( 'status' => 400 ) );
	}

	/**
	 * Error for an email that belongs to another contact. Carries that
	 * contact's ID and name so the UI can offer to open or merge it.
	 *
	 * @since 1.1.0
	 *
	 * @param int $existing_id ID of the contact that has the email.
	 * @return WP_Error
	 */
	private static function duplicate_email_error( $existing_id ) {
		$existing = self::get( $existing_id );

		return new WP_Error(
			'rayetun_crm_duplicate_email',
			sprintf(
				/* translators: %s: name of the contact that already has the email. */
				__( 'This email already belongs to %s.', 'rayetun-crm' ),
				$existing ? $existing['full_name'] : __( 'another contact', 'rayetun-crm' )
			),
			array(
				'status'        => 409,
				'existing_id'   => (int) $existing_id,
				'existing_name' => $existing ? $existing['full_name'] : '',
			)
		);
	}

	/**
	 * Returns an error when an email was typed but is not valid.
	 *
	 * sanitize_email() turns an invalid address into '', which would
	 * otherwise silently save the contact without it.
	 *
	 * @since 1.1.0
	 *
	 * @param array  $data  Raw input.
	 * @param string $clean Sanitised email.
	 * @return WP_Error|null
	 */
	private static function invalid_email_error( array $data, $clean ) {
		$raw = isset( $data['email'] ) ? trim( (string) wp_unslash( $data['email'] ) ) : '';

		if ( '' !== $raw && ! is_email( $clean ) ) {
			return new WP_Error( 'rayetun_crm_invalid_email', __( 'That email address is not valid.', 'rayetun-crm' ), array( 'status' => 400 ) );
		}

		return null;
	}

	/**
	 * Finds or creates a company by name, returning its ID.
	 *
	 * @since 1.0.0
	 *
	 * @param string $name Company name.
	 * @return int Company ID (0 when name is empty).
	 */
	private static function resolve_company( $name ) {
		global $wpdb;

		if ( '' === $name ) {
			return 0;
		}

		$table = Rayetun_CRM_DB::table( 'companies' );
		$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE name = %s', $table, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $id ) {
			return $id;
		}

		$wpdb->insert( $table, array( 'name' => $name, 'created' => current_time( 'mysql' ) ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		return (int) $wpdb->insert_id;
	}

	/**
	 * Replaces a contact's tags, creating tag rows as needed.
	 *
	 * Only the difference is written, so tags the contact already has keep
	 * their link. Returns what changed; the caller fires the tag hooks once
	 * its own contact hook has run.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Writes only the difference and returns it.
	 *
	 * @param int      $contact_id Contact ID.
	 * @param string[] $tag_names  Tag names.
	 * @return array{added:array<int,string>,removed:array<int,string>} Tag names keyed by tag ID.
	 */
	private static function set_tags( $contact_id, array $tag_names ) {
		global $wpdb;

		$rel_table = Rayetun_CRM_DB::table( 'contact_tags' );
		$current   = wp_list_pluck( self::get_tags( $contact_id ), 'name', 'id' );
		$wanted    = array();

		foreach ( $tag_names as $name ) {
			$tag = self::tag_for_name( $name, true );
			if ( $tag ) {
				$wanted[ $tag['id'] ] = $tag['name'];
			}
		}

		$removed = array_diff_key( $current, $wanted );
		$added   = array_diff_key( $wanted, $current );

		foreach ( array_keys( $removed ) as $tag_id ) {
			$wpdb->delete( $rel_table, array( 'contact_id' => (int) $contact_id, 'tag_id' => (int) $tag_id ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		foreach ( array_keys( $added ) as $tag_id ) {
			$wpdb->insert( $rel_table, array( 'contact_id' => (int) $contact_id, 'tag_id' => (int) $tag_id ), array( '%d', '%d' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		}

		return array(
			'added'   => $added,
			'removed' => $removed,
		);
	}

	/**
	 * Adds tags to a contact without removing existing ones.
	 *
	 * Fires `rayetun_crm_tag_added` for each tag the contact didn't have.
	 *
	 * @since 1.0.0
	 * @since 1.1.0 Fires `rayetun_crm_tag_added` and returns the added names.
	 *
	 * @param int      $contact_id Contact ID.
	 * @param string[] $tag_names  Tag names to add.
	 * @return string[] Names of the tags that were added.
	 */
	public static function add_tags( $contact_id, array $tag_names ) {
		global $wpdb;

		$contact_id = (int) $contact_id;
		$rel_table  = Rayetun_CRM_DB::table( 'contact_tags' );
		$current    = wp_list_pluck( self::get_tags( $contact_id ), 'name', 'id' );
		$added      = array();

		foreach ( $tag_names as $name ) {
			$tag = self::tag_for_name( $name, true );
			if ( ! $tag || isset( $current[ $tag['id'] ] ) || isset( $added[ $tag['id'] ] ) ) {
				continue;
			}

			if ( false !== $wpdb->insert( $rel_table, array( 'contact_id' => $contact_id, 'tag_id' => $tag['id'] ), array( '%d', '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$added[ $tag['id'] ] = $tag['name'];
			}
		}

		self::fire_tag_hooks( $contact_id, $added, array() );

		return array_values( $added );
	}

	/**
	 * Removes tags from a contact.
	 *
	 * Tags the contact doesn't have, or that don't exist, are ignored. The
	 * tags themselves are kept for other contacts. Fires
	 * `rayetun_crm_tag_removed` for each tag that was removed.
	 *
	 * @since 1.1.0
	 *
	 * @param int      $contact_id Contact ID.
	 * @param string[] $tag_names  Tag names to remove (matched by slug, so case doesn't matter).
	 * @return string[] Names of the tags that were removed.
	 */
	public static function remove_tags( $contact_id, array $tag_names ) {
		global $wpdb;

		$contact_id = (int) $contact_id;
		$rel_table  = Rayetun_CRM_DB::table( 'contact_tags' );
		$current    = wp_list_pluck( self::get_tags( $contact_id ), 'name', 'id' );
		$removed    = array();

		foreach ( $tag_names as $name ) {
			$tag = self::tag_for_name( $name, false );
			if ( ! $tag || ! isset( $current[ $tag['id'] ] ) || isset( $removed[ $tag['id'] ] ) ) {
				continue;
			}

			if ( $wpdb->delete( $rel_table, array( 'contact_id' => $contact_id, 'tag_id' => $tag['id'] ), array( '%d', '%d' ) ) ) { // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$removed[ $tag['id'] ] = $tag['name'];
			}
		}

		self::fire_tag_hooks( $contact_id, array(), $removed );

		return array_values( $removed );
	}

	/**
	 * Finds a tag by name (matched on its slug), optionally creating it.
	 *
	 * @since 1.1.0
	 *
	 * @param string $name   Tag name as typed.
	 * @param bool   $create Create the tag when it doesn't exist.
	 * @return array{id:int,name:string}|null The tag with its stored name, or null.
	 */
	private static function tag_for_name( $name, $create ) {
		global $wpdb;

		$name = sanitize_text_field( wp_unslash( (string) $name ) );
		$slug = sanitize_title( $name );
		if ( '' === $name || '' === $slug ) {
			return null;
		}

		$table = Rayetun_CRM_DB::table( 'tags' );
		$row   = $wpdb->get_row( $wpdb->prepare( 'SELECT id, name FROM %i WHERE slug = %s', $table, $slug ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $row ) {
			return array(
				'id'   => (int) $row->id,
				'name' => $row->name,
			);
		}

		if ( ! $create ) {
			return null;
		}

		$wpdb->insert( $table, array( 'name' => $name, 'slug' => $slug ), array( '%s', '%s' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		$id = (int) $wpdb->insert_id;

		return $id ? array(
			'id'   => $id,
			'name' => $name,
		) : null;
	}

	/**
	 * Fires the tag hooks for a contact's tag changes.
	 *
	 * @since 1.1.0
	 *
	 * @param int               $contact_id Contact ID.
	 * @param array<int,string> $added      Added tag names keyed by tag ID.
	 * @param array<int,string> $removed    Removed tag names keyed by tag ID.
	 * @return void
	 */
	private static function fire_tag_hooks( $contact_id, array $added, array $removed ) {
		foreach ( $removed as $tag_id => $tag_name ) {
			/**
			 * Fires after a tag is removed from a contact.
			 *
			 * Not fired when a contact is deleted or merged.
			 *
			 * @since 1.1.0
			 *
			 * @param int    $contact_id Contact ID.
			 * @param string $tag_name   Tag name.
			 * @param int    $tag_id     Tag ID.
			 */
			do_action( 'rayetun_crm_tag_removed', (int) $contact_id, $tag_name, (int) $tag_id );
		}

		foreach ( $added as $tag_id => $tag_name ) {
			/**
			 * Fires after a tag is added to a contact.
			 *
			 * Fires only for a tag the contact didn't already have: from the
			 * contact form, a bulk "Add tag", an import, lead capture,
			 * WooCommerce or `Rayetun_CRM_Contacts::add_tags()`. Not fired
			 * when tags move to the kept contact in a merge.
			 *
			 * @since 1.1.0
			 *
			 * @param int    $contact_id Contact ID.
			 * @param string $tag_name   Tag name, as stored.
			 * @param int    $tag_id     Tag ID.
			 */
			do_action( 'rayetun_crm_tag_added', (int) $contact_id, $tag_name, (int) $tag_id );
		}
	}

	/**
	 * Returns a contact's tags as id/name pairs.
	 *
	 * @since 1.0.0
	 *
	 * @param int $contact_id Contact ID.
	 * @return array[] List of array{ id:int, name:string }.
	 */
	private static function get_tags( $contact_id ) {
		global $wpdb;

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			'SELECT t.id, t.name FROM %i t INNER JOIN %i ct ON ct.tag_id = t.id WHERE ct.contact_id = %d ORDER BY t.name ASC',
			Rayetun_CRM_DB::table( 'tags' ),
			Rayetun_CRM_DB::table( 'contact_tags' ),
			(int) $contact_id
		) );

		$out = array();
		foreach ( (array) $rows as $row ) {
			$out[] = array(
				'id'   => (int) $row->id,
				'name' => $row->name,
			);
		}

		return $out;
	}

	/**
	 * Returns a company's name by ID (empty string when none).
	 *
	 * @since 1.0.0
	 *
	 * @param int $company_id Company ID.
	 * @return string
	 */
	private static function company_name( $company_id ) {
		global $wpdb;

		if ( ! $company_id ) {
			return '';
		}

		return (string) $wpdb->get_var( $wpdb->prepare( 'SELECT name FROM %i WHERE id = %d', Rayetun_CRM_DB::table( 'companies' ), $company_id ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * The name shown for a contact: their name, else the first of email,
	 * company, website domain or LinkedIn URL that is set.
	 *
	 * @since 1.1.0
	 *
	 * @param object $row      Raw contact row.
	 * @param string $email    Email ('' when none).
	 * @param string $company  Company name.
	 * @param string $linkedin LinkedIn URL.
	 * @return string
	 */
	private static function display_name( $row, $email, $company, $linkedin ) {
		$name = trim( $row->first_name . ' ' . $row->last_name );

		foreach ( array( $name, $email, $company, self::normalize_domain( $row->website ), $linkedin ) as $candidate ) {
			if ( '' !== $candidate ) {
				return $candidate;
			}
		}

		/* translators: %d: contact ID. */
		return sprintf( __( 'Contact #%d', 'rayetun-crm' ), (int) $row->id );
	}

	/**
	 * Shapes a raw DB row into the REST representation.
	 *
	 * @since 1.0.0
	 *
	 * @param object $row Raw contact row.
	 * @return array
	 */
	private static function format( $row ) {
		$company  = self::company_name( (int) $row->company_id );
		$email    = (string) $row->email;
		$linkedin = isset( $row->linkedin ) ? (string) $row->linkedin : '';

		return array(
			'id'             => (int) $row->id,
			'email'          => $email,
			'first_name'     => $row->first_name,
			'last_name'      => $row->last_name,
			'full_name'      => self::display_name( $row, $email, $company, $linkedin ),
			'phone'          => $row->phone,
			'company_id'     => (int) $row->company_id,
			'company'        => $company,
			'website'        => $row->website,
			'linkedin'       => $linkedin,
			'status'         => $row->status,
			'source'         => $row->source,
			'lead_score'     => (int) $row->lead_score,
			'heat'           => Rayetun_CRM_Scoring::heat( (int) $row->lead_score ),
			'star'           => (bool) $row->star,
			'email_status'   => isset( $row->email_status ) && $row->email_status ? $row->email_status : 'subscribed',
			'tags'           => self::get_tags( $row->id ),
			'custom'         => Rayetun_CRM_Custom_Fields::get_values( (int) $row->id ),
			'created'        => $row->created,
			'updated'        => $row->updated,
			'last_activity'  => $row->last_activity,
			'last_contacted' => isset( $row->last_contacted ) ? $row->last_contacted : null,
			'last_reply'     => isset( $row->last_reply ) ? $row->last_reply : null,
		);
	}
}
