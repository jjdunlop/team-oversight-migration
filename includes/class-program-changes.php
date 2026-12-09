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
 * Stage 2 (Change) adds: the readers of the rules (read_lines(),
 * source_problem() for 3.3, target_problem() and price_ok() for 3.4 and
 * 3.5, change_deadline_ts(), swap_targets(), line_actions() for Your
 * bookings, swap_view() for the Change view, calendar_lines() for the My
 * calendar page) and the writer swap_line(): a member moves one booked line
 * to another session of the same product at the same price. A change moves
 * the line, never its money; stock only through take_places() and
 * wc_update_product_stock(); the order lock first, then the product's
 * session lock; the grant only through grant_check().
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

    /** Stage 2, Change: the member's words (spec 3.1, 3.3 to 3.5, 4.1, 4.2, 4.5, 4.7, 5.6, 5.7). */
    const SWITCH_OFF_WORDS = 'Members can\'t change bookings for this program right now.';
    const NOT_YOURS_WORDS = 'That booking isn\'t on this account.';
    const STALE_WORDS = 'This booking changed since you opened the page. Check Your bookings.';
    const LINE_BUSY_WORDS = 'Another change on this booking is going through. Try again in a minute.';
    const ORDER_BUSY_ROW_WORDS = 'Another change on this order is going through. Try again in a minute.';
    const ASK_CHANGE_WORDS = 'Ask the committee to change this one';
    const ASK_CANCEL_WORDS = 'Ask the committee to cancel this one';
    const CLOSED_ROW_WORDS = 'Changes closed';
    const CLAIMED_WORDS = 'This change is already being made. Reload the page in a minute.';
    const ORDER_LOCK_WORDS = 'Someone is changing this booking right now. Try again in a minute.';
    const SESSION_LOCK_WORDS = 'The sessions are being changed right now. Try again in a minute.';
    const FILLED_WORDS = 'That session has just filled.';
    const PRICE_WORDS = 'That session is a different price, so your booking can\'t move there. Cancel this one and book it instead.';
    const TARGET_CANCELLED_WORDS = 'That session has been cancelled.';
    const CLUB_CANCELLED_WORDS = 'The club cancelled this session, so it can\'t be changed here. The committee handles refunds for cancelled sessions.';
    const UNDONE_WORDS = 'That didn\'t work, and your booking is as it was.';
    const PART_WAY_WORDS = 'Something went wrong part way. The committee has been told.';
    const NO_TARGET_WORDS = 'No other session can take this booking right now.';
    const NOT_LISTED_WORDS = 'Full, closed and differently priced sessions aren\'t listed.';
    /** The refusal codes that send the member back to the Change view (the list drawn again); every other goes to Your bookings. */
    const VIEW_CODES = array('target_gone', 'target_same', 'target_cancelled', 'target_closed', 'target_started', 'target_held', 'target_in_cart', 'target_full', 'price');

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
    // Change (stage 2): the readers (spec 3.2 to 3.5, 4.1, 4.2)
    // ------------------------------------------------------------------

    /**
     * Spec 3.2: when changes to a session close, as a timestamp: the earlier
     * of its booking cut-off (cutoff_ts()) and change_hours before its start
     * (start_ts()), so never after the start whatever close_at says. 0 when
     * either can't be read, so the line is refused. $row: a children() row
     * (date, slot, and end or time_label).
     */
    public static function change_deadline_ts(array $setup, array $row) {
        $date = isset($row['date']) ? (string) $row['date'] : '';
        $slot = isset($row['slot']) ? (string) $row['slot'] : '';
        $cut = TeamOversight_Program_Sessions::cutoff_ts($setup, $date, $slot, TeamOversight_Program_Sessions::session_end($row));
        $start = TeamOversight_Program_Sessions::start_ts($date, $slot);
        if ($cut <= 0 || $start <= 0) {
            return 0;
        }
        $hours = isset($setup['change_hours']) ? max(0, intval($setup['change_hours'])) : 24;
        return min($cut, $start - $hours * HOUR_IN_SECONDS);
    }

    /** The moves a line carries in _murvc_swaps, oldest first (array() when none). */
    public static function swaps_of($item) {
        if (!is_object($item) || !method_exists($item, 'get_meta')) {
            return array();
        }
        $swaps = $item->get_meta(self::SWAPS_META, true);
        return is_array($swaps) ? array_values($swaps) : array();
    }

    /** Spec 3.8: how many times a line has been moved (its _murvc_swaps entries). */
    public static function swap_count($item) {
        return count(self::swaps_of($item));
    }

    /**
     * The facts of order lines for the rules of 3.3 to 3.5, read in bulk:
     * item id => facts; an id that isn't a product line of a shop order is
     * left out. Each: item_id, order_id, order, item, customer, status,
     * product_id, variation_id, qty, reduced (_reduced_stock), manages (the
     * session manages its own stock), kids (children() of the line's
     * product), row (the line's session there, or null), full_cents (the
     * line's _murvc_full_price in cents, null when unreadable), swaps,
     * refund (refunds_for_items()' entry or null), ticked, journal (the
     * line's rows, oldest first). $fresh (inside the locks, spec 4.7 E): the
     * order, its items and the sessions read past every cache. children(),
     * the refunds, the ticks and the journal are always direct queries.
     */
    public static function read_lines(array $item_ids, $fresh = false) {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $item_ids), function ($id) {
            return $id > 0;
        })));
        $out = array();
        if (empty($ids) || !function_exists('wc_get_order') || !function_exists('wc_get_order_id_by_order_item_id')
            || !class_exists('TeamOversight_Program_Sessions') || !class_exists('TeamOversight_Program_Booking')) {
            return $out;
        }
        $kids = array();
        $variations = array();
        foreach ($ids as $item_id) {
            $order_id = intval(wc_get_order_id_by_order_item_id($item_id));
            if ($order_id <= 0) {
                continue;
            }
            if ($fresh) {
                wp_cache_delete('item-' . $item_id, 'order-items');
                if (class_exists('WC_Cache_Helper') && method_exists('WC_Cache_Helper', 'invalidate_cache_group')) {
                    WC_Cache_Helper::invalidate_cache_group('object_' . $item_id);
                }
                $order = self::fresh_order($order_id);
            } else {
                $order = wc_get_order($order_id);
            }
            if (!($order instanceof WC_Order) || $order->get_type() !== 'shop_order') {
                continue;
            }
            $item = $order->get_item($item_id);
            if (!($item instanceof WC_Order_Item_Product)) {
                continue;
            }
            $pid = intval($item->get_product_id());
            $vid = intval($item->get_variation_id());
            if (!array_key_exists($pid, $kids)) {
                $kids[$pid] = $pid > 0 ? TeamOversight_Program_Sessions::children($pid) : array();
            }
            if ($vid > 0 && !array_key_exists($vid, $variations)) {
                if ($fresh) {
                    clean_post_cache($vid);
                }
                $variations[$vid] = wc_get_product($vid);
            }
            $variation = $vid > 0 ? $variations[$vid] : null;
            $full = $item->get_meta(TeamOversight_Program_Booking::META_FULL, true);
            $out[$item_id] = array(
                'item_id' => $item_id,
                'order_id' => $order_id,
                'order' => $order,
                'item' => $item,
                'customer' => intval($order->get_customer_id()),
                'status' => (string) $order->get_status(),
                'product_id' => $pid,
                'variation_id' => $vid,
                'qty' => intval($item->get_quantity()),
                'reduced' => intval($item->get_meta('_reduced_stock', true)),
                'manages' => ($variation instanceof WC_Product) && $variation->is_type('variation') && $variation->get_manage_stock('edit') === true,
                'kids' => $kids[$pid],
                'row' => ($vid > 0 && isset($kids[$pid][$vid])) ? $kids[$pid][$vid] : null,
                'full_cents' => is_scalar($full) ? TeamOversight_Program_Setup::money_cents(trim((string) $full)) : null,
                'swaps' => self::swaps_of($item),
                'refund' => null,
                'ticked' => false,
                'journal' => array(),
            );
        }
        if (empty($out)) {
            return $out;
        }
        $found = array_keys($out);
        $in = implode(',', array_map('intval', $found));
        foreach (TeamOversight_Programs::refunds_for_items($found) as $item_id => $refund) {
            if (isset($out[$item_id])) {
                $out[$item_id]['refund'] = $refund;
            }
        }
        $ticks = $wpdb->prefix . 'team_program_line_ticks';
        if ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($ticks))) === $ticks) {
            foreach ((array) $wpdb->get_col("SELECT order_item_id FROM {$ticks} WHERE order_item_id IN ({$in})") as $item_id) {
                if (isset($out[intval($item_id)])) {
                    $out[intval($item_id)]['ticked'] = true;
                }
            }
        }
        if (self::table_exists()) {
            foreach ((array) $wpdb->get_results('SELECT * FROM ' . self::table() . " WHERE order_item_id IN ({$in}) ORDER BY id", ARRAY_A) as $row) {
                $item_id = intval($row['order_item_id']);
                if (isset($out[$item_id])) {
                    $out[$item_id]['journal'][] = $row;
                }
            }
        }
        return $out;
    }

    /** One line's facts (read_lines() of one id), or null when it isn't a product line of a shop order. */
    public static function line_facts($item_id, $fresh = false) {
        $lines = self::read_lines(array(intval($item_id)), $fresh);
        return isset($lines[intval($item_id)]) ? $lines[intval($item_id)] : null;
    }

    /**
     * Spec 3.3: the first rule the booked line fails for this account and
     * action ('swap' or 'cancel'), as a code, or '' when it passes. $f:
     * read_lines()' facts; $own: this request's own claim (its row never
     * blocks). Cancel's money rules (3.6) are not here.
     */
    public static function source_problem($key, $f, array $setup, $user_id, $action = 'swap', $own = 0, $now = null) {
        $now = $now === null ? time() : intval($now);
        $user_id = intval($user_id);
        if (!is_array($f) || !($f['item'] instanceof WC_Order_Item_Product) || $user_id <= 0 || intval($f['customer']) !== $user_id) {
            return 'not_yours';
        }
        $entry = TeamOversight_Program_Sessions::program_of_product(intval($f['product_id']));
        if ($entry === null || (string) $entry['key'] !== (string) $key) {
            return 'other_program';
        }
        if (!in_array($f['status'], array('processing', 'completed'), true)) {
            return 'not_paid';
        }
        if (TeamOversight_Program_Booking::line_role(intval($f['product_id'])) !== 'book') {
            return 'not_current';
        }
        $row = $f['row'];
        if (!is_array($row) || (string) $row['date'] === '' || $row['status'] === 'trash') {
            return 'no_session';
        }
        if ($row['state'] === 'cancelled') {
            return 'club_cancelled';
        }
        $deadline = self::change_deadline_ts($setup, $row);
        if ($deadline <= 0 || $now >= $deadline) {
            return 'deadline';
        }
        if ($action === 'swap') {
            $limit = isset($setup['swap_limit']) ? max(0, intval($setup['swap_limit'])) : 3;
            $count = count($f['swaps']);
            if ($count >= $limit) {
                return $count > 0 ? 'limit' : 'no_changes';
            }
        }
        // Rule 9: the line's money settled (a `failed` row moved no money, so it never blocks a change).
        foreach ($f['journal'] as $j) {
            if (intval($own) > 0 && intval($j['id']) === intval($own)) {
                continue;
            }
            if ($j['state'] === 'claimed' || $j['state'] === 'refunding') {
                return 'going_through';
            }
        }
        foreach ($f['journal'] as $j) {
            if (in_array($j['state'], array('unknown', 'unrecorded'), true) && ($j['handled_ts'] === null || $j['handled_ts'] === '')) {
                return 'unsettled';
            }
        }
        if (intval($f['qty']) !== 1) {
            return 'qty';
        }
        if (!empty($f['ticked'])) {
            return 'ticked';
        }
        if (intval($f['reduced']) !== intval($f['qty']) || empty($f['manages'])) {
            return 'stock';
        }
        if ($action === 'swap' && $f['refund'] !== null) {
            return 'refunded';
        }
        return '';
    }

    /** What a target check reads once per request: the account's sessions (paid or awaiting payment) and its cart's, by variation id. */
    public static function target_context($key, $user_id) {
        $held = array();
        foreach (TeamOversight_Program_Booking::account_lines((string) $key, intval($user_id)) as $line) {
            $held[intval($line['variation_id'])] = true;
        }
        $cart = array();
        foreach (TeamOversight_Program_Booking::cart_lines((string) $key) as $line) {
            $cart[intval($line['variation_id'])] = true;
        }
        return array('held' => $held, 'cart' => $cart);
    }

    /**
     * Spec 3.4: the first rule a target session fails for this line, as a
     * code, or '' when the line can move there. The posted id is never
     * trusted: it must be a child of the line's own product. $ctx:
     * target_context().
     */
    public static function target_problem($key, array $f, $to, array $setup, array $ctx, $now = null) {
        $now = $now === null ? time() : intval($now);
        $to = intval($to);
        if ($to <= 0 || !isset($f['kids'][$to])) {
            return 'target_gone';
        }
        if ($to === intval($f['variation_id'])) {
            return 'target_same';
        }
        $t = $f['kids'][$to];
        if ((string) $t['date'] === '' || $t['status'] === 'trash') {
            return 'target_gone';
        }
        if ($t['state'] === 'cancelled') {
            return 'target_cancelled';
        }
        if ($t['state'] !== '' || $t['status'] !== 'publish') {
            return 'target_closed';
        }
        $start = TeamOversight_Program_Sessions::start_ts((string) $t['date'], (string) $t['slot']);
        if ($start <= 0) {
            return 'target_closed';
        }
        if ($start <= $now) {
            return 'target_started';
        }
        $variation = wc_get_product($to);
        if (!($variation instanceof WC_Product) || !$variation->is_type('variation') || !$variation->is_purchasable()) {
            return 'target_closed';
        }
        if (isset($ctx['held'][$to])) {
            return 'target_held';
        }
        if (isset($ctx['cart'][$to])) {
            return 'target_in_cart';
        }
        if ($variation->get_manage_stock('edit') !== true) {
            return 'target_gone';
        }
        if (TeamOversight_Program_Booking::free_places($variation) < 1) {
            return 'target_full';
        }
        if (!self::price_ok($f, $t, $variation, $setup)) {
            return 'price';
        }
        return '';
    }

    /**
     * Spec 3.5 (decision 3 B): L, the line's _murvc_full_price, and T, the
     * target's full_cents(). Allowed when T equals L; also when L is one of
     * the program's stored prices (the setup's `prices`, in cents) and the
     * line's session and the target both follow the standard price now and
     * the target isn't on sale.
     */
    public static function price_ok(array $f, array $target_row, $target_variation, array $setup) {
        $line = $f['full_cents'];
        if ($line === null || !($target_variation instanceof WC_Product)) {
            return false;
        }
        if (TeamOversight_Program_Booking::full_cents($target_variation) === intval($line)) {
            return true;
        }
        $prices = array();
        foreach ((isset($setup['prices']) && is_array($setup['prices'])) ? $setup['prices'] : array() as $price) {
            $cents = is_scalar($price) ? TeamOversight_Program_Setup::money_cents(trim((string) $price)) : null;
            if ($cents !== null) {
                $prices[] = $cents;
            }
        }
        if (!in_array(intval($line), $prices, true)) {
            return false;
        }
        if (!is_array($f['row']) || !empty($f['row']['own_price']) || !empty($target_row['own_price'])) {
            return false;
        }
        return !$target_variation->is_on_sale('edit');
    }

    /**
     * Spec 3.4 and 4.2: the sessions this line can move to (every rule
     * passed), by date then start: children() rows with end and free (the
     * places a booker can take).
     */
    public static function swap_targets($key, array $f, array $setup, $user_id, $now = null) {
        $ctx = self::target_context($key, $user_id);
        $today = current_time('Y-m-d');
        $out = array();
        foreach ($f['kids'] as $vid => $row) {
            if ((string) $row['date'] === '' || $row['date'] < $today || $row['status'] !== 'publish' || $row['state'] !== '') {
                continue;
            }
            if (self::target_problem($key, $f, intval($vid), $setup, $ctx, $now) !== '') {
                continue;
            }
            $row['end'] = TeamOversight_Program_Sessions::session_end($row);
            $row['free'] = TeamOversight_Program_Booking::free_places(intval($vid));
            $out[] = $row;
        }
        usort($out, function ($a, $b) {
            $c = strcmp($a['date'], $b['date']);
            if ($c !== 0) {
                return $c;
            }
            $c = strcmp((string) $a['slot'], (string) $b['slot']);
            return $c !== 0 ? $c : strcmp((string) $a['end'], (string) $b['end']);
        });
        return $out;
    }

    /**
     * Spec 4.1: what a Your bookings row offers. array(swap, reason): swap
     * true draws the Change link; else, while an action is open to the
     * account, one short reason (Changes closed, Changed 3 times, the going
     * through words, else Ask the committee to change this one); with no
     * action open, nothing at all. $cancel_open: stage 3 adds the Cancel
     * link and its money rules; until then callers pass false.
     */
    public static function line_actions($key, array $f, array $setup, $user_id, $swap_open, $cancel_open = false) {
        if (!$swap_open && !$cancel_open) {
            return array('swap' => false, 'reason' => '');
        }
        $code = self::source_problem($key, $f, $setup, $user_id, $swap_open ? 'swap' : 'cancel');
        if ($swap_open && $code === '') {
            return array('swap' => true, 'reason' => '');
        }
        if ($code === 'deadline') {
            return array('swap' => false, 'reason' => self::CLOSED_ROW_WORDS);
        }
        if ($code === 'limit') {
            $n = count($f['swaps']);
            return array('swap' => false, 'reason' => 'Changed ' . ($n === 1 ? 'once' : $n . ' times'));
        }
        if ($code === 'going_through') {
            return array('swap' => false, 'reason' => self::LINE_BUSY_WORDS);
        }
        return array('swap' => false, 'reason' => $swap_open ? self::ASK_CHANGE_WORDS : self::ASK_CANCEL_WORDS);
    }

    /** A refusal code in the member's words (the post's notice and the Change view). */
    public static function problem_words($code, array $setup = array(), $count = 0) {
        switch ((string) $code) {
            case 'switch_off':
                return self::SWITCH_OFF_WORDS;
            case 'not_yours':
                return self::NOT_YOURS_WORDS;
            case 'stale_from':
                return self::STALE_WORDS;
            case 'other_program':
                return 'That booking isn\'t for this program.';
            case 'club_cancelled':
                return self::CLUB_CANCELLED_WORDS;
            case 'deadline':
                return 'Changes to that session have closed.';
            case 'limit':
                $n = max(1, intval($count));
                return 'This booking has been changed ' . ($n === 1 ? 'once' : $n . ' times') . ', so it can\'t be changed again.';
            case 'going_through':
                return self::LINE_BUSY_WORDS;
            case 'target_full':
                return self::FILLED_WORDS;
            case 'target_cancelled':
                return self::TARGET_CANCELLED_WORDS;
            case 'target_started':
                return 'That session has already started.';
            case 'target_closed':
                return 'That session isn\'t taking bookings.';
            case 'target_same':
                return 'That\'s the session you\'re booked on.';
            case 'target_held':
                return 'You already have that session, booked or awaiting payment.';
            case 'target_in_cart':
                return 'That session is in your cart. Remove it from your cart first.';
            case 'target_gone':
                return 'That session can\'t take this booking. Pick another.';
            case 'price':
                return self::PRICE_WORDS;
        }
        return self::ASK_CHANGE_WORDS . '.';
    }

    /**
     * Spec 4.2: what the Change view draws for one line. array(problem
     * (words, '' when the view can draw), from, row (the line's session,
     * with end), targets (swap_targets()), left (changes left after this
     * one), deadline_words).
     */
    public static function swap_view($key, $item_id, $user_id) {
        $out = array('problem' => '', 'item_id' => intval($item_id), 'from' => 0, 'row' => null, 'targets' => array(), 'left' => 0, 'deadline_words' => '');
        $key = (string) $key;
        $user_id = intval($user_id);
        if (!self::table_exists() || !self::open_to($key, 'swap', $user_id) || !TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key)) {
            $out['problem'] = self::SWITCH_OFF_WORDS;
            return $out;
        }
        $setup = TeamOversight_Program_Setup::get($key);
        $f = self::line_facts($item_id);
        $code = self::source_problem($key, $f, $setup, $user_id, 'swap');
        if ($code !== '') {
            $out['problem'] = self::problem_words($code, $setup, is_array($f) ? count($f['swaps']) : 0);
            return $out;
        }
        $row = $f['row'];
        $row['end'] = TeamOversight_Program_Sessions::session_end($row);
        $limit = isset($setup['swap_limit']) ? max(0, intval($setup['swap_limit'])) : 3;
        $out['from'] = intval($f['variation_id']);
        $out['row'] = $row;
        $out['targets'] = self::swap_targets($key, $f, $setup, $user_id);
        $out['left'] = max(0, $limit - count($f['swaps']) - 1);
        $out['deadline_words'] = TeamOversight_Program_Sessions::change_words($setup);
        return $out;
    }

    /**
     * Spec 4.1: the My calendar page's lines, one per program where the
     * account has a paid session from today on and at least one action is
     * open to it: array(program, name, what, url, text), text such as
     * "Mixed Development: change a session on its Book page.", naming only
     * the open actions. None for a program whose Book page isn't published.
     */
    public static function calendar_lines($user_id) {
        $uid = intval($user_id);
        $out = array();
        if ($uid <= 0 || !class_exists('TeamOversight_Programs') || !class_exists('TeamOversight_Program_Booking')
            || !class_exists('TeamOversight_Program_Sessions') || !class_exists('TeamOversight_Program_Calendar')) {
            return $out;
        }
        $today = current_time('Y-m-d');
        $programs = TeamOversight_Programs::get_programs();
        foreach (is_array($programs) ? $programs : array() as $key => $program) {
            $key = (string) $key;
            $swap = self::open_to($key, 'swap', $uid);
            $cancel = self::open_to($key, 'cancel', $uid);
            if (!$swap && !$cancel) {
                continue;
            }
            if (!TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key)) {
                continue;
            }
            $url = (string) TeamOversight_Program_Calendar::book_url($key);
            $current = TeamOversight_Program_Sessions::target_product($key, 'current');
            if ($url === '' || $current <= 0) {
                continue;
            }
            $has = false;
            foreach (TeamOversight_Program_Booking::account_lines($key, $uid, array($current)) as $line) {
                if ($line['state'] === 'paid' && intval($line['qty']) > 0 && (string) $line['date'] !== '' && $line['date'] >= $today) {
                    $has = true;
                    break;
                }
            }
            if (!$has) {
                continue;
            }
            $what = $swap && $cancel ? 'change or cancel' : ($swap ? 'change' : 'cancel');
            $name = self::program_name($key);
            $out[] = array('program' => $key, 'name' => $name, 'what' => $what, 'url' => $url,
                'text' => $name . ': ' . $what . ' a session on its Book page.');
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // Change (stage 2): the writer (spec 4.5, 4.7)
    // ------------------------------------------------------------------

    /**
     * Spec 4.7: move one booked line to another session of the same
     * product, for the account whose booking it is. Returns array(ok,
     * state ('' when no journal row was written, else the row's), code,
     * message (the member's words), change_id, back ('view' to draw the
     * Change view again, else 'list')). The money never moves.
     *
     * A: the account, the program, bookable, selling and the switch; the
     * line already moved here by another tab answers Done with no row; a
     * line no longer on `from` is refused; then 3.3 to 3.5. B: the claim
     * (swap|ITEM|N, N the line's count read again + 1; a refused, busy or
     * handled unknown row is taken over). C: the order lock. D: the
     * product's session lock. E to K in swap_locked(). L: the locks given
     * back. M: after_swap().
     */
    public static function swap_line($key, $item_id, $from, $to, $user_id, $actor = 'member') {
        $key = (string) $key;
        $item_id = intval($item_id);
        $from = intval($from);
        $to = intval($to);
        $user_id = intval($user_id);
        $actor = $actor === 'committee' ? 'committee' : 'member';
        if ($user_id <= 0) {
            return self::answer(false, '', 'login', 'Log in to change a booking.');
        }
        if ($key === '' || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))) {
            return self::answer(false, '', 'program', 'That program isn\'t on sale.');
        }
        if (!self::table_exists() || !self::open_to($key, 'swap', $user_id)
            || !TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key)) {
            return self::answer(false, '', 'switch_off', self::SWITCH_OFF_WORDS);
        }
        $setup = TeamOversight_Program_Setup::get($key);

        // A. On the normal reads.
        $f = self::line_facts($item_id);
        if (!is_array($f) || intval($f['customer']) !== $user_id) {
            return self::answer(false, '', 'not_yours', self::NOT_YOURS_WORDS);
        }
        $last = empty($f['swaps']) ? null : end($f['swaps']);
        if ($to > 0 && intval($f['variation_id']) === $to && is_array($last) && isset($last['from'], $last['to'])
            && intval($last['from']) === $from && intval($last['to']) === $to && is_array($f['row'])) {
            // Another tab made this move: the Done notice again, no claim, no row.
            return self::answer(true, 'done', 'done', self::done_words($f['row'], isset($last['from_date']) ? (string) $last['from_date'] : ''),
                isset($last['change']) ? intval($last['change']) : 0);
        }
        if (intval($f['variation_id']) !== $from) {
            return self::answer(false, '', 'stale_from', self::STALE_WORDS);
        }
        $code = self::source_problem($key, $f, $setup, $user_id, 'swap');
        if ($code !== '') {
            return self::answer(false, '', $code, self::problem_words($code, $setup, count($f['swaps'])));
        }
        $code = self::target_problem($key, $f, $to, $setup, self::target_context($key, $user_id));
        if ($code !== '') {
            return self::answer(false, '', $code, self::problem_words($code, $setup));
        }
        self::fault('checked', 0);

        // B. The claim: the change number from the line read again (another request may have moved it since A).
        $f = self::line_facts($item_id, true);
        if (!is_array($f) || intval($f['customer']) !== $user_id || !isset($f['kids'][$from], $f['kids'][$to])) {
            return self::answer(false, '', 'not_yours', self::NOT_YOURS_WORDS);
        }
        $n = count($f['swaps']) + 1;
        $from_row = $f['kids'][$from];
        $to_row = $f['kids'][$to];
        list($change_id, $existing) = self::claim_swap('swap|' . $item_id . '|' . $n, array(
            'program' => $key,
            'order_id' => intval($f['order_id']),
            'order_item_id' => $item_id,
            'user_id' => $user_id,
            'from_variation' => $from,
            'from_date' => (string) $from_row['date'],
            'from_slot' => (string) $from_row['slot'],
            'to_variation' => $to,
            'to_date' => (string) $to_row['date'],
            'to_slot' => (string) $to_row['slot'],
        ));
        if ($change_id <= 0) {
            if (!is_array($existing)) {
                return self::answer(false, '', 'claim', self::UNDONE_WORDS);
            }
            if ($existing['state'] === 'claimed' || $existing['state'] === 'refunding') {
                return self::answer(false, (string) $existing['state'], 'claimed', self::CLAIMED_WORDS, intval($existing['id']));
            }
            if ($existing['state'] === 'done') {
                return self::answer(true, 'done', 'done', self::row_done_words($existing), intval($existing['id']));
            }
            return self::answer(false, (string) $existing['state'], 'unsettled', self::ASK_CHANGE_WORDS . '.', intval($existing['id']));
        }

        // C. The order lock.
        $order_id = intval($f['order_id']);
        $product_id = intval($f['product_id']);
        if (!self::order_lock($order_id, self::LOCK_WAIT_MEMBER)) {
            self::set_state($change_id, 'claimed', 'busy', array('reason' => 'order_lock'));
            return self::answer(false, 'busy', 'order_lock', self::ORDER_LOCK_WORDS, $change_id);
        }
        $result = null;
        try {
            // D. The product's session lock.
            if (!TeamOversight_Program_Sessions::take_lock($product_id)) {
                self::set_state($change_id, 'claimed', 'busy', array('reason' => 'session_lock'));
                $result = self::answer(false, 'busy', 'session_lock', self::SESSION_LOCK_WORDS, $change_id);
            } else {
                try {
                    $result = self::swap_locked($key, $item_id, $from, $to, $user_id, $actor, $change_id, $setup);
                } finally {
                    TeamOversight_Program_Sessions::release_lock($product_id);
                }
            }
        } finally {
            self::order_unlock($order_id);
        }
        // M. After the locks.
        if (is_array($result) && $result['state'] === 'done') {
            self::after_swap($change_id, intval($f['customer']), $order_id);
        }
        return $result;
    }

    /**
     * Spec 4.7 E to K, both locks held: everything read again, fresh, then
     * F take the new place (take_places()), G give the old one back, H
     * rewrite the line, I the private order note, J the product's sync, K
     * the row done. A throw after F undoes what ran, in reverse, while the
     * locks are still held (undo_swap()).
     */
    private static function swap_locked($key, $item_id, $from, $to, $user_id, $actor, $change_id, array $setup) {
        $f = null;
        $refuse = function ($code) use ($change_id, $setup, &$f) {
            self::set_state($change_id, 'claimed', 'refused', array('reason' => $code));
            $row = self::row($change_id);
            if (is_array($row)) {
                self::log_row(self::LOG_TYPE, $row, 'change refused: ' . $code);
            }
            return self::answer(false, 'refused', $code, self::problem_words($code, $setup, is_array($f) ? count($f['swaps']) : 0), $change_id);
        };

        // E. Everything again, fresh.
        $f = self::line_facts($item_id, true);
        if (!is_array($f) || intval($f['customer']) !== $user_id) {
            return $refuse('not_yours');
        }
        if (intval($f['variation_id']) === $to) {
            // Another request moved it between A and the lock: this row never moved anything.
            self::set_state($change_id, 'claimed', 'refused', array('reason' => 'already_done'));
            $done = is_array($f['row']) ? self::done_words($f['row'], isset($f['kids'][$from]) ? (string) $f['kids'][$from]['date'] : '') : self::CLAIMED_WORDS;
            return self::answer(true, 'refused', 'already_done', $done, $change_id);
        }
        if (intval($f['variation_id']) !== $from) {
            return $refuse('stale_from');
        }
        $code = self::source_problem($key, $f, $setup, $user_id, 'swap', $change_id);
        if ($code === '') {
            $code = self::target_problem($key, $f, $to, $setup, self::target_context($key, $user_id));
        }
        if ($code !== '') {
            return $refuse($code);
        }
        $order = $f['order'];
        $item = $f['item'];
        $qty = intval($f['qty']);
        $reduced = intval($f['reduced']);
        $product_id = intval($f['product_id']);
        $from_row = $f['row'];
        $from_row['end'] = TeamOversight_Program_Sessions::session_end($from_row);
        $to_row = $f['kids'][$to];
        $to_row['end'] = TeamOversight_Program_Sessions::session_end($to_row);
        clean_post_cache($to);
        $to_variation = wc_get_product($to);
        $from_variation = wc_get_product($from);
        if (!($to_variation instanceof WC_Product) || !($from_variation instanceof WC_Product)) {
            return $refuse('target_gone');
        }

        // What H changes, kept to put back.
        $snap = array(
            'name' => $item->get_name(),
            'tax_class' => $item->get_tax_class(),
            'session' => array(
                TeamOversight_Program_Booking::META_DATE => (string) $item->get_meta(TeamOversight_Program_Booking::META_DATE, true),
                TeamOversight_Program_Booking::META_SLOT => (string) $item->get_meta(TeamOversight_Program_Booking::META_SLOT, true),
                TeamOversight_Program_Booking::META_END => (string) $item->get_meta(TeamOversight_Program_Booking::META_END, true),
            ),
            'visible' => array(),
            'had_swaps' => $item->meta_exists(self::SWAPS_META),
            'swaps' => $f['swaps'],
        );
        foreach ($item->get_meta_data() as $meta) {
            if (is_string($meta->key) && $meta->key !== '' && $meta->key[0] !== '_' && !array_key_exists($meta->key, $snap['visible'])) {
                $snap['visible'][$meta->key] = $meta->value;
            }
        }

        $step = '';
        $line_started = false;
        $note_id = 0;
        try {
            // F. The new place, through the guard.
            $take = TeamOversight_Program_Sessions::take_places($to, $qty);
            if (empty($take['ok'])) {
                return $refuse('target_full');
            }
            $step = 'took';
            self::set_step($change_id, 'took');
            self::fault('took', $change_id);

            // G. The old place back, by _reduced_stock.
            wc_update_product_stock($from_variation, $reduced, 'increase');
            $step = 'gave';
            self::set_step($change_id, 'gave');
            self::fault('gave', $change_id);

            // H. The line: the session, its labels and metas; its money untouched.
            $line_started = true;
            $item->set_product($to_variation);
            $item->update_meta_data(TeamOversight_Program_Booking::META_DATE, (string) $to_row['date']);
            $item->update_meta_data(TeamOversight_Program_Booking::META_SLOT, (string) $to_row['slot']);
            $item->update_meta_data(TeamOversight_Program_Booking::META_END, (string) $to_row['end']);
            $swaps = $f['swaps'];
            $swaps[] = array(
                'change' => intval($change_id),
                'from' => $from,
                'from_date' => (string) $from_row['date'],
                'from_slot' => (string) $from_row['slot'],
                'to' => $to,
                'to_date' => (string) $to_row['date'],
                'to_slot' => (string) $to_row['slot'],
                'at' => time(),
                'by' => $actor,
            );
            $item->update_meta_data(self::SWAPS_META, $swaps);
            $item->save();
            $step = 'line';
            self::set_step($change_id, 'line');
            self::fault('line', $change_id);

            // I. A private note (never a customer note).
            $note_id = intval($order->add_order_note(
                'Session changed by ' . ($actor === 'committee' ? 'the committee' : 'the customer on the Book page') . ': '
                . self::session_words($from_row) . " \u{2192} " . self::session_words($to_row)
                . ' (line #' . $item_id . ', change #' . intval($change_id) . '). Price unchanged.',
                0,
                false
            ));
            $order->save();
            self::fault('note', $change_id);

            // J. The product's sync, as with_session() does.
            if (class_exists('WC_Product_Variable')) {
                WC_Product_Variable::sync($product_id);
            }
            wc_delete_product_transients($product_id);

            // K.
            if (self::set_state($change_id, 'claimed', 'done') !== 1) {
                $row = self::row($change_id);
                self::alert(is_array($row) ? $row : array('id' => $change_id, 'program' => $key), 'the line moved, but the change row wasn\'t in the state expected when it was marked done');
            }
        } catch (Throwable $e) {
            return self::undo_swap($e, $change_id, $step, $line_started, $note_id, $item, $snap, $from_variation, $to, $qty, $reduced, $product_id);
        }
        return self::answer(true, 'done', 'done', self::done_words($to_row, (string) $from_row['date']), $change_id);
    }

    /**
     * Spec 4.7: a throw after F undoes what ran, in reverse, under both
     * locks: the line (H), the order note, the old place taken again (G:
     * take_places(); when a checkout took it in the gap the session is one
     * place over), the new place given back (F). All undone: `refused`
     * (reason `undone`) and one program_changes line; else `unknown` and
     * one alert. No SQL transaction: the site has a persistent object cache.
     */
    private static function undo_swap(Throwable $e, $change_id, $step, $line_started, $note_id, $item, array $snap, $from_variation, $to, $qty, $reduced, $product_id) {
        $problems = array();
        if ($line_started) {
            try {
                $item->set_product($from_variation);
                $item->set_name($snap['name']);
                $item->set_tax_class($snap['tax_class']);
                foreach ($snap['visible'] as $meta_key => $value) {
                    $item->update_meta_data($meta_key, $value);
                }
                foreach ($snap['session'] as $meta_key => $value) {
                    if ($value === '') {
                        $item->delete_meta_data($meta_key);
                    } else {
                        $item->update_meta_data($meta_key, $value);
                    }
                }
                if ($snap['had_swaps']) {
                    $item->update_meta_data(self::SWAPS_META, $snap['swaps']);
                } else {
                    $item->delete_meta_data(self::SWAPS_META);
                }
                $item->save();
            } catch (Throwable $x) {
                $problems[] = 'the line could not be put back (' . self::short_message($x->getMessage()) . ')';
            }
        }
        if (intval($note_id) > 0 && function_exists('wc_delete_order_note')) {
            try {
                wc_delete_order_note(intval($note_id));
            } catch (Throwable $x) {
                $problems[] = 'the order note #' . intval($note_id) . ' stayed';
            }
        }
        if ($step === 'gave' || $step === 'line') {
            try {
                $back = TeamOversight_Program_Sessions::take_places(intval($from_variation->get_id()), intval($reduced));
                if (empty($back['ok'])) {
                    $problems[] = 'the place given back on the old session was taken by a checkout, so that session is one place over';
                }
            } catch (Throwable $x) {
                $problems[] = 'the old session\'s place could not be taken back (' . self::short_message($x->getMessage()) . ')';
            }
        }
        if ($step === 'took' || $step === 'gave' || $step === 'line') {
            try {
                wc_update_product_stock(wc_get_product(intval($to)), intval($qty), 'increase');
            } catch (Throwable $x) {
                $problems[] = 'the new session\'s place could not be given back (' . self::short_message($x->getMessage()) . ')';
            }
        }
        try {
            if (class_exists('WC_Product_Variable')) {
                WC_Product_Variable::sync(intval($product_id));
            }
            wc_delete_product_transients(intval($product_id));
        } catch (Throwable $x) {
            $problems[] = 'the product could not be synced';
        }
        $why = self::short_message($e->getMessage());
        if (empty($problems)) {
            self::set_state($change_id, 'claimed', 'refused', array('reason' => 'undone'));
            $row = self::row($change_id);
            if (is_array($row)) {
                self::log_row(self::LOG_TYPE, $row, 'change stopped by an error and was undone: ' . $why);
            }
            return self::answer(false, 'refused', 'undone', self::UNDONE_WORDS, $change_id);
        }
        self::set_state($change_id, 'claimed', 'unknown', array('reason' => 'undo: ' . $why));
        $row = self::row($change_id);
        self::alert(is_array($row) ? $row : array('id' => $change_id), 'change stopped part way (' . $why . ') and wasn\'t fully undone: '
            . implode('; ', $problems) . '. Check the line and both sessions\' places, then mark it handled');
        return self::answer(false, 'unknown', 'unknown', self::PART_WAY_WORDS, $change_id);
    }

    /**
     * Spec 4.7 M, after the locks: the request caches, the account's
     * calendar (no status change happens, so order_changed() doesn't fire),
     * the analytics row moved at shutdown, one program_changes line and the
     * grant check. The Booking changed email (the outbox's `changed` kind)
     * comes with stage 4. Nothing here undoes the change.
     */
    private static function after_swap($change_id, $customer_id, $order_id) {
        $row = self::row($change_id);
        try {
            TeamOversight_Program_Booking::flush_cache();
            TeamOversight_Programs::flush_program_caches();
            if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'drop_cache')) {
                TeamOversight_Calendar::drop_cache(intval($customer_id));
            }
            TeamOversight_Programs::queue_import(intval($order_id));
        } catch (Throwable $e) {
            self::alert(is_array($row) ? $row : array('id' => $change_id), 'the caches after a change couldn\'t all be dropped: ' . self::short_message($e->getMessage()) . '. The change stands');
        }
        if (is_array($row)) {
            self::log_row(self::LOG_TYPE, $row, 'moved from ' . self::log_session($row['from_date'], $row['from_slot']) . ' to '
                . self::log_session($row['to_date'], $row['to_slot']) . ' by the ' . (self::row_actor($row) === 'committee' ? 'committee' : 'member'), ' ');
        }
        self::grant_check($change_id);
    }

    /**
     * Spec 4.5: the claim. INSERT IGNORE on claim_key; when no row goes in,
     * a refused, busy, or handled unknown swap row is taken over by one
     * compare-and-set that rewrites every per-attempt column. Returns
     * array(change id, null) when this request owns the row, else array(0,
     * the existing row or null).
     */
    private static function claim_swap($claim_key, array $c) {
        global $wpdb;
        $table = self::table();
        $now = time();
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table} (claim_key, kind, program, order_id, order_item_id, user_id, from_variation, from_date, from_slot,
                to_variation, to_date, to_slot, state, step, reason, created_ts, updated_ts, claimed_ts)
             VALUES (%s, 'swap', %s, %d, %d, %d, %d, %s, %s, %d, %s, %s, 'claimed', '', '', %d, %d, %d)",
            $claim_key, $c['program'], $c['order_id'], $c['order_item_id'], $c['user_id'], $c['from_variation'], $c['from_date'], $c['from_slot'],
            $c['to_variation'], $c['to_date'], $c['to_slot'], $now, $now, $now
        ));
        if (intval($inserted) === 1) {
            return array(intval($wpdb->insert_id), null);
        }
        $taken = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET state = 'claimed', claimed_ts = %d, updated_ts = %d, from_variation = %d, from_date = %s, from_slot = %s,
                to_variation = %d, to_date = %s, to_slot = %s, shown_cents = NULL, amount_cents = NULL, step = '', snap = NULL, reason = '',
                refund_id = NULL, square_refund_id = NULL, handled_by = NULL, handled_ts = NULL
             WHERE claim_key = %s AND (state IN ('refused', 'busy') OR (kind = 'swap' AND state = 'unknown' AND handled_ts IS NOT NULL))",
            $now, $now, $c['from_variation'], $c['from_date'], $c['from_slot'], $c['to_variation'], $c['to_date'], $c['to_slot'], $claim_key
        ));
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE claim_key = %s", $claim_key), ARRAY_A);
        if (intval($taken) === 1 && is_array($row)) {
            return array(intval($row['id']), null);
        }
        return array(0, is_array($row) ? $row : null);
    }

    /** A compare-and-set of a row's state (with updated_ts and any other columns given); the rows changed (1 or 0). */
    private static function set_state($change_id, $expect, $state, array $extra = array()) {
        global $wpdb;
        $data = array_merge(array('state' => (string) $state, 'updated_ts' => time()), $extra);
        if (isset($data['reason'])) {
            $data['reason'] = self::short_message((string) $data['reason']);
        }
        return intval($wpdb->update(self::table(), $data, array('id' => intval($change_id), 'state' => (string) $expect)));
    }

    /** How far a claimed swap got (took, gave, line). */
    private static function set_step($change_id, $step) {
        global $wpdb;
        $wpdb->update(self::table(), array('step' => (string) $step, 'updated_ts' => time()), array('id' => intval($change_id), 'state' => 'claimed'));
    }

    /** swap_line()'s answer. */
    private static function answer($ok, $state, $code, $message, $change_id = 0) {
        return array(
            'ok' => (bool) $ok,
            'state' => (string) $state,
            'code' => (string) $code,
            'message' => (string) $message,
            'change_id' => intval($change_id),
            'back' => in_array((string) $code, self::VIEW_CODES, true) ? 'view' : 'list',
        );
    }

    /** "Sun 24 Jan 2027, 5:00pm to 7:00pm" for a session row (date, slot, end). */
    public static function session_words(array $row) {
        $date = isset($row['date']) ? (string) $row['date'] : '';
        $time = TeamOversight_Program_Booking::group_label(isset($row['slot']) ? (string) $row['slot'] : '', isset($row['end']) ? (string) $row['end'] : '');
        return self::date_words($date) . ($time !== '' ? ', ' . $time : '');
    }

    /** "Sun 24 Jan" from a Y-m-d (anything else as it is). */
    public static function short_day($ymd) {
        if (!is_string($ymd) || !preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $ymd, $m) || !checkdate(intval($m[2]), intval($m[3]), intval($m[1]))) {
            return (string) $ymd;
        }
        return gmdate('D j M', gmmktime(0, 0, 0, intval($m[2]), intval($m[3]), intval($m[1])));
    }

    /** Spec 4.7 M: "Done. You're now booked on Sun 31 Jan 2027, 5:00pm to 7:00pm instead of Sun 24 Jan." */
    private static function done_words(array $to_row, $from_date) {
        if (!isset($to_row['end']) || (string) $to_row['end'] === '') {
            $to_row['end'] = TeamOversight_Program_Sessions::session_end($to_row);
        }
        return 'Done. You\'re now booked on ' . self::session_words($to_row) . ($from_date !== '' ? ' instead of ' . self::short_day($from_date) : '') . '.';
    }

    /** The Done notice again from a done journal row (its end read from the session). */
    private static function row_done_words(array $row) {
        $vid = intval($row['to_variation']);
        $end = $vid > 0 ? (string) get_post_meta($vid, TeamOversight_Program_Booking::META_END, true) : '';
        return self::done_words(array('date' => (string) $row['to_date'], 'slot' => (string) $row['to_slot'], 'end' => $end), (string) $row['from_date']);
    }

    /** "Sun 24 Jan 2027 5:00pm" for a log line. */
    private static function log_session($date, $slot) {
        $time = TeamOversight_Program_Sessions::time_label((string) $slot);
        return self::date_words((string) $date) . ($time !== '' ? ' ' . $time : '');
    }

    /** Who made a swap row's move, from the line's _murvc_swaps entry naming the row ('member' when it can't be read). */
    private static function row_actor(array $row) {
        $item = class_exists('WC_Order_Factory') ? WC_Order_Factory::get_order_item(intval($row['order_item_id'])) : null;
        foreach (self::swaps_of($item) as $entry) {
            if (is_array($entry) && isset($entry['change'], $entry['by']) && intval($entry['change']) === intval($row['id'])) {
                return (string) $entry['by'];
            }
        }
        return 'member';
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
        // 2.2.0 stage 2: the order's item list is cached under a plain key the group flush above doesn't reach.
        wp_cache_delete('order-items-' . $order_id, 'orders');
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
    public static function log_row($type, array $row, $words, $sep = ', ') {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        $key = isset($row['program']) ? (string) $row['program'] : '';
        $line = ($key !== '' ? self::program_name($key) . ': ' : '')
            . (!empty($row['order_id']) ? 'order #' . intval($row['order_id']) . ' ' : '')
            . (!empty($row['order_item_id']) ? 'line #' . intval($row['order_item_id']) . (string) $sep : '')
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
