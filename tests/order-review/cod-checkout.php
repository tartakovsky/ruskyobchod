<?php
// Count fee calls before WooCommerce can hide a duplicate by its generated ID.
define('ABSPATH','/sandbox/');
function add_action($name,$callback,$priority=10,$args=1) { $GLOBALS['hooks'][$name][$priority][]=$callback; }
function add_filter(...$args) { add_action(...$args); }
function is_admin(){return false;}
function is_checkout(){return true;}
function rpsf_has_preorder_checkout_cart(){return $GLOBALS['weighted'];}
function gor_weight_payable(){}
function gls_current_lang_code(){return $GLOBALS['language'];}
function WC(){return $GLOBALS['store'];}
function check_cod($pass,$label){if(!$pass)throw new Exception('FAIL '.$label);echo "PASS $label\n";}
$store=new class {
    public $session,$cart,$method='cod',$fees=[];
    public function __construct(){ $this->session=$this->cart=$this; }
    public function get($key){return $this->method;}
    public function add_fee($name,$amount,$taxable){$this->fees[]=$amount;}
};
require __DIR__.'/../../wordpress/wp-content/mu-plugins/rusky-commerce-adjustments.php';
require __DIR__.'/../../wordpress/wp-content/plugins/gastronom-stock-fix/gastronom-stock-fix.php';
$fees=array_merge(...array_values($hooks['woocommerce_cart_calculate_fees']));
$descriptions=array_merge(...array_values($hooks['woocommerce_gateway_description']));
check_cod(count($fees)===1 && count($descriptions)===1,'one fee and one gateway description callback');
foreach (['ru','sk'] as $language) {
    $notice=$language==='ru'?'После взвешивания':'Po odvážení';
    foreach ([true,false] as $weighted) {
        $store->method='cod';
        $store->fees=[];
        foreach ($fees as $fee) { $fee(); }
        check_cod($store->fees===[2.0],"$language COD adds two euros once");
        $text=$descriptions[0]($weighted?$notice:'default','cod');
        check_cod(substr_count($text,'2,00 €')===1 && str_contains($text,$notice)===$weighted
            && !str_contains($text,'default'),"$language COD preserves weight notice only for packs");
        $store->method='woocommerce_payments';
        $store->fees=[];
        foreach ($fees as $fee) { $fee(); }
        check_cod(!$store->fees && $descriptions[0]('Card','woocommerce_payments')==='Card',"$language card has no fee or text override");
    }
}
