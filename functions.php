<?php

/**
 * Theme functions and definitions.
 *
 * For additional information on potential customization options,
 * read the developers' documentation:
 *
 * https://developers.elementor.com/docs/hello-elementor-theme/
 *
 * @package HelloElementorChild
 */

if (! defined('ABSPATH')) {
    exit; // Exit if accessed directly.
}

define('HELLO_ELEMENTOR_CHILD_VERSION', '2.0.0');

/**
 * Load child theme scripts & styles.
 *
 * @return void
 */
function hello_elementor_child_scripts_styles()
{

    wp_enqueue_style(
        'hello-elementor-child-style',
        get_stylesheet_directory_uri() . '/style.css',
        [
            'hello-elementor-theme-style',
        ],
        HELLO_ELEMENTOR_CHILD_VERSION
    );
}
add_action('wp_enqueue_scripts', 'hello_elementor_child_scripts_styles', 20);

if (function_exists('register_sidebar')) {
    register_sidebar();
}

/**
 * Load REX Integration
 */
require_once get_stylesheet_directory() . '/Include/rex-integration/rex-loader.php';

// Function to clear REX cache
function clear_rex_cache()
{
    if (function_exists('rex_integration')) {
        $rex = rex_integration();
        $rex->clear_all_caches();

        if (!isset($_SESSION)) {
            session_start();
        }
        $_SESSION['rex_cache_cleared'] = true;
		
        wp_redirect(remove_query_arg('clear_rex_cache'));
        exit;
    }
}

// Add admin bar button to clear REX cache (only for administrators)
if (current_user_can('manage_options')) {
    add_action('admin_bar_menu', function ($wp_admin_bar) {
        $wp_admin_bar->add_menu(array(
            'id' => 'clear-rex-cache',
            'title' => 'Flush REX Cache',
            'href' => add_query_arg('clear_rex_cache', '1'),
        ));
    }, 100);

    if (isset($_GET['clear_rex_cache']) && current_user_can('manage_options')) {
        add_action('init', 'clear_rex_cache');
    }

    add_action('admin_notices', function () {
        if (isset($_SESSION['rex_cache_cleared']) && $_SESSION['rex_cache_cleared']) {
            echo '<div class="notice notice-success is-dismissible"><p> REX cache flushed successfully!</p></div>';
            unset($_SESSION['rex_cache_cleared']);
        }
    });
}

add_shortcode('acf_rex_price', function() {
    $val = get_field('rex_price_match');
    if (!$val) return '';
    return '$' . number_format($val);
});