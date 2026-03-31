<?php
if ( ! defined( 'ABSPATH' ) ) exit;

class SD_Gutschein_Admin {

    public function __construct() {
        add_action( 'admin_menu',            [ $this, 'add_menu' ] );
        add_action( 'admin_init',            [ $this, 'register_settings' ] );
        add_action( 'admin_enqueue_scripts', [ $this, 'enqueue_assets' ] );
        add_action( 'admin_post_sd_gutschein_preview',  [ $this, 'handle_preview' ] );
        add_action( 'admin_post_sd_gutschein_template', [ $this, 'handle_template' ] );
    }

    // ── Menü ─────────────────────────────────────────────────────────────────

    public function add_menu(): void {
        add_submenu_page(
            'sd-plugins',
            'SD Gutschein – Einstellungen',
            'SD Gutschein',
            'manage_options',
            'sd-gutschein-settings',
            [ $this, 'render_page' ]
        );
    }

    // ── Assets ───────────────────────────────────────────────────────────────

    public function enqueue_assets( string $hook ): void {
        if ( strpos( $hook, 'sd-gutschein-settings' ) === false ) return;

        wp_enqueue_style( 'sd-gutschein-admin', SD_GUTSCHEIN_URL . 'assets/css/sd-gutschein.css', [], SD_GUTSCHEIN_VERSION );
        wp_enqueue_style( 'wp-color-picker' );
        wp_enqueue_script( 'wp-color-picker' );
        wp_enqueue_media();

        wp_add_inline_script( 'wp-color-picker', <<<'JS'
jQuery(function($){
    $(".sd-color-picker").wpColorPicker();

    // Tab-Switching
    $(".sd-tab-btn").on("click", function(){
        $(".sd-tab-btn").removeClass("active");
        $(".sd-tab-content").removeClass("active");
        $(this).addClass("active");
        $("#sd-tab-" + $(this).data("tab")).addClass("active");
    });

    // Generischer Media-Upload-Handler
    function makeMediaFrame(idField, previewEl, removeBtn) {
        var frame;
        $(idField).closest("td").find(".sd-upload-btn").on("click", function(e){
            e.preventDefault();
            if (!frame) {
                frame = wp.media({ title: "Bild auswählen", button: { text: "Auswählen" }, multiple: false });
                frame.on("select", function(){
                    var att = frame.state().get("selection").first().toJSON();
                    $(idField).val(att.id);
                    $(previewEl).html('<img src="' + att.url + '" style="max-width:240px;border-radius:4px;border:1px solid #ddd;margin-top:8px;display:block">');
                    $(removeBtn).show();
                });
            }
            frame.open();
        });
        $(removeBtn).on("click", function(e){
            e.preventDefault();
            $(idField).val("");
            $(previewEl).html("");
            $(this).hide();
        });
    }

    makeMediaFrame("#sd_gutschein_logo_id",   "#sd-logo-preview",   "#sd-logo-remove");
    makeMediaFrame("#sd_gutschein_bg_image_id","#sd-bg-preview",     "#sd-bg-remove");
});
JS
        );
    }

    // ── Einstellungen registrieren ────────────────────────────────────────────

    public function register_settings(): void {
        $opts = [
            'sd_gutschein_validity'      => 'absint',
            'sd_gutschein_footer_text'   => 'sanitize_text_field',
            'sd_gutschein_color_primary' => 'sanitize_hex_color',
            'sd_gutschein_color_accent'  => 'sanitize_hex_color',
            'sd_gutschein_logo_id'       => 'absint',
            'sd_gutschein_bg_image_id'   => 'absint',
            'sd_gutschein_bg_opacity'    => 'absint',
            'sd_gutschein_email_subject' => 'sanitize_text_field',
            'sd_gutschein_email_body'    => 'sanitize_textarea_field',
        ];
        foreach ( $opts as $key => $cb ) {
            register_setting( 'sd_gutschein_group', $key, [ 'sanitize_callback' => $cb ] );
        }
    }

    // ── Seite ─────────────────────────────────────────────────────────────────

