<?php
/**
 * Database schema and table helpers.
 *
 * @package Rayetun\CRM
 */

defined( 'ABSPATH' ) || exit;

/**
 * Owns the plugin's custom tables: creation, versioning and name resolution.
 *
 * Tags are stored in a join table (not a JSON column) so membership filters
 * stay indexable at scale. Searchable/unique columns such as `email` are kept
 * in plaintext so they can be indexed and searched.
 *
 * @since 1.0.0
 */
final class Rayetun_CRM_DB {

	/**
	 * Schema version. Bump when a table definition changes; drives migrations.
	 *
	 * @var string
	 */
	const DB_VERSION = '1.2.0';

	/**
	 * Option that lets only one request at a time run a schema upgrade.
	 *
	 * @var string
	 */
	const UPGRADE_LOCK = 'rayetun_crm_db_upgrade_lock';

	/**
	 * Unprefixed table slugs.
	 *
	 * @var string[]
	 */
	const TABLES = array(
		'contacts',
		'companies',
		'tags',
		'contact_tags',
		'custom_fields',
		'custom_field_values',
		'pipelines',
		'stages',
		'deals',
		'deal_contacts',
		'activities',
		'tasks',
		'forms',
		'form_maps',
		'email_log',
		'score_events',
		'files',
	);

	/**
	 * Returns the fully-prefixed table name for a slug.
	 *
	 * @since 1.0.0
	 *
	 * @param string $slug Unprefixed table slug, e.g. 'contacts'.
	 * @return string Prefixed table name.
	 */
	public static function table( $slug ) {
		global $wpdb;

		return $wpdb->prefix . 'rayetun_crm_' . $slug;
	}

	/**
	 * Creates or updates all custom tables via dbDelta.
	 *
	 * @since 1.0.0
	 *
	 * @return void
	 */
	public static function create_tables() {
		global $wpdb;

		require_once ABSPATH . 'wp-admin/includes/upgrade.php';

		$charset = $wpdb->get_charset_collate();

		foreach ( self::schema( $charset ) as $sql ) {
			dbDelta( $sql );
		}

		self::migrate();

		update_option( 'rayetun_crm_db_version', self::DB_VERSION );
	}

	/**
	 * Applies changes dbDelta cannot make on its own.
	 *
	 * dbDelta compares column types only, so it never turns an existing
	 * `NOT NULL` column into a nullable one. Each step checks the live table
	 * state rather than the stored version, so it is safe to run on every
	 * create_tables() call (activation, re-activation and upgrades alike).
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	private static function migrate() {
		global $wpdb;

		$contacts = self::table( 'contacts' );

		// Schema 1.2.0: email becomes optional. Many NULLs may share a UNIQUE
		// column, but many empty strings may not, so empty emails become NULL.
		$column = $wpdb->get_row( $wpdb->prepare( 'SHOW COLUMNS FROM %i LIKE %s', $contacts, 'email' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $column && 'NO' === $column->Null ) { // phpcs:ignore WordPress.NamingConventions.ValidVariableName.UsedPropertyNotSnakeCase -- MySQL column name.
			$wpdb->query( $wpdb->prepare( 'ALTER TABLE %i MODIFY email varchar(191) NULL DEFAULT NULL', $contacts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching, WordPress.DB.DirectDatabaseQuery.SchemaChange
		}

		$wpdb->query( $wpdb->prepare( "UPDATE %i SET email = NULL WHERE email = ''", $contacts ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		// 1.1.0: deal stage history starts now. Runs once (the option marks it).
		if ( false === get_option( 'rayetun_crm_stage_history_since' ) ) {
			self::backfill_stage_history();
		}
	}

	/**
	 * Gives every existing deal one stage-history entry for its current stage.
	 *
	 * Deals from before 1.1.0 have no history, so the funnel report would be
	 * empty. Only the current stage is known: a deal that is now Lost gets just
	 * the Lost entry. Entries are dated when the deal entered that stage and
	 * marked `backfilled`. Deals that already have history are skipped, and
	 * the option `rayetun_crm_stage_history_since` records when real history
	 * began, so the report can say which deals are approximate.
	 *
	 * @since 1.1.0
	 *
	 * @return void
	 */
	private static function backfill_stage_history() {
		global $wpdb;

		$activities = self::table( 'activities' );

		$rows = $wpdb->get_results( $wpdb->prepare( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			"SELECT d.id, d.stage_id, d.stage_since, d.created, s.name FROM %i d LEFT JOIN %i s ON s.id = d.stage_id
			WHERE NOT EXISTS ( SELECT 1 FROM %i a WHERE a.deal_id = d.id AND a.type = 'deal_stage' )",
			self::table( 'deals' ),
			self::table( 'stages' ),
			$activities
		) );

		foreach ( (array) $rows as $row ) {
			$when = ( $row->stage_since && '0000-00-00 00:00:00' !== $row->stage_since ) ? $row->stage_since : $row->created;

			$wpdb->insert( // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
				$activities,
				array(
					'contact_id' => 0,
					'deal_id'    => (int) $row->id,
					'type'       => 'deal_stage',
					'data'       => wp_json_encode(
						array(
							'from_stage' => 0,
							'to_stage'   => (int) $row->stage_id,
							'from_name'  => '',
							'to_name'    => (string) $row->name,
							'backfilled' => true,
						)
					),
					'user_id'    => 0,
					'created'    => $when,
				),
				array( '%d', '%d', '%s', '%s', '%d', '%s' )
			);
		}

		add_option( 'rayetun_crm_stage_history_since', current_time( 'mysql' ), '', false );
	}

