<?php
declare(strict_types=1);

use Gastronom\OrderReview\Review;

// Classic checkout captures the choice. Only the native order-pay page runs the card gateway.
add_filter('woocommerce_available_payment_gateways', static function ($gateways) {
    if (!function_exists('rpsf_has_preorder_checkout_cart') || !rpsf_has_preorder_checkout_cart()
        || (is_admin() && !wp_doing_ajax()) || is_order_received_page()) { return $gateways; }
    $options = [];
    foreach ($gateways as $id => $gateway) {
        $cod = $id === 'cod';
        if (!$cod && !in_array($id, ['woocommerce_payments', 'stripe'], true)) { continue; }
        $choice = new class extends WC_Payment_Gateway {
            public function process_payment($order_id) {
                $order = wc_get_order($order_id);
                if (!$order || !gor_managed($order) || !$order->has_status('pending')
                    || !$order->get_meta('_gor_weight_checkout') || !Review::hasPacks(gor_state($order)['original'])) {
                    throw new Exception(gastronom_t('Обновите оформление заказа.', 'Obnovte pokladňu.'));
                }
                if (!$order->update_status('on-hold')) {
                    throw new Exception(gastronom_t('Не удалось сохранить заказ.', 'Objednávku sa nepodarilo uložiť.'));
                }
                WC()->session->__unset('order_awaiting_payment');
                WC()->cart->empty_cart();
                return ['result'=>'success', 'redirect'=>$this->get_return_url($order)];
            }
        };
        $choice->id = $cod ? 'cod' : 'gor_after_weight_'.$id;
        $choice->title = $gateway->get_title();
        $choice->description = $cod
            ? gastronom_t('После взвешивания пришлём точную сумму по электронной почте. Подтвердите заказ и оплатите при получении.', 'Po odvážení vám e-mailom pošleme presnú sumu. Objednávku potvrďte a zaplaťte pri prevzatí.')
            : gastronom_t('После взвешивания пришлём точную сумму и ссылку для подтверждения и оплаты. Сейчас платить не нужно.', 'Po odvážení vám e-mailom pošleme presnú sumu a odkaz na potvrdenie a úhradu. Teraz neplatíte.');
        $options[$choice->id] = $choice;
    }
    return $options;
}, PHP_INT_MAX);

add_action('woocommerce_checkout_create_order', static function ($order, $data) {
    if (!function_exists('rpsf_has_preorder_checkout_cart') || !rpsf_has_preorder_checkout_cart()) { return; }
    $choice = $data['payment_method'] ?? '';
    $method = $choice === 'cod' ? 'cod' : substr($choice, strlen('gor_after_weight_'));
    if (!in_array($choice, ['cod', 'gor_after_weight_woocommerce_payments', 'gor_after_weight_stripe'], true)) {
        throw new Exception(gastronom_t('Обновите способ оплаты.', 'Aktualizujte spôsob platby.'));
    }
    $order->set_payment_method($method);
    $order->update_meta_data('_gor_weight_checkout', $method);
}, 100, 2);

// The Store API must not submit an estimated amount through an express wallet.
add_action('woocommerce_store_api_checkout_update_order_from_request', static function ($order) {
    if (function_exists('rpsf_cart_has_preorder_items') && rpsf_cart_has_preorder_items()) {
        throw new Automattic\WooCommerce\StoreApi\Exceptions\RouteException('gor_weight_checkout',
            gastronom_t('Для взвешивания оформите заказ через обычную кассу.', 'Pri váženom tovare použite štandardnú pokladňu.'), 409);
    }
}, 5);

function gor_weight_payable(WC_Order $order, array $s): bool {
    $mail = $s['mail']['proposal-'.$s['revision']] ?? [];
    return Review::awaitsCard($s) && $s['status'] === 'awaiting'
        && $s['sent_revision'] === $s['revision'] && ($mail['status'] ?? '') === 'sent'
        && ($mail['approval_expires'] ?? 0) > time()
        && $order->get_payment_method() === $order->get_meta('_gor_weight_checkout')
        && !$order->get_date_paid() && $order->has_status(['on-hold','failed','pending'])
        && $s['source_fingerprint'] === gor_source_fingerprint($order)
        && (int) round($order->get_total('edit') * 100) === Review::total($s['quote']);
}

add_filter('woocommerce_order_needs_payment', static function ($needs, $order) {
    if (!$order->get_meta('_gor_weight_checkout') || !$order->get_id()) { return $needs; }
    return gor_weight_payable($order, gor_state($order));
}, PHP_INT_MAX, 2);

// Only the creation request must enter process_payment(). Otherwise Woo would
// complete the estimated order as a free purchase. Never enable an order-pay URL here.
add_action('woocommerce_checkout_order_processed', static function ($id, $data, $created) {
    if (!$created->get_meta('_gor_weight_checkout')) { return; }
    add_filter('woocommerce_order_needs_payment', static function ($needs, $order) use ($created) {
        return $order === $created && $order->has_status('pending') ? true : $needs;
    }, PHP_INT_MAX, 2);
}, 100, 3);

add_filter('woocommerce_email_enabled_customer_processing_order', static function ($enabled, $order) {
    return $order instanceof WC_Order && $order->get_meta('_gor_weight_checkout') ? false : $enabled;
}, 1000, 2);

