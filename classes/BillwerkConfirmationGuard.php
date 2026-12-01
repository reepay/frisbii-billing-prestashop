<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class BillwerkConfirmationGuard
{
    const PAID_INVOICE_STATES = ['authorized', 'settled'];

    public static function isPaidInvoice($invoice, $cartId)
    {
        return is_array($invoice)
            && isset($invoice['handle'], $invoice['type'], $invoice['state'])
            && 'ch' === $invoice['type']
            && (string) $cartId === (string) $invoice['handle']
            && in_array($invoice['state'], self::PAID_INVOICE_STATES, true);
    }

    public static function ownsCart($sessionCustomerId, $cartCustomerId)
    {
        return (int) $sessionCustomerId > 0 && (int) $sessionCustomerId === (int) $cartCustomerId;
    }

    public static function isActiveMethodOf($response, $customerHandle)
    {
        return is_array($response)
            && isset($response['state'], $response['customer'])
            && 'active' === $response['state']
            && (string) $customerHandle === (string) $response['customer'];
    }

    /**
     * True when the cart still holds exactly what the subscription session was created for:
     * one product line, quantity 1, a subscription product, and the plan Frisbii created.
     *
     * @param array $products result of Cart::getProducts()
     * @param array|false|null $subscriptionProduct the module's mapping row for the product (needs id_product, plan_handle)
     * @param array|null $subscription Frisbii subscription (needs plan)
     */
    public static function isCartUnchangedForSubscription($products, $subscriptionProduct, $subscription)
    {
        if (!is_array($products) || 1 !== count($products)
            || !is_array($subscriptionProduct) || !isset($subscriptionProduct['id_product'], $subscriptionProduct['plan_handle'])
            || !is_array($subscription) || !isset($subscription['plan'])) {
            return false;
        }

        $line = current($products);

        return is_array($line)
            && isset($line['id_product'], $line['cart_quantity'])
            && 1 === (int) $line['cart_quantity']
            && (int) $line['id_product'] === (int) $subscriptionProduct['id_product']
            && (string) $subscriptionProduct['plan_handle'] === (string) $subscription['plan'];
    }

    /**
     * FP-41: a cart with a subscription product may hold exactly one subscription line, and its quantity must be 1.
     * This is the rule of the subscription-only cart (FP-31, FP-34), applied to a mixed cart as well. A subscription
     * is created once, but its product line is priced 0 for every unit, so a higher quantity would be delivered free.
     *
     * @param array $products result of Cart::getProducts()
     * @param int[] $subscriptionProductIds ids of the products that are subscription products
     */
    public static function hasSingleSubscriptionLine($products, $subscriptionProductIds)
    {
        if (!is_array($products) || !is_array($subscriptionProductIds)) {
            return false;
        }

        $ids = array_map('intval', $subscriptionProductIds);
        $lines = 0;
        foreach ($products as $line) {
            if (!is_array($line) || !isset($line['id_product'])) {
                return false;
            }
            if (in_array((int) $line['id_product'], $ids, true)) {
                ++$lines;
                if (!isset($line['cart_quantity']) || 1 !== (int) $line['cart_quantity']) {
                    return false;
                }
            }
        }

        return 1 === $lines;
    }

    /**
     * True when the paid invoice has the amount and currency the cart requires now.
     *
     * @param mixed $invoiceAmount Frisbii invoice amount, minor units
     * @param int $expectedMinorUnits amount calculated from the cart (BillwerkChargeAmount::forCart())
     */
    public static function amountMatches($invoiceAmount, $expectedMinorUnits, $invoiceCurrency, $cartCurrency)
    {
        return (is_int($invoiceAmount) || (is_string($invoiceAmount) && ctype_digit($invoiceAmount)))
            && (int) $expectedMinorUnits > 0
            && (int) $invoiceAmount === (int) $expectedMinorUnits
            && is_string($invoiceCurrency) && is_string($cartCurrency)
            && '' !== $cartCurrency
            && 0 === strcasecmp($invoiceCurrency, $cartCurrency);
    }

    /**
     * True when Frisbii shows a real payment for the subscription: not in trial, not in dunning,
     * and at least one settled invoice. A missing field counts as "not paid" (fail closed).
     *
     * @param array|null $subscription Frisbii subscription (needs in_trial, dunning_invoices, settled_invoices)
     */
    public static function hasSettledPayment($subscription)
    {
        return is_array($subscription)
            && isset($subscription['in_trial'], $subscription['dunning_invoices'], $subscription['settled_invoices'])
            && false === $subscription['in_trial']
            && is_int($subscription['dunning_invoices']) && 0 === $subscription['dunning_invoices']
            && is_int($subscription['settled_invoices']) && $subscription['settled_invoices'] >= 1;
    }

    /**
     * FP-37: true only when Frisbii answered the "create subscription" call with success (HTTP 200 or 201)
     * and returned the handle we asked for. Anything else (error, time-out, empty or other handle) is a failure.
     *
     * @param array|null $result answer of BillwerkPlusApi::createSubscription() (code, response)
     */
    public static function isSubscriptionCreated($result, $subHandle)
    {
        return is_array($result)
            && isset($result['code'])
            && in_array((int) $result['code'], [200, 201], true)
            && is_array($result['response'] ?? null)
            && isset($result['response']['handle'])
            && is_string($result['response']['handle'])
            && (string) $subHandle === $result['response']['handle'];
    }

    /**
     * FP-37: a short, one-line text of the Frisbii error for the log (no body dump, no control characters).
     */
    public static function describeFailure($result)
    {
        $code = is_array($result) ? (int) ($result['code'] ?? 0) : 0;
        $message = '';
        if (is_array($result) && is_array($result['response'] ?? null)) {
            foreach (['message', 'error'] as $key) {
                if (isset($result['response'][$key]) && is_string($result['response'][$key])) {
                    $message = $result['response'][$key];
                    break;
                }
            }
        }
        $message = substr(preg_replace('/[^\x20-\x7E]/', ' ', $message), 0, 200);

        return sprintf('HTTP %d%s', $code, '' !== $message ? ': '.$message : '');
    }

    public static function isSubscriptionOf($subscription, $subHandle, $customerHandle)
    {
        return is_array($subscription)
            && isset($subscription['state'], $subscription['handle'], $subscription['customer'])
            && 'active' === $subscription['state']
            && (string) $subHandle === (string) $subscription['handle']
            && (string) $customerHandle === (string) $subscription['customer'];
    }
}
