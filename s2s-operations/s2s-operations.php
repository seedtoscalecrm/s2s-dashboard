<?php
/**
 * Plugin Name: S2S Operations Centre
 * Description: Private staff dashboard for S2S Growth: clients, replies, tasks and comments, with staff logins and per-client access. Install only on its own WordPress site, never on the public website.
 * Version: 1.17.0
 * Author: S2S Growth
 * Requires at least: 6.8
 * Requires PHP: 7.4
 * Requires Plugins: two-factor
 * Update URI: https://raw.githubusercontent.com/s2s-operations
 */
if ( ! defined( 'ABSPATH' ) ) { exit; }

define( 'S2S_OPS_VERSION', '1.17.0' );
define( 'S2S_OPS_FILE', __FILE__ );
if ( ! defined( 'DISALLOW_FILE_EDIT' ) ) { define( 'DISALLOW_FILE_EDIT', true ); }

require __DIR__ . '/includes/data.php';
require __DIR__ . '/includes/security.php';
require __DIR__ . '/includes/api.php';
require __DIR__ . '/includes/page.php';
require __DIR__ . '/includes/brand.php';
require __DIR__ . '/includes/passwords.php';
require __DIR__ . '/includes/digest.php';
require __DIR__ . '/includes/updates.php';
require __DIR__ . '/includes/me.php';
require __DIR__ . '/includes/fx.php';
require __DIR__ . '/includes/books.php';
require __DIR__ . '/includes/invoices.php';
require __DIR__ . '/includes/files.php';
require __DIR__ . '/includes/bd.php';

register_activation_hook( __FILE__, 's2s_ops_activate' );
