<?php
/**
 * Build the WordPress.org Live Preview blueprint.
 *
 *   php tools/preview/build.php
 *
 * Writes .wordpress-org/blueprints/blueprint.json, with seed.php as its
 * runPHP step. The assets workflow syncs it to SVN assets/blueprints/, where
 * the plugin directory looks for it. Edit seed.php, never the JSON.
 *
 * @package RayEtun_CRM
 */

$rtcrm_root = dirname( __DIR__, 2 );
$rtcrm_seed = file_get_contents( __DIR__ . '/seed.php' );
if ( false === $rtcrm_seed ) {
	fwrite( STDERR, "seed.php is missing\n" );
	exit( 1 );
}

$rtcrm_blueprint = array(
	'$schema'           => 'https://playground.wordpress.net/blueprint-schema.json',
	'meta'              => array(
		'title'       => 'RayEtun CRM demo',
		'description' => 'A small web studio with its clients, website and shop projects on the pipeline board, logged emails and calls, tasks, reports and a lead form page.',
		'author'      => 'rayetun',
		'categories'  => array( 'CRM' ),
	),
	// The CRM dashboard: pipeline value, tasks due and recent activity at a
	// glance, with Contacts, Pipeline and Reports one click away.
	'landingPage'       => '/wp-admin/admin.php?page=rayetun-crm',
	'preferredVersions' => array(
		'php' => '8.2',
		'wp'  => 'latest',
	),
	'steps'             => array(
		array(
			'step'       => 'installPlugin',
			'pluginData' => array(
				'resource' => 'wordpress.org/plugins',
				'slug'     => 'rayetun-crm',
			),
			'options'    => array( 'activate' => true ),
		),
		array(
			'step'     => 'login',
			'username' => 'admin',
		),
		array(
			'step'    => 'setSiteOptions',
			'options' => array(
				'blogname'            => 'Brightside Web Studio',
				'blogdescription'     => 'Websites, online shops and care plans for small businesses',
				'timezone_string'     => 'America/New_York',
				'permalink_structure' => '/%postname%/',
			),
		),
		array(
			'step' => 'runPHP',
			'code' => $rtcrm_seed,
		),
	),
);

$rtcrm_out = $rtcrm_root . '/.wordpress-org/blueprints/blueprint.json';
if ( ! is_dir( dirname( $rtcrm_out ) ) ) {
	mkdir( dirname( $rtcrm_out ), 0777, true );
}
file_put_contents( $rtcrm_out, json_encode( $rtcrm_blueprint, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE ) . "\n" );
echo 'Wrote ', $rtcrm_out, "\n";
