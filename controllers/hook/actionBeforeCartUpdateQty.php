<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

class BillwerkSubscriptionActionBeforeCartUpdateQtyController
{
    public function __construct($module, $file, $path)
    {
        $this->file = $file;
        $this->module = $module;
        $this->context = Context::getContext();
        $this->_path = $path;
    }

    public function run($params)
    {
        $result = $this->module->cartHasSubscriptionProducts($params['cart']);
        $res = BillwerkSubscriptionProduct::getByShopProductId($params['product']->id, $this->context->shop->id);
        // FP-41: a first add with a quantity above 1 would also pass the rule below
        if (!$result && $res && (int) ($params['quantity'] ?? 1) > 1) {
            exit(json_encode([
                'errors' => ['A subscription product can only be ordered with quantity 1.'],
                'hasError' => true,
            ]));
        }
        if ($result && $res) {
            exit(json_encode([
                'errors' => ['There is only one subscription product is allowed in the cart. You are already have subscription product in your cart.'],
                'hasError' => true,
            ]));
        }
    }
}
