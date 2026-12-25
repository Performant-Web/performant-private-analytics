<?php
/**
 * Uninstall: remove every table, option, cron event and file we created, on every site, unless that
 * site ticked "keep data" (SPEC §14). The registry is in Lifecycle (CORE C12).
 *
 * @package Performant\PrivateAnalytics
 */

// This file must parse on old PHP, as the bootstrap does: no PHP 8 syntax here.

if ( ! defined( 'WP_UNINSTALL_PLUGIN' ) ) {
	exit;
}

require_once __DIR__ . '/src/Requirements.php';

// The plugin code can't run on this PHP or WordPress, so it can't have stored anything to remove.
if ( ! Performant\PrivateAnalytics\Requirements::are_met( PHP_VERSION, get_bloginfo( 'version' ) ) ) {
	return;
}

if ( ! class_exists( 'Performant\\PrivateAnalytics\\Autoloader', false ) ) {
	require_once __DIR__ . '/src/Autoloader.php';
	Performant\PrivateAnalytics\Autoloader::register( __DIR__ . '/src' );
}

Performant\PrivateAnalytics\Lifecycle::uninstall();
