<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Membership tier engine.
 *
 * Memberships are time-bound grants stored in {prefix}team_memberships
 * (user, tier, start/end date, source). A user's current status is the
 * highest tier with an unexpired grant. The full-member / associate-member
 * WordPress roles are kept in sync as a projection of the ledger so the
 * [murvc_member_role] profile shortcode and any role-based gating keep working.
 *
 * Grants come from three sources:
 *  - 'purchase': WooCommerce order containing a product configured with a
 *    membership tier + term (product meta, or a product-category rule)
 *  - 'manual': granted by an admin from the Members page
 *  - 'import': seeded from this year's purchase history (stop-gap migration)
 */
class TeamOversight_Memberships {

    const TIER_LIFE = 'life-member';
    const TIER_FULL = 'full-member';
    const TIER_ASSOCIATE = 'associate-member';

    // End dates on/after this are treated as "never expires" (life members).
    const PERMANENT_FROM = '2099-01-01';
    const PERMANENT_END = '2099-12-31';

    const PRODUCT_TIER_META = '_murvc_membership_tier';
    const PRODUCT_TERM_META = '_murvc_membership_term_months';

    const CATEGORY_RULES_OPTION = 'team_oversight_membership_category_rules';
    const CRON_HOOK = 'team_oversight_membership_sync';

    // Order meta: ids of the grants already flagged after that order was
    // refunded or cancelled, so each grant is flagged once.
    const REVERSAL_FLAG_META = '_murvc_membership_reversal_flagged';

    // Orders per page for the paid-order re-scan.
    const RESCAN_BATCH = 200;

    // 2.1.2: grants that follow bookings. follow() takes this lock per
    // grant (the prefix plus the grant id) for at most FOLLOW_LOCK_WAIT
    // seconds; not granted, it answers 'busy' and writes nothing.
    const FOLLOW_LOCK_PREFIX = 'murvc_grant_follow_';
    const FOLLOW_LOCK_WAIT = 5;

    // 2.1.2: asked for each line grant before its dates are set:
    // apply_filters(LINE_WINDOW_FILTER, null, $item, $order, $mapping, $paid_ymd).
    // Two Y-m-d dates (start <= end): the grant's dates, and it follows.
    // false: the line gives no membership. Anything else: months from payment.
    const LINE_WINDOW_FILTER = 'team_oversight_line_grant_window';

    private static $hooks_registered = false;

    /** True once team_memberships has the follow columns (2.1.2); only a true answer is kept for the request. */
    private static $follow_columns = false;

    public function __construct() {
        // The engine gets re-instantiated by admin pages; only the first
        // instance owns the hooks.
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;

        add_action('init', array($this, 'register_roles'));
        add_action('init', array($this, 'maybe_schedule_cron'));
        add_action(self::CRON_HOOK, array($this, 'sync_all_users'));
        add_action(self::CRON_HOOK, array($this, 'sync_assignment_grants'), 5);

        // Team members become Full Members: sync right after any plugin
        // admin POST (assignment add, trial accept, finalise, ...).
        add_action('shutdown', array($this, 'maybe_sync_after_admin_change'));

        // Grant memberships when orders are paid.
        add_action('woocommerce_order_status_processing', array($this, 'handle_order'));
        add_action('woocommerce_order_status_completed', array($this, 'handle_order'));

        // A refund or cancellation never ends a grant by itself (that is the
        // club's call): it flags the grant in the membership log, and the
        // Members page lists it under Grants to review.
        add_action('woocommerce_order_status_refunded', array($this, 'flag_refunded_order'));
        add_action('woocommerce_order_status_cancelled', array($this, 'flag_cancelled_order'));
        add_action('woocommerce_order_refunded', array($this, 'flag_order_refund'), 10, 2);

        // 2.1.2 (club decision, 9 Dec 2026): a club program's one grant per
        // order follows the sessions still booked on it. At 20, after the
        // flags above (which skip a grant that follows) and after
        // handle_order() makes a new grant; processing / completed only act
        // on a grant that already exists (a cancelled order paid again).
        add_action('woocommerce_order_refunded', array(__CLASS__, 'follow_refunded_order'), 20, 2);
        add_action('woocommerce_order_status_refunded', array(__CLASS__, 'follow_reversed_order'), 20);
        add_action('woocommerce_order_status_cancelled', array(__CLASS__, 'follow_reversed_order'), 20);
        add_action('woocommerce_order_status_processing', array(__CLASS__, 'follow_paid_order'), 20);
        add_action('woocommerce_order_status_completed', array(__CLASS__, 'follow_paid_order'), 20);
        add_action(self::CRON_HOOK, array(__CLASS__, 'follow_daily'), 15);

        // Tier/term fields on the product edit screen.
        add_action('woocommerce_product_options_general_product_data', array($this, 'render_product_fields'));
        add_action('woocommerce_process_product_meta', array($this, 'save_product_fields'));

        // Membership badge on UM profiles. Supersedes the WPCode snippet of
        // the same name — delete that snippet once this version is live.
        add_shortcode('murvc_member_role', array($this, 'render_member_role_shortcode'));
    }

    /**
     * Shows the profile user's membership tier (highest role they hold),
     * falling back to other known roles.
     */
    public function render_member_role_shortcode() {
        $uid = 0;
        if (function_exists('um_profile_id')) {
            $uid = um_profile_id();
        }
        if (!$uid && function_exists('um_get_requested_user')) {
            $uid = um_get_requested_user();
        }
        if (!$uid) {
            $uid = get_current_user_id();
        }
        if (!$uid) {
            return '';
        }

        $user = get_userdata($uid);
        if (!$user) {
            return '';
        }
        $roles = (array) $user->roles;

        $labels = self::get_tiers() + array(
            'non-member' => 'Non-Member',
            'administrator' => 'Administrator',
            'shop_manager' => 'Committee',
            'customer' => 'Member',
        );

        foreach ($labels as $slug => $label) {
            if (in_array($slug, $roles, true)) {
                return '<span class="murvc-member-role">' . esc_html($label) . '</span>';
            }
        }
        return '';
    }

    public static function get_tiers() {
        return array(
            self::TIER_LIFE => 'Life Member',
            self::TIER_FULL => 'Full Member',
            self::TIER_ASSOCIATE => 'Associate Member',
        );
    }

    /**
     * Tiers a product purchase can grant. Life membership is bestowed by the
     * club, not bought, so it is manual-grant only.
     */
    public static function get_purchasable_tiers() {
        return array(
            self::TIER_FULL => 'Full Member',
            self::TIER_ASSOCIATE => 'Associate Member',
        );
    }

    public function register_roles() {
        if (!get_role(self::TIER_LIFE)) {
            add_role(self::TIER_LIFE, 'Life Member', array('read' => true));
        }
        if (!get_role(self::TIER_FULL)) {
            add_role(self::TIER_FULL, 'Full Member', array('read' => true));
        }
        if (!get_role(self::TIER_ASSOCIATE)) {
            add_role(self::TIER_ASSOCIATE, 'Associate Member', array('read' => true));
        }
        if (!get_role('non-member')) {
            add_role('non-member', 'Non-Member', array('read' => true));
        }
    }

    public function maybe_schedule_cron() {
        if (!wp_next_scheduled(self::CRON_HOOK)) {
            wp_schedule_event(time() + HOUR_IN_SECONDS, 'daily', self::CRON_HOOK);
        }
    }

    // ------------------------------------------------------------------
    // Product configuration
    // ------------------------------------------------------------------

    public function render_product_fields() {
        if (!function_exists('woocommerce_wp_select')) {
            return;
        }

        echo '<div class="options_group">';

        woocommerce_wp_select(array(
            'id' => self::PRODUCT_TIER_META,
            'label' => 'Membership tier granted',
            'description' => 'Buying this product grants the member this MURVC tier.',
            'desc_tip' => true,
            'options' => array_merge(
                array('' => 'None — no membership granted'),
                self::get_purchasable_tiers()
            ),
        ));

        woocommerce_wp_text_input(array(
            'id' => self::PRODUCT_TERM_META,
            'label' => 'Membership term (months)',
            'description' => 'How long the membership lasts, counted from the purchase date.',
            'desc_tip' => true,
            'type' => 'number',
            'custom_attributes' => array('min' => '1', 'max' => '60', 'step' => '1'),
        ));

        // 1.86.0 (C14): a Club Programs session product gives one grant per order. Read only: only Prepare sets it.
        $product_id = intval(get_the_ID());
        if ($product_id > 0 && class_exists('TeamOversight_Program_Booking') && TeamOversight_Program_Booking::grant_mode($product_id) === 'order') {
            echo '<p class="form-field"><em>' . esc_html('Membership grant: one per order, from ' . TeamOversight_Program_Booking::GRANT_LEAD_DAYS . ' days before the first booked session to ' . TeamOversight_Program_Booking::GRANT_TAIL_DAYS . ' days after the last (set by Club Programs).') . '</em></p>';
        }

        echo '</div>';
    }