    public function render_page(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        $validity  = get_option( 'sd_gutschein_validity', '12' );
        $footer    = get_option( 'sd_gutschein_footer_text', get_bloginfo( 'name' ) );
        $prim      = get_option( 'sd_gutschein_color_primary', '#537867' );
        $acc       = get_option( 'sd_gutschein_color_accent',  '#FFBC7D' );
        $logo_id   = (int) get_option( 'sd_gutschein_logo_id', 0 );
        $logo_url  = $logo_id ? wp_get_attachment_url( $logo_id ) : '';
        $bg_id      = (int) get_option( 'sd_gutschein_bg_image_id', 0 );
        $bg_url     = $bg_id ? wp_get_attachment_url( $bg_id ) : '';
        $bg_opacity = (int) get_option( 'sd_gutschein_bg_opacity', 15 );
        $subj      = get_option( 'sd_gutschein_email_subject', 'Ihr Gutschein – {code}' );
        $body      = get_option( 'sd_gutschein_email_body', '' );

        $url_preview  = wp_nonce_url( admin_url( 'admin-post.php?action=sd_gutschein_preview' ),  'sd_gutschein_preview' );
        $url_template = wp_nonce_url( admin_url( 'admin-post.php?action=sd_gutschein_template' ), 'sd_gutschein_template' );
        ?>
        <div class="wrap sd-gutschein-wrap">
            <h1 class="sd-page-title"><span class="sd-logo">SD</span> Gutschein &ndash; Einstellungen</h1>

            <div class="sd-card">
                <div class="sd-tab-nav">
                    <button type="button" class="sd-tab-btn active" data-tab="general">Allgemein</button>
                    <button type="button" class="sd-tab-btn" data-tab="design">PDF-Design</button>
                    <button type="button" class="sd-tab-btn" data-tab="email">E-Mail</button>
                </div>

                <form method="post" action="options.php">
                    <?php settings_fields( 'sd_gutschein_group' ); ?>

                    <!-- ── Allgemein ────────────────────────────────────────────── -->
                    <div class="sd-tab-content active" id="sd-tab-general">
                        <table class="form-table">
                            <tr>
                                <th><label for="sd_gutschein_validity">Gültigkeitsdauer</label></th>
                                <td>
                                    <select name="sd_gutschein_validity" id="sd_gutschein_validity">
                                        <?php foreach (['3'=>'3 Monate','6'=>'6 Monate','12'=>'12 Monate','24'=>'24 Monate','0'=>'Unbegrenzt'] as $v=>$l) : ?>
                                            <option value="<?php echo esc_attr($v); ?>" <?php selected($validity,$v); ?>><?php echo esc_html($l); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sd_gutschein_footer_text">Firmenname / Footer</label></th>
                                <td>
                                    <input type="text" name="sd_gutschein_footer_text" id="sd_gutschein_footer_text"
                                           value="<?php echo esc_attr($footer); ?>" class="regular-text">
                                    <p class="description">Erscheint im Footer des PDFs.</p>
                                </td>
                            </tr>
                        </table>
                    </div>

                    <!-- ── PDF-Design ─────────────────────────────────────────── -->
                    <div class="sd-tab-content" id="sd-tab-design">
                        <table class="form-table">
                            <tr>
                                <th>Logo</th>
                                <td>
                                    <input type="hidden" name="sd_gutschein_logo_id" id="sd_gutschein_logo_id" value="<?php echo esc_attr($logo_id ?: ''); ?>">
                                    <div id="sd-logo-preview">
                                        <?php if ($logo_url) : ?>
                                            <img src="<?php echo esc_url($logo_url); ?>" style="max-width:240px;border-radius:4px;border:1px solid #ddd;margin-bottom:8px;display:block">
                                        <?php endif; ?>
                                    </div>
                                    <button type="button" class="sd-upload-btn button">Logo auswählen (PNG/JPG)</button>
                                    <button type="button" id="sd-logo-remove" class="button" <?php echo $logo_id ? '' : 'style="display:none"'; ?>>Entfernen</button>
                                    <p class="description">Wird oben im Gutschein-PDF eingebettet (PNG mit Transparenz wird unterstützt).</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sd_gutschein_color_primary">Primärfarbe</label></th>
                                <td>
                                    <input type="text" name="sd_gutschein_color_primary" id="sd_gutschein_color_primary"
                                           value="<?php echo esc_attr($prim); ?>" class="sd-color-picker">
                                    <p class="description">Titel, Footer, Code-Box-Rahmen.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sd_gutschein_color_accent">Akzentfarbe</label></th>
                                <td>
                                    <input type="text" name="sd_gutschein_color_accent" id="sd_gutschein_color_accent"
                                           value="<?php echo esc_attr($acc); ?>" class="sd-color-picker">
                                    <p class="description">Trennlinie unter Logo-Bereich.</p>
                                </td>
                            </tr>
                            <tr>
                                <th>Hintergrundbild <small>(optional)</small></th>
                                <td>
                                    <input type="hidden" name="sd_gutschein_bg_image_id" id="sd_gutschein_bg_image_id" value="<?php echo esc_attr($bg_id ?: ''); ?>">
                                    <div id="sd-bg-preview">
                                        <?php if ($bg_url) : ?>
                                            <img src="<?php echo esc_url($bg_url); ?>" style="max-width:240px;border-radius:4px;border:1px solid #ddd;margin-bottom:8px;display:block">
                                        <?php endif; ?>
                                    </div>
                                    <button type="button" class="sd-upload-btn button">Hintergrundbild auswählen (JPEG)</button>
                                    <button type="button" id="sd-bg-remove" class="button" <?php echo $bg_id ? '' : 'style="display:none"'; ?>>Entfernen</button>
                                    <p class="description">Wenn gesetzt: füllt die gesamte Seite – Text wird darüber gelegt.<br>Ohne Hintergrundbild: cremefarbenes Design mit Logo und Farben.</p>
                                </td>
                            </tr>
                            <tr>
                                <th><label for="sd_gutschein_bg_opacity">Hintergrundbild-Stärke</label></th>
                                <td>
                                    <div style="display:flex;align-items:center;gap:12px">
                                        <input type="range" name="sd_gutschein_bg_opacity" id="sd_gutschein_bg_opacity"
                                               min="5" max="80" step="5"
                                               value="<?php echo esc_attr( $bg_opacity ); ?>"
                                               style="width:200px"
                                               oninput="document.getElementById('sd-bg-opacity-val').textContent=this.value+'%'">
                                        <span id="sd-bg-opacity-val" style="font-weight:600;min-width:40px"><?php echo esc_html( $bg_opacity ); ?>%</span>
                                    </div>
                                    <p class="description">5 % = kaum sichtbar &nbsp;·&nbsp; 80 % = sehr kräftig. Empfehlung: 15–40 %.</p>
                                </td>
                            </tr>
                        </table>

                        <div class="sd-preview-actions">
                            <a href="<?php echo esc_url($url_template); ?>" target="_blank" class="button button-secondary">Vorlage herunterladen (Feldpositionen)</a>
                            <a href="<?php echo esc_url($url_preview); ?>"  target="_blank" class="button button-primary">PDF-Vorschau</a>
                            <p class="description" style="margin-top:8px">
                                <strong>Vorlage:</strong> PDF mit markierten Feldpositionen – als Referenz für Canva/Design-Software.<br>
                                <strong>Vorschau:</strong> Fertiger Gutschein mit Logo + aktuellen Einstellungen.
                            </p>
                        </div>
                    </div>

                    <!-- ── E-Mail ──────────────────────────────────────────────── -->
                    <div class="sd-tab-content" id="sd-tab-email">
                        <p class="description" style="margin-bottom:16px">
                            Platzhalter: <code>{code}</code> <code>{recipient}</code> <code>{amount}</code> <code>{validity}</code> <code>{order_id}</code>
                        </p>
                        <table class="form-table">
                            <tr>
                                <th><label for="sd_gutschein_email_subject">Betreff</label></th>
                                <td><input type="text" name="sd_gutschein_email_subject" id="sd_gutschein_email_subject"
                                           value="<?php echo esc_attr($subj); ?>" class="regular-text"></td>
                            </tr>
                            <tr>
                                <th><label for="sd_gutschein_email_body">E-Mail-Text</label></th>
                                <td><textarea name="sd_gutschein_email_body" id="sd_gutschein_email_body"
                                              rows="8" class="large-text"><?php echo esc_textarea($body); ?></textarea></td>
                            </tr>
                        </table>
                    </div>

                    <div style="padding:18px 22px 22px;">
                        <?php submit_button('Einstellungen speichern', 'primary', 'submit', false); ?>
                    </div>
                </form>
            </div>
        </div>
        <?php
    }

