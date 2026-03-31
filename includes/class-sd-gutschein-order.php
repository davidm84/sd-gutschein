<?php
if ( ! defined( 'ABSPATH' ) ) exit;

/**
 * Verarbeitung nach erfolgreicher Zahlung.
 *
 * Pro Gutschein-Artikel (und pro Menge) wird:
 *  – ein eindeutiger Code generiert
 *  – ein WooCommerce-Coupon angelegt
 *  – ein PDF erstellt
 * Alle PDFs werden in einer E-Mail an den Käufer gesendet.
 */
class SD_Gutschein_Order {

    public function __construct() {
        add_action( 'woocommerce_payment_complete',        [ $this, 'process' ] );
        add_action( 'woocommerce_order_status_completed',  [ $this, 'process' ] );
        add_action( 'woocommerce_order_status_processing', [ $this, 'process' ] );
    }

    // ── Hauptverarbeitung ─────────────────────────────────────────────────────

    public function process( int $order_id ): void {
        // Doppelte Ausführung verhindern
        if ( get_post_meta( $order_id, '_sd_gutschein_processed', true ) === 'yes' ) return;

        $order = wc_get_order( $order_id );
        if ( ! $order ) return;

        $recipient = $order->get_meta( '_sd_gutschein_recipient' )
            ?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $message   = $order->get_meta( '_sd_gutschein_message' ) ?: '';
        $company   = get_option( 'sd_gutschein_footer_text', get_bloginfo( 'name' ) );
        $logo_id    = (int) get_option( 'sd_gutschein_logo_id', 0 );
        $logo_path  = $logo_id ? get_attached_file( $logo_id ) : '';
        $bg_id      = (int) get_option( 'sd_gutschein_bg_image_id', 0 );
        $bg_path    = $bg_id ? get_attached_file( $bg_id ) : '';
        $bg_opacity = (int) get_option( 'sd_gutschein_bg_opacity', 15 );

        $vouchers    = [];   // [ ['code'=>..., 'amount'=>..., 'pdf_file'=>...], ... ]
        $all_codes   = [];

        foreach ( $order->get_items() as $item ) {
            /** @var WC_Order_Item_Product $item */
            $product_id = $item->get_product_id();

            if ( ! SD_Gutschein_Product::is_gutschein( $product_id ) ) continue;

            $qty         = max( 1, (int) $item->get_quantity() );

            // Produktpreis direkt vom Produkt holen (verhindert 0,00 bei Rabatten/Coupons)
            $product     = $item->get_product();
            $unit_amount = $product ? (float) $product->get_price() : ( (float) $item->get_subtotal() / $qty );
            if ( $unit_amount <= 0 ) {
                $unit_amount = (float) $item->get_subtotal() / $qty;
            }

            // HTML-Entities (z. B. &nbsp; &euro;) sauber in Klartext umwandeln
            // \xC2\xA0 = UTF-8 non-breaking space → normales Leerzeichen (verhindert "Â" im PDF)
            $amount_fmt  = str_replace( "\xC2\xA0", ' ', html_entity_decode(
                strip_tags( wc_price( $unit_amount ) ),
                ENT_QUOTES | ENT_HTML5,
                'UTF-8'
            ) );
            $validity     = self::calc_validity_date();

            for ( $i = 0; $i < $qty; $i++ ) {
                $code = $this->generate_code();

                // Coupon anlegen
                $coupon_id = $this->create_coupon( $code, $unit_amount, $validity, $order_id );
                if ( $coupon_id ) {
                    $order->update_meta_data( '_sd_gutschein_coupon_id_' . $code, $coupon_id );
                }

                // PDF generieren
                $pdf_data = SD_Gutschein_PDF::generate( [
                    'recipient'     => $recipient,
                    'amount'        => $amount_fmt,
                    'code'          => $code,
                    'message'       => $message,
                    'validity'      => $validity,
                    'company'       => $company,
                    'color_primary' => get_option( 'sd_gutschein_color_primary', '#537867' ),
                    'color_accent'  => get_option( 'sd_gutschein_color_accent',  '#FFBC7D' ),
                    'bg_path'       => ( $bg_path   && file_exists( $bg_path ) )   ? $bg_path   : '',
                    'logo_path'     => ( $logo_path && file_exists( $logo_path ) ) ? $logo_path : '',
                    'bg_opacity'    => $bg_opacity,
                ] );

                // Temp-Datei
                $tmp_file = get_temp_dir() . 'gutschein-' . $order_id . '-' . sanitize_file_name( $code ) . '.pdf';
                file_put_contents( $tmp_file, $pdf_data );

                $vouchers[]  = [ 'code' => $code, 'amount' => $amount_fmt, 'file' => $tmp_file ];
                $all_codes[] = $code;
            }
        }

        if ( empty( $vouchers ) ) return;

        // Codes + IDs in Bestellung speichern
        update_post_meta( $order_id, '_sd_gutschein_processed', 'yes' );
        $order->update_meta_data( '_sd_gutschein_codes', implode( ', ', $all_codes ) );
        // Kompatibilität: erstes Code auch als _sd_gutschein_code speichern
        $order->update_meta_data( '_sd_gutschein_code', $all_codes[0] );
        $order->save();

        // E-Mail senden
        $this->send_email( $order, $vouchers );

        // Temp-Dateien aufräumen
        foreach ( $vouchers as $v ) {
            if ( file_exists( $v['file'] ) ) @unlink( $v['file'] );
        }
    }

