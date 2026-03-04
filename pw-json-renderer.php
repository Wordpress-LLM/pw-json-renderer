<?php
/**
 * Plugin Name: PW JSON Renderer
 * Description: Renders pages from file-based JSON specs using Twig templates. Preview only.
 * Version: 1.0.0
 * Author: Developer
 * Text Domain: pw-json-renderer
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

define( 'PWJ_PLUGIN_DIR', plugin_dir_path( __FILE__ ) );
define( 'PWJ_PLUGIN_URL', plugin_dir_url( __FILE__ ) );

/**
 * Helper to build absolute paths relative to the plugin root.
 */
function pwj_path( string $relative ): string {
    return PWJ_PLUGIN_DIR . ltrim( $relative, '/' );
}

/**
 * Debug logger — only logs when WP_DEBUG is true.
 */
function pwj_log( string $message ): void {
    if ( defined( 'WP_DEBUG' ) && WP_DEBUG ) {
        error_log( '[pw-json-renderer] ' . $message );
    }
}

// ---------------------------------------------------------------------------
// Autoloader
// ---------------------------------------------------------------------------
$autoload = pwj_path( 'vendor/autoload.php' );
if ( ! file_exists( $autoload ) ) {
    add_action( 'admin_notices', function () {
        echo '<div class="notice notice-error"><p><strong>PW JSON Renderer:</strong> Composer dependencies not installed. Run <code>composer install</code> inside <code>wp-content/plugins/pw-json-renderer/</code>.</p></div>';
    } );
    return;
}
require_once $autoload;

// ---------------------------------------------------------------------------
// Rewrite rules
// ---------------------------------------------------------------------------
add_action( 'init', function () {
    add_rewrite_rule(
        '^pw-preview/([^/]+)/?$',
        'index.php?pw_preview=1&pw_slug=$matches[1]',
        'top'
    );
} );

add_filter( 'query_vars', function ( array $vars ): array {
    $vars[] = 'pw_preview';
    $vars[] = 'pw_slug';
    return $vars;
} );

// Enqueue preview reset stylesheet.
add_action( 'wp_enqueue_scripts', function () {
    if ( intval( get_query_var( 'pw_preview', 0 ) ) ) {
        wp_enqueue_style(
            'pw-preview-reset',
            PWJ_PLUGIN_URL . 'assets/pw-preview.css',
            [],
            filemtime( pwj_path( 'assets/pw-preview.css' ) )
        );

        wp_enqueue_script(
            'alpine-collapse',
            'https://cdn.jsdelivr.net/npm/@alpinejs/collapse@3/dist/cdn.min.js',
            [],
            '3',
            [ 'strategy' => 'defer', 'in_footer' => true ]
        );

        wp_enqueue_script(
            'alpine',
            'https://cdn.jsdelivr.net/npm/alpinejs@3/dist/cdn.min.js',
            [ 'alpine-collapse' ],
            '3',
            [ 'strategy' => 'defer', 'in_footer' => true ]
        );
    }
} );

// Flush rewrite rules on activation.
register_activation_hook( __FILE__, function () {
    add_rewrite_rule(
        '^pw-preview/([^/]+)/?$',
        'index.php?pw_preview=1&pw_slug=$matches[1]',
        'top'
    );
    flush_rewrite_rules();
} );

register_deactivation_hook( __FILE__, function () {
    flush_rewrite_rules();
} );

// ---------------------------------------------------------------------------
// Template redirect — main entry point
// ---------------------------------------------------------------------------
add_action( 'template_redirect', function () {
    $is_preview = intval( get_query_var( 'pw_preview', 0 ) );
    if ( ! $is_preview ) {
        return;
    }

    $slug = sanitize_file_name( get_query_var( 'pw_slug', '' ) );
    if ( empty( $slug ) ) {
        pwj_render_error( 'Page not found', 'No page slug provided.', 404 );
        exit;
    }

    $json_path = pwj_path( 'pages/' . $slug . '.json' );

    // ------------------------------------------------------------------
    // ?json=1 — return raw JSON for debugging
    // ------------------------------------------------------------------
    if ( isset( $_GET['json'] ) && $_GET['json'] === '1' ) {
        if ( ! file_exists( $json_path ) ) {
            status_header( 404 );
            header( 'Content-Type: application/json; charset=utf-8' );
            echo json_encode( [ 'error' => 'File not found', 'path' => $slug . '.json' ] );
            exit;
        }
        status_header( 200 );
        header( 'Content-Type: application/json; charset=utf-8' );
        readfile( $json_path );
        exit;
    }

    // ------------------------------------------------------------------
    // Load and validate JSON
    // ------------------------------------------------------------------
    if ( ! file_exists( $json_path ) ) {
        pwj_log( 'JSON file not found: ' . $json_path );
        pwj_render_error( 'Page not found', 'No page spec found for slug: <code>' . esc_html( $slug ) . '</code>', 404 );
        exit;
    }

    $raw = file_get_contents( $json_path );
    $page = json_decode( $raw, true );

    if ( json_last_error() !== JSON_ERROR_NONE ) {
        $debug = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? json_last_error_msg() : '';
        pwj_log( 'Invalid JSON in ' . $json_path . ': ' . json_last_error_msg() );
        pwj_render_error( 'Invalid page spec', $debug ? 'JSON error: <code>' . esc_html( $debug ) . '</code>' : 'The page spec file contains invalid JSON.', 500 );
        exit;
    }

    if ( ! is_array( $page ) || ! isset( $page['title'] ) || ! isset( $page['sections'] ) ) {
        pwj_render_error( 'Invalid page spec', 'The JSON must contain <code>title</code> and <code>sections</code> keys.', 500 );
        exit;
    }

    // ------------------------------------------------------------------
    // Render with Twig
    // ------------------------------------------------------------------
    try {
        $twig = pwj_create_twig_env();
        $html = $twig->render( 'page.twig', [
            'page' => $page,
        ] );

        status_header( 200 );
        echo $html;
    } catch ( \Throwable $e ) {
        pwj_log( 'Twig render error: ' . $e->getMessage() );
        $debug = ( defined( 'WP_DEBUG' ) && WP_DEBUG ) ? $e->getMessage() : '';
        pwj_render_error( 'Render error', $debug ? 'Twig error: <code>' . esc_html( $debug ) . '</code>' : 'An error occurred while rendering the page.', 500 );
    }

    exit;
} );

