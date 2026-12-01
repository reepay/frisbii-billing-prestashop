<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * FP-43: a MySQL named lock, so two requests cannot run the same step for the same cart or invoice at once
 * (for example a double click on the return page, or Frisbii sending the same event twice).
 * The lock is held until the request ends; MySQL also frees it when the connection closes.
 */
class BillwerkLock
{
    const WAIT_SECONDS = 15;

    /**
     * @param string $name for example "cart-12" or "invoice-inv-34"
     *
     * @return bool false when another request still holds the lock after WAIT_SECONDS
     */
    public static function acquire($name)
    {
        // One MySQL server can hold several shops, so the database and the prefix are part of the name (max 64 chars)
        $key = 'bws_'.md5(_DB_NAME_.'|'._DB_PREFIX_.'|'.$name);
        $got = Db::getInstance()->getValue("SELECT GET_LOCK('".pSQL($key)."', ".(int) self::WAIT_SECONDS.')', false);
        if (1 !== (int) $got) {
            return false;
        }

        register_shutdown_function(function () use ($key) {
            Db::getInstance()->getValue("SELECT RELEASE_LOCK('".pSQL($key)."')", false);
        });

        return true;
    }
}