    // ── PDF-Vorschau ──────────────────────────────────────────────────────────

    public function handle_preview(): void {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Kein Zugriff.' );
        check_admin_referer( 'sd_gutschein_preview' );

        $bg_id      = (int) get_option( 'sd_gutschein_bg_image_id', 0 );
        $bg_path    = $bg_id ? get_attached_file( $bg_id ) : '';
        $bg_opacity = (int) get_option( 'sd_gutschein_bg_opacity', 15 );
        $logo_id   = (int) get_option( 'sd_gutschein_logo_id', 0 );
        $logo_path = $logo_id ? get_attached_file( $logo_id ) : '';

        $pdf = SD_Gutschein_PDF::generate( [
            'recipient'     => 'Maria Musterfrau',
            'amount'        => '50,00 €',
            'code'          => 'DEMO-1234-ABCD-5678',
            'message'       => 'Herzlichen Glückwunsch!',
            'validity'      => SD_Gutschein_Order::calc_validity_date(),
            'company'       => get_option( 'sd_gutschein_footer_text', get_bloginfo( 'name' ) ),
            'color_primary' => get_option( 'sd_gutschein_color_primary', '#537867' ),
            'color_accent'  => get_option( 'sd_gutschein_color_accent',  '#FFBC7D' ),
            'bg_path'       => ( $bg_path   && file_exists( $bg_path ) )   ? $bg_path   : '',
            'logo_path'     => ( $logo_path && file_exists( $logo_path ) ) ? $logo_path : '',
            'bg_opacity'    => $bg_opacity,
        ] );

        $this->output_pdf( $pdf, 'gutschein-vorschau.pdf' );
    }

    public function handle_template(): void {
        if ( ! current_user_can( 'manage_options' ) ) wp_die( 'Kein Zugriff.' );
        check_admin_referer( 'sd_gutschein_template' );

        $pdf = SD_Gutschein_PDF::generate_template();
        $this->output_pdf( $pdf, 'gutschein-vorlage-din-lang.pdf' );
    }

    private function output_pdf( string $pdf, string $filename ): void {
        header( 'Content-Type: application/pdf' );
        header( 'Content-Disposition: inline; filename="' . $filename . '"' );
        header( 'Content-Length: ' . strlen( $pdf ) );
        header( 'Cache-Control: no-cache' );
        echo $pdf; // phpcs:ignore
        exit;
    }
}
