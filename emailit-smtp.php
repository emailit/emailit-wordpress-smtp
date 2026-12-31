<?php
/**
 * Plugin Name:       Emailit SMTP
 * Plugin URI:        https://emailit.com/docs/frameworks/wordpress/
 * Description:       The official plugin for the Emailit SMTP relay. Learns your sending limits from the relay's replies, paces bursts to them, queues what doesn't fit and retries emails that fail for a temporary reason.
 * Version:           2.0.3
 * Requires at least: 6.0
 * Requires PHP:      7.4
 * Author:            Emailit
 * Author URI:        https://emailit.com
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       emailit-smtp
 *
 * @package EmailitSMTP
 */

defined( 'ABSPATH' ) || exit;

define( 'EMAILIT_SMTP_VERSION', '2.0.3' );
define( 'EMAILIT_SMTP_FILE', __FILE__ );
define( 'EMAILIT_SMTP_DIR', plugin_dir_path( __FILE__ ) );
define( 'EMAILIT_SMTP_URL', plugin_dir_url( __FILE__ ) );

require_once EMAILIT_SMTP_DIR . 'includes/class-settings.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-smtp-error.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-throttle.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-message.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-queue.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-privacy.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-plugin.php';
require_once EMAILIT_SMTP_DIR . 'includes/class-admin.php';

register_activation_hook( __FILE__, array( 'Emailit\\SMTP\\Plugin', 'activate' ) );
register_deactivation_hook( __FILE__, array( 'Emailit\\SMTP\\Plugin', 'deactivate' ) );

add_action( 'plugins_loaded', array( 'Emailit\\SMTP\\Plugin', 'boot' ) );
