<?php
/**
 * Demo data for testing RayEtun CRM releases (dev only, never shipped).
 *
 * Seeds a realistic agency-outreach dataset through the plugin's own model
 * classes, so seeding also exercises the create paths. Direct SQL is used
 * only to backdate rows, write the outreach stages (there is no stage API
 * in the model) and clean up on reset.
 *
 * Usage (WP-CLI, from the plugin directory):
 *   wp eval-file bin/seed-demo.php          Seed the data.
 *   wp eval-file bin/seed-demo.php reset    Remove everything the seed created.
 *   wp eval-file bin/seed-demo.php counts   Print the counts of demo rows.
 *
 * Safety:
 * - Refuses to run unless wp_get_environment_type() is 'local' or 'development'.
 * - Uses only reserved domains (*.test), so no address is ever deliverable.
 * - Every demo contact is tagged `demo`; created IDs are stored in the
 *   `rayetun_crm_demo_seed` option, so reset removes only seeded data.
 *
 * Excluded from the distributed plugin via .distignore (/bin).
 *
 * @package RayEtun_CRM
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery, WordPress.DB.PreparedSQL.InterpolatedNotPrepared

if ( ! defined( 'WP_CLI' ) || ! WP_CLI ) {
	return;
}

if ( ! in_array( wp_get_environment_type(), array( 'local', 'development' ), true ) ) {
	WP_CLI::error( 'Refusing to run: the demo seed only runs on local or development sites (WP_ENVIRONMENT_TYPE).' );
}

if ( ! class_exists( 'Rayetun_CRM_Contacts' ) ) {
	WP_CLI::error( 'RayEtun CRM is not active on this site. Activate it first: wp plugin activate rayetun-crm' );
}

if ( ! defined( 'RTCRM_DEMO_OPTION' ) ) {
	define( 'RTCRM_DEMO_OPTION', 'rayetun_crm_demo_seed' );
	define( 'RTCRM_DEMO_TAG', 'demo' );
}

$rtcrm_demo_mode = isset( $args[0] ) ? $args[0] : 'seed';

// Run as the first administrator so owner/assigned user IDs are realistic.
$rtcrm_demo_admins = get_users( array( 'role' => 'administrator', 'number' => 1, 'orderby' => 'ID' ) );
if ( $rtcrm_demo_admins ) {
	wp_set_current_user( $rtcrm_demo_admins[0]->ID );
}

/**
 * Returns a local wall-clock datetime N days (and hours) ago.
 *
 * @param float $days Days ago (negative = in the future).
 * @return string MySQL datetime.
 */
function rtcrm_demo_ago( $days ) {
	return gmdate( 'Y-m-d H:i:s', (int) ( current_time( 'timestamp' ) - $days * DAY_IN_SECONDS ) ); // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
}

/**
 * Builds an IN (...) placeholder list.
 *
 * @param array $ids Integer IDs.
 * @return string
 */
function rtcrm_demo_in( array $ids ) {
	return implode( ',', array_fill( 0, count( $ids ), '%d' ) );
}

/**
 * Collects all contact IDs that belong to the demo: recorded IDs plus any
 * contact carrying the `demo` tag (covers rows added later, e.g. by import).
 *
 * @param array $state Seed state.
 * @return int[]
 */
function rtcrm_demo_contact_ids( array $state ) {
	global $wpdb;

	$ids    = isset( $state['contacts'] ) ? array_map( 'intval', $state['contacts'] ) : array();
	$tag_id = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE slug = %s', Rayetun_CRM_DB::table( 'tags' ), RTCRM_DEMO_TAG ) );

	if ( $tag_id ) {
		$tagged = $wpdb->get_col( $wpdb->prepare( 'SELECT contact_id FROM %i WHERE tag_id = %d', Rayetun_CRM_DB::table( 'contact_tags' ), $tag_id ) );
		$ids    = array_merge( $ids, array_map( 'intval', $tagged ) );
	}

	return array_values( array_unique( array_filter( $ids ) ) );
}

/**
 * Prints and returns row counts for the demo dataset.
 *
 * @param array $state Seed state.
 * @return array<string,int>
 */