    public function save_product_fields($post_id) {
        $tier = isset($_POST[self::PRODUCT_TIER_META]) ? sanitize_text_field($_POST[self::PRODUCT_TIER_META]) : '';
        $months = isset($_POST[self::PRODUCT_TERM_META]) ? intval($_POST[self::PRODUCT_TERM_META]) : 0;

        if ($tier && array_key_exists($tier, self::get_purchasable_tiers())) {
            update_post_meta($post_id, self::PRODUCT_TIER_META, $tier);
        } else {
            delete_post_meta($post_id, self::PRODUCT_TIER_META);
        }

        if ($months > 0) {
            update_post_meta($post_id, self::PRODUCT_TERM_META, $months);
        } else {
            delete_post_meta($post_id, self::PRODUCT_TERM_META);
        }
    }

    /**
     * Resolve what membership (if any) a product grants.
     * Product meta wins; otherwise fall back to a product-category rule.
     * Returns array('tier' => ..., 'months' => ...) or null.
     */
    public function get_product_mapping($product_id) {
        $tier = get_post_meta($product_id, self::PRODUCT_TIER_META, true);
        $months = intval(get_post_meta($product_id, self::PRODUCT_TERM_META, true));

        if ($tier && $months > 0 && array_key_exists($tier, self::get_purchasable_tiers())) {
            return array('tier' => $tier, 'months' => $months);
        }

        $rules = get_option(self::CATEGORY_RULES_OPTION, array());
        if (empty($rules) || !is_array($rules)) {
            return null;
        }

        $terms = get_the_terms($product_id, 'product_cat');
        if (empty($terms) || is_wp_error($terms)) {
            return null;
        }

        // If multiple category rules match, the highest tier / longest term wins.
        $best = null;
        foreach ($terms as $term) {
            if (empty($rules[$term->term_id]['tier']) || empty($rules[$term->term_id]['months'])) {
                continue;
            }
            $candidate = array(
                'tier' => $rules[$term->term_id]['tier'],
                'months' => intval($rules[$term->term_id]['months']),
            );
            if (!array_key_exists($candidate['tier'], self::get_purchasable_tiers()) || $candidate['months'] < 1) {
                continue;
            }
            if ($best === null
                || $this->tier_rank($candidate['tier']) > $this->tier_rank($best['tier'])
                || ($candidate['tier'] === $best['tier'] && $candidate['months'] > $best['months'])) {
                $best = $candidate;
            }
        }

        return $best;
    }

    private function tier_rank($tier) {
        if ($tier === self::TIER_LIFE) {
            return 3;
        }
        return $tier === self::TIER_FULL ? 2 : ($tier === self::TIER_ASSOCIATE ? 1 : 0);
    }

    // ------------------------------------------------------------------
    // Order processing
    // ------------------------------------------------------------------

    public function handle_order($order_id) {
        if (!function_exists('wc_get_order')) {
            return 0;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return 0;
        }

        $user_id = $order->get_user_id();
        if (!$user_id) {
            return 0;
        }

        // Terms run from when the order was paid (falls back to the order
        // date, then today) so re-scanned old orders get true start dates.
        $paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
        $start = $paid ? $paid->date('Y-m-d') : current_time('Y-m-d');

        $granted = 0;

        // 1.86.0 (program bookings 4.11, D23): a Club Programs session product
        // in grant mode 'order' gives ONE grant per order, from 7 days before
        // its first booked session to 28 days after its last, whatever day it
        // was paid. The claim is its lowest line (the UNIQUE order_item_id
        // stays the dedupe, so a re-scan adds nothing). Every other product
        // runs the per-line loop below exactly as before.
        $groups = array();
        if (class_exists('TeamOversight_Program_Booking')) {
            foreach ($order->get_items() as $item_id => $item) {
                $product_id = $item->get_product_id();
                if (TeamOversight_Program_Booking::grant_mode($product_id) === 'order') {
                    $groups[intval($product_id)][intval($item_id)] = $item;
                }
            }
        }
        foreach ($groups as $product_id => $lines) {
            $mapping = $this->get_product_mapping($product_id);
            if (!$mapping) {
                continue;
            }
            $ids = array_keys($lines);
            $claimed = false;
            foreach ($ids as $line_id) {
                if ($this->grant_exists_for_order_item($line_id)) {
                    $claimed = true;
                    break;
                }
            }
            if ($claimed) {
                continue;
            }
            $dates = array();
            foreach ($lines as $line) {
                $date = TeamOversight_Program_Booking::line_session_date($line);
                if ($date !== '') {
                    $dates[] = $date;
                }
            }
            list($window_start, $window_end) = TeamOversight_Program_Booking::grant_window($dates, $start, $mapping['months']);
            $note = '';
            if (!empty($dates)) {
                $sorted = $dates;
                sort($sorted);
                $label = function ($ymd) {
                    return class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::date_label($ymd) : $ymd;
                };
                $note = 'one grant for ' . count($dates) . ' session' . (count($dates) === 1 ? '' : 's') . ', ' . $label(reset($sorted)) . ' to ' . $label(end($sorted));
            }
            // 2.1.2: it follows the bookings from the start (follow_start / follow_end = its dates).
            $this->insert_grant(array(
                'user_id' => $user_id,
                'tier' => $mapping['tier'],
                'start_date' => $window_start,
                'end_date' => $window_end,
                'source' => 'purchase',
                'order_id' => $order_id,
                'order_item_id' => min($ids),
                'product_id' => $product_id,
                'note' => $note,
                'follow_start' => $window_start,
                'follow_end' => $window_end,
            ));
            $granted++;
        }

        foreach ($order->get_items() as $item_id => $item) {
            $product_id = $item->get_product_id();
            if (isset($groups[intval($product_id)])) {
                continue;
            }
            $mapping = $this->get_product_mapping($product_id);
            if (!$mapping) {
                continue;
            }

            if ($this->grant_exists_for_order_item($item_id)) {
                continue;
            }

            // 2.1.2: another plugin may say what a line gives (the Social
            // League's regos answer with the league row's dates, its team
            // top-up with false). Two Y-m-d dates, the first not after the
            // second: the grant runs those dates and follows. false: this
            // line gives no membership. Anything else: today's rule.
            $window = apply_filters(self::LINE_WINDOW_FILTER, null, $item, $order, $mapping, $start);
            if ($window === false) {
                continue;
            }
            $window = self::window_dates($window);
            if ($window) {
                list($line_start, $end) = $window;
            } else {
                $line_start = $start;
                $end = date('Y-m-d', strtotime($start . ' +' . $mapping['months'] . ' months'));
            }

            $this->insert_grant(array(
                'user_id' => $user_id,
                'tier' => $mapping['tier'],
                'start_date' => $line_start,
                'end_date' => $end,
                'source' => 'purchase',
                'order_id' => $order_id,
                'order_item_id' => $item_id,
                'product_id' => $product_id,
                'follow_start' => $window ? $line_start : null,
                'follow_end' => $window ? $end : null,
            ));
            $granted++;
        }

        if ($granted) {
            $this->sync_user_roles($user_id);
        }
        return $granted;
    }

    /**
     * Replay this year's paid (processing/completed) orders through the
     * normal grant logic, using the CURRENT product/category configuration.
     * Catches orders paid before a product's membership attributes were set.
     * Idempotent: items that already granted are skipped by the per-item dedupe.
     *
     * Works through the orders a page of RESCAN_BATCH ids at a time (oldest
     * first), dropping WordPress's in-request cache after each page so memory
     * stays flat however many orders the year has. It stops once
     * $time_budget seconds have passed: the report then says
     * 'complete' => false, and passing its 'last_order_id' back as
     * $after_order_id carries on from there.
     */
    public function rescan_paid_orders($after_order_id = 0, $time_budget = 20) {
        $year = wp_date('Y');
        $after_order_id = max(0, intval($after_order_id));
        $started = microtime(true);

        $report = array(
            'year' => $year,
            'orders_checked' => 0,
            'grants_created' => 0,
            'complete' => true,
            'last_order_id' => $after_order_id,
        );
        if (!function_exists('wc_get_orders')) {
            return $report;
        }

        for ($page = 1; ; $page++) {
            // wc_get_orders works under both legacy (posts) and HPOS storage.
            $order_ids = wc_get_orders(array(
                'type' => 'shop_order', // orders only — never refund records
                'status' => array('processing', 'completed'),
                'date_created' => $year . '-01-01...' . $year . '-12-31',
                'return' => 'ids',
                'limit' => self::RESCAN_BATCH,
                'page' => $page,
                'orderby' => 'ID',
                'order' => 'ASC',
            ));
            if (empty($order_ids)) {
                break;
            }

            $processed = 0;
            foreach ($order_ids as $order_id) {
                $order_id = intval($order_id);
                if ($order_id <= $after_order_id) {
                    continue; // done by an earlier run
                }
                $report['orders_checked']++;
                $report['grants_created'] += (int) $this->handle_order($order_id);
                $report['last_order_id'] = $order_id;
                $processed++;
            }
            if ($processed) {
                self::flush_runtime_cache();
            }

            if (count($order_ids) < self::RESCAN_BATCH) {
                break;
            }
            // Out of time: stop, but only once this run has done something,
            // so every continued run moves forward.
            if ($time_budget > 0 && $report['orders_checked'] > 0 && (microtime(true) - $started) >= $time_budget) {
                $report['complete'] = false;
                break;
            }
        }
        return $report;
    }

