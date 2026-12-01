<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

include_once _PS_MODULE_DIR_.'billwerksubscription/classes/BillwerkConfirmationGuard.php';
include_once _PS_MODULE_DIR_.'billwerksubscription/classes/BillwerkChargeAmount.php';
include_once _PS_MODULE_DIR_.'billwerksubscription/classes/BillwerkHandle.php';
include_once _PS_MODULE_DIR_.'billwerksubscription/classes/BillwerkLock.php';

class BillwerkSubscriptionConfirmationModuleFrontController extends ModuleFrontControllerCore
{
    public function postProcess()
    {
        parent::postProcess();

        if (!Configuration::get('BILLWERKSUBSCRIPTION_ENABLED')) {
            exit('Frisbii Subscription is not enabled');
        }

        $order_type = Tools::getValue('t');
        $session_customer_id = (int) $this->context->customer->id;
        if (!in_array($order_type, ['ch', 's'], true)) {
            $this->backToCheckout();
        }
        if (!$this->context->customer->isLogged()) {
            // The customer may already have paid: resume this confirmation after login, never drop it
            $this->loginAndReturn($order_type);
        }

        if ('ch' == $order_type) {
            // FP-39: the charge handle is "<prefix of this shop>-<cart id>"; any other handle is not ours
            $charge_handle = Tools::getValue('invoice');
            $cart_id = BillwerkHandle::cartIdOf($charge_handle, 'charge');
            if (null === $cart_id) {
                $this->undoOldHandle('ch', $charge_handle, $session_customer_id);
                $this->backToCheckout();
            }

            $invoice = BillwerkPlusApi::getInvoice($charge_handle);
            $invoice = $invoice['response'] ?? null;

            $cart = new Cart($cart_id);
            if (!Validate::isLoadedObject($cart)
                || !BillwerkConfirmationGuard::isPaidInvoice($invoice, $charge_handle)
                || !BillwerkConfirmationGuard::ownsCart($session_customer_id, $cart->id_customer)) {
                $this->backToCheckout();
            }

            // FP-43: one request per cart at a time; a request that waited finds the order already made
            $this->enterCart($cart);

            // The cart must still need exactly what was paid (FP-34)
            $cart_currency = new Currency((int) $cart->id_currency);
            if (!BillwerkConfirmationGuard::amountMatches(
                $invoice['amount'] ?? null,
                BillwerkChargeAmount::forCart($cart),
                $invoice['currency'] ?? null,
                $cart_currency->iso_code
            )) {
                $this->refuse($cart, 'paid amount or currency does not match the cart', $this->undoChargeCallback($invoice, $cart));
            }

            $product = $this->module->getSubscriptionProduct($cart);
            $customer = new Customer($cart->id_customer);
            $sub_handle = BillwerkHandle::subscription($cart->id);
            // FP-41: one subscription line with quantity 1, as in the subscription-only cart. The charge does not
            // include this line and its price is set to 0, so a higher quantity would be delivered free.
            if ($product && !BillwerkConfirmationGuard::hasSingleSubscriptionLine($cart->getProducts(), BillwerkChargeAmount::subscriptionProductIds($cart))) {
                $this->refuse($cart, 'the cart has more than one subscription line or a subscription quantity other than 1', $this->undoChargeCallback($invoice, $cart));
            }
            if ($product && !BillwerkSubscriptionSubscriptions::getById($sub_handle)) {
                $resolved = BillwerkHandle::resolveCustomer($customer);
                if (null === $resolved || !$resolved['exists']) {
                    $this->refuse($cart, 'the Frisbii customer could not be found', $this->undoChargeCallback($invoice, $cart));
                }
                $customer_handle = $resolved['handle'];
                $source = $this->getVerifiedPaymentMethod(Tools::getValue('payment_method'), $customer_handle);
                if (null === $source) {
                    // The charge is paid and owned by this customer, so release it instead of keeping it
                    $this->refuse($cart, 'the payment method could not be verified', $this->undoChargeCallback($invoice, $cart));
                }

                $data['handle'] = $sub_handle;
                $data['plan'] = $product['plan_handle'];
                $data['customer'] = $customer_handle;
                $data['source'] = $source;
                $result = $this->module->createSubscription($data);
                if (!BillwerkConfirmationGuard::isSubscriptionCreated($result, $sub_handle)) {
                    // FP-37: the answer was an error or got lost. The subscription may still exist (a retry or a
                    // time-out), so ask Frisbii once. If it is not there, no order is made: the product is priced 0
                    // and would be delivered free.
                    $existing = BillwerkPlusApi::getSubscription($sub_handle);
                    if (!BillwerkConfirmationGuard::isSubscriptionOf($existing['response'] ?? null, $sub_handle, $customer_handle)) {
                        $this->refuse(
                            $cart,
                            'the subscription could not be created ('.BillwerkConfirmationGuard::describeFailure($result).')',
                            $this->undoChargeCallback($invoice, $cart)
                        );
                    }
                }

                BillwerkSubscriptionSubscriptions::saveSubscription($cart->id_shop, $cart->id, $product['id_product'],
                    $data['handle'], $product['plan_handle'], $customer_handle, $customer->id);
            }
        }

        if ('s' == $order_type) {
            // FP-39: the handle is "sub-<prefix of this shop>-<cart id>"; any other handle is not ours
            $sub_handle = Tools::getValue('subscription');
            $sub_cart_id = BillwerkHandle::cartIdOf($sub_handle, 'subscription');
            if (null === $sub_cart_id) {
                $this->undoOldHandle('s', $sub_handle, $session_customer_id);
                $this->backToCheckout();
            }

            $subscription = BillwerkPlusApi::getSubscription($sub_handle);
            $subscription = $subscription['response'] ?? null;

            $cart = new Cart($sub_cart_id);
            if (!Validate::isLoadedObject($cart)
                || !BillwerkConfirmationGuard::ownsCart($session_customer_id, $cart->id_customer)) {
                $this->backToCheckout();
            }

            // FP-43: one request per cart at a time; a request that waited finds the order already made
            $this->enterCart($cart);

            // FP-39: the subscription must belong to the Frisbii customer of the cart owner. When Frisbii gives no
            // answer (time-out, 5xx) the customer is looked up once more; if it still fails the subscription is
            // live and paid, so it is ended and refunded, as in the mixed cart (Bugbot)
            $customer_handle = $this->customerHandleOf($cart);
            if (null === $customer_handle) {
                $customer_handle = $this->customerHandleOf($cart);
            }
            if (null === $customer_handle) {
                $this->refuse($cart, 'the Frisbii customer could not be found', function () use ($sub_handle) {
                    return BillwerkPlusApi::expireSubscription($sub_handle, 'full_refund');
                });
            }
            if (!BillwerkConfirmationGuard::isSubscriptionOf($subscription, $sub_handle, $customer_handle)) {
                $this->backToCheckout();
            }

            // The cart must still hold only the subscription product the session was created for (FP-34)
            $products = $cart->getProducts();
            $product = current($products);
            if (!BillwerkConfirmationGuard::isCartUnchangedForSubscription(
                $products,
                $product ? BillwerkSubscriptionProduct::getByShopProductId($product['id_product'], $cart->id_shop) : null,
                $subscription
            )) {
                $this->refuse($cart, 'the cart changed after the subscription session was created', function () use ($sub_handle) {
                    // Ends the subscription now and refunds what was paid for it
                    return BillwerkPlusApi::expireSubscription($sub_handle, 'full_refund');
                });
            }

            // "active" is also true for a trial or a subscription in dunning: a payment must be settled (FP-34)
            if (!BillwerkConfirmationGuard::hasSettledPayment($subscription)) {
                // No order is made, so the live subscription must end too: it would bill later (end of trial) and
                // the customer could not start again (the handle is built from the cart id)
                $this->refuse($cart, 'the subscription has no settled payment (trial, dunning or unpaid)', function () use ($sub_handle) {
                    return BillwerkPlusApi::expireSubscription($sub_handle, 'full_refund');
                });
            }

            $customer = new Customer($cart->id_customer);
            $shop_id = Context::getContext()->shop->id;
            if (!BillwerkSubscriptionSubscriptions::getById($sub_handle)) {
                BillwerkSubscriptionSubscriptions::saveSubscription($shop_id, $cart->id, $product['id_product'],
                    $subscription['handle'], $subscription['plan'], $subscription['customer'], $customer->id);
            }
        }

        // The cart owner was checked above and equals the session customer: only their own key is ever used (FP-34)
        $customer = $this->context->customer;

        // order hasn't been placed with webhook yet
        if (!$cart->orderExists()) {
            $currency = $this->context->currency;

            $total = (float) $cart->getOrderTotal(true, Cart::BOTH);

            $order_status = _PS_OS_PAYMENT_;
            $this->module->validateOrder($cart->id, $order_status, $total, $this->module->displayName,
                null, null, (int) $currency->id, false, $customer->secure_key);
        }

        $this->toOrderConfirmation($cart);
    }

