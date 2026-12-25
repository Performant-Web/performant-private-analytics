<?php
/**
 * Plugin Name:       Performant Private Analytics
 * Description:       See which pages people read and where they came from. No cookies, no IP addresses stored, nothing sent to anyone.
 * Version:           0.1.0
 * Requires at least: 6.8
 * Requires PHP:      8.0
 * Author:            Performant
 * Author URI:        https://performantweb.com/
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       performant-private-analytics
 *
 * @package Performant\PrivateAnalytics
 */

// This file must parse on old PHP so the requirement check can run: no PHP 8 syntax here.

if ( ! defined( 'ABSPATH' ) ) {
	exit;
}

define( 'PERFANALYTICS_VERSION', '0.1.0' );
define( 'PERFANALYTICS_FILE', __FILE__ );
define( 'PERFANALYTICS_DIR', __DIR__ );

require_once __DIR__ . '/src/Requirements.php';

if ( ! Performant\PrivateAnalytics\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	// The message is translated at display time (translations can't load this early), on the Plugins screen only.
	add_action( 'admin_notices', array( 'Performant\\PrivateAnalytics\\Requirements', 'render_notice' ) );
	return;
}

require_once __DIR__ . '/src/Autoloader.php';
Performant\PrivateAnalytics\Autoloader::register( __DIR__ . '/src' );

add_action( 'plugins_loaded', array( Performant\PrivateAnalytics\Plugin::class, 'boot' ) );
register_activation_hook( __FILE__, array( 'Performant\\PrivateAnalytics\\Lifecycle', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Performant\\PrivateAnalytics\\Lifecycle', 'deactivate' ) );
