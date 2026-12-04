<?php
/**
 * Demo content for the WordPress.org Live Preview (WordPress Playground).
 *
 * Runs once, inside the blueprint's runPHP step, after the plugin is
 * installed and the visitor is logged in. A small web studio, Brightside Web
 * Studio, with its clients, its website and shop projects in the default
 * Sales Pipeline, the emails and calls it logged, its tasks and a "Start a
 * project" page with the lead form.
 *
 * Everything goes through the plugin's own classes (Contacts::create,
 * Deals::create and Deals::move, Activities, Tasks, Custom_Fields), so the
 * custom tables, stage history and caches are filled exactly as they are on
 * a real site. Direct SQL is used only to move dates into the past, so the
 * charts and the funnel have a history to show.
 *
 * Best-effort and idempotent: it never stops with a fatal error, because a
 * failure here would break the whole preview. Works with 1.0.0 too (the
 * 1.1.0 calls are guarded), in case the preview runs before an update.
 *
 * Only reserved .example addresses: nothing here can ever be delivered.
 *
 * tools/preview/build.php puts this file into the blueprint:
 *   php tools/preview/build.php
 *
 * @package RayEtun_CRM
 */

// phpcs:disable WordPress.DB.DirectDatabaseQuery

require_once '/wordpress/wp-load.php';

if ( get_option( 'rayetun_crm_preview_seeded' ) ) {
	return;
}
foreach ( array( 'Rayetun_CRM_DB', 'Rayetun_CRM_Contacts', 'Rayetun_CRM_Deals', 'Rayetun_CRM_Pipelines', 'Rayetun_CRM_Activities', 'Rayetun_CRM_Tasks', 'Rayetun_CRM_Custom_Fields' ) as $rtcrm_preview_class ) {
	if ( ! class_exists( $rtcrm_preview_class ) ) {
		return;
	}
}

// Run as the Playground admin, so owners and assignees are a real person.
wp_set_current_user( 1 );

/**
 * Run a step, and carry on whatever happens in it.
 *
 * @param callable $work Step.
 * @return mixed|null Result, or null on an error.
 */
function rtcrm_preview_try( callable $work ) {
	try {
		$result = $work();
		return is_wp_error( $result ) ? null : $result;
	} catch ( Throwable $e ) {
		return null;
	}
}

// The activation hook may not have run inside Playground; both are idempotent.
rtcrm_preview_try(
	function () {
		if ( class_exists( 'Rayetun_CRM_Install' ) ) {
			Rayetun_CRM_Install::activate();
		}
		Rayetun_CRM_DB::maybe_upgrade();
	}
);

// The demo is already set up, so the welcome would only be in the way.
update_user_meta( 1, 'rayetun_crm_onboarded', 1 );
rtcrm_preview_try(
	function () {
		return wp_update_user(
			array(
				'ID'           => 1,
				'first_name'   => 'Alex',
				'last_name'    => 'Morgan',
				'display_name' => 'Alex Morgan',
				'nickname'     => 'Alex',
			)
		);
	}
);

/**
 * A local date and time some days ago (fractions allowed).
 *
 * @param float $days Days ago.
 * @return string MySQL datetime, site time.
 */
function rtcrm_preview_ago( $days ) {
	return wp_date( 'Y-m-d H:i:s', time() - (int) round( $days * DAY_IN_SECONDS ) );
}

/**
 * Move the newest stage-history entry of a deal to a date in the past.
 *
 * @param int    $deal_id Deal ID.
 * @param string $when    MySQL datetime.
 * @return void
 */
function rtcrm_preview_date_last_stage( $deal_id, $when ) {
	global $wpdb;
	$table = Rayetun_CRM_DB::table( 'activities' );
	$id    = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT id FROM %i WHERE deal_id = %d AND type = %s ORDER BY id DESC LIMIT 1', $table, $deal_id, 'deal_stage' ) );
	if ( $id ) {
		$wpdb->update( $table, array( 'created' => $when ), array( 'id' => $id ), array( '%s' ), array( '%d' ) );
	}
}