    /**
     * FP-43: hold a lock on the cart until this request ends. Without it, two returns for the same cart (double
     * click, reload, replay) can both pass orderExists() and both call saveSubscription() and validateOrder().
     * Called only after the cart owner was checked.
     */
    private function enterCart($cart)
    {
        if (!BillwerkLock::acquire('cart-'.(int) $cart->id)) {
            $this->cartBusy($cart);
        }
        if ($cart->orderExists()) {
            $this->toOrderConfirmation($cart);
        }
    }

    /**
     * The cart lock is held by another request. The customer has paid and the first request may still be working
     * (a Frisbii call can take 30 s). Never send them to the checkout: look for the order, wait once or twice more,
     * then show the orders.
     *
     * @param string|null $oldHandle set for an old-handle return: the existing order is then not shown at once,
     *                               because this payment may be a second charge that undoOldHandle() must still
     *                               check and release (Bugbot). The same URL is tried again instead.
     */
    private function cartBusy($cart, $oldHandle = null)
    {
        PrestaShopLogger::addLog(
            sprintf('Frisbii Subscription: cart %d is still busy in another request', (int) $cart->id),
            2,
            null,
            'Cart',
            (int) $cart->id,
            true
        );
        if (null === $oldHandle && $cart->orderExists()) {
            $this->toOrderConfirmation($cart);
        }
        $attempt = (int) Tools::getValue('wait');
        if ($attempt < 2) {
            $query = $this->returnQuery(Tools::getValue('t'));
            $query['wait'] = $attempt + 1;
            Tools::redirect($this->context->link->getModuleLink('billwerksubscription', 'confirmation', $query, true));
        }
        if (null !== $oldHandle) {
            PrestaShopLogger::addLog(
                sprintf('Frisbii Subscription: the old payment %s of cart %d could not be checked (cart busy). If the cart has an order from another payment, cancel or refund %s by hand', $oldHandle, (int) $cart->id, $oldHandle),
                3,
                null,
                'Cart',
                (int) $cart->id,
                true
            );
        }
        Tools::redirect($this->context->link->getPageLink('history', true));
    }

