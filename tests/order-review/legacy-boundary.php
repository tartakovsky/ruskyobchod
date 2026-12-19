<?php
require __DIR__.'/wp-fixture.php';
require __DIR__.'/../../wordpress/wp-content/mu-plugins/rusky-weight-preorder.php';
require __DIR__.'/../../wordpress/wp-content/mu-plugins/rusky-preorder-notifications.php';
function boundary($ok, $label) {
    if (!$ok) { throw new Exception('FAIL '.$label); }
    echo "PASS $label\n";
}
$new=new WC_Order(12055);
$new->items=[new WC_Order_Item_Product(4,10)];
$old=clone $new;
$old->id=12054;
$old->created='2026-09-09 00:00:00';
$GLOBALS['orders']=[$old->id=>$old,$new->id=>$new];
boundary(rwp_order_has_preorder_weight($new) && !gastronom_order_requires_weight_confirmation($new),
    'managed weight item remains visible without a second editor');
boundary(gastronom_order_requires_weight_confirmation($old) && rpn_legacy_order($old->id)===$old,
    'unmanaged historical order keeps legacy controls');
foreach ([$new,$new->id] as $input) {
    rpn_send_preorder_created_emails($input);
    rpn_send_weight_confirmation_email($input);
    rpn_mark_weight_confirmed_order_ready($input);
}
rwp_prepare_checkout_processed_order($new->id, [], $new);
boundary(!$new->meta && !rpn_legacy_order($new),'legacy checkout, notifications and status transitions skip managed orders');
boundary(!apply_filters('woocommerce_can_restore_order_stock',true,$new)
    && !apply_filters('woocommerce_can_reduce_order_stock',true,$new),'standalone review still protects stock without the MU guard');
$old->meta['_gor_state']=['schema'=>1];
boundary(!rpn_legacy_order($old) && !gastronom_order_requires_weight_confirmation($old),
    'saved review overrides legacy date');
