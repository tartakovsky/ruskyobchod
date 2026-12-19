#!/usr/bin/env bash
# Run only from the isolated staging WordPress directory, via SSH stdin.
set -euo pipefail
test "$(basename "$PWD")" = staging-gastronom
test -f wp-content/mu-plugins/000-rusky-staging-safety-guard.php
test -f wp-content/mu-plugins/001-order-review-sandbox.php
umask 077
disabled=$(php -r 'echo ini_get("disable_functions");')
timeout 60 php -d display_errors=1 -d log_errors=1 \
  -d "disable_functions=${disabled},mail,curl_exec,curl_multi_exec,fsockopen,stream_socket_client" \
  -d allow_url_fopen=0 <<'PHP'
<?php
use Gastronom\OrderReview\Review as R;
if(!function_exists('curl_multi_exec')){
 function curl_multi_exec($multi,&$running){$running=0;return CURLM_OK;}
} else { exit(8); }

$_SERVER+=['HTTP_HOST'=>'staging.ruskyobchod.sk','SERVER_NAME'=>'staging.ruskyobchod.sk','REQUEST_METHOD'=>'GET','REQUEST_URI'=>'/','SERVER_PORT'=>'443','HTTPS'=>'on'];
define('DISABLE_WP_CRON',true);
require getcwd().'/wp-load.php';
if(wp_get_environment_type()!=='staging'||!RUSKY_STAGING_MODE||!function_exists('rssg_block_external_http')||!WP_HTTP_BLOCK_EXTERNAL)exit(1);
add_filter('pre_wp_mail','__return_false',PHP_INT_MAX);
add_filter('pre_http_request',fn()=>new WP_Error('blocked'),PHP_INT_MAX);

ini_set('log_errors','1');ini_set('display_errors','1');
global $wpdb;
function proof($cond,$msg){if(!$cond)throw new Exception("FAIL ".$msg);echo "OK $msg\n";}
proof(!wp_using_ext_object_cache() && '0'===$wpdb->get_var("SELECT COUNT(*) FROM information_schema.tables WHERE table_schema=DATABASE() AND ENGINE!='InnoDB'") && function_exists('gor_managed') && wp_parse_url(home_url(),PHP_URL_HOST)==='staging.ruskyobchod.sk','isolated InnoDB');
// Do not persist a Woo session or run a background queue after rollback.
remove_all_actions('shutdown');
register_shutdown_function(function(){ $err=error_get_last(); if($err&&$err['type']===E_ERROR) echo 'shutdown '.substr($err['message'],0,115)."\n"; });

proof(has_action('woocommerce_checkout_order_processed','gastronom_prepare_checkout_processed_preorder')===false
    && has_action('wp_ajax_gastronom_confirm_weight','gastronom_handle_weight_confirmation_ajax')===false,
    'legacy checkout and AJAX are inactive');
proof(gor_is_sandbox() && !defined('GASTRONOM_REVIEW_LIVE') && class_exists('Dotypos'),'sandbox');
proof(class_exists('WC_Order') && get_option('woocommerce_custom_orders_table_enabled')==='yes', 'HPOS');
foreach (['woocommerce_can_reduce_order_stock','woocommerce_can_restore_order_stock'] as $hook) {
 proof(count($GLOBALS['wp_filter'][$hook]->callbacks[PHP_INT_MAX]??[])===1, 'one stock guard '.$hook);
}
function counts(): array {
    global $wpdb;
    $counts=array_map(fn($q)=>$wpdb->get_var($q),[
        "SELECT COUNT(*) FROM {$wpdb->prefix}wc_orders",
        "SELECT COUNT(*) FROM $wpdb->posts WHERE post_type='product'",
        "SELECT COUNT(*) FROM {$wpdb->prefix}woocommerce_order_items",
        "SELECT COUNT(*) FROM $wpdb->options WHERE option_name LIKE 'gor_%' OR option_name LIKE '_gor_%'",
        "SELECT COUNT(*) FROM {$wpdb->prefix}actionscheduler_actions"
    ]);
    if (in_array(null,$counts,true)) { throw new Exception('Cannot verify table counts'); }
    return $counts;
}
$base=counts();
proof($base[0]==='0' && $base[2]==='0','empty staging orders');