/**
 * Log an email, message or call that happened outside WordPress.
 *
 * Uses the 1.1.0 activity log; on 1.0.0 it becomes a timeline note.
 *
 * @param int    $contact_id Contact ID.
 * @param int    $deal_id    Deal ID, or 0.
 * @param string $channel    email, linkedin, phone or video.
 * @param string $direction  sent, received or held.
 * @param string $summary    One line.
 * @param float  $days_ago   When it happened.
 * @return void
 */
function rtcrm_preview_log( $contact_id, $deal_id, $channel, $direction, $summary, $days_ago ) {
	global $wpdb;
	$when = wp_date( 'Y-m-d H:i', time() - (int) round( $days_ago * DAY_IN_SECONDS ) );
	if ( method_exists( 'Rayetun_CRM_Activities', 'log_external' ) ) {
		rtcrm_preview_try(
			function () use ( $contact_id, $deal_id, $channel, $direction, $summary, $when ) {
				return Rayetun_CRM_Activities::log_external(
					$contact_id,
					$deal_id,
					array(
						'channel'     => $channel,
						'direction'   => $direction,
						'summary'     => $summary,
						'occurred_at' => $when,
					)
				);
			}
		);
		return;
	}
	$id = rtcrm_preview_try(
		function () use ( $contact_id, $summary ) {
			return Rayetun_CRM_Activities::add_note( $contact_id, $summary );
		}
	);
	if ( $id ) {
		$wpdb->update( Rayetun_CRM_DB::table( 'activities' ), array( 'created' => $when . ':00' ), array( 'id' => (int) $id ) );
	}
}

/**
 * Add a timeline note, dated in the past.
 *
 * @param int    $contact_id Contact ID.
 * @param string $text       Note.
 * @param float  $days_ago   When it was written.
 * @return void
 */
function rtcrm_preview_note( $contact_id, $text, $days_ago ) {
	global $wpdb;
	$id = rtcrm_preview_try(
		function () use ( $contact_id, $text ) {
			return Rayetun_CRM_Activities::add_note( $contact_id, $text );
		}
	);
	if ( $id ) {
		$wpdb->update( Rayetun_CRM_DB::table( 'activities' ), array( 'created' => rtcrm_preview_ago( $days_ago ) ), array( 'id' => (int) $id ) );
	}
}

/**
 * The key of a contact field, made if it isn't there yet.
 *
 * @param string   $label   Label.
 * @param string   $type    Field type.
 * @param string[] $options Choices for a select.
 * @return string Field key, or '' if it couldn't be made.
 */
function rtcrm_preview_field( $label, $type, array $options = array() ) {
	foreach ( Rayetun_CRM_Custom_Fields::definitions( 'contact' ) as $def ) {
		if ( strtolower( $def['label'] ) === strtolower( $label ) ) {
			return $def['field_key'];
		}
	}
	$id = rtcrm_preview_try(
		function () use ( $label, $type, $options ) {
			return Rayetun_CRM_Custom_Fields::create_field(
				array(
					'label'   => $label,
					'type'    => $type,
					'options' => $options,
					'entity'  => 'contact',
				)
			);
		}
	);
	$def = $id ? Rayetun_CRM_Custom_Fields::get_definition( $id ) : null;
	return $def ? $def['field_key'] : '';
}

global $wpdb;

// Custom fields: a choice the funnel report can be split by, and a text field.
$rtcrm_preview_f = array(
	'type'     => rtcrm_preview_field( 'Project type', 'select', array( 'Website', 'Online store', 'SEO', 'Care plan' ) ),
	'location' => rtcrm_preview_field( 'Location', 'text' ),
);

// The default Sales Pipeline: New Lead, Qualified, Proposal Sent, Negotiation, Won, Lost.
$rtcrm_preview_pipeline = (int) Rayetun_CRM_Pipelines::default_pipeline_id();
$rtcrm_preview_open     = array();
$rtcrm_preview_won      = 0;
$rtcrm_preview_lost     = 0;
foreach ( (array) Rayetun_CRM_Pipelines::stages( $rtcrm_preview_pipeline ) as $rtcrm_preview_stage ) {
	if ( ! empty( $rtcrm_preview_stage['is_won'] ) ) {
		$rtcrm_preview_won = (int) $rtcrm_preview_stage['id'];
	} elseif ( ! empty( $rtcrm_preview_stage['is_lost'] ) ) {
		$rtcrm_preview_lost = (int) $rtcrm_preview_stage['id'];
	} else {
		$rtcrm_preview_open[] = (int) $rtcrm_preview_stage['id'];
	}
}