    // ── Code generieren ───────────────────────────────────────────────────────

    private function generate_code(): string {
        $chars = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789'; // ohne 0/O/1/I
        do {
            $segs = [];
            for ( $s = 0; $s < 4; $s++ ) {
                $seg = '';
                for ( $i = 0; $i < 4; $i++ ) {
                    $seg .= $chars[ random_int( 0, strlen( $chars ) - 1 ) ];
                }
                $segs[] = $seg;
            }
            $code = implode( '-', $segs );
        } while ( wc_get_coupon_id_by_code( strtolower( $code ) ) );

        return $code;
    }

    // ── Coupon anlegen ────────────────────────────────────────────────────────

    private function create_coupon( string $code, float $amount, string $expiry, int $order_id ): int {
        $coupon = new WC_Coupon();
        $coupon->set_code( strtolower( $code ) );
        $coupon->set_discount_type( 'fixed_cart' );
        $coupon->set_amount( $amount );
        $coupon->set_individual_use( true );
        $coupon->set_usage_limit( 1 );
        $coupon->set_description( sprintf( __( 'Gutschein aus Bestellung #%d', 'sd-gutschein' ), $order_id ) );

        $months = (int) get_option( 'sd_gutschein_validity', '12' );
        if ( $months > 0 ) {
            $coupon->set_date_expires( strtotime( '+' . $months . ' months' ) );
        }

        return (int) $coupon->save();
    }

    // ── E-Mail ────────────────────────────────────────────────────────────────

    private function send_email( \WC_Order $order, array $vouchers ): void {
        $to      = $order->get_billing_email();
        $count   = count( $vouchers );
        $codes   = implode( ', ', array_column( $vouchers, 'code' ) );
        $amount  = $vouchers[0]['amount'];          // erster Wert als Platzhalter
        $validity = self::calc_validity_date();
        $recipient = $order->get_meta( '_sd_gutschein_recipient' )
            ?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );

        $ph = [
            '{code}'      => $codes,
            '{recipient}' => $recipient,
            '{amount}'    => $amount,
            '{validity}'  => $validity,
            '{order_id}'  => (string) $order->get_id(),
        ];

        $subject = str_replace( array_keys( $ph ), array_values( $ph ),
            get_option( 'sd_gutschein_email_subject', 'Ihr Gutschein – {code}' )
        );
        $body = str_replace( array_keys( $ph ), array_values( $ph ),
            get_option( 'sd_gutschein_email_body',
                "Vielen Dank für Ihren Kauf!\n\nIm Anhang finden Sie " .
                ( $count > 1 ? 'Ihre ' . $count . ' Gutscheine' : 'Ihren Gutschein' ) .
                " als PDF zum Ausdrucken.\n\nViel Freude damit!"
            )
        );

        // Absender aus WooCommerce-Einstellungen (Shop-Name + Shop-E-Mail)
        $from_name  = get_option( 'woocommerce_email_from_name',    get_bloginfo( 'name' ) );
        $from_email = get_option( 'woocommerce_email_from_address', get_option( 'admin_email' ) );

