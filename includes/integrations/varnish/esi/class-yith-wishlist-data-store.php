<?php
/** Loaded only through Woo's native store extension point, after native YITH. */
defined('ABSPATH') || exit;

class Ultra_Cache_YITH_Wishlist_Data_Store extends YITH_WCWL_Wishlist_Data_Store
{
    public function assign_to_user($session_id, $user_id)
    {
        Ultra_Cache_YITH_Wishlist_Mutations::assign_to_user($session_id, $user_id);
        return parent::assign_to_user($session_id, $user_id);
    }

    public function delete_items($wishlist)
    {
        Ultra_Cache_YITH_Wishlist_Mutations::delete_items($wishlist);
        return parent::delete_items($wishlist);
    }

    public function delete_expired()
    {
        Ultra_Cache_YITH_Wishlist_Mutations::delete_expired();
        return parent::delete_expired();
    }

    public function update_raw($columns, $column_values, $conditions = array(), $conditions_values = array(), $clear_caches = false)
    {
        if (!Ultra_Cache_YITH_Wishlist_Mutations::renewal($columns, $column_values, $conditions, $conditions_values)) {
            Ultra_Cache_YITH_Wishlist_Mutations::unqualified_raw();
        }
        return parent::update_raw($columns, $column_values, $conditions, $conditions_values, $clear_caches);
    }
}