function rtcrm_demo_counts( array $state ) {
	global $wpdb;

	$cids = rtcrm_demo_contact_ids( $state );
	$did  = isset( $state['pipeline_id'] ) ? (int) $state['pipeline_id'] : 0;

	$counts = array(
		'contacts'      => count( $cids ),
		'deals'         => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE pipeline_id = %d', Rayetun_CRM_DB::table( 'deals' ), $did ) ),
		'stages'        => (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE pipeline_id = %d', Rayetun_CRM_DB::table( 'stages' ), $did ) ),
		'tasks'         => 0,
		'activities'    => 0,
		'custom_values' => 0,
		'tag_links'     => 0,
	);

	if ( $cids ) {
		$in                      = rtcrm_demo_in( $cids );
		$counts['tasks']         = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id IN ($in)", array_merge( array( Rayetun_CRM_DB::table( 'tasks' ) ), $cids ) ) );
		$counts['activities']    = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id IN ($in)", array_merge( array( Rayetun_CRM_DB::table( 'activities' ) ), $cids ) ) );
		$counts['custom_values'] = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i v INNER JOIN %i f ON f.id = v.field_id WHERE f.entity = 'contact' AND v.entity_id IN ($in)", array_merge( array( Rayetun_CRM_DB::table( 'custom_field_values' ), Rayetun_CRM_DB::table( 'custom_fields' ) ), $cids ) ) );
		$counts['tag_links']     = (int) $wpdb->get_var( $wpdb->prepare( "SELECT COUNT(*) FROM %i WHERE contact_id IN ($in)", array_merge( array( Rayetun_CRM_DB::table( 'contact_tags' ) ), $cids ) ) );
	}

	foreach ( $counts as $k => $v ) {
		WP_CLI::log( sprintf( '  %-14s %d', $k, $v ) );
	}

	return $counts;
}

/**
 * Removes everything the seed created.
 *
 * Contacts::delete() and Deals::delete() leave related rows behind in 1.0.0
 * (activities, tasks, custom values, ...), so the cleanup is done here.
 *
 * @param array $state Seed state.
 * @return void
 */
function rtcrm_demo_reset( array $state ) {
	global $wpdb;

	$t    = array( 'Rayetun_CRM_DB', 'table' );
	$cids = rtcrm_demo_contact_ids( $state );
	$pid  = isset( $state['pipeline_id'] ) ? (int) $state['pipeline_id'] : 0;
	$dids = $pid ? array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i WHERE pipeline_id = %d', call_user_func( $t, 'deals' ), $pid ) ) ) : array();

	if ( $dids ) {
		$in = rtcrm_demo_in( $dids );
		foreach ( array( 'tasks', 'activities', 'deal_contacts' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE deal_id IN ($in)", array_merge( array( call_user_func( $t, $table ) ), $dids ) ) );
		}
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in)", array_merge( array( call_user_func( $t, 'deals' ) ), $dids ) ) );
	}

	if ( $pid ) {
		$wpdb->delete( call_user_func( $t, 'stages' ), array( 'pipeline_id' => $pid ), array( '%d' ) );
		$wpdb->delete( call_user_func( $t, 'pipelines' ), array( 'id' => $pid ), array( '%d' ) );
	}

	$company_ids = array();
	if ( $cids ) {
		$in          = rtcrm_demo_in( $cids );
		$company_ids = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( "SELECT DISTINCT company_id FROM %i WHERE id IN ($in) AND company_id > 0", array_merge( array( call_user_func( $t, 'contacts' ) ), $cids ) ) ) );

		foreach ( array( 'tasks', 'activities', 'deal_contacts', 'contact_tags', 'email_log', 'score_events' ) as $table ) {
			$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE contact_id IN ($in)", array_merge( array( call_user_func( $t, $table ) ), $cids ) ) );
		}
		// custom_field_values has no entity column: only remove values of contact fields.
		$wpdb->query( $wpdb->prepare( "DELETE v FROM %i v INNER JOIN %i f ON f.id = v.field_id WHERE f.entity = 'contact' AND v.entity_id IN ($in)", array_merge( array( call_user_func( $t, 'custom_field_values' ), call_user_func( $t, 'custom_fields' ) ), $cids ) ) );
		$wpdb->query( $wpdb->prepare( "DELETE FROM %i WHERE id IN ($in)", array_merge( array( call_user_func( $t, 'contacts' ) ), $cids ) ) );
	}

	// Companies, tags and custom fields: remove only the ones the seed created and nothing else uses.
	foreach ( array_unique( array_merge( $company_ids, isset( $state['companies'] ) ? $state['companies'] : array() ) ) as $co ) {
		$used = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE company_id = %d', call_user_func( $t, 'contacts' ), $co ) );
		if ( ! $used && in_array( $co, isset( $state['companies'] ) ? $state['companies'] : array(), true ) ) {
			$wpdb->delete( call_user_func( $t, 'companies' ), array( 'id' => $co ), array( '%d' ) );
		}
	}

	foreach ( isset( $state['tags'] ) ? $state['tags'] : array() as $tag_id ) {
		$used = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT COUNT(*) FROM %i WHERE tag_id = %d', call_user_func( $t, 'contact_tags' ), $tag_id ) );
		if ( ! $used ) {
			$wpdb->delete( call_user_func( $t, 'tags' ), array( 'id' => (int) $tag_id ), array( '%d' ) );
		}
	}

	foreach ( isset( $state['fields'] ) ? $state['fields'] : array() as $field_id ) {
		$wpdb->delete( call_user_func( $t, 'custom_field_values' ), array( 'field_id' => (int) $field_id ), array( '%d' ) );
		$wpdb->delete( call_user_func( $t, 'custom_fields' ), array( 'id' => (int) $field_id ), array( '%d' ) );
	}

	delete_option( RTCRM_DEMO_OPTION );

	WP_CLI::success( sprintf( 'Demo data removed: %d contacts, %d deals, pipeline #%d.', count( $cids ), count( $dids ), $pid ) );
}

