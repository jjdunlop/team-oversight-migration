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
 * Stage 3 (Cancel) adds cancel_line(), the only way a member's refund is
 * made, the sweep and the To refund tab's Needs you. Stage 4 (emails):
 * every writer that makes a change done queues the Booking changed email
 * (queue_changed_mail(), TeamOversight_Program_Emails::queue_changed(),
 * one outbox row a change), and member_cancelled_items() feeds the Session
 * cancelled email's skip. No email ever carries a money figure.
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
    /** 2.3.1: the journal's square_refund_id length (Square's refund ids are 73 characters on live). */
    const SQ_ID_MAX = 255;
    /** 2.3.1: write_failed()'s once-an-hour mark, + the change id. */
    const WRITE_FAILED_PREFIX = 'murvc_prog_change_wfail_';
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
    // 2.3.0 (layout 4.3): a session the club cancelled, on its Your bookings row and as the
    // refusal of a post on it (2.2.0's CLUB_CANCELLED_WORDS is gone). club_guests and
    // club_no_price read as the committee row while Credits aren't built.
    const CLUB_COMMITTEE_WORDS = 'The club cancelled this session. The committee will refund it to your card.';
    const CLUB_PART_WORDS = 'The club cancelled this session. It already has a refund on it, so the committee will refund the rest to your card.';
    // 2.3.0 (layout 5.3, 5.4, 9): the Can't make it screen.
    const UNSETTLED_SCREEN_WORDS = 'Another change on this order is with the committee. Ask the committee about this booking.';
    const NOT_HERE_WORDS = 'This booking can\'t be changed here. Ask the committee about it.';
    const REFUNDED_MOVE_WORDS = 'This booking has a refund on it, so it can\'t move.';
    const LATE_ASK_WORDS = 'Sick or injured? Ask the committee about it.';
    // 2.3.0 check: the Refund now card of a line whose own refund failed before (or was left with the committee and handled).
    const CLAIMED_BEFORE_WORDS = 'An earlier refund of this booking didn\'t go through. Ask the committee about it.';
    const PAUSED_WORDS = 'Changes are paused while bookings are closed.';
    // 2.3.0 (layout 6.2, before Credits): the My calendar line, "NAME: " before it and "Book page." after.
    const CALENDAR_LINE_WORDS = 'can\'t make a session? Press Can\'t make it on its';
    const UNDONE_WORDS = 'That didn\'t work, and your booking is as it was.';
    const PART_WAY_WORDS = 'Something went wrong part way. The committee has been told.';
    const NO_TARGET_WORDS = 'No other session can take this booking right now.';
    const NOT_LISTED_WORDS = 'Full, closed and differently priced sessions aren\'t listed.';
    /** The refusal codes that send the member back to the Change view (the list drawn again); every other goes to Your bookings. */
    const VIEW_CODES = array('target_gone', 'target_same', 'target_cancelled', 'target_closed', 'target_started', 'target_held', 'target_in_cart', 'target_full', 'price');

    // Stage 3, Cancel (spec 3.6, 3.7, 4.3, 4.8, 5.1 to 5.3, 6).
    /** The Square card gateway's id and the prefix of its order metas. */
    const SQUARE_GATEWAY = 'square_credit_card';
    const SQ_META = '_wc_square_credit_card_';
    /** A cancel refused with these codes goes back to the Cancel view (the new figure on screen). */
    // 2.3.0: a cancel refused with these codes answers back 'cant' (the Can't make it screen again).
    const CANCEL_VIEW_CODES = array('amount_changed');
    const COMMITTEE_HAS_WORDS = 'This one couldn\'t be refunded automatically. The committee has it.';
    const ASK_COMMITTEE_WORDS = 'Ask the committee.';
    const FINISHING_WORDS = 'This session is cancelled. The committee is finishing the record of it.';
    /** 2.3.0 (club decision, 10 Dec 2026): the member's own refund was made but the site couldn't record it. */
    const REFUND_FINISHING_WORDS = 'Your refund went through. The committee is finishing the record of it.';
    const FAILED_WORDS = 'The refund didn\'t go through, so your booking stands. The committee has been told.';
    const UNKNOWN_WORDS = 'We couldn\'t confirm the refund with the card processor, so your booking stands for now. The committee has been told and will check.';
    const MAY_REFUNDED_WORDS = 'Square may already have refunded this line for a member\'s cancel: see Needs you below first';
    const SETTLING_ROW_WORDS = 'A member\'s change stopped part way. The site settles it on its next check; committee refunds on this order are refused until then.';
    /** Square's error codes that may come after a refund was made (5.1): unknown, never failed. */
    const SERVER_ERROR_CODES = array('INTERNAL_SERVER_ERROR', 'SERVICE_UNAVAILABLE', 'GATEWAY_TIMEOUT');
    /** Recent member changes: the last 60 days, at most 200 rows. */
    const RECENT_DAYS = 60;
    const RECENT_MAX = 200;
    /** The sweep's own named lock (+ 12 hex of md5 of the table prefix) and the most rows it settles a tick. */
    const SWEEP_LOCK_PREFIX = 'murvc_prog_changes_sweep_';
    const SWEEP_MAX = 50;
    /** Mark handled's and Square shows the refund's notice, kept for one redisplay (+ the user id). */
    const FLASH_PREFIX = 'murvc_prog_change_flash_';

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
                square_refund_id varchar(255) DEFAULT NULL,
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
     * 2.3.0 (layout 3.4, 3.6; engine D13): which of the Can't make it
     * outcomes are open to this account on this program: move (the Change
     * switch open to it and swap_limit above 0), refund (the Cancel switch)
     * and credit (always false until Credits are built). With $selling the
     * journal, the program bookable and selling are asked too (as the
     * writers ask); without it only the switches, for the read-only page
     * while bookings are paused. $user_id 0 (signed out): what is open to
     * every member (mode On), for the changes line.
     */
    public static function open_outcomes($key, $user_id, $selling = true) {
        $out = array('move' => false, 'refund' => false, 'credit' => false);
        $key = (string) $key;
        $user_id = intval($user_id);
        if (!class_exists('TeamOversight_Program_Setup') || !class_exists('TeamOversight_Program_Booking') || !self::table_exists()) {
            return $out;
        }
        if ($selling && (!TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key))) {
            return $out;
        }
        $setup = TeamOversight_Program_Setup::get($key);
        $limit = isset($setup['swap_limit']) ? max(0, intval($setup['swap_limit'])) : 3;
        if ($user_id > 0) {
            $out['move'] = $limit > 0 && self::open_to($key, 'swap', $user_id);
            $out['refund'] = self::open_to($key, 'cancel', $user_id);
        } else {
            $out['move'] = $limit > 0 && isset($setup['swap_mode']) && $setup['swap_mode'] === 'on';
            $out['refund'] = isset($setup['cancel_mode']) && $setup['cancel_mode'] === 'on';
        }
        return $out;
    }

    /**
     * 2.3.0 (layout 3.4, 9): the hours before a session that changes close,
     * as change_words() reads them (the larger of change_hours and, for a
     * cut-off N hours before, close_hours).
     */
    public static function change_hours(array $setup) {
        $hours = isset($setup['change_hours']) ? max(0, intval($setup['change_hours'])) : 24;
        $close_at = (isset($setup['close_at']) && in_array($setup['close_at'], array('before', 'start', 'end', 'day'), true)) ? $setup['close_at'] : 'day';
        if ($close_at === 'before') {
            $hours = max($hours, isset($setup['close_hours']) ? max(0, intval($setup['close_hours'])) : 0);
        }
        return $hours;
    }

    /**
     * 2.3.0 (layout 4.3): the row state of a line on a session the club
     * cancelled: club_part when the line already has a refund on it, else
     * club_committee. club_waiting, club_guests and club_no_price need
     * Credits (a later stage); until then those lines read as the committee's.
     */
    public static function club_row_state($f) {
        return (is_array($f) && isset($f['refund']) && $f['refund'] !== null) ? 'club_part' : 'club_committee';
    }

    /** 2.3.0 (layout 4.3): a club row state's words (the committee's for anything else). */
    public static function club_row_words($f) {
        return self::club_row_state($f) === 'club_part' ? self::CLUB_PART_WORDS : self::CLUB_COMMITTEE_WORDS;
    }

    /**
     * 2.3.0 (engine section 11; layout 4.2, 4.3): what a Your bookings row
     * offers. array(swap, cancel, credit, late, state, explain, deadline_ts):
     *
     * - swap: Move passes (the switch open, swap_limit above 0, 3.3 for
     *   swap); cancel: Refund now passes (3.3 and 3.6); credit: always false
     *   until Credits are built ($credit_open is read for nothing else).
     * - late: the first rule the line fails is the deadline
     *   (source_problem(..., 'cancel') === 'deadline') and the session hasn't
     *   started, while an outcome is open.
     * - state: '' or a row-state code: closed (with deadline_ts), started,
     *   line_busy, order_busy, club_committee, club_part.
     * - explain: no flag is true and the row has no state that takes the
     *   button away, while an outcome is open: the Can't make it screen says
     *   why in full (the layout names qty, ticked, stock and unsettled; the
     *   page also draws the button for the Not available cards and the other
     *   whole-screen reasons, so a member always learns why).
     *
     * With no outcome open every flag is false and state ''.
     */
    public static function line_actions($key, array $f, array $setup, $user_id, $swap_open, $cancel_open = false, $credit_open = false) {
        $out = array('swap' => false, 'cancel' => false, 'credit' => false, 'late' => false, 'state' => '', 'explain' => false, 'deadline_ts' => 0);
        $limit = isset($setup['swap_limit']) ? max(0, intval($setup['swap_limit'])) : 3;
        $move_open = $swap_open && $limit > 0;
        if (!$move_open && !$cancel_open) {
            return $out;
        }
        $base = self::source_problem($key, $f, $setup, $user_id, 'cancel');
        if ($base === 'club_cancelled') {
            $out['state'] = self::club_row_state($f);
            return $out;
        }
        if ($base === 'deadline') {
            $row = is_array($f['row']) ? $f['row'] : array();
            $start = TeamOversight_Program_Sessions::start_ts(isset($row['date']) ? (string) $row['date'] : '', isset($row['slot']) ? (string) $row['slot'] : '');
            if ($start <= 0 || $start <= time()) {
                $out['state'] = 'started';
                return $out;
            }
            $out['state'] = 'closed';
            $out['late'] = true;
            $out['deadline_ts'] = self::change_deadline_ts($setup, $row);
            return $out;
        }
        if ($base === 'going_through') {
            $out['state'] = 'line_busy';
            return $out;
        }
        // Layout 5.4: another change going through on the order stops every outcome, so the row
        // reads its words with no button (a move waits too).
        $cancel_code = $cancel_open ? self::cancel_problem($key, $f, $setup, $user_id) : null;
        // A line whose own refund failed before reads no money rule (cancel_claimed), so the order is asked here.
        if ($cancel_code === 'order_busy' || ($cancel_code === 'cancel_claimed' && self::order_going_through(intval($f['order_id'])))) {
            $out['state'] = 'order_busy';
            return $out;
        }
        $swap_code = $move_open ? self::source_problem($key, $f, $setup, $user_id, 'swap') : null;
        $out['swap'] = $swap_code === '';
        $out['cancel'] = $cancel_code === '';
        if (!$out['swap'] && !$out['cancel']) {
            $out['explain'] = true;
        }
        return $out;
    }

    /**
     * 2.2.0's row rule (array(swap, cancel, reason)), kept for the Book page
     * drawn as 2.2.0's while no Can't make it outcome is open to the account
     * (the Change switch open with swap_limit 0 is the only way a switch is
     * open then). The new layout reads line_actions().
     */
    public static function line_actions_classic($key, array $f, array $setup, $user_id, $swap_open, $cancel_open = false) {
        if (!$swap_open && !$cancel_open) {
            return array('swap' => false, 'cancel' => false, 'reason' => '');
        }
        $swap_code = $swap_open ? self::source_problem($key, $f, $setup, $user_id, 'swap') : null;
        $cancel_code = $cancel_open ? self::cancel_problem($key, $f, $setup, $user_id) : null;
        $out = array('swap' => $swap_code === '', 'cancel' => $cancel_code === '', 'reason' => '');
        if ($out['swap'] || $out['cancel']) {
            return $out;
        }
        $codes = array_values(array_filter(array($swap_code, $cancel_code), 'is_string'));
        if (in_array('deadline', $codes, true)) {
            $out['reason'] = self::CLOSED_ROW_WORDS;
        } elseif ($swap_code === 'limit') {
            $n = count($f['swaps']);
            $out['reason'] = 'Changed ' . ($n === 1 ? 'once' : $n . ' times');
        } elseif (in_array('going_through', $codes, true)) {
            $out['reason'] = self::LINE_BUSY_WORDS;
        } elseif ($cancel_code === 'order_busy') {
            $out['reason'] = self::ORDER_BUSY_ROW_WORDS;
        } else {
            $out['reason'] = $swap_open ? self::ASK_CHANGE_WORDS : self::ASK_CANCEL_WORDS;
        }
        return $out;
    }

    /**
     * 2.3.0 (layout 4.2): a row state's words ('' for none). closed reads
     * "Changes closed Sat 20 Feb, 5:00pm" from the line's deadline.
     */
    public static function row_state_words($state, $deadline_ts = 0, $f = null) {
        switch ((string) $state) {
            case 'closed':
                $ts = intval($deadline_ts);
                return $ts > 0 ? 'Changes closed ' . wp_date('D j M', $ts) . ', ' . TeamOversight_Program_Sessions::time_label(wp_date('H:i', $ts)) : self::CLOSED_ROW_WORDS;
            case 'started':
                return TeamOversight_Program_Booking::STARTED_WORDS;
            case 'line_busy':
                return self::LINE_BUSY_WORDS;
            case 'order_busy':
                return self::ORDER_BUSY_ROW_WORDS;
            case 'club_committee':
                return self::CLUB_COMMITTEE_WORDS;
            case 'club_part':
                return self::CLUB_PART_WORDS;
        }
        return '';
    }

    /**
     * 2.3.0 (layout 5.4): the words of a code that stops every outcome on
     * the Can't make it screen ('' for a code that doesn't).
     */
    public static function screen_words($code, $f = null) {
        switch ((string) $code) {
            case 'switch_off':
                return self::SWITCH_OFF_WORDS;
            case 'not_yours':
            case 'other_program':
                return self::NOT_YOURS_WORDS;
            case 'going_through':
                return self::LINE_BUSY_WORDS;
            case 'order_busy':
                return self::ORDER_BUSY_ROW_WORDS;
            case 'unsettled':
            case 'order_unsettled':
                return self::UNSETTLED_SCREEN_WORDS;
            case 'qty':
                return 'This booking is for ' . (is_array($f) ? max(2, intval($f['qty'])) : 2) . ' places. The committee changes bookings with guests: ask them.';
            case 'ticked':
            case 'stock':
            case 'no_session':
            case 'not_paid':
            case 'not_current':
                return self::NOT_HERE_WORDS;
            case 'club_cancelled':
                return self::club_row_words($f);
            case 'deadline':
                return self::problem_words('deadline');
        }
        return '';
    }

    /**
     * 2.3.0 (engine section 11; layout 5): what the Can't make it screen
     * (?cant=ITEM) draws for one line. array(
     *   code, problem: a code that stops every outcome and its words (5.4),
     *     '' when the screen draws its cards;
     *   late: past the change deadline and not started (layout 9);
     *   item_id, from, row (the session, with end), deadline_ts,
     *   paid (cents, the line's own incl. GST), line_pct (the line's tier
     *     when it was bought), credit_booked (false), credit_from (''),
     *   order_id, order_count and order_pct (the order's sessions not fully
     *     refunded, and its discount, now), order_has_credits (false),
     *   moves (the line's moves so far),
     *   outcomes: move and refund, each only while open to the account:
     *     move: open, code (no_target, last_session, limit, refunded),
     *       left (moves left now), targets (count);
     *     refund: open, code (3.6's, refused), r, button, count_now,
     *       count_after, pct, pct_after, kept_cost, order_paid
     *       (withdrawal()'s paid: what the order still holds), compare (less,
     *       same, more: r against paid), last_line.
     * ). Reads only; the figure is worked out fresh and posted back as shown.
     */
    public static function options_view($key, $item_id, $user_id) {
        $out = array('code' => '', 'problem' => '', 'late' => false, 'item_id' => intval($item_id), 'from' => 0, 'row' => null, 'deadline_ts' => 0,
            'paid' => 0, 'line_pct' => 0, 'credit_booked' => false, 'credit_from' => '', 'order_id' => 0, 'order_count' => 0, 'order_pct' => 0,
            'order_has_credits' => false, 'moves' => 0, 'outcomes' => array());
        $key = (string) $key;
        $user_id = intval($user_id);
        $stop = function ($code, $words = null) use (&$out) {
            $out['code'] = (string) $code;
            $out['problem'] = $words !== null ? (string) $words : self::screen_words($code);
            return $out;
        };
        $open = self::open_outcomes($key, $user_id);
        if (!$open['move'] && !$open['refund']) {
            return $stop('switch_off');
        }
        $setup = TeamOversight_Program_Setup::get($key);
        $f = self::line_facts($item_id);
        if (!is_array($f) || intval($f['customer']) !== $user_id) {
            return $stop('not_yours');
        }
        if (is_array($f['row'])) {
            $row = $f['row'];
            $row['end'] = TeamOversight_Program_Sessions::session_end($row);
            $out['row'] = $row;
            $out['from'] = intval($f['variation_id']);
            $out['deadline_ts'] = self::change_deadline_ts($setup, $row);
        }
        // 2.3.0 check: a cancel claimed before stops the screen while it is going through, went
        // through, or is unknown and not yet handled (the committee has it). A failed row (no money
        // moved, the booking stands) or an unknown one the committee has handled never blocks a move
        // (rule 9), so the screen carries on: Move as usual, Refund now Not available with
        // CLAIMED_BEFORE_WORDS.
        $existing = self::cancel_row_of($f);
        $claimed_before = false;
        if (is_array($existing) && !in_array((string) $existing['state'], array('refused', 'busy'), true)) {
            if (in_array((string) $existing['state'], array('claimed', 'refunding', 'done', 'unrecorded'), true)
                || ((string) $existing['state'] === 'unknown' && self::is_open($existing))) {
                return $stop('cancel_claimed', self::existing_cancel_answer($existing)['message']);
            }
            $claimed_before = true;
        }
        $base = self::source_problem($key, $f, $setup, $user_id, 'cancel');
        if ($base === 'deadline' && is_array($out['row'])) {
            $start = TeamOversight_Program_Sessions::start_ts((string) $out['row']['date'], (string) $out['row']['slot']);
            if ($start > time()) {
                $out['late'] = true;
                return $out;
            }
        }
        if ($base !== '') {
            return $stop($base, self::screen_words($base, $f));
        }
        $money = $open['refund'] && !$claimed_before ? self::cancel_money($key, $f) : null;
        // Another change going through on the order stops every outcome (layout 5.4). Another
        // line's refund left with the committee (order_unsettled) stops Refund now only: a move
        // touches no money, and swap_line() takes it (2.3.0 check, as 2.2.0 did).
        if ((is_array($money) && $money['code'] === 'order_busy') || ($claimed_before && self::order_going_through(intval($f['order_id'])))) {
            return $stop('order_busy');
        }
        if ($open['refund'] && $claimed_before) {
            $money = array('code' => 'cancel_claimed', 'r' => 0, 'w' => null, 'paid' => 0);
        }
        $item = $f['item'];
        $order = $f['order'];
        $out['paid'] = self::cents((float) $item->get_total() + (float) $item->get_total_tax());
        $out['line_pct'] = max(0, intval($item->get_meta(TeamOversight_Program_Booking::META_PCT, true)));
        $out['order_id'] = intval($f['order_id']);
        $out['moves'] = count($f['swaps']);
        $now = TeamOversight_Program_Booking::withdrawal($order, $key, array());
        $out['order_count'] = intval($now['kept_count']);
        $out['order_pct'] = intval($now['pct']);
        if ($open['move']) {
            $limit = isset($setup['swap_limit']) ? max(0, intval($setup['swap_limit'])) : 3;
            $code = self::source_problem($key, $f, $setup, $user_id, 'swap');
            $targets = $code === '' ? self::swap_targets($key, $f, $setup, $user_id) : array();
            if ($code === '' && empty($targets)) {
                $code = self::other_session_ahead($f) ? 'no_target' : 'last_session';
            }
            $out['outcomes']['move'] = array('open' => $code === '', 'code' => $code, 'left' => max(0, $limit - $out['moves']), 'targets' => count($targets));
        }
        if ($open['refund']) {
            $w = is_array($money['w']) ? $money['w'] : array('kept_count' => 0, 'pct' => 0, 'kept_cost' => 0, 'paid' => 0);
            $r = intval($money['r']);
            $compare = $r === $out['paid'] ? 'same' : ($r > $out['paid'] ? 'more' : 'less');
            $out['outcomes']['refund'] = array(
                'open' => $money['code'] === '',
                'code' => (string) $money['code'],
                'r' => $money['code'] === '' ? $r : 0,
                // Stage 1: no Keep a credit, so a $0.00 refund keeps its button (Cancel with no refund).
                'button' => $money['code'] === '',
                'count_now' => intval($now['kept_count']),
                'count_after' => intval($w['kept_count']),
                'pct' => intval($now['pct']),
                'pct_after' => intval($w['pct']),
                'kept_cost' => intval($w['kept_cost']),
                'order_paid' => intval($w['paid']),
                'compare' => $compare,
                'last_line' => intval($w['kept_count']) === 0,
                // Not available words of their own ('' = problem_words() of the code).
                'words' => $claimed_before ? self::CLAIMED_BEFORE_WORDS : '',
            );
        }
        return $out;
    }

    /**
     * Layout 5.3: whether the line's product has another dated session
     * (not the line's own, not in the Bin, not cancelled) from today on, so
     * an empty target list reads "no other Sunday can take it" rather than
     * "the last Sunday of the season".
     */
    private static function other_session_ahead(array $f) {
        $today = current_time('Y-m-d');
        foreach ($f['kids'] as $vid => $row) {
            if (intval($vid) === intval($f['variation_id']) || (string) $row['date'] === '' || $row['date'] < $today
                || $row['status'] === 'trash' || $row['state'] === 'cancelled') {
                continue;
            }
            return true;
        }
        return false;
    }

    /**
     * A refusal code in the member's words (the post's notice, the Change
     * and Cancel views). $action 'cancel' words the fallback as Ask the
     * committee to cancel this one, and the money rules' codes (3.6) with
     * their reason first.
     */
    public static function problem_words($code, array $setup = array(), $count = 0, $action = 'swap', $f = null) {
        if ((string) $code === 'club_cancelled') {
            // 2.3.0 (layout 4.3, 5.4): the line's own Your bookings row words.
            return self::club_row_words($f);
        }
        if ($action === 'cancel') {
            $money = self::money_words((string) $code);
            if ($money !== '') {
                return $money;
            }
        }
        switch ((string) $code) {
            case 'switch_off':
                return self::SWITCH_OFF_WORDS;
            case 'not_yours':
                return self::NOT_YOURS_WORDS;
            case 'stale_from':
                return self::STALE_WORDS;
            case 'other_program':
                return 'That booking isn\'t for this program.';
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
        return ($action === 'cancel' ? self::ASK_CANCEL_WORDS : self::ASK_CHANGE_WORDS) . '.';
    }

    /**
     * Spec 4.2: what the Change view draws for one line. array(problem
     * (words, '' when the view can draw), from, row (the line's session,
     * with end), targets (swap_targets()), left (changes left after this
     * one), deadline_words).
     */
    public static function swap_view($key, $item_id, $user_id) {
        $out = array('problem' => '', 'item_id' => intval($item_id), 'from' => 0, 'row' => null, 'targets' => array(), 'left' => 0, 'deadline_words' => '', 'paid' => 0, 'moves' => 0);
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
            $out['problem'] = self::problem_words($code, $setup, is_array($f) ? count($f['swaps']) : 0, 'swap', $f);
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
        // 2.3.0 (layout 5.5): what the line paid incl. GST, and its moves so far.
        $out['paid'] = self::cents((float) $f['item']->get_total() + (float) $f['item']->get_total_tax());
        $out['moves'] = count($f['swaps']);
        return $out;
    }

    /**
     * Spec 4.1: the My calendar page's lines, one per program where the
     * account has a paid session from today on and at least one outcome is
     * open to it (open_outcomes()): array(program, name, what ('cant'), url,
     * text), text since 2.3.0 (layout 6.2) "Mixed Development: can't make a
     * session? Press Can't make it on its Book page." None for a program
     * whose Book page isn't published.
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
            // 2.3.0 (layout 3.4, 6.2): while an outcome is open (swap_limit 0: Move isn't).
            $open = self::open_outcomes($key, $uid);
            if (!$open['move'] && !$open['refund']) {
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
            $name = self::program_name($key);
            $out[] = array('program' => $key, 'name' => $name, 'what' => 'cant', 'url' => $url,
                'text' => $name . ': ' . self::CALENDAR_LINE_WORDS . ' Book page.');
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
            return self::answer(false, '', $code, self::problem_words($code, $setup, count($f['swaps']), 'swap', $f));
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
            return self::answer(false, 'refused', $code, self::problem_words($code, $setup, is_array($f) ? count($f['swaps']) : 0, 'swap', $f), $change_id);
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
        // 2.3.2: the line's year (named with it at checkout) is put back, or
        // removed when it had none, with the session metas.
        if (class_exists('TeamOversight_Line_Year')) {
            $snap['session'][TeamOversight_Line_Year::META] = (string) $item->get_meta(TeamOversight_Line_Year::META, true);
        }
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
            // 2.3.2: a line named with its year at checkout follows the new
            // session's year (set_product() just gave it the plain name); a
            // line without one keeps the plain name, as before.
            if (class_exists('TeamOversight_Line_Year')) {
                TeamOversight_Line_Year::follow_session($item, (string) $to_row['date']);
            }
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
     * the analytics row moved at shutdown, the Booking changed email's
     * outbox row (spec 4.11, when the program's email is on), one
     * program_changes line and the grant check. Nothing here undoes the
     * change.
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
        self::queue_changed_mail($change_id);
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
        if (isset($data['square_refund_id']) && is_string($data['square_refund_id'])) {
            // 2.3.1: Square's refund ids are long (73 characters on live); the column holds SQ_ID_MAX.
            $data['square_refund_id'] = substr($data['square_refund_id'], 0, self::SQ_ID_MAX);
        }
        $done = $wpdb->update(self::table(), $data, array('id' => intval($change_id), 'state' => (string) $expect));
        if ($done === false) {
            // 2.3.1: wpdb refuses a whole write it can't store (a value too long for its column) and says
            // nothing; 2.2.0's Square refund ids left a refunded cancel at refunding that way. Say so, at most
            // once an hour per change, since the five-minute check tries the same write again.
            self::write_failed($change_id, $expect, $state, (string) $wpdb->last_error);
        }
        return intval($done);
    }

    /** 2.3.1: one alert an hour per change whose state write the database refused. */
    private static function write_failed($change_id, $expect, $state, $error) {
        $key = self::WRITE_FAILED_PREFIX . intval($change_id);
        if (get_transient($key)) {
            return;
        }
        set_transient($key, 1, HOUR_IN_SECONDS);
        $row = self::row($change_id);
        self::alert(is_array($row) ? $row : array('id' => intval($change_id)), 'the site couldn\'t save this change moving from ' . $expect . ' to ' . $state
            . ' (' . self::short_message($error !== '' ? $error : 'the database refused the write') . '). Tell whoever looks after the site');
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
            'back' => in_array((string) $code, self::VIEW_CODES, true) ? 'view' : (in_array((string) $code, self::CANCEL_VIEW_CODES, true) ? 'cant' : 'list'),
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
    // Cancel (stage 3): the money helpers (spec 3.6, 3.7, 4.8 F, 5.1, 5.3)
    // ------------------------------------------------------------------

    /**
     * Spec 3.7: R cents split over the line's own totals. T = get_total()
     * in cents (ex GST), X_r = each rate's tax in cents; g_r = round(R * X_r
     * / (T + sum X)), refund_total = R - sum g_r. The parts add up to R
     * exactly; a line that paid nothing gives all of R as refund_total and
     * every rate 0. $item: an order line, or array(total => cents, taxes =>
     * rate => cents) for the tests. Returns array(total, taxes), in cents.
     */
    public static function gst_split($item, $cents) {
        $cents = max(0, intval($cents));
        $total = 0;
        $taxes = array();
        if ($item instanceof WC_Order_Item_Product) {
            $total = self::cents($item->get_total());
            $t = $item->get_taxes();
            foreach ((isset($t['total']) && is_array($t['total'])) ? $t['total'] : array() as $rate => $amount) {
                $taxes[$rate] = is_numeric($amount) ? self::cents($amount) : 0;
            }
        } elseif (is_array($item)) {
            $total = isset($item['total']) ? intval($item['total']) : 0;
            foreach ((isset($item['taxes']) && is_array($item['taxes'])) ? $item['taxes'] : array() as $rate => $amount) {
                $taxes[$rate] = intval($amount);
            }
        }
        $sum = $total + array_sum($taxes);
        $out = array('total' => $cents, 'taxes' => array());
        foreach ($taxes as $rate => $x) {
            $g = $sum > 0 ? (int) round($cents * $x / $sum) : 0;
            $out['taxes'][$rate] = $g;
            $out['total'] -= $g;
        }
        return $out;
    }

    /**
     * Spec 5.1: Square's or WooCommerce's refusal message as `failed`
     * (Square moved no money) or `unknown`. Run only after a fresh read
     * found that nothing moved.
     */
    public static function classify_refund_error($message) {
        $m = trim((string) $message);
        if (preg_match('/Refund Failed: \[([A-Z][A-Z0-9_]*)\]/', $m, $hit)) {
            return in_array($hit[1], self::SERVER_ERROR_CODES, true) ? 'unknown' : 'failed';
        }
        if (strpos($m, 'Refund Failed: REJECTED - ') !== false || strpos($m, 'Refund Failed: FAILED - ') !== false) {
            return 'failed';
        }
        foreach (array('Refunds must be made within ', 'Could not find original transaction tender') as $start) {
            if (strpos($m, $start) === 0) {
                return 'failed';
            }
        }
        if (in_array($m, array('The payment gateway for this order does not exist.', 'The payment gateway for this order does not support automatic refunds.'), true)) {
            return 'failed';
        }
        return 'unknown';
    }

    /**
     * Spec 4.8 F: what the cancel's re-read compares with: the counts of
     * the order's Square refund ids (sq) and refund amounts (sa), and the
     * line's _reduced_stock (rs) and _restock_refunded_items (rri).
     */
    public static function square_snapshot($order, $item) {
        $out = array('sq' => 0, 'sa' => 0, 'rs' => 0, 'rri' => 0);
        if ($order instanceof WC_Order) {
            $out['sq'] = count(self::square_values($order, 'refund_trans_id'));
            $out['sa'] = count(self::square_values($order, 'refund_amount'));
        }
        if ($item instanceof WC_Order_Item_Product) {
            $out['rs'] = intval($item->get_meta('_reduced_stock', true));
            $out['rri'] = intval($item->get_meta('_restock_refunded_items', true));
        }
        return $out;
    }

    /** A row's snap read back (array of sq, sa, rs, rri), or null when it can't be. */
    public static function read_snap($text) {
        $data = (is_string($text) && $text !== '') ? json_decode($text, true) : null;
        if (!is_array($data) || !isset($data['sq'], $data['sa'], $data['rs'], $data['rri'])) {
            return null;
        }
        return array('sq' => intval($data['sq']), 'sa' => intval($data['sa']), 'rs' => intval($data['rs']), 'rri' => intval($data['rri']));
    }

    /** The values of one of Square's order metas (SQ_META + $name), in meta id order. */
    private static function square_values($order, $name) {
        $metas = array();
        foreach ((array) $order->get_meta(self::SQ_META . $name, false) as $meta) {
            $data = (is_object($meta) && method_exists($meta, 'get_data')) ? $meta->get_data() : null;
            if (is_array($data) && array_key_exists('value', $data)) {
                $metas[] = array(isset($data['id']) ? intval($data['id']) : 0, is_scalar($data['value']) ? (string) $data['value'] : '');
            }
        }
        usort($metas, function ($a, $b) {
            return $a[0] - $b[0];
        });
        return array_map(function ($m) {
            return $m[1];
        }, $metas);
    }

    /**
     * Spec 5.3: the Square refunds added to the order since $snap, paired:
     * the order's refund ids and refund amounts in meta id order, the ones
     * beyond the snap's counts, the k-th new id with the k-th new amount
     * (Square adds both in one call). array(id, cents (null when unpaired)).
     */
    public static function new_square_refunds($order, array $snap) {
        if (!($order instanceof WC_Order)) {
            return array();
        }
        $ids = array_slice(self::square_values($order, 'refund_trans_id'), max(0, intval(isset($snap['sq']) ? $snap['sq'] : 0)));
        $amounts = array_slice(self::square_values($order, 'refund_amount'), max(0, intval(isset($snap['sa']) ? $snap['sa'] : 0)));
        $out = array();
        foreach (array_values($ids) as $k => $id) {
            $out[] = array('id' => $id, 'cents' => (isset($amounts[$k]) && is_numeric($amounts[$k])) ? self::cents($amounts[$k]) : null);
        }
        return $out;
    }

    /** Every cancel row of these lines (item id => the line's newest cancel row), one query. */
    private static function cancel_rows(array $item_ids) {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $item_ids), function ($id) {
            return $id > 0;
        })));
        $out = array();
        if (empty($ids) || !self::table_exists()) {
            return $out;
        }
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', $chunk);
            foreach ((array) $wpdb->get_results('SELECT * FROM ' . self::table() . " WHERE kind = 'cancel' AND order_item_id IN ({$in}) ORDER BY id", ARRAY_A) as $row) {
                $out[intval($row['order_item_id'])] = $row;
            }
        }
        return $out;
    }

    /**
     * Spec 4.5 and 4.23: the lines a member cancelled (a cancel row that
     * went_through(), handled or not): item id => the row. One query. Undo
     * cancel and the club-cancel top-up read this.
     */
    public static function member_cancelled_items(array $item_ids) {
        $out = array();
        foreach (self::cancel_rows($item_ids) as $item_id => $row) {
            if (self::went_through($row)) {
                $out[$item_id] = $row;
            }
        }
        return $out;
    }

    /**
     * Spec 6: the lines Square may already have refunded for a member's
     * cancel (an `unrecorded` or `unknown` cancel row not yet handled):
     * item id => the row. One query. The To refund list marks them.
     */
    public static function unsettled_square_items(array $item_ids) {
        $out = array();
        foreach (self::cancel_rows($item_ids) as $item_id => $row) {
            if (in_array((string) $row['state'], array('unrecorded', 'unknown'), true) && self::is_open($row)) {
                $out[$item_id] = $row;
            }
        }
        return $out;
    }

    /** Whether a row's outcome isn't handled yet (handled_ts NULL). */
    private static function is_open(array $row) {
        return !isset($row['handled_ts']) || $row['handled_ts'] === null || $row['handled_ts'] === '';
    }

    /**
     * Spec 3.3 then 3.6 for a cancel: the first rule the line fails, as a
     * code, or '' when the member can cancel it here. $own: this request's
     * own claim.
     */
    public static function cancel_problem($key, $f, array $setup, $user_id, $own = 0, $now = null) {
        $code = self::source_problem($key, $f, $setup, $user_id, 'cancel', $own, $now);
        if ($code !== '') {
            return $code;
        }
        // A cancel is claimed once per line: a row that isn't refused or busy is never taken over.
        $existing = self::cancel_row_of($f);
        if (is_array($existing) && intval($existing['id']) !== intval($own) && !in_array((string) $existing['state'], array('refused', 'busy'), true)) {
            return 'cancel_claimed';
        }
        $money = self::cancel_money($key, $f, $own);
        return $money['code'];
    }

    /**
     * Spec 3.6 and 3.7: the money rules of a cancel and its figure, for a
     * line that passed 3.3. Returns array(code ('' when every rule holds),
     * r (the refund in cents: withdrawal()'s, never above what is left on
     * the order), w (withdrawal() of this line), paid (what the line paid
     * incl. GST, cents)). $f: read_lines()' facts (fresh inside the lock).
     */
    public static function cancel_money($key, array $f, $own = 0) {
        $out = array('code' => '', 'r' => 0, 'w' => null, 'paid' => 0);
        $order = $f['order'];
        $item = $f['item'];
        $key = (string) $key;
        $item_id = intval($f['item_id']);
        if (!($order instanceof WC_Order) || !($item instanceof WC_Order_Item_Product)) {
            $out['code'] = 'not_yours';
            return $out;
        }
        $out['paid'] = self::cents((float) $item->get_total() + (float) $item->get_total_tax());
        $fail = function ($code) use (&$out) {
            $out['code'] = $code;
            return $out;
        };
        // 13. The email and refund gate: a staging copy never calls Square.
        if (!class_exists('TeamOversight_Offers') || !TeamOversight_Offers::emails_live()) {
            return $fail('gate_closed');
        }
        // 12. No other row on the order unsettled (claimed or refunding first: its own words).
        $rows = self::rows_for_order(intval($f['order_id']));
        foreach ($rows as $r) {
            if (intval($own) > 0 && intval($r['id']) === intval($own)) {
                continue;
            }
            if ($r['state'] === 'claimed' || $r['state'] === 'refunding') {
                return $fail('order_busy');
            }
        }
        foreach ($rows as $r) {
            if (intval($own) > 0 && intval($r['id']) === intval($own)) {
                continue;
            }
            if (in_array($r['state'], array('failed', 'unknown', 'unrecorded'), true) && self::is_open($r)) {
                return $fail('order_unsettled');
            }
        }
        // 1 to 5. A captured, full card payment through Square, with its tender and young enough to refund.
        if ((string) $order->get_payment_method() !== self::SQUARE_GATEWAY) {
            return $fail('not_square');
        }
        if ((string) $order->get_meta(self::SQ_META . 'charge_captured', true) !== 'yes') {
            return $fail('not_captured');
        }
        if ((string) $order->get_meta(self::SQ_META . 'charge_type', true) === 'partial') {
            return $fail('partial_charge');
        }
        if (trim((string) $order->get_meta(self::SQ_META . 'authorization_code', true)) === '') {
            return $fail('no_tender');
        }
        $version = trim((string) $order->get_meta(self::SQ_META . 'square_version', true));
        if ($version === '' || version_compare($version, '2.2', '<')) {
            return $fail('payment_age');
        }
        $trans = trim((string) $order->get_meta(self::SQ_META . 'trans_date', true));
        $trans_ts = $trans !== '' ? strtotime($trans) : false;
        $limit_ts = $trans_ts ? strtotime('+' . self::MEMBER_REFUND_MAX_DAYS . ' days', $trans_ts) : false;
        if (!$limit_ts || current_time('timestamp') >= $limit_ts) {
            return $fail('payment_age');
        }
        // 6. Fewer than 15 refunds through the card on the order.
        $through_card = 0;
        foreach ($order->get_refunds() as $refund) {
            if ($refund instanceof WC_Order_Refund && $refund->get_refunded_payment()) {
                $through_card++;
            }
        }
        if ($through_card >= self::MEMBER_REFUND_CAP) {
            return $fail('refund_cap');
        }
        // 7. The line's full price known, and no refund on it.
        if ($f['full_cents'] === null) {
            return $fail('no_full_price');
        }
        if (TeamOversight_Programs::refund_state(max(1, intval($f['qty'])), $out['paid'] / 100, $f['refund']) !== 'none') {
            return $fail('line_refunded');
        }
        // 8. The order keeps the program's tiers.
        $tiers = $order->get_meta(TeamOversight_Program_Booking::ORDER_TIERS_META, true);
        if (!is_array($tiers) || !isset($tiers[$key]) || !is_array($tiers[$key])) {
            return $fail('no_tiers');
        }
        // 9. No refund tied to no line, and no coupon.
        $w = TeamOversight_Program_Booking::withdrawal($order, $key, array($item_id));
        $out['w'] = $w;
        if (intval($w['unlinked']) !== 0) {
            return $fail('unlinked');
        }
        if (intval($w['coupons']) !== 0) {
            return $fail('coupon');
        }
        // 10 and 11: the order's other lines.
        $others = array();
        foreach ($order->get_items() as $other_id => $other) {
            if ($other instanceof WC_Order_Item_Product && intval($other_id) !== $item_id) {
                $others[intval($other_id)] = $other;
            }
        }
        $other_refunds = TeamOversight_Programs::refunds_for_items(array_keys($others));
        $kept_any = false;
        foreach ($others as $other_id => $other) {
            $other_paid = (float) $other->get_total() + (float) $other->get_total_tax();
            $state = TeamOversight_Programs::refund_state(max(1, intval($other->get_quantity())), $other_paid, isset($other_refunds[$other_id]) ? $other_refunds[$other_id] : null);
            if ($state === 'full') {
                continue;
            }
            $kept_any = true;
            $entry = TeamOversight_Program_Sessions::program_of_product(intval($other->get_product_id()));
            if ($entry !== null && (string) $entry['key'] === $key && $entry['kind'] === 'dated'
                && (string) get_post_meta(intval($other->get_variation_id()), TeamOversight_Program_Sessions::META_STATE, true) === 'cancelled') {
                return $fail('other_club_cancelled');
            }
        }
        $remaining = self::cents($order->get_remaining_refund_amount());
        $out['r'] = min(max(0, intval($w['refund'])), max(0, $remaining));
        if ($kept_any && $remaining - $out['r'] <= 0) {
            return $fail('last_money');
        }
        return $out;
    }

    /** Spec 3.6: a money rule's reason for the member, then where to go (the Cancel view and the post's notice); '' for any other code. */
    private static function money_words($code) {
        $ask = ' ' . self::ASK_CANCEL_WORDS . '.';
        switch ((string) $code) {
            case 'gate_closed':
                return 'Refunds can\'t be made from this site right now.' . $ask;
            case 'order_busy':
                return self::ORDER_BUSY_ROW_WORDS;
            case 'order_unsettled':
                return 'Another change on this order is with the committee.' . $ask;
            case 'not_square':
            case 'not_captured':
            case 'partial_charge':
            case 'no_tender':
                return 'The payment for this order can\'t be refunded from here.' . $ask;
            case 'payment_age':
                return 'The payment for this order is too old to refund from here.' . $ask;
            case 'refund_cap':
                return 'This order has had too many refunds to refund from here.' . $ask;
            case 'no_full_price':
            case 'no_tiers':
            case 'unlinked':
                return 'The refund for this order can\'t be worked out here.' . $ask;
            case 'coupon':
                return 'This order used a coupon or credit, so its refund can\'t be worked out here.' . $ask;
            case 'line_refunded':
                return 'This booking already has a refund on it.' . $ask;
            case 'other_club_cancelled':
                return 'The club cancelled another session on this order and it hasn\'t been refunded yet.' . $ask;
            case 'last_money':
                return 'This refund would use up what is left on the order while you keep other sessions on it.' . $ask;
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Cancel (stage 3): the view and the writer (spec 4.3, 4.5, 4.8)
    // ------------------------------------------------------------------

    /**
     * Spec 4.3: what the Cancel view draws for one line. array(problem
     * (words, '' when the view can draw), item_id, from, row (the session,
     * with end), order_id, r, paid, kept (sessions kept on the order), pct
     * (the order's discount now), pct_after, offer_change (decision 2: the
     * Change link), deadline_words). The figure is worked out fresh here and
     * posted back as `shown`.
     */
    public static function cancel_view($key, $item_id, $user_id) {
        $out = array('problem' => '', 'item_id' => intval($item_id), 'from' => 0, 'row' => null, 'order_id' => 0, 'r' => 0, 'paid' => 0,
            'kept' => 0, 'pct' => 0, 'pct_after' => 0, 'offer_change' => false, 'deadline_words' => '');
        $key = (string) $key;
        $user_id = intval($user_id);
        if (!self::table_exists() || !self::open_to($key, 'cancel', $user_id) || !TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key)) {
            $out['problem'] = self::SWITCH_OFF_WORDS;
            return $out;
        }
        $setup = TeamOversight_Program_Setup::get($key);
        $f = self::line_facts($item_id);
        $existing = is_array($f) && intval($f['customer']) === $user_id ? self::cancel_row_of($f) : null;
        if (is_array($existing) && !in_array((string) $existing['state'], array('refused', 'busy'), true)) {
            $out['problem'] = self::existing_cancel_answer($existing)['message'];
            return $out;
        }
        $code = self::source_problem($key, $f, $setup, $user_id, 'cancel');
        $money = null;
        if ($code === '') {
            $money = self::cancel_money($key, $f);
            $code = $money['code'];
        }
        if ($code !== '') {
            $out['problem'] = self::problem_words($code, $setup, is_array($f) ? count($f['swaps']) : 0, 'cancel', $f);
            return $out;
        }
        $row = $f['row'];
        $row['end'] = TeamOversight_Program_Sessions::session_end($row);
        $now = TeamOversight_Program_Booking::withdrawal($f['order'], $key, array());
        $out['from'] = intval($f['variation_id']);
        $out['row'] = $row;
        $out['order_id'] = intval($f['order_id']);
        $out['r'] = intval($money['r']);
        $out['paid'] = intval($money['paid']);
        $out['kept'] = intval($money['w']['kept_count']);
        $out['pct'] = intval($now['pct']);
        $out['pct_after'] = intval($money['w']['pct']);
        $out['deadline_words'] = TeamOversight_Program_Sessions::change_words($setup);
        // Decision 2: offer Change when it is open, the line can move, a session can take it, and the cancel returns less than it paid.
        if ($out['r'] < $out['paid'] && self::open_to($key, 'swap', $user_id) && self::source_problem($key, $f, $setup, $user_id, 'swap') === ''
            && !empty(self::swap_targets($key, $f, $setup, $user_id))) {
            $out['offer_change'] = true;
        }
        return $out;
    }

    /** 2.3.0 check: whether a change on the order is going through (a claimed or refunding row, cancel_money()'s rule 12 first half). */
    private static function order_going_through($order_id) {
        foreach (self::rows_for_order(intval($order_id)) as $r) {
            if ($r['state'] === 'claimed' || $r['state'] === 'refunding') {
                return true;
            }
        }
        return false;
    }

    /** The line's cancel row (claim key cancel|ITEM) from its read_lines() facts, or null. */
    private static function cancel_row_of($f) {
        if (!is_array($f) || empty($f['journal'])) {
            return null;
        }
        foreach ($f['journal'] as $j) {
            if ((string) $j['claim_key'] === 'cancel|' . intval($f['item_id'])) {
                return $j;
            }
        }
        return null;
    }

    /** Spec 4.5: the answer when the line's cancel was claimed before (a double click, a second tab, a refresh). */
    private static function existing_cancel_answer(array $row) {
        $id = intval($row['id']);
        switch ((string) $row['state']) {
            case 'claimed':
            case 'refunding':
                return self::answer(false, (string) $row['state'], 'claimed', self::CLAIMED_WORDS, $id);
            case 'done':
                return self::answer(true, 'done', 'done', self::cancel_done_words((string) $row['from_date'], intval($row['amount_cents'])), $id);
            case 'unrecorded':
                // A $0.00 cancel can be unrecorded too (its place went back): no refund to speak of.
                return self::answer(true, 'unrecorded', 'unrecorded', intval($row['amount_cents']) > 0 ? self::REFUND_FINISHING_WORDS : self::FINISHING_WORDS, $id);
        }
        return self::answer(false, (string) $row['state'], 'unsettled', self::is_open($row) ? self::COMMITTEE_HAS_WORDS : self::ASK_COMMITTEE_WORDS, $id);
    }

    /** Spec 4.8 H: "Cancelled: Sun 24 Jan 2027. $8.00 is going back to the card you paid with. It can take a few days to show." */
    private static function cancel_done_words($date, $cents) {
        $head = 'Cancelled: ' . self::date_words($date) . '.';
        if (intval($cents) <= 0) {
            // 2.3.0 (layout 10): no longer "There's no refund, as the Book page showed."
            return 'Cancelled: ' . self::date_words($date) . ', with no refund.';
        }
        return $head . ' ' . self::money(intval($cents)) . ' is going back to the card you paid with. It can take a few days to show.';
    }

    /** Spec 4.8 J: the unrecorded notice. */
    private static function cancel_unrecorded_words($date, $cents) {
        $head = 'Cancelled: ' . self::date_words($date) . '.';
        if (intval($cents) <= 0) {
            return 'Cancelled: ' . self::date_words($date) . ', with no refund. The site couldn\'t finish recording it, so the committee has been told.';
        }
        return $head . ' ' . self::money(intval($cents)) . ' is going back to the card you paid with. The site couldn\'t finish recording it, so the committee has been told and will finish it.';
    }

    /** Cents as "$8.00". */
    private static function money($cents) {
        return '$' . number_format(intval($cents) / 100, 2);
    }

    /**
     * Spec 4.8: cancel one booked line for the account whose booking it is,
     * refunding the card by the withdrawal rule. Returns swap_line()'s
     * shape (ok, state, code, message, change_id, back: 'view' when the
     * figure changed, so the Cancel view draws the new one).
     *
     * A: the account, the program, bookable, selling and the switch; the
     * line's cancel claimed before answers from its row; a line no longer
     * on `from` is refused with no row; then 3.3 and 3.6. B: the claim
     * (cancel|ITEM; a refused or busy row is taken over, every per-attempt
     * column rewritten). C: the order lock. D to J in cancel_locked().
     * After the lock: after_cancel() for a cancel that went through.
     */
    public static function cancel_line($key, $item_id, $from, $shown_cents, $user_id, $actor = 'member') {
        $key = (string) $key;
        $item_id = intval($item_id);
        $from = intval($from);
        $shown_cents = intval($shown_cents);
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return self::answer(false, '', 'login', 'Log in to cancel a booking.');
        }
        if ($key === '' || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))) {
            return self::answer(false, '', 'program', 'That program isn\'t on sale.');
        }
        if (!self::table_exists() || !self::open_to($key, 'cancel', $user_id)
            || !TeamOversight_Program_Booking::bookable($key) || !TeamOversight_Program_Sessions::selling($key)) {
            return self::answer(false, '', 'switch_off', self::SWITCH_OFF_WORDS);
        }
        $setup = TeamOversight_Program_Setup::get($key);

        // A. On the normal reads.
        $f = self::line_facts($item_id);
        if (!is_array($f) || intval($f['customer']) !== $user_id) {
            return self::answer(false, '', 'not_yours', self::NOT_YOURS_WORDS);
        }
        $existing = self::cancel_row_of($f);
        if (is_array($existing) && !in_array((string) $existing['state'], array('refused', 'busy'), true)) {
            return self::existing_cancel_answer($existing);
        }
        if (intval($f['variation_id']) !== $from) {
            return self::answer(false, '', 'stale_from', self::STALE_WORDS);
        }
        $code = self::cancel_problem($key, $f, $setup, $user_id);
        if ($code !== '') {
            return self::answer(false, '', $code, self::problem_words($code, $setup, count($f['swaps']), 'cancel', $f));
        }
        self::fault('checked', 0);

        // B. The claim.
        $row = $f['row'];
        list($change_id, $existing) = self::claim_cancel('cancel|' . $item_id, array(
            'program' => $key,
            'order_id' => intval($f['order_id']),
            'order_item_id' => $item_id,
            'user_id' => $user_id,
            'from_variation' => $from,
            'from_date' => (string) $row['date'],
            'from_slot' => (string) $row['slot'],
            'shown_cents' => $shown_cents,
        ));
        if ($change_id <= 0) {
            return is_array($existing) ? self::existing_cancel_answer($existing) : self::answer(false, '', 'claim', self::UNDONE_WORDS);
        }

        // C. The order lock.
        $order_id = intval($f['order_id']);
        if (!self::order_lock($order_id, self::LOCK_WAIT_MEMBER)) {
            self::set_state($change_id, 'claimed', 'busy', array('reason' => 'order_lock'));
            return self::answer(false, 'busy', 'order_lock', self::ORDER_LOCK_WORDS, $change_id);
        }
        $result = null;
        try {
            $result = self::cancel_locked($key, $item_id, $from, $shown_cents, $user_id, $change_id, $setup);
        } finally {
            // I. The order lock given back.
            self::order_unlock($order_id);
        }
        if (is_array($result) && in_array($result['state'], array('done', 'unrecorded'), true)) {
            self::after_cancel($change_id, $result['state'] === 'done');
        }
        return $result;
    }

    /**
     * Spec 4.8 D to H, the order lock held: everything read again, fresh;
     * the line on `from` and every rule of 3.3 and 3.6 again (rule 12
     * counting every row on the order but this one); E the figure against
     * `shown`; F the row `refunding` with its amount and snap; G the refund
     * through wc_create_refund(), marked by the guard; H the outcome
     * (cancel_outcome() for anything but a refund record).
     */
    private static function cancel_locked($key, $item_id, $from, $shown, $user_id, $change_id, array $setup) {
        $refuse = function ($code, $message) use ($change_id) {
            self::set_state($change_id, 'claimed', 'refused', array('reason' => $code));
            $row = self::row($change_id);
            if (is_array($row)) {
                self::log_row(self::LOG_TYPE, $row, 'cancel refused: ' . $code);
            }
            return self::answer(false, 'refused', $code, $message, $change_id);
        };
        // D. Fresh.
        $f = self::line_facts($item_id, true);
        if (!is_array($f) || intval($f['customer']) !== intval($user_id)) {
            return $refuse('not_yours', self::NOT_YOURS_WORDS);
        }
        if (intval($f['variation_id']) !== intval($from)) {
            return $refuse('stale_from', self::STALE_WORDS);
        }
        $code = self::source_problem($key, $f, $setup, $user_id, 'cancel', $change_id);
        $money = null;
        if ($code === '') {
            $money = self::cancel_money($key, $f, $change_id);
            $code = $money['code'];
        }
        if ($code !== '') {
            return $refuse($code, self::problem_words($code, $setup, count($f['swaps']), 'cancel', $f));
        }
        // E. The amount against what the view showed.
        $r = intval($money['r']);
        if ($r !== intval($shown)) {
            return $refuse('amount_changed', 'The refund for this booking changed since the page was drawn: it\'s now ' . self::money($r) . '. Check it and choose again.');
        }
        // F. Refunding, with the amount and the snap; then the request runs to the end.
        $order_id = intval($f['order_id']);
        $order = $f['order'];
        $item = $f['item'];
        $snap = self::square_snapshot($order, $item);
        if (self::set_state($change_id, 'claimed', 'refunding', array('amount_cents' => $r, 'step' => 'calling', 'snap' => wp_json_encode($snap))) !== 1) {
            return self::answer(false, 'claimed', 'claimed', self::CLAIMED_WORDS, $change_id);
        }
        ignore_user_abort(true);
        $split = self::gst_split($item, $r);
        $tax = array();
        foreach ($split['taxes'] as $rate => $cents) {
            $tax[$rate] = wc_format_decimal($cents / 100, 2);
        }
        $session = $f['row'];
        $session['end'] = TeamOversight_Program_Sessions::session_end($session);
        $result = null;
        $error = '';
        $thrown = false;
        // G. The refund.
        try {
            self::fault('calling', $change_id);
            $result = wc_create_refund(array(
                'order_id' => $order_id,
                'amount' => wc_format_decimal($r / 100, 2),
                'reason' => 'Member cancelled: ' . self::date_words((string) $session['date']) . ' (' . self::program_name($key) . ')',
                'line_items' => array($item_id => array(
                    'qty' => 1,
                    'refund_total' => wc_format_decimal($split['total'] / 100, 2),
                    'refund_tax' => $tax,
                )),
                'refund_payment' => $r > 0,
                'restock_items' => true,
                self::REFUND_ARG => $change_id,
            ));
        } catch (Throwable $e) {
            $thrown = true;
            $error = $e->getMessage();
        }
        // H. The result.
        if ($result instanceof WC_Order_Refund && !$thrown) {
            $fresh = self::fresh_order($order_id);
            self::set_state($change_id, 'refunding', 'done', array('refund_id' => intval($result->get_id()),
                'square_refund_id' => $r > 0 ? self::new_square_id($fresh, $snap, $r) : null, 'step' => ''));
            self::cancel_note($fresh, $change_id, $item_id, $session, $r, $money['w']);
            return self::answer(true, 'done', 'done', self::cancel_done_words((string) $session['date'], $r), $change_id);
        }
        if (is_wp_error($result)) {
            $error = $result->get_error_message();
        }
        return self::cancel_outcome($change_id, $key, $item_id, $r, $snap, $error, $thrown, $session, $money['w']);
    }

    /**
     * Spec 4.8 H, when wc_create_refund() gave no refund: read everything
     * again, fresh, and compare with the snap. 1: this row's refund record
     * survived (a PHP Error after it was saved): done (and the finish step)
     * when its money is settled, else unknown. 2: no record, but a new
     * Square refund id or the line restocked: unrecorded (Square refunded,
     * or for $0.00 the place went back, and WooCommerce deleted its
     * record). 3: otherwise nothing moved: classify_refund_error() (a throw
     * caught here is unknown). Every outcome but done drops the account's
     * calendar and writes an alert. Never retried.
     */
    private static function cancel_outcome($change_id, $key, $item_id, $r, array $snap, $error, $thrown, array $session, $w) {
        $why = self::short_message($error !== '' ? $error : 'no answer');
        $f = self::line_facts($item_id, true);
        $order = is_array($f) ? $f['order'] : null;
        $mine = ($order instanceof WC_Order) ? self::refund_of_row($order, $change_id) : null;
        $row = self::row($change_id);
        $uid = is_array($row) ? intval($row['user_id']) : 0;
        if ($mine instanceof WC_Order_Refund) {
            if ($mine->get_refunded_payment() || $r === 0) {
                self::set_state($change_id, 'refunding', 'done', array('refund_id' => intval($mine->get_id()),
                    'square_refund_id' => $r > 0 ? self::new_square_id($order, $snap, $r) : null, 'step' => '', 'reason' => $why));
                $row = self::row($change_id);
                if (is_array($row)) {
                    self::finish_cancel($row, $mine, false);
                    self::log_row(self::LOG_TYPE, $row, 'an error after the refund was recorded (' . $why . '); the site finished the cancel');
                }
                self::cancel_note(self::fresh_order(intval($order->get_id())), $change_id, $item_id, $session, $r, $w);
                return self::answer(true, 'done', 'done', self::cancel_done_words((string) $session['date'], $r), $change_id);
            }
            self::set_state($change_id, 'refunding', 'unknown', array('refund_id' => intval($mine->get_id()), 'step' => '', 'reason' => $why));
            self::drop_calendar($uid);
            self::alert(is_array($row) ? $row : array('id' => $change_id), 'refund #' . intval($mine->get_id()) . ' for ' . self::money($r)
                . ' was saved, then the request stopped before Square answered (' . $why . '). See Needs you on the To refund tab');
            return self::answer(false, 'unknown', 'unknown', self::UNKNOWN_WORDS, $change_id);
        }
        $new = ($order instanceof WC_Order) ? self::new_square_refunds($order, $snap) : array();
        $reduced = is_array($f) ? intval($f['reduced']) : intval($snap['rs']);
        if (!empty($new) || $reduced < intval($snap['rs'])) {
            $last = empty($new) ? null : end($new);
            self::set_state($change_id, 'refunding', 'unrecorded', array('square_refund_id' => is_array($last) ? (string) $last['id'] : null, 'step' => '', 'reason' => $why));
            self::drop_calendar($uid);
            self::alert(is_array($row) ? $row : array('id' => $change_id), ($r > 0 ? 'Square refunded ' . self::money($r) : 'the $0.00 cancel restocked the place')
                . ', then an error stopped the site recording it (' . $why . '): line #' . intval($item_id) . ' still reads booked. See Needs you on the To refund tab');
            return self::answer(true, 'unrecorded', 'unrecorded', self::cancel_unrecorded_words((string) $session['date'], $r), $change_id);
        }
        $state = $thrown ? 'unknown' : self::classify_refund_error($error);
        self::set_state($change_id, 'refunding', $state, array('step' => '', 'reason' => $why));
        self::drop_calendar($uid);
        self::alert(is_array($row) ? $row : array('id' => $change_id), ($state === 'failed' ? 'Square refused the refund' : 'the refund\'s result isn\'t known')
            . ' (' . $why . '). See Needs you on the To refund tab');
        return self::answer(false, $state, $state, $state === 'failed' ? self::FAILED_WORDS : self::UNKNOWN_WORDS, $change_id);
    }

    /** The newest Square refund id added since the snap whose amount is $cents (else the newest added), or null. */
    private static function new_square_id($order, array $snap, $cents) {
        $new = ($order instanceof WC_Order) ? self::new_square_refunds($order, $snap) : array();
        $pick = null;
        foreach ($new as $pair) {
            if ($pair['cents'] === intval($cents) || $pick === null) {
                $pick = (string) $pair['id'];
            }
        }
        return $pick;
    }

    /** The order's refund carrying _murvc_change_id = this row, or null. */
    private static function refund_of_row($order, $change_id) {
        if (!($order instanceof WC_Order)) {
            return null;
        }
        foreach ($order->get_refunds() as $refund) {
            if ($refund instanceof WC_Order_Refund && intval($refund->get_meta(self::CHANGE_META, true)) === intval($change_id)) {
                return $refund;
            }
        }
        return null;
    }

    /**
     * Spec 4.8 H: the private order note. "Member cancelled line #ITEM (Sun
     * 24 Jan 2027, 5:00pm to 7:00pm) on the Book page before its deadline:
     * $8.00 back by the withdrawal rule; 8 sessions kept at 10% off. Change
     * #ID." Never a customer note, never a name.
     */
    private static function cancel_note($order, $change_id, $item_id, array $session, $r, $w) {
        if (!($order instanceof WC_Order)) {
            return;
        }
        $kept = is_array($w) ? intval($w['kept_count']) : 0;
        $pct = is_array($w) ? intval($w['pct']) : 0;
        $keep = $kept === 0 ? 'no sessions kept' : $kept . ' session' . ($kept === 1 ? '' : 's') . ' kept ' . ($pct > 0 ? 'at ' . $pct . '% off' : 'at full price');
        try {
            $order->add_order_note('Member cancelled line #' . intval($item_id) . ' (' . self::session_words($session) . ') on the Book page before its deadline: '
                . self::money($r) . ' back by the withdrawal rule; ' . $keep . '. Change #' . intval($change_id) . '.', 0, false);
        } catch (Throwable $e) {
            return;
        }
    }

    /**
     * Spec 4.8 H, after the lock, for a cancel that went through: the
     * request caches, the account's calendar, one program_changes line and
     * (for done) the grant check. The refund already ran WooCommerce's
     * woocommerce_order_refunded hooks (the analytics import, the membership
     * flag and 2.1.2's follow). For done, the Booking changed email's outbox
     * row too (spec 4.11; an unrecorded cancel gets none, as judge() would
     * skip it as not_done).
     */
    private static function after_cancel($change_id, $grant) {
        $row = self::row($change_id);
        if (!is_array($row)) {
            return;
        }
        try {
            TeamOversight_Program_Booking::flush_cache();
            TeamOversight_Programs::flush_program_caches();
            self::drop_calendar(intval($row['user_id']));
        } catch (Throwable $e) {
            self::alert($row, 'the caches after a cancel couldn\'t all be dropped: ' . self::short_message($e->getMessage()) . '. The cancel stands');
        }
        if ($row['state'] === 'done') {
            self::queue_changed_mail($change_id);
            self::log_row(self::LOG_TYPE, $row, 'cancelled ' . self::log_session($row['from_date'], $row['from_slot']) . ' by the member: '
                . self::money(intval($row['amount_cents'])) . ' back' . (!empty($row['refund_id']) ? ' (refund #' . intval($row['refund_id']) . ')' : ''), ' ');
        }
        if ($grant) {
            self::grant_check($change_id);
        }
    }

    /**
     * Spec 4.11: the Booking changed email's outbox row for a change that is
     * done. TeamOversight_Program_Emails::queue_changed() checks the row,
     * the program's switch and its since, never throws, and its dedupe key
     * (changed|CHANGEID) keeps every writer that finishes a change to one
     * row; a build without it queues nothing.
     */
    private static function queue_changed_mail($change_id) {
        if (intval($change_id) > 0 && class_exists('TeamOversight_Program_Emails') && method_exists('TeamOversight_Program_Emails', 'queue_changed')) {
            TeamOversight_Program_Emails::queue_changed(intval($change_id));
        }
    }

    /** TeamOversight_Calendar::drop_cache() for an account, when the calendar is in this build. */
    private static function drop_calendar($user_id) {
        if (intval($user_id) > 0 && class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'drop_cache')) {
            TeamOversight_Calendar::drop_cache(intval($user_id));
        }
    }

    /**
     * Spec 4.5: the cancel claim. INSERT IGNORE on cancel|ITEM; when no row
     * goes in, a refused or busy row is taken over by one compare-and-set
     * that rewrites every per-attempt column (shown_cents included). A
     * cancel row in any other state is never taken over: a cancel is claimed
     * once per line. Returns array(change id, null) or array(0, the row).
     */
    private static function claim_cancel($claim_key, array $c) {
        global $wpdb;
        $table = self::table();
        $now = time();
        $inserted = $wpdb->query($wpdb->prepare(
            "INSERT IGNORE INTO {$table} (claim_key, kind, program, order_id, order_item_id, user_id, from_variation, from_date, from_slot,
                shown_cents, state, step, reason, created_ts, updated_ts, claimed_ts)
             VALUES (%s, 'cancel', %s, %d, %d, %d, %d, %s, %s, %d, 'claimed', '', '', %d, %d, %d)",
            $claim_key, $c['program'], $c['order_id'], $c['order_item_id'], $c['user_id'], $c['from_variation'], $c['from_date'], $c['from_slot'],
            $c['shown_cents'], $now, $now, $now
        ));
        if (intval($inserted) === 1) {
            return array(intval($wpdb->insert_id), null);
        }
        $taken = $wpdb->query($wpdb->prepare(
            "UPDATE {$table} SET state = 'claimed', claimed_ts = %d, updated_ts = %d, from_variation = %d, from_date = %s, from_slot = %s,
                to_variation = NULL, to_date = NULL, to_slot = NULL, shown_cents = %d, amount_cents = NULL, step = '', snap = NULL, reason = '',
                refund_id = NULL, square_refund_id = NULL, handled_by = NULL, handled_ts = NULL
             WHERE claim_key = %s AND kind = 'cancel' AND state IN ('refused', 'busy')",
            $now, $now, $c['from_variation'], $c['from_date'], $c['from_slot'], $c['shown_cents'], $claim_key
        ));
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$table} WHERE claim_key = %s", $claim_key), ARRAY_A);
        if (intval($taken) === 1 && is_array($row)) {
            return array(intval($row['id']), null);
        }
        return array(0, is_array($row) ? $row : null);
    }

    /**
     * Spec 5.3, the finish step: what wc_create_refund() does after the
     * Square call, for a refund that exists and whose money is settled.
     * Every part is safe to run twice. 1: the restock through WooCommerce's
     * own wc_restock_refunded_items() when the line has no restocked item
     * yet and still holds its place. 2: the order set to WooCommerce's
     * fully refunded status (its filter) when nothing is left to refund and
     * it isn't Refunded. 3: Club Manager's own follow-ups of
     * woocommerce_order_refunded (the refund's analytics import, the
     * membership flag, the calendar, the caches), the Booking changed
     * email's outbox row (spec 4.11; the dedupe key keeps it to one row a
     * change) and, with $grant, the grant check. Never
     * do_action('woocommerce_order_refunded') again.
     * Returns array(restocked, status).
     */
    public static function finish_cancel(array $row, $refund, $grant = true) {
        $order_id = intval($row['order_id']);
        $item_id = intval($row['order_item_id']);
        $refund_id = (is_object($refund) && method_exists($refund, 'get_id')) ? intval($refund->get_id()) : 0;
        $out = array('restocked' => false, 'status' => false);
        try {
            $f = self::line_facts($item_id, true);
            if (is_array($f) && function_exists('wc_restock_refunded_items')
                && intval($f['item']->get_meta('_restock_refunded_items', true)) <= 0 && intval($f['item']->get_meta('_reduced_stock', true)) >= 1) {
                wc_restock_refunded_items($f['order'], array($item_id => array('qty' => 1)));
                $out['restocked'] = true;
            }
            $order = self::fresh_order($order_id);
            if ($order instanceof WC_Order && self::cents($order->get_remaining_refund_amount()) <= 0 && !$order->has_status('refunded')) {
                $status = apply_filters('woocommerce_order_fully_refunded_status', 'refunded', $order_id, $refund_id);
                if ($status) {
                    $order->update_status($status);
                    $out['status'] = true;
                }
            }
        } catch (Throwable $e) {
            self::alert($row, 'the finish step of a cancel stopped: ' . self::short_message($e->getMessage()) . '. Check the line\'s stock and the order\'s status');
        }
        try {
            if ($refund_id > 0) {
                TeamOversight_Programs::queue_refund_import($order_id, $refund_id);
            }
            if (class_exists('TeamOversight_Memberships') && method_exists('TeamOversight_Memberships', 'flag_order_refund')) {
                $memberships = new TeamOversight_Memberships();
                $memberships->flag_order_refund($order_id, $refund_id);
            }
            self::drop_calendar(intval($row['user_id']));
            TeamOversight_Program_Booking::flush_cache();
            TeamOversight_Programs::flush_program_caches();
        } catch (Throwable $e) {
            self::alert($row, 'the follow-ups of a finished cancel stopped: ' . self::short_message($e->getMessage()));
        }
        self::queue_changed_mail(intval($row['id']));
        if ($grant) {
            self::grant_check(intval($row['id']));
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // The sweep (spec 5.3)
    // ------------------------------------------------------------------

    /** The five-minute tick's callback (WP-cron passes nothing). */
    public static function sweep_tick() {
        self::sweep();
    }

    /**
     * Spec 5.3: settle the rows a stopped request left `claimed` or
     * `refunding` for more than STUCK_SECONDS, under the sweep's own named
     * lock (no wait) and each under its order lock (no wait: a busy order
     * waits for the next tick), after a fresh read. A row of a program this
     * site doesn't have is left alone. $only: these row ids only (the
     * tests). Returns how many rows it settled.
     */
    public static function sweep(array $only = array()) {
        global $wpdb;
        if (!self::table_exists()) {
            return 0;
        }
        $lock = self::SWEEP_LOCK_PREFIX . substr(md5((string) $wpdb->prefix), 0, 12);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ($got === null || (string) $got !== '1') {
            return 0;
        }
        $settled = 0;
        try {
            $sql = 'SELECT * FROM ' . self::table() . " WHERE state IN ('claimed', 'refunding') AND claimed_ts < %d";
            $only = array_values(array_filter(array_map('intval', $only)));
            if (!empty($only)) {
                $sql .= ' AND id IN (' . implode(',', $only) . ')';
            }
            $rows = $wpdb->get_results($wpdb->prepare($sql . ' ORDER BY id LIMIT %d', time() - self::STUCK_SECONDS, self::SWEEP_MAX), ARRAY_A);
            foreach ((array) $rows as $row) {
                try {
                    if (self::sweep_row($row)) {
                        $settled++;
                    }
                } catch (Throwable $e) {
                    self::alert($row, 'the site\'s check of this change stopped: ' . self::short_message($e->getMessage()));
                }
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return $settled;
    }

    /** One stuck row, under its order lock; true when it was settled. */
    private static function sweep_row(array $row) {
        $order_id = intval($row['order_id']);
        if ($order_id <= 0 || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program((string) $row['program']))) {
            return false;
        }
        if (!self::order_lock($order_id, 0)) {
            return false;
        }
        $after = '';
        $id = intval($row['id']);
        try {
            $row = self::row($id);
            if (!is_array($row) || !in_array((string) $row['state'], array('claimed', 'refunding'), true) || intval($row['claimed_ts']) >= time() - self::STUCK_SECONDS) {
                return false;
            }
            if ((string) $row['kind'] === 'cancel' && $row['state'] === 'claimed') {
                // Never reached the call (F sets refunding before it): the member may try again.
                if (self::set_state($id, 'claimed', 'refused', array('reason' => 'stopped')) === 1) {
                    self::log_row(self::LOG_TYPE, $row, 'cancel stopped before the refund; the site\'s check closed it (the member can try again)');
                }
            } elseif ((string) $row['kind'] === 'cancel') {
                $after = self::sweep_refunding($row);
            } elseif ((string) $row['kind'] === 'swap' && $row['state'] === 'claimed') {
                $after = self::sweep_swap($row);
            } else {
                return false;
            }
        } finally {
            self::order_unlock($order_id);
        }
        if ($after === 'swap_done') {
            self::after_swap($id, intval($row['user_id']), $order_id);
        } elseif ($after === 'cancel_done') {
            self::grant_check($id);
        }
        return true;
    }

    /** Spec 5.3: a cancel left `refunding`. Returns 'cancel_done' when it became done (the grant check runs after the lock). */
    private static function sweep_refunding(array $row) {
        $id = intval($row['id']);
        $amount = intval($row['amount_cents']);
        $snap = self::read_snap($row['snap']);
        $order = self::fresh_order(intval($row['order_id']));
        $settle = function ($state, array $extra, $words) use ($id, $row) {
            if (self::set_state($id, 'refunding', $state, array_merge(array('step' => ''), $extra)) === 1) {
                self::drop_calendar(intval($row['user_id']));
                $now = self::row($id);
                self::alert(is_array($now) ? $now : $row, $words . '. See Needs you on the To refund tab');
            }
            return '';
        };
        if (!($order instanceof WC_Order)) {
            return $settle('unknown', array('reason' => 'stopped: the order couldn\'t be read'), 'a cancel stopped part way and its order couldn\'t be read');
        }
        $mine = self::refund_of_row($order, $id);
        if ($mine instanceof WC_Order_Refund) {
            if ($mine->get_refunded_payment() || $amount === 0) {
                if (self::set_state($id, 'refunding', 'done', array('refund_id' => intval($mine->get_id()),
                    'square_refund_id' => ($amount > 0 && is_array($snap)) ? self::new_square_id($order, $snap, $amount) : null, 'step' => '', 'reason' => 'stopped')) !== 1) {
                    return '';
                }
                $now = self::row($id);
                self::finish_cancel(is_array($now) ? $now : $row, $mine, false);
                self::log_row(self::LOG_TYPE, is_array($now) ? $now : $row, 'cancel stopped after the refund (refund #' . intval($mine->get_id()) . ', '
                    . self::money($amount) . '); the site\'s check finished it');
                return 'cancel_done';
            }
            return $settle('unknown', array('refund_id' => intval($mine->get_id()), 'reason' => 'stopped: no answer from Square'),
                'refund #' . intval($mine->get_id()) . ' for ' . self::money($amount) . ' was saved, then the request stopped before Square answered');
        }
        if ($snap === null) {
            return $settle('unknown', array('reason' => 'stopped: no snapshot'), 'a cancel stopped part way and the site can\'t tell what moved');
        }
        if ($amount > 0) {
            $matching = array();
            foreach (self::new_square_refunds($order, $snap) as $pair) {
                if ($pair['cents'] === $amount) {
                    $matching[] = (string) $pair['id'];
                }
            }
            $explained = 0;
            foreach ($order->get_refunds() as $refund) {
                if (!($refund instanceof WC_Order_Refund) || !$refund->get_refunded_payment() || intval($refund->get_meta(self::CHANGE_META, true)) === $id) {
                    continue;
                }
                $created = $refund->get_date_created() ? $refund->get_date_created()->getTimestamp() : 0;
                if ($created >= intval($row['claimed_ts']) && self::cents($refund->get_amount()) === $amount) {
                    $explained++;
                }
            }
            if (count($matching) === 1 && $explained === 0) {
                return $settle('unrecorded', array('square_refund_id' => $matching[0], 'reason' => 'stopped: Square refunded, no record'),
                    'a cancel stopped part way: Square refunded ' . self::money($amount) . ' (Square refund id ' . $matching[0] . ') but the site has no record of it');
            }
            return $settle('unknown', array('reason' => 'stopped: ' . count($matching) . ' matching Square refunds, ' . $explained . ' explained'),
                'a cancel stopped part way and the site can\'t tell whether Square refunded it');
        }
        $f = self::line_facts(intval($row['order_item_id']), true);
        $later = false;
        foreach ($order->get_refunds() as $refund) {
            $created = ($refund instanceof WC_Order_Refund && $refund->get_date_created()) ? $refund->get_date_created()->getTimestamp() : 0;
            if ($created < intval($row['claimed_ts'])) {
                continue;
            }
            foreach ($refund->get_items('line_item') as $refunded_item) {
                if (intval($refunded_item->get_meta('_refunded_item_id', true)) === intval($row['order_item_id'])) {
                    $later = true;
                }
            }
        }
        if (is_array($f) && intval($f['reduced']) < intval($snap['rs']) && !$later) {
            return $settle('unrecorded', array('reason' => 'stopped: restocked, no record'), 'a $0.00 cancel stopped part way: its place went back but the site has no record of it');
        }
        return $settle('unknown', array('reason' => 'stopped'), 'a $0.00 cancel stopped part way and the site can\'t tell what moved');
    }

    /** Spec 5.3: a swap left `claimed`. Returns 'swap_done' when its own _murvc_swaps entry is on the line. */
    private static function sweep_swap(array $row) {
        $id = intval($row['id']);
        $f = self::line_facts(intval($row['order_item_id']), true);
        $last = (is_array($f) && !empty($f['swaps'])) ? end($f['swaps']) : null;
        if (is_array($last) && isset($last['change']) && intval($last['change']) === $id) {
            return self::set_state($id, 'claimed', 'done', array('step' => '', 'reason' => 'stopped')) === 1 ? 'swap_done' : '';
        }
        if (is_array($f) && intval($f['variation_id']) === intval($row['from_variation']) && (string) $row['step'] === '') {
            if (self::set_state($id, 'claimed', 'refused', array('reason' => 'stopped')) === 1) {
                self::log_row(self::LOG_TYPE, $row, 'change stopped before it moved anything; the site\'s check closed it');
            }
            return '';
        }
        $step = (string) $row['step'] !== '' ? (string) $row['step'] : 'start';
        if (self::set_state($id, 'claimed', 'unknown', array('reason' => 'stopped at ' . $step)) === 1) {
            self::alert($row, 'a session change stopped part way (' . $step . '). Check places on ' . self::short_day((string) $row['from_date']) . ' and '
                . self::short_day((string) $row['to_date']) . ' on the Sessions tab, then mark it handled');
        }
        return '';
    }

    // ------------------------------------------------------------------
    // What the committee sees (spec 6)
    // ------------------------------------------------------------------

    /**
     * Spec 6, Needs you: oldest first, one entry per line to show. Each:
     * row, line ('outcome', 'topup' or 'settling') and case (failed,
     * unknown_record (with refund), unknown_none, unrecorded, swap_unknown,
     * topup, settling). Outcome lines: failed, unknown and unrecorded rows
     * not handled; top-up lines: a cancel that went through on a session
     * the club later cancelled, topup_ts NULL; Settling: claimed or
     * refunding rows older than STUCK_SECONDS. The unknown case comes from
     * a fresh read of the order.
     */
    public static function needs_you($key) {
        global $wpdb;
        $out = array();
        if (!self::table_exists()) {
            return $out;
        }
        $stuck = time() - self::STUCK_SECONDS;
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . " WHERE program = %s AND (
                (state IN ('failed', 'unknown', 'unrecorded') AND handled_ts IS NULL)
                OR (state IN ('claimed', 'refunding') AND claimed_ts < %d)
                OR (kind = 'cancel' AND state IN ('done', 'unrecorded') AND topup_ts IS NULL)
            ) ORDER BY created_ts, id", (string) $key, $stuck), ARRAY_A);
        foreach ((array) $rows as $row) {
            $state = (string) $row['state'];
            if ($state === 'claimed' || $state === 'refunding') {
                if (intval($row['claimed_ts']) < $stuck) {
                    $out[] = array('row' => $row, 'line' => 'settling', 'case' => 'settling', 'refund' => 0);
                }
                continue;
            }
            if (in_array($state, array('failed', 'unknown', 'unrecorded'), true) && self::is_open($row)) {
                $case = $state;
                $refund = 0;
                if ($row['kind'] === 'swap') {
                    $case = 'swap_unknown';
                } elseif ($state === 'unknown') {
                    $record = self::unknown_record($row);
                    $case = $record > 0 ? 'unknown_record' : 'unknown_none';
                    $refund = $record;
                }
                $out[] = array('row' => $row, 'line' => 'outcome', 'case' => $case, 'refund' => $refund);
            }
            if (self::went_through($row) && ($row['topup_ts'] === null || $row['topup_ts'] === '')
                && (string) get_post_meta(intval($row['from_variation']), TeamOversight_Program_Sessions::META_STATE, true) === 'cancelled') {
                $out[] = array('row' => $row, 'line' => 'topup', 'case' => 'topup', 'refund' => 0);
            }
        }
        return $out;
    }

    /** An unknown cancel row's own refund record still without _refunded_payment (its id), from a fresh read; 0 when there is none. */
    private static function unknown_record(array $row) {
        $order = self::fresh_order(intval($row['order_id']));
        $mine = ($order instanceof WC_Order) ? self::refund_of_row($order, intval($row['id'])) : null;
        return ($mine instanceof WC_Order_Refund && !$mine->get_refunded_payment()) ? intval($mine->get_id()) : 0;
    }

    /**
     * Spec 6, the restock words: the line's _reduced_stock against the
     * row's snap (without a snap: whether the line still holds its place).
     * True when the place is already back on sale.
     */
    private static function place_back(array $row) {
        $f = self::line_facts(intval($row['order_item_id']), true);
        $reduced = is_array($f) ? intval($f['reduced']) : 0;
        $snap = self::read_snap($row['snap']);
        return $snap !== null ? $reduced < intval($snap['rs']) : $reduced < 1;
    }

    /** Whether the row's line reads fully refunded now (the one refund rule). */
    private static function line_refunded_now(array $row) {
        $f = self::line_facts(intval($row['order_item_id']), true);
        if (!is_array($f)) {
            return false;
        }
        $paid = (float) $f['item']->get_total() + (float) $f['item']->get_total_tax();
        return TeamOversight_Programs::refund_state(max(1, intval($f['qty'])), $paid, $f['refund']) === 'full';
    }

    /**
     * Spec 6, Recent member changes: the program's rows of the last 60
     * days, newest first, at most 200; refused and busy rows left out
     * (nothing happened in them).
     */
    public static function recent($key, $days = self::RECENT_DAYS) {
        global $wpdb;
        if (!self::table_exists()) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . " WHERE program = %s AND created_ts >= %d
            AND state NOT IN ('refused', 'busy') ORDER BY created_ts DESC, id DESC LIMIT %d", (string) $key, time() - intval($days) * DAY_IN_SECONDS, self::RECENT_MAX), ARRAY_A);
        return is_array($rows) ? $rows : array();
    }

    /** What happened and what to do for one Needs you entry (plain text). */
    public static function needs_you_words(array $entry) {
        $row = $entry['row'];
        $item = '#' . intval($row['order_item_id']);
        $amount = self::money(intval($row['amount_cents']));
        $restock = function () use ($row) {
            return self::place_back($row) ? 'restock not ticked: the place is already back on sale' : 'restock ticked: the place was never put back';
        };
        switch ($entry['case']) {
            case 'settling':
                return array(self::SETTLING_ROW_WORDS, '');
            case 'failed':
                return array('Square refused the refund: ' . rtrim((string) $row['reason'], '. ') . '. The booking stands.',
                    'Refund it on the order screen if the club agrees, or tell the member it stands. Then mark this handled.');
            case 'unknown_none':
                return array('The refund\'s result isn\'t known. The booking stands on the site.',
                    'Check this payment in Square\'s Dashboard. If Square shows a refund of ' . $amount . ' for this cancel, refund line ' . $item
                    . ' on the order screen with "Refund manually" (not through Square): quantity 1, ' . $amount . ', ' . $restock() . '. Then press Square shows the refund. '
                    . 'If Square shows no such refund, the booking stands: press Mark handled.');
            case 'unknown_record':
                $refund = '#' . intval($entry['refund']);
                return array('The site saved refund ' . $refund . ' for ' . $amount . ', then stopped before Square answered. The line reads as refunded, but its place wasn\'t put back.',
                    'Check this payment in Square\'s Dashboard. If Square shows a refund of ' . $amount . ' for this cancel, press Square shows the refund. '
                    . 'If it doesn\'t, delete refund ' . $refund . ' on the order screen, then press Mark handled: the booking stands, so tell the member or refund it on the order screen.');
            case 'unrecorded':
                $back = self::place_back($row);
                $what = intval($row['amount_cents']) > 0
                    ? 'Square refunded ' . $amount . ' (Square refund id ' . (string) $row['square_refund_id'] . '), but the site couldn\'t finish: '
                    : 'The member\'s $0.00 cancel restocked the place, but the site couldn\'t finish: ';
                return array($what . 'WooCommerce deleted its refund record, so line ' . $item . ' still reads booked. '
                    . ($back ? 'The place is already back on sale.' : 'Its place was never put back.'),
                    'On the order screen, refund line ' . $item . ': quantity 1, ' . $amount . ', "Refund manually" (not through Square), '
                    . ($back ? 'restock not ticked: the place is already back on sale' : 'restock ticked: the place was never put back') . '. Then mark this handled.');
            case 'swap_unknown':
                return array('A session change stopped part way (' . ((string) $row['step'] !== '' ? (string) $row['step'] : 'start') . ').',
                    'Check places on ' . self::short_day((string) $row['from_date']) . ' and ' . self::short_day((string) $row['to_date']) . ' on the Sessions tab. Then mark this handled.');
            case 'topup':
                $item_obj = class_exists('WC_Order_Factory') ? WC_Order_Factory::get_order_item(intval($row['order_item_id'])) : null;
                $paid = ($item_obj instanceof WC_Order_Item_Product) ? self::cents((float) $item_obj->get_total() + (float) $item_obj->get_total_tax()) : 0;
                $first = ((string) $row['state'] === 'unrecorded' && self::is_open($row)) ? 'Record the refund first (the line above). ' : '';
                return array('The member cancelled before the club did and got ' . $amount . ' back; the line paid ' . self::money($paid) . '.',
                    $first . 'Top up the difference on the order screen if the club wants to. Then mark this handled.');
        }
        return array('', '');
    }

    /**
     * Spec 6, Mark handled (administrators only): under the order lock
     * (10 seconds) and after a fresh read, the refusals, then a
     * compare-and-set of handled_by / handled_ts where handled_ts is NULL
     * (on the top-up line, topup_by / topup_ts where topup_ts is NULL). The
     * row's state never changes. One program_changes line; for an
     * unrecorded row, the grant check after the lock. Returns array(ok,
     * message).
     */
    public static function mark_handled($change_id, $line, $actor_id) {
        $change_id = intval($change_id);
        $actor_id = intval($actor_id);
        $line = $line === 'topup' ? 'topup' : 'outcome';
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            return array('ok' => false, 'message' => 'Only an administrator can mark a member\'s change handled.');
        }
        $row = self::row($change_id);
        if (!is_array($row)) {
            return array('ok' => false, 'message' => 'That change isn\'t in the journal.');
        }
        $order_id = intval($row['order_id']);
        if (!self::order_lock($order_id, self::LOCK_WAIT_COMMITTEE)) {
            return array('ok' => false, 'message' => 'Someone is changing this order right now. Try again in a minute.');
        }
        $grant = false;
        try {
            global $wpdb;
            $row = self::row($change_id);
            $now = time();
            if ($line === 'topup') {
                if (!self::went_through($row) || ($row['topup_ts'] !== null && $row['topup_ts'] !== '')) {
                    return array('ok' => false, 'message' => 'That top-up line is already handled.');
                }
                // Needs you offers the top-up line only while the club has the session cancelled. A page
                // drawn before an Undo cancel (or a post naming the top-up line for a session never
                // cancelled) must not stamp topup_ts, or a later cancel of the session would never list it.
                $from_variation = intval($row['from_variation']);
                clean_post_cache($from_variation);
                $not_cancelled = 'That session isn\'t cancelled now, so there is nothing to top up. Reload the To refund tab.';
                if ((string) get_post_meta($from_variation, TeamOversight_Program_Sessions::META_STATE, true) !== 'cancelled') {
                    return array('ok' => false, 'message' => $not_cancelled);
                }
                self::fault('topup_checked', $change_id);
                // Undo cancel writes the state under the session lock, not this order lock, so the state is
                // checked again in the write itself: an Undo landing after the read above still stamps nothing.
                $done = $wpdb->query($wpdb->prepare('UPDATE ' . self::table() . ' SET topup_by = %d, topup_ts = %d, updated_ts = %d WHERE id = %d AND topup_ts IS NULL'
                    . " AND EXISTS (SELECT 1 FROM {$wpdb->postmeta} WHERE post_id = %d AND meta_key = %s AND meta_value = 'cancelled')",
                    $actor_id, $now, $now, $change_id, $from_variation, TeamOversight_Program_Sessions::META_STATE));
                if (intval($done) !== 1) {
                    $again = self::row($change_id);
                    if (is_array($again) && ($again['topup_ts'] === null || $again['topup_ts'] === '')) {
                        return array('ok' => false, 'message' => $not_cancelled);
                    }
                    return array('ok' => false, 'message' => 'That top-up line is already handled.');
                }
                self::log_row(self::LOG_TYPE, $row, 'top-up line marked handled by the committee');
                return array('ok' => true, 'message' => 'Marked handled. The row stays as it was for Undo cancel and the emails.');
            }
            if (!self::is_open($row)) {
                return array('ok' => false, 'message' => 'That change is already marked handled.');
            }
            $state = (string) $row['state'];
            if ($state === 'claimed' || $state === 'refunding') {
                return array('ok' => false, 'message' => 'That change is still settling. The site settles it on its next check.');
            }
            if (!in_array($state, array('failed', 'unknown', 'unrecorded'), true)) {
                return array('ok' => false, 'message' => 'That change has nothing to handle.');
            }
            if ($state === 'unknown' && (string) $row['kind'] === 'cancel') {
                $record = self::unknown_record($row);
                if ($record > 0) {
                    return array('ok' => false, 'message' => 'Delete refund #' . $record . ' on the order screen first, or press Square shows the refund.');
                }
            }
            if ($state === 'unrecorded') {
                if (!self::line_refunded_now($row)) {
                    return array('ok' => false, 'message' => 'Refund line #' . intval($row['order_item_id']) . ' on the order screen first, with the steps above.');
                }
                $grant = true;
            }
            $done = $wpdb->query($wpdb->prepare('UPDATE ' . self::table() . ' SET handled_by = %d, handled_ts = %d, updated_ts = %d WHERE id = %d AND state = %s AND handled_ts IS NULL',
                $actor_id, $now, $now, $change_id, $state));
            if (intval($done) !== 1) {
                $grant = false;
                return array('ok' => false, 'message' => 'That change moved since the page was drawn. Reload the page.');
            }
            self::log_row(self::LOG_TYPE, $row, 'marked handled by the committee (it stays ' . $state . ')');
        } finally {
            self::order_unlock($order_id);
        }
        if ($grant) {
            self::grant_check($change_id);
        }
        return array('ok' => true, 'message' => 'Marked handled.');
    }

    /**
     * Spec 6, Square shows the refund (administrators only), for an unknown
     * cancel row not handled. The case comes from a fresh read of the
     * order, under the order lock: refund #REFUND carrying this row and no
     * _refunded_payment (record) gets _refunded_payment and the finish
     * step; with no such record (none) the line must read fully refunded
     * through a later refund at quantity 1 for amount_cents within half a
     * cent, never this row's own. Then the row is done with reason
     * square_confirmed, handled_by and handled_ts, the grant check runs
     * after the lock, and one program_changes line. $case: the case the
     * button was drawn for ('' = any); another case now is refused.
     */
    public static function confirm_refund($change_id, $actor_id, $case = '') {
        $change_id = intval($change_id);
        $actor_id = intval($actor_id);
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            return array('ok' => false, 'message' => 'Only an administrator can confirm a refund.');
        }
        $row = self::row($change_id);
        if (!is_array($row)) {
            return array('ok' => false, 'message' => 'That change isn\'t in the journal.');
        }
        $order_id = intval($row['order_id']);
        if (!self::order_lock($order_id, self::LOCK_WAIT_COMMITTEE)) {
            return array('ok' => false, 'message' => 'Someone is changing this order right now. Try again in a minute.');
        }
        $item_ref = '#' . intval($row['order_item_id']);
        try {
            $row = self::row($change_id);
            if (!is_array($row) || (string) $row['kind'] !== 'cancel' || (string) $row['state'] !== 'unknown' || !self::is_open($row)) {
                return array('ok' => false, 'message' => 'That change isn\'t waiting for a refund check.');
            }
            $order = self::fresh_order($order_id);
            if (!($order instanceof WC_Order)) {
                return array('ok' => false, 'message' => 'The order couldn\'t be read just now. Try again.');
            }
            $amount = intval($row['amount_cents']);
            $mine = self::refund_of_row($order, $change_id);
            $now_case = ($mine instanceof WC_Order_Refund && !$mine->get_refunded_payment()) ? 'record' : 'none';
            if ($case !== '' && $case !== $now_case) {
                return array('ok' => false, 'message' => 'This order changed since the page was drawn. Reload the To refund tab.');
            }
            $refund_id = 0;
            if ($now_case === 'record') {
                $mine->set_refunded_payment(true);
                $mine->save();
                $refund_id = intval($mine->get_id());
            } else {
                $found = null;
                foreach ($order->get_refunds() as $refund) {
                    if (!($refund instanceof WC_Order_Refund) || intval($refund->get_meta(self::CHANGE_META, true)) === $change_id) {
                        continue;
                    }
                    $created = $refund->get_date_created() ? $refund->get_date_created()->getTimestamp() : 0;
                    if ($created < intval($row['claimed_ts'])) {
                        continue;
                    }
                    foreach ($refund->get_items('line_item') as $refunded_item) {
                        if (intval($refunded_item->get_meta('_refunded_item_id', true)) !== intval($row['order_item_id'])) {
                            continue;
                        }
                        $qty = -1 * (float) $refunded_item->get_quantity();
                        $cents = -100 * ((float) $refunded_item->get_total() + (float) $refunded_item->get_total_tax());
                        if (abs($qty - 1.0) < 0.0001 && abs($cents - $amount) <= 0.5) {
                            $found = $refund;
                        }
                    }
                }
                if (!($found instanceof WC_Order_Refund) || !self::line_refunded_now($row)) {
                    return array('ok' => false, 'message' => 'Refund line ' . $item_ref . ' on the order screen first, as above, then press this again.');
                }
                $refund_id = intval($found->get_id());
            }
            $now = time();
            if (self::set_state($change_id, 'unknown', 'done', array('reason' => 'square_confirmed', 'refund_id' => $refund_id,
                'handled_by' => $actor_id, 'handled_ts' => $now)) !== 1) {
                return array('ok' => false, 'message' => 'That change moved since the page was drawn. Reload the page.');
            }
            $row = self::row($change_id);
            if ($now_case === 'record' && is_array($row)) {
                self::finish_cancel($row, $mine, false);
            }
            self::log_row(self::LOG_TYPE, is_array($row) ? $row : array('id' => $change_id), 'Square shows the refund of ' . self::money($amount)
                . ' (refund #' . $refund_id . '): confirmed by the committee, the cancel is done');
        } finally {
            self::order_unlock($order_id);
        }
        // Spec 4.11: the cancel is done now, in both cases (finish_cancel() queued it for a record already).
        self::queue_changed_mail($change_id);
        self::grant_check($change_id);
        return array('ok' => true, 'message' => 'Done: the cancel is recorded as refunded.');
    }

    /**
     * The admin-posts of Mark handled (HANDLED_ACTION) and Square shows the
     * refund (CONFIRM_ACTION): manage_options, the row's own nonce (ACTION
     * + _ + id), then the writer; the notice kept for one redisplay and back
     * to the program's To refund tab (Post/Redirect/Get). $post slashed.
     * Returns array(ok, message, key).
     */
    public static function process_admin_post($what, array $post, $user_id) {
        $what = $what === 'confirm' ? 'confirm' : 'handled';
        $action = $what === 'confirm' ? self::CONFIRM_ACTION : self::HANDLED_ACTION;
        $id = isset($post['change']) && is_scalar($post['change']) ? absint(wp_unslash((string) $post['change'])) : 0;
        $nonce = isset($post['_wpnonce']) && is_scalar($post['_wpnonce']) ? sanitize_text_field(wp_unslash((string) $post['_wpnonce'])) : '';
        $row = self::row($id);
        $key = is_array($row) ? (string) $row['program'] : '';
        if (!user_can(intval($user_id), 'manage_options')) {
            return array('ok' => false, 'message' => 'Only an administrator can do that.', 'key' => $key);
        }
        if (!wp_verify_nonce($nonce, $action . '_' . $id)) {
            return array('ok' => false, 'message' => 'This page has expired. Reload it and try again.', 'key' => $key);
        }
        $line = isset($post['line']) && is_scalar($post['line']) ? sanitize_key(wp_unslash((string) $post['line'])) : 'outcome';
        $case = isset($post['case']) && is_scalar($post['case']) ? sanitize_key(wp_unslash((string) $post['case'])) : '';
        $result = $what === 'confirm' ? self::confirm_refund($id, $user_id, $case) : self::mark_handled($id, $line, $user_id);
        $result['key'] = $key;
        return $result;
    }

    public static function handle_handled_post() {
        self::handle_admin_post('handled');
    }

    public static function handle_confirm_post() {
        self::handle_admin_post('confirm');
    }

    private static function handle_admin_post($what) {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only an administrator can do that.'), 403);
        }
        $user_id = get_current_user_id();
        $result = self::process_admin_post($what, $_POST, $user_id);
        set_transient(self::FLASH_PREFIX . $user_id, array('ok' => !empty($result['ok']), 'message' => (string) $result['message']), 300);
        $key = sanitize_key((string) $result['key']);
        $url = $key !== '' ? add_query_arg('tab', 'refund', admin_url('admin.php?page=club-programs-' . $key)) . '#murvc-needs-you' : admin_url();
        wp_safe_redirect($url);
        exit;
    }

    /**
     * Spec 6: the To refund tab's two sections under the existing list:
     * Needs you (with Mark handled and Square shows the refund) and Recent
     * member changes. No member's name: the order link leads to it.
     * Administrators only.
     */
    public static function render_refund_sections($key) {
        if (!current_user_can('manage_options') || !self::table_exists()) {
            return '';
        }
        $key = (string) $key;
        $out = '';
        $uid = get_current_user_id();
        $flash = get_transient(self::FLASH_PREFIX . $uid);
        if (is_array($flash) && isset($flash['message'])) {
            delete_transient(self::FLASH_PREFIX . $uid);
            $out .= '<div class="notice ' . (!empty($flash['ok']) ? 'notice-success' : 'notice-error') . ' inline"><p>' . esc_html((string) $flash['message']) . '</p></div>';
        }
        $order_link = function ($order_id) {
            $order = function_exists('wc_get_order') ? wc_get_order(intval($order_id)) : null;
            return $order ? '<a href="' . esc_url($order->get_edit_order_url()) . '">#' . intval($order_id) . '</a>' : '#' . intval($order_id);
        };
        $when = function ($ts) {
            return intval($ts) > 0 ? wp_date('j M Y, g:ia', intval($ts)) : '';
        };
        $button = function ($action, array $row, $label, array $fields) {
            $html = '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" style="display:inline-block;margin:0 4px 4px 0;">'
                . '<input type="hidden" name="action" value="' . esc_attr($action) . '">'
                . '<input type="hidden" name="change" value="' . intval($row['id']) . '">'
                . wp_nonce_field($action . '_' . intval($row['id']), '_wpnonce', false, false);
            foreach ($fields as $name => $value) {
                $html .= '<input type="hidden" name="' . esc_attr($name) . '" value="' . esc_attr($value) . '">';
            }
            return $html . '<button type="submit" class="button">' . esc_html($label) . '</button></form>';
        };

        $entries = self::needs_you($key);
        $out .= '<h3 id="murvc-needs-you">Needs you' . (!empty($entries) ? ' (' . count($entries) . ')' : '') . '</h3>';
        if (empty($entries)) {
            $out .= '<p>Nothing from members\' changes needs you.</p>';
        } else {
            $out .= '<table class="murvc-st murvc-needs-you"><thead><tr><th>When</th><th>Order</th><th>Line</th><th>Session</th><th>Amount</th><th>Square refund id</th>'
                . '<th>What happened</th><th>What to do</th><th></th></tr></thead><tbody>';
            foreach ($entries as $entry) {
                $row = $entry['row'];
                list($what, $todo) = self::needs_you_words($entry);
                $session = self::log_session((string) $row['from_date'], (string) $row['from_slot'])
                    . ((string) $row['kind'] === 'swap' ? ' to ' . self::log_session((string) $row['to_date'], (string) $row['to_slot']) : '');
                $buttons = '';
                if ($entry['case'] === 'unknown_record' || $entry['case'] === 'unknown_none') {
                    $buttons .= $button(self::CONFIRM_ACTION, $row, 'Square shows the refund', array('case' => $entry['case'] === 'unknown_record' ? 'record' : 'none'));
                }
                if ($entry['case'] !== 'settling') {
                    $buttons .= $button(self::HANDLED_ACTION, $row, 'Mark handled', array('line' => $entry['line'] === 'topup' ? 'topup' : 'outcome'));
                }
                $out .= '<tr data-change="' . intval($row['id']) . '" data-line="' . esc_attr($entry['line']) . '" data-case="' . esc_attr($entry['case']) . '">'
                    . '<td>' . esc_html($when($row['created_ts'])) . '</td><td>' . $order_link($row['order_id']) . '</td>'
                    . '<td>#' . intval($row['order_item_id']) . '</td><td>' . esc_html($session) . '</td>'
                    . '<td>' . ($row['amount_cents'] !== null && $row['amount_cents'] !== '' ? esc_html(self::money(intval($row['amount_cents']))) : '') . '</td>'
                    . '<td>' . esc_html((string) $row['square_refund_id']) . '</td><td>' . esc_html($what) . '</td><td>' . esc_html($todo) . '</td><td>' . $buttons . '</td></tr>';
            }
            $out .= '</tbody></table>';
        }

        $recent = self::recent($key);
        $out .= '<h3 id="murvc-recent-changes">Recent member changes</h3>'
            . '<p>The last ' . self::RECENT_DAYS . ' days, newest first. Match each Square refund id against Square\'s Dashboard.</p>';
        if (empty($recent)) {
            return $out . '<p>No member changes in that time.</p>';
        }
        $out .= '<table class="murvc-st murvc-recent-changes"><thead><tr><th>When</th><th>Kind</th><th>Order</th><th>Line</th><th>From &rarr; To</th><th>Amount</th>'
            . '<th>State</th><th>Square refund id</th></tr></thead><tbody>';
        foreach ($recent as $row) {
            $is_swap = (string) $row['kind'] === 'swap';
            $path = self::log_session((string) $row['from_date'], (string) $row['from_slot']) . ($is_swap ? ' → ' . self::log_session((string) $row['to_date'], (string) $row['to_slot']) : ' → cancelled');
            $state = (string) $row['state'] . (!self::is_open($row) ? ', handled ' . wp_date('j M Y', intval($row['handled_ts'])) : '');
            $out .= '<tr data-change="' . intval($row['id']) . '"><td>' . esc_html($when($row['created_ts'])) . '</td><td>' . ($is_swap ? 'Change' : 'Cancel') . '</td>'
                . '<td>' . $order_link($row['order_id']) . '</td><td>#' . intval($row['order_item_id']) . '</td><td>' . esc_html($path) . '</td>'
                . '<td>' . (!$is_swap && $row['amount_cents'] !== null && $row['amount_cents'] !== '' ? esc_html(self::money(intval($row['amount_cents']))) : '') . '</td>'
                . '<td>' . esc_html($state) . '</td><td>' . esc_html((string) $row['square_refund_id']) . '</td></tr>';
        }
        return $out . '</tbody></table>';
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
        // Stage 3: the sweep on the program emails' five-minute tick, and the committee's two buttons.
        add_action(class_exists('TeamOversight_Program_Emails') ? TeamOversight_Program_Emails::TICK_HOOK : 'murvc_program_mail_tick', array(__CLASS__, 'sweep_tick'), 20, 0);
        add_action('admin_post_' . self::HANDLED_ACTION, array(__CLASS__, 'handle_handled_post'));
        add_action('admin_post_' . self::CONFIRM_ACTION, array(__CLASS__, 'handle_confirm_post'));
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
            // 2.3.2: a line named with its year at checkout keeps the year in
            // front, the year of its session date.
            $name = class_exists('TeamOversight_Line_Year')
                ? TeamOversight_Line_Year::name_for_relabel($item, (string) $variation->get_name())
                : (string) $variation->get_name();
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