/*
 * Clients: first, last, business, domain, location, source, project type,
 * tags, days since they were added.
 */
$rtcrm_preview_people = array(
	array( 'Maya', 'Patel', 'Northwind Architects', 'northwind-architects.example', 'London, UK', 'Referral', 'Website', array( 'Referral', 'Priority' ), 44 ),
	array( 'Liam', "O'Connor", 'Harbor Coffee Roasters', 'harborcoffee.example', 'Dublin, IE', 'Contact form', 'Website', array( 'Website lead' ), 4 ),
	array( 'Sofia', 'Rossi', 'Pine & Petal Florist', 'pineandpetal.example', 'Milan, IT', 'Instagram', 'Online store', array( 'Website lead' ), 9 ),
	array( 'Ethan', 'Brooks', 'Copperleaf Bakery', 'copperleafbakery.example', 'Austin, US', 'Google', 'Online store', array( 'Website lead', 'Priority' ), 23 ),
	array( 'Ingrid', 'Larsen', 'Fjord Yoga', 'fjordyoga.example', 'Oslo, NO', 'Contact form', 'Website', array( 'Website lead', 'Newsletter' ), 19 ),
	array( 'Noah', 'Williams', 'Saltwater Surf School', 'saltwatersurf.example', 'Sydney, AU', 'Google', 'Website', array( 'Newsletter' ), 61 ),
	array( 'Amara', 'Okafor', 'Kestrel Legal', 'kestrellegal.example', 'Lagos, NG', 'LinkedIn', 'SEO', array(), 37 ),
	array( 'Chloe', 'Martin', 'Juniper Dental', 'juniperdental.example', 'Toronto, CA', 'Referral', 'Website', array( 'Referral', 'Returning client' ), 50 ),
	array( 'Oliver', 'Hughes', 'Redbrick Brewing', 'redbrickbrewing.example', 'Manchester, UK', 'Webinar', 'SEO', array( 'Newsletter' ), 12 ),
	array( 'Hannah', 'Schmidt', 'Tidewater Physio', 'tidewaterphysio.example', 'Berlin, DE', 'Contact form', 'Website', array( 'Website lead' ), 31 ),
	array( 'Lucas', 'Dubois', 'Lumen Bookshop', 'lumenbooks.example', 'Paris, FR', 'Referral', 'SEO', array( 'Returning client' ), 34 ),
	array( 'Emma', 'Johansson', 'Orchard Language School', 'orchardlanguages.example', 'Stockholm, SE', 'Webinar', 'Website', array( 'Newsletter' ), 15 ),
	array( 'Jacob', 'Miller', 'Granite Peak Cycles', 'granitepeakcycles.example', 'Denver, US', 'Google', 'Online store', array( 'Returning client' ), 57 ),
	array( 'Priya', 'Sharma', 'Marigold Wellness', 'marigoldwellness.example', 'Bengaluru, IN', 'Contact form', 'Website', array( 'Website lead' ), 2 ),
	array( 'Isla', 'Campbell', 'Fernhill Guest House', 'fernhillguesthouse.example', 'Edinburgh, UK', 'Referral', 'Care plan', array( 'Referral' ), 6 ),
	array( 'Mateo', 'Garcia', 'Westwind Photography', 'westwindphoto.example', 'Madrid, ES', 'Instagram', 'Website', array(), 36 ),
	array( 'Zoe', 'Anderson', 'Silverline Accounting', 'silverlineaccounting.example', 'Auckland, NZ', 'LinkedIn', 'Care plan', array( 'Returning client' ), 28 ),
	array( 'Daniel', 'Kim', 'Oakmoss Interiors', 'oakmossinteriors.example', 'Vancouver, CA', 'Google', 'Website', array( 'Newsletter' ), 47 ),
	array( 'Grace', 'Taylor', 'Harborlight Charity', 'harborlight.example', 'Bristol, UK', 'Contact form', 'Website', array( 'Website lead', 'Non-profit' ), 3 ),
	array( 'Felix', 'Wagner', 'Quartz Watch Repair', 'quartzwatch.example', 'Vienna, AT', 'Google', 'SEO', array(), 68 ),
	array( 'Aisha', 'Rahman', 'Brightpath Tutoring', 'brightpathtutoring.example', 'Dubai, AE', 'Webinar', 'Website', array( 'Newsletter' ), 21 ),
	array( 'Ryan', 'Murphy', 'Cobalt Plumbing', 'cobaltplumbing.example', 'Boston, US', 'Google', 'SEO', array( 'Website lead' ), 25 ),
	array( 'Lily', 'Chen', 'Evergreen Pet Care', 'evergreenpets.example', 'Singapore, SG', 'Instagram', 'Online store', array(), 42 ),
	array( 'Ben', 'Carter', 'Summit Fitness', 'summitfitness.example', 'Leeds, UK', 'LinkedIn', 'Website', array( 'Newsletter' ), 54 ),
);

