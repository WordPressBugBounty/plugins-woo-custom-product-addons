<?php

namespace Acowebs\WCPA\Free;

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Stores WCPA's order item meta so that the store's own `woocommerce_order_itemmeta` table can hold it, and
 * reports a write that the database still refuses.
 *
 * Why: WordPress refuses, silently, any write whose value holds a character the column's character set cannot
 * store (`wpdb::process_fields()` → `strip_invalid_text()` returns false; no exception, no log). Stores whose
 * WooCommerce tables were created as `utf8` / `utf8mb3` (3 bytes per character) cannot store 4-byte characters:
 * emoji, supplementary CJK, mathematical letters. WCPA keeps a line's whole add-on record in one value
 * (`_WCPA_order_meta_data`), so before Pro 5.9.6 / Free 3.1.13 one emoji in any answer lost every add-on detail of the line while
 * the price, which comes from the cart, was still charged (ticket 37320, confirmed on a `utf8mb3_uca1400_ai_ci`
 * column).
 *
 * What it does:
 * - **Write** (encode()): on a 3-byte column, every character above U+FFFF in a string, an array key or a
 *   stdClass property is stored as a numeric HTML entity (`🎉` → `&#x1f389;`), the way WordPress core stores
 *   emoji in posts and comments on such tables. On utf8mb4 columns nothing changes: the bytes written are
 *   exactly those written before.
 * - **Read** (decode()): the entities this class writes are turned back into the character, so every reader
 *   shows what the shopper typed (order screen, e-mails in HTML and plain text, My account, the admin add-on
 *   panel, the Store API, "Order again"). Values on WooCommerce's object are decoded through WooCommerce's own
 *   `woocommerce_order_item_get_<key>` filters (view context); raw reads (`wc_get_order_item_meta()`) call
 *   decode() themselves.
 * - **Failure** (report_unsaved()): a WCPA meta row that WooCommerce could not insert (its id stays empty after
 *   saving) adds one private order note naming the product and an error in WooCommerce > Status > Logs, source
 *   `wcpa`. Nothing else changes.
 *
 * | Column charset (`$wpdb->get_col_charset()`) | Value written for "Love 🎉" | Shown |
 * | ------------------------------------------- | --------------------------- | ----- |
 * | utf8mb4                                     | `Love 🎉` (unchanged)        | Love 🎉 |
 * | utf8 (`utf8_general_ci`, MariaDB < 10.6)    | `Love &#x1f389;`             | Love 🎉 |
 * | utf8mb3 (`utf8mb3_uca1400_ai_ci`, newer)    | `Love &#x1f389;`             | Love 🎉 |
 * | anything else the value does not fit (latin1 is never refused by WordPress) | unchanged, refused by the database | order note + `wcpa` log |
 *
 * `utf8mb3` is checked by name: `wpdb::get_col_charset()` returns the part of the collation before the first
 * "_", so a `utf8mb3_*` column reports `utf8mb3`, not `utf8` (WordPress maps the name only for tables). Core's
 * own check (`'utf8' === $charset` in wp_insert_post()) misses that case.
 *
 * Decoding turns back only the form encode() writes: lowercase `&#x` + 5 or 6 hex digits + `;` naming a code
 * point from U+10000 to U+10FFFF. A shopper who typed that exact text on a utf8mb4 store before this version now
 * sees the character in plain-text readers too (HTML readers always rendered it as the character).
 *
 * Not covered: exports and plugins that read the raw rows from the database get the entities (HTML views show
 * the character; CSV cells show the entity). Rows written by WooCommerce itself (the merchant's own "Add meta")
 * are WooCommerce's.
 */
class OrderMetaStorage
{
    /** Log source in WooCommerce > Status > Logs. */
    const LOG_SOURCE = 'wcpa';

    /** WCPA meta keys of an order line whose values are decoded on read and checked after a save. */
    const KEYS = array(
        '_WCPA_order_meta_data',
    );

    private static $hooked = false;

    /** Item ids already reported in this request (one note per line). */
    private static $reported = array();

    /**
     * Register the read filters and the failure check once per request (Order is constructed more than once).
     */
    public static function init()
    {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        foreach (self::KEYS as $key) {
            add_filter('woocommerce_order_item_get_' . $key, array(__CLASS__, 'decode'), 1, 1);
        }
        add_action('woocommerce_new_order_item', array(__CLASS__, 'check_saved_item'), 10, 2);
        add_action('woocommerce_update_order_item', array(__CLASS__, 'check_saved_item'), 10, 2);
    }

    /**
     * Whether a column of the order item meta table holds at most 3 bytes per character.
     *
     * Asked on every write (wpdb keeps the column information for the request, and the `pre_get_col_charset`
     * filter can answer first).
     *
     * @param string $column `meta_value` or `meta_key`.
     * @return bool
     */
    public static function is_three_byte_column($column = 'meta_value')
    {
        global $wpdb;
        $table = !empty($wpdb->order_itemmeta) ? $wpdb->order_itemmeta : $wpdb->prefix . 'woocommerce_order_itemmeta';
        $charset = $wpdb->get_col_charset($table, $column);

        return is_string($charset) && in_array(strtolower($charset), array('utf8', 'utf8mb3'), true);
    }

    /**
     * The value to write to order item meta: unchanged, or with 4-byte characters as entities on a 3-byte column.
     *
     * @param mixed  $value  String, number, array or stdClass (walked recursively, keys included).
     * @param string $column `meta_value` (values) or `meta_key` (row keys, which are field labels).
     * @return mixed
     */
    public static function encode($value, $column = 'meta_value')
    {
        if (!self::is_three_byte_column($column)) {
            return $value;
        }

        return self::walk($value, array(__CLASS__, 'encode_string'));
    }

    /**
     * The value as the shopper typed it: entities written by encode() turned back into the character.
     * Also the callback of the `woocommerce_order_item_get_<key>` filters.
     *
     * @param mixed $value
     * @return mixed
     */
    public static function decode($value)
    {
        return self::walk($value, array(__CLASS__, 'decode_string'));
    }

    /**
     * Set a meta row of an order line, encoded for the column (WC_Data::update_meta_data()).
     *
     * @param \WC_Order_Item $item
     * @param string|false   $key     Row key; false keeps the key of row $meta_id.
     * @param mixed          $value
     * @param int|string     $meta_id Row to change; '' adds or replaces by key.
     */
    public static function update($item, $key, $value, $meta_id = '')
    {
        $item->update_meta_data($key === false ? false : self::encode((string)$key, 'meta_key'), self::encode($value), $meta_id);
    }

    /**
     * Add a meta row to an order line, encoded for the column (WC_Data::add_meta_data()).
     *
     * @param \WC_Order_Item $item
     * @param string         $key
     * @param mixed          $value
     * @param bool           $unique
     */
    public static function add($item, $key, $value, $unique = false)
    {
        $item->add_meta_data(self::encode((string)$key, 'meta_key'), self::encode($value), $unique);
    }

    /**
     * `woocommerce_new_order_item` / `woocommerce_update_order_item`: report WCPA rows the save did not insert.
     *
     * @param int            $item_id
     * @param \WC_Order_Item $item
     */
    public static function check_saved_item($item_id, $item = null)
    {
        if (is_object($item)) {
            self::report_unsaved($item, current_action());
        }
    }

    /**
     * After a save: if a WCPA row of the line has no id (WooCommerce's insert returned false), add one private
     * order note naming the product and log an error (source `wcpa`). Once per line and request.
     *
     * Example note: The add-on details of "Engraved bracelet" could not be saved to this order: the database
     * refused them. See WooCommerce > Status > Logs (wcpa).
     *
     * @param \WC_Order_Item $item
     * @param string         $moment Hook or step, for the log.
     * @return bool True when a row was missing.
     */
    public static function report_unsaved($item, $moment = '')
    {
        if (!is_object($item) || !method_exists($item, 'get_meta_data') || !$item->get_id()) {
            return false;
        }
        $missing = array();
        foreach ($item->get_meta_data() as $meta) {
            $data = $meta->get_data();
            if (empty($data['id']) && self::is_wcpa_key((string)$data['key'])) {
                $missing[] = (string)$data['key'];
            }
        }
        if (!$missing || isset(self::$reported[$item->get_id()])) {
            return (bool)$missing;
        }
        self::$reported[$item->get_id()] = true;
        global $wpdb;
        if (function_exists('wc_get_logger')) {
            wc_get_logger()->error(sprintf(
                'Order %d, item %d ("%s"): the database did not save the add-on meta %s (%s). Last database error: %s',
                $item->get_order_id(),
                $item->get_id(),
                $item->get_name(),
                implode(', ', array_unique($missing)),
                $moment ? $moment : 'save',
                $wpdb->last_error ? $wpdb->last_error : 'none'
            ), array('source' => self::LOG_SOURCE));
        }
        $order = $item->get_order_id() ? wc_get_order($item->get_order_id()) : false;
        if ($order && method_exists($order, 'add_order_note')) {
            /* translators: %s: product name of the order line */
            $order->add_order_note(sprintf(__('The add-on details of "%s" could not be saved to this order: the database refused them. See WooCommerce > Status > Logs (wcpa).', 'woo-custom-product-addons'), $item->get_name()));
        }

        return true;
    }

    /**
     * Whether a row key is one WCPA writes (fixed keys and the temporary `WCPA_id_*` rows of the first write).
     *
     * @param string $key
     * @return bool
     */
    private static function is_wcpa_key($key)
    {
        return in_array($key, self::KEYS, true) || strpos($key, 'WCPA_id_') === 0;
    }

    /**
     * Apply a string callback to a value: strings, array keys and values, stdClass properties. A stdClass is
     * cloned only when one of its properties changes, so the caller's objects are never modified.
     *
     * @param mixed    $value
     * @param callable $fn
     * @return mixed
     */
    private static function walk($value, $fn)
    {
        if (is_string($value)) {
            return call_user_func($fn, $value);
        }
        if (is_array($value)) {
            $out = array();
            foreach ($value as $k => $v) {
                $out[is_string($k) ? call_user_func($fn, $k) : $k] = self::walk($v, $fn);
            }

            return $out;
        }
        if ($value instanceof \stdClass) {
            $changed = array();
            foreach (get_object_vars($value) as $k => $v) {
                $new = self::walk($v, $fn);
                if ($new !== $v) {
                    $changed[$k] = $new;
                }
            }
            if (!$changed) {
                return $value;
            }
            $copy = clone $value;
            foreach ($changed as $k => $v) {
                $copy->$k = $v;
            }

            return $copy;
        }

        return $value;
    }

    /**
     * Characters above U+FFFF as `&#x<hex>;`. Invalid UTF-8 is returned unchanged (the database decides).
     *
     * @param string $s
     * @return string
     */
    private static function encode_string($s)
    {
        if ($s === '' || !preg_match('/[\xF0-\xF4]/', $s)) {
            return $s;
        }
        $out = preg_replace_callback('/[\x{10000}-\x{10FFFF}]/u', function ($m) {
            return '&#x' . dechex(self::code_point($m[0])) . ';';
        }, $s);

        return $out === null ? $s : $out;
    }

    /**
     * `&#x<hex>;` of a code point from U+10000 to U+10FFFF back to the character.
     *
     * @param string $s
     * @return string
     */
    private static function decode_string($s)
    {
        if (strpos($s, '&#x') === false) {
            return $s;
        }
        $out = preg_replace_callback('/&#x([0-9a-f]{5,6});/', function ($m) {
            $cp = hexdec($m[1]);
            if ($cp < 0x10000 || $cp > 0x10FFFF) {
                return $m[0];
            }

            return self::utf8_char($cp);
        }, $s);

        return $out === null ? $s : $out;
    }

    /** Code point of one 4-byte UTF-8 character. */
    private static function code_point($char)
    {
        return ((ord($char[0]) & 0x07) << 18) | ((ord($char[1]) & 0x3F) << 12) | ((ord($char[2]) & 0x3F) << 6) | (ord($char[3]) & 0x3F);
    }

    /** UTF-8 bytes of a code point from U+10000 to U+10FFFF. */
    private static function utf8_char($cp)
    {
        return chr(0xF0 | ($cp >> 18)) . chr(0x80 | (($cp >> 12) & 0x3F)) . chr(0x80 | (($cp >> 6) & 0x3F)) . chr(0x80 | ($cp & 0x3F));
    }
}
