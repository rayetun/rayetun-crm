<?php
/**
 * Plugin Name:       RayEtun CRM – Sales Pipeline & Lead Management
 * Plugin URI:        https://wordpress.org/plugins/rayetun-crm
 * Description:       A self-hosted CRM for WordPress: visual sales pipeline, lead capture from any form, contacts, tasks and reports. Your leads, your data, no monthly fees.
 * Version:           1.1.0
 * Requires at least: 6.2
 * Requires PHP:      7.4
 * Author:            Md Rayhan Uddin
 * Author URI:        https://rayetun.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       rayetun-crm
 * Domain Path:       /languages
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Plugin version. Bump on every release; used for asset cache-busting.
 */
define( 'RAYETUN_CRM_VERSION', '1.1.0' );

/**
 * Absolute path to the plugin directory, with trailing slash.
 */
define( 'RAYETUN_CRM_PATH', plugin_dir_path( __FILE__ ) );

/**
 * URL to the plugin directory, with trailing slash.
 */
define( 'RAYETUN_CRM_URL', plugin_dir_url( __FILE__ ) );

/**
 * Absolute path to the plugin's main file.
 */
define( 'RAYETUN_CRM_FILE', __FILE__ );

/**
 * The add-on contract this build of the free plugin honours.
 *
 * A Pro add-on declares the contract major it was built against. The free
 * plugin refuses to boot an add-on built against a contract major it no longer
 * honours, so a stale add-on reports a clear message instead of failing
 * somewhere harder to diagnose.
 */
define( 'RAYETUN_CRM_ADDON_CONTRACT', '1.0.0' );

require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm-requirements.php';
require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm.php';

/**
 * Returns the plugin instance.
 *
 * @since 1.0.0
 *
 * @return Rayetun_CRM The plugin instance.
 */
function rayetun_crm() {
	return Rayetun_CRM::instance();
}

/**
 * Sends a lead into the CRM from any form or code.
 *
 * Finds or creates the contact by email, applies tags and source, logs the
 * submission on the timeline and, when `pipeline_id` is given, creates a deal.
 * Call it on or after `init`. To avoid a hard dependency on this plugin, fire
 * the action instead: `do_action( 'rayetun_crm_capture_lead', $lead );`.
 *
 * Example:
 *
 *     $result = rayetun_crm_capture_lead( array(
 *         'email'      => 'jane@example.com',
 *         'first_name' => 'Jane',
 *         'message'    => 'I need a new website.',
 *         'source'     => 'Contact form',
 *         'tags'       => array( 'website-lead' ),
 *     ) );
 *
 * @since 1.1.0
 *
 * @param array $lead {
 *     Lead data. Only `email` is required.
 *
 *     @type string   $email         Lead email.
 *     @type string   $first_name    First name.
 *     @type string   $last_name     Last name.
 *     @type string   $phone         Phone.
 *     @type string   $company       Company name.
 *     @type string   $website       Website URL.
 *     @type string   $linkedin      LinkedIn URL.
 *     @type string   $source        Source label. Default the UTM source, else "Website form".
 *     @type string[] $tags          Tags to add.
 *     @type string   $message       The submitted message.
 *     @type string   $form          Form name shown on the timeline.
 *     @type string   $landing_page  URL the lead came from.
 *     @type array    $utm           utm_source, utm_medium, utm_campaign, utm_term, utm_content.
 *     @type int      $pipeline_id   Also create a deal in this pipeline.
 *     @type int      $stage_id      Stage for the deal. Default the pipeline's first stage.
 *     @type string   $deal_title    Default "New website lead".
 *     @type float    $deal_value    Default 0.
 *     @type string   $deal_currency Currency symbol or code.
 * }
 * @return int|WP_Error The contact ID, or WP_Error (no valid email, or the CRM is not running yet).
 */
function rayetun_crm_capture_lead( array $lead ) {
	if ( ! class_exists( 'Rayetun_CRM_Lead_Capture', false ) ) {
		return new WP_Error(
			'rayetun_crm_not_ready',
			__( 'RayEtun CRM is not running yet. Send leads on or after the init hook.', 'rayetun-crm' )
		);
	}

	return Rayetun_CRM_Lead_Capture::capture( $lead );
}

/**
 * Boots the plugin.
 *
 * Hooked to `init` at priority 5 rather than `plugins_loaded`: feature labels
 * carry translated strings, and WordPress 6.7+ emits a
 * `_load_textdomain_just_in_time` notice for any translation requested before
 * `init`. Requirements are checked first so the plugin degrades gracefully on
 * unsupported hosts.
 *
 * @since 1.0.0
 *
 * @return void
 */
function rayetun_crm_bootstrap() {
	if ( ! Rayetun_CRM_Requirements::are_met() ) {
		add_action( 'admin_notices', array( 'Rayetun_CRM_Requirements', 'render_notice' ) );
		return;
	}

	rayetun_crm()->init();
}
add_action( 'init', 'rayetun_crm_bootstrap', 5 );

/**
 * Runs on plugin activation: creates tables, seeds defaults and maps
 * capabilities onto existing roles. Guarded so it never fatals on an
 * unsupported host.
 *
 * @since 1.0.0
 *
 * @return void
 */
function rayetun_crm_activate() {
	if ( ! Rayetun_CRM_Requirements::are_met() ) {
		return;
	}

	require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm-db.php';
	require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm-capabilities.php';
	require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm-install.php';

	Rayetun_CRM_Install::activate();
}
register_activation_hook( __FILE__, 'rayetun_crm_activate' );

/**
 * Runs on plugin deactivation: clears scheduled events. Data is preserved
 * (removed only on uninstall).
 *
 * @since 1.0.0
 *
 * @return void
 */
function rayetun_crm_deactivate() {
	require_once RAYETUN_CRM_PATH . 'includes/class-rayetun-crm-scoring.php';
	Rayetun_CRM_Scoring::clear_schedule();
}
register_deactivation_hook( __FILE__, 'rayetun_crm_deactivate' );