/*
 * Projects: title, client (index above), value, stage reached (0-3 open,
 * 'won', or 'lost' after that open stage), days since created, days in the
 * current stage.
 */
$rtcrm_preview_deals = array(
	array( 'Website redesign', 0, 8500, 3, null, 38, 4 ),
	array( 'Online store build', 3, 12400, 2, null, 20, 6 ),
	array( 'SEO retainer (6 months)', 8, 4800, 1, null, 9, 3 ),
	array( 'Class booking website', 4, 5200, 2, null, 16, 5 ),
	array( 'Landing page for the spring menu', 1, 3200, 0, null, 2, 2 ),
	array( 'Membership site', 11, 9600, 1, null, 12, 6 ),
	array( 'Accessible new website', 18, 2900, 0, null, 1, 1 ),
	array( 'Brand refresh and new site', 7, 14500, 'won', null, 45, 8 ),
	array( 'Site speed overhaul', 10, 1800, 'won', null, 30, 3 ),
	array( 'Shop move to WooCommerce', 12, 6800, 'won', null, 52, 15 ),
	array( 'Care plan (12 months)', 16, 2400, 'won', null, 25, 2 ),
	array( 'Multilingual website (EN/DE)', 9, 7400, 3, null, 28, 3 ),
	array( 'Portfolio website', 15, 2600, 'lost', 2, 33, 10 ),
	array( 'Pet shop and bookings', 22, 8900, 'lost', 1, 40, 18 ),
	array( 'Local SEO package', 21, 1900, 'lost', 0, 22, 14 ),
	array( 'Care plan (6 months)', 14, 1200, 0, null, 3, 3 ),
	array( 'Online gift shop', 2, 4600, 1, null, 7, 2 ),
	array( 'Timetable and pricing pages', 23, 2200, 'won', null, 48, 26 ),
);

$rtcrm_preview_deal_of = array();
foreach ( $rtcrm_preview_deals as $rtcrm_preview_i => $rtcrm_preview_d ) {
	$rtcrm_preview_deal_of[ $rtcrm_preview_d[1] ] = $rtcrm_preview_i;
}

