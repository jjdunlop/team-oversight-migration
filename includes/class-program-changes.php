<?php
/**
 * TeamOversight_Program_Changes (2.2.0): members change or cancel their own
 * Club Programs sessions on the program's Book page.
 *
 * This file holds the foundation (stage 1 of the build):
 *
 * - The journal {prefix}team_program_changes (table_sql()): one row per
 *   member change (`swap`) or cancel of one booked order line. A claim is an
 *   INSERT IGNORE on claim_key; every later state change is a compare-and-set
 *   from the expected state. Rows are never deleted. user_id, handled_by and
 *   topup_by are in the account merge's id_columns().
 * - open_to($key, $action, $user_id): the ONE reader of the program's two
 *   switches (swap_mode, cancel_mode: off, admins or on).
 * - went_through($row): the ONE test of a member cancel that went through.
 * - The order lock (order_lock_name(), order_lock(), order_unlock()): a named
 *   lock per order, re-entrant within a request through $held_orders, taken
 *   before any session lock and never while holding one; whatever a request
 *   still holds is released at shutdown.
 * - The committee refund guard (refund_guard(), on woocommerce_create_refund
 *   at priority 1): a member's own refund carries `murvc_change` and gets the
 *   refund meta _murvc_change_id; any other refund of an order with dated
 *   program lines waits for the order lock, reads the order fresh and is
 *   refused when a member's change has made it stale.
 * - The $0.00 refund email filter (refund_email_enabled()).
 * - The stale order screen guard (relabel_item()).
 * - grant_check($change_id): after a change or a cancel, the order's
 *   membership grant follows the bookings through 2.1.2's
 *   TeamOversight_Memberships::follow_order(); a failure is an alert line
 *   and never undoes the change.
 *
 * No name or email is ever written to the journal, a log line or a refund
 * reason: order, line, change and session numbers and dates only.
 */

if (!defined('ABSPATH')) {
    exit;
}

class TeamOversight_Program_Changes {
    /** The journal, without the table prefix. */
    const TABLE = 'team_program_changes';
    /** At most this many member refunds on one order. */
    const MEMBER_REFUND_CAP = 15;
    /** A member refund only while the payment is at most this many days old. */
    const MEMBER_REFUND_MAX_DAYS = 358;
    /** Seconds a member's request waits for the order lock. */
    const LOCK_WAIT_MEMBER = 5;
    /** Seconds a committee refund waits for the order lock. */
    const LOCK_WAIT_COMMITTEE = 10;
    /** A claim older than this with no outcome counts as stopped. */
    const STUCK_SECONDS = 600;
    /** Club Membership → Logs (membership channel). */
    const LOG_TYPE = 'program_changes';
    const ALERT_TYPE = 'program_change_alert';
    /** The committee's admin-posts (section 6 of the design; built with the To refund tab). */
    const HANDLED_ACTION = 'murvc_program_change_handled';
    const CONFIRM_ACTION = 'murvc_program_change_confirm';

    /** The order lock: this prefix, 12 hex characters of md5(table prefix), '_', the order id (at most 40 characters). */
    const ORDER_LOCK_PREFIX = 'murvc_prog_order_';
    /** Refund meta naming the journal row a member's refund belongs to. */
    const CHANGE_META = '_murvc_change_id';
    /** Hidden line meta: every move of the line, in order. */
    const SWAPS_META = '_murvc_swaps';
    /** For the test harness only: a callback throws after the named step. */
    const FAULT_FILTER = 'murvc_program_change_fault';
    /** The wc_create_refund() argument naming a member's own refund. */
    const REFUND_ARG = 'murvc_change';

    const KINDS = array('swap', 'cancel');
    const STATES = array('claimed', 'refunding', 'done', 'refused', 'busy', 'failed', 'unknown', 'unrecorded');
    /** Action => its setup switch. */
    const SWITCHES = array('swap' => 'swap_mode', 'cancel' => 'cancel_mode');

