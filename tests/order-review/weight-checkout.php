<?php
// Runs after the regular integration suite with network, mail and POS disabled.
if (!function_exists('gastronom_t')) { function gastronom_t($ru,$sk) { return $ru; } }
if (!function_exists('rpsf_has_preorder_checkout_cart')) {
    function rpsf_has_preorder_checkout_cart() { return !empty($GLOBALS['test_pack_cart']); }
}
set_current_screen('front');
if (!WC()->session) { WC()->initialize_session(); }
if (!WC()->cart) { WC()->initialize_cart(); }
$gateway = new class extends WC_Payment_Gateway {
    public function process_payment($order_id) { throw new Exception('Premature charge'); }
};
$gateway->id='woocommerce_payments';
$gateway->title='Card';
$choices=['woocommerce_payments'=>$gateway,'cod'=>new WC_Gateway_COD()];
assert_full(apply_filters('woocommerce_available_payment_gateways',$choices)===$choices, 'normal checkout retains its original gateways');
$pack=new WC_Product_Simple();
$pack->set_name('Рулет'); $pack->set_regular_price('10'); $pack->set_manage_stock(true); $pack->set_stock_quantity(50);
foreach (['_gastronom_weight_preorder'=>'yes','_gastronom_weight_preorder_min_kg'=>.35,
    '_gastronom_weight_preorder_max_kg'=>.45,'_gastronom_cash_stock_kg'=>22.5,'_dotypos_id'=>99011] as $k=>$v) {
    $pack->update_meta_data($k,$v);
}
$pack->save();
foreach (['cod','woocommerce_payments'] as $method) {
    $card=$method!=='cod';
    $w=make_order([$pack,$products[1]]);
    $GLOBALS['test_pack_cart']=true;
    $offered=apply_filters('woocommerce_available_payment_gateways',$choices);
    $choice=$card?'gor_after_weight_woocommerce_payments':'cod';
    assert_full(isset($offered[$choice]) && !isset($offered['woocommerce_payments']), "$method checkout defers card collection");
    $w->set_payment_method($offered[$choice]);
    do_action('woocommerce_checkout_create_order',$w,['payment_method'=>$choice]);
    assert_full($w->get_payment_method()===$method,"$method preserves native payment selection");
    $w->update_meta_data('_gastronom_lang','ru');
    $items=$w->get_items(); $item=reset($items);
    foreach (['_gastronom_weight_preorder'=>'yes','_gastronom_weight_min_kg'=>.35,
        '_gastronom_weight_max_kg'=>.45,'_gastronom_price_per_kg'=>25] as $k=>$v) { $item->update_meta_data($k,$v); }
    $item->save(); $w->save();
    do_action('woocommerce_checkout_order_created',$w);
    do_action('woocommerce_checkout_order_processed',$w->get_id(),['payment_method'=>$choice],$w);
    assert_full($w->needs_payment(), "$method classic checkout uses deferred handler, never free payment_complete");
    $result=$offered[$choice]->process_payment($w->get_id());
    $GLOBALS['test_pack_cart']=false;
    $w=wc_get_order($w->get_id());
    assert_full($result['result']==='success' && $w->has_status('on-hold'), "$method accepted without invoking card gateway");
    assert_full(!$w->needs_payment() && !$w->get_date_paid(), "$method no collection before weighing");
    assert_full(is_wp_error(api_full($w,'approve',['dispatch_date'=>$date])), "$method early approval blocked");
    api_full($w,'edit');
    $row=['product_id'=>$pack->get_id(),'key'=>'item-'.$item->get_id(),'ordered_units'=>2,'price'=>'25','quantity'=>'0','weight_confirmed'=>true];
    $input=['quote'=>['lines'=>[$row]]];
    assert_full(is_wp_error(api_full($w,'save',$input)), "$method rejects zero weight");
    $input['quote']['lines'][0]['quantity']='0.902';
    $over=api_full($w,'save',$input);
    $hold=gor_hold_book()[$w->get_id()][$pack->get_id()];
    assert_full(!is_wp_error($over) && $hold['pieces']===2 && $hold['milli']===902, "$method extra two grams do not reserve a third piece");
    $input['quote']['lines'][0]['quantity']='0.840';
    $r=api_full($w,'save',$input);
    assert_full(!is_wp_error($r) && $r['state']['quote']['lines'][0]['total']===2100, "$method remove missing product and weigh in one edit");
    $r=api_full($w,'proposal');
    if (is_wp_error($r)) { throw new Exception($r->get_error_message()); }
    $w=wc_get_order($w->get_id());
    $s=gor_state($w);
    $html=$s['mail']['proposal-'.$s['revision']]['message']['html'];
    assert_full(str_contains($html,'Предлагаем убрать из заказа') && str_contains($html,'фактический вес 840 г')
        && !str_contains($html,'не хватает'), "$method combined changes with no reason selected");
    assert_full(str_contains($html,$card?'Утвердить и оплатить заказ':'Утвердить заказ'), "$method proposal CTA");
    assert_full(!$w->get_meta('_gor_sandbox_effects'), "$method proposal has no POS effect");
    if ($card) {
        assert_full($w->needs_payment() && (float)$w->get_total()===24.5 && count($w->get_items())===1,'Woo checkout receives exact reviewed amount with shipping');
        assert_full(is_wp_error(api_full($w,'agree',['consent_channel'=>'phone'])), 'no manual card consent');
        assert_full(is_wp_error(api_full($w,'payment',['amount'=>'24.50','reference'=>'test'])), 'no manual card payment');
        $oldKey=$w->get_order_key();
        global $wp;
        $saved=[$_GET,$_POST,$_REQUEST,$wp->query_vars];
        $wp->query_vars['order-pay']=$w->get_id();
        $_GET['key']=$oldKey;
        $_POST=['woocommerce_pay'=>'1','payment_method'=>$method,'terms-field'=>'1'];
        $_REQUEST['woocommerce-pay-nonce']=wp_create_nonce('woocommerce-pay');
        wc_clear_notices();
        $level=ob_get_level();
        $calls=did_action('woocommerce_before_pay_action');
        WC_Form_Handler::pay_action();
        while (ob_get_level()>$level) { ob_end_clean(); }
        [$_GET,$_POST,$_REQUEST,$wp->query_vars]=$saved;
        assert_full(did_action('woocommerce_before_pay_action')===$calls+1 && wc_notice_count('error')===1,
            'native order-pay rejects unchecked terms');
        wc_clear_notices();
        $w=wc_get_order($w->get_id());
        assert_full(!$w->get_meta('_gor_payment_revision') && !$w->is_paid() && $w->needs_payment()
            && gor_state($w)['status']==='awaiting', 'terms error leaves unpaid proposal open for retry');
        assert_full(!is_wp_error(api_full($w,'edit')), 'terms error does not block administrator edits');
        assert_full(!wc_get_order($w->get_id())->needs_payment(), 'editing blocks previous payment link');
        $input['quote']['lines'][0]['quantity']='0.820';
        api_full($w,'save',$input);
        $next=api_full($w,'proposal');
        $w=wc_get_order($w->get_id());
        assert_full(!is_wp_error($next) && $w->get_order_key()!==$oldKey && $w->needs_payment()
            && (float)$w->get_total()===24.0, 'new proposal invalidates previous native payment URL and recalculates');
        $_POST['payment_method']=$method;
        $_POST['terms-field']='1';
        $_POST['terms']='on';
        do_action('woocommerce_before_pay_action',$w);
        unset($_POST['terms']);
        do_action('woocommerce_before_pay_action',$w);
        unset($_POST['payment_method'],$_POST['terms-field']);
        assert_full((int)wc_get_order($w->get_id())->get_meta('_gor_payment_revision')===gor_state($w)['revision'],
            'unchecked duplicate cannot clear an existing payment revision');
        assert_full(is_wp_error(api_full($w,'edit')), 'payment in flight freezes the revision');
        $w->update_status('failed');
        $w=wc_get_order($w->get_id());
        assert_full(gor_state($w)['status']==='awaiting' && $w->needs_payment() && isset(gor_hold_book()[$w->get_id()]),'failed payment retains hold and permits retry');
        $w->payment_complete('sandbox-charge-123');
        $w=wc_get_order($w->get_id());
        $s=gor_state($w);
        assert_full($s['status']==='agreed' && $s['paid']===2400 && !$w->needs_payment(),'Woo payment alone records exact consent');
        do_action('woocommerce_payment_complete',$w->get_id());
        assert_full(gor_state(wc_get_order($w->get_id()))['version']===$s['version'],'payment replay idempotent');
    } else {
        assert_full(!$w->needs_payment(),'COD never offers card payment');
        $entry=$s['mail']['proposal-'.$s['revision']];
        $credentials=['expires'=>$entry['approval_expires'],'token'=>Gastronom\OrderReview\Consent::token($w->get_id(),$s,$w->get_billing_email(),$entry['approval_expires'],wp_salt('auth'))];
        $req=new WP_REST_Request('POST'); $req->set_url_params(['id'=>$w->get_id()]);
        $r=gor_api($req,$credentials);
        assert_full(!is_wp_error($r) && $r['state']['status']==='agreed','customer COD consent without charge');
    }
    $r=api_full($w,'approve',['dispatch_date'=>$date]);
    assert_full(!is_wp_error($r) && $r['state']['status']==='approved', "$method separate final approval");
    assert_full(is_wp_error(api_full($w,'edit')), "$method final approval locks editor");
    $number->setValue($entity,(string)$w->get_id());
    $amount=$card ? 24.0 : 24.5;
    $shipment=gor_packeta_payload(['weight'=>2.25,'cod'=>99,'value'=>99],$entity);
    assert_full((float)$shipment['cod']===($card?0.0:$amount) && (float)$shipment['value']===$amount && $shipment['weight']===2.25, "$method Packeta exact final value, COD and independent parcel weight");
    $glsOrder=(new GLS_Shipping_API_Data($w->get_id()))->generate_post_fields()['ParcelList'][0];
    assert_full((float)($glsOrder['CODAmount']??0)===($card?0.0:$amount) && (float)$glsOrder['Content']===$amount, "$method GLS uses the same reviewed total and COD");
    $plan=wc_get_order($w->get_id())->get_meta('_gor_plan');
    assert_full($plan['stock_milliunits'][99011]===($card?820:840) && $plan['total_cents']===(int)round($amount*100), "$method POS plan has exact mass and amount");
}