        $headers = [
            'Content-Type: text/plain; charset=UTF-8',
            'From: ' . $from_name . ' <' . $from_email . '>',
            'Reply-To: ' . $from_email,
        ];
        $attachments = array_column( $vouchers, 'file' );

        wp_mail( $to, $subject, $body, $headers, $attachments );
    }

    // ── E-Mail erneut senden ──────────────────────────────────────────────────

    public static function resend( int $order_id ): bool {
        $order = wc_get_order( $order_id );
        if ( ! $order ) return false;

        $codes_str = $order->get_meta( '_sd_gutschein_codes' ) ?: $order->get_meta( '_sd_gutschein_code' );
        if ( ! $codes_str ) return false;

        $codes     = array_filter( array_map( 'trim', explode( ',', $codes_str ) ) );
        $recipient = $order->get_meta( '_sd_gutschein_recipient' )
                   ?: trim( $order->get_billing_first_name() . ' ' . $order->get_billing_last_name() );
        $message   = $order->get_meta( '_sd_gutschein_message' ) ?: '';
        $company   = get_option( 'sd_gutschein_footer_text', get_bloginfo( 'name' ) );
        $logo_id    = (int) get_option( 'sd_gutschein_logo_id', 0 );
        $logo_path  = $logo_id ? get_attached_file( $logo_id ) : '';
        $bg_id      = (int) get_option( 'sd_gutschein_bg_image_id', 0 );
        $bg_path    = $bg_id ? get_attached_file( $bg_id ) : '';
        $bg_opacity = (int) get_option( 'sd_gutschein_bg_opacity', 15 );

        $vouchers = [];

        foreach ( $codes as $code ) {
            // Betrag aus dem gespeicherten Coupon
            $coupon_id = $order->get_meta( '_sd_gutschein_coupon_id_' . $code );
            $amount    = 0.0;
            if ( $coupon_id ) {
                $coupon = new WC_Coupon( (int) $coupon_id );
                $amount = (float) $coupon->get_amount();
            }
            $amount_fmt = $amount > 0
                ? html_entity_decode( strip_tags( wc_price( $amount ) ), ENT_QUOTES | ENT_HTML5, 'UTF-8' )
                : '';

            $validity = self::calc_validity_date();

            $pdf_data = SD_Gutschein_PDF::generate( [
                'recipient'     => $recipient,
                'amount'        => $amount_fmt,
                'code'          => $code,
                'message'       => $message,
                'validity'      => $validity,
                'company'       => $company,
                'color_primary' => get_option( 'sd_gutschein_color_primary', '#537867' ),
                'color_accent'  => get_option( 'sd_gutschein_color_accent',  '#FFBC7D' ),
                'bg_path'       => ( $bg_path   && file_exists( $bg_path ) )   ? $bg_path   : '',
                'logo_path'     => ( $logo_path && file_exists( $logo_path ) ) ? $logo_path : '',
                'bg_opacity'    => $bg_opacity,
            ] );

            $tmp_file = get_temp_dir() . 'gutschein-resend-' . $order_id . '-' . sanitize_file_name( $code ) . '.pdf';
            file_put_contents( $tmp_file, $pdf_data );
            $vouchers[] = [ 'code' => $code, 'amount' => $amount_fmt, 'file' => $tmp_file ];
        }

        if ( empty( $vouchers ) ) return false;

        ( new self() )->send_email( $order, $vouchers );

        foreach ( $vouchers as $v ) {
            if ( file_exists( $v['file'] ) ) @unlink( $v['file'] );
        }

        $order->add_order_note( __( 'Gutschein-E-Mail wurde erneut gesendet.', 'sd-gutschein' ) );
        return true;
    }

    // ── Ablaufdatum ───────────────────────────────────────────────────────────

    public static function calc_validity_date(): string {
        $months = (int) get_option( 'sd_gutschein_validity', '12' );
        if ( $months <= 0 ) return __( 'Unbegrenzt gültig', 'sd-gutschein' );
        return date_i18n( get_option( 'date_format' ), strtotime( '+' . $months . ' months' ) );
    }
}