    /**
     * Bugbot: a payment that was started before the upgrade to 1.1.4 comes back with an old handle ("<cart id>" or
     * "sub-<cart id>"). Such a handle is not proven to be this shop's, so no order is made. But when the cart is the
     * session customer's and Frisbii shows the payment as paid by the same Frisbii customer, it is released or
     * refunded instead of being left live.
     */
    private function undoOldHandle($order_type, $handle, $session_customer_id)
    {
        $pattern = 'ch' === $order_type ? '/^([1-9][0-9]{0,9})$/D' : '/^sub-([1-9][0-9]{0,9})$/D';
        if (!is_string($handle) || 1 !== preg_match($pattern, $handle, $m)) {
            return;
        }
        $cart = new Cart((int) $m[1]);
        if (!Validate::isLoadedObject($cart) || !BillwerkConfirmationGuard::ownsCart($session_customer_id, $cart->id_customer)) {
            return;
        }
        if (!BillwerkLock::acquire('cart-'.(int) $cart->id)) {
            $this->cartBusy($cart, $handle);
        }
        // The cart may already have an order. If that order was made with this very payment (before the upgrade), show
        // it. If it was made with another payment, this old payment is a second charge and is released below, so the
        // customer is not charged twice (Bugbot).
        if ($cart->orderExists() && $this->orderMadeWith($cart, $order_type, $handle)) {
            $this->toOrderConfirmation($cart);
        }
        $customer_handle = $this->customerHandleOf($cart);
        if (null === $customer_handle) {
            return;
        }

        $reason = 'the payment was started before the upgrade to 1.1.4 and has an old handle ('.$handle.')';
        if ('ch' === $order_type) {
            $answer = BillwerkPlusApi::getInvoice($handle);
            $invoice = $answer['response'] ?? null;
            if (!BillwerkConfirmationGuard::isPaidInvoice($invoice, $handle) || ($invoice['customer'] ?? null) !== $customer_handle) {
                return;
            }
            $this->refuse($cart, $reason, $this->undoChargeCallback($invoice, $cart, $handle), true);
        }

        $answer = BillwerkPlusApi::getSubscription($handle);
        if (!BillwerkConfirmationGuard::isSubscriptionOf($answer['response'] ?? null, $handle, $customer_handle)) {
            return;
        }
        $this->refuse($cart, $reason, function () use ($handle) {
            return BillwerkPlusApi::expireSubscription($handle, 'full_refund');
        }, true);
    }

