<?php
/**
 * Plugin Name: HebCal Shabbat Times – Israel
 * Plugin URI:  https://www.hebcal.com/home/197/shabbat-times-rest-api
 * Description: Fetches and caches weekly Shabbat candle-lighting (הדלקת נרות) and Havdalah times for 10 Israeli cities via the HebCal REST API. Exposes a shortcode [shabbat_times] and a REST endpoint /wp-json/hebcal/v1/shabbat.
 * Version:     1.0.0
 * Author:      Your Name
 * License:     GPL-2.0+
 * Text Domain: hebcal-shabbat-israel
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ---------------------------------------------------------------------------
// 1. CITY DEFINITIONS
//    GeoName IDs from geonames.org for Israeli cities.
//    HebCal uses these IDs to return localised candle-lighting minutes
//    (Jerusalem = 40 min, Haifa / Zikhron Yaakov = 30 min, rest = 18 min).
// ---------------------------------------------------------------------------
define( 'HEBCAL_CITIES', [
    'jerusalem'    => [ 'label' => 'ירושלים',      'geonameid' => 281184  ],
    'tel-aviv'     => [ 'label' => 'תל אביב',       'geonameid' => 293397  ],
    'haifa'        => [ 'label' => 'חיפה',           'geonameid' => 294801  ],
    'beer-sheva'   => [ 'label' => 'באר שבע',       'geonameid' => 295530  ],
    'netanya'      => [ 'label' => 'נתניה',          'geonameid' => 294071  ],
    'rishon'       => [ 'label' => 'ראשון לציון',   'geonameid' => 293703  ],
    'petah-tikva'  => [ 'label' => 'פתח תקוה',      'geonameid' => 293918  ],
    'ashdod'       => [ 'label' => 'אשדוד',          'geonameid' => 295629  ],
    'eilat'        => [ 'label' => 'אילת',           'geonameid' => 295277  ],
    'tiberias'     => [ 'label' => 'טבריה',          'geonameid' => 293322  ],
] );

// Cache duration: refresh every Sunday (data changes weekly).
// We use 7 days but in practice it refreshes on the next weekly window.
define( 'HEBCAL_CACHE_TTL', 7 * DAY_IN_SECONDS );

// ---------------------------------------------------------------------------
// 2. CORE: FETCH + CACHE ONE CITY
// ---------------------------------------------------------------------------

/**
 * Returns cached Shabbat data for a city, fetching from HebCal if stale.
 *
 * @param  string $city_key  Key from HEBCAL_CITIES array.
 * @return array|WP_Error    Parsed data array or WP_Error on failure.
 */