// Gross catalog prices and tax based on store address, as on the shop.
// Synthetic tax rate for rounding coverage, not a catalog tax assignment.
update_option('woocommerce_calc_taxes','yes');
update_option('woocommerce_prices_include_tax','yes');
update_option('woocommerce_tax_based_on','base');
update_option('woocommerce_default_country','SK');
WC_Tax::_insert_tax_rate(['tax_rate_country'=>'SK','tax_rate'=>'19.0000','tax_rate_name'=>'TEST','tax_rate_priority'=>1,'tax_rate_shipping'=>0,'tax_rate_class'=>'']);
$taxOrder=wc_create_order();
$taxOrder->set_currency('EUR');
$taxOrder->set_payment_method('woocommerce_payments');
$taxOrder->set_billing_email('tax@example.invalid');
$taxOrder->set_prices_include_tax(true);
$taxOrder->update_meta_data('_gor_weight_checkout','woocommerce_payments');
$taxItem=$taxOrder->add_product($pack,1);
$line=$taxOrder->get_item($taxItem);
foreach (['_gastronom_weight_preorder'=>'yes','_gastronom_weight_min_kg'=>.35,'_gastronom_weight_max_kg'=>.45,'_gastronom_price_per_kg'=>25] as $k=>$v) { $line->update_meta_data($k,$v); }
$line->save();
$taxOrder->calculate_totals(true);
$taxOrder->update_status('on-hold');
api_full($taxOrder,'edit');
$taxInput=['quote'=>['lines'=>[['key'=>'item-'.$taxItem,'quantity'=>'0.421','price'=>'25','product_id'=>$pack->get_id()]]]];
$taxSave=api_full($taxOrder,'save',$taxInput);
assert_full(!is_wp_error($taxSave) && $taxSave['state']['quote']['lines'][0]['total']===1053,'421 g at 25 EUR/kg rounds half a cent up');
$taxProposal=api_full($taxOrder,'proposal');
if(is_wp_error($taxProposal))throw new Exception($taxProposal->get_error_message());
$taxFresh=wc_get_order($taxOrder->get_id());
assert_full((float)$taxFresh->get_total()===10.53 && (float)$taxFresh->get_total_tax()===1.68 && $taxFresh->needs_payment(),'Woo order-pay keeps gross 10.53 including 1.68 test tax');
