<?php
/** Staging only. Keep the production flag and real transport off. */
defined('ABSPATH') || exit;
if (wp_get_environment_type() !== 'staging' || !defined('RUSKY_STAGING_MODE') || RUSKY_STAGING_MODE !== true
    || !defined('WP_HTTP_BLOCK_EXTERNAL') || !WP_HTTP_BLOCK_EXTERNAL || defined('GASTRONOM_REVIEW_LIVE')
    || !function_exists('rssg_block_external_http') || !function_exists('rssg_block_mail')
    || wp_parse_url(home_url(), PHP_URL_HOST) !== 'staging.ruskyobchod.sk') {
    return;
}
if (!defined('GASTRONOM_REVIEW_SANDBOX')) { define('GASTRONOM_REVIEW_SANDBOX', true); }
if (!defined('GASTRONOM_REVIEW_FROM_UTC')) { define('GASTRONOM_REVIEW_FROM_UTC', '2026-10-03 08:01:16'); }
add_action('plugins_loaded', static function () {
    $file=WP_PLUGIN_DIR.'/gastronom-order-review/gastronom-order-review.php';
    if (class_exists('WooCommerce') && is_readable($file)) { require_once $file; }
}, 1);