/**
 * Returns the custom field key for a label, creating the field if needed.
 *
 * @param string $label   Field label.
 * @param string $type    Field type.
 * @param array  $options Select options.
 * @param array  $state   Seed state (records created field IDs).
 * @return string Field key.
 */
function rtcrm_demo_field( $label, $type, array $options, array &$state ) {
	foreach ( Rayetun_CRM_Custom_Fields::definitions( 'contact' ) as $def ) {
		if ( strtolower( $def['label'] ) === strtolower( $label ) ) {
			return $def['field_key'];
		}
	}

	$id = Rayetun_CRM_Custom_Fields::create_field(
		array(
			'label'   => $label,
			'type'    => $type,
			'options' => $options,
			'entity'  => 'contact',
		)
	);

	if ( is_wp_error( $id ) ) {
		WP_CLI::error( 'Could not create field ' . $label . ': ' . $id->get_error_message() );
	}

	$state['fields'][] = (int) $id;
	$def               = Rayetun_CRM_Custom_Fields::get_definition( $id );

	return $def['field_key'];
}

/**
 * Seeds the phase 1 dataset (works on 1.0.0: every contact has an email).
 *
 * @return void
 */
function rtcrm_demo_seed() {
	global $wpdb;

	if ( get_option( RTCRM_DEMO_OPTION ) ) {
		WP_CLI::error( 'Demo data is already seeded. Run `wp eval-file bin/seed-demo.php reset` first.' );
	}

	$state = array(
		'seeded_at'      => current_time( 'mysql' ),
		'plugin_version' => defined( 'RAYETUN_CRM_VERSION' ) ? RAYETUN_CRM_VERSION : '',
		'db_version'     => get_option( 'rayetun_crm_db_version' ),
		'contacts'       => array(),
		'deals'          => array(),
		'tasks'          => array(),
		'fields'         => array(),
		'tags'           => array(),
		'companies'      => array(),
		'pipeline_id'    => 0,
	);

	// Save state early so a failed run can still be reset.
	update_option( RTCRM_DEMO_OPTION, $state, false );

	// Tags that exist before seeding are not ours to delete on reset.
	$tags_before      = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', Rayetun_CRM_DB::table( 'tags' ) ) ) );
	$companies_before = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', Rayetun_CRM_DB::table( 'companies' ) ) ) );

	// 1. Custom fields.
	$angles = array( 'GEO / AI search', 'Site speed', 'Design refresh', 'Conversion', 'Care plan' );
	$f      = array(
		'tier'     => rtcrm_demo_field( 'Tier', 'select', array( 'A', 'B' ), $state ),
		'angle'    => rtcrm_demo_field( 'Angle', 'select', $angles, $state ),
		'hook'     => rtcrm_demo_field( 'Personal hook', 'text', array(), $state ),
		'channel'  => rtcrm_demo_field( 'Channel', 'select', array( 'Email', 'LinkedIn', 'Contact form' ), $state ),
		'location' => rtcrm_demo_field( 'Location', 'text', array(), $state ),
		'priority' => rtcrm_demo_field( 'Priority', 'number', array(), $state ),
	);
	update_option( RTCRM_DEMO_OPTION, $state, false );

	// 2. Pipeline with the real outreach stages (replaces the default stage set).
	$pipeline_id = Rayetun_CRM_Pipelines::create( 'Agency outreach' );
	if ( is_wp_error( $pipeline_id ) ) {
		WP_CLI::error( 'Could not create pipeline: ' . $pipeline_id->get_error_message() );
	}
	$state['pipeline_id'] = (int) $pipeline_id;
	update_option( RTCRM_DEMO_OPTION, $state, false );

	$stage_table = Rayetun_CRM_DB::table( 'stages' );
	$wpdb->delete( $stage_table, array( 'pipeline_id' => $pipeline_id ), array( '%d' ) );

	$stage_defs = array(
		// key => array( name, color, is_won, is_lost, probability ).
		'research' => array( 'To research', '#94a3b8', 0, 0, 5 ),
		'ready'    => array( 'Ready to send', '#64748b', 0, 0, 10 ),
		'sent'     => array( 'Sent', '#3b82f6', 0, 0, 15 ),
		'fu1'      => array( 'Follow-up 1', '#6366f1', 0, 0, 15 ),
		'fu2'      => array( 'Follow-up 2', '#8b5cf6', 0, 0, 15 ),
		'replied'  => array( 'Replied', '#06b6d4', 0, 0, 30 ),
		'call'     => array( 'Call booked', '#f59e0b', 0, 0, 50 ),
		'trial'    => array( 'Trial task', '#f97316', 0, 0, 70 ),
		'won'      => array( 'Won', '#22c55e', 1, 0, 100 ),
		'lost'     => array( 'Lost', '#ef4444', 0, 1, 0 ),
	);

	$stage_ids = array();
	$sort      = 0;
	foreach ( $stage_defs as $key => $def ) {
		$wpdb->insert(
			$stage_table,
			array(
				'pipeline_id' => $pipeline_id,
				'name'        => $def[0],
				'color'       => $def[1],
				'sort'        => $sort++,
				'is_won'      => $def[2],
				'is_lost'     => $def[3],
			),
			array( '%d', '%s', '%s', '%d', '%d', '%d' )
		);
		$stage_ids[ $key ] = (int) $wpdb->insert_id;
	}

	// 3. Agencies: name, first, last, domain, location, tier.
	$agencies = array(
		array( 'Northwind Studio', 'Maya', 'Patel', 'northwind-studio.test', 'London, UK', 'A' ),
		array( 'Bright Harbor Digital', 'Liam', 'OConnor', 'brightharbor.test', 'Dublin, IE', 'B' ),
		array( 'Pixel & Pine', 'Sofia', 'Rossi', 'pixelandpine.test', 'Milan, IT', 'A' ),
		array( 'Copperleaf Creative', 'Ethan', 'Brooks', 'copperleaf.test', 'Austin, US', 'B' ),
		array( 'Bluefjord Media', 'Ingrid', 'Larsen', 'bluefjord.test', 'Oslo, NO', 'B' ),
		array( 'Saltwater Web Co', 'Noah', 'Williams', 'saltwaterweb.test', 'Sydney, AU', 'A' ),
		array( 'Kestrel Digital', 'Amara', 'Okafor', 'kestreldigital.test', 'Lagos, NG', 'B' ),
		array( 'Juniper Lane Agency', 'Chloe', 'Martin', 'juniperlane.test', 'Toronto, CA', 'A' ),
		array( 'Redbrick Interactive', 'Oliver', 'Hughes', 'redbrick-interactive.test', 'Manchester, UK', 'B' ),
		array( 'Tidewater Labs', 'Hannah', 'Schmidt', 'tidewaterlabs.test', 'Berlin, DE', 'A' ),
		array( 'Lumen & Co', 'Lucas', 'Dubois', 'lumenco.test', 'Paris, FR', 'B' ),
		array( 'Orchard Pixel', 'Emma', 'Johansson', 'orchardpixel.test', 'Stockholm, SE', 'A' ),
		array( 'Granite Peak Web', 'Jacob', 'Miller', 'granitepeak.test', 'Denver, US', 'B' ),
		array( 'Marigold Studio', 'Priya', 'Sharma', 'marigoldstudio.test', 'Bengaluru, IN', 'A' ),
		array( 'Fernhill Digital', 'Isla', 'Campbell', 'fernhill.test', 'Edinburgh, UK', 'B' ),
		array( 'Westwind Creative', 'Mateo', 'Garcia', 'westwindcreative.test', 'Madrid, ES', 'A' ),
		array( 'Silverline Agency', 'Zoe', 'Anderson', 'silverline-agency.test', 'Auckland, NZ', 'B' ),
		array( 'Oakmoss Media', 'Daniel', 'Kim', 'oakmoss.test', 'Vancouver, CA', 'A' ),
		array( 'Harborlight Web', 'Grace', 'Taylor', 'harborlight.test', 'Bristol, UK', 'B' ),
		array( 'Quartz & Quill', 'Felix', 'Wagner', 'quartzquill.test', 'Vienna, AT', 'A' ),
		array( 'Brightpath Studio', 'Aisha', 'Rahman', 'brightpath.test', 'Dubai, AE', 'A' ),
		array( 'Cobalt Canvas', 'Ryan', 'Murphy', 'cobaltcanvas.test', 'Boston, US', 'B' ),
		array( 'Evergreen Pixel', 'Lily', 'Chen', 'evergreenpixel.test', 'Singapore, SG', 'A' ),
		array( 'Summit Forge Digital', 'Ben', 'Carter', 'summitforge.test', 'Leeds, UK', 'B' ),
		array( 'Driftwood Agency', 'Mia', 'Svensson', 'driftwood-agency.test', 'Gothenburg, SE', 'A' ),
		array( 'Lanternfish Web', 'Arjun', 'Mehta', 'lanternfish.test', 'Mumbai, IN', 'B' ),
		array( 'Wildflower Digital', 'Ella', 'Fischer', 'wildflowerdigital.test', 'Munich, DE', 'A' ),
		array( 'Ironbark Creative', 'Jack', 'Thompson', 'ironbark.test', 'Melbourne, AU', 'B' ),
		array( 'Seabright Studio', 'Nora', 'Byrne', 'seabright.test', 'Cork, IE', 'A' ),
		array( 'Polestar Interactive', 'Erik', 'Nilsen', 'polestar-interactive.test', 'Bergen, NO', 'B' ),
	);

	// Stage per agency (index-aligned): a realistic funnel shape.
	$plan = array_merge(
		array_fill( 0, 6, 'research' ),
		array_fill( 0, 4, 'ready' ),
		array_fill( 0, 6, 'sent' ),
		array_fill( 0, 3, 'fu1' ),
		array_fill( 0, 2, 'fu2' ),
		array_fill( 0, 2, 'replied' ),
		array_fill( 0, 2, 'call' ),
		array( 'trial', 'won' ),
		array_fill( 0, 3, 'lost' )
	);

	// Days ago the first message was sent, for agencies past "Ready to send".
	// Sent: 2..6 days, so follow-ups land overdue, today and in the future.
	$sent_days = array( 'sent' => array( 2, 3, 4, 4, 5, 6 ), 'fu1' => array( 7, 8, 9 ), 'fu2' => array( 12, 13 ), 'replied' => array( 6, 9 ), 'call' => array( 10, 14 ), 'trial' => array( 16 ), 'won' => array( 24 ), 'lost' => array( 15, 18, 21 ) );
	$counter   = array();

	$hooks = array(
		'Launched a rebrand last month; new site still loads slowly.',
		'Founder posted about AI search traffic dropping.',
		'Portfolio shows mostly WordPress builds.',
		'Hiring a second developer, so likely capacity-bound.',
		'Won a regional web award this year.',
		'Blog has not been updated since spring.',
	);

	$tag_ids_seen = array();

	foreach ( $agencies as $i => $a ) {
		list( $company, $first, $last, $domain, $location, $tier ) = $a;

		$stage   = $plan[ $i ];
		$angle   = $angles[ $i % count( $angles ) ];
		$channel = ( 0 === $i % 4 ) ? 'LinkedIn' : ( ( 7 === $i ) ? 'Contact form' : 'Email' );

		$counter[ $stage ] = isset( $counter[ $stage ] ) ? $counter[ $stage ] + 1 : 0;
		$sent_ago          = isset( $sent_days[ $stage ] ) ? $sent_days[ $stage ][ $counter[ $stage ] ] : 0;
		$created_ago       = $sent_ago ? $sent_ago + 2 : ( 'research' === $stage ? 1 + ( $i % 3 ) : 3 + ( $i % 2 ) );

		$status = 'lead';
		$score  = 5;
		if ( in_array( $stage, array( 'replied', 'call', 'trial' ), true ) ) {
			$status = 'prospect';
			$score  = 'replied' === $stage ? 45 : ( 'call' === $stage ? 60 : 70 );
		} elseif ( 'won' === $stage ) {
			$status = 'client';
			$score  = 85;
		} elseif ( 'lost' === $stage ) {
			$status = 'inactive';
			$score  = 0;
		}

		$contact_id = Rayetun_CRM_Contacts::create(
			array(
				'email'      => strtolower( $first ) . '@' . $domain,
				'first_name' => $first,
				'last_name'  => $last,
				'company'    => $company,
				'website'    => 'https://' . $domain,
				'status'     => $status,
				'source'     => 'Outbound: agency batch 1',
				'lead_score' => $score,
				'tags'       => array( RTCRM_DEMO_TAG, 'batch-1', 'tier-' . strtolower( $tier ) ),
				'custom'     => array(
					$f['tier']     => $tier,
					$f['angle']    => $angle,
					$f['hook']     => $hooks[ $i % count( $hooks ) ],
					$f['channel']  => $channel,
					$f['location'] => $location,
					$f['priority'] => 'A' === $tier ? 1 : 2,
				),
			)
		);

		if ( is_wp_error( $contact_id ) ) {
			WP_CLI::warning( $company . ': ' . $contact_id->get_error_message() );
			continue;
		}

		$state['contacts'][] = (int) $contact_id;

		// Backdate the contact and its "created" activity.
		$created = rtcrm_demo_ago( $created_ago );
		$wpdb->update( Rayetun_CRM_DB::table( 'contacts' ), array( 'created' => $created, 'updated' => $created, 'last_activity' => $created ), array( 'id' => $contact_id ) );
		$wpdb->update( Rayetun_CRM_DB::table( 'activities' ), array( 'created' => $created ), array( 'contact_id' => $contact_id ) );

		// Deal in the planned stage.
		$value   = 'won' === $stage ? 1500 : 150;
		$deal_id = Rayetun_CRM_Deals::create(
			array(
				'title'       => $company,
				'pipeline_id' => $pipeline_id,
				'stage_id'    => $stage_ids[ $stage ],
				'value'       => $value,
				'currency'    => 'USD',
				'probability' => $stage_defs[ $stage ][4],
				'close_date'  => in_array( $stage, array( 'call', 'trial' ), true ) ? gmdate( 'Y-m-d', strtotime( '+14 days' ) ) : '',
				'contact_ids' => array( $contact_id ),
			)
		);

		if ( is_wp_error( $deal_id ) ) {
			WP_CLI::warning( $company . ' deal: ' . $deal_id->get_error_message() );
		} else {
			$state['deals'][] = (int) $deal_id;

			// Days ago the deal entered its current stage, matching the timeline note that moved it.
			$entered = array(
				'sent'    => $sent_ago,
				'fu1'     => $sent_ago - 4,
				'fu2'     => $sent_ago - 10,
				'replied' => $sent_ago - 3,
				'call'    => $sent_ago - 5,
				'trial'   => $sent_ago - 8,
				'won'     => 3,
				'lost'    => $sent_ago - 6,
			);
			$stage_since = isset( $entered[ $stage ] ) ? rtcrm_demo_ago( max( 1, $entered[ $stage ] ) ) : $created;
			$wpdb->update( Rayetun_CRM_DB::table( 'deals' ), array( 'created' => $created, 'stage_since' => $stage_since, 'updated' => $stage_since ), array( 'id' => $deal_id ) );
		}

		// Timeline notes: the 1.0.0 workaround for logging outreach done outside WordPress.
		$notes = array();
		if ( $sent_ago ) {
			$notes[] = array( $sent_ago, sprintf( 'Sent first message from Gmail (%s angle).', $angle ) );
		}
		if ( in_array( $stage, array( 'fu1', 'fu2' ), true ) ) {
			$notes[] = array( $sent_ago - 4, 'Follow-up 1 sent. No reply yet.' );
		}
		if ( 'fu2' === $stage ) {
			$notes[] = array( $sent_ago - 10 > 0 ? $sent_ago - 10 : 1, 'Follow-up 2 sent.' );
		}
		if ( in_array( $stage, array( 'replied', 'call', 'trial', 'won' ), true ) ) {
			$notes[] = array( max( 1, $sent_ago - 3 ), 'They replied: interested, asked about pricing and turnaround.' );
		}
		if ( in_array( $stage, array( 'call', 'trial', 'won' ), true ) ) {
			$notes[] = array( max( 1, $sent_ago - 5 ), 'Discovery call booked via Cal.com.' );
		}
		if ( in_array( $stage, array( 'trial', 'won' ), true ) ) {
			$notes[] = array( max( 1, $sent_ago - 8 ), 'Offered the $150 trial task. Accepted.' );
		}
		if ( 'won' === $stage ) {
			$notes[] = array( 3, 'Trial delivered. Signed a monthly retainer.' );
		}
		if ( 'lost' === $stage ) {
			$notes[] = array( max( 1, $sent_ago - 6 ), 0 === $counter['lost'] ? 'Replied: not a fit right now, maybe next quarter.' : 'No reply after two follow-ups. Closing.' );
		}

		foreach ( $notes as $n ) {
			$aid = Rayetun_CRM_Activities::add_note( $contact_id, $n[1] );
			if ( ! is_wp_error( $aid ) ) {
				$wpdb->update( Rayetun_CRM_DB::table( 'activities' ), array( 'created' => rtcrm_demo_ago( $n[0] ) ), array( 'id' => $aid ) );
			}
		}

		// Tasks.
		$tasks = array();
		if ( 'sent' === $stage ) {
			// Day-4 follow-up: overdue when sent more than 4 days ago, due today at 4.
			$tasks[] = array( 'follow_up', 'Follow up: ' . $company, 4 - $sent_ago, 'open', 'normal' );
		}
		if ( 'fu1' === $stage ) {
			$tasks[] = array( 'follow_up', 'Follow up: ' . $company, 4 - $sent_ago, 'complete', 'normal' );
			$tasks[] = array( 'follow_up', 'Follow-up 2: ' . $company, 10 - $sent_ago, 'open', 'normal' );
		}
		if ( 'fu2' === $stage ) {
			$tasks[] = array( 'follow_up', 'Follow up: ' . $company, 4 - $sent_ago, 'complete', 'normal' );
			$tasks[] = array( 'follow_up', 'Follow-up 2: ' . $company, 10 - $sent_ago, 'complete', 'normal' );
		}
		if ( 'replied' === $stage ) {
			$tasks[] = array( 'email', 'Send call link: ' . $company, 1, 'open', 'high' );
		}
		if ( 'call' === $stage ) {
			$tasks[] = array( 'meeting', 'Discovery call: ' . $company, 2 + $counter['call'], 'open', 'high' );
		}
		if ( 'trial' === $stage ) {
			$tasks[] = array( 'custom', 'Deliver trial task: ' . $company, 3, 'in_progress', 'high' );
		}

		foreach ( $tasks as $task ) {
			$tid = Rayetun_CRM_Tasks::create(
				array(
					'contact_id' => $contact_id,
					'deal_id'    => is_wp_error( $deal_id ) ? 0 : $deal_id,
					'type'       => $task[0],
					'title'      => $task[1],
					'due'        => gmdate( 'Y-m-d 10:00:00', (int) current_time( 'timestamp' ) + (int) round( $task[2] * DAY_IN_SECONDS ) ), // phpcs:ignore WordPress.DateTime.CurrentTimeTimestamp.Requested
					'status'     => $task[3],
					'priority'   => $task[4],
				)
			);
			if ( ! is_wp_error( $tid ) && $tid ) {
				$state['tasks'][] = (int) $tid;
			}
		}

		WP_CLI::log( sprintf( '  + %-24s %-14s %s', $company, $stage_defs[ $stage ][0], strtolower( $first ) . '@' . $domain ) );
	}

	// Record tags and companies the seed created (not ones that existed before).
	$tags_after      = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', Rayetun_CRM_DB::table( 'tags' ) ) ) );
	$companies_after = array_map( 'intval', $wpdb->get_col( $wpdb->prepare( 'SELECT id FROM %i', Rayetun_CRM_DB::table( 'companies' ) ) ) );

	$state['tags']      = array_values( array_diff( $tags_after, $tags_before ) );
	$state['companies'] = array_values( array_diff( $companies_after, $companies_before ) );

	WP_CLI::log( '' );
	WP_CLI::log( 'Demo row counts (compare these after the 1.1.0 upgrade):' );
	$state['counts'] = rtcrm_demo_counts( $state );

	update_option( RTCRM_DEMO_OPTION, $state, false );

	WP_CLI::success( sprintf( 'Seeded %d agencies into pipeline #%d "Agency outreach".', count( $state['contacts'] ), $pipeline_id ) );
}