    /** The refund guard's words (shown on the order screen). */
    const GUARD_BUSY_WORDS = 'A member is changing a session on this order right now. Reload the order in a minute and try again.';
    const GUARD_STALE_WORDS = 'This order changed since the page was loaded: a member cancelled a session. Reload the order.';
    const GUARD_TOO_MUCH_WORDS = 'This refund is more than the order has left to refund: a member cancelled a session after it was worked out. Reload the order.';
    const GUARD_SETTLING_WORDS = 'A member\'s cancel on this order is still settling. Try again in 15 minutes.';
    const GUARD_UNREAD_WORDS = 'The order couldn\'t be read just now, so nothing was refunded. Reload the order and try again.';
    const GUARD_MARKER_WORDS = 'This refund names a member\'s cancel it doesn\'t belong to, so nothing was refunded. Reload the order.';

    /**
     * Seconds a committee refund waits for the order lock. A static so a
     * test can shorten the wait; nothing else changes it.
     */
    public static $committee_wait = self::LOCK_WAIT_COMMITTEE;

    /** Order id => how many times this request took the order lock without giving it back. */
    private static $held_orders = array();
    private static $registered = false;
    private static $table_ok = null;

    // ------------------------------------------------------------------
    // The journal
    // ------------------------------------------------------------------

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE;
    }

    /**
     * The journal (design 4.5). claim_key: cancel|ITEM, or swap|ITEM|N with
     * N the line's change count + 1. to_* are NULL for a cancel; shown_cents
     * and amount_cents NULL for a swap. snap: a cancel's counts of Square's
     * refund metas and the line's stock metas, written with `refunding`
     * before the refund call. handled_by / handled_ts: the committee handled
     * the outcome; topup_by / topup_ts: the committee handled a top-up after
     * the club cancelled the session. Handling never changes `state`.
     */
    public static function table_sql() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = self::table();
        return "CREATE TABLE $table (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                claim_key varchar(60) NOT NULL,
                kind varchar(8) NOT NULL DEFAULT '',
                program varchar(60) NOT NULL DEFAULT '',
                order_id bigint(20) unsigned NOT NULL DEFAULT 0,
                order_item_id bigint(20) unsigned NOT NULL DEFAULT 0,
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                from_variation bigint(20) unsigned NOT NULL DEFAULT 0,
                from_date varchar(10) NOT NULL DEFAULT '',
                from_slot varchar(5) NOT NULL DEFAULT '',
                to_variation bigint(20) unsigned DEFAULT NULL,
                to_date varchar(10) DEFAULT NULL,
                to_slot varchar(5) DEFAULT NULL,
                shown_cents int(11) DEFAULT NULL,
                amount_cents int(11) DEFAULT NULL,
                state varchar(12) NOT NULL DEFAULT 'claimed',
                step varchar(12) NOT NULL DEFAULT '',
                snap varchar(60) DEFAULT NULL,
                refund_id bigint(20) unsigned DEFAULT NULL,
                square_refund_id varchar(64) DEFAULT NULL,
                reason varchar(255) NOT NULL DEFAULT '',
                created_ts int(10) unsigned NOT NULL DEFAULT 0,
                updated_ts int(10) unsigned NOT NULL DEFAULT 0,
                claimed_ts int(10) unsigned NOT NULL DEFAULT 0,
                handled_by bigint(20) unsigned DEFAULT NULL,
                handled_ts int(10) unsigned DEFAULT NULL,
                topup_by bigint(20) unsigned DEFAULT NULL,
                topup_ts int(10) unsigned DEFAULT NULL,
                PRIMARY KEY  (id),
                UNIQUE KEY claim_key (claim_key),
                KEY order_id (order_id),
                KEY order_item_id (order_item_id),
                KEY user_id (user_id),
                KEY state (state)
            ) ENGINE=InnoDB $charset_collate;";
    }

    /** Whether the journal exists (one SHOW TABLES per request; $fresh asks again). */
    public static function table_exists($fresh = false) {
        global $wpdb;
        if (self::$table_ok === null || $fresh) {
            $table = self::table();
            self::$table_ok = (string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table;
        }
        return self::$table_ok;
    }

    /** One journal row as an array, read straight from the table (null when there is none). */
    public static function row($change_id) {
        global $wpdb;
        $change_id = intval($change_id);
        if ($change_id <= 0 || !self::table_exists()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', $change_id), ARRAY_A);
        return is_array($row) ? $row : null;
    }

    /** Every journal row of an order, oldest first, read straight from the table. */
    public static function rows_for_order($order_id) {
        global $wpdb;
        $order_id = intval($order_id);
        if ($order_id <= 0 || !self::table_exists()) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE order_id = %d ORDER BY id', $order_id), ARRAY_A);
        return is_array($rows) ? $rows : array();
    }

    /**
     * Design 4.5: a cancel that went through. True for a `cancel` row whose
     * state is `done` or `unrecorded`, handled or not: the money went back
     * to the member (for $0.00, the place went back with nothing owed).
     * The one test of a member cancel; nothing else reads `state` for it.
     */
    public static function went_through($row) {
        if (is_object($row)) {
            $row = get_object_vars($row);
        }
        if (!is_array($row) || !isset($row['kind'], $row['state'])) {
            return false;
        }
        return (string) $row['kind'] === 'cancel' && in_array((string) $row['state'], array('done', 'unrecorded'), true);
    }

    // ------------------------------------------------------------------
    // The switches (design 3.1)
    // ------------------------------------------------------------------

    /**
     * Whether a member action (`swap` or `cancel`) is open to this account
     * on this program: its switch is `on`, or `admins` and the account can
     * manage_options. The one reader of swap_mode and cancel_mode. An action
     * not open is treated everywhere as switched off.
     */
    public static function open_to($key, $action, $user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0 || !is_string($action) || !array_key_exists($action, self::SWITCHES) || !class_exists('TeamOversight_Program_Setup')) {
            return false;
        }
        $setup = TeamOversight_Program_Setup::get((string) $key);
        $mode = isset($setup[self::SWITCHES[$action]]) && is_string($setup[self::SWITCHES[$action]]) ? $setup[self::SWITCHES[$action]] : 'off';
        if ($mode === 'on') {
            return true;
        }
        return $mode === 'admins' && user_can($user_id, 'manage_options');
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Added once, statically, from team_oversight_init(). */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_action('woocommerce_create_refund', array(__CLASS__, 'refund_guard'), 1, 2);
        add_filter('woocommerce_email_enabled_customer_partially_refunded_order', array(__CLASS__, 'refund_email_enabled'), 10, 3);
        add_filter('woocommerce_email_enabled_customer_refunded_order', array(__CLASS__, 'refund_email_enabled'), 10, 3);
        add_action('woocommerce_before_save_order_item', array(__CLASS__, 'relabel_item'), 10, 1);
        add_action('shutdown', array(__CLASS__, 'release_all'), 0);
    }

    // ------------------------------------------------------------------
    // The order lock (design 4.6)
    // ------------------------------------------------------------------

    /** The order's lock name: murvc_prog_order_ + 12 hex of md5(table prefix) + _ + id (server-wide, so the prefix is in it). */
    public static function order_lock_name($order_id) {
        global $wpdb;
        return self::ORDER_LOCK_PREFIX . substr(md5((string) $wpdb->prefix), 0, 12) . '_' . intval($order_id);
    }

    /**
     * Take the order lock, waiting at most $wait seconds. True only when
     * GET_LOCK answered 1 (0 or NULL refuses), or when this request already
     * holds it (counted, so each take needs its own order_unlock()).
     */
    public static function order_lock($order_id, $wait) {
        global $wpdb;
        $order_id = intval($order_id);
        if ($order_id <= 0) {
            return false;
        }
        if (isset(self::$held_orders[$order_id])) {
            self::$held_orders[$order_id]++;
            return true;
        }
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', self::order_lock_name($order_id), max(0, intval($wait))));
        if ($got === null || (string) $got !== '1') {
            return false;
        }
        self::$held_orders[$order_id] = 1;
        return true;
    }

    /** Give back one take of the order lock; the lock itself goes when the last take does. */
    public static function order_unlock($order_id) {
        global $wpdb;
        $order_id = intval($order_id);
        if (!isset(self::$held_orders[$order_id])) {
            return;
        }
        self::$held_orders[$order_id]--;
        if (self::$held_orders[$order_id] > 0) {
            return;
        }
        unset(self::$held_orders[$order_id]);
        $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::order_lock_name($order_id)));
    }

    /** Whether this request holds the order lock. */
    public static function holds_order_lock($order_id) {
        return isset(self::$held_orders[intval($order_id)]);
    }

    /** Release every order lock this request still holds (on shutdown; the committee guard keeps its lock until then). */
    public static function release_all() {
        global $wpdb;
        $orders = array_keys(self::$held_orders);
        self::$held_orders = array();
        if (!($wpdb instanceof wpdb)) {
            return;
        }
        foreach ($orders as $order_id) {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', self::order_lock_name($order_id)));
        }
    }

    // ------------------------------------------------------------------
    // The committee refund guard (design 4.18)
    // ------------------------------------------------------------------

    /**
     * On woocommerce_create_refund at priority 1. WooCommerce has already
     * saved the refund record by then (update_taxes() and calculate_totals()
     * save it) and saves it again after the hook, before any gateway call.
     * A thrown Exception makes wc_create_refund() delete that record and
     * return the message, which the order screen shows. So every figure
     * below leaves this refund out.
     *
     * 1. A member's own refund (`murvc_change` in $args): this request must
     *    hold the order lock and the row must be that order's cancel in
     *    `refunding`; then the refund gets _murvc_change_id. Anything else
     *    is refused (never treated as a committee refund).
     * 2. Any other refund of an order with dated program lines takes the
     *    order lock (unless this request holds it), waiting $committee_wait
     *    seconds, and keeps it until the request ends.
     * 3. The order read fresh; 4. refused when the page was stale, the
     *    amount is more than is left, a line named by quantity is already
     *    fully refunded, a member cancel on the order is `refunding`, or a
     *    refund through Square names a line Square may already have
     *    refunded for a member (an `unrecorded` or `unknown` cancel row not
     *    yet handled). A read failure refuses.
     */
    public static function refund_guard($refund, $args) {
        $args = is_array($args) ? $args : array();
        $order_id = isset($args['order_id']) ? intval($args['order_id']) : 0;
        if ($order_id <= 0 && is_object($refund) && method_exists($refund, 'get_parent_id')) {
            $order_id = intval($refund->get_parent_id());
        }

        // 1. A member's own refund.
        if (isset($args[self::REFUND_ARG]) && $args[self::REFUND_ARG] !== null && $args[self::REFUND_ARG] !== false && $args[self::REFUND_ARG] !== '') {
            $change_id = is_scalar($args[self::REFUND_ARG]) ? intval($args[self::REFUND_ARG]) : 0;
            $row = $change_id > 0 ? self::row($change_id) : null;
            if ($order_id <= 0 || !self::holds_order_lock($order_id) || !is_array($row) || (string) $row['kind'] !== 'cancel'
                || intval($row['order_id']) !== $order_id || (string) $row['state'] !== 'refunding' || !is_object($refund) || !method_exists($refund, 'update_meta_data')) {
                throw new Exception(self::GUARD_MARKER_WORDS);
            }
            $refund->update_meta_data(self::CHANGE_META, (string) $change_id);
            return;
        }

        // Only orders with dated program lines.
        if ($order_id <= 0 || !function_exists('wc_get_order') || !class_exists('TeamOversight_Program_Booking')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!($order instanceof WC_Order)) {
            return; // wc_create_refund() refuses an order it can't read before this hook runs
        }
        if (empty(TeamOversight_Program_Booking::order_program_keys($order))) {
            return;
        }

        // 2. The order lock, kept until the request ends.
        $took = false;
        if (!self::holds_order_lock($order_id)) {
            if (!self::order_lock($order_id, self::$committee_wait)) {
                throw new Exception(self::GUARD_BUSY_WORDS);
            }
            $took = true;
        }
        $refuse = function ($words) use ($took, $order_id) {
            if ($took) {
                self::order_unlock($order_id); // a refused refund needs no lock
            }
            throw new Exception($words);
        };

        // 3. The order read fresh.
        $fresh = null;
        try {
            $fresh = self::fresh_order($order_id);
        } catch (Throwable $e) {
            $fresh = null;
        }
        if (!($fresh instanceof WC_Order) || !self::table_exists()) {
            $refuse(self::GUARD_UNREAD_WORDS);
        }
        // WooCommerce has already saved this refund (update_taxes() and calculate_totals() save it before the
        // hook), so the order's other refunds are summed here without it: in all, and per line.
        $this_id = (is_object($refund) && method_exists($refund, 'get_id')) ? intval($refund->get_id()) : 0;
        $refunded_cents = 0;
        $per_item = array();
        try {
            foreach ($fresh->get_refunds() as $other) {
                if (!($other instanceof WC_Order_Refund) || ($this_id > 0 && intval($other->get_id()) === $this_id)) {
                    continue;
                }
                $refunded_cents += self::cents($other->get_amount());
                foreach ($other->get_items('line_item') as $refunded_item) {
                    $of = intval($refunded_item->get_meta('_refunded_item_id', true));
                    if ($of <= 0) {
                        continue;
                    }
                    if (!isset($per_item[$of])) {
                        $per_item[$of] = array('qty' => 0.0, 'amount' => 0.0);
                    }
                    $per_item[$of]['qty'] += -1 * (float) $refunded_item->get_quantity();
                    $per_item[$of]['amount'] += -1 * ((float) $refunded_item->get_total() + (float) $refunded_item->get_total_tax());
                }
            }
        } catch (Throwable $e) {
            $refuse(self::GUARD_UNREAD_WORDS);
        }
        $decimals = function_exists('wc_get_price_decimals') ? wc_get_price_decimals() : 2;
        $remaining_cents = self::cents($fresh->get_total()) - $refunded_cents;
        $rows = self::rows_for_order($order_id);

        // 4a. The order screen's refund AJAX, posted from a page drawn before a member's refund.
        if (self::is_refund_ajax()) {
            $posted = isset($_POST['refunded_amount']) && is_scalar($_POST['refunded_amount'])
                ? wc_format_decimal(sanitize_text_field(wp_unslash((string) $_POST['refunded_amount'])), $decimals) : '';
            if ($posted !== wc_format_decimal($refunded_cents / 100, $decimals)) {
                $refuse(self::GUARD_STALE_WORDS);
            }
        }

        // 4b. More than is left (worked out before the lock, for example the order set to Refunded by hand).
        $amount_cents = self::cents(isset($args['amount']) ? $args['amount'] : 0);
        if ($amount_cents > $remaining_cents) {
            $refuse(self::GUARD_TOO_MUCH_WORDS);
        }

        // The program lines this refund names (WooCommerce skips a row with no quantity, total or tax).
        $named = array();
        $by_qty = array();
        $line_items = (isset($args['line_items']) && is_array($args['line_items'])) ? $args['line_items'] : array();
        $items = $fresh->get_items();
        foreach ($line_items as $item_id => $line) {
            $item_id = intval($item_id);
            if (!isset($items[$item_id]) || !($items[$item_id] instanceof WC_Order_Item_Product) || !is_array($line)) {
                continue;
            }
            $entry = class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::program_of_product(intval($items[$item_id]->get_product_id())) : null;
            if ($entry === null || $entry['kind'] !== 'dated') {
                continue;
            }
            $qty = isset($line['qty']) && is_numeric($line['qty']) ? (float) $line['qty'] : 0.0;
            $total = isset($line['refund_total']) && is_numeric($line['refund_total']) ? abs((float) $line['refund_total']) : 0.0;
            $tax = 0.0;
            foreach ((isset($line['refund_tax']) ? (array) $line['refund_tax'] : array()) as $part) {
                $tax += is_numeric($part) ? abs((float) $part) : 0.0;
            }
            if ($qty <= 0 && $total <= 0 && $tax <= 0) {
                continue;
            }
            $named[$item_id] = true;
            if ($qty > 0) {
                $by_qty[$item_id] = true;
            }
        }

        // 4c. A line named by quantity that is already fully refunded by the order's other refunds (the one refund rule).
        if (!empty($by_qty) && class_exists('TeamOversight_Programs')) {
            foreach (array_keys($by_qty) as $item_id) {
                $item = $items[$item_id];
                $paid = (float) $item->get_total() + (float) $item->get_total_tax();
                $state = TeamOversight_Programs::refund_state($item->get_quantity(), $paid, isset($per_item[$item_id]) ? $per_item[$item_id] : null);
                if ($state === 'full') {
                    $member = false;
                    foreach ($rows as $r) {
                        if (intval($r['order_item_id']) === $item_id && self::went_through($r)) {
                            $member = true;
                        }
                    }
                    $refuse($member
                        ? 'Line #' . $item_id . ' is already refunded (a member cancelled it). Reload the order.'
                        : 'Line #' . $item_id . ' is already refunded. Reload the order.');
                }
            }
        }

        // 4d. A member's cancel on the order still settling (a stopped request left it `refunding`).
        foreach ($rows as $r) {
            if ((string) $r['kind'] === 'cancel' && (string) $r['state'] === 'refunding') {
                $refuse(self::GUARD_SETTLING_WORDS);
            }
        }

        // 4e. A refund through Square of a line Square may already have refunded for a member.
        if (!empty($args['refund_payment'])) {
            foreach ($rows as $r) {
                $item_id = intval($r['order_item_id']);
                if ((string) $r['kind'] === 'cancel' && in_array((string) $r['state'], array('unrecorded', 'unknown'), true)
                    && ($r['handled_ts'] === null || $r['handled_ts'] === '') && isset($named[$item_id])) {
                    $refuse('Square may already have refunded line #' . $item_id . ' for a member\'s cancel. Check Needs you on the program\'s To refund tab, and record it with "Refund manually" as it says.');
                }
            }
        }
        // 5. The lock stays until the request ends (release_all() on shutdown).
    }

    /** Whether this request is the order screen's refund AJAX (woocommerce_refund_line_items). */
    private static function is_refund_ajax() {
        if (!function_exists('wp_doing_ajax') || !wp_doing_ajax()) {
            return false;
        }
        $action = isset($_REQUEST['action']) && is_scalar($_REQUEST['action']) ? sanitize_key(wp_unslash((string) $_REQUEST['action'])) : '';
        return $action === 'woocommerce_refund_line_items';
    }

    /** A money figure in whole cents, half up. */
    private static function cents($amount) {
        return is_numeric($amount) ? (int) round((float) $amount * 100) : 0;
    }

    /**
     * The order read again past every cache (design 4.7 E): the booking
     * class's request caches, the post cache, WooCommerce's order transients
     * and its orders cache group, then wc_get_order().
     */
    public static function fresh_order($order_id) {
        $order_id = intval($order_id);
        if ($order_id <= 0 || !function_exists('wc_get_order')) {
            return null;
        }
        if (class_exists('TeamOversight_Program_Booking') && method_exists('TeamOversight_Program_Booking', 'flush_cache')) {
            TeamOversight_Program_Booking::flush_cache();
        }
        clean_post_cache($order_id);
        if (function_exists('wc_delete_shop_order_transients')) {
            wc_delete_shop_order_transients($order_id);
        }
        $order = wc_get_order($order_id);
        return ($order instanceof WC_Order) ? $order : null;
    }

    // ------------------------------------------------------------------
    // WooCommerce's refund emails (design 4.11)
    // ------------------------------------------------------------------

    /**
     * On woocommerce_email_enabled_customer_partially_refunded_order and
     * ..._customer_refunded_order: a member's $0.00 refund (refund meta
     * _murvc_change_id, amount 0) sends no refund email. WooCommerce sets
     * $email->refund before it asks. Anything else is left as it was.
     */
    public static function refund_email_enabled($enabled, $order = null, $email = null) {
        if (!$enabled || !is_object($email) || !isset($email->refund) || !($email->refund instanceof WC_Order_Refund)) {
            return $enabled;
        }
        $change = intval($email->refund->get_meta(self::CHANGE_META, true));
        if ($change > 0 && self::cents($email->refund->get_amount()) === 0) {
            return false;
        }
        return $enabled;
    }

    // ------------------------------------------------------------------
    // The stale order screen (design 4.19)
    // ------------------------------------------------------------------

    /**
     * On woocommerce_before_save_order_item: a line a member moved (it
     * carries _murvc_swaps) gets its name and its visible variation meta
     * (date, time) again from its current variation, so an order screen
     * opened before the move and saved after it never puts the old labels
     * back. The hidden session metas are never in that form. Only the
     * line's own variation of the line's own product is read; nothing else
     * changes, and a failure never stops the order's save.
     */
    public static function relabel_item($item) {
        try {
            if (!($item instanceof WC_Order_Item_Product)) {
                return;
            }
            $swaps = $item->get_meta(self::SWAPS_META, true);
            if (empty($swaps)) {
                return;
            }
            $vid = intval($item->get_variation_id());
            if ($vid <= 0) {
                return;
            }
            $variation = wc_get_product($vid);
            if (!$variation || !$variation->is_type('variation') || intval($variation->get_parent_id()) !== intval($item->get_product_id())) {
                return;
            }
            foreach ((array) $variation->get_variation_attributes() as $attribute => $value) {
                $meta_key = str_replace('attribute_', '', (string) $attribute);
                $value = is_scalar($value) ? (string) $value : '';
                if ($meta_key === '' || $value === '') {
                    continue;
                }
                $all = $item->get_meta($meta_key, false);
                if (count((array) $all) !== 1 || (string) $item->get_meta($meta_key, true) !== $value) {
                    $item->update_meta_data($meta_key, $value);
                }
            }
            $name = (string) $variation->get_name();
            if ($name !== '' && (string) $item->get_name() !== $name) {
                $item->set_name($name);
            }
        } catch (Throwable $e) {
            return;
        }
    }

    // ------------------------------------------------------------------
    // Grants (design 4.15)
    // ------------------------------------------------------------------

    /**
     * After a change that went through: the order's membership grant follows
     * the sessions booked, through 2.1.2's follow_order(), for a product in
     * order grant mode only (a line-mode grant runs from the paid date).
     * Runs after the locks, inside try/catch: a failure or a `busy` answer
     * writes one program_change_alert line and never undoes the change.
     * Returns follow_order()'s answer, or 'line' (not order mode), 'none'
     * (no such change) or 'error'.
     */
    public static function grant_check($change_id) {
        $change_id = intval($change_id);
        $row = null;
        try {
            $row = self::row($change_id);
            if (!is_array($row)) {
                return 'none';
            }
            $order_id = intval($row['order_id']);
            $product_id = self::line_product($row);
            if ($product_id <= 0 || !class_exists('TeamOversight_Program_Booking') || TeamOversight_Program_Booking::grant_mode($product_id) !== 'order') {
                return 'line';
            }
            if (!class_exists('TeamOversight_Memberships') || !method_exists('TeamOversight_Memberships', 'follow_order')) {
                throw new Exception('the membership class can\'t move a grant in this build');
            }
            self::fault('grant', $change_id);
            self::fresh_order($order_id);
            $answer = (string) TeamOversight_Memberships::follow_order($order_id, $product_id, self::grant_why($row));
            if ($answer === 'busy') {
                self::alert($row, 'the membership grant was being changed elsewhere, so it wasn\'t moved now; the nightly pass works it out again. The change stands');
            }
            return $answer;
        } catch (Throwable $e) {
            self::alert(is_array($row) ? $row : array('id' => $change_id), 'the membership grant check stopped: ' . self::short_message($e->getMessage()) . '. The change stands');
            return 'error';
        }
    }

    /**
     * follow_order()'s why: "the member moved Sun 7 Nov 2027 to Sun 24 Jan
     * 2027 on the Book page (change #13)" or "the member cancelled Sun 7 Nov
     * 2027 on the Book page (change #12)". Dates only, never a name.
     */
    public static function grant_why(array $row) {
        $from = self::date_words(isset($row['from_date']) ? $row['from_date'] : '');
        $id = isset($row['id']) ? intval($row['id']) : 0;
        if (isset($row['kind']) && (string) $row['kind'] === 'swap') {
            $to = self::date_words(isset($row['to_date']) ? $row['to_date'] : '');
            return 'the member moved ' . $from . ' to ' . $to . ' on the Book page (change #' . $id . ')';
        }
        return 'the member cancelled ' . $from . ' on the Book page (change #' . $id . ')';
    }

    /** The product of a row's order line (its parent product), else the parent of the variation it left; 0 when neither reads. */
    private static function line_product(array $row) {
        $item_id = isset($row['order_item_id']) ? intval($row['order_item_id']) : 0;
        if ($item_id > 0 && class_exists('WC_Order_Factory')) {
            $item = WC_Order_Factory::get_order_item($item_id);
            if ($item instanceof WC_Order_Item_Product && intval($item->get_order_id()) === intval($row['order_id'])) {
                return intval($item->get_product_id());
            }
        }
        $vid = isset($row['from_variation']) ? intval($row['from_variation']) : 0;
        if ($vid > 0) {
            $post = get_post($vid);
            if ($post && $post->post_type === 'product_variation') {
                return intval($post->post_parent);
            }
        }
        return 0;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** For the test harness only: a callback on FAULT_FILTER throws after the named step. Does nothing otherwise. */
    public static function fault($step, $change_id = 0) {
        apply_filters(self::FAULT_FILTER, null, (string) $step, intval($change_id));
    }

    /** A Y-m-d date as the session date label ("Sun 24 Jan 2027"); anything else as it is. */
    private static function date_words($ymd) {
        $ymd = is_scalar($ymd) ? (string) $ymd : '';
        if ($ymd !== '' && class_exists('TeamOversight_Program_Sessions') && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $ymd)) {
            return (string) TeamOversight_Program_Sessions::date_label($ymd);
        }
        return $ymd !== '' ? $ymd : 'an unknown date';
    }

    /** A program's name for log lines (its key when it has none). */
    public static function program_name($key) {
        $program = class_exists('TeamOversight_Programs') ? TeamOversight_Programs::get_program((string) $key) : null;
        return (is_array($program) && isset($program['name']) && is_scalar($program['name']) && (string) $program['name'] !== '')
            ? (string) $program['name'] : (string) $key;
    }

    /** A message cut to 200 characters on one line (Square's and PHP's words in an alert). */
    private static function short_message($text) {
        $text = trim(preg_replace('/\s+/u', ' ', wp_strip_all_tags((string) $text)));
        if (function_exists('mb_substr')) {
            return mb_substr($text, 0, 200, 'UTF-8');
        }
        return substr($text, 0, 200);
    }

    /**
     * One log line about a journal row: "PROGRAM: order #O line #L, WORDS
     * (change #ID)." on the membership channel, the account in context.
     * Numbers and dates only.
     */
    public static function log_row($type, array $row, $words) {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        $key = isset($row['program']) ? (string) $row['program'] : '';
        $line = ($key !== '' ? self::program_name($key) . ': ' : '')
            . (!empty($row['order_id']) ? 'order #' . intval($row['order_id']) . ' ' : '')
            . (!empty($row['order_item_id']) ? 'line #' . intval($row['order_item_id']) . ', ' : '')
            . rtrim((string) $words, '. ')
            . ' (change #' . (isset($row['id']) ? intval($row['id']) : 0) . ').';
        $args = !empty($row['user_id']) ? array('user_id' => intval($row['user_id'])) : array();
        TeamOversight_Log::add($type, $line, $args);
    }

    /** One program_change_alert line about a journal row. */
    public static function alert(array $row, $words) {
        self::log_row(self::ALERT_TYPE, $row, $words);
    }
}