proof($wpdb->query('START TRANSACTION')!==false && $wpdb->get_var('SELECT @@in_transaction')=='1','transaction');
// Keep nested Woo transaction boundaries inside this disposable outer transaction.
$guard=function($sql){
 if(preg_match('/^\s*(START TRANSACTION|COMMIT|ROLLBACK|BEGIN)\b/i',$sql))return 'SELECT 1';
 if(preg_match('/^\s*(CREATE|ALTER|DROP|TRUNCATE|RENAME|LOCK|UNLOCK|SET AUTOCOMMIT)\b/i',$sql))throw new Exception('DDL refused');
 return $sql;
};
add_filter('query',$guard,PHP_INT_MAX);
function action_check($id,$action,$data=[],$credentials=null){
 $o=wc_get_order($id);$s=gor_state($o);
 $r=new WP_REST_Request('POST');$r->set_url_params(['id'=>$id]);$r->set_header('Content-Type','application/json');$r->set_body(wp_json_encode(['action'=>$action,'version'=>$s['version']]+$data));
 return gor_api($r,$credentials);
}
function must($r){if(is_wp_error($r))throw new Exception($r->get_error_message());return $r;}
$failed=false;
try{
Dotypos::instance()->dotyposService=new class { public function __call($method,$args){throw new Exception("Unexpected external method ".$method);} };
add_filter('pre_option_woocommerce_currency',fn()=>'EUR');
define('WOOCOMMERCE_CHECKOUT',true);
if(!WC()->session)WC()->initialize_session();
if(!WC()->cart)WC()->initialize_cart();
$gateway=new class extends WC_Payment_Gateway {public function process_payment($id){throw new Exception('premature');}};
$gateway->id='woocommerce_payments';$gateway->title='Card';
add_filter('woocommerce_available_payment_gateways',fn($gs)=>['cod'=>new WC_Gateway_COD(),'woocommerce_payments'=>$gateway],1);
$p=new WC_Product_Simple();$p->set_name('QA Roll 350-450g');$p->set_regular_price('25');$p->set_manage_stock(true);$p->set_stock_quantity(8);
foreach (['_gastronom_weight_preorder'=>'yes','_gastronom_weight_preorder_min_kg'=>.35,'_gastronom_weight_preorder_max_kg'=>.45,'_gastronom_cash_stock_kg'=>4.01,Dotypos::$keys['product']['field-id']=>'99011'] as $k=>$v)$p->update_meta_data($k,$v);
$pid=$p->save();
foreach(['cod','woocommerce_payments'] as $method){
 $card=$method!=='cod';$choice=$card?'gor_after_weight_'.$method:'cod';
 WC()->session->set('chosen_payment_method',$choice);
 proof(WC()->cart->add_to_cart($pid,1) && rpsf_has_preorder_checkout_cart(),'weight cart '.$method);
 WC()->cart->calculate_totals();
 $g=WC()->payment_gateways()->get_available_payment_gateways();
 proof(isset($g[$choice])&&!isset($g['woocommerce_payments']),'deferred gateway');
 $data=['billing_email'=>'qa@example.invalid','billing_country'=>'SK','payment_method'=>$choice,'shipping_method'=>[]];
 $id=must(WC()->checkout()->create_order($data));
 $o=wc_get_order($id);
 do_action('woocommerce_checkout_order_processed',$id,$data,$o);

 $g[$choice]->process_payment($id);
 $o=wc_get_order($id);
 proof(!gastronom_order_requires_weight_confirmation($o) && !rpn_legacy_order($o),'legacy controls excluded');
 $s=gor_state($o);$line=$s['quote']['lines'][0];
 proof($o->has_status('on-hold')&&!$o->needs_payment()&&$line['weight_pending']&&isset(gor_hold_book()[$id]),"held #$id");
 must(action_check($id,'edit'));
 $input=['quote'=>['lines'=>[['key'=>$line['key'],'product_id'=>$pid,'quantity'=>'0.452','price'=>'25','ordered_units'=>1,'weight_confirmed'=>true]]]];
 must(action_check($id,'save',$input));$s=must(action_check($id,'proposal'))['state'];
 $mail=$s['mail']['proposal-'.$s['revision']];$total=R::total($s['quote']);
 proof($mail['status']==='sent'&&$mail['transport']==='sandbox-capture'&&$s['quote']['lines'][0]['total']===1130,"proposal 452g total=$total cents");
 proof($total===($card?1130:1330),'correct total and fee');
 $o=wc_get_order($id);
 if($card){
 proof($o->needs_payment()&&is_wp_error(action_check($id,'agree',['consent_channel'=>'phone'])),'no consent before payment');
 $_POST=['terms-field'=>1,'payment_method'=>$method];
 do_action('woocommerce_before_pay_action',$o);
 proof(!wc_get_order($id)->get_meta('_gor_payment_revision'),'no false lock');
 $_POST['terms']=1;
 do_action('woocommerce_before_pay_action',$o);
 $o->update_status('failed');$o=wc_get_order($id);
 do_action('woocommerce_before_pay_action',$o);
 $o=wc_get_order($id);
 proof($o->has_status('pending')&&is_wp_error(action_check($id,'edit')),'retry frozen');
 $o->payment_complete('sandbox-only-'.$id);
 $s=gor_state(wc_get_order($id));
 do_action('woocommerce_payment_complete',$id);
 proof($s['paid']===$total&&gor_state(wc_get_order($id))['version']===$s['version'],'payment replay');
 }else{
 $args=['expires'=>$mail['approval_expires'],'token'=>Gastronom\OrderReview\Consent::token($id,$s,$o->get_billing_email(),$mail['approval_expires'],wp_salt('auth'))];
 $s=must(action_check($id,'agree',[],$args))['state'];
 }
 proof($s['status']==='agreed','consent');
 $s=must(action_check($id,'approve',['dispatch_date'=>gmdate('Y-m-d',time()+2*86400)]))['state'];
 $o=wc_get_order($id);$plan=$o->get_meta('_gor_plan');
 proof(is_wp_error(action_check($id,'approve',['dispatch_date'=>gmdate('Y-m-d',time()+2*86400)])) && count(wc_get_order($id)->get_meta('_gor_sandbox_effects'))===1,'duplicate approval blocked');
 proof($s['status']==='approved'&&count($o->get_meta('_gor_sandbox_effects'))===1&&$plan['total_cents']===$total&&$plan['stock_milliunits'][99011]===452&&!isset(gor_hold_book()[$id]),'one simulated receipt, stock, hold released');
 $kg=wc_get_product($pid)->get_meta('_gastronom_cash_stock_kg');
 proof(abs($kg-($card?3.106:3.558))<0.00001&&is_wp_error(action_check($id,'edit'))&&$s['mail']['confirmation']['status']==='sent',"stock $kg kg, locked, confirmation captured");
}
}catch(Throwable $e){echo $e->getMessage().' '.basename($e->getFile()).':'.$e->getLine()."\n";$failed=true;}
finally{
 remove_filter('query',$guard,PHP_INT_MAX);
 $open=$wpdb->get_var('SELECT @@in_transaction');$wpdb->query('ROLLBACK');
 echo "rollback open=$open before=".json_encode($base)." after=".json_encode(counts())."\n";
 if($open!='1'||$base!==counts())exit(7);
}
if($failed)exit(4);
echo "completed\n";
PHP
