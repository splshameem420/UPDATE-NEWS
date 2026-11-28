<?php
/**
 * Theme Functions
 */

if ( ! defined( 'ABSPATH' ) ) {
    exit;
}

// ---------- থিম সাপোর্ট ----------
function bd_news_main() {
    add_theme_support( 'title-tag' );
    add_theme_support( 'post-thumbnails' );
    add_theme_support( 'custom-logo' );
}
add_action( 'after_setup_theme', 'bd_news_main' );

// ---------- CSS ও JS ----------
function bd_news_assets() {

    $uri = get_template_directory_uri();

    // Dashicons (হেডারের ক্যালেন্ডার ও ঘড়ির আইকন, লগইন ছাড়া ভিজিটরের জন্যও)
    wp_enqueue_style( 'dashicons' );

    // Font Awesome
    wp_enqueue_style(
        'font-awesome',
        'https://cdnjs.cloudflare.com/ajax/libs/font-awesome/6.5.1/css/all.min.css',
        array(),
        '6.5.1'
    );

    // Main CSS
    wp_enqueue_style( 'main-style', get_stylesheet_uri() );

    // Component CSS
    $styles = array(
        'bd_news_responsive' => 'responsive.css',
        'bd_news_header'     => 'header.css',
        'bd_news_footer'     => 'footer.css',
        'bd_news_home'       => 'home.css',
        'bd_news_single'     => 'single.css',
        'bd_news_sidebar'    => 'sidebar.css',
        'bd_news_search'     => 'search.css',
        'bd_news_category'   => 'archive.css',
    );
    foreach ( $styles as $handle => $file ) {
        wp_enqueue_style( $handle, $uri . '/assets/css/' . $file, array(), null );
    }

    // JS
    $scripts = array(
        'bd_news_footer' => 'footer.js',
        'bd_news_header' => 'header.js',
        'bd_news_single' => 'single.js',
    );
    foreach ( $scripts as $handle => $file ) {
        wp_enqueue_script( $handle, $uri . '/assets/js/' . $file, array( 'jquery' ), null, true );
    }

    // header.js এর জন্য AJAX URL
    wp_localize_script( 'bd_news_header', 'bd_news_vars', array(
        'ajax_url' => admin_url( 'admin-ajax.php' ),
    ) );
}
add_action( 'wp_enqueue_scripts', 'bd_news_assets' );

// ---------- ইনক্লুড ফাইল ----------
$bd_news_includes = array(
    'Header-Settings.php',
    'Footer-Setting.php',
    'Social-Setting.php',
    'Brand-Setting.php',
    'visitor-tracker-logic.php',
    'bot-checker.php',
    'visitor-gate.php',
    'ip-checker.php',
    'ads-checker.php',
);
foreach ( $bd_news_includes as $bd_news_file ) {
    require_once get_template_directory() . '/inc/' . $bd_news_file;
}
unset( $bd_news_includes, $bd_news_file );

// ---------- সোশ্যাল আইকন ক্লাস ----------
function bd_news_get_social_icon( $name ) {
    $name = strtolower( trim( $name ) );

    switch ( $name ) {
        case 'facebook':
        case 'fb':
            return 'fa-brands fa-facebook';

        case 'youtube':
        case 'yt':
            return 'fa-brands fa-youtube';

        case 'twitter':
        case 'x':
            return 'fa-brands fa-twitter-square';

        case 'instagram':
        case 'insta':
        case 'ig':
            return 'fa-brands fa-instagram';

        case 'telegram':
        case 'tg':
            return 'fa-brands fa-telegram';

        case 'linkedin':
            return 'fa-brands fa-linkedin';

        case 'whatsapp':
        case 'wa':
            return 'fa-brands fa-whatsapp';

        default:
            return 'fa-solid fa-link';
    }
}

// ---------- পোস্ট ভিউ কাউন্টার ----------
function bd_set_post_views( $postID ) {
    $count_key = 'bd_post_views_count';
    $count     = get_post_meta( $postID, $count_key, true );

    if ( '' === $count ) {
        delete_post_meta( $postID, $count_key );
        add_post_meta( $postID, $count_key, '0' );
    } else {
        update_post_meta( $postID, $count_key, (int) $count + 1 );
    }
}

function bd_track_post_views( $post_id = 0 ) {
    if ( ! is_single() ) {
        return;
    }

    // অ্যাডমিন ও বটের ভিজিট গোনা হবে না
    if ( current_user_can( 'manage_options' ) || ! empty( $GLOBALS['is_bot'] ) || ! empty( $GLOBALS['is_good_bot'] ) || ! empty( $GLOBALS['is_preview_bot'] ) ) {
        return;
    }

    if ( empty( $post_id ) ) {
        $post_id = get_queried_object_id();
    }
    if ( $post_id ) {
        bd_set_post_views( $post_id );
    }
}
add_action( 'wp_head', 'bd_track_post_views' );

function bd_get_post_views( $postID ) {
    $count_key = 'bd_post_views_count';
    $count     = get_post_meta( $postID, $count_key, true );

    if ( '' === $count ) {
        delete_post_meta( $postID, $count_key );
        add_post_meta( $postID, $count_key, '0' );
        return '0 Views';
    }
    return $count . ' Views';
}

// ---------- সার্চ নিরাপত্তা: শুধু পোস্টে সার্চ + শব্দের দৈর্ঘ্য সীমা ----------
function mytheme_search_query( $query ) {
    if ( $query->is_search() && $query->is_main_query() && ! is_admin() ) {
        $query->set( 'post_type', 'post' );
        $query->set( 's', mb_substr( $query->get( 's' ), 0, 100 ) );
    }
}

