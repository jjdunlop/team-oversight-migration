<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * TeamOversight_Line_Year (2.3.2, club decision 11 Dec 2026): order lines
 * named with the year they are for.
 *
 * The card processor gets every order line as a line named exactly as the
 * order line, and the club's accounting software brings that name across as
 * the line's description. The accountant defers income received in one year
 * for the next by finding the year in those descriptions, so at checkout
 * every order line whose year is known gets that year IN FRONT of its name
 * ("2027 Club Fee Deposit", "2027 Junior Academy - Sun 24 Jan 2027, 5:00pm -
 * 7:00pm") and keeps the year as hidden line meta (META). The year is the year
 * the club DELIVERS what was paid for (the season, the session's date), never
 * the year it was paid.
 *
 * Where the year comes from (year_for()): the filter FILTER ('' then the
 * line, the cart values and the order), which Club Manager answers for its fee
 * payment, deposit, trial fee and Club Programs session lines and other
 * plugins (the Social League) for their own; only when nobody answers, the
 * product's Revenue year field (PRODUCT_META, read from the parent product,
 * so a variation inherits it). A plugin's rule always wins over the field,
 * and a product a plugin answers for shows the rule's words (RULE_FILTER)
 * instead of the field.
 *
 * Old orders are never renamed. Lines made outside checkout (an order made in
 * wp-admin, Add item, code) are never named. A rename after payment (a member
 * moving a session: follow_session(), and the stale order screen guard:
 * name_for_relabel()) never reaches the card processor or the accounts, which
 * keep the checkout-time name; a line without META (sold before 2.3.2, or
 * made by hand) keeps WooCommerce's plain name exactly as before.
 *
 * name_line() never throws: a throw at checkout would stop every order.
 */
class TeamOversight_Line_Year {

    /** The order line meta holding the line's year (hidden on the order screen). */
    const META = '_murvc_revenue_year';
    /** The product postmeta of the Revenue year field (read from the parent product id). */
    const PRODUCT_META = '_murvc_revenue_year';
    /** apply_filters(FILTER, '', $item, $values, $order): a plugin's year for a line, '' for none. */
    const FILTER = 'murvc_order_line_year';
    /** apply_filters(RULE_FILTER, '', $product_id): the words of a plugin's rule for a product, '' for none. */
    const RULE_FILTER = 'murvc_order_line_year_rule';
    /** After Club Manager's attach hooks (10), Club Programs' order_line_meta (20) and the Social League's (10). */
    const PRIORITY = 90;
    /** The product screen's field and the hidden flag saying the form drew it. */
    const FIELD = 'murvc_revenue_year';
    const FIELD_SHOWN = 'murvc_revenue_year_shown';
    /** The log type of a Revenue year change and of a line that couldn't be named (vvl channel). */
    const LOG_TYPE = 'revenue_year';
    const FIELD_LABEL = 'Revenue year';
    const FIELD_HELP = 'Order lines of this product are named with this year, for example 2027. Leave it blank for products like merchandise. Change or clear it when the product starts selling for another year.';
    const FIELD_ERROR = 'Revenue year must be a year like 2027, or blank.';

    private static $registered = false;
    /** At most one log line per request for a line that couldn't be named. */
    private static $failure_logged = false;

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Added once, statically, from team_oversight_init() (never from a constructor). */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_action('woocommerce_checkout_create_order_line_item', array(__CLASS__, 'name_line'), self::PRIORITY, 4);
        add_filter('woocommerce_hidden_order_itemmeta', array(__CLASS__, 'hidden_meta'));
        add_action('woocommerce_product_options_general_product_data', array(__CLASS__, 'render_product_field'), 20);
        add_action('woocommerce_process_product_meta', array(__CLASS__, 'save_product_field'), 20, 1);

        // Club Manager's own answers, each added once here: tests construct
        // TeamOversight_Trials and TeamOversight_Payments repeatedly, so never
        // from their constructors. Club Programs adds its own in
        // TeamOversight_Program_Booking::register_hooks().
        if (class_exists('TeamOversight_Payments')) {
            if (method_exists('TeamOversight_Payments', 'line_year')) {
                add_filter(self::FILTER, array('TeamOversight_Payments', 'line_year'), 10, 4);
            }
            if (method_exists('TeamOversight_Payments', 'line_year_rule')) {
                add_filter(self::RULE_FILTER, array('TeamOversight_Payments', 'line_year_rule'), 10, 2);
            }
            // A fee payment split into one line per season still grants one
            // membership per order, as one line did before.
            if (method_exists('TeamOversight_Payments', 'line_grant_window')) {
                $window_filter = class_exists('TeamOversight_Memberships') ? TeamOversight_Memberships::LINE_WINDOW_FILTER : 'team_oversight_line_grant_window';
                add_filter($window_filter, array('TeamOversight_Payments', 'line_grant_window'), 10, 5);
            }
        }
        if (class_exists('TeamOversight_Trials')) {
            if (method_exists('TeamOversight_Trials', 'line_year')) {
                add_filter(self::FILTER, array('TeamOversight_Trials', 'line_year'), 10, 4);
            }
            if (method_exists('TeamOversight_Trials', 'line_year_rule')) {
                add_filter(self::RULE_FILTER, array('TeamOversight_Trials', 'line_year_rule'), 10, 2);
            }
        }
    }

    /** woocommerce_hidden_order_itemmeta: the order screen never shows the year meta raw. */
    public static function hidden_meta($keys) {
        $keys = is_array($keys) ? $keys : array();
        if (!in_array(self::META, $keys, true)) {
            $keys[] = self::META;
        }
        return $keys;
    }

    // ------------------------------------------------------------------
    // The rules (pure)
    // ------------------------------------------------------------------

    /** $value as a four-digit year from 1900 to 2199 (a string), else ''. An integer is read as its digits. */
    public static function clean_year($value) {
        if (is_int($value)) {
            $value = (string) $value;
        }
        if (!is_string($value)) {
            return '';
        }
        return preg_match('/^(19|20|21)\d{2}$/D', $value) ? $value : '';
    }

    /**
     * $name with $year in front, the same year taken out of the product's
     * title part. Pure and idempotent: a name that already starts with the
     * year and a space (or is the year) comes back as it is.
     *
     * The name is split into a head and a tail: the head is $title when the
     * name starts with it (a variation's title can hold its own ' - '), else
     * for a variation the part before the first ' - ', else the whole name;
     * the tail (a session's date label, a variation's options) is never
     * touched. In the head only, a standalone token equal to THIS year, bare
     * or in brackets, not next to a letter, a digit, '/', '.', '-' or an en
     * or em dash, is taken out; runs of spaces become one and spaces, ' -:,' and en or em
     * dashes are trimmed from its ends. A head that would be left empty is
     * kept as it was. A year that isn't clean, or an empty name, changes
     * nothing.
     */
    public static function named($name, $year, $title = '', $is_variation = false) {
        $name = is_scalar($name) ? (string) $name : '';
        $year = self::clean_year($year);
        if ($year === '' || $name === '') {
            return $name;
        }
        if ($name === $year || strpos($name, $year . ' ') === 0) {
            return $name;
        }
        $title = is_scalar($title) ? (string) $title : '';
        $at = $is_variation ? strpos($name, ' - ') : false;
        if ($title !== '' && strpos($name, $title) === 0) {
            $head = $title;
            $tail = (string) substr($name, strlen($title));
        } elseif ($at !== false) {
            $head = (string) substr($name, 0, $at);
            $tail = (string) substr($name, $at);
        } else {
            $head = $name;
            $tail = '';
        }
        $clean = self::strip_year($head, $year);
        if ($clean === '') {
            $clean = $head;
        }
        return $year . ' ' . $clean . $tail;
    }

    /** named()'s step 4 on the head: the year's standalone tokens out, spaces collapsed, the ends trimmed. */
    private static function strip_year($head, $year) {
        // Not next to these: a letter, a digit, '/', '.', '-' or an en or em dash
        // ('Camp 2026–27' keeps its range). A bare year is
        // also not next to a bracket (that is the bracketed form, or a bracket
        // holding more words, which is left alone).
        $edge = '\p{L}\p{N}\/.\-\x{2013}\x{2014}';
        $pattern = '/(?<![' . $edge . '])(?:\(\s*' . $year . '\s*\)|\[\s*' . $year . '\s*\])(?![' . $edge . '])'
            . '|(?<![' . $edge . '\(\[])' . $year . '(?![' . $edge . '\)\]])/u';
        $out = preg_replace($pattern, '', $head);
        if (!is_string($out)) {
            return $head; // not valid UTF-8: left as it is
        }
        $out = preg_replace('/\s{2,}/u', ' ', $out);
        if (!is_string($out)) {
            return $head;
        }
        $out = preg_replace('/^[\s\-:,\x{2013}\x{2014}]+|[\s\-:,\x{2013}\x{2014}]+$/u', '', $out);
        return is_string($out) ? $out : $head;
    }

    /** The raw title of a line's product (the parent for a variation), '' when there is none. */
    public static function title_of($item) {
        if (!is_object($item) || !method_exists($item, 'get_product_id')) {
            return '';
        }
        $product_id = intval($item->get_product_id());
        if ($product_id <= 0) {
            return '';
        }
        $title = get_post_field('post_title', $product_id, 'raw');
        return is_scalar($title) ? (string) $title : '';
    }

    /**
     * A line's year: a plugin's answer to FILTER, cleaned; only when that is
     * '', the product's Revenue year field (the parent product's, so a
     * variation inherits it). '' when neither knows it.
     */
    public static function year_for($item, $values = array(), $order = null) {
        $year = self::clean_year(apply_filters(self::FILTER, '', $item, $values, $order));
        if ($year === '' && is_object($item) && method_exists($item, 'get_product_id')) {
            $product_id = intval($item->get_product_id());
            if ($product_id > 0) {
                $year = self::clean_year(get_post_meta($product_id, self::PRODUCT_META, true));
            }
        }
        return $year;
    }

    // ------------------------------------------------------------------
    // Checkout
    // ------------------------------------------------------------------

    /**
     * woocommerce_checkout_create_order_line_item (PRIORITY): a line whose
     * year is known keeps it as META and gets it in front of its name. Safe
     * to run twice on the same line (classic checkout makes the lines of a
     * resumed order again). Never throws: a failure is logged once per
     * request and the line keeps the name it had.
     */
    public static function name_line($item, $cart_item_key = '', $values = array(), $order = null) {
        try {
            if (!($item instanceof WC_Order_Item_Product)) {
                return;
            }
            $year = self::year_for($item, is_array($values) ? $values : array(), $order);
            if ($year === '') {
                return;
            }
            $item->update_meta_data(self::META, $year);
            $item->set_name(self::named($item->get_name(), $year, self::title_of($item), intval($item->get_variation_id()) > 0));
        } catch (Throwable $e) {
            self::note_failure($e);
        }
    }

    /** One log line per request for a line that couldn't be named; never throws. */
    private static function note_failure($e) {
        if (self::$failure_logged) {
            return;
        }
        self::$failure_logged = true;
        try {
            $why = ($e instanceof Throwable) ? get_class($e) . ': ' . $e->getMessage() : 'unknown';
            if (function_exists('mb_substr')) {
                $why = mb_substr($why, 0, 200);
            } else {
                $why = substr($why, 0, 200);
            }
            if (class_exists('TeamOversight_Log')) {
                TeamOversight_Log::add(self::LOG_TYPE, 'An order line could not be named with its year at checkout (' . $why . '). The order went through with the line\'s plain name.');
            }
        } catch (Throwable $x) {
            return;
        }
    }

    // ------------------------------------------------------------------
    // After checkout: a member moving a session (Club Programs)
    // ------------------------------------------------------------------

    /**
     * swap_line(): the line now on a session of $ymd follows that date's
     * year. A line without META (sold before 2.3.2, or made by hand) keeps
     * WooCommerce's plain name exactly as before: false. Else META becomes
     * the date's year (kept when $ymd isn't a date) and the name, plain again
     * after set_product(), gets that year in front. True when it was named.
     */
    public static function follow_session($item, $ymd) {
        if (!($item instanceof WC_Order_Item_Product)) {
            return false;
        }
        $stored = (string) $item->get_meta(self::META, true);
        if ($stored === '') {
            return false;
        }
        $year = self::clean_year((string) substr((string) $ymd, 0, 4));
        if ($year === '') {
            $year = self::clean_year($stored);
        }
        if ($year === '') {
            return false;
        }
        if ($year !== $stored) {
            $item->update_meta_data(self::META, $year);
        }
        $item->set_name(self::named($item->get_name(), $year, self::title_of($item), true));
        return true;
    }

    /**
     * relabel_item() (the stale order screen guard): the name a moved line
     * should carry, from its variation's plain name $plain. A line without
     * META gets $plain. Else the year of its session date (its own, else its
     * variation's), falling back to META; META is updated when it differs.
     */
    public static function name_for_relabel($item, $plain) {
        $plain = is_scalar($plain) ? (string) $plain : '';
        if (!($item instanceof WC_Order_Item_Product)) {
            return $plain;
        }
        $stored = (string) $item->get_meta(self::META, true);
        if ($stored === '') {
            return $plain;
        }
        $date = class_exists('TeamOversight_Program_Booking') ? (string) TeamOversight_Program_Booking::line_session_date($item) : '';
        $year = self::clean_year((string) substr($date, 0, 4));
        if ($year === '') {
            $year = self::clean_year($stored);
        }
        if ($year === '') {
            return $plain;
        }
        if ($year !== $stored) {
            $item->update_meta_data(self::META, $year);
        }
        return self::named($plain, $year, self::title_of($item), true);
    }

    // ------------------------------------------------------------------
    // The Revenue year field (product screen, General tab)
    // ------------------------------------------------------------------

    /** The product being edited: the screen's post id. */
    private static function edited_product_id() {
        global $thepostid;
        $id = intval($thepostid);
        if ($id <= 0 && function_exists('get_the_ID')) {
            $id = intval(get_the_ID());
        }
        return $id;
    }

    /**
     * The field, or, for a product a plugin's rule names the year of, a
     * read-only line with that rule's words. Simple and variable products
     * alike; there is no field per variation (a variation inherits its
     * parent's).
     */
    public static function render_product_field() {
        $product_id = self::edited_product_id();
        $words = $product_id > 0 ? apply_filters(self::RULE_FILTER, '', $product_id) : '';
        $words = is_scalar($words) ? trim((string) $words) : '';
        echo '<div class="options_group murvc-revenue-year">';
        if ($words !== '') {
            echo '<p class="form-field"><em>' . esc_html(self::FIELD_LABEL . ': ' . rtrim($words, '.') . '.') . '</em></p>';
        } elseif (function_exists('woocommerce_wp_text_input')) {
            $stored = $product_id > 0 ? get_post_meta($product_id, self::PRODUCT_META, true) : '';
            woocommerce_wp_text_input(array(
                'id' => self::FIELD,
                'label' => self::FIELD_LABEL,
                'type' => 'number',
                'value' => is_scalar($stored) ? (string) $stored : '',
                'description' => self::FIELD_HELP,
                'desc_tip' => false,
                'custom_attributes' => array('min' => '1900', 'max' => '2199', 'step' => '1'),
            ));
            echo '<input type="hidden" name="' . esc_attr(self::FIELD_SHOWN) . '" value="1" />';
        }
        echo '</div>';
    }

    /**
     * woocommerce_process_product_meta (WooCommerce has checked its own
     * nonce): only when the form drew the field (FIELD_SHOWN), so a form that
     * didn't draw it never clears it, and the user can edit the product.
     * Blank deletes it, a year is written, anything else is refused with the
     * stored value kept. One log line on a real change. Returns what it did
     * (for the tests): '' (not this form), 'same', 'saved', 'deleted' or
     * 'refused'.
     */
    public static function save_product_field($post_id) {
        $post_id = intval($post_id);
        if ($post_id <= 0 || empty($_POST[self::FIELD_SHOWN]) || !current_user_can('edit_product', $post_id)) {
            return '';
        }
        $raw = isset($_POST[self::FIELD]) ? $_POST[self::FIELD] : '';
        if (!is_scalar($raw)) {
            self::field_error();
            return 'refused';
        }
        $value = trim(sanitize_text_field(wp_unslash((string) $raw)));
        $old = get_post_meta($post_id, self::PRODUCT_META, true);
        $old = is_scalar($old) ? (string) $old : '';
        if ($value === '') {
            if ($old === '') {
                return 'same';
            }
            delete_post_meta($post_id, self::PRODUCT_META);
            self::log_field($post_id, '', $old);
            return 'deleted';
        }
        $year = self::clean_year($value);
        if ($year === '') {
            self::field_error();
            return 'refused';
        }
        if ($year === $old) {
            return 'same';
        }
        update_post_meta($post_id, self::PRODUCT_META, $year);
        self::log_field($post_id, $year, $old);
        return 'saved';
    }

    private static function field_error() {
        if (class_exists('WC_Admin_Meta_Boxes') && method_exists('WC_Admin_Meta_Boxes', 'add_error')) {
            WC_Admin_Meta_Boxes::add_error(self::FIELD_ERROR);
        }
    }

    private static function log_field($post_id, $new, $old) {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        $title = get_post_field('post_title', $post_id, 'raw');
        $title = is_scalar($title) ? (string) $title : '';
        TeamOversight_Log::add(self::LOG_TYPE, 'Revenue year of product #' . intval($post_id) . ($title !== '' ? ' (' . $title . ')' : '') . ': '
            . ($new === '' ? 'cleared' : $new) . ' (was ' . ($old === '' ? 'blank' : $old) . ').');
    }
}
