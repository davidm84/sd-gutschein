<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Checkout-Felder für Gutschein-Produkte.
 *
 * Kompatibel mit: Standard WooCommerce, Elementor Pro Checkout-Widget
 *
 * Rendering:    woocommerce_after_checkout_billing_form
 * Validierung:  woocommerce_checkout_process
 * Speichern:    woocommerce_checkout_create_order (HPOS-kompatibel)
 */
class SD_Gutschein_Checkout {

    public function __construct() {
        // Felder direkt nach Rechnungsadresse
        add_action( 'woocommerce_after_checkout_billing_form', [ $this, 'render_fields' ] );

        // Pflichtfeld-Validierung
        add_action( 'woocommerce_checkout_process', [ $this, 'validate_fields' ] );

        // Speichern (HPOS-kompatibel)
        add_action( 'woocommerce_checkout_create_order', [ $this, 'save_fields' ], 10, 2 );

        // Backend-Anzeige in der Bestellung
        add_action( 'woocommerce_admin_order_data_after_billing_address', [ $this, 'show_in_order' ] );

        // Resend-Handler
        add_action( 'admin_post_sd_gutschein_resend', [ $this, 'handle_resend' ] );
        add_action( 'admin_notices', [ $this, 'resend_notice' ] );

        // E-Mail
        add_action( 'woocommerce_email_order_meta', [ $this, 'show_in_email' ], 10, 3 );
    }

    // ── Felder im Checkout rendern ────────────────────────────────────────────

    public function render_fields(): void {
        if ( ! SD_Gutschein_Product::cart_has_gutschein() ) return;

        $recipient = isset( $_POST['sd_gutschein_recipient'] )
            ? sanitize_text_field( wp_unslash( $_POST['sd_gutschein_recipient'] ) ) : '';
        $message   = isset( $_POST['sd_gutschein_message'] )
            ? sanitize_textarea_field( wp_unslash( $_POST['sd_gutschein_message'] ) ) : '';
        ?>
        <div class="sd-gutschein-section" style="
            margin-top: 28px;
            background: #fffbf0;
            border: 2px solid #f9a825;
            border-radius: 6px;
            padding: 20px 20px 12px;
        ">
            <p style="
                margin: 0 0 16px;
                font-weight: 700;
                font-size: 1em;
                display: flex;
                align-items: center;
                gap: 8px;
            ">
                <span style="font-size:1.3em;">🎁</span>
                <?php esc_html_e( 'Gutschein-Details', 'sd-gutschein' ); ?>
                <span style="font-size:0.8em;font-weight:400;color:#b45309;">
                    &mdash; <?php esc_html_e( 'Bitte ausfüllen', 'sd-gutschein' ); ?>
                </span>
            </p>

            <p class="form-row form-row-wide validate-required" style="margin-bottom:14px;">
                <label for="sd_gutschein_recipient" style="font-weight:600;">
                    <?php esc_html_e( 'Empfänger Name', 'sd-gutschein' ); ?>
                    <abbr class="required" title="<?php esc_attr_e( 'Pflichtfeld', 'sd-gutschein' ); ?>">*</abbr>
                </label>
                <input type="text"
                       class="input-text"
                       name="sd_gutschein_recipient"
                       id="sd_gutschein_recipient"
                       placeholder="<?php esc_attr_e( 'z. B. Maria Musterfrau', 'sd-gutschein' ); ?>"
                       value="<?php echo esc_attr( $recipient ); ?>">
            </p>

            <p class="form-row form-row-wide" style="margin-bottom:0;">
                <label for="sd_gutschein_message">
                    <?php esc_html_e( 'Persönliche Nachricht (optional)', 'sd-gutschein' ); ?>
                </label>
                <textarea name="sd_gutschein_message"
                          id="sd_gutschein_message"
                          class="input-text"
                          placeholder="<?php esc_attr_e( 'Hier können Sie eine persönliche Nachricht hinterlassen…', 'sd-gutschein' ); ?>"
                          maxlength="150"
                          rows="3"
                          style="width:100%;resize:vertical;"><?php echo esc_textarea( $message ); ?></textarea>
                <span style="font-size:0.8em;color:#888;"><?php esc_html_e( 'Max. 150 Zeichen', 'sd-gutschein' ); ?></span>
            </p>
        </div>
        <?php
    }

    // ── Validierung ───────────────────────────────────────────────────────────

    public function validate_fields(): void {
        if ( ! SD_Gutschein_Product::cart_has_gutschein() ) return;

        $recipient = isset( $_POST['sd_gutschein_recipient'] )
            ? trim( sanitize_text_field( wp_unslash( $_POST['sd_gutschein_recipient'] ) ) ) : '';

        if ( $recipient === '' ) {
            wc_add_notice(
                __( 'Bitte gib den Namen des Gutschein-Empfängers an.', 'sd-gutschein' ),
                'error'
            );
        }
    }

    // ── Speichern ─────────────────────────────────────────────────────────────

    public function save_fields( \WC_Order $order, array $data ): void {
        if ( ! empty( $_POST['sd_gutschein_recipient'] ) ) {
            $order->update_meta_data(
                '_sd_gutschein_recipient',
                sanitize_text_field( wp_unslash( $_POST['sd_gutschein_recipient'] ) )
            );
        }
        if ( isset( $_POST['sd_gutschein_message'] ) ) {
            $order->update_meta_data(
                '_sd_gutschein_message',
                sanitize_textarea_field( wp_unslash( $_POST['sd_gutschein_message'] ) )
            );
        }
    }