$rtcrm_preview_contacts = array();
foreach ( $rtcrm_preview_people as $rtcrm_preview_i => $rtcrm_preview_p ) {
	list( $rtcrm_preview_first, $rtcrm_preview_last, $rtcrm_preview_company, $rtcrm_preview_domain, $rtcrm_preview_location, $rtcrm_preview_source, $rtcrm_preview_type, $rtcrm_preview_tags, $rtcrm_preview_added ) = $rtcrm_preview_p;

	// Status and score follow how far their project got.
	$rtcrm_preview_status = 'lead';
	$rtcrm_preview_score  = 10 + ( $rtcrm_preview_i * 7 ) % 35;
	if ( isset( $rtcrm_preview_deal_of[ $rtcrm_preview_i ] ) ) {
		$rtcrm_preview_stage = $rtcrm_preview_deals[ $rtcrm_preview_deal_of[ $rtcrm_preview_i ] ][3];
		if ( 'won' === $rtcrm_preview_stage ) {
			$rtcrm_preview_status = 'client';
			$rtcrm_preview_score  = 80 + $rtcrm_preview_i % 18;
		} elseif ( 'lost' === $rtcrm_preview_stage ) {
			$rtcrm_preview_status = 'inactive';
			$rtcrm_preview_score  = 5;
		} elseif ( $rtcrm_preview_stage >= 1 ) {
			$rtcrm_preview_status = 'prospect';
			$rtcrm_preview_score  = 45 + $rtcrm_preview_stage * 12 + $rtcrm_preview_i % 9;
		}
	}

	$rtcrm_preview_custom = array();
	if ( $rtcrm_preview_f['type'] ) {
		$rtcrm_preview_custom[ $rtcrm_preview_f['type'] ] = $rtcrm_preview_type;
	}
	if ( $rtcrm_preview_f['location'] ) {
		$rtcrm_preview_custom[ $rtcrm_preview_f['location'] ] = $rtcrm_preview_location;
	}

	$rtcrm_preview_slug = strtolower( preg_replace( '/[^a-z]/i', '', $rtcrm_preview_first ) );
	$rtcrm_preview_id   = rtcrm_preview_try(
		function () use ( $rtcrm_preview_slug, $rtcrm_preview_domain, $rtcrm_preview_first, $rtcrm_preview_last, $rtcrm_preview_company, $rtcrm_preview_status, $rtcrm_preview_source, $rtcrm_preview_score, $rtcrm_preview_tags, $rtcrm_preview_custom, $rtcrm_preview_i ) {
			return Rayetun_CRM_Contacts::create(
				array(
					'email'      => $rtcrm_preview_slug . '@' . $rtcrm_preview_domain,
					'first_name' => $rtcrm_preview_first,
					'last_name'  => $rtcrm_preview_last,
					'company'    => $rtcrm_preview_company,
					'website'    => 'https://' . $rtcrm_preview_domain,
					'phone'      => 0 === $rtcrm_preview_i % 3 ? sprintf( '+1 555 01%02d', 10 + $rtcrm_preview_i ) : '',
					'status'     => $rtcrm_preview_status,
					'source'     => $rtcrm_preview_source,
					'lead_score' => $rtcrm_preview_score,
					'tags'       => $rtcrm_preview_tags,
					'custom'     => $rtcrm_preview_custom,
				)
			);
		}
	);
	if ( ! $rtcrm_preview_id ) {
		continue;
	}
	$rtcrm_preview_contacts[ $rtcrm_preview_i ] = (int) $rtcrm_preview_id;

	// Added some weeks ago, so "New contacts over time" has a history.
	$rtcrm_preview_created = rtcrm_preview_ago( $rtcrm_preview_added + ( $rtcrm_preview_i % 5 ) / 10 );
	$wpdb->update( Rayetun_CRM_DB::table( 'contacts' ), array( 'created' => $rtcrm_preview_created, 'updated' => $rtcrm_preview_created, 'last_activity' => $rtcrm_preview_created ), array( 'id' => $rtcrm_preview_id ) );
	$wpdb->update( Rayetun_CRM_DB::table( 'activities' ), array( 'created' => $rtcrm_preview_created ), array( 'contact_id' => $rtcrm_preview_id ) );
}

