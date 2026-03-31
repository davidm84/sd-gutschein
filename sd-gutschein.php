<?php
/**
 * Plugin Name: SD Gutschein
 * Plugin URI:  https://sandavdesigns.de
 * Description: WooCommerce Gutschein-Plugin – nach Zahlung wird automatisch ein Gutscheincode erzeugt und ein druckfertiges PDF (A4/A5/A6) per E-Mail verschickt.
 * Version:     1.4.0
 * Author:      SandavDesigns
 * Author URI:  https://sandavdesigns.de
 * Text Domain: sd-gutschein
 * Domain Path: /languages
 * Requires at least: 6.0
 * Requires PHP:      8.0
 * WC requires at least: 7.0
 * WC tested up to:      8.9
 */

if ( ! defined( 'ABSPATH' ) ) exit;

define( 'SD_GUTSCHEIN_VERSION', '1.4.0' );
define( 'SD_GUTSCHEIN_DIR',     plugin_dir_path( __FILE__ ) );
define( 'SD_GUTSCHEIN_URL',     plugin_dir_url( __FILE__ ) );
define( 'SD_GUTSCHEIN_SLUG',    'sd-gutschein' );

// ── Lizenz-Checker ────────────────────────────────────────────────────────────
require_once SD_GUTSCHEIN_DIR . 'class-license-checker.php';

$sd_gutschein_license = new Plugin_License_Checker( [
    'plugin_slug'    => SD_GUTSCHEIN_SLUG,
    'license_server' => 'https://sandavdesigns.de/wp-json/license-server/v1/verify',
    'option_key'     => 'sd_gutschein_license_key',
    'check_interval' => DAY_IN_SECONDS * 3,
] );

// ── WooCommerce HPOS-Kompatibilität ───────────────────────────────────────────
add_action( 'before_woocommerce_init', function () {
    if ( class_exists( \Automattic\WooCommerce\Utilities\FeaturesUtil::class ) ) {
        \Automattic\WooCommerce\Utilities\FeaturesUtil::declare_compatibility(
            'custom_order_tables', __FILE__, true
        );
    }
} );

// ── Plugin laden ──────────────────────────────────────────────────────────────
add_action( 'plugins_loaded', function () use ( $sd_gutschein_license ) {

    if ( ! class_exists( 'WooCommerce' ) ) {
        add_action( 'admin_notices', function () {
            echo '<div class="notice notice-error"><p>';
            esc_html_e( 'SD Gutschein benötigt WooCommerce.', 'sd-gutschein' );
            echo '</p></div>';
        } );
        return;
    }

    // Lizenz im Hintergrund prüfen (gecacht via Transient, echte Anfrage nur alle 3 Tage)
    $sd_gutschein_license->is_valid();

    // Immer laden – statische Methoden werden auch auf dem Frontend benötigt
    require_once SD_GUTSCHEIN_DIR . 'includes/class-sd-gutschein-pdf.php';
    require_once SD_GUTSCHEIN_DIR . 'includes/class-sd-gutschein-product.php';
    require_once SD_GUTSCHEIN_DIR . 'includes/class-sd-gutschein-order.php';

    // Admin-Hooks nur auf echten Admin-Seiten (nicht bei AJAX/Frontend)
    if ( is_admin() && ! ( defined( 'DOING_AJAX' ) && DOING_AJAX ) ) {
        require_once SD_GUTSCHEIN_DIR . 'includes/class-sd-gutschein-admin.php';
        new SD_Gutschein_Admin();
        new SD_Gutschein_Product();
    }

    // Checkout-Felder immer aktiv (Lizenz steuert nur erweiterte Features)
    require_once SD_GUTSCHEIN_DIR . 'includes/class-sd-gutschein-checkout.php';
    new SD_Gutschein_Checkout();
    new SD_Gutschein_Order();
} );

// ── Aktivierungs-Hook ─────────────────────────────────────────────────────────
register_activation_hook( __FILE__, function () {
    $defaults = [
        'sd_gutschein_pdf_format'    => 'A4',
        'sd_gutschein_validity'      => '12',
        'sd_gutschein_footer_text'   => get_bloginfo( 'name' ),
        'sd_gutschein_color_primary' => '#1e508c',
        'sd_gutschein_color_accent'  => '#c8a83c',
        'sd_gutschein_email_subject' => 'Ihr Gutschein – {code}',
        'sd_gutschein_email_body'    => "Vielen Dank für Ihren Kauf!\n\nIm Anhang finden Sie Ihren Gutschein als PDF zum Ausdrucken.\n\nIhr Gutscheincode: {code}\n\nGültig bis: {validity}\n\nViel Freude damit!",
        'sd_gutschein_bg_image_id'   => '',
    ];
    foreach ( $defaults as $key => $value ) {
        if ( get_option( $key ) === false ) {
            add_option( $key, $value );
        }
    }
} );
