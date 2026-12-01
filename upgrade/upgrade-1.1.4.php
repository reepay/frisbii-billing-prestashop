<?php

if (!defined('_PS_VERSION_')) {
    exit;
}

/**
 * FP-43: one row per subscription handle. Old duplicate rows (same handle, made by parallel requests) are
 * removed first, keeping the oldest row, then a UNIQUE key is added so the database refuses a new duplicate.
 */
function upgrade_module_1_1_4($module)
{
    $db = Db::getInstance();
    $table = _DB_PREFIX_.'billwerksubscription_subscriptions';

    if ($db->executeS('SHOW INDEX FROM `'.$table.'` WHERE Key_name = \'sub_handle\'')) {
        return true;
    }

    return $db->execute('DELETE t1 FROM `'.$table.'` t1 INNER JOIN `'.$table.'` t2 ON t1.`sub_handle` = t2.`sub_handle` AND t1.`id` > t2.`id`')
        && $db->execute('ALTER TABLE `'.$table.'` ADD UNIQUE KEY `sub_handle` (`sub_handle`)');
}