    /**
     * True when the order of this cart was made with this payment handle (or when that cannot be told: then nothing
     * is refunded). The order hook stores the charge handle ("ch") or the subscription handle ("s") of the return URL.
     */
    private function orderMadeWith($cart, $order_type, $handle)
    {
        $row = BillwerkSubscriptionOrder::getByShppIdOrderId((int) $cart->id_shop, (int) Order::getIdByCartId((int) $cart->id));
        if (!is_array($row)) {
            return true;
        }
        $stored = 'ch' === $order_type ? ($row['inv_handle'] ?? '') : ($row['sub_handle'] ?? '');

        return $stored === $handle;
    }

    private function toOrderConfirmation($cart)
    {
        Tools::redirect('index.php?controller=order-confirmation&id_cart='.
            (int) $cart->id.'&id_module='.
            (int) $this->module->id.'&id_order='.
            (int) Order::getIdByCartId((int) $cart->id).'&key='.
            $this->context->customer->secure_key);
    }

    /**
     * Log why an order was refused, cancel the payment at Frisbii, then send the customer back to the checkout.
     * The payment is the customer's own (owner and invoice were checked first), so it is released or refunded.
     *
     * @param callable|null $undo returns the Frisbii API answer of the cancel or refund call
     */
    private function refuse($cart, $reason, $undo = null, $undoWithOrder = false)
    {
        // Never undo a payment that already has an order, unless the caller knows this payment is a second one
        if (null !== $undo && ($undoWithOrder || !$cart->orderExists())) {
            $answer = $undo();
            $code = (int) ($answer['code'] ?? 0);
            $reason .= 200 === $code
                ? '. The payment was cancelled or refunded at Frisbii'
                : sprintf('. The payment could NOT be cancelled at Frisbii (HTTP %d): cancel or refund it by hand', $code);
        }

        PrestaShopLogger::addLog(
            sprintf('Frisbii Subscription: order refused for cart %d: %s', (int) $cart->id, $reason),
            3,
            null,
            'Cart',
            (int) $cart->id,
            true
        );
        if ($undoWithOrder && $cart->orderExists()) {
            $this->toOrderConfirmation($cart);
        }
        $this->backToCheckout();
    }

    /**
     * An authorized charge is released; a settled one is refunded in full.
     *
     * @return callable
     */
    private function undoChargeCallback($invoice, $cart, $handle = null)
    {
        $handle = null === $handle ? BillwerkHandle::charge($cart->id) : $handle;

        return function () use ($invoice, $handle) {
            if ('settled' === $invoice['state']) {
                return BillwerkPlusApi::refundInvoice($handle);
            }

            return BillwerkPlusApi::cancelCharge($handle);
        };
    }

    /**
     * Send a logged-out customer to the login page and bring them back to this same confirmation.
     * Ownership is checked after login, so nothing is refunded or ordered for an unknown session.
     */
    private function loginAndReturn($order_type)
    {
        $back = $this->context->link->getModuleLink('billwerksubscription', 'confirmation', $this->returnQuery($order_type), true);
        Tools::redirect($this->context->link->getPageLink('authentication', true, null, ['back' => $back]));
    }

    /**
     * The query of this confirmation page, so the customer can be brought back to it.
     *
     * @return array
     */
    private function returnQuery($order_type)
    {
        $query = ['t' => $order_type];
        foreach (['invoice', 'subscription', 'payment_method'] as $key) {
            $value = Tools::getValue($key);
            if (is_string($value) && preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $value)) {
                $query[$key] = $value;
            }
        }

        return $query;
    }

    /**
     * FP-39: the Frisbii customer handle of the cart owner, or null when it cannot be told.
     */
    private function customerHandleOf($cart)
    {
        $resolved = BillwerkHandle::resolveCustomer(new Customer((int) $cart->id_customer));

        return null !== $resolved && $resolved['exists'] ? $resolved['handle'] : null;
    }

    private function backToCheckout()
    {
        Tools::redirect('index.php?controller=order&step=3');
    }

    private function getVerifiedPaymentMethod($payment_method, $customer_handle)
    {
        if (!is_string($payment_method) || !preg_match('/^[A-Za-z0-9_-]{1,64}$/D', $payment_method)) {
            return null;
        }

        $result = BillwerkPlusApi::getPaymentMethod($payment_method);
        if (200 == $result['code'] && BillwerkConfirmationGuard::isActiveMethodOf($result['response'], $customer_handle)) {
            return $payment_method;
        }

        return null;
    }
}