    /**
     * Drop WordPress's in-request object cache, which otherwise keeps every
     * order loaded until the request ends. Never flushes a persistent
     * object cache.
     */
    private static function flush_runtime_cache() {
        if (function_exists('wp_cache_supports') && wp_cache_supports('flush_runtime')) {
            wp_cache_flush_runtime();
        } elseif (!wp_using_ext_object_cache()) {
            wp_cache_flush();
        }
    }

    public function flag_refunded_order($order_id) {
        return $this->flag_reversed_grants($order_id, 'refunded');
    }

    public function flag_cancelled_order($order_id) {
        return $this->flag_reversed_grants($order_id, 'cancelled');
    }

    public function flag_order_refund($order_id, $refund_id = 0) {
        return $this->flag_reversed_grants($order_id, 'refund', $refund_id);
    }

    /**
     * After an order is refunded or cancelled, log each membership grant it
     * gave (membership_order_refunded) so an admin can decide whether it
     * stands. The grant itself is never changed here. A partial refund
     * only concerns the grants whose line it refunds; a refund of an
     * amount with no lines can't be pinned to a line, so it flags them all.
     * Each grant is flagged once per order (order meta), so the status
     * change and the refund hook of one full refund log it once.
     * Returns how many grants were flagged.
     *
     * 1.86.0 (program bookings 4.11, C23): the grants of 'order'-mode
     * session products are flagged by flag_order_grants() (refunded or
     * cancelled, or every line of that product fully refunded; a part or
     * amount-only refund flags nothing for them). Every other grant goes
     * through flag_line_grants(), which is the body this method had, run
     * over the lines of 'line'-mode products only. Both always run.
     */
    public function flag_reversed_grants($order_id, $reason, $refund_id = 0) {
        if (!function_exists('wc_get_order')) {
            return 0;
        }
        $order = wc_get_order($order_id);
        if (!$order || !is_a($order, 'WC_Order')) {
            return 0;
        }
        return $this->flag_line_grants($order, $order_id, $reason, $refund_id)
            + $this->flag_order_grants($order, $order_id, $reason, $refund_id);
    }

    /** The lines of an order whose product gives one grant per order (1.86.0), item id => product id. */
    private function order_mode_items($order) {
        $items = array();
        if (!class_exists('TeamOversight_Program_Booking')) {
            return $items;
        }
        foreach ($order->get_items() as $item_id => $item) {
            $product_id = method_exists($item, 'get_product_id') ? intval($item->get_product_id()) : 0;
            if ($product_id > 0 && TeamOversight_Program_Booking::grant_mode($product_id) === 'order') {
                $items[intval($item_id)] = $product_id;
            }
        }
        return $items;
    }