	/**
	 * Runs pending schema migrations when the stored DB version is behind.
	 *
	 * Activation only fires on install and manual re-activation, so a plugin
	 * update that ships a schema change would otherwise never reach existing
	 * sites. Called on every request when the plugin boots (front end, REST,
	 * cron and wp-admin alike), this compares the stored version against
	 * DB_VERSION and re-runs dbDelta and the migrations when they differ.
	 *
	 * Right after an update several requests can arrive at once, so a lock
	 * lets only one of them run the upgrade. The others wait for it (up to
	 * 15 seconds), so a lead sent during the upgrade is still saved. The lock
	 * expires after five minutes in case a request dies mid-upgrade.
	 *
	 * @since 1.1.0
	 * @since 1.1.1 Runs on every request, not only on admin_init, with a lock.
	 *
	 * @return void
	 */
	public static function maybe_upgrade() {
		if ( get_option( 'rayetun_crm_db_version' ) === self::DB_VERSION ) {
			return;
		}

		if ( ! self::acquire_upgrade_lock() ) {
			self::wait_for_upgrade();
			return;
		}

		try {
			self::create_tables();
		} finally {
			self::release_upgrade_lock();
		}
	}

	/**
	 * Takes the upgrade lock, or reports that another request holds it.
	 *
	 * Same approach as core's WP_Upgrader::create_lock(): add_option() can't
	 * be used, because it updates an existing row instead of failing, so two
	 * requests could both "win". INSERT IGNORE succeeds for exactly one.
	 *
	 * @since 1.1.1
	 *
	 * @return bool True when this request may run the upgrade.
	 */
	private static function acquire_upgrade_lock() {
		global $wpdb;

		$name    = self::UPGRADE_LOCK;
		$created = $wpdb->query( $wpdb->prepare( "INSERT IGNORE INTO %i ( option_name, option_value, autoload ) VALUES ( %s, %s, 'no' )", $wpdb->options, $name, (string) time() ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching

		if ( $created ) {
			return true;
		}

		// Someone holds it. Take it over only if it has expired.
		$since = (int) $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, $name ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		if ( $since > time() - 5 * MINUTE_IN_SECONDS ) {
			return false;
		}

		// Only the request whose UPDATE still sees the old value wins.
		return (bool) $wpdb->query( $wpdb->prepare( 'UPDATE %i SET option_value = %s WHERE option_name = %s AND option_value = %s', $wpdb->options, (string) time(), $name, (string) $since ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
	}

	/**
	 * Waits while another request runs the upgrade.
	 *
	 * Reads the stored version straight from the table, because the option
	 * cache still holds the value from the start of this request.
	 *
	 * @since 1.1.1
	 *
	 * @return void
	 */
	private static function wait_for_upgrade() {
		global $wpdb;

		$until = microtime( true ) + 15;
		while ( microtime( true ) < $until ) {
			usleep( 250000 );
			$stored = $wpdb->get_var( $wpdb->prepare( 'SELECT option_value FROM %i WHERE option_name = %s', $wpdb->options, 'rayetun_crm_db_version' ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
			if ( self::DB_VERSION === $stored ) {
				return;
			}
		}
	}

	/**
	 * Releases the upgrade lock.
	 *
	 * @since 1.1.1
	 *
	 * @return void
	 */
	private static function release_upgrade_lock() {
		global $wpdb;

		$wpdb->query( $wpdb->prepare( 'DELETE FROM %i WHERE option_name = %s', $wpdb->options, self::UPGRADE_LOCK ) ); // phpcs:ignore WordPress.DB.DirectDatabaseQuery.DirectQuery, WordPress.DB.DirectDatabaseQuery.NoCaching
		wp_cache_delete( self::UPGRADE_LOCK, 'options' );
	}

	/**
	 * Returns the CREATE TABLE statements for every table.
	 *
	 * @since 1.0.0
	 *
	 * @param string $charset Charset/collation clause.
	 * @return string[] Array of CREATE TABLE statements.
	 */
	private static function schema( $charset ) {
		$p = self::table( '' ); // Base prefix + 'rayetun_crm_'.

		$statements = array();

		$statements[] = "CREATE TABLE {$p}contacts (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			email varchar(191) NULL DEFAULT NULL,
			first_name varchar(191) NOT NULL DEFAULT '',
			last_name varchar(191) NOT NULL DEFAULT '',
			phone varchar(64) NOT NULL DEFAULT '',
			company_id bigint(20) unsigned NOT NULL DEFAULT 0,
			website varchar(191) NOT NULL DEFAULT '',
			linkedin varchar(191) NOT NULL DEFAULT '',
			status varchar(20) NOT NULL DEFAULT 'lead',
			source varchar(191) NOT NULL DEFAULT '',
			lead_score int(11) NOT NULL DEFAULT 0,
			star tinyint(1) NOT NULL DEFAULT 0,
			email_status varchar(20) NOT NULL DEFAULT 'subscribed',
			owner_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			last_activity datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			last_contacted datetime NULL DEFAULT NULL,
			last_reply datetime NULL DEFAULT NULL,
			PRIMARY KEY  (id),
			UNIQUE KEY email (email),
			KEY status (status),
			KEY lead_score (lead_score),
			KEY company_id (company_id),
			KEY created (created),
			KEY last_contacted (last_contacted)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}companies (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			website varchar(191) NOT NULL DEFAULT '',
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY name (name)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}tags (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(120) NOT NULL DEFAULT '',
			slug varchar(120) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			UNIQUE KEY slug (slug)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}contact_tags (
			contact_id bigint(20) unsigned NOT NULL,
			tag_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (contact_id,tag_id),
			KEY tag_id (tag_id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}custom_fields (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			entity varchar(20) NOT NULL DEFAULT 'contact',
			label varchar(191) NOT NULL DEFAULT '',
			field_key varchar(120) NOT NULL DEFAULT '',
			type varchar(20) NOT NULL DEFAULT 'text',
			options longtext NULL,
			sort int(11) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY entity (entity)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}custom_field_values (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			field_id bigint(20) unsigned NOT NULL,
			entity_id bigint(20) unsigned NOT NULL,
			value longtext NULL,
			PRIMARY KEY  (id),
			KEY field_entity (field_id,entity_id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}pipelines (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			is_default tinyint(1) NOT NULL DEFAULT 0,
			sort int(11) NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}stages (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			pipeline_id bigint(20) unsigned NOT NULL,
			name varchar(191) NOT NULL DEFAULT '',
			color varchar(20) NOT NULL DEFAULT '',
			sort int(11) NOT NULL DEFAULT 0,
			is_won tinyint(1) NOT NULL DEFAULT 0,
			is_lost tinyint(1) NOT NULL DEFAULT 0,
			PRIMARY KEY  (id),
			KEY pipeline_id (pipeline_id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}deals (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			pipeline_id bigint(20) unsigned NOT NULL,
			stage_id bigint(20) unsigned NOT NULL,
			title varchar(191) NOT NULL DEFAULT '',
			description longtext NULL,
			value decimal(18,2) NOT NULL DEFAULT 0.00,
			currency varchar(8) NOT NULL DEFAULT '',
			close_date date NULL,
			probability tinyint(3) unsigned NOT NULL DEFAULT 0,
			assigned_user bigint(20) unsigned NOT NULL DEFAULT 0,
			stage_since datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			updated datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY pipeline_id (pipeline_id),
			KEY stage_id (stage_id),
			KEY assigned_user (assigned_user)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}deal_contacts (
			deal_id bigint(20) unsigned NOT NULL,
			contact_id bigint(20) unsigned NOT NULL,
			PRIMARY KEY  (deal_id,contact_id),
			KEY contact_id (contact_id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}activities (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
			deal_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(40) NOT NULL DEFAULT '',
			data longtext NULL,
			user_id bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY contact_id (contact_id),
			KEY deal_id (deal_id),
			KEY type (type),
			KEY created (created)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}tasks (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
			deal_id bigint(20) unsigned NOT NULL DEFAULT 0,
			type varchar(20) NOT NULL DEFAULT 'follow_up',
			title varchar(191) NOT NULL DEFAULT '',
			notes longtext NULL,
			due datetime NULL,
			priority varchar(10) NOT NULL DEFAULT 'normal',
			status varchar(20) NOT NULL DEFAULT 'open',
			assigned_user bigint(20) unsigned NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY due (due),
			KEY status (status),
			KEY assigned_user (assigned_user)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}forms (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			name varchar(191) NOT NULL DEFAULT '',
			config longtext NULL,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}form_maps (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			form_source varchar(40) NOT NULL DEFAULT '',
			external_form_id varchar(120) NOT NULL DEFAULT '',
			mapping longtext NULL,
			pipeline_id bigint(20) unsigned NOT NULL DEFAULT 0,
			stage_id bigint(20) unsigned NOT NULL DEFAULT 0,
			default_tags longtext NULL,
			PRIMARY KEY  (id),
			KEY form_source (form_source)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}email_log (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			contact_id bigint(20) unsigned NOT NULL DEFAULT 0,
			subject varchar(255) NOT NULL DEFAULT '',
			direction varchar(10) NOT NULL DEFAULT 'out',
			status varchar(20) NOT NULL DEFAULT '',
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY contact_id (contact_id),
			KEY created (created)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}score_events (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			contact_id bigint(20) unsigned NOT NULL,
			event varchar(40) NOT NULL DEFAULT '',
			points int(11) NOT NULL DEFAULT 0,
			created datetime NOT NULL DEFAULT '0000-00-00 00:00:00',
			PRIMARY KEY  (id),
			KEY contact_id (contact_id),
			KEY created (created)
		) $charset;";

		$statements[] = "CREATE TABLE {$p}files (
			id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
			deal_id bigint(20) unsigned NOT NULL DEFAULT 0,
			attachment_id bigint(20) unsigned NOT NULL DEFAULT 0,
			label varchar(191) NOT NULL DEFAULT '',
			PRIMARY KEY  (id),
			KEY deal_id (deal_id)
		) $charset;";

		return $statements;
	}
}
