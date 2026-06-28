<?php
/**
 * dev-preview.php — standalone harness to render the HebCal Shabbat plugin
 * WITHOUT a WordPress install.
 *
 * It stubs the handful of WordPress functions the plugin's front-end logic
 * uses, includes the real plugin file, then renders the [shabbat_times]
 * shortcode against the live HebCal API.
 *
 * USAGE
 *   CLI:      php dev-preview.php > out.html && open out.html
 *   Browser:  php -S localhost:8080 dev-preview.php   (or serve via Herd)
 *             then visit http://localhost:8080/?format=list&cities=jerusalem,tel-aviv
 *
 * Query / CLI options (via $_GET, or env when on CLI):
 *   format  = table | list           (default: table)
 *   cities  = comma-separated slugs   (default: all)
 *   title   = heading text
 *   nocache = 1                       (bypass the local file cache)
 *
 * NOTE: This only exercises the shortcode + data-fetch/render path. The admin
 * page, REST routes, and WP-cron are no-ops here — test those in real WP.
 */

error_reporting( E_ALL & ~E_DEPRECATED );

// ---------------------------------------------------------------------------
// WordPress constants
// ---------------------------------------------------------------------------
define( 'ABSPATH', __DIR__ . '/' );          // satisfies the guard in the plugin
define( 'MINUTE_IN_SECONDS', 60 );
define( 'HOUR_IN_SECONDS', 3600 );
define( 'DAY_IN_SECONDS', 86400 );

// ---------------------------------------------------------------------------
// Minimal WP_Error / REST stand-ins
// ---------------------------------------------------------------------------
class WP_Error {
    public $code, $message;
    public function __construct( $code = '', $message = '' ) {
        $this->code    = $code;
        $this->message = $message;
    }
    public function get_error_message() { return $this->message; }
}
function is_wp_error( $thing ) { return $thing instanceof WP_Error; }

class WP_REST_Request  {}
class WP_REST_Response {
    public $data, $status;
    public function __construct( $data = null, $status = 200 ) {
        $this->data = $data; $this->status = $status;
    }
}
function rest_ensure_response( $data ) { return $data; }
function register_rest_route( ...$a ) {}      // no-op outside WP
function rest_url( $path = '' ) { return 'http://localhost/wp-json/' . ltrim( $path, '/' ); }

// ---------------------------------------------------------------------------
// File-based transient cache (so we don't hammer the HebCal API each run)
// ---------------------------------------------------------------------------
function _dev_cache_dir() {
    $dir = __DIR__ . '/.dev-cache';
    if ( ! is_dir( $dir ) ) { @mkdir( $dir, 0777, true ); }
    return $dir;
}
function get_transient( $key ) {
    if ( ! empty( $_GET['nocache'] ) ) { return false; }
    $file = _dev_cache_dir() . '/' . md5( $key ) . '.json';
    if ( ! is_file( $file ) ) { return false; }
    $blob = json_decode( file_get_contents( $file ), true );
    if ( ! $blob || ( $blob['expires'] ?? 0 ) < time() ) { return false; }
    return $blob['value'];
}
function set_transient( $key, $value, $ttl ) {
    $file = _dev_cache_dir() . '/' . md5( $key ) . '.json';
    file_put_contents( $file, json_encode( [
        'expires' => time() + (int) $ttl,
        'value'   => $value,
    ] ) );
    return true;
}
function delete_transient( $key ) {
    $file = _dev_cache_dir() . '/' . md5( $key ) . '.json';
    if ( is_file( $file ) ) { @unlink( $file ); }
    return true;
}

// ---------------------------------------------------------------------------
// HTTP layer — real requests via cURL
// ---------------------------------------------------------------------------
function add_query_arg( array $args, $url ) {
    $sep = ( strpos( $url, '?' ) === false ) ? '?' : '&';
    return $url . $sep . http_build_query( $args );
}
function wp_remote_get( $url, $args = [] ) {
    $ch = curl_init( $url );
    curl_setopt_array( $ch, [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => true,
        CURLOPT_TIMEOUT        => $args['timeout'] ?? 10,
        CURLOPT_USERAGENT      => $args['user-agent'] ?? 'dev-preview',
        CURLOPT_ENCODING       => 'gzip',
    ] );
    $body = curl_exec( $ch );
    if ( $body === false ) {
        $err = curl_error( $ch );
        curl_close( $ch );
        return new WP_Error( 'http_request_failed', $err );
    }
    $code = curl_getinfo( $ch, CURLINFO_HTTP_CODE );
    curl_close( $ch );
    return [ 'response' => [ 'code' => $code ], 'body' => $body ];
}
function wp_remote_retrieve_response_code( $r ) { return is_array( $r ) ? ( $r['response']['code'] ?? 0 ) : 0; }
function wp_remote_retrieve_body( $r )          { return is_array( $r ) ? ( $r['body'] ?? '' )         : ''; }