// Projects, moved stage by stage so the funnel report has real history.
$rtcrm_preview_deal_ids = array();
foreach ( $rtcrm_preview_deals as $rtcrm_preview_i => $rtcrm_preview_d ) {
	list( $rtcrm_preview_title, $rtcrm_preview_who, $rtcrm_preview_value, $rtcrm_preview_reach, $rtcrm_preview_lost_after, $rtcrm_preview_age, $rtcrm_preview_in_stage ) = $rtcrm_preview_d;
	if ( ! isset( $rtcrm_preview_contacts[ $rtcrm_preview_who ] ) || ! $rtcrm_preview_open ) {
		continue;
	}
	$rtcrm_preview_cid = $rtcrm_preview_contacts[ $rtcrm_preview_who ];

	// The stages it went through after the first one.
	$rtcrm_preview_path = array();
	if ( 'won' === $rtcrm_preview_reach ) {
		$rtcrm_preview_path   = array_slice( $rtcrm_preview_open, 1 );
		$rtcrm_preview_path[] = $rtcrm_preview_won;
	} elseif ( 'lost' === $rtcrm_preview_reach ) {
		$rtcrm_preview_path   = array_slice( $rtcrm_preview_open, 1, (int) $rtcrm_preview_lost_after );
		$rtcrm_preview_path[] = $rtcrm_preview_lost;
	} else {
		$rtcrm_preview_path = array_slice( $rtcrm_preview_open, 1, (int) $rtcrm_preview_reach );
	}
	$rtcrm_preview_path = array_values( array_filter( $rtcrm_preview_path ) );

	$rtcrm_preview_deal = rtcrm_preview_try(
		function () use ( $rtcrm_preview_title, $rtcrm_preview_pipeline, $rtcrm_preview_open, $rtcrm_preview_value, $rtcrm_preview_reach, $rtcrm_preview_age, $rtcrm_preview_cid ) {
			$close = in_array( $rtcrm_preview_reach, array( 'won', 'lost' ), true ) ? '' : gmdate( 'Y-m-d', strtotime( '+' . ( 10 + $rtcrm_preview_age % 40 ) . ' days' ) );
			return Rayetun_CRM_Deals::create(
				array(
					'title'       => $rtcrm_preview_title,
					'pipeline_id' => $rtcrm_preview_pipeline,
					'stage_id'    => $rtcrm_preview_open[0],
					'value'       => $rtcrm_preview_value,
					'currency'    => '$',
					'close_date'  => $close,
					'contact_ids' => array( $rtcrm_preview_cid ),
				)
			);
		}
	);
	if ( ! $rtcrm_preview_deal ) {
		continue;
	}
	$rtcrm_preview_deal_ids[ $rtcrm_preview_i ] = (int) $rtcrm_preview_deal;
	rtcrm_preview_date_last_stage( $rtcrm_preview_deal, rtcrm_preview_ago( $rtcrm_preview_age ) );

	// Spread the moves evenly between the day it came in and the day it reached its stage.
	$rtcrm_preview_steps = count( $rtcrm_preview_path );
	foreach ( $rtcrm_preview_path as $rtcrm_preview_n => $rtcrm_preview_stage_id ) {
		$rtcrm_preview_when = $rtcrm_preview_age - ( $rtcrm_preview_age - $rtcrm_preview_in_stage ) * ( $rtcrm_preview_n + 1 ) / $rtcrm_preview_steps;
		$rtcrm_preview_ok   = rtcrm_preview_try(
			function () use ( $rtcrm_preview_deal, $rtcrm_preview_stage_id ) {
				return Rayetun_CRM_Deals::move( $rtcrm_preview_deal, $rtcrm_preview_stage_id );
			}
		);
		if ( $rtcrm_preview_ok ) {
			rtcrm_preview_date_last_stage( $rtcrm_preview_deal, rtcrm_preview_ago( $rtcrm_preview_when ) );
		}
	}

	$rtcrm_preview_since = rtcrm_preview_ago( $rtcrm_preview_steps ? $rtcrm_preview_in_stage : $rtcrm_preview_age );
	$wpdb->update(
		Rayetun_CRM_DB::table( 'deals' ),
		array(
			'created'     => rtcrm_preview_ago( $rtcrm_preview_age ),
			'stage_since' => $rtcrm_preview_since,
			'updated'     => $rtcrm_preview_since,
		),
		array( 'id' => $rtcrm_preview_deal )
	);

	// What happened along the way, on the client's timeline.
	$rtcrm_preview_company = $rtcrm_preview_people[ $rtcrm_preview_who ][2];
	$rtcrm_preview_got_to  = 'won' === $rtcrm_preview_reach ? 4 : ( 'lost' === $rtcrm_preview_reach ? (int) $rtcrm_preview_lost_after : (int) $rtcrm_preview_reach );
	$rtcrm_preview_span    = max( 1, $rtcrm_preview_age - $rtcrm_preview_in_stage );
	rtcrm_preview_log( $rtcrm_preview_cid, $rtcrm_preview_deal, 'email', 'received', 'Enquiry: ' . strtolower( $rtcrm_preview_title ), $rtcrm_preview_age - 0.1 );
	rtcrm_preview_log( $rtcrm_preview_cid, $rtcrm_preview_deal, 'email', 'sent', 'Replied with a few questions and two time slots', $rtcrm_preview_age - 0.4 );
	if ( $rtcrm_preview_got_to >= 1 ) {
		rtcrm_preview_log( $rtcrm_preview_cid, $rtcrm_preview_deal, 'video', 'held', 'Discovery call: goals, pages, budget and timeline', $rtcrm_preview_age - $rtcrm_preview_span * 0.3 );
	}
	if ( $rtcrm_preview_got_to >= 2 ) {
		rtcrm_preview_log( $rtcrm_preview_cid, $rtcrm_preview_deal, 'email', 'sent', 'Sent the proposal and a project timeline', $rtcrm_preview_age - $rtcrm_preview_span * 0.55 );
	}
	if ( $rtcrm_preview_got_to >= 3 ) {
		rtcrm_preview_log( $rtcrm_preview_cid, $rtcrm_preview_deal, 'phone', 'held', 'Went through the quote; they asked to phase the shop', $rtcrm_preview_age - $rtcrm_preview_span * 0.8 );
	}
	if ( 'won' === $rtcrm_preview_reach ) {
		rtcrm_preview_note( $rtcrm_preview_cid, 'Signed off. Kick-off booked; deposit invoice sent.', $rtcrm_preview_in_stage );
	} elseif ( 'lost' === $rtcrm_preview_reach ) {
		rtcrm_preview_note( $rtcrm_preview_cid, 0 === $rtcrm_preview_i % 2 ? 'Went with a cheaper quote. Check in again in the spring.' : 'Project on hold for this year.', $rtcrm_preview_in_stage );
	}
}