    // ── Backend: Anzeige in der Bestellung ────────────────────────────────────

    public function show_in_order( \WC_Order $order ): void {
        $recipient = $order->get_meta( '_sd_gutschein_recipient' );
        $message   = $order->get_meta( '_sd_gutschein_message' );
        $codes     = $order->get_meta( '_sd_gutschein_codes' )
                   ?: $order->get_meta( '_sd_gutschein_code' );

        if ( ! $recipient ) return;

        $resend_url = wp_nonce_url(
            admin_url( 'admin-post.php?action=sd_gutschein_resend&order_id=' . $order->get_id() ),
            'sd_gutschein_resend_' . $order->get_id()
        );
        ?>
        <div class="sd-gutschein-order-meta" style="margin-top:16px;padding:12px 14px;background:#f0f7f4;border:1px solid #b2d4c8;border-radius:4px;">
            <h4 style="margin:0 0 10px;color:#537867;font-size:11px;font-weight:700;text-transform:uppercase;letter-spacing:.6px;">
                🎁 SD Gutschein
            </h4>
            <p style="margin:4px 0;font-size:13px;"><strong><?php esc_html_e( 'Empfänger:', 'sd-gutschein' ); ?></strong> <?php echo esc_html( $recipient ); ?></p>
            <?php if ( $message ) : ?>
                <p style="margin:4px 0;font-size:13px;"><strong><?php esc_html_e( 'Nachricht:', 'sd-gutschein' ); ?></strong> <?php echo esc_html( $message ); ?></p>
            <?php endif; ?>
            <?php if ( $codes ) : ?>
                <p style="margin:8px 0 4px;font-size:13px;"><strong><?php esc_html_e( 'Code(s):', 'sd-gutschein' ); ?></strong></p>
                <?php foreach ( explode( ', ', $codes ) as $c ) : ?>
                    <code style="background:#fff;padding:3px 10px;border:1px solid #b2d4c8;display:inline-block;margin:2px 0;letter-spacing:2px;font-size:13px;border-radius:3px;"><?php echo esc_html( trim( $c ) ); ?></code><br>
                <?php endforeach; ?>
            <?php endif; ?>
            <div style="margin-top:12px;border-top:1px solid #b2d4c8;padding-top:10px;">
                <a href="<?php echo esc_url( $resend_url ); ?>"
                   class="button button-secondary"
                   style="font-size:12px;"
                   onclick="return confirm('<?php esc_attr_e( 'Gutschein-E-Mail erneut an den Käufer senden?', 'sd-gutschein' ); ?>');">
                    📧 <?php esc_html_e( 'Gutschein-Mail erneut senden', 'sd-gutschein' ); ?>
                </a>
            </div>
        </div>
        <?php
    }

    // ── Admin-Notice nach Resend ──────────────────────────────────────────────

    public function resend_notice(): void {
        $status = $_GET['sd_resend'] ?? '';
        if ( ! $status ) return;
        if ( $status === 'success' ) {
            echo '<div class="notice notice-success is-dismissible"><p>' .
                 esc_html__( 'Gutschein-E-Mail wurde erneut gesendet.', 'sd-gutschein' ) .
                 '</p></div>';
        } else {
            echo '<div class="notice notice-error is-dismissible"><p>' .
                 esc_html__( 'Fehler: E-Mail konnte nicht gesendet werden.', 'sd-gutschein' ) .
                 '</p></div>';
        }
    }

    // ── Resend-Handler ────────────────────────────────────────────────────────

    public function handle_resend(): void {
        if ( ! current_user_can( 'manage_woocommerce' ) ) wp_die( 'Kein Zugriff.' );

        $order_id = absint( $_GET['order_id'] ?? 0 );
        check_admin_referer( 'sd_gutschein_resend_' . $order_id );

        $ok = SD_Gutschein_Order::resend( $order_id );

        $order = wc_get_order( $order_id );
        $redirect = $order ? $order->get_edit_order_url() : admin_url( 'admin.php?page=wc-orders' );

        $redirect = add_query_arg(
            'sd_resend',
            $ok ? 'success' : 'error',
            $redirect
        );

        wp_safe_redirect( $redirect );
        exit;
    }

    // ── E-Mail ────────────────────────────────────────────────────────────────

    public function show_in_email( \WC_Order $order, bool $sent_to_admin, bool $plain_text ): void {
        $recipient = $order->get_meta( '_sd_gutschein_recipient' );
        if ( ! $recipient ) return;

        $codes = $order->get_meta( '_sd_gutschein_codes' ) ?: $order->get_meta( '_sd_gutschein_code' );

        if ( $plain_text ) {
            echo "\n" . __( 'Gutschein-Empfänger: ', 'sd-gutschein' ) . $recipient . "\n";
            if ( $codes ) echo __( 'Code(s): ', 'sd-gutschein' ) . $codes . "\n";
        } else {
            echo '<h2>' . esc_html__( 'Ihr Gutschein', 'sd-gutschein' ) . '</h2>';
            echo '<p><strong>' . esc_html__( 'Empfänger: ', 'sd-gutschein' ) . '</strong>' . esc_html( $recipient ) . '</p>';
            if ( $codes ) {
                echo '<p><strong>' . esc_html__( 'Code(s): ', 'sd-gutschein' ) . '</strong><code>' . esc_html( $codes ) . '</code></p>';
                echo '<p>' . esc_html__( 'Das PDF finden Sie im Anhang.', 'sd-gutschein' ) . '</p>';
            }
        }
    }
}
