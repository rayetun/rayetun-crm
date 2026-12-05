<?php
/**
 * Lead-capture core.
 *
 * A single entry point that every capture source (the native form, and the
 * Contact Form 7 / WPForms / Fluent Forms integrations) funnels through. It
 * finds-or-creates the contact, applies tags and source, and records a
 * form-submission activity carrying the message and any UTM data.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Turns an inbound lead into a CRM contact + activity.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_Lead_Capture {

	/**
	 * Recognised UTM keys.
	 *
	 * @since 1.0.0
	 *
	 * @return string[]
	 */
	public static function utm_keys() {
		return array( 'utm_source', 'utm_medium', 'utm_campaign', 'utm_term', 'utm_content' );
	}

	/**
	 * Captures a lead.
	 *
	 * @since 1.0.0
	 *
	 * @param array $lead {
	 *     Lead data.
	 *
	 *     @type string   $email        Required. Lead email.
	 *     @type string   $first_name   Optional.
	 *     @type string   $last_name    Optional.
	 *     @type string   $phone        Optional.
	 *     @type string   $company      Optional.
	 *     @type string   $website      Optional. Since 1.1.0.
	 *     @type string   $linkedin     Optional. LinkedIn URL. Since 1.1.0.
	 *     @type string   $source       Optional. Human source label.
	 *     @type string[] $tags         Optional. Tags to apply.
	 *     @type string   $message      Optional. Submitted message.
	 *     @type array    $utm          Optional. UTM key => value map.
	 *     @type string   $landing_page Optional. URL the lead came from.
	 *     @type string   $form         Optional. Form label for the activity.
	 *     @type int      $pipeline_id  Optional. Also create a deal in this pipeline. Since 1.1.0.
	 *     @type int      $stage_id     Optional. Stage for the deal; default the pipeline's first stage.
	 *     @type string   $deal_title   Optional. Default "New website lead".
	 *     @type float    $deal_value   Optional. Default 0.
	 *     @type string   $deal_currency Optional. Currency symbol or code.
	 * }
	 * @return int|WP_Error Contact ID, or WP_Error.
	 */
	public static function capture( array $lead ) {
		$email = isset( $lead['email'] ) ? sanitize_email( $lead['email'] ) : '';

		if ( '' === $email || ! is_email( $email ) ) {
			return new WP_Error( 'rayetun_crm_lead_no_email', __( 'A valid email is required.', 'rayetun-crm' ) );
		}

		$utm    = self::clean_utm( isset( $lead['utm'] ) && is_array( $lead['utm'] ) ? $lead['utm'] : array() );
		$tags   = isset( $lead['tags'] ) && is_array( $lead['tags'] ) ? $lead['tags'] : array();
		$source = isset( $lead['source'] ) && '' !== $lead['source']
			? $lead['source']
			: ( isset( $utm['utm_source'] ) ? $utm['utm_source'] : __( 'Website form', 'rayetun-crm' ) );

		$existing = Rayetun_CRM_Contacts::find_by_email( $email );

		if ( $existing ) {
			$contact_id = $existing;
			if ( ! empty( $tags ) ) {
				Rayetun_CRM_Contacts::add_tags( $contact_id, $tags );
			}
		} else {
			$contact_id = Rayetun_CRM_Contacts::create(
				array(
					'email'      => $email,
					'first_name' => isset( $lead['first_name'] ) ? $lead['first_name'] : '',
					'last_name'  => isset( $lead['last_name'] ) ? $lead['last_name'] : '',
					'phone'      => isset( $lead['phone'] ) ? $lead['phone'] : '',
					'company'    => isset( $lead['company'] ) ? $lead['company'] : '',
					'website'    => isset( $lead['website'] ) ? $lead['website'] : '',
					'linkedin'   => isset( $lead['linkedin'] ) ? $lead['linkedin'] : '',
					'source'     => $source,
					'tags'       => $tags,
				)
			);

			if ( is_wp_error( $contact_id ) ) {
				return $contact_id;
			}
		}

		Rayetun_CRM_Activities::log(
			$contact_id,
			'form_submission',
			array(
				'form'         => isset( $lead['form'] ) ? sanitize_text_field( $lead['form'] ) : '',
				'message'      => isset( $lead['message'] ) ? sanitize_textarea_field( $lead['message'] ) : '',
				'utm'          => $utm,
				'landing_page' => isset( $lead['landing_page'] ) ? esc_url_raw( $lead['landing_page'] ) : '',
			)
		);

		$deal_id = self::maybe_create_deal( $contact_id, $lead );

		/**
		 * Fires after a lead has been captured from any source.
		 *
		 * This is an event: the lead is already saved. To send a lead in, use
		 * rayetun_crm_capture_lead() or the `rayetun_crm_capture_lead` action.
		 *
		 * @since 1.0.0
		 * @since 1.1.0 Added `$deal_id`.
		 *
		 * @param int   $contact_id Captured contact ID.
		 * @param array $lead       The inbound lead data.
		 * @param int   $deal_id    Deal created for the lead, or 0.
		 */
		do_action( 'rayetun_crm_lead_captured', $contact_id, $lead, $deal_id );

		return $contact_id;
	}

	/**
	 * Creates a deal for a captured lead when the lead asks for one with a
	 * `pipeline_id`.
	 *
	 * The contact is already saved, so a bad pipeline or stage never loses the
	 * lead: the deal is skipped (or put in the first stage) and, with WP_DEBUG
	 * on, a notice names the problem. Skipped when the Sales pipeline module
	 * is off.
	 *
	 * @since 1.1.0
	 *
	 * @param int   $contact_id Contact ID.
	 * @param array $lead       Lead data.
	 * @return int Deal ID, or 0.
	 */
	private static function maybe_create_deal( $contact_id, array $lead ) {
		$pipeline_id = isset( $lead['pipeline_id'] ) ? absint( $lead['pipeline_id'] ) : 0;

		if ( ! $pipeline_id || ! Rayetun_CRM_Modules::is_enabled( 'pipeline' ) ) {
			return 0;
		}

		if ( ! Rayetun_CRM_Pipelines::get( $pipeline_id ) ) {
			_doing_it_wrong( 'rayetun_crm_capture_lead', esc_html( sprintf( 'Pipeline %d does not exist; the lead was saved without a deal.', $pipeline_id ) ), '1.1.0' );
			return 0;
		}

		$stage_id = isset( $lead['stage_id'] ) ? absint( $lead['stage_id'] ) : 0;
		if ( $stage_id && ! Rayetun_CRM_Pipelines::stage_in_pipeline( $stage_id, $pipeline_id ) ) {
			_doing_it_wrong( 'rayetun_crm_capture_lead', esc_html( sprintf( 'Stage %1$d is not in pipeline %2$d; the deal was put in the first stage.', $stage_id, $pipeline_id ) ), '1.1.0' );
			$stage_id = 0;
		}

		$title = isset( $lead['deal_title'] ) ? trim( sanitize_text_field( wp_unslash( (string) $lead['deal_title'] ) ) ) : '';
		$value = isset( $lead['deal_value'] ) && is_numeric( $lead['deal_value'] ) ? max( 0, (float) $lead['deal_value'] ) : 0;

		$args = array(
			'title'       => '' !== $title ? $title : __( 'New website lead', 'rayetun-crm' ),
			'pipeline_id' => $pipeline_id,
			'stage_id'    => $stage_id,
			'value'       => $value,
			'contact_ids' => array( (int) $contact_id ),
		);
		if ( ! empty( $lead['deal_currency'] ) ) {
			$args['currency'] = sanitize_text_field( wp_unslash( (string) $lead['deal_currency'] ) );
		}

		$deal_id = Rayetun_CRM_Deals::create( $args );

		return is_wp_error( $deal_id ) ? 0 : (int) $deal_id;
	}

	/**
	 * Listener for the `rayetun_crm_capture_lead` action.
	 *
	 * An action cannot return a value, so a lead that fails (no valid email,
	 * for example) is reported through `rayetun_crm_lead_capture_failed`.
	 *
	 * @since 1.1.0
	 *
	 * @param array $lead Lead data, as for capture().
	 * @return void
	 */
	public static function on_capture_action( $lead ) {
		$result = is_array( $lead )
			? self::capture( $lead )
			: new WP_Error( 'rayetun_crm_lead_invalid', __( 'Lead data must be an array.', 'rayetun-crm' ) );

		if ( is_wp_error( $result ) ) {
			/**
			 * Fires when a lead sent with the `rayetun_crm_capture_lead`
			 * action could not be saved.
			 *
			 * @since 1.1.0
			 *
			 * @param WP_Error $error Why it failed.
			 * @param mixed    $lead  The lead data that was sent.
			 */
			do_action( 'rayetun_crm_lead_capture_failed', $result, $lead );
		}
	}

	/**
	 * Sanitises a UTM map to recognised keys and safe values.
	 *
	 * @since 1.0.0
	 *
	 * @param array $utm Raw UTM map.
	 * @return array<string,string>
	 */
	private static function clean_utm( array $utm ) {
		$clean = array();

		foreach ( self::utm_keys() as $key ) {
			if ( ! empty( $utm[ $key ] ) ) {
				$clean[ $key ] = sanitize_text_field( wp_unslash( $utm[ $key ] ) );
			}
		}

		return $clean;
	}
}