// People without a project yet: one message each.
$rtcrm_preview_others = array(
	5  => array( 'linkedin', 'sent', 'Shared the surf-school case study', 6 ),
	6  => array( 'email', 'received', 'Asked what a care plan includes', 3 ),
	13 => array( 'email', 'received', 'Contact form: new site for two clinics', 1.2 ),
	17 => array( 'email', 'sent', 'Sent the website checklist from the webinar', 8 ),
	19 => array( 'phone', 'held', 'Quick call: wants to sell straps online next year', 20 ),
	20 => array( 'email', 'sent', 'Follow-up after the webinar', 5 ),
);
foreach ( $rtcrm_preview_others as $rtcrm_preview_who => $rtcrm_preview_o ) {
	if ( isset( $rtcrm_preview_contacts[ $rtcrm_preview_who ] ) ) {
		rtcrm_preview_log( $rtcrm_preview_contacts[ $rtcrm_preview_who ], 0, $rtcrm_preview_o[0], $rtcrm_preview_o[1], $rtcrm_preview_o[2], $rtcrm_preview_o[3] );
	}
}
if ( isset( $rtcrm_preview_contacts[6] ) ) {
	rtcrm_preview_note( $rtcrm_preview_contacts[6], 'Prefers email. Office closed on Fridays.', 2.5 );
}

/*
 * Tasks: client, project (index into the deals, or null), type, title, days
 * from now (negative is overdue), status, priority.
 */