function hebcal_get_shabbat_data( string $city_key ) {
    $cities = HEBCAL_CITIES;

    if ( ! isset( $cities[ $city_key ] ) ) {
        return new WP_Error( 'invalid_city', "Unknown city: $city_key" );
    }

    $transient_key = 'hebcal_shabbat_' . $city_key;
    $cached        = get_transient( $transient_key );

    if ( false !== $cached ) {
        return $cached;
    }

    // Not cached – fetch from HebCal.
    $geonameid = $cities[ $city_key ]['geonameid'];
    $url       = add_query_arg( [
        'cfg'       => 'json',
        'geonameid' => $geonameid,
        'M'         => 'on',       // Havdalah at nightfall (tzeit hakochavim)
        'i'         => 'on',       // Israel holiday schedule
        'leyning'   => 'off',      // Skip Torah reading details (smaller payload)
        'lg'        => 'he',       // Hebrew event titles
    ], 'https://www.hebcal.com/shabbat' );

    $response = wp_remote_get( $url, [
        'timeout'    => 10,
        'user-agent' => 'WordPress/' . get_bloginfo( 'version' ) . '; ' . get_bloginfo( 'url' ),
        'headers'    => [ 'Accept-Encoding' => 'gzip' ],
    ] );

    if ( is_wp_error( $response ) ) {
        return $response;
    }

    $status_code = wp_remote_retrieve_response_code( $response );
    if ( $status_code !== 200 ) {
        return new WP_Error( 'api_error', "HebCal returned HTTP $status_code for $city_key" );
    }

    $body = wp_remote_retrieve_body( $response );
    $data = json_decode( $body, true );

    if ( ! $data || ! isset( $data['items'] ) ) {
        return new WP_Error( 'parse_error', "Could not parse HebCal response for $city_key" );
    }

    // Extract only what we need: candle lighting + havdalah items.
    $result = [
        'city'      => $city_key,
        'label'     => $cities[ $city_key ]['label'],
        'location'  => $data['location'] ?? [],
        'candles'   => null,
        'havdalah'  => null,
        'parasha'   => null,
        'fetched'   => current_time( 'mysql' ),
    ];

    foreach ( $data['items'] as $item ) {
        switch ( $item['category'] ) {
            case 'candles':
                $result['candles'] = [
                    'time'   => $item['date'],            // ISO 8601 with offset
                    'title'  => $item['title'] ?? '',
                    'hebrew' => $item['hebrew'] ?? 'הדלקת נרות',
                    'memo'   => $item['memo'] ?? '',
                ];
                break;

            case 'havdalah':
                $result['havdalah'] = [
                    'time'   => $item['date'],
                    'title'  => $item['title'] ?? '',
                    'hebrew' => $item['hebrew'] ?? 'הבדלה',
                ];
                break;

            case 'parashat':
                $result['parasha'] = [
                    'title'  => $item['title'] ?? '',
                    'hebrew' => $item['hebrew'] ?? '',
                ];
                break;
        }
    }

    // Store in transient; expires in HEBCAL_CACHE_TTL seconds.
    set_transient( $transient_key, $result, HEBCAL_CACHE_TTL );

    return $result;
}

/**
 * Returns data for ALL cities (cached individually).
 *
 * @return array  Associative array keyed by city slug.
 */
function hebcal_get_all_cities(): array {
    $all = [];
    foreach ( array_keys( HEBCAL_CITIES ) as $city_key ) {
        $data = hebcal_get_shabbat_data( $city_key );
        if ( ! is_wp_error( $data ) ) {
            $all[ $city_key ] = $data;
        }
    }
    return $all;
}

// ---------------------------------------------------------------------------
// 3. REST API ENDPOINT  /wp-json/hebcal/v1/shabbat[/{city}]
// ---------------------------------------------------------------------------

add_action( 'rest_api_init', function () {

    // GET /wp-json/hebcal/v1/shabbat  – all cities
    register_rest_route( 'hebcal/v1', '/shabbat', [
        'methods'             => 'GET',
        'callback'            => function () {
            return rest_ensure_response( hebcal_get_all_cities() );
        },
        'permission_callback' => '__return_true',
    ] );

    // GET /wp-json/hebcal/v1/shabbat/{city}  – single city
    register_rest_route( 'hebcal/v1', '/shabbat/(?P<city>[a-z\-]+)', [
        'methods'             => 'GET',
        'callback'            => function ( WP_REST_Request $request ) {
            $city = sanitize_key( $request->get_param( 'city' ) );
            $data = hebcal_get_shabbat_data( $city );
            if ( is_wp_error( $data ) ) {
                return new WP_REST_Response( [ 'error' => $data->get_error_message() ], 404 );
            }
            return rest_ensure_response( $data );
        },
        'permission_callback' => '__return_true',
        'args'                => [
            'city' => [
                'required'          => true,
                'sanitize_callback' => 'sanitize_key',
            ],
        ],
    ] );
} );

// ---------------------------------------------------------------------------
// 4. SHORTCODE  [shabbat_times]
//    Optional attributes:
//      cities  – comma-separated city slugs (default: all)
//      title   – section heading (default: "הדלקת נרות השבת")
//      format  – "table" (default) or "list"
// ---------------------------------------------------------------------------

