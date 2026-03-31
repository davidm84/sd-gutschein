<?php
/**
 * Plugin License Checker
 *
 * Einbinden in jedes deiner Plugins:
 *
 *   require_once plugin_dir_path(__FILE__) . 'class-license-checker.php';
 *
 *   $license = new Plugin_License_Checker([
 *       'plugin_slug'    => 'mein-woo-plugin',
 *       'license_server' => 'https://deine-seite.de/wp-json/license-server/v1/verify',
 *       'option_key'     => 'mein_woo_plugin_license',
 *       'check_interval' => DAY_IN_SECONDS * 3,   // alle 3 Tage prüfen
 *   ]);
 *
 *   if ( ! $license->is_valid() ) {
 *       return; // Plugin nicht initialisieren
 *   }
 */

if ( ! defined( 'ABSPATH' ) ) exit;

if ( ! class_exists( 'Plugin_License_Checker' ) ) :

class Plugin_License_Checker {

    private $config;
    private $transient_key;
    private $option_key;

    public function __construct( array $config ) {
        $this->config        = wp_parse_args( $config, [
            'plugin_slug'    => '',
            'license_server' => '',
            'option_key'     => 'plugin_license_key',
            'check_interval' => DAY_IN_SECONDS * 3,
        ] );
        $this->option_key    = $this->config['option_key'];
        $this->transient_key = 'plc_status_' . md5( $this->config['plugin_slug'] );

        add_action( 'admin_menu',    [ $this, 'add_license_page' ] );
        add_action( 'admin_notices', [ $this, 'show_notices' ] );
        add_action( 'admin_init',    [ $this, 'handle_save' ] );
    }

    // ─── Public API ──────────────────────────────────────────────────────────

    /**
     * Prüft ob die Lizenz gültig ist (aus Cache oder frisch vom Server).
     */
    public function is_valid(): bool {
        $cached = get_transient( $this->transient_key );

        if ( $cached !== false ) {
            return $cached === 'valid';
        }

        return $this->verify_now();
    }

    /**
     * Erzwingt eine frische Prüfung am Server.
     */
    public function verify_now(): bool {
        $key = get_option( $this->option_key, '' );

        if ( ! $key ) {
            delete_transient( $this->transient_key );
            return false;
        }

        $domain = $this->get_domain();
        $result = $this->remote_verify( $key, $domain );

        if ( is_wp_error( $result ) ) {
            // Bei Netzwerkfehler: alten Cache verlängern statt sperren
            $old = get_transient( $this->transient_key );
            if ( $old === 'valid' ) {
                set_transient( $this->transient_key, 'valid', HOUR_IN_SECONDS * 12 );
                return true;
            }
            return false;
        }

        $valid = (bool) ( $result['valid'] ?? false );
        set_transient(
            $this->transient_key,
            $valid ? 'valid' : 'invalid',
            $this->config['check_interval']
        );

        update_option( $this->option_key . '_last_result', $result );

        return $valid;
    }

    // ─── License settings page ───────────────────────────────────────────────

    public function add_license_page(): void {
        $slug  = $this->config['plugin_slug'];
        $title = 'Lizenz: ' . $slug;

        add_options_page(
            $title,
            $title,
            'manage_options',
            'plc-license-' . $slug,
            [ $this, 'render_license_page' ]
        );
    }