// ---------------------------------------------------------------------------
// Hooks / shortcodes — capture the shortcode callback so we can invoke it
// ---------------------------------------------------------------------------
$GLOBALS['_dev_shortcodes'] = [];
function add_shortcode( $tag, $cb ) { $GLOBALS['_dev_shortcodes'][ $tag ] = $cb; }
function do_shortcode_dev( $tag, array $atts = [] ) {
    $cb = $GLOBALS['_dev_shortcodes'][ $tag ] ?? null;
    return $cb ? call_user_func( $cb, $atts ) : "[missing shortcode: $tag]";
}
function shortcode_atts( $defaults, $atts, $shortcode = '' ) {
    $atts = (array) $atts;
    $out  = [];
    foreach ( $defaults as $k => $default ) {
        $out[ $k ] = array_key_exists( $k, $atts ) ? $atts[ $k ] : $default;
    }
    return $out;
}

// add_action: capture nothing we need for preview, just swallow.
function add_action( ...$a ) {}
function register_activation_hook( ...$a ) {}
function register_deactivation_hook( ...$a ) {}
function wp_next_scheduled( ...$a ) { return false; }
function wp_schedule_event( ...$a ) {}
function wp_clear_scheduled_hook( ...$a ) {}

// ---------------------------------------------------------------------------
// Misc WP helpers
// ---------------------------------------------------------------------------
function get_bloginfo( $k = '' ) { return $k === 'version' ? '6.5-dev-preview' : 'http://localhost'; }
function current_time( $type = 'mysql' ) { return date( 'Y-m-d H:i:s' ); }
function sanitize_key( $k ) { return preg_replace( '/[^a-z0-9_\-]/', '', strtolower( (string) $k ) ); }

// i18n + escaping (pass-through / htmlspecialchars)
function __( $t, $d = '' )        { return $t; }
function esc_html( $t )           { return htmlspecialchars( (string) $t, ENT_QUOTES, 'UTF-8' ); }
function esc_html__( $t, $d = '' ){ return esc_html( $t ); }
function esc_html_e( $t, $d = '' ){ echo esc_html( $t ); }
function esc_url( $u )            { return htmlspecialchars( (string) $u, ENT_QUOTES, 'UTF-8' ); }

// styles (no-op for preview; we inline the CSS ourselves below)
function wp_register_style( ...$a ) {}
function wp_enqueue_style( ...$a )  {}
function wp_add_inline_style( $handle, $css ) { $GLOBALS['_dev_inline_css'] = $css; }
function current_user_can( ...$a )  { return true; }

// ---------------------------------------------------------------------------
// Load the real plugin
// ---------------------------------------------------------------------------
require __DIR__ . '/hebcal-shabbat-israel.php';

// Note: the plugin's inline CSS is registered on the wp_enqueue_scripts hook,
// which we stub to a no-op — so $_dev_inline_css stays empty and the fallback
// CSS in <style> below (a copy of the plugin's styles) does the job.

// ---------------------------------------------------------------------------
// Render a full HTML page
// ---------------------------------------------------------------------------
$atts = [
    'format' => $_GET['format'] ?? 'table',
    'cities' => $_GET['cities'] ?? '',
    'title'  => $_GET['title']  ?? 'הדלקת נרות השבת',
];

$shortcode_html = do_shortcode_dev( 'shabbat_times', $atts );

// Fallback CSS mirroring the plugin's inline styles, so the preview looks right.
$css = $GLOBALS['_dev_inline_css'] ?? '';

header( 'Content-Type: text/html; charset=utf-8' );
?><!doctype html>
<html lang="he" dir="rtl">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>Dev Preview — Shabbat Times</title>
<style>
    body { font-family: -apple-system, "Segoe UI", Arial, sans-serif; max-width: 760px; margin: 2rem auto; padding: 0 1rem; }
    .dev-bar { background:#222; color:#eee; padding:.6rem 1rem; border-radius:8px; margin-bottom:1.5rem; font-size:.85rem; direction:ltr; }
    .dev-bar a { color:#7abaff; }
    <?php echo $css; ?>
    /* Fallback (in case the plugin's inline CSS wasn't captured) */
    .hebcal-shabbat-table { width:100%; border-collapse:collapse; direction:rtl; text-align:right; }
    .hebcal-shabbat-table th,.hebcal-shabbat-table td { padding:.5em .75em; border:1px solid #ddd; }
    .hebcal-shabbat-table thead th { background:#f5f5f5; font-weight:700; }
    .hebcal-shabbat-table tbody tr:nth-child(even) { background:#fafafa; }
    .hebcal-shabbat-list { list-style:none; padding:0; margin:0; }
    .hebcal-shabbat-list li { padding:.4em 0; border-bottom:1px solid #eee; }
    .hebcal-city { font-weight:700; }
    .hebcal-candles { color:#c0392b; font-weight:600; }
    .hebcal-havdalah { color:#2980b9; }
</style>
</head>
<body>
    <div class="dev-bar">
        🧪 dev-preview &mdash; not WordPress.
        Try <a href="?format=table">?format=table</a> ·
        <a href="?format=list">?format=list</a> ·
        <a href="?cities=jerusalem,tel-aviv,haifa">?cities=jerusalem,tel-aviv,haifa</a> ·
        <a href="?nocache=1">?nocache=1</a>
    </div>

    <?php echo $shortcode_html; ?>
</body>
</html>