    /** flag_reversed_grants()'s body before 1.86.0, over the lines of 'line'-mode products. */
    private function flag_line_grants($order, $order_id, $reason, $refund_id = 0) {
        global $wpdb;

        $item_ids = array_values(array_diff(array_map('intval', array_keys($order->get_items())), array_keys($this->order_mode_items($order))));
        $refund_amount = null;
        if ($refund_id) {
            $refund = wc_get_order($refund_id);
            if ($refund) {
                $refund_amount = abs((float) $refund->get_amount());
                $refunded_items = array();
                foreach ($refund->get_items() as $refund_item) {
                    $refunded_items[] = intval($refund_item->get_meta('_refunded_item_id'));
                }
                $refunded_items = array_filter($refunded_items);
                if (!empty($refunded_items)) {
                    $item_ids = array_values(array_intersect($item_ids, $refunded_items));
                }
            }
        }
        if (empty($item_ids)) {
            return 0;
        }

        // 2.1.2: a grant that follows bookings (follow_end set) is never
        // flagged: its own log line says what happened.
        $not_followed = self::has_follow_columns() ? ' AND follow_end IS NULL' : '';
        $in = implode(',', array_fill(0, count($item_ids), '%d'));
        $grants = $wpdb->get_results($wpdb->prepare("
            SELECT id, user_id, tier, end_date FROM {$wpdb->prefix}team_memberships
            WHERE order_item_id IN ($in){$not_followed}
            ORDER BY id
        ", $item_ids));
        if (empty($grants)) {
            return 0;
        }

        $flagged = $order->get_meta(self::REVERSAL_FLAG_META, true);
        $flagged = is_array($flagged) ? array_map('intval', $flagged) : array();

        if ($reason === 'refund') {
            $what = 'Order #' . intval($order_id) . ' had a refund' . ($refund_amount !== null ? ' of $' . number_format($refund_amount, 2) : '');
        } elseif ($reason === 'cancelled') {
            $what = 'Order #' . intval($order_id) . ' was cancelled after payment';
        } else {
            $what = 'Order #' . intval($order_id) . ' was refunded ($' . number_format((float) $order->get_total_refunded(), 2) . ')';
        }

        $tiers = self::get_tiers();
        $new = 0;
        foreach ($grants as $grant) {
            if (in_array(intval($grant->id), $flagged, true)) {
                continue;
            }
            $flagged[] = intval($grant->id);
            $new++;
            if (class_exists('TeamOversight_Log')) {
                $label = isset($tiers[$grant->tier]) ? $tiers[$grant->tier] : $grant->tier;
                $until = ($grant->end_date >= self::PERMANENT_FROM) ? 'no expiry' : $grant->end_date;
                TeamOversight_Log::add(
                    'membership_order_refunded',
                    $what . ' — it granted ' . $label . ' until ' . $until . ' (grant #' . intval($grant->id) . '). The membership is unchanged: review it under Grants to review on the Members page.',
                    array('user_id' => intval($grant->user_id), 'amount' => $refund_amount)
                );
            }
        }

        if ($new) {
            $order->update_meta_data(self::REVERSAL_FLAG_META, $flagged);
            $order->save_meta_data();
        }
        return $new;
    }

    /**
     * 1.86.0 (C23): an 'order'-mode grant (one per order of a session
     * product) is flagged when the order is refunded or cancelled, and on a
     * refund only once every line of that product in the order is fully
     * refunded (TeamOversight_Programs::refund_state(), from WooCommerce's
     * own refund objects): a part or amount-only refund flags nothing for
     * it, and the grant's end is never shortened. The same once-per-order
     * meta and log line as flag_line_grants().
     */
    private function flag_order_grants($order, $order_id, $reason, $refund_id = 0) {
        global $wpdb;

        $mode_items = $this->order_mode_items($order);
        if (empty($mode_items) || !class_exists('TeamOversight_Programs')) {
            return 0;
        }
        $products = array();
        foreach ($mode_items as $item_id => $product_id) {
            $products[$product_id][] = $item_id;
        }
        $summary = null;
        $flag_products = array();
        foreach ($products as $product_id => $item_ids) {
            if ($reason === 'refunded' || $reason === 'cancelled') {
                $flag_products[] = intval($product_id);
                continue;
            }
            if ($summary === null) {
                $summary = TeamOversight_Programs::refund_summary_for_order($order_id);
            }
            $all_full = true;
            foreach ($item_ids as $item_id) {
                $item = $order->get_item($item_id);
                if (!$item) {
                    continue;
                }
                $qty = max(1, intval($item->get_quantity()));
                $total = (float) $item->get_total() + (float) $item->get_total_tax();
                $refund = isset($summary['lines'][$item_id]) ? $summary['lines'][$item_id] : null;
                if (TeamOversight_Programs::refund_state($qty, $total, $refund) !== 'full') {
                    $all_full = false;
                    break;
                }
            }
            if ($all_full) {
                $flag_products[] = intval($product_id);
            }
        }
        if (empty($flag_products)) {
            return 0;
        }

        // 2.1.2: a grant that follows bookings (follow_end set) is never
        // flagged: follow_order() moves it and logs that instead.
        $not_followed = self::has_follow_columns() ? ' AND follow_end IS NULL' : '';
        $in = implode(',', array_fill(0, count($flag_products), '%d'));
        $grants = $wpdb->get_results($wpdb->prepare("
            SELECT id, user_id, tier, end_date FROM {$wpdb->prefix}team_memberships
            WHERE order_id = %d AND product_id IN ($in){$not_followed}
            ORDER BY id
        ", array_merge(array(intval($order_id)), $flag_products)));
        if (empty($grants)) {
            return 0;
        }

        $refund_amount = null;
        if ($refund_id) {
            $refund = wc_get_order($refund_id);
            if ($refund) {
                $refund_amount = abs((float) $refund->get_amount());
            }
        }
        $flagged = $order->get_meta(self::REVERSAL_FLAG_META, true);
        $flagged = is_array($flagged) ? array_map('intval', $flagged) : array();

        if ($reason === 'refund') {
            $what = 'Order #' . intval($order_id) . ' had a refund' . ($refund_amount !== null ? ' of $' . number_format($refund_amount, 2) : '');
        } elseif ($reason === 'cancelled') {
            $what = 'Order #' . intval($order_id) . ' was cancelled after payment';
        } else {
            $what = 'Order #' . intval($order_id) . ' was refunded ($' . number_format((float) $order->get_total_refunded(), 2) . ')';
        }

        $tiers = self::get_tiers();
        $new = 0;
        foreach ($grants as $grant) {
            if (in_array(intval($grant->id), $flagged, true)) {
                continue;
            }
            $flagged[] = intval($grant->id);
            $new++;
            if (class_exists('TeamOversight_Log')) {
                $label = isset($tiers[$grant->tier]) ? $tiers[$grant->tier] : $grant->tier;
                $until = ($grant->end_date >= self::PERMANENT_FROM) ? 'no expiry' : $grant->end_date;
                TeamOversight_Log::add(
                    'membership_order_refunded',
                    $what . ' — it granted ' . $label . ' until ' . $until . ' (grant #' . intval($grant->id) . '). The membership is unchanged: review it under Grants to review on the Members page.',
                    array('user_id' => intval($grant->user_id), 'amount' => $refund_amount)
                );
            }
        }

        if ($new) {
            $order->update_meta_data(self::REVERSAL_FLAG_META, $flagged);
            $order->save_meta_data();
        }
        return $new;
    }

    private function grant_exists_for_order_item($order_item_id) {
        global $wpdb;
        return (bool) $wpdb->get_var($wpdb->prepare("
            SELECT id FROM {$wpdb->prefix}team_memberships WHERE order_item_id = %d
        ", $order_item_id));
    }

    // ------------------------------------------------------------------
    // Grants that follow bookings (2.1.2, club decision 9 Dec 2026)
    // ------------------------------------------------------------------
    //
    // A club program's grant covers what the person is booked or
    // registered for: from 7 days before the first session or game night
    // to 28 days after the last, worked out again whenever that changes.
    // follow_start / follow_end hold the dates the site last set on such a
    // grant; NULL means it doesn't follow (every other grant). follow() is
    // the ONLY writer of a following grant's dates and of those two columns,
    // apart from the grant insert (handle_order()) and the backfill
    // (follow_adopt(), from follow_backfill() and the Social League's own).

    // Option: ids of the grants a backfill made follow (not autoloaded; grant
    // ids, never account ids). A backfill never takes one of them again, so a
    // grant later changed by hand (its follow columns NULL again) stays as set.
    const FOLLOW_ADOPTED_OPTION = 'team_oversight_follow_adopted';

    /** True once team_memberships has follow_start / follow_end (the 2.1.2 upgrade ran). */
    public static function has_follow_columns() {
        global $wpdb;
        if (!self::$follow_columns) {
            self::$follow_columns = !empty($wpdb->get_results("SHOW COLUMNS FROM {$wpdb->prefix}team_memberships LIKE 'follow_end'"));
        }
        return self::$follow_columns;
    }

    /** A real Y-m-d date. */
    private static function is_ymd($date) {
        return is_string($date) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $date, $m) && checkdate(intval($m[2]), intval($m[3]), intval($m[1]));
    }

    /** array(start, end) when $window holds exactly two real Y-m-d dates, the first not after the second; else null. */
    public static function window_dates($window) {
        if (!is_array($window) || count($window) !== 2) {
            return null;
        }
        $window = array_values($window);
        if (!self::is_ymd($window[0]) || !self::is_ymd($window[1]) || $window[0] > $window[1]) {
            return null;
        }
        return array($window[0], $window[1]);
    }

    private static function shift_days($ymd, $days) {
        return date('Y-m-d', strtotime($ymd . ' ' . ($days < 0 ? '-' : '+') . abs(intval($days)) . ' days'));
    }

    /**
     * Pure: the dates follow() gives a grant now running $start_date to
     * $end_date, for the window the bookings give ($window: array(start,
     * end), or null for nothing booked) on $today. A grant that has started
     * (start_date today or earlier) keeps its start; otherwise the window's
     * start. The end is the window's; with nothing booked the grant ends
     * yesterday, or the day before its start when it hasn't started (it then
     * covers nothing), and never later than it ends now.
     */
    public static function followed_dates($start_date, $end_date, $window, $today) {
        $started = $start_date <= $today;
        if ($window) {
            return array($started ? $start_date : $window[0], $window[1]);
        }
        return array($start_date, min($end_date, $started ? self::shift_days($today, -1) : self::shift_days($start_date, -1)));
    }

    /** "Associate Member from order #1234" (a grant with no order: its number). */
    private static function follow_grant_words($g) {
        $tiers = self::get_tiers();
        $label = isset($tiers[$g->tier]) ? $tiers[$g->tier] : (string) $g->tier;
        return $label . (intval($g->order_id) > 0 ? ' from order #' . intval($g->order_id) : ' (grant #' . intval($g->id) . ')');
    }

    private static function follow_day($ymd) {
        return date('j M Y', strtotime($ymd));
    }

    /** "3 Dec 2026 to 18 Apr 2027", or "nothing" for an end before the start. */
    private static function follow_span($start, $end) {
        return $end < $start ? 'nothing' : self::follow_day($start) . ' to ' . self::follow_day($end);
    }

    private static function follow_why($why) {
        $why = trim(rtrim(trim((string) $why), '.'));
        return $why === '' ? 'bookings changed' : $why;
    }

    /**
     * 2.1.2 check: order_item_id => array(start_date, end_date) of every
     * grant with an order line that follows its bookings and still runs
     * (ends today or later, not before its start). Read only, one query.
     * The Social League's hourly retry uses it, so the league never names
     * this table. Empty before the 2.1.2 upgrade.
     */
    public static function running_followed_items() {
        global $wpdb;
        if (!self::has_follow_columns()) {
            return array();
        }
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT order_item_id, start_date, end_date FROM {$wpdb->prefix}team_memberships
            WHERE follow_start IS NOT NULL AND follow_end IS NOT NULL AND end_date >= %s AND end_date >= start_date AND order_item_id > 0
        ", current_time('Y-m-d')));
        $out = array();
        foreach ((array) $rows as $row) {
            $out[intval($row->order_item_id)] = array((string) $row->start_date, (string) $row->end_date);
        }
        return $out;
    }

    /**
     * The grant an order line made (the Social League's regos find their
     * club grant by it), read only: id, user_id, tier, start_date,
     * end_date, order_id, order_item_id, product_id, follow_start and
     * follow_end (both null before the 2.1.2 upgrade). Null when none.
     */
    public static function grant_for_order_item($order_item_id) {
        global $wpdb;
        $order_item_id = intval($order_item_id);
        if ($order_item_id <= 0) {
            return null;
        }
        $cols = 'id, user_id, tier, start_date, end_date, order_id, order_item_id, product_id' . (self::has_follow_columns() ? ', follow_start, follow_end' : ', NULL AS follow_start, NULL AS follow_end');
        $row = $wpdb->get_row($wpdb->prepare("SELECT {$cols} FROM {$wpdb->prefix}team_memberships WHERE order_item_id = %d", $order_item_id));
        return $row ? $row : null;
    }

    /**
     * The ONE writer of a following grant's dates (2.1.2). $start / $end:
     * the window the bookings give now (two Y-m-d dates), or both null (or
     * '') for nothing booked; anything else writes nothing ('left'). $why
     * ends the log line ("Social League season dates"). Under the named lock
     * FOLLOW_LOCK_PREFIX + id (FOLLOW_LOCK_WAIT seconds; not granted:
     * 'busy', nothing written, and the next event or daily pass tries
     * again), with a fresh read:
     *  - follow columns NULL: it doesn't follow, 'left', no log line;
     *  - dates not its follow columns: changed by hand (Revoke all, say). Both
     *    columns become NULL, ONE membership_follow_left line, 'left'; every
     *    later call finds NULL and stays quiet;
     *  - ended (end_date before today): 'left', quietly, unless $revive (a
     *    cancelled order paid again, a league rego given back: the only
     *    things that bring an ended grant back);
     *  - followed_dates(): the same dates 'same'; else start, end and both
     *    follow columns written together (compare-and-set), ONE
     *    membership_followed line, sync_user_roles(), 'moved'.
     */
    public static function follow($grant_id, $start, $end, $why, $revive = false) {
        global $wpdb;
        $grant_id = intval($grant_id);
        if ($grant_id <= 0 || !self::has_follow_columns()) {
            return 'left';
        }
        $nothing = ($start === null || $start === '') && ($end === null || $end === '');
        $window = $nothing ? null : self::window_dates(array($start, $end));
        if (!$nothing && !$window) {
            return 'left';
        }
        $lock = self::FOLLOW_LOCK_PREFIX . $grant_id;
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::FOLLOW_LOCK_WAIT)) !== '1') {
            return 'busy';
        }
        try {
            list($result, $user_id) = self::follow_locked($grant_id, $window, self::follow_why($why), $revive === true);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        if ($result === 'moved' && $user_id > 0) {
            (new self())->sync_user_roles($user_id);
        }
        return $result;
    }

    /** follow()'s body, inside the grant's lock: array(result, user id whose roles to sync). */
    private static function follow_locked($grant_id, $window, $why, $revive) {
        global $wpdb;
        $table = $wpdb->prefix . 'team_memberships';
        $g = $wpdb->get_row($wpdb->prepare("SELECT id, user_id, tier, start_date, end_date, order_id, follow_start, follow_end FROM {$table} WHERE id = %d", $grant_id));
        if (!$g || $g->follow_start === null || $g->follow_end === null) {
            return array('left', 0);
        }
        if ($g->start_date !== $g->follow_start || $g->end_date !== $g->follow_end) {
            $cleared = $wpdb->query($wpdb->prepare("UPDATE {$table} SET follow_start = NULL, follow_end = NULL WHERE id = %d AND follow_start = %s AND follow_end = %s", $grant_id, $g->follow_start, $g->follow_end));
            if ($cleared && class_exists('TeamOversight_Log')) {
                TeamOversight_Log::add(
                    'membership_follow_left',
                    self::follow_grant_words($g) . ' was changed by hand (it covers ' . self::follow_span($g->start_date, $g->end_date) . '; the site last set ' . self::follow_span($g->follow_start, $g->follow_end) . '), so it is left as it is and no longer moves with bookings: ' . $why . '.',
                    array('user_id' => intval($g->user_id))
                );
            }
            return array('left', 0);
        }
        $today = current_time('Y-m-d');
        // Ended (it ran out, or it covers nothing: a grant that hadn't started when nothing was left
        // booked ends the day before its start, which may still be on or after today). Only the order
        // paid again (follow_paid_order(), the league's restore_cancelled()) brings it back, never the
        // daily pass or a reopened order that nobody has paid (2.1.2 check).
        if (($g->end_date < $today || $g->end_date < $g->start_date) && !$revive) {
            return array('left', 0);
        }
        list($new_start, $new_end) = self::followed_dates($g->start_date, $g->end_date, $window, $today);
        if ($new_start === $g->start_date && $new_end === $g->end_date) {
            return array('same', 0);
        }
        $written = $wpdb->query($wpdb->prepare("
            UPDATE {$table} SET start_date = %s, end_date = %s, follow_start = %s, follow_end = %s
            WHERE id = %d AND start_date = %s AND end_date = %s AND follow_start = %s AND follow_end = %s
        ", $new_start, $new_end, $new_start, $new_end, $grant_id, $g->start_date, $g->end_date, $g->follow_start, $g->follow_end));
        if (!$written) {
            return array('busy', 0); // changed since the read (a hand change without the lock): the next call sees it
        }
        if (class_exists('TeamOversight_Log')) {
            if ($new_end < $new_start) {
                $now = ' now covers nothing';
            } else {
                $now = ' now runs ' . self::follow_span($new_start, $new_end);
            }
            if ($g->end_date < $g->start_date) {
                $was = 'it covered nothing';
            } elseif ($new_start === $g->start_date) {
                $was = 'was to ' . self::follow_day($g->end_date);
            } else {
                $was = 'was ' . self::follow_span($g->start_date, $g->end_date);
            }
            TeamOversight_Log::add('membership_followed', self::follow_grant_words($g) . $now . ' (' . $was . '): ' . $why . '.', array('user_id' => intval($g->user_id)));
        }
        return array('moved', intval($g->user_id));
    }

    /**
     * A club program's grant on an order follows the order's sessions
     * (2.1.2): the grant flag_order_grants() finds (team_memberships by
     * order_id and product_id), the session dates (line_session_date()) of
     * that product's lines not fully refunded (TeamOversight_Programs::
     * refund_state() over refund_summary_for_order(), as flag_order_grants()
     * reads them), the window from grant_window(); an order Refunded or
     * Cancelled has nothing booked. Then follow() (moved, same, left, busy;
     * 'left' too when there is no such grant or order).
     */
    public static function follow_order($order_id, $product_id, $why, $revive = false) {
        global $wpdb;
        $order_id = intval($order_id);
        $product_id = intval($product_id);
        if ($order_id <= 0 || $product_id <= 0 || !function_exists('wc_get_order') || !class_exists('TeamOversight_Program_Booking') || !self::has_follow_columns()) {
            return 'left';
        }
        $grant_id = intval($wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}team_memberships WHERE order_id = %d AND product_id = %d ORDER BY id LIMIT 1", $order_id, $product_id)));
        if (!$grant_id) {
            return 'left';
        }
        $order = wc_get_order($order_id);
        if (!$order || !is_a($order, 'WC_Order')) {
            return 'left';
        }
        $window = self::order_window($order, $product_id);
        if ($window === false) {
            return 'left';
        }
        return self::follow($grant_id, $window ? $window[0] : null, $window ? $window[1] : null, $why, $revive);
    }

    /**
     * What an order's lines of a product still book: array(start, end)
     * from grant_window(), null for nothing booked (the order Refunded or
     * Cancelled, or every line fully refunded), false when it can't be
     * worked out (lines with no session date and no membership term).
     */
    private static function order_window($order, $product_id) {
        if ($order->has_status(array('refunded', 'cancelled'))) {
            return null;
        }
        $summary = null;
        $dates = array();
        $kept = 0;
        foreach ($order->get_items() as $item_id => $item) {
            if (!method_exists($item, 'get_product_id') || intval($item->get_product_id()) !== intval($product_id)) {
                continue;
            }
            if (class_exists('TeamOversight_Programs')) {
                if ($summary === null) {
                    $summary = TeamOversight_Programs::refund_summary_for_order($order->get_id());
                }
                $qty = max(1, intval($item->get_quantity()));
                $total = (float) $item->get_total() + (float) $item->get_total_tax();
                $refund = isset($summary['lines'][intval($item_id)]) ? $summary['lines'][intval($item_id)] : null;
                if (TeamOversight_Programs::refund_state($qty, $total, $refund) === 'full') {
                    continue;
                }
            }
            $kept++;
            $date = TeamOversight_Program_Booking::line_session_date($item);
            if ($date !== '') {
                $dates[] = $date;
            }
        }
        if ($kept === 0) {
            return null;
        }
        $months = 0;
        if (empty($dates)) {
            $mapping = (new self())->get_product_mapping(intval($product_id));
            $months = $mapping ? intval($mapping['months']) : 0;
            if ($months <= 0) {
                return false;
            }
        }
        $paid = $order->get_date_paid() ? $order->get_date_paid() : $order->get_date_created();
        $paid_ymd = $paid ? $paid->date('Y-m-d') : current_time('Y-m-d');
        return TeamOversight_Program_Booking::grant_window($dates, $paid_ymd, $months);
    }

    /** follow_order() for each order-mode product on the order: product id => result. */
    private static function follow_order_products($order_id, $why, $revive = false) {
        $out = array();
        if (!function_exists('wc_get_order') || !class_exists('TeamOversight_Program_Booking') || !self::has_follow_columns()) {
            return $out;
        }
        $order = wc_get_order(intval($order_id));
        if (!$order || !is_a($order, 'WC_Order')) {
            return $out;
        }
        foreach ($order->get_items() as $item) {
            $product_id = method_exists($item, 'get_product_id') ? intval($item->get_product_id()) : 0;
            if ($product_id > 0 && !isset($out[$product_id]) && TeamOversight_Program_Booking::grant_mode($product_id) === 'order') {
                $out[$product_id] = self::follow_order($order->get_id(), $product_id, $why, $revive);
            }
        }
        return $out;
    }

    /** woocommerce_order_refunded (20): a session line fully refunded moves the grant; a part refund moves nothing. */
    public static function follow_refunded_order($order_id, $refund_id = 0) {
        return self::follow_order_products($order_id, 'a refund on the order');
    }

    /** woocommerce_order_status_refunded / _cancelled (20): nothing is booked, so the grant ends. */
    public static function follow_reversed_order($order_id) {
        $order = function_exists('wc_get_order') ? wc_get_order(intval($order_id)) : false;
        $cancelled = $order && is_a($order, 'WC_Order') && $order->has_status('cancelled');
        return self::follow_order_products($order_id, $cancelled ? 'the order was cancelled' : 'the order was refunded');
    }

    /**
     * woocommerce_order_status_processing / _completed (20, after
     * handle_order() at 10): a grant that already exists goes back to what
     * its sessions give (a cancelled order paid again; a grant handle_order()
     * has just made answers 'same').
     */
    public static function follow_paid_order($order_id) {
        return self::follow_order_products($order_id, 'the order is paid', true);
    }

    /**
     * The daily pass (CRON_HOOK, 15): follow_order() for every order-mode
     * grant still running (end_date today or later) whose follow columns are
     * set, so anything a 'busy' answer or a failed call missed is caught. The
     * Social League's grants are its own hourly job's. Returns how many moved.
     */
    public static function follow_daily() {
        global $wpdb;
        if (!class_exists('TeamOversight_Program_Booking') || !self::has_follow_columns()) {
            return 0;
        }
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT order_id, product_id FROM {$wpdb->prefix}team_memberships
            WHERE follow_start IS NOT NULL AND follow_end IS NOT NULL AND end_date >= %s AND end_date >= start_date AND order_id > 0 AND product_id > 0
            GROUP BY order_id, product_id
            ORDER BY order_id, product_id
        ", current_time('Y-m-d')));
        $modes = array();
        $moved = 0;
        foreach ((array) $rows as $row) {
            $product_id = intval($row->product_id);
            if (!isset($modes[$product_id])) {
                $modes[$product_id] = TeamOversight_Program_Booking::grant_mode($product_id);
            }
            if ($modes[$product_id] !== 'order') {
                continue;
            }
            if (self::follow_order(intval($row->order_id), $product_id, 'the daily check of the bookings') === 'moved') {
                $moved++;
            }
        }
        return $moved;
    }

    /**
     * The backfill's one writer (2.1.2): a grant still running whose follow
     * columns are NULL starts following, its follow columns set to its
     * current dates, under follow()'s lock (compare-and-set) and recorded in
     * FOLLOW_ADOPTED_OPTION. Returns 'adopted', 'following' (it already
     * follows), 'left' (no such grant, ended, or a backfill made it follow
     * before and it was changed by hand since: it stays as set) or 'busy'.
     * follow() then moves it.
     */
    public static function follow_adopt($grant_id) {
        global $wpdb;
        $grant_id = intval($grant_id);
        if ($grant_id <= 0 || !self::has_follow_columns()) {
            return 'left';
        }
        $lock = self::FOLLOW_LOCK_PREFIX . $grant_id;
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::FOLLOW_LOCK_WAIT)) !== '1') {
            return 'busy';
        }
        try {
            $table = $wpdb->prefix . 'team_memberships';
            $g = $wpdb->get_row($wpdb->prepare("SELECT id, start_date, end_date, follow_start, follow_end FROM {$table} WHERE id = %d", $grant_id));
            if (!$g || $g->end_date < current_time('Y-m-d')) {
                return 'left';
            }
            if ($g->follow_start !== null || $g->follow_end !== null) {
                return 'following';
            }
            $adopted = get_option(self::FOLLOW_ADOPTED_OPTION, array());
            $adopted = is_array($adopted) ? array_map('intval', $adopted) : array();
            if (in_array($grant_id, $adopted, true)) {
                return 'left';
            }
            $set = $wpdb->query($wpdb->prepare("
                UPDATE {$table} SET follow_start = start_date, follow_end = end_date
                WHERE id = %d AND follow_start IS NULL AND follow_end IS NULL AND start_date = %s AND end_date = %s
            ", $grant_id, $g->start_date, $g->end_date));
            if (!$set) {
                return 'busy';
            }
            $adopted[] = $grant_id;
            update_option(self::FOLLOW_ADOPTED_OPTION, array_values(array_unique($adopted)), false);
            return 'adopted';
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * 2.1.2 backfill, run by wp eval with the club's go: every order-mode
     * grant still running whose follow columns are NULL (League grants are
     * the league's own backfill). The dry run ($apply false) writes nothing
     * and lists each grant, ids and dates only:
     * "grant G order O: now START..END -> START..END". Applied:
     * follow_adopt() then follow_order(), the line ending with the result.
     * Idempotent: a grant it took follows, so a second run doesn't find it.
     * $only (grant ids) limits the run to those grants (the tests: staging's
     * own grants are never touched); empty = every grant. Returns
     * array(lines, grants, adopted, moved, same, left, busy).
     */
    public static function follow_backfill($apply = false, $only = array()) {
        global $wpdb;
        $report = array('lines' => array(), 'grants' => 0, 'adopted' => 0, 'moved' => 0, 'same' => 0, 'left' => 0, 'busy' => 0);
        if (!function_exists('wc_get_order') || !class_exists('TeamOversight_Program_Booking') || !self::has_follow_columns()) {
            $report['lines'][] = 'Nothing to do: the follow columns or WooCommerce are not there.';
            return $report;
        }
        $today = current_time('Y-m-d');
        $only = array_values(array_filter(array_map('intval', (array) $only)));
        $only_sql = $only ? ' AND id IN (' . implode(',', $only) . ')' : '';
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT id, order_id, product_id, start_date, end_date FROM {$wpdb->prefix}team_memberships
            WHERE follow_start IS NULL AND follow_end IS NULL AND end_date >= %s AND order_id > 0 AND product_id > 0{$only_sql}
            ORDER BY id
        ", $today));
        $adopted = get_option(self::FOLLOW_ADOPTED_OPTION, array());
        $adopted = is_array($adopted) ? array_map('intval', $adopted) : array();
        $modes = array();
        $range = function ($start, $end) {
            return $start . '..' . $end;
        };
        foreach ((array) $rows as $row) {
            $product_id = intval($row->product_id);
            if (!isset($modes[$product_id])) {
                $modes[$product_id] = TeamOversight_Program_Booking::grant_mode($product_id);
            }
            if ($modes[$product_id] !== 'order' || in_array(intval($row->id), $adopted, true)) {
                continue;
            }
            $report['grants']++;
            $head = 'grant ' . intval($row->id) . ' order ' . intval($row->order_id) . ': now ' . $range($row->start_date, $row->end_date) . ' -> ';
            $order = wc_get_order(intval($row->order_id));
            $window = ($order && is_a($order, 'WC_Order')) ? self::order_window($order, $product_id) : false;
            if ($window === false) {
                $report['lines'][] = $head . 'unchanged (its bookings can\'t be read)';
                continue;
            }
            list($after_start, $after_end) = self::followed_dates($row->start_date, $row->end_date, $window, $today);
            if (!$apply) {
                $report['lines'][] = $head . $range($after_start, $after_end);
                continue;
            }
            $took = self::follow_adopt(intval($row->id));
            if ($took !== 'adopted') {
                $report[$took === 'busy' ? 'busy' : 'left']++;
                $report['lines'][] = $head . 'unchanged (' . $took . ')';
                continue;
            }
            $report['adopted']++;
            $result = self::follow_order(intval($row->order_id), $product_id, 'the bookings, when it started following them');
            $report[isset($report[$result]) ? $result : 'left']++;
            $g = $wpdb->get_row($wpdb->prepare("SELECT start_date, end_date FROM {$wpdb->prefix}team_memberships WHERE id = %d", intval($row->id)));
            $report['lines'][] = $head . ($g ? $range($g->start_date, $g->end_date) : '?') . ' (' . $result . ')';
        }
        if (!$report['lines']) {
            $report['lines'][] = 'No club program grant to backfill.';
        }
        return $report;
    }

    // ------------------------------------------------------------------
    // Grants
    // ------------------------------------------------------------------

    public function insert_grant($data) {
        global $wpdb;

        $defaults = array(
            'user_id' => 0,
            'tier' => '',
            'start_date' => current_time('Y-m-d'),
            'end_date' => '',
            'source' => 'manual',
            'order_id' => null,
            'order_item_id' => null,
            'product_id' => null,
            'granted_by' => null,
            'note' => '',
        );
        // 2.1.2: follow_start / follow_end are written only as a pair of
        // real dates equal to the grant's own (a grant that follows
        // bookings starts out holding the dates the site set), and only once
        // the columns exist; anything else leaves them NULL.
        $follow_pair = array(
            isset($data['follow_start']) ? $data['follow_start'] : null,
            isset($data['follow_end']) ? $data['follow_end'] : null,
        );
        unset($data['follow_start'], $data['follow_end']);
        $data = array_merge($defaults, $data);
        $follow = array();
        if (self::window_dates($follow_pair) && $follow_pair[0] === $data['start_date'] && $follow_pair[1] === $data['end_date'] && self::has_follow_columns()) {
            $follow = array('follow_start' => $follow_pair[0], 'follow_end' => $follow_pair[1]);
        }

        if (!$data['user_id'] || !array_key_exists($data['tier'], self::get_tiers()) || !$data['end_date']) {
            return false;
        }

        // Status BEFORE the grant, so the log can say what actually changed.
        $prev_tier = $this->get_active_tier(intval($data['user_id']));

        $formats = array('%d', '%s', '%s', '%s', '%s', '%d', '%d', '%d', '%d', '%s');
        if ($follow) {
            $formats[] = '%s';
            $formats[] = '%s';
        }
        $ok = $wpdb->insert(
            $wpdb->prefix . 'team_memberships',
            $data + $follow,
            $formats
        ) !== false;

        if ($ok && class_exists('TeamOversight_Log')) {
            $tiers = self::get_tiers();
            $tier_label = isset($tiers[$data['tier']]) ? $tiers[$data['tier']] : $data['tier'];
            $end_display = ($data['end_date'] >= self::PERMANENT_FROM) ? 'no expiry' : $data['end_date'];
            $today = current_time('Y-m-d');
            $active_now = ($data['start_date'] <= $today && $data['end_date'] >= $today);
            $rank = array(self::TIER_LIFE => 3, self::TIER_FULL => 2, self::TIER_ASSOCIATE => 1);
            $new_rank = isset($rank[$data['tier']]) ? $rank[$data['tier']] : 0;
            $prev_rank = ($prev_tier && isset($rank[$prev_tier])) ? $rank[$prev_tier] : 0;

            $suffix = ' (' . $data['source'] . ')' . ($data['note'] ? ' — ' . $data['note'] : '');
            if (!$active_now) {
                $type = 'membership_granted';
                $message = $tier_label . ' recorded for ' . $data['start_date'] . ' → ' . $end_display . $suffix;
            } elseif ($prev_rank === 0) {
                $type = 'membership_granted';
                $message = $tier_label . ' granted until ' . $end_display . $suffix;
            } elseif ($new_rank > $prev_rank) {
                $type = 'membership_upgraded';
                $message = 'Upgraded ' . $tiers[$prev_tier] . ' → ' . $tier_label . ' until ' . $end_display . $suffix;
            } elseif ($new_rank === $prev_rank) {
                $type = 'membership_extended';
                $message = $tier_label . ' extended until ' . $end_display . $suffix;
            } else {
                $type = 'membership_granted';
                $message = $tier_label . ' granted until ' . $end_display . ' (current ' . $tiers[$prev_tier] . ' status unchanged)' . $suffix;
            }

            TeamOversight_Log::add($type, $message, array('user_id' => intval($data['user_id'])));
        }
        return $ok;
    }

    /**
     * The end date of the Full Membership a team assignment grants: 1 April
     * of the year after the season — so a 2027 VVL player stays a member
     * until the 2028 teams are finalised just before April 2028.
     */
    public static function assignment_grant_end($season) {
        return (intval($season) + 1) . '-04-01';
    }

    /**
     * Being on a team makes you a Full Member for that season and up to
     * the next season's teams: everyone with an active assignment (any role
     * — player, training only, coach, assistant coach, team manager) for
     * the current season or later gets a full grant running to 1 April of
     * the following year (assignment_grant_end). Deduped by source + end
     * date, so role changes and re-adds never double-grant; removing
     * someone from a team never claws the membership back.
     */
    public function sync_assignment_grants() {
        global $wpdb;

        $year = wp_date('Y');
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT COALESCE(NULLIF(a.user_id, 0), u.ID) AS user_id, a.season
            FROM {$wpdb->prefix}team_assignments a
            LEFT JOIN {$wpdb->users} u ON u.user_email = a.email
            LEFT JOIN {$wpdb->prefix}team_memberships m
                ON m.user_id = COALESCE(NULLIF(a.user_id, 0), u.ID)
                AND m.source = 'assignment'
                AND m.end_date = CONCAT(CAST(a.season AS UNSIGNED) + 1, '-04-01')
            WHERE a.is_active = 1 AND a.season >= %s AND m.id IS NULL
        ", $year));

        $granted = array();
        foreach ($rows as $row) {
            $user_id = intval($row->user_id);
            if (!$user_id || !preg_match('/^\d{4}$/', (string) $row->season)) {
                continue;
            }
            $ok = $this->insert_grant(array(
                'user_id' => $user_id,
                'tier' => self::TIER_FULL,
                'start_date' => current_time('Y-m-d'),
                'end_date' => self::assignment_grant_end($row->season),
                'source' => 'assignment',
                'note' => 'Team assignment ' . $row->season,
            ));
            if ($ok) {
                $granted[$user_id] = true;
            }
        }

        foreach (array_keys($granted) as $uid) {
            $this->sync_user_roles(intval($uid));
        }
        return count($granted);
    }

    /**
     * One-off (1.67.0): team grants used to end on 31 Dec of the season
     * year. Move every still-running one to 1 April of the following year
     * (the new rule), logged per person. Expired grants are left alone.
     * Returns how many grants moved.
     */
    public static function extend_assignment_grants_to_april() {
        global $wpdb;
        $table = $wpdb->prefix . 'team_memberships';
        $grants = $wpdb->get_results($wpdb->prepare("
            SELECT id, user_id, end_date FROM $table
            WHERE source = 'assignment' AND MONTH(end_date) = 12 AND DAY(end_date) = 31 AND end_date >= %s
        ", current_time('Y-m-d')));
        foreach ($grants as $g) {
            $new_end = self::assignment_grant_end(substr($g->end_date, 0, 4));
            $wpdb->update($table, array('end_date' => $new_end), array('id' => $g->id), array('%s'), array('%d'));
            if (class_exists('TeamOversight_Log')) {
                TeamOversight_Log::add('membership_extended', 'Full Member (team assignment) extended from ' . date('j M Y', strtotime($g->end_date)) . ' to ' . date('j M Y', strtotime($new_end)) . ' — team memberships now run until the next season\'s teams are finalised', array('user_id' => intval($g->user_id)));
            }
        }
        return count($grants);
    }

    /**
     * Fire the assignment-grant sync right after any Team Oversight /
     * Club Membership admin POST, so new team members become Full Members
     * immediately without coupling to every assignment call site. The
     * daily cron is the catch-all for anything else.
     */
    public function maybe_sync_after_admin_change() {
        if (!is_admin() || empty($_POST) || !current_user_can('manage_options')) {
            return;
        }
        $page = isset($_GET['page']) ? sanitize_key(wp_unslash($_GET['page'])) : '';
        if (strpos($page, 'team-oversight') !== 0 && strpos($page, 'club-membership') !== 0) {
            return;
        }
        $this->sync_assignment_grants();
    }

    public function grant_manual($user_id, $tier, $end_date, $note = '') {
        $ok = $this->insert_grant(array(
            'user_id' => $user_id,
            'tier' => $tier,
            'end_date' => $end_date,
            'source' => 'manual',
            'granted_by' => get_current_user_id(),
            'note' => $note,
        ));

        if ($ok) {
            $this->sync_user_roles($user_id);
        }
        return $ok;
    }

    /**
     * Active team assignments that would give the person Full Membership
     * straight back after a revoke: sync_assignment_grants() re-grants for
     * every active assignment in the current season or later (at the end of
     * the admin request, and daily). Matched the way that sync matches a
     * row to an account: its user_id, or its email when it has none.
     * Returns rows of (team, season), latest season last.
     */
    public function get_revoke_blockers($user_id) {
        global $wpdb;

        $user = get_userdata($user_id);
        if (!$user) {
            return array();
        }
        return $wpdb->get_results($wpdb->prepare("
            SELECT DISTINCT team, season FROM {$wpdb->prefix}team_assignments
            WHERE is_active = 1 AND season >= %s
                AND (user_id = %d OR ((user_id IS NULL OR user_id = 0) AND email = %s))
            ORDER BY season, team
        ", wp_date('Y'), intval($user_id), $user->user_email));
    }

    /**
     * End all active grants for a user (sets end_date to yesterday) and
     * strips their tier roles. Dates are the site's, like the grants'.
     */
    public function revoke_all($user_id) {
        global $wpdb;

        $prev_tier = $this->get_active_tier($user_id);

        $today = current_time('Y-m-d');
        $wpdb->query($wpdb->prepare("
            UPDATE {$wpdb->prefix}team_memberships
            SET end_date = %s
            WHERE user_id = %d AND end_date >= %s
        ", date('Y-m-d', strtotime($today . ' -1 day')), $user_id, $today));

        if (class_exists('TeamOversight_Log')) {
            $tiers = self::get_tiers();
            TeamOversight_Log::add(
                'membership_revoked',
                ($prev_tier && isset($tiers[$prev_tier]) ? $tiers[$prev_tier] . ' revoked' : 'Memberships revoked') . ' — all active grants ended',
                array('user_id' => intval($user_id))
            );
        }

        // Revoking also overrides any role left over from the stop-gap
        // snippet, so strip tier roles even if the user had no ledger rows.
        $user = get_userdata($user_id);
        if ($user) {
            $user->remove_role(self::TIER_LIFE);
            $user->remove_role(self::TIER_FULL);
            $user->remove_role(self::TIER_ASSOCIATE);
        }
    }

    /**
     * Highest active tier from the ledger, or null. "Today" is the site's
     * date (grants are dated in site time; the database clock may be UTC).
     */
    public function get_active_tier($user_id) {
        global $wpdb;

        $today = current_time('Y-m-d');
        $tiers = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT tier FROM {$wpdb->prefix}team_memberships
            WHERE user_id = %d AND start_date <= %s AND end_date >= %s
        ", $user_id, $today, $today));

        if (in_array(self::TIER_LIFE, $tiers, true)) {
            return self::TIER_LIFE;
        }
        if (in_array(self::TIER_FULL, $tiers, true)) {
            return self::TIER_FULL;
        }
        if (in_array(self::TIER_ASSOCIATE, $tiers, true)) {
            return self::TIER_ASSOCIATE;
        }
        return null;
    }

    /**
     * For other plugins (e.g. Reds Social League): the last day of the
     * unbroken run of grants of these tiers covering $date — 'YYYY-MM-DD',
     * or null when none covers it. Back-to-back grants (one ending the day
     * before the next starts) count as one run. Read-only.
     */
    public static function covered_until($user_id, $tiers, $date = null) {
        global $wpdb;
        $tiers = array_values(array_intersect((array) $tiers, array_keys(self::get_tiers())));
        if (!$user_id || empty($tiers)) {
            return null;
        }
        $date = $date ?: current_time('Y-m-d');
        $in = implode(',', array_fill(0, count($tiers), '%s'));
        $grants = $wpdb->get_results($wpdb->prepare("
            SELECT start_date, end_date FROM {$wpdb->prefix}team_memberships
            WHERE user_id = %d AND tier IN ($in) AND end_date >= %s
            ORDER BY start_date
        ", array_merge(array($user_id), $tiers, array($date))));

        $until = null;
        foreach ($grants as $g) {
            if ($until === null) {
                if ($g->start_date <= $date) {
                    $until = $g->end_date;
                }
            } elseif ($g->start_date <= date('Y-m-d', strtotime($until . ' +1 day'))) {
                $until = max($until, $g->end_date);
            }
        }
        return $until;
    }

    // ------------------------------------------------------------------
    // Role sync
    // ------------------------------------------------------------------

    /**
     * Make the user's tier roles match their ledger status.
     *
     * IMPORTANT: users with no ledger rows at all are left untouched — their
     * roles may come from the stop-gap snippet and must survive until the
     * purchase-history seeding has been run.
     */
    public function sync_user_roles($user_id) {
        global $wpdb;

        $has_grants = (bool) $wpdb->get_var($wpdb->prepare("
            SELECT id FROM {$wpdb->prefix}team_memberships WHERE user_id = %d LIMIT 1
        ", $user_id));

        if (!$has_grants) {
            return;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            return;
        }

        $active_tier = $this->get_active_tier($user_id);

        $removed = array();
        foreach (array_keys(self::get_tiers()) as $tier) {
            if ($tier === $active_tier) {
                if (!in_array($tier, (array) $user->roles, true)) {
                    $user->add_role($tier);
                }
            } else {
                if (in_array($tier, (array) $user->roles, true)) {
                    $user->remove_role($tier);
                    $removed[] = $tier;
                }
            }
        }

        // Lost their last tier without gaining another = membership lapsed.
        // Only fires on the transition (role already gone next run), so the
        // daily cron logs each expiry exactly once.
        if ($active_tier === null && !empty($removed) && class_exists('TeamOversight_Log')) {
            $tiers = self::get_tiers();
            $labels = array();
            foreach ($removed as $tier) {
                $labels[] = isset($tiers[$tier]) ? $tiers[$tier] : $tier;
            }
            $last_end = $wpdb->get_var($wpdb->prepare("
                SELECT MAX(end_date) FROM {$wpdb->prefix}team_memberships WHERE user_id = %d
            ", $user_id));
            TeamOversight_Log::add(
                'membership_expired',
                implode(', ', $labels) . ' lapsed' . ($last_end ? ' (last grant ended ' . $last_end . ')' : ''),
                array('user_id' => intval($user_id))
            );
        }
    }

    /**
     * Daily cron: re-sync everyone who has ledger rows, which demotes
     * members whose last grant has expired.
     */
    public function sync_all_users() {
        global $wpdb;

        $user_ids = $wpdb->get_col("
            SELECT DISTINCT user_id FROM {$wpdb->prefix}team_memberships
        ");

        foreach ($user_ids as $user_id) {
            $this->sync_user_roles(intval($user_id));
        }
    }

    // ------------------------------------------------------------------
    // Seeding from purchase history
    // ------------------------------------------------------------------

    /**
     * Convert this calendar year's qualifying purchases into ledger grants
     * with real start/end dates, using the same category rules as the
     * stop-gap role-assignment snippet:
     *   FULL (12 months): Player Fees, VVL Registration, YSL Registration,
     *     Training Only Fees, Supporter Fees, or "Membership Payment Plan" items
     *   ASSOCIATE (3 months): Programs - Training Fees, Reds Social Competition,
     *     Events/Tournaments (except Trivia)
     *
     * Only paid orders count: processing/completed, never refund records
     * (the analytics lookup also holds failed, cancelled and refunded
     * orders, and refunds as rows of their own). Grants an earlier run made
     * from such orders are left alone; the Members page lists them under
     * Grants to review.
     *
     * Idempotent: order items that already have a grant are skipped.
     * Returns a report array; pass $apply = false for a dry run.
     */
    public function seed_from_purchases($apply = false) {
        global $wpdb;

        $year = wp_date('Y');
        $start = $year . '-01-01';
        $end = ((int) $year + 1) . '-01-01';

        $full_cats = array('Player Fees', 'VVL Registration', 'YSL Registration', 'Training Only Fees', 'Supporter Fees');
        $assoc_cats = array('Programs - Training Fees', 'Reds Social Competition');

        $items = $wpdb->get_results($wpdb->prepare("
            SELECT opl.order_item_id,
                MAX(cl.user_id) AS user_id,
                MAX(opl.order_id) AS order_id,
                MAX(opl.product_id) AS product_id,
                MAX(DATE(opl.date_created)) AS purchase_date,
                MAX(oi.order_item_name) AS order_item_name,
                GROUP_CONCAT(DISTINCT t.name SEPARATOR '||') AS categories
            FROM {$wpdb->prefix}wc_order_product_lookup opl
            JOIN {$wpdb->prefix}wc_order_stats os ON os.order_id = opl.order_id
                AND os.parent_id = 0 AND os.status IN ('wc-processing', 'wc-completed')
            JOIN {$wpdb->prefix}woocommerce_order_items oi ON oi.order_item_id = opl.order_item_id
            JOIN {$wpdb->prefix}wc_customer_lookup cl ON cl.customer_id = opl.customer_id
            LEFT JOIN {$wpdb->term_relationships} tr ON tr.object_id = opl.product_id
            LEFT JOIN {$wpdb->term_taxonomy} tt ON tt.term_taxonomy_id = tr.term_taxonomy_id AND tt.taxonomy = 'product_cat'
            LEFT JOIN {$wpdb->terms} t ON t.term_id = tt.term_id
            WHERE opl.date_created >= %s AND opl.date_created < %s
                AND cl.user_id IS NOT NULL AND cl.user_id > 0
            GROUP BY opl.order_item_id
        ", $start, $end));

        $report = array(
            'year' => $year,
            'mode' => $apply ? 'apply' : 'dry-run',
            'full' => 0,
            'associate' => 0,
            'skipped_existing' => 0,
            'sample' => array(),
            'affected_users' => array(),
        );

        foreach ($items as $item) {
            $cats = $item->categories ? explode('||', $item->categories) : array();

            $tier = null;
            $months = 0;
            if (array_intersect($cats, $full_cats) || stripos($item->order_item_name, 'Membership Payment Plan') !== false) {
                $tier = self::TIER_FULL;
                $months = 12;
            } elseif (array_intersect($cats, $assoc_cats)
                || (in_array('Events/Tournaments', $cats, true) && stripos($item->order_item_name, 'Trivia') === false)) {
                $tier = self::TIER_ASSOCIATE;
                $months = 3;
            }

            if (!$tier) {
                continue;
            }

            // 1.86.0 (C14): a session product's one grant per order comes from handle_order(), never per line.
            if (class_exists('TeamOversight_Program_Booking') && TeamOversight_Program_Booking::grant_mode(intval($item->product_id)) === 'order') {
                $report['skipped_existing']++;
                continue;
            }

            if ($this->grant_exists_for_order_item($item->order_item_id)) {
                $report['skipped_existing']++;
                continue;
            }

            $tier === self::TIER_FULL ? $report['full']++ : $report['associate']++;
            $report['affected_users'][$item->user_id] = true;

            if (count($report['sample']) < 25) {
                $user = get_userdata($item->user_id);
                $report['sample'][] = sprintf(
                    '%s  %s  %s → %s  (%s)',
                    strtoupper($tier === self::TIER_FULL ? 'full' : 'assoc'),
                    $user ? $user->user_email : ('user #' . $item->user_id),
                    $item->purchase_date,
                    date('Y-m-d', strtotime($item->purchase_date . ' +' . $months . ' months')),
                    $item->order_item_name
                );
            }

            if ($apply) {
                $this->insert_grant(array(
                    'user_id' => intval($item->user_id),
                    'tier' => $tier,
                    'start_date' => $item->purchase_date,
                    'end_date' => date('Y-m-d', strtotime($item->purchase_date . ' +' . $months . ' months')),
                    'source' => 'import',
                    'order_id' => intval($item->order_id),
                    'order_item_id' => intval($item->order_item_id),
                    'product_id' => intval($item->product_id),
                ));
            }
        }

        if ($apply) {
            foreach (array_keys($report['affected_users']) as $user_id) {
                $this->sync_user_roles(intval($user_id));
            }
        }

        $report['affected_users'] = count($report['affected_users']);
        return $report;
    }
}
