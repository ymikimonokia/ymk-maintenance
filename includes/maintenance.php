<?php
defined( 'ABSPATH' ) || exit;

add_action( 'init', 'ymk_maintenance_boot', 1 );

function ymk_maintenance_boot() {
    if ( ! get_option( 'ymk_maintenance_active', false ) ) return;

    global $pagenow;

    // Siempre excluir: login y panel admin
    if ( $pagenow === 'wp-login.php' || is_admin() ) return;

    $block_rest = get_option( 'ymk_maintenance_block_rest', '0' ) === '1';

    // Si REST no está bloqueada, excluir peticiones REST y modal para permitir fetch interno
    if ( ! $block_rest ) {
        if ( defined( 'REST_REQUEST' ) && REST_REQUEST ) return;
        $rest_prefix = trailingslashit( rest_get_url_prefix() );
        if ( strpos( $_SERVER['REQUEST_URI'], '/' . $rest_prefix ) !== false ) return;
        if ( isset( $_GET['modal'] ) ) return;
    }

    // Excluir roles configurados — registrar paso
    $excluded_roles = get_option( 'ymk_maintenance_excluded_roles', [ 'administrator', 'editor', 'shop_manager' ] );
    foreach ( (array) $excluded_roles as $role ) {
        if ( current_user_can( $role ) ) {
            ymk_maintenance_stats_increment( 'passed_roles', $role );
            return;
        }
    }

    // Excluir bots configurados — registrar paso o bloqueo
    $bot_result = ymk_maintenance_check_bot();
    if ( $bot_result === 'excluded' ) {
        ymk_maintenance_stats_increment( 'passed_bots' );
        return;
    }
    if ( $bot_result === 'blocked' ) {
        ymk_maintenance_stats_increment( 'blocked_bots' );
    }

    // Bloquear REST API si está marcado
    if ( $block_rest ) {
        add_filter( 'rest_authentication_errors', function( $result ) {
            if ( ! is_user_logged_in() ) {
                ymk_maintenance_stats_increment( 'blocked_rest' );
                return new WP_Error( 'maintenance', __( 'Sitio en mantenimiento.', 'ymk-maintenance' ), [ 'status' => 503 ] );
            }
            return $result;
        } );
    }

    // Bloquear XML-RPC si está marcado
    if ( get_option( 'ymk_maintenance_block_xmlrpc', '0' ) === '1' ) {
        add_filter( 'xmlrpc_enabled', function( $enabled ) {
            ymk_maintenance_stats_increment( 'blocked_xmlrpc' );
            return false;
        } );
    }

    $urls = (array) get_option( 'ymk_maintenance_url', [] );
    // Compatibilidad con valor antiguo guardado como string
    if ( count( $urls ) === 1 && ! is_array( get_option( 'ymk_maintenance_url' ) ) ) {
        $urls = array_filter( [ esc_url_raw( $urls[0] ) ] );
    }
    $redirect_url = ! empty( $urls ) ? $urls[0] : '';

    if ( ! empty( $redirect_url ) ) {
        $home         = untrailingslashit( home_url() );
        $current_path = untrailingslashit( parse_url( $_SERVER['REQUEST_URI'], PHP_URL_PATH ) );
        // Si la petición actual coincide con alguna URL de destino interna, dejar pasar
        foreach ( $urls as $url ) {
            if ( strpos( $url, $home ) !== false ) {
                $dest_path = untrailingslashit( parse_url( $url, PHP_URL_PATH ) );
                if ( $dest_path === $current_path ) {
                    return;
                }
            }
        }
        ymk_maintenance_stats_increment( 'blocked_visitors' );
        wp_redirect( $redirect_url );
        exit;
    }

    // Visitante normal bloqueado
    ymk_maintenance_stats_increment( 'blocked_visitors' );

    add_action( 'wp_loaded', 'ymk_maintenance_render' );
}

function ymk_maintenance_check_bot(): string {
    $all_bots      = ymk_maintenance_all_bots();
    $excluded_keys = get_option( 'ymk_maintenance_excluded_bots', array_keys( $all_bots ) );
    $ua            = $_SERVER['HTTP_USER_AGENT'] ?? '';

    foreach ( $all_bots as $key => $pattern ) {
        if ( strpos( $ua, $pattern ) !== false ) {
            return in_array( $key, (array) $excluded_keys, true ) ? 'excluded' : 'blocked';
        }
    }
    return 'human';
}

function ymk_maintenance_all_bots(): array {
    return [
        'googlebot'   => 'Googlebot',
        'bingbot'     => 'Bingbot',
        'bingpreview' => 'BingPreview',
        'msnbot'      => 'msnbot',
        'gtmetrix'    => 'GTmetrix',
        'lighthouse'  => 'Chrome-Lighthouse',
        'pagespeed'   => 'Google PageSpeed Insights',
        'slurp'       => 'slurp',
        'askjeeves'   => 'Ask Jeeves/Teoma',
        'baidu'       => 'Baidu',
        'duckduckbot' => 'DuckDuckBot',
        'semrush'     => 'SemrushBot',
        'ahrefsbot'   => 'AhrefsBot',
        'mj12bot'     => 'MJ12bot',
    ];
}

function ymk_maintenance_all_roles(): array {
    if ( ! function_exists( 'get_editable_roles' ) ) {
        require_once ABSPATH . 'wp-admin/includes/user.php';
    }
    $roles = [];
    foreach ( get_editable_roles() as $slug => $data ) {
        $roles[ $slug ] = $data['name'];
    }
    return $roles;
}

function ymk_maintenance_render() {
    global $pagenow;
    if ( $pagenow === 'wp-login.php' || is_admin() ) return;

    $excluded_roles = get_option( 'ymk_maintenance_excluded_roles', [ 'administrator', 'editor', 'shop_manager' ] );
    foreach ( (array) $excluded_roles as $role ) {
        if ( current_user_can( $role ) ) return;
    }

    $slug = get_option( 'ymk_maintenance_slug', '' );

    header( 'HTTP/1.1 503 Service Unavailable', true, 503 );
    header( 'Content-Type: text/html; charset=utf-8' );

    $page = get_posts( [
        'name'           => sanitize_title( $slug ),
        'post_type'      => 'article',
        'posts_per_page' => 1,
    ] );

    ?><!doctype html>
<html <?php language_attributes(); ?>>
<head>
    <meta charset="<?php bloginfo( 'charset' ); ?>">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <?php wp_head(); ?>
</head>
<body <?php body_class( 'maintenance-mode' ); ?>>
<?php wp_body_open(); ?>
<div id="page" class="site">
    <div id="content" class="site-content">
        <main id="main" class="site-main">
            <?php if ( $page ) : ?>
                <div class="entry-content">
                    <?php echo apply_filters( 'the_content', $page[0]->post_content ); ?>
                </div>
            <?php else : ?>
                <div class="entry-content">
                    <h1><?php bloginfo( 'name' ); ?></h1>
                    <p><?php esc_html_e( 'Sitio en mantenimiento. Volvemos pronto.', 'ymk-maintenance' ); ?></p>
                </div>
            <?php endif; ?>
        </main>
    </div>
</div>
<?php wp_footer(); ?>
</body>
</html>
    <?php
    exit;
}