$rtcrm_preview_tasks = array(
	array( 0, 0, 'call', 'Call Maya about the phased launch', 0.2, 'open', 'high' ),
	array( 3, 1, 'follow_up', 'Follow up on the shop proposal', -1, 'open', 'high' ),
	array( 4, 3, 'email', 'Send two homepage options', 0.3, 'open', 'normal' ),
	array( 9, 11, 'meeting', 'Review the German copy with Hannah', 2, 'open', 'normal' ),
	array( 8, 2, 'email', 'Send the keyword report', 3, 'open', 'normal' ),
	array( 11, 5, 'meeting', 'Membership levels workshop', 5, 'open', 'normal' ),
	array( 1, 4, 'call', 'Intro call with Liam', 1, 'open', 'normal' ),
	array( 18, 6, 'email', 'Reply to the accessibility questions', -2, 'open', 'high' ),
	array( 2, 16, 'custom', 'Draft the gift shop sitemap', 4, 'in_progress', 'normal' ),
	array( 13, null, 'follow_up', 'Reply to the clinic enquiry', 0.4, 'open', 'high' ),
	array( 7, 7, 'custom', 'Launch checklist for Juniper Dental', -6, 'complete', 'normal' ),
	array( 10, 8, 'custom', 'Speed report before and after', -3, 'complete', 'low' ),
	array( 16, 10, 'email', 'Send the care plan agreement', -2, 'complete', 'normal' ),
	array( 6, null, 'follow_up', 'Send care plan details', 8, 'open', 'low' ),
);
foreach ( $rtcrm_preview_tasks as $rtcrm_preview_t ) {
	if ( ! isset( $rtcrm_preview_contacts[ $rtcrm_preview_t[0] ] ) ) {
		continue;
	}
	$rtcrm_preview_deal = null !== $rtcrm_preview_t[1] && isset( $rtcrm_preview_deal_ids[ $rtcrm_preview_t[1] ] ) ? $rtcrm_preview_deal_ids[ $rtcrm_preview_t[1] ] : 0;
	// Due at 10:00, 14:00 or 16:00 on that day.
	$rtcrm_preview_hour = array( 10, 14, 16 )[ abs( (int) ( $rtcrm_preview_t[4] * 10 ) ) % 3 ];
	$rtcrm_preview_due  = wp_date( 'Y-m-d', time() + (int) round( $rtcrm_preview_t[4] * DAY_IN_SECONDS ) ) . sprintf( ' %02d:00:00', $rtcrm_preview_hour );
	rtcrm_preview_try(
		function () use ( $rtcrm_preview_t, $rtcrm_preview_contacts, $rtcrm_preview_deal, $rtcrm_preview_due ) {
			return Rayetun_CRM_Tasks::create(
				array(
					'contact_id' => $rtcrm_preview_contacts[ $rtcrm_preview_t[0] ],
					'deal_id'    => $rtcrm_preview_deal,
					'type'       => $rtcrm_preview_t[2],
					'title'      => $rtcrm_preview_t[3],
					'due'        => $rtcrm_preview_due,
					'status'     => $rtcrm_preview_t[5],
					'priority'   => $rtcrm_preview_t[6],
				)
			);
		}
	);
}

// Every project above has its full stage history, so history "began" before
// the oldest one; otherwise the funnel report marks them all as approximate.
update_option( 'rayetun_crm_stage_history_since', rtcrm_preview_ago( 60 ), false );

// Last activity: the newest thing on each timeline.
foreach ( $rtcrm_preview_contacts as $rtcrm_preview_cid ) {
	$rtcrm_preview_latest = $wpdb->get_var( $wpdb->prepare( 'SELECT MAX(created) FROM %i WHERE contact_id = %d', Rayetun_CRM_DB::table( 'activities' ), $rtcrm_preview_cid ) );
	if ( $rtcrm_preview_latest ) {
		$wpdb->update( Rayetun_CRM_DB::table( 'contacts' ), array( 'last_activity' => $rtcrm_preview_latest ), array( 'id' => $rtcrm_preview_cid ) );
	}
}

// A page with the lead form, so visitors can send themselves a lead.
rtcrm_preview_try(
	function () {
		return wp_insert_post(
			array(
				'post_type'    => 'page',
				'post_status'  => 'publish',
				'post_title'   => 'Start a project',
				'post_name'    => 'start-a-project',
				'post_content' => "<!-- wp:paragraph -->\n<p>Tell us a little about your business and what you need. We reply within one working day.</p>\n<!-- /wp:paragraph -->\n\n<!-- wp:shortcode -->\n[rayetun_crm_form title=\"Tell us about your project\" source=\"Contact form\" tags=\"Website lead\"]\n<!-- /wp:shortcode -->",
			)
		);
	}
);

wp_cache_flush();
update_option( 'rayetun_crm_preview_seeded', 1 );