$rtcrm_demo_state = get_option( RTCRM_DEMO_OPTION, array() );

switch ( $rtcrm_demo_mode ) {
	case 'reset':
		rtcrm_demo_reset( is_array( $rtcrm_demo_state ) ? $rtcrm_demo_state : array() );
		break;

	case 'counts':
		if ( ! $rtcrm_demo_state ) {
			WP_CLI::error( 'No demo data is seeded.' );
		}
		WP_CLI::log( sprintf( 'Seeded at %s on plugin %s (schema %s). Counts now:', $rtcrm_demo_state['seeded_at'], $rtcrm_demo_state['plugin_version'], $rtcrm_demo_state['db_version'] ) );
		$rtcrm_demo_now = rtcrm_demo_counts( $rtcrm_demo_state );
		if ( isset( $rtcrm_demo_state['counts'] ) ) {
			foreach ( $rtcrm_demo_state['counts'] as $k => $v ) {
				if ( $rtcrm_demo_now[ $k ] < $v ) {
					WP_CLI::warning( sprintf( '%s dropped from %d to %d since seeding.', $k, $v, $rtcrm_demo_now[ $k ] ) );
				}
			}
		}
		break;

	case 'seed':
		rtcrm_demo_seed();
		break;

	default:
		WP_CLI::error( 'Unknown mode. Use: (none) to seed, `reset`, or `counts`.' );
}
