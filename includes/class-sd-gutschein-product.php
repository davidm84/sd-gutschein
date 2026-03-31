<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Produkt-Meta: markiert ein WooCommerce-Produkt als Gutschein-Produkt.
 * Im Produkteditor erscheint ein Bereich "SD Gutschein" mit einer Checkbox.
 */
class SD_Gutschein_Product {

    public function __construct() {
        add_action( 'woocommerce_product_options_general_product_data', [ $this, 'render_meta_box' ] );
        add_action( 'woocommerce_process_product_meta',                  [ $this, 'save_meta' ] );
        add_filter( 'woocommerce_product_data_tabs',                     [ $this, 'add_product_tab' ] );
        add_action( 'woocommerce_product_data_panels',                   [ $this, 'render_product_tab_panel' ] );
    }

    // ── Tab im Produkt-Editor ─────────────────────────────────────────────────

    public function add_product_tab( array $tabs ): array {
        $tabs['sd_gutschein'] = [
            'label'  => __( 'SD Gutschein', 'sd-gutschein' ),
            'target' => 'sd_gutschein_product_data',
            'class'  => [],
        ];
        return $tabs;
    }

    public function render_product_tab_panel(): void {
        global $post;
        $is_gutschein = get_post_meta( $post->ID, '_sd_gutschein_product', true );
        ?>
        <div id="sd_gutschein_product_data" class="panel woocommerce_options_panel">
            <div class="options_group">
                <?php
                woocommerce_wp_checkbox( [
                    'id'          => '_sd_gutschein_product',
                    'label'       => __( 'Als Gutschein-Produkt markieren', 'sd-gutschein' ),
                    'description' => __( 'Nach Zahlung wird automatisch ein Gutscheincode erzeugt und ein PDF per E-Mail versendet.', 'sd-gutschein' ),
                    'value'       => $is_gutschein,
                    'cbvalue'     => 'yes',
                ] );
                ?>
            </div>
            <div class="options_group" style="padding:12px 12px 0;">
                <p style="color:#555;font-size:13px;">
                    <?php esc_html_e( 'Tipp: Erstelle das Produkt als "Virtuelles Produkt", damit kein Versand berechnet wird.', 'sd-gutschein' ); ?>
                </p>
            </div>
        </div>
        <?php
    }

    // ── Speichern ─────────────────────────────────────────────────────────────

    public function render_meta_box(): void {
        // Kein eigenes Meta in der allgemeinen Ansicht – Tab ist ausreichend
    }

    public function save_meta( int $post_id ): void {
        $value = isset( $_POST['_sd_gutschein_product'] ) ? 'yes' : 'no';
        update_post_meta( $post_id, '_sd_gutschein_product', $value );
    }

    // ── Hilfsfunktion: Ist Produkt ein Gutschein? ─────────────────────────────

    public static function is_gutschein( int $product_id ): bool {
        return get_post_meta( $product_id, '_sd_gutschein_product', true ) === 'yes';
    }

    /**
     * Prüft ob der aktuelle Warenkorb mindestens ein Gutschein-Produkt enthält.
     */
    public static function cart_has_gutschein(): bool {
        if ( ! WC()->cart ) return false;
        foreach ( WC()->cart->get_cart() as $item ) {
            if ( self::is_gutschein( $item['product_id'] ) ) return true;
        }
        return false;
    }
}
