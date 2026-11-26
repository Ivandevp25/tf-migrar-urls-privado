<?php
/**
 * Plugin Name: Migrar URLs
 * Description: Rastrea un dominio antiguo en páginas, Elementor, menús, ajustes, el código del tema y los plugins, y lo cambia por el nuevo conservando el resto de cada URL. Con respaldo descargable, historial y corrección al vuelo.
 * Version: 1.1.0
 * Requires at least: 6.0
 * Requires PHP: 7.4
 * Author: Transforma
 * Text Domain: tf-migrar-urls
 *
 * @package TF_Migrar_URLs
 */

defined( 'ABSPATH' ) || exit;

define( 'TFMU_VERSION', '1.1.0' );
define( 'TFMU_FILE', __FILE__ );
define( 'TFMU_DIR', plugin_dir_path( __FILE__ ) );
define( 'TFMU_URL', plugin_dir_url( __FILE__ ) );

require_once TFMU_DIR . 'includes/class-tfmu-replacer.php';
require_once TFMU_DIR . 'includes/class-tfmu-store.php';
require_once TFMU_DIR . 'includes/class-tfmu-scanner.php';
require_once TFMU_DIR . 'includes/class-tfmu-migrator.php';
require_once TFMU_DIR . 'includes/class-tfmu-runtime.php';
require_once TFMU_DIR . 'includes/class-tfmu-shadow.php';
require_once TFMU_DIR . 'includes/class-tfmu-admin.php';

register_activation_hook( __FILE__, array( 'TFMU_Store', 'install' ) );

TFMU_Shadow::boot();
TFMU_Runtime::boot();
if ( is_admin() ) {
	TFMU_Admin::boot();
}