// ---------------------------------------------------------------------------
// Twig environment factory
// ---------------------------------------------------------------------------
function pwj_create_twig_env(): \Twig\Environment {
    $loader = new \Twig\Loader\FilesystemLoader( pwj_path( 'templates' ) );

    $twig = new \Twig\Environment( $loader, [
        'cache'            => false,
        'auto_reload'      => true,
        'autoescape'       => 'html',
        'strict_variables' => false,
    ] );

    // -- wp_head() ----------------------------------------------------------
    $twig->addFunction( new \Twig\TwigFunction( 'wp_head', function (): string {
        ob_start();
        wp_head();
        return ob_get_clean();
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- wp_footer() --------------------------------------------------------
    $twig->addFunction( new \Twig\TwigFunction( 'wp_footer', function (): string {
        ob_start();
        wp_footer();
        return ob_get_clean();
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- wp_body_open() -----------------------------------------------------
    $twig->addFunction( new \Twig\TwigFunction( 'wp_body_open', function (): string {
        ob_start();
        if ( function_exists( 'wp_body_open' ) ) {
            wp_body_open();
        }
        return ob_get_clean();
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- body_class() -------------------------------------------------------
    $twig->addFunction( new \Twig\TwigFunction( 'body_class', function ( string $extra = '' ): string {
        ob_start();
        body_class( $extra );
        return ob_get_clean();
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- do_shortcode() -----------------------------------------------------
    $twig->addFunction( new \Twig\TwigFunction( 'do_shortcode', function ( string $code ): string {
        return do_shortcode( $code );
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- pwj_strip_scripts() ------------------------------------------------
    $twig->addFilter( new \Twig\TwigFilter( 'strip_scripts', function ( string $html ): string {
        // Remove <script> tags and their contents.
        return preg_replace( '#<script\b[^>]*>.*?</script>#is', '', $html );
    }, [ 'is_safe' => [ 'html' ] ] ) );

    // -- template_exists test -----------------------------------------------
    $twig->addTest( new \Twig\TwigTest( 'template_exists', function ( string $name ) use ( $loader ): bool {
        return $loader->exists( $name );
    } ) );

    return $twig;
}

// ---------------------------------------------------------------------------
// Error renderer (standalone, no Twig dependency)
// ---------------------------------------------------------------------------
function pwj_render_error( string $title, string $detail, int $status = 500 ): void {
    status_header( $status );
    ?>
<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title><?php echo esc_html( $title ); ?> — PW Preview</title>
    <style>
        body { font-family: -apple-system, BlinkMacSystemFont, "Segoe UI", Roboto, sans-serif; display: flex; align-items: center; justify-content: center; min-height: 100vh; margin: 0; background: #f9fafb; color: #1f2937; }
        .card { max-width: 480px; padding: 2rem; background: #fff; border-radius: 8px; box-shadow: 0 1px 3px rgba(0,0,0,.1); text-align: center; }
        h1 { font-size: 1.5rem; margin: 0 0 .75rem; }
        p { margin: 0; color: #6b7280; line-height: 1.6; }
        code { background: #f3f4f6; padding: 2px 6px; border-radius: 4px; font-size: .85em; }
    </style>
</head>
<body>
    <div class="card">
        <h1><?php echo esc_html( $title ); ?></h1>
        <?php if ( $detail ) : ?>
            <p><?php echo wp_kses_post( $detail ); ?></p>
        <?php endif; ?>
    </div>
</body>
</html>
    <?php
}