add_shortcode( 'shabbat_times', function ( $atts ) {
    $atts = shortcode_atts( [
        'cities' => '',
        'title'  => 'הדלקת נרות השבת',
        'format' => 'table',
    ], $atts, 'shabbat_times' );

    // Determine which cities to show.
    if ( ! empty( $atts['cities'] ) ) {
        $requested = array_map( 'trim', explode( ',', $atts['cities'] ) );
        $city_keys = array_intersect( $requested, array_keys( HEBCAL_CITIES ) );
    } else {
        $city_keys = array_keys( HEBCAL_CITIES );
    }

    // Collect data.
    $rows = [];
    foreach ( $city_keys as $city_key ) {
        $data = hebcal_get_shabbat_data( $city_key );
        if ( ! is_wp_error( $data ) ) {
            $rows[] = $data;
        }
    }

    if ( empty( $rows ) ) {
        return '<p>' . esc_html__( 'לא נמצאו נתוני שבת.', 'hebcal-shabbat-israel' ) . '</p>';
    }

    // Helper: format ISO 8601 time to HH:MM in city's local offset.
    $format_time = function ( ?string $iso ) use (&$format_time): string {
        if ( ! $iso ) return '—';
        try {
            $dt = new DateTime( $iso );
            return $dt->format( 'H:i' );
        } catch ( Exception $e ) {
            return $iso;
        }
    };

    // Build output.
    ob_start();
    ?>
    <div class="hebcal-shabbat-times" dir="rtl" lang="he">
        <?php if ( $atts['title'] ) : ?>
            <h3 class="hebcal-shabbat-title"><?php echo esc_html( $atts['title'] ); ?></h3>
        <?php endif; ?>

        <?php if ( $atts['format'] === 'table' ) : ?>
        <table class="hebcal-shabbat-table">
            <thead>
                <tr>
                    <th>עיר</th>
                    <th>הדלקת נרות</th>
                    <th>הבדלה</th>
                    <th>פרשה</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ( $rows as $row ) : ?>
                <tr>
                    <td class="hebcal-city"><?php echo esc_html( $row['label'] ); ?></td>
                    <td class="hebcal-candles">
                        <?php echo esc_html( $format_time( $row['candles']['time'] ?? null ) ); ?>
                    </td>
                    <td class="hebcal-havdalah">
                        <?php echo esc_html( $format_time( $row['havdalah']['time'] ?? null ) ); ?>
                    </td>
                    <td class="hebcal-parasha">
                        <?php echo esc_html( $row['parasha']['hebrew'] ?? '—' ); ?>
                    </td>
                </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php else : // list format ?>
        <ul class="hebcal-shabbat-list">
            <?php foreach ( $rows as $row ) : ?>
            <li class="hebcal-shabbat-item">
                <strong class="hebcal-city"><?php echo esc_html( $row['label'] ); ?></strong>
                – הדלקת נרות:
                <span class="hebcal-candles"><?php echo esc_html( $format_time( $row['candles']['time'] ?? null ) ); ?></span>
                | הבדלה:
                <span class="hebcal-havdalah"><?php echo esc_html( $format_time( $row['havdalah']['time'] ?? null ) ); ?></span>
                <?php if ( ! empty( $row['parasha']['hebrew'] ) ) : ?>
                | <span class="hebcal-parasha"><?php echo esc_html( $row['parasha']['hebrew'] ); ?></span>
                <?php endif; ?>
            </li>
            <?php endforeach; ?>
        </ul>
        <?php endif; ?>

        <p class="hebcal-credit" style="font-size:0.75em;color:#888;">
            <?php esc_html_e( 'זמני שבת באדיבות', 'hebcal-shabbat-israel' ); ?>
            <a href="https://www.hebcal.com/" target="_blank" rel="noopener noreferrer">HebCal.com</a>
        </p>
    </div>
    <?php
    return ob_get_clean();
} );

// ---------------------------------------------------------------------------
// 5. ENQUEUE MINIMAL STYLES
// ---------------------------------------------------------------------------

