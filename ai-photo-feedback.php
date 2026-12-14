<?php
/**
 * Plugin Name:       AI Photo Feedback
 * Description:       Lets logged-in users upload a photo and get feedback on it from Claude. Add the [ai_photo_feedback] shortcode to any page.
 * Version:           1.5.0
 * Author:            Geir Arnesen
 * Author URI:        https://www.geirarnesen.no/
 * Requires at least: 6.0
 * Requires PHP:      8.1
 * License:           GPL-2.0-or-later
 * License URI:       https://www.gnu.org/licenses/gpl-2.0.html
 * Text Domain:       ai-photo-feedback
 * Domain Path:       /languages
 */

defined( 'ABSPATH' ) || exit;

define( 'AIPF_VERSION', '1.5.0' );
define( 'AIPF_FILE', __FILE__ );
define( 'AIPF_DIR', plugin_dir_path( __FILE__ ) );
define( 'AIPF_URL', plugin_dir_url( __FILE__ ) );

// The Anthropic SDK is installed with Composer. Without vendor/ the plugin can't call Claude.
if ( ! file_exists( AIPF_DIR . 'vendor/autoload.php' ) ) {
	add_action(
		'admin_notices',
		static function () {
			if ( current_user_can( 'activate_plugins' ) ) {
				echo '<div class="notice notice-error"><p>'
					. esc_html__( 'AI Photo Feedback: dependencies are missing. Run "composer install --no-dev" in the plugin folder.', 'ai-photo-feedback' )
					. '</p></div>';
			}
		}
	);
	return;
}

require_once AIPF_DIR . 'vendor/autoload.php';
require_once AIPF_DIR . 'includes/class-aipf-settings.php';
require_once AIPF_DIR . 'includes/class-aipf-feedback-service.php';
require_once AIPF_DIR . 'includes/class-aipf-usage-log.php';
require_once AIPF_DIR . 'includes/class-aipf-rest-controller.php';
require_once AIPF_DIR . 'includes/class-aipf-shortcode.php';
require_once AIPF_DIR . 'includes/class-aipf-users-column.php';

add_action(
	'init',
	static function () {
		load_plugin_textdomain( 'ai-photo-feedback', false, dirname( plugin_basename( AIPF_FILE ) ) . '/languages' );
	}
);

register_deactivation_hook( __FILE__, array( 'AIPF_Usage_Log', 'unschedule' ) );

AIPF_Settings::init();
AIPF_Rest_Controller::init();
AIPF_Shortcode::init();
AIPF_Usage_Log::init();
if ( is_admin() ) {
	AIPF_Users_Column::init();
}