// Persist the reviewed lines before issuing the native payment URL. The original
// snapshot remains in Review. Abort if Woo taxes/fees change even one cent.
function gor_prepare_weight_payment(WC_Order $order, array &$s): void {
    if (!Review::awaitsCard($s)) { return; }
    if ($order->get_date_paid() || !$order->has_status(['on-hold','failed'])
        || $order->get_payment_method() !== $order->get_meta('_gor_weight_checkout')
        || $order->get_currency() !== 'EUR' || $order->get_coupon_codes()) {
        throw new DomainException('Проверьте оплату, скидки и статус заказа.');
    }
    $existing = [];
    foreach ($order->get_items() as $item) {
        $key = $item->get_meta('_gor_line_key') ?: 'item-'.$item->get_id();
        $existing[$key] = $item;
    }
    $location = $order->get_taxable_location();
    $items = [];
    foreach ($s['quote']['lines'] as $line) {
        $key = $line['key'];
        $product = wc_get_product($line['product_id']);
        if (!$product || isset($items[$key])) { throw new DomainException('Некорректная позиция заказа.'); }
        $item = $existing[$key] ?? new WC_Order_Item_Product();
        unset($existing[$key]);
        if (!$item->get_id()) { $item->set_product($product); }
        $item->update_meta_data('_gor_line_key', $key);
        $pack = $line['unit'] === 'kg' && empty($line['bulk_weight']);
        $item->set_quantity($pack ? $line['ordered_units'] : $line['qty']/1000);
        if ($pack) {
            $item->update_meta_data('_gastronom_weight_preorder','yes');
            $item->update_meta_data('_gastronom_actual_weight_kg', $line['qty']/1000);
            $item->update_meta_data('_gastronom_weight_confirmed','yes');
            $item->update_meta_data('_gastronom_price_per_kg', $line['rate']/100);
            foreach (['weight_min_kg','weight_max_kg'] as $field) { $item->update_meta_data('_gastronom_'.$field, $line[$field]); }
        }
        $gross = $line['total']/100;
        $rates = wc_tax_enabled() && $product->is_taxable()
            ? WC_Tax::get_rates_from_location($product->get_tax_class(), [$location['country'],$location['state'],$location['postcode'],$location['city']]) : [];
        $net = $gross - array_sum(WC_Tax::calc_tax($gross, $rates, true));
        $item->set_subtotal($net);
        $item->set_total($net);
        $items[$key] = $item;
    }
    wc_transaction_query('start');
    try {
        foreach ($existing as $item) { $order->remove_item($item->get_id()); }
        foreach ($items as $item) { if (!$item->get_id()) { $order->add_item($item); } }
        $order->calculate_totals(true);
        foreach ($s['quote']['lines'] as $line) {
            $item = $items[$line['key']];
            if ((int)round(100*($item->get_total()+$item->get_total_tax())) !== $line['total']) {
                throw new DomainException('Проверьте налог и сумму позиции заказа.');
            }
        }
        if ((int)round(100*$order->get_total('edit')) !== Review::total($s['quote'])) {
            throw new DomainException('Итог WooCommerce не совпадает с расчётом.');
        }
        $order->delete_meta_data('_gor_payment_revision');
        $order->set_order_key(wc_generate_order_key());
        $order->save();
        $s['source_fingerprint'] = gor_source_fingerprint(wc_get_order($order->get_id()));
        gor_save($order, $s);
        wc_transaction_query('commit');
    } catch (Throwable $e) {
        wc_transaction_query('rollback');
        throw new DomainException('Не удалось подготовить окончательную сумму к оплате.', 0, $e);
    }
}

// A retry can outlive the stock timeout of the original checkout.
// The review ledger owns its reservation until the payment result is known.
add_filter('woocommerce_cancel_unpaid_order', static function ($cancel, $order) {
    return $order->get_meta('_gor_weight_checkout') && $order->get_meta('_gor_payment_revision')
        ? false : $cancel;
}, PHP_INT_MAX, 2);

add_action('woocommerce_before_pay_action', static function ($order) {
    if (!$order->get_meta('_gor_weight_checkout')) { return; }
    // WC_Form_Handler::pay_action checks terms immediately after this hook.
    // Let Woo show its validation error without starting or clearing a payment.
    if (!empty($_POST['terms-field']) && empty($_POST['terms'])) { return; }
    $lock = '_gor_lock_'.$order->get_id();
    $valid = false;
    if (add_option($lock, time(), '', false)) {
        try {
            $fresh = wc_get_order($order->get_id());
            $s = gor_state($fresh);
            $valid = $fresh->get_status() === $order->get_status()
                && hash_equals($fresh->get_order_key(), $order->get_order_key())
                && gor_weight_payable($fresh, $s) && ($_POST['payment_method'] ?? '') === $fresh->get_payment_method();
            if ($valid) {
                $fresh->update_meta_data('_gor_payment_revision', $s['revision']);
                $fresh->save_meta_data();
                // Do not carry the previous attempt's failed status into a new payment.
                if ($fresh->has_status('failed')) {
                    $valid = $order->update_status('pending') && wc_get_order($order->get_id())->has_status('pending');
                }
            }
        } finally { delete_option($lock); }
    }
    if (!$valid) { wp_die(esc_html(gastronom_t('Откройте актуальное письмо с расчётом.', 'Otvorte aktuálny e-mail s výpočtom.')), '', ['response'=>409]); }
});

function gor_reconcile_payment(WC_Order $order, array $s): array {
    if (Review::awaitsCard($s) && (!$order->get_transaction_id()
        || $order->get_payment_method() !== $order->get_meta('_gor_weight_checkout')
        || $s['source_fingerprint'] !== gor_source_fingerprint($order))) {
        throw new DomainException('Проверьте платёж и актуальный состав заказа.');
    }
    return Review::recordPayment($s, (int)round($order->get_total('edit')*100),
        (int)$order->get_meta('_gor_payment_revision'), gmdate('Y-m-d H:i:s'));
}