add_action( 'wp_enqueue_scripts', function () {
    wp_register_style(
        'hebcal-shabbat-israel',
        false  // inline only – no external file needed
    );
    wp_enqueue_style( 'hebcal-shabbat-israel' );
    wp_add_inline_style( 'hebcal-shabbat-israel', '
        .hebcal-shabbat-times { font-family: inherit; margin: 1.5em 0; }
        .hebcal-shabbat-title { margin-bottom: .5em; }
        .hebcal-shabbat-table {
            width: 100%;
            border-collapse: collapse;
            direction: rtl;
            text-align: right;
        }
        .hebcal-shabbat-table th,
        .hebcal-shabbat-table td {
            padding: .5em .75em;
            border: 1px solid #ddd;
        }
        .hebcal-shabbat-table thead th {
            background: #f5f5f5;
            font-weight: 700;
        }
        .hebcal-shabbat-table tbody tr:nth-child(even) {
            background: #fafafa;
        }
        .hebcal-shabbat-list {
            list-style: none;
            padding: 0;
            margin: 0;
        }
        .hebcal-shabbat-list li {
            padding: .4em 0;
            border-bottom: 1px solid #eee;
        }
        .hebcal-city { font-weight: 700; }
        .hebcal-candles { color: #c0392b; font-weight: 600; }
        .hebcal-havdalah { color: #2980b9; }
    ' );
} );

// ---------------------------------------------------------------------------
// 6. ADMIN PAGE – manual cache clear + status overview
// ---------------------------------------------------------------------------

add_action( 'admin_menu', function () {
    add_options_page(
        'HebCal – זמני שבת',
        'HebCal שבת',
        'manage_options',
        'hebcal-shabbat-israel',
        'hebcal_admin_page'
    );
} );

function hebcal_admin_page() {
    if ( ! current_user_can( 'manage_options' ) ) {
        wp_die( 'Unauthorized' );
    }

    // Handle manual cache clear.
    if ( isset( $_POST['hebcal_clear_cache'] ) && check_admin_referer( 'hebcal_clear_cache' ) ) {
        foreach ( array_keys( HEBCAL_CITIES ) as $city_key ) {
            delete_transient( 'hebcal_shabbat_' . $city_key );
        }
        echo '<div class="notice notice-success"><p>✅ Cache cleared for all cities.</p></div>';
    }

    // Handle clear + prefetch.
    if ( isset( $_POST['hebcal_prefetch'] ) && check_admin_referer( 'hebcal_clear_cache' ) ) {
        foreach ( array_keys( HEBCAL_CITIES ) as $city_key ) {
            delete_transient( 'hebcal_shabbat_' . $city_key );
            hebcal_get_shabbat_data( $city_key ); // re-fetch immediately
        }
        echo '<div class="notice notice-success"><p>✅ Cache cleared and re-fetched for all cities.</p></div>';
    }

    ?>
    <div class="wrap" dir="rtl">
        <h1>🕯️ HebCal – זמני הדלקת נרות</h1>

        <h2>סטטוס מטמון (Cache)</h2>
        <table class="widefat striped" style="direction:rtl;text-align:right;">
            <thead>
                <tr>
                    <th>עיר</th>
                    <th>GeoName ID</th>
                    <th>הדלקת נרות</th>
                    <th>הבדלה</th>
                    <th>פרשה</th>
                    <th>עדכון אחרון</th>
                    <th>סטטוס</th>
                </tr>
            </thead>
            <tbody>
            <?php
            foreach ( HEBCAL_CITIES as $key => $city ) :
                $transient = get_transient( 'hebcal_shabbat_' . $key );
                $cached    = ( false !== $transient );

                $candle_time   = '—';
                $havdalah_time = '—';
                $parasha       = '—';
                $fetched       = '—';

                if ( $cached ) {
                    try {
                        if ( $transient['candles']['time'] ?? false ) {
                            $dt            = new DateTime( $transient['candles']['time'] );
                            $candle_time   = $dt->format( 'H:i' );
                        }
                        if ( $transient['havdalah']['time'] ?? false ) {
                            $dt            = new DateTime( $transient['havdalah']['time'] );
                            $havdalah_time = $dt->format( 'H:i' );
                        }
                    } catch ( Exception $e ) {}
                    $parasha = $transient['parasha']['hebrew'] ?? '—';
                    $fetched = $transient['fetched'] ?? '—';
                }
                ?>
                <tr>
                    <td><strong><?php echo esc_html( $city['label'] ); ?></strong><br><small><?php echo esc_html( $key ); ?></small></td>
                    <td><?php echo esc_html( $city['geonameid'] ); ?></td>
                    <td style="color:#c0392b;font-weight:600;"><?php echo esc_html( $candle_time ); ?></td>
                    <td style="color:#2980b9;"><?php echo esc_html( $havdalah_time ); ?></td>
                    <td><?php echo esc_html( $parasha ); ?></td>
                    <td><?php echo esc_html( $fetched ); ?></td>
                    <td><?php echo $cached ? '<span style="color:green;">✅ מאוחסן</span>' : '<span style="color:orange;">⏳ לא מאוחסן</span>'; ?></td>
                </tr>
            <?php endforeach; ?>
            </tbody>
        </table>

        <h2>פעולות</h2>
        <form method="post">
            <?php wp_nonce_field( 'hebcal_clear_cache' ); ?>
            <p>
                <button type="submit" name="hebcal_clear_cache" class="button button-secondary">
                    🗑️ נקה Cache
                </button>
                &nbsp;
                <button type="submit" name="hebcal_prefetch" class="button button-primary">
                    🔄 נקה ועדכן עכשיו
                </button>
            </p>
        </form>

        <h2>שימוש בשורטקוד</h2>
        <table class="widefat" style="direction:ltr;">
            <thead><tr><th>Shortcode</th><th>תיאור</th></tr></thead>
            <tbody>
                <tr><td><code>[shabbat_times]</code></td><td>טבלה עם כל 10 הערים</td></tr>
                <tr><td><code>[shabbat_times format="list"]</code></td><td>רשימה עם כל הערים</td></tr>
                <tr><td><code>[shabbat_times cities="jerusalem,tel-aviv,haifa"]</code></td><td>ערים נבחרות בלבד</td></tr>
                <tr><td><code>[shabbat_times title="זמני שבת"]</code></td><td>כותרת מותאמת אישית</td></tr>
            </tbody>
        </table>

        <h2>REST API Endpoints</h2>
        <table class="widefat" style="direction:ltr;">
            <thead><tr><th>URL</th><th>תיאור</th></tr></thead>
            <tbody>
                <tr><td><code><?php echo esc_url( rest_url( 'hebcal/v1/shabbat' ) ); ?></code></td><td>כל הערים (JSON)</td></tr>
                <tr><td><code><?php echo esc_url( rest_url( 'hebcal/v1/shabbat/jerusalem' ) ); ?></code></td><td>ירושלים בלבד (JSON)</td></tr>
                <tr><td><code><?php echo esc_url( rest_url( 'hebcal/v1/shabbat/tel-aviv' ) ); ?></code></td><td>תל אביב בלבד (JSON)</td></tr>
            </tbody>
        </table>

        <h2>רשימת ערים זמינות</h2>
        <ul style="direction:rtl;">
        <?php foreach ( HEBCAL_CITIES as $key => $city ) : ?>
            <li><code><?php echo esc_html( $key ); ?></code> – <?php echo esc_html( $city['label'] ); ?></li>
        <?php endforeach; ?>
        </ul>
    </div>
    <?php
}

// ---------------------------------------------------------------------------
// 7. WP-CRON: Auto-refresh cache every Sunday at midnight
// ---------------------------------------------------------------------------

register_activation_hook( __FILE__, function () {
    if ( ! wp_next_scheduled( 'hebcal_weekly_refresh' ) ) {
        // Schedule first run next Sunday 00:05 local time.
        $next_sunday = strtotime( 'next Sunday midnight' ) + 5 * MINUTE_IN_SECONDS;
        wp_schedule_event( $next_sunday, 'weekly', 'hebcal_weekly_refresh' );
    }
} );

register_deactivation_hook( __FILE__, function () {
    wp_clear_scheduled_hook( 'hebcal_weekly_refresh' );
    // Optionally clean up transients on deactivation.
    foreach ( array_keys( HEBCAL_CITIES ) as $city_key ) {
        delete_transient( 'hebcal_shabbat_' . $city_key );
    }
} );

add_action( 'hebcal_weekly_refresh', function () {
    foreach ( array_keys( HEBCAL_CITIES ) as $city_key ) {
        delete_transient( 'hebcal_shabbat_' . $city_key );
        hebcal_get_shabbat_data( $city_key );
    }
} );