    public function render_license_page(): void {
        $slug         = $this->config['plugin_slug'];
        $key          = get_option( $this->option_key, '' );
        $last_result  = get_option( $this->option_key . '_last_result', [] );
        $nonce_action = 'plc_save_' . $slug;
        ?>
        <div class="wrap">
            <h1>🔑 Plugin-Lizenz: <code><?php echo esc_html( $slug ); ?></code></h1>

            <form method="post" action="options.php">
                <?php settings_fields( 'plc_group_' . $slug ); ?>
                <table class="form-table">
                    <tr>
                        <th><label for="plc_key">Lizenzschlüssel</label></th>
                        <td>
                            <input
                                type="text"
                                id="plc_key"
                                name="<?php echo esc_attr( $this->option_key ); ?>"
                                value="<?php echo esc_attr( $key ); ?>"
                                class="regular-text"
                                placeholder="xxxxxxxxxxxxxxxxxxxxxxxxxxxxxxxx"
                            >
                            <p class="description">
                                Domain dieser Installation: <strong><?php echo esc_html( $this->get_domain() ); ?></strong>
                            </p>
                        </td>
                    </tr>
                </table>

                <?php if ( ! empty( $last_result ) ) : ?>
                <div style="background:#f9f9f9;border:1px solid #ddd;border-radius:4px;padding:12px;margin:10px 0;max-width:500px;">
                    <strong>Letzter Server-Check:</strong>
                    <?php if ( $last_result['valid'] ) : ?>
                        <span style="color:#00a32a;">✔ Gültig</span>
                        <?php if ( ! empty( $last_result['expires_at'] ) ) : ?>
                            — läuft ab: <?php echo esc_html( $last_result['expires_at'] ); ?>
                        <?php endif; ?>
                    <?php else : ?>
                        <span style="color:#d63638;">✘ Ungültig</span>
                        — <?php echo esc_html( $last_result['message'] ?? '' ); ?>
                    <?php endif; ?>
                </div>
                <?php endif; ?>

                <?php submit_button( 'Speichern & prüfen' ); ?>
            </form>
        </div>
        <?php
    }

    public function handle_save(): void {
        $slug = $this->config['plugin_slug'];
        register_setting( 'plc_group_' . $slug, $this->option_key, [
            'sanitize_callback' => function( $val ) {
                // Nach dem Speichern: Cache löschen und neu prüfen
                delete_transient( $this->transient_key );
                delete_option( $this->option_key . '_last_result' );
                return sanitize_text_field( $val );
            },
        ] );
    }

    public function show_notices(): void {
        if ( ! current_user_can( 'manage_options' ) ) return;

        // Nur auf Plugin-eigener Seite oder Dashboard
        $screen = get_current_screen();
        if ( ! $screen ) return;

        $key = get_option( $this->option_key, '' );
        if ( ! $key ) {
            $settings_url = admin_url( 'options-general.php?page=plc-license-' . $this->config['plugin_slug'] );
            echo '<div class="notice notice-error"><p>';
            printf(
                '🔑 <strong>%s</strong>: Kein Lizenzschlüssel hinterlegt. <a href="%s">Jetzt eingeben →</a>',
                esc_html( $this->config['plugin_slug'] ),
                esc_url( $settings_url )
            );
            echo '</p></div>';
            return;
        }

        $cached = get_transient( $this->transient_key );
        if ( $cached === 'invalid' ) {
            $last = get_option( $this->option_key . '_last_result', [] );
            $msg  = $last['message'] ?? 'Lizenz ungültig.';
            echo '<div class="notice notice-error"><p>';
            printf(
                '🔐 <strong>%s</strong>: %s',
                esc_html( $this->config['plugin_slug'] ),
                esc_html( $msg )
            );
            echo '</p></div>';
        }
    }

    // ─── Internals ───────────────────────────────────────────────────────────

    private function remote_verify( string $key, string $domain ) {
        $response = wp_remote_post( $this->config['license_server'], [
            'timeout' => 10,
            'body'    => [
                'license_key' => $key,
                'domain'      => $domain,
                'plugin_slug' => $this->config['plugin_slug'],
            ],
        ] );

        if ( is_wp_error( $response ) ) {
            return $response;
        }

        $body = wp_remote_retrieve_body( $response );
        $data = json_decode( $body, true );

        if ( ! is_array( $data ) ) {
            return new WP_Error( 'invalid_response', 'Ungültige Serverantwort.' );
        }

        return $data;
    }

    private function get_domain(): string {
        $home = home_url();
        $host = wp_parse_url( $home, PHP_URL_HOST ) ?? '';
        $host = strtolower( $host );
        $host = preg_replace( '/^www\./', '', $host );
        return $host;
    }
}

endif; // class_exists( 'Plugin_License_Checker' )
