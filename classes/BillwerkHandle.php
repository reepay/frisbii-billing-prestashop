<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * FP-39: Frisbii handles that only this installation can make.
 *
 * Several shops (or test and live copies) can share one Frisbii account, and every PrestaShop starts its ids at 1.
 * "cust-5", "sub-12" and the charge handle "12" would then be the same object for two shops. New subscription and
 * charge handles carry a prefix that is created once for this installation. An existing Frisbii customer is reused
 * only when its email is the shop customer's email.
 */
class BillwerkHandle
{
    const CONFIG_KEY = 'BILLWERKSUBSCRIPTION_HANDLE_PREFIX';

    /**
     * The prefix of this installation: 6 lowercase letters or digits, created on first use and never changed.
     *
     * @return string
     */
    public static function prefix()
    {
        $prefix = (string) Configuration::get(self::CONFIG_KEY, null, 0, 0);
        if (1 === preg_match('/^[a-z0-9]{6}$/D', $prefix)) {
            return $prefix;
        }

        // Configuration::get() answers from this request's cache, which cannot see a prefix that another request
        // saved a moment ago. So the value is made and read back from the database, under a lock: two first
        // requests can then never keep two different prefixes (FP-43, Bugbot).
        $locked = BillwerkLock::acquire('handle-prefix');
        $prefix = self::storedPrefix();
        if (null === $prefix) {
            $prefix = substr(bin2hex(random_bytes(4)), 0, 6);
            Configuration::updateGlobalValue(self::CONFIG_KEY, $prefix);
            $stored = self::storedPrefix();
            if (null !== $stored) {
                $prefix = $stored;
            }
        }
        if ($locked) {
            BillwerkLock::release('handle-prefix');
        }

        return $prefix;
    }

    /**
     * The prefix as saved in the database (the oldest row wins), or null when there is none.
     *
     * @return string|null
     */
    private static function storedPrefix()
    {
        $value = Db::getInstance()->getValue(
            'SELECT `value` FROM `'._DB_PREFIX_.'configuration` WHERE `name` = \''.pSQL(self::CONFIG_KEY).'\''
            .' AND `id_shop` IS NULL AND `id_shop_group` IS NULL ORDER BY `id_configuration` ASC',
            false
        );

        return is_string($value) && 1 === preg_match('/^[a-z0-9]{6}$/D', $value) ? $value : null;
    }

    public static function subscription($cartId)
    {
        return 'sub-'.self::prefix().'-'.(int) $cartId;
    }

    public static function charge($cartId)
    {
        return self::prefix().'-'.(int) $cartId;
    }

    public static function prefixedCustomer($customerId)
    {
        return 'cust-'.self::prefix().'-'.(int) $customerId;
    }

    public static function legacyCustomer($customerId)
    {
        return 'cust-'.(int) $customerId;
    }

    /**
     * The cart id of a subscription or charge handle made by this installation, or null for any other handle
     * (old format, another prefix, anything else).
     *
     * @param mixed  $handle
     * @param string $kind   'subscription' or 'charge'
     *
     * @return int|null
     */
    public static function cartIdOf($handle, $kind)
    {
        if (!is_string($handle)) {
            return null;
        }
        $head = 'subscription' === $kind ? 'sub-' : '';
        $pattern = '/^'.preg_quote($head.self::prefix().'-', '/').'([1-9][0-9]{0,9})$/D';

        return 1 === preg_match($pattern, $handle, $m) ? (int) $m[1] : null;
    }

    /**
     * Decide which Frisbii customer handle this shop customer must use. Pure: the Frisbii answers are passed in.
     *
     * @param array|null $legacyAnswer   answer of getCustomer('cust-<id>'): ['code' => int, 'response' => array|null]
     * @param string     $email          email of the shop customer
     * @param callable   $prefixedAnswer returns the answer of getCustomer('cust-<prefix>-<id>'); called only when needed
     *
     * @return array|null ['handle' => string, 'exists' => bool], or null when Frisbii gave no usable answer
     */
    public static function decideCustomer($customerId, $legacyAnswer, $email, $prefixedAnswer)
    {
        $legacyCode = is_array($legacyAnswer) ? (int) ($legacyAnswer['code'] ?? 0) : 0;
        if (200 === $legacyCode) {
            $theirs = is_array($legacyAnswer['response'] ?? null) ? ($legacyAnswer['response']['email'] ?? null) : null;
            if (self::sameEmail($theirs, $email)) {
                return ['handle' => self::legacyCustomer($customerId), 'exists' => true];
            }
            // the handle belongs to another person (for example a customer of another shop): never reuse it
        } elseif (404 !== $legacyCode) {
            return null;
        }

        $answer = $prefixedAnswer();
        $code = is_array($answer) ? (int) ($answer['code'] ?? 0) : 0;
        if (200 === $code) {
            return ['handle' => self::prefixedCustomer($customerId), 'exists' => true];
        }
        if (404 === $code) {
            return ['handle' => self::prefixedCustomer($customerId), 'exists' => false];
        }

        return null;
    }

    /**
     * Resolve the Frisbii customer handle of a shop customer (calls Frisbii).
     *
     * @return array|null see decideCustomer()
     */
    public static function resolveCustomer($customer)
    {
        return self::decideCustomer(
            $customer->id,
            BillwerkPlusApi::getCustomer(self::legacyCustomer($customer->id)),
            (string) $customer->email,
            function () use ($customer) {
                return BillwerkPlusApi::getCustomer(self::prefixedCustomer($customer->id));
            }
        );
    }

    public static function sameEmail($a, $b)
    {
        return is_string($a) && is_string($b) && '' !== trim($a)
            && 0 === strcasecmp(trim($a), trim($b));
    }
}
