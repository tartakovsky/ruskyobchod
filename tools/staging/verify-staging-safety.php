<?php
$_SERVER['HTTP_HOST'] = 'staging.ruskyobchod.sk';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

require $argv[1] . '/wp-load.php';

global $wpdb;
if (wp_get_environment_type() !== 'staging' || !defined('RUSKY_STAGING_MODE') || !RUSKY_STAGING_MODE
    || !function_exists('gor_is_sandbox') || !gor_is_sandbox() || defined('GASTRONOM_REVIEW_LIVE')
    || !function_exists('rssg_block_mail') || !has_filter('pre_wp_mail','rssg_block_mail')) {
    fwrite(STDERR, "FAIL staging sandbox or mail guard missing\n");
    exit(1);
}
$url = 'https://example.com/';
$guard = function_exists('rssg_block_external_http') ? rssg_block_external_http(false, [], $url) : false;
$response = apply_filters('pre_http_request', false, [], $url);
if (!has_filter('pre_http_request', 'rssg_block_external_http') || !is_wp_error($guard)
    || $guard->get_error_code() !== 'rusky_staging_external_http_blocked'
    || !is_wp_error($response) || $response->get_error_code() !== 'gor_sandbox_http') {
    fwrite(STDERR, "FAIL staging HTTP guards missing\n");
    exit(1);
}
$queries = ["SELECT COUNT(*) FROM {$wpdb->posts} WHERE post_type = 'shop_order'"];
if (get_option('woocommerce_custom_orders_table_enabled') === 'yes') {
    $queries[] = "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders";
}
foreach ($queries as $query) {
    if ($wpdb->get_var($query) !== '0') {
        fwrite(STDERR, "FAIL staging orders present or unreadable\n");
        exit(1);
    }
}

$active_plugins = (array) get_option('active_plugins', []);
if (!in_array('gastronom-stock-fix/gastronom-stock-fix.php', $active_plugins, true)) {
    fwrite(STDERR, "FAIL staging stock-fix was not restored\n");
    exit(1);
}

echo "OK external HTTP blocked before network\n";
echo "OK staging_shop_orders=0\n";
echo "OK stock-fix active after test\n";
