<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Member fee payments.
 *
 * Fees are a balance against a season timeline, not an invoice event:
 *  - the season has manually-entered start/end dates (Configuration page)
 *  - 2026 and earlier: a player's fee accrues linearly across the season,
 *    so "overdue" = what the schedule says should be paid by today minus
 *    what has been paid
 *  - 2027 on (1.70.2): each player's fee falls due evenly across their own
 *    part of the season's payment window (TeamOversight_Fee_Timeline::
 *    schedule()); invoice_schedule() and its wrappers are the one door to
 *    either schedule
 *  - members pay any amount, any time: [member_fees] shows their balance
 *    and adds the configured payment product to the cart at the entered
 *    price; paid orders reduce outstanding and are recorded in the
 *    team_invoice_payments ledger.
 */
class TeamOversight_Payments {

    const PAYMENT_PRODUCT_OPTION = 'team_oversight_payment_product';

    /**
     * 2.3.2: an offer deposit's order line is named this at checkout (then
     * the season in front: "2027 Club Fee Deposit"), whatever the payment
     * product is called, so the accounts can tell a deposit from a payment.
     */
    const DEPOSIT_LINE_NAME = 'Club Fee Deposit';

    // Overdue reminder emails: master switch (default off), days between
    // reminders per person, per-user last-sent meta, daily cron hook.
    const REMINDERS_ENABLED_OPTION = 'team_oversight_overdue_reminders_enabled';
    const REMINDER_DAYS_OPTION = 'team_oversight_overdue_reminder_days';
    const REMINDER_META = 'murvc_overdue_last_reminded';
    const REMINDER_CRON = 'team_oversight_overdue_reminders';
    const EMAIL_SUBJECT_OPTION = 'team_oversight_overdue_email_subject';
    const EMAIL_BODY_OPTION = 'team_oversight_overdue_email_body';
    // 1.72.0 on: the reminder's wording (subject, heading, body; blank =
    // the built-in text) in the HTML email format. The two options above
    // keep the 1.71 plain-text wording untouched, for a site put back on 1.71.
    const REMINDER_TEXT_OPTION = 'team_oversight_reminder_email';
    const REMINDER_MIN_OPTION = 'team_oversight_reminder_minimum';
    const REMINDER_GRACE_OPTION = 'team_oversight_reminder_grace_days';
    const REMINDER_HOUR_OPTION = 'team_oversight_reminder_hour';
    const REMINDER_TZ_OPTION = 'team_oversight_reminder_timezone';
    const EMAIL_FROM_NAME_OPTION = 'team_oversight_email_from_name';
    const EMAIL_FROM_OPTION = 'team_oversight_email_from_address';
    const EMAIL_REPLYTO_OPTION = 'team_oversight_email_replyto';

    private static $hooks_registered = false;

    public function __construct() {
        // Other classes instantiate this for rendering (e.g. the readiness
        // fees fallback); only the first instance owns the hooks.
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;

        add_shortcode('member_fees', array($this, 'render_member_fees'));
        add_shortcode('player_fees', array($this, 'render_player_fees'));

        // Pay-any-amount flow: process the form before output, override the
        // cart line price, carry meta onto the order, apply on payment.
        add_action('template_redirect', array($this, 'maybe_start_payment'));
        add_action('woocommerce_before_calculate_totals', array($this, 'apply_cart_payment_amount'), 20);
        add_filter('woocommerce_get_item_data', array($this, 'display_payment_in_cart'), 10, 2);
        add_action('woocommerce_checkout_create_order_line_item', array($this, 'attach_payment_to_order_item'), 10, 3);
        add_filter('woocommerce_is_sold_individually', array($this, 'payment_product_sold_individually'), 10, 2);
        add_action('woocommerce_order_status_processing', array($this, 'handle_payment_order'));
        add_action('woocommerce_order_status_completed', array($this, 'handle_payment_order'));

        // A fee payment refunded or cancelled in WooCommerce never changes
        // the ledger by itself (a refund is a negative Record Payment): the
        // treasurer is alerted on Logs and Payment Management instead.
        add_action('woocommerce_order_refunded', array($this, 'handle_payment_refund'), 10, 2);
        add_action('woocommerce_order_status_refunded', array($this, 'handle_payment_refund'));
        add_action('woocommerce_order_status_cancelled', array($this, 'handle_payment_cancelled'));
        add_action('admin_notices', array($this, 'render_refund_notice'));

        // Overdue reminder emails (daily cron; only sends when enabled).
        add_action('init', array($this, 'maybe_schedule_reminder_cron'));
        add_action(self::REMINDER_CRON, array($this, 'run_reminder_cron'));
    }

    /** Club timezone reminders are scheduled against. */
    public static function get_reminder_timezone() {
        $tz = (string) get_option(self::REMINDER_TZ_OPTION, '');
        if ($tz === '') {
            $tz = 'Australia/Melbourne';
        }
        try {
            return new DateTimeZone($tz);
        } catch (Exception $e) {
            return new DateTimeZone('Australia/Melbourne');
        }
    }

    /** Hour of the day (0-23) reminders are sent. Default 6pm. */
    public static function get_reminder_hour() {
        $hour = get_option(self::REMINDER_HOUR_OPTION, null);
        return ($hour === null || $hour === '') ? 18 : max(0, min(23, intval($hour)));
    }

    /** UTC timestamp of the next send at the configured local time. */
    public static function next_reminder_timestamp() {
        $tz = self::get_reminder_timezone();
        $now = new DateTime('now', $tz);
        $next = clone $now;
        $next->setTime(self::get_reminder_hour(), 0, 0);
        if ($next <= $now) {
            $next->modify('+1 day');
        }
        return $next->getTimestamp();
    }

    /**
     * Keep the daily cron anchored to the configured local time,
     * rescheduling whenever the setting (or a DST shift) moves it.
     */
    public function maybe_schedule_reminder_cron() {
        $scheduled = wp_next_scheduled(self::REMINDER_CRON);

        if ($scheduled) {
            $when = new DateTime('@' . $scheduled);
            $when->setTimezone(self::get_reminder_timezone());
            if (intval($when->format('G')) === self::get_reminder_hour()) {
                return; // already lands on the right hour locally
            }
            wp_unschedule_event($scheduled, self::REMINDER_CRON);
        }

        wp_schedule_event(self::next_reminder_timestamp(), 'daily', self::REMINDER_CRON);
    }

    public function run_reminder_cron() {
        $this->send_overdue_reminders(false, false);
    }

    // ------------------------------------------------------------------
    // Payments ledger — the single source of truth for money received.
    // "Paid" is ALWAYS the sum of ledger rows; outstanding is ALWAYS
    // fee − paid. Nothing else may write outstanding_amount directly.
    // ------------------------------------------------------------------

    /** Total recorded payments for an invoice. */
    public static function get_ledger_paid($invoice_id) {
        global $wpdb;
        return round(floatval($wpdb->get_var($wpdb->prepare("
            SELECT COALESCE(SUM(amount), 0) FROM {$wpdb->prefix}team_invoice_payments WHERE invoice_id = %d
        ", $invoice_id))), 2);
    }

    /** Resync outstanding = fee − ledger paid (never negative). */
    public static function recompute_invoice($invoice_id) {
        global $wpdb;
        $fee = $wpdb->get_var($wpdb->prepare("
            SELECT invoice_amount FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", $invoice_id));
        if ($fee === null) {
            return null;
        }
        $outstanding = max(0, round(floatval($fee) - self::get_ledger_paid($invoice_id), 2));
        $wpdb->update(
            $wpdb->prefix . 'team_invoices',
            array('outstanding_amount' => $outstanding),
            array('id' => $invoice_id),
            array('%f'),
            array('%d')
        );
        return $outstanding;
    }

    /**
     * Record a payment (or negative correction) against an invoice and
     * resync its outstanding. The only way money enters the books.
     * Returns false when nothing was recorded — including a duplicate
     * order_item_id, which means another order hook already applied it.
     */
    public static function record_payment($invoice_id, $amount, $source = 'manual', $note = '', $order_id = null, $order_item_id = null) {
        global $wpdb;

        $invoice = $wpdb->get_row($wpdb->prepare("
            SELECT id, user_id FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", $invoice_id));
        if (!$invoice || abs(floatval($amount)) < 0.005) {
            return false;
        }

        $inserted = $wpdb->insert(
            $wpdb->prefix . 'team_invoice_payments',
            array(
                'invoice_id' => intval($invoice_id),
                'user_id' => intval($invoice->user_id),
                'order_id' => $order_id ? intval($order_id) : null,
                'order_item_id' => $order_item_id ? intval($order_item_id) : null,
                'amount' => round(floatval($amount), 2),
                'source' => $source,
                'note' => $note,
            ),
            array('%d', '%d', '%d', '%d', '%f', '%s', '%s')
        );
        if ($inserted === false) {
            error_log('TeamOversight_Payments::record_payment: nothing recorded for invoice ' . intval($invoice_id)
                . ($order_item_id ? ' (order item ' . intval($order_item_id) . ')' : '') . ': ' . $wpdb->last_error);
            return false;
        }

        self::recompute_invoice($invoice_id);

        if (class_exists('TeamOversight_Log') && in_array($source, array('online', 'manual'), true)) {
            $season = $wpdb->get_var($wpdb->prepare("SELECT season FROM {$wpdb->prefix}team_invoices WHERE id = %d", $invoice_id));
            TeamOversight_Log::add(
                'payment_' . $source,
                'Payment applied to ' . $season . ' fees'
                    . ($order_id ? ' (order #' . intval($order_id) . ')' : '')
                    . ($note !== '' ? ' — ' . $note : ''),
                array('user_id' => intval($invoice->user_id), 'amount' => $amount)
            );
        }

        // 1.76.0: money has just come in on this invoice. An accepted offer
        // whose deposit it completes locks in. Only positive online and manual
        // payments count (a refund, a forfeit and a forfeit reversal never
        // lock anyone in or out), and the hook swallows its own failures: it
        // can never fail or undo a payment that is already in the books.
        if (floatval($amount) > 0 && in_array($source, array('online', 'manual'), true) && class_exists('TeamOversight_Offers')) {
            TeamOversight_Offers::on_payment_recorded($invoice_id);
        }

        return true;
    }

    // ------------------------------------------------------------------
    // Overdue reminder emails
    // ------------------------------------------------------------------

    /**
     * Everyone with money overdue (all seasons; past-season debt counts in
     * full), one entry per person, resolved to their WP account. Rows that
     * can't be matched to an account are returned with user_id 0.
     */
    /**
     * A token floor so cent-level rounding never triggers an email. The
     * real gate is time (see the grace period) rather than an arbitrary
     * dollar line, which would leave real amounts uncollected.
     */
    public static function get_reminder_minimum() {
        $minimum = get_option(self::REMINDER_MIN_OPTION, null);
        return ($minimum === null || $minimum === '') ? 1.0 : max(0.01, floatval($minimum));
    }

    /** Days someone must have been behind before they're emailed. */
    public static function get_reminder_grace_days() {
        $days = get_option(self::REMINDER_GRACE_OPTION, null);
        return ($days === null || $days === '') ? 7 : max(0, intval($days));
    }

    /**
     * The date an invoice fell behind: the point where the linear schedule
     * overtook what had been paid. Past seasons are behind from the day
     * the season ended (or that year's end when no dates were set).
     * Null when the invoice isn't behind at all.
     */
    public static function get_overdue_since($invoice) {
        if (self::get_overdue($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season) <= 0) {
            return null;
        }

        if (intval($invoice->season) > 0 && intval($invoice->season) < intval(wp_date('Y'))) {
            $dates = TeamOversight_Fees::get_season_dates($invoice->season);
            return $dates ? $dates['end'] : intval($invoice->season) . '-12-31';
        }

        return self::get_paid_through_date($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
    }

    public static function get_overdue_people($minimum = null) {
        global $wpdb;

        $minimum = ($minimum === null) ? self::get_reminder_minimum() : floatval($minimum);

        $invoices = $wpdb->get_results("
            SELECT *, UNIX_TIMESTAMP(created_date) AS created_ts FROM {$wpdb->prefix}team_invoices WHERE outstanding_amount > 0
        ");
        // 2027+ invoices are scheduled from their places and floors: load
        // them all at once (a no-op when this request already has them,
        // as send_overdue_reminders() calls this three times).
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);

        $people = array();
        foreach ($invoices as $invoice) {
            $user_id = intval($invoice->user_id);
            if (!$user_id && $invoice->email) {
                $user = get_user_by('email', $invoice->email);
                $user_id = $user ? $user->ID : 0;
            }
            $key = $user_id ? 'u' . $user_id : 'e' . strtolower((string) $invoice->email);

            if (!isset($people[$key])) {
                $account = $user_id ? get_userdata($user_id) : null;
                $people[$key] = array(
                    'user_id' => $user_id,
                    'email' => $account ? $account->user_email : $invoice->email,
                    'name' => $account ? $account->display_name : $invoice->name,
                    'overdue' => 0.0,
                    'outstanding' => 0.0,
                    'overdue_since' => null,
                    'days_overdue' => 0,
                    // Each invoice row (with created_ts) and its schedule,
                    // so the reminder email's fee cards show the very
                    // figures these totals were added up from.
                    'invoices' => array(),
                );
            }
            $people[$key]['outstanding'] += floatval($invoice->outstanding_amount);
            // The invoice's own schedule: before 2027 get_overdue() /
            // get_overdue_since() verbatim; 2027+ the player's schedule,
            // whose behind date never starts before the fee, or the change
            // that put it due, was recorded (behind_floor()), so reminder
            // grace counts from then.
            $schedule = self::invoice_schedule($invoice);
            $people[$key]['invoices'][] = array('invoice' => $invoice, 'schedule' => $schedule);
            $people[$key]['overdue'] += $schedule['overdue'];
            $since = $schedule['behind_since'];

            // Track the earliest date anything of theirs fell behind.
            if ($since && ($people[$key]['overdue_since'] === null || $since < $people[$key]['overdue_since'])) {
                $people[$key]['overdue_since'] = $since;
            }
        }

        $today = strtotime(current_time('Y-m-d'));
        foreach ($people as $key => $person) {
            $people[$key]['days_overdue'] = $person['overdue_since']
                ? max(0, (int) floor(($today - strtotime($person['overdue_since'])) / DAY_IN_SECONDS))
                : 0;
        }

        return array_values(array_filter($people, function ($p) use ($minimum) {
            return $p['overdue'] >= $minimum;
        }));
    }

    public static function get_default_reminder_subject() {
        return 'MURVC club fees overdue — ${overdue}';
    }

    public static function get_default_reminder_heading() {
        return 'Your club fees are behind';
    }

    /**
     * The default reminder text (TeamOversight_Email's format): {fees} is
     * the fee cards with the progress bar, {button} the Pay button.
     */
    public static function get_default_reminder_body() {
        return "Hi {first_name},\n\n"
            . "Your MURVC club fees have been behind the payment schedule for {time_overdue}.\n\n"
            . "{fees}\n\n"
            . "You can pay any amount online — part of it or all of it, whatever suits — and it comes straight off your balance.\n\n"
            . "{button}\n\n"
            . "If you think this is a mistake, or you'd like to arrange a payment plan, just reply to this email.";
    }

    /**
     * The reminder's wording: the saved subject, heading and body, or the
     * default for any left blank (blank means "use the built-in wording",
     * so improvements to it reach a site that never changed it).
     */
    public static function get_reminder_texts() {
        $defaults = array(
            'subject' => self::get_default_reminder_subject(),
            'heading' => self::get_default_reminder_heading(),
            'body' => self::get_default_reminder_body(),
        );
        $saved = get_option(self::REMINDER_TEXT_OPTION, array());
        $saved = is_array($saved) ? $saved : array();
        $texts = array('customised' => false);
        foreach ($defaults as $field => $default) {
            $mine = isset($saved[$field]) ? trim((string) $saved[$field]) : '';
            $texts[$field] = $mine !== '' ? $mine : $default;
            if ($mine !== '') {
                $texts['customised'] = true;
            }
        }
        return $texts;
    }

    /** Things in the reminder's text that won't come out as meant. */
    public static function check_reminder_body($body) {
        return TeamOversight_Email::check_text(
            $body,
            array('{name}', '{first_name}', '{overdue}', '{outstanding}', '{link}', '{days_overdue}', '{time_overdue}'),
            array('fees', 'button'),
            array('fees' => 'the email shows no figures and no progress bar.')
        );
    }

    /**
     * The fee cards for a reminder: one per invoice with money owing,
     * newest season first, the email version of the checklist's fees step.
     * $items: get_overdue_people()'s 'invoices' (each the invoice row and
     * its invoice_schedule()), so the cards show the figures the subject's
     * total was added up from; a bare invoice row is scheduled here.
     * Returns array($cards, $totals).
     */
    public static function fee_cards($items) {
        $rows_only = array();
        foreach ((array) $items as $item) {
            if (is_object($item)) {
                $rows_only[] = $item;
            }
        }
        TeamOversight_Fee_Timeline::preload_for_invoices($rows_only);

        $owing = array();
        foreach ((array) $items as $item) {
            $invoice = is_array($item) ? $item['invoice'] : $item;
            if (floatval($invoice->outstanding_amount) > 0) {
                $owing[] = array(
                    'invoice' => $invoice,
                    'schedule' => is_array($item) && isset($item['schedule']) ? $item['schedule'] : self::invoice_schedule($invoice),
                );
            }
        }
        usort($owing, function ($a, $b) {
            $by_season = intval($b['invoice']->season) - intval($a['invoice']->season);
            return $by_season !== 0 ? $by_season : intval($b['invoice']->id) - intval($a['invoice']->id);
        });

        // Days behind counted as get_overdue_people() counts them.
        $today = strtotime(current_time('Y-m-d'));
        $cards = array();
        $totals = array('overdue' => 0.0, 'outstanding' => 0.0);
        foreach ($owing as $item) {
            $invoice = $item['invoice'];
            $schedule = $item['schedule'];
            $timeline = $schedule['engine'] === 'timeline';
            $overdue = floatval($schedule['overdue']);

            if ($overdue >= 1) {
                $days = !empty($schedule['behind_since'])
                    ? max(0, (int) floor(($today - strtotime($schedule['behind_since'])) / DAY_IN_SECONDS))
                    : 0;
                $pill = array($days >= 1 ? self::describe_duration($days) . ' behind' : 'Behind', 'bad');
            } elseif ($overdue > 0) {
                // Cents left over: not worth a red "10 months behind".
                $pill = array('Under $1 overdue', 'neutral');
            } else {
                $pill = array('On track', 'good');
            }

            $rows = array(
                array('Season fee', TeamOversight_Email::money($schedule['fee']), ''),
                // Never below zero, as on the checklist and [member_fees].
                array('Paid so far', TeamOversight_Email::money(max(0, floatval($schedule['paid']))), ''),
                array('Remaining', TeamOversight_Email::money($schedule['outstanding']), 'total'),
                array('Overdue now', TeamOversight_Email::money($overdue), $overdue > 0 ? 'bad' : ''),
            );
            // As on the checklist: the next payment date only when nothing
            // is overdue and something is still owing.
            if ($overdue <= 0 && floatval($schedule['outstanding']) > 0 && !empty($schedule['next_due'])) {
                $rows[] = array('Next payment due', TeamOversight_Fee_Timeline::format_date($schedule['next_due']), 'good');
            }

            // The checklist's bar (none where members see none). In the
            // email it is red whenever anything is overdue and never full
            // while money is owing: before 2027 the page's rounded rule can
            // draw a full green bar beside a red "Overdue now".
            $parts = self::invoice_progress_parts($invoice, $timeline ? $schedule : null);
            $bar = null;
            if ($parts !== null) {
                $bar = array(
                    'paid_pct' => floatval($schedule['outstanding']) > 0 ? min(99, $parts['paid_pct']) : $parts['paid_pct'],
                    'due_pct' => $parts['due_pct'],
                    'behind' => $overdue > 0,
                    'caption' => $parts['caption'],
                );
            }

            $cards[] = array(
                'season' => (string) $invoice->season,
                'title' => $invoice->season . ' season',
                'pill' => $pill,
                'rows' => $rows,
                'bar' => $bar,
                'schedule' => $timeline ? self::describe_member_schedule($schedule) : '',
            );
            $totals['overdue'] += $overdue;
            $totals['outstanding'] += floatval($schedule['outstanding']);
        }
        return array($cards, $totals);
    }

    /**
     * A made-up member for the Emails page's preview and test send: fixed,
     * illustrative numbers (no invoice behind them), drawn by the same
     * card code as a real reminder. Returns array($person, $cards, $totals).
     */
    public static function sample_reminder($name = 'Alex Example') {
        $season = current_time('Y');
        $timeline = TeamOversight_Fees::timeline_applies($season);
        $person = array('name' => $name, 'first_name' => '', 'overdue' => 99.60, 'outstanding' => 330.00, 'days_overdue' => 23);
        $cards = array(array(
            'season' => $season,
            'title' => $season . ' season',
            'pill' => array(self::describe_duration(23) . ' behind', 'bad'),
            'rows' => array(
                array('Season fee', '$480.00', ''),
                array('Paid so far', '$150.00', ''),
                array('Remaining', '$330.00', 'total'),
                array('Overdue now', '$99.60', 'bad'),
            ),
            'bar' => array(
                'paid_pct' => 31,
                'due_pct' => 52,
                'behind' => true,
                'caption' => $timeline ? 'Paid 31% · 52% due by today' : 'Paid 31% · season 52% elapsed',
            ),
            'schedule' => '',
        ));
        return array($person, $cards, array('overdue' => 99.60, 'outstanding' => 330.00));
    }

    /** "a week" / "3 weeks" / "2 months" — readable, not "37 days". */
    public static function describe_duration($days) {
        $days = max(0, intval($days));
        if ($days < 7) {
            return $days === 1 ? 'a day' : $days . ' days';
        }
        if ($days < 14) {
            return 'a week';
        }
        if ($days < 60) {
            return floor($days / 7) . ' weeks';
        }
        return floor($days / 30) . ' months';
    }

    /**
     * Time behind on fees: months from STANDING_FLAG_DAYS, so the flag reads
     * "a month behind", not "4 weeks"; days and weeks below that.
     */
    public static function describe_behind($days) {
        $days = max(1, intval($days));
        if ($days < self::STANDING_FLAG_DAYS) {
            return self::describe_duration($days) . ' behind';
        }
        $months = (int) floor($days / 30);
        return ($months <= 1 ? 'a month' : $months . ' months') . ' behind';
    }

    /**
     * Mail headers for plugin emails: configured From (name + address on a
     * domain the server may send as) and Reply-To. Empty From = WordPress
     * default sender.
     */
    public static function get_email_headers() {
        $headers = array();
        $from = sanitize_email(get_option(self::EMAIL_FROM_OPTION));
        if ($from) {
            $name = trim((string) get_option(self::EMAIL_FROM_NAME_OPTION));
            $headers[] = 'From: ' . ($name !== '' ? $name . ' <' . $from . '>' : $from);
        }
        $replyto = sanitize_email(get_option(self::EMAIL_REPLYTO_OPTION));
        if ($replyto) {
            $headers[] = 'Reply-To: ' . $replyto;
        }
        return $headers;
    }

    /** The link reminders point at: configured fees page or the checklist. */
    public static function get_reminder_link() {
        $url = get_option('team_oversight_fees_page_url');
        return $url ? $url : home_url('/player-checklist/');
    }

    /**
     * Build the reminder for one person from the saved wording (or the
     * defaults). $person: name, first_name (optional), overdue, outstanding,
     * days_overdue; $cards / $totals from fee_cards(). Placeholders: {name}
     * {first_name} {overdue} {outstanding} {time_overdue} {days_overdue}
     * {link}. Returns array(subject, email) with email = array(html, text).
     */
    public static function render_reminder_email($person, $cards = array(), $totals = null, $link = null) {
        $texts = self::get_reminder_texts();
        $link = $link !== null ? $link : self::get_reminder_link();
        $name = (string) $person['name'];
        $days = intval($person['days_overdue']);
        $vars = array(
            '{name}' => $name,
            '{first_name}' => !empty($person['first_name']) ? $person['first_name'] : TeamOversight_Email::first_name(0, $name),
            '{overdue}' => number_format(floatval($person['overdue']), 2),
            '{outstanding}' => number_format(floatval($person['outstanding']), 2),
            '{link}' => $link,
            '{days_overdue}' => (string) $days,
            '{time_overdue}' => self::describe_duration($days),
        );

        $seasons = array_values(array_unique(wp_list_pluck($cards, 'season')));
        $email = TeamOversight_Email::render(array(
            'program' => 'Club fees' . (count($seasons) === 1 ? ' · ' . $seasons[0] : ''),
            'heading' => $texts['heading'],
            'body' => $texts['body'],
            'vars' => $vars,
            'blocks' => $cards ? array('fees' => TeamOversight_Email::fee_block($cards, wp_date('j M Y'), $totals)) : array(),
            'button' => array('url' => $link, 'label' => 'Pay my fees'),
            // Figures only: the words are the admin's.
            'preheader' => '${overdue} overdue · ${outstanding} remaining',
            'why' => 'You\'re getting this because your Renegades account has club fees behind the payment schedule.',
        ));

        return array(TeamOversight_Email::fill($texts['subject'], $vars), $email);
    }

    /**
     * Email everyone whose fees are overdue, at most once per configured
     * interval per person. $force ignores the master switch (admin "send
     * now"); $dry_run reports who WOULD be emailed without sending.
     * Returns a report array.
     */
    public function send_overdue_reminders($force = false, $dry_run = false) {
        $report = array('enabled' => (bool) get_option(self::REMINDERS_ENABLED_OPTION), 'sent' => 0, 'failed' => 0, 'skipped_recent' => 0, 'skipped_no_account' => 0, 'skipped_small' => 0, 'skipped_grace' => 0, 'minimum' => self::get_reminder_minimum(), 'grace_days' => self::get_reminder_grace_days(), 'recipients' => array());

        if (!$force && !$report['enabled']) {
            return $report;
        }

        $days = max(1, intval(get_option(self::REMINDER_DAYS_OPTION, 7)));
        $grace = self::get_reminder_grace_days();
        $checklist_url = self::get_reminder_link();

        // Sub-cent rounding is filtered by the token floor; the real gate
        // is the grace period, both counted so the policy is visible.
        $report['skipped_small'] = count(self::get_overdue_people(0.01)) - count(self::get_overdue_people());

        foreach (self::get_overdue_people() as $person) {
            if (!$person['user_id']) {
                $report['skipped_no_account']++;
                continue;
            }

            // Just tipped over? Leave them be until they've actually been
            // behind for a while — that's what makes the email meaningful.
            if ($person['days_overdue'] < $grace) {
                $report['skipped_grace']++;
                continue;
            }

            $last = intval(get_user_meta($person['user_id'], self::REMINDER_META, true));
            if ($last && (time() - $last) < $days * DAY_IN_SECONDS) {
                $report['skipped_recent']++;
                continue;
            }

            $report['recipients'][] = $person['name'] . ' <' . $person['email'] . '> $' . number_format($person['overdue'], 2)
                . ' (' . intval($person['days_overdue']) . ' days behind)';

            if ($dry_run) {
                $report['sent']++;
                continue;
            }

            $person['first_name'] = TeamOversight_Email::first_name($person['user_id'], $person['name']);
            list($cards, $totals) = self::fee_cards($person['invoices']);
            list($subject, $email) = self::render_reminder_email($person, $cards, $totals, $checklist_url);

            // 2.0.5: the member's extra addresses get copies (TeamOversight_Email_Copies), found from the To
            // address. get_overdue_people() sends to the account's current email whenever the account exists,
            // so the copies follow user_id; with the account gone the To is the invoice's old email, which may
            // be someone else's now, so no copies then.
            $headers = self::get_email_headers();
            $account = get_userdata(intval($person['user_id']));
            if ($account && strcasecmp(trim((string) $account->user_email), trim((string) $person['email'])) === 0) {
                $headers[] = TeamOversight_Email_Copies::member_header();
            }
            if (TeamOversight_Email::send($person['email'], $subject, $email, $headers)) {
                update_user_meta($person['user_id'], self::REMINDER_META, time());
                $report['sent']++;
                if (class_exists('TeamOversight_Log')) {
                    TeamOversight_Log::add(
                        'email_reminder',
                        'Overdue reminder sent to ' . $person['email'],
                        array('user_id' => $person['user_id'], 'amount' => $person['overdue'])
                    );
                }
            } else {
                // Not stamped, so the next run tries them again.
                $report['failed']++;
                if (class_exists('TeamOversight_Log')) {
                    TeamOversight_Log::add(
                        'email_reminder',
                        'Overdue reminder to ' . $person['email'] . ' NOT delivered, check the site\'s mail setup',
                        array('user_id' => $person['user_id'], 'amount' => $person['overdue'])
                    );
                }
            }
        }

        return $report;
    }

    // ------------------------------------------------------------------
    // Schedule maths
    // ------------------------------------------------------------------

    /**
     * Fraction of the season fee expected to be paid by today: 0 before the
     * start, 1 after the end, linear in between. Null when no season dates
     * are configured (nothing is ever "overdue" without a schedule).
     */
    public static function get_expected_factor($season) {
        $dates = TeamOversight_Fees::get_season_dates($season);
        if (!$dates) {
            return null;
        }

        $start = strtotime($dates['start']);
        $end = strtotime($dates['end']);
        $now = current_time('timestamp');

        if ($end <= $start) {
            return null;
        }
        if ($now <= $start) {
            return 0.0;
        }
        if ($now >= $end) {
            return 1.0;
        }
        return ($now - $start) / ($end - $start);
    }

    /**
     * Overdue amount for an invoice under the linear schedule. Debts left
     * over from past seasons roll forward: once the season year is over,
     * whatever is still outstanding is fully overdue, season dates or not.
     */
    public static function get_overdue($invoice_amount, $outstanding_amount, $season) {
        if (intval($season) > 0 && intval($season) < intval(wp_date('Y'))) {
            return round(max(0, floatval($outstanding_amount)), 2);
        }

        $factor = self::get_expected_factor($season);
        if ($factor === null) {
            return 0.0;
        }
        $paid = floatval($invoice_amount) - floatval($outstanding_amount);
        $expected = floatval($invoice_amount) * $factor;
        return round(max(0, min($expected - $paid, floatval($outstanding_amount))), 2);
    }

    /**
     * The date up to which current payments keep the member on schedule:
     * the point where the linear accrual catches up with what they've paid.
     * Null without season dates or a fee; capped to the season window.
     */
    public static function get_paid_through_date($invoice_amount, $outstanding_amount, $season) {
        $dates = TeamOversight_Fees::get_season_dates($season);
        $invoice_amount = floatval($invoice_amount);
        if (!$dates || $invoice_amount <= 0) {
            return null;
        }

        $start = strtotime($dates['start']);
        $end = strtotime($dates['end']);
        if ($end <= $start) {
            return null;
        }

        $paid_fraction = max(0, min(1, ($invoice_amount - floatval($outstanding_amount)) / $invoice_amount));
        return date('Y-m-d', $start + (int) round($paid_fraction * ($end - $start)));
    }

    // ------------------------------------------------------------------
    // An invoice's due schedule (1.70.2): the one door every screen that
    // shows or charges an amount due goes through, so the amount shown and
    // the amount charged always agree. A season before TeamOversight_Fees::
    // FEE_TIMELINE_FROM keeps the 1.69 schedule above, returned verbatim
    // (get_overdue(), get_paid_through_date(), get_overdue_since(),
    // render_fee_progress()); a 2027+ season uses the player's own
    // schedule, TeamOversight_Fee_Timeline::schedule(): nothing until the
    // payment window opens (or their start, if later), then evenly up to
    // "Paid in full by", and everything at once once every place has
    // stopped.
    //
    // Invoice rows passed in should carry id, user_id, email, season,
    // invoice_amount, outstanding_amount, fee_raised_at and
    // UNIX_TIMESTAMP(created_date) AS created_ts (behind_floor() looks the
    // last two up, one query, when they're missing). For a list, call
    // TeamOversight_Fee_Timeline::preload_for_invoices() first, so each
    // 2027+ schedule costs no query.
    // ------------------------------------------------------------------

    /**
     * Everything about an invoice's schedule in one array:
     *   engine        'season' (the 1.69 schedule) or 'timeline' (2027+)
     *   scheduled     it has a schedule (season dates, or an earlier
     *                 calendar year's season, which is all due)
     *   fee, paid, outstanding
     *   due_today     what the schedule has due by today (null unscheduled)
     *   due_pct       the same as a percentage of the fee (null unscheduled)
     *   overdue       due by today - paid, never more than outstanding
     *   paid_through  the day the schedule catches up with what's paid
     *   next_due      'season': paid_through (shown only when nothing is
     *                 overdue, as before); 'timeline': set only then
     *   behind_since  when it fell behind (null when not overdue); for
     *                 2027+ never before behind_floor()
     *   fell_behind   when the schedule overtook what was paid (2027+:
     *                 before the floor is applied)
     *   window_from, window_to, stopped_on   2027+ only: the player's own
     *                 window (W0, W1) and the stop everything falls due on
     *   progress_html the thin progress bar members see
     */
    public static function invoice_schedule($invoice) {
        $invoice = (object) $invoice;
        if (TeamOversight_Fees::timeline_applies($invoice->season)) {
            $schedule = TeamOversight_Fee_Timeline::schedule($invoice);
            $schedule['engine'] = 'timeline';
            $schedule['progress_html'] = self::timeline_progress_html($schedule);
            return $schedule;
        }
        $amount = $invoice->invoice_amount;
        $outstanding = $invoice->outstanding_amount;
        $season = $invoice->season;
        $past = intval($season) > 0 && intval($season) < intval(wp_date('Y'));
        $factor = $past ? 1.0 : self::get_expected_factor($season);
        $paid_through = self::get_paid_through_date($amount, $outstanding, $season);
        $behind_since = self::get_overdue_since($invoice);
        return array(
            'engine' => 'season',
            'scheduled' => $factor !== null,
            'fee' => round(floatval($amount), 2),
            'paid' => round(floatval($amount) - floatval($outstanding), 2),
            'outstanding' => round(max(0, floatval($outstanding)), 2),
            'fraction' => $factor,
            'due_today' => $factor === null ? null : round(floatval($amount) * $factor, 2),
            'due_pct' => $factor === null ? null : (int) round($factor * 100),
            'overdue' => self::get_overdue($amount, $outstanding, $season),
            'paid_through' => $paid_through,
            'next_due' => $paid_through,
            'behind_since' => $behind_since,
            'fell_behind' => $behind_since,
            'window_from' => null,
            'window_to' => null,
            'stopped_on' => null,
            'progress_html' => self::render_fee_progress($amount, $outstanding, $season),
        );
    }

    /** Overdue now on the invoice's schedule (get_overdue() verbatim before 2027). */
    public static function invoice_overdue($invoice) {
        $invoice = (object) $invoice;
        if (!TeamOversight_Fees::timeline_applies($invoice->season)) {
            return self::get_overdue($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
        }
        $schedule = TeamOversight_Fee_Timeline::schedule($invoice);
        return $schedule['overdue'];
    }

    /**
     * The next payment date ('YYYY-MM-DD') or null. Before 2027 this is
     * get_paid_through_date() verbatim, which callers show only when
     * nothing is overdue and something is outstanding (as they always
     * have); for 2027+ it is null unless that holds.
     */
    public static function invoice_next_due($invoice) {
        $invoice = (object) $invoice;
        if (!TeamOversight_Fees::timeline_applies($invoice->season)) {
            return self::get_paid_through_date($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
        }
        $schedule = TeamOversight_Fee_Timeline::schedule($invoice);
        return $schedule['next_due'];
    }

    /** When the invoice fell behind, or null (get_overdue_since() verbatim before 2027; floored for 2027+). */
    public static function invoice_behind_since($invoice) {
        $invoice = (object) $invoice;
        if (!TeamOversight_Fees::timeline_applies($invoice->season)) {
            return self::get_overdue_since($invoice);
        }
        $schedule = TeamOversight_Fee_Timeline::schedule($invoice);
        return $schedule['behind_since'];
    }

    /** The members' progress bar for the invoice (render_fee_progress() verbatim before 2027). */
    public static function invoice_progress_html($invoice) {
        $invoice = (object) $invoice;
        if (!TeamOversight_Fees::timeline_applies($invoice->season)) {
            return self::render_fee_progress($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
        }
        return self::timeline_progress_html(TeamOversight_Fee_Timeline::schedule($invoice));
    }

    /**
     * The progress bar for a 2027+ schedule: fill = share of the fee paid
     * (red while anything is overdue), marker = the share due by today.
     * Empty without a schedule or a fee.
     */
    private static function timeline_progress_html($schedule) {
        $parts = self::timeline_progress_parts($schedule);
        if ($parts === null) {
            return '';
        }
        $paid_pct = $parts['paid_pct'];
        $due_pct = $parts['due_pct'];
        return '<div class="fee-progress" title="' . esc_attr('Paid ' . $paid_pct . '% — ' . $due_pct . '% is due by today on your schedule') . '">'
            . '<div class="fee-progress-fill fee-progress-' . $parts['state'] . '" style="width: ' . min(100, $paid_pct) . '%;"></div>'
            . '<div class="fee-progress-marker" style="left: ' . $due_pct . '%;"></div>'
            . '</div>'
            . '<p class="fee-progress-caption">' . esc_html($parts['caption']) . '</p>';
    }

    /** timeline_progress_html()'s numbers as plain parts (see fee_progress_parts()). */
    private static function timeline_progress_parts($schedule) {
        $fee = floatval($schedule['fee']);
        if (empty($schedule['scheduled']) || $fee <= 0) {
            return null;
        }
        $paid_pct = (int) round(max(0, min(1, floatval($schedule['paid']) / $fee)) * 100);
        $due_pct = max(0, min(100, intval($schedule['due_pct'])));
        return array(
            'paid_pct' => $paid_pct,
            'due_pct' => $due_pct,
            'state' => floatval($schedule['overdue']) > 0 ? 'behind' : 'ontrack',
            'caption' => 'Paid ' . $paid_pct . '% · ' . $due_pct . '% due by today',
        );
    }

    /**
     * The members' progress bar for an invoice as plain parts (paid_pct,
     * due_pct, state, caption), or null when members see no bar: the same
     * numbers and rule as invoice_progress_html(), for emails, which can't
     * use the page's bar. Pass the invoice's schedule when it's already
     * worked out (a 2027+ one is then not computed again).
     */
    public static function invoice_progress_parts($invoice, $schedule = null) {
        $invoice = (object) $invoice;
        if (!TeamOversight_Fees::timeline_applies($invoice->season)) {
            return self::fee_progress_parts($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
        }
        return self::timeline_progress_parts($schedule !== null ? $schedule : TeamOversight_Fee_Timeline::schedule($invoice));
    }

    /**
     * A 2027+ schedule in a member's words, with no amounts: when their
     * fee falls due. '' when it isn't on a schedule.
     */
    public static function describe_member_schedule($schedule) {
        if (empty($schedule['scheduled'])) {
            return '';
        }
        $today = current_time('Y-m-d');
        $fmt = array('TeamOversight_Fee_Timeline', 'format_date');
        if (empty($schedule['window_from'])) {
            return 'That season is over, so anything still owing is due now.';
        }
        if (!empty($schedule['stopped_on']) && $today >= $schedule['stopped_on']) {
            return 'You stopped on ' . call_user_func($fmt, $schedule['stopped_on']) . ', so everything for the time you played is due now.';
        }
        if ($schedule['window_from'] >= $schedule['window_to']) {
            $started = $today >= $schedule['window_from'];
            return 'Your fee ' . ($started ? 'fell' : 'falls') . ' due in full on ' . call_user_func($fmt, $schedule['window_from']) . ', the day you ' . ($started ? 'started' : 'start') . '.';
        }
        $text = 'Your fee falls due evenly from ' . call_user_func($fmt, $schedule['window_from']) . ' to ' . call_user_func($fmt, $schedule['window_to'])
            . ($today < $schedule['window_from'] ? ', so nothing is due before ' . call_user_func($fmt, $schedule['window_from']) : '') . '.';
        if (!empty($schedule['stopped_on'])) {
            $text .= ' You stop on ' . call_user_func($fmt, $schedule['stopped_on']) . ': anything still owing falls due that day.';
        }
        return $text;
    }

    // ------------------------------------------------------------------
    // Fee standing (coach portal confirmed players, Payment Management)
    // ------------------------------------------------------------------

    /**
     * Days behind the schedule at which a player is flagged: they shouldn't
     * train until it's sorted with the club (club decision).
     */
    const STANDING_FLAG_DAYS = 30;

    /**
     * Where each person stands on fees: how much of $season's fee is paid,
     * and how long they've been behind the linear schedule across ALL their
     * invoices, so a debt left from an earlier season (fully overdue, as for
     * the reminder emails) counts too. Behind means at least $1 overdue.
     * Invoices marked with a payment arrangement still count as behind but
     * never towards the flag. The one place this is worked out: the coach
     * portal and Payment Management both use it.
     *
     * Two rules keep the clock honest. An invoice is never behind from
     * before its fee was billed: the later of its creation (created_date,
     * on the database clock, so converted to the site's date with that
     * day's offset) and its last rise (fee_raised_at, by a re-price or Edit
     * Fee; see TeamOversight_Fees::fee_rise_fields()). So a player joining
     * mid-season on a pro-rated fee, a late fee release or a fee raised
     * mid-season starts at that day, not the season start; a lower fee or a
     * re-save never restarts it. For seasons before 2027 the schedule
     * itself still runs from the season start, so from that day they must
     * catch up with it (the 1.69 stopgap, kept exactly). A 2027+ invoice
     * (1.70.2) uses the player's own schedule (TeamOversight_Fee_Timeline::
     * schedule()), whose behind date is already floored by behind_floor():
     * billed, raised, the latest recorded change that put more money due,
     * and the payment window moved earlier. Where it can't be exact it
     * errs towards not flagging (every rise restarts the clock). And only
     * an invoice at least $1 overdue sets the date (or names its season as
     * owing), so cents left on an old invoice can't age a fresh debt; when
     * only small amounts add up to $1, the latest of their dates is used
     * and their seasons are named.
     *
     * An arrangement covers an invoice only up to its fee when the
     * arrangement was recorded: a rise after it counts again (from the
     * rise) until the arrangement is recorded again.
     *
     * Invoices belong to their account: one with an account counts only for
     * that account, so nobody gets another account's invoices through an
     * email they now use. One with no account (an old row) still goes by its
     * email, and so does a person with no account.
     *
     * $people: array of array('user_id' => int, 'email' => string), keyed as
     * the caller likes; returns the same keys, each an array:
     *   has_invoice     there's a $season invoice (perhaps at $0)
     *   fee, paid       $season's fee and what's paid of it (0 with no invoice)
     *   paid_pct        0-100 of $season's fee, null with no fee
     *   scheduled       $season has season dates (without them it is never behind)
     *   overdue         $ overdue across all invoices
     *   days_behind     days since their debt fell behind
     *   flag_days       the same, leaving out invoices with an arrangement
     *   flagged         flag_days >= STANDING_FLAG_DAYS
     *   arrangement     an overdue invoice has a payment arrangement covering it
     *   arrangement_held  the person's arrangement, overdue or not: array(note,
     *                   at, by) from the most recently recorded, null if none
     *                   (admins only)
     *   other_seasons   other seasons at least $1 overdue (or, when only small
     *                   amounts add up to $1, every other season overdue), oldest first
     *   state           none | paid | ontrack | unscheduled | behind | arrangement | flagged
     *   due_pct, window_from, window_to, stopped_on   (1.70.2) a 2027+
     *                   $season invoice's own schedule: the share of the fee
     *                   due by today, their window (W0, W1) and the stop
     *                   everything falls due on; null otherwise.
     *                   Percentages and dates only (the coach portal shows them)
     * One invoice query for everyone, plus one for the 2027+ places and one
     * for their floors (preloaded), however many people.
     */
    public static function get_fee_standings($people, $season) {
        global $wpdb;

        $season = (string) $season;
        $result = array();
        if (empty($people)) {
            return $result;
        }

        $who = array();
        $user_ids = array();
        $emails = array();
        foreach ($people as $key => $person) {
            $email = strtolower(trim(isset($person['email']) ? (string) $person['email'] : ''));
            $user_id = isset($person['user_id']) ? intval($person['user_id']) : 0;
            if ($user_id <= 0 && $email !== '') {
                $user_id = max(0, intval(TeamOversight_Fees::resolve_user_id($email)));
            }
            $mine = $email !== '' ? array($email) : array();
            if ($user_id > 0) {
                $account = get_userdata($user_id);
                if ($account && $account->user_email) {
                    $mine[] = strtolower($account->user_email);
                }
                $user_ids[] = $user_id;
            }
            $who[$key] = array('user_id' => $user_id, 'emails' => array_values(array_unique($mine)));
            $emails = array_merge($emails, $mine);
        }
        $user_ids = array_values(array_unique($user_ids));
        $emails = array_values(array_unique($emails));

        $where = array();
        $params = array();
        if ($user_ids) {
            $where[] = 'user_id IN (' . implode(',', array_fill(0, count($user_ids), '%d')) . ')';
            $params = array_merge($params, $user_ids);
        }
        if ($emails) {
            $where[] = 'email IN (' . implode(',', array_fill(0, count($emails), '%s')) . ')';
            $params = array_merge($params, $emails);
        }
        $params[] = $season;
        $invoices = $where ? $wpdb->get_results($wpdb->prepare("
            SELECT id, user_id, email, season, invoice_amount, outstanding_amount, fee_raised_at,
                UNIX_TIMESTAMP(created_date) AS created_ts,
                payment_arrangement, payment_arrangement_at, payment_arrangement_note, payment_arrangement_by
            FROM {$wpdb->prefix}team_invoices
            WHERE (" . implode(' OR ', $where) . ") AND (season = %s OR outstanding_amount > 0 OR payment_arrangement = 1)
        ", $params)) : array();
        // created_date is the database's clock (CURRENT_TIMESTAMP, usually
        // UTC); UNIX_TIMESTAMP reads it in the database's zone and wp_date
        // gives the site's date for that moment, daylight saving included.
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);

        $scheduled = self::get_expected_factor($season) !== null;
        $today = strtotime(current_time('Y-m-d'));
        foreach ($who as $key => $person) {
            $result[$key] = self::standing_from_invoices($person, $invoices, $season, $scheduled, $today);
        }
        return $result;
    }

    /**
     * One person's fee standing (one get_fee_standings() entry, same keys)
     * from invoice rows already in hand: the second half of
     * get_fee_standings(), which runs it for each person over its one
     * invoice query. $person: array(user_id, emails (lower case)), the
     * identity get_fee_standings() works out; only the invoices that belong
     * to it count (the same identity rule). $invoices: invoice rows with the
     * columns get_fee_standings() selects. A 2027+ invoice may carry its
     * schedule already worked out in ->schedule (a
     * TeamOversight_Fee_Timeline::schedule() array): the How it works page
     * prices a hypothetical player in memory that way, with no invoice or
     * places in the database. $scheduled / $today_ts: the season has dates,
     * and the site's today as a timestamp (worked out here when null).
     * Reads only.
     */
    public static function standing_from_invoices($person, $invoices, $season, $scheduled = null, $today_ts = null) {
        $season = (string) $season;
        $person = array(
            'user_id' => isset($person['user_id']) ? intval($person['user_id']) : 0,
            'emails' => isset($person['emails']) ? array_values((array) $person['emails']) : array(),
        );
        if ($scheduled === null) {
            $scheduled = self::get_expected_factor($season) !== null;
        }
        $today = $today_ts !== null ? intval($today_ts) : strtotime(current_time('Y-m-d'));
        $days_since = function ($date) use ($today) {
            return $date ? max(0, (int) floor(($today - strtotime($date)) / DAY_IN_SECONDS)) : 0;
        };

        $has_invoice = false;
        $fee = 0.0;
        $paid = 0.0;
        $overdue = 0.0;
        $flag_overdue = 0.0;
        // Earliest date an invoice at least $1 overdue fell behind; and,
        // in case only small amounts add up to $1, the latest of them.
        $since = $small_since = null;
        $flag_since = $flag_small_since = null;
        $arrangement = false;
        $held = null;
        $other_seasons = array();
        $small_seasons = array();
        $season_schedule = null;
        foreach ((array) $invoices as $invoice) {
            $invoice_uid = intval($invoice->user_id);
            $is_mine = ($invoice_uid > 0 && $person['user_id'] > 0)
                ? $invoice_uid === $person['user_id']
                : in_array(strtolower((string) $invoice->email), $person['emails'], true);
            if (!$is_mine) {
                continue;
            }
            if (intval($invoice->payment_arrangement) === 1 && ($held === null || (string) $invoice->payment_arrangement_at > $held['at'])) {
                $held = array('note' => (string) $invoice->payment_arrangement_note, 'at' => (string) $invoice->payment_arrangement_at, 'by' => intval($invoice->payment_arrangement_by));
            }
            if ((string) $invoice->season === $season) {
                $has_invoice = true;
                $fee += floatval($invoice->invoice_amount);
                $paid += floatval($invoice->invoice_amount) - floatval($invoice->outstanding_amount);
            }
            if (TeamOversight_Fees::timeline_applies($invoice->season)) {
                // 2027+: the player's own schedule; its behind date is
                // already floored (behind_floor()).
                $schedule = (isset($invoice->schedule) && is_array($invoice->schedule)) ? $invoice->schedule : TeamOversight_Fee_Timeline::schedule($invoice);
                if ((string) $invoice->season === $season && $season_schedule === null) {
                    $season_schedule = $schedule;
                }
                $owed = $schedule['overdue'];
                if ($owed <= 0) {
                    continue;
                }
                $overdue += $owed;
                $fell_behind = $schedule['behind_since'];
            } else {
                $owed = self::get_overdue($invoice->invoice_amount, $invoice->outstanding_amount, $invoice->season);
                if ($owed <= 0) {
                    continue;
                }
                $overdue += $owed;
                $fell_behind = self::get_overdue_since($invoice);
                $created = intval($invoice->created_ts) > 0 ? wp_date('Y-m-d', intval($invoice->created_ts)) : '';
                $billed = max($created, substr((string) $invoice->fee_raised_at, 0, 10));
                if ($fell_behind && $billed !== '' && $billed > $fell_behind) {
                    $fell_behind = $billed;
                }
            }
            if ($fell_behind) {
                if ($owed >= 1 && ($since === null || $fell_behind < $since)) {
                    $since = $fell_behind;
                }
                if ($small_since === null || $fell_behind > $small_since) {
                    $small_since = $fell_behind;
                }
            }
            if ((string) $invoice->season !== $season) {
                if ($owed >= 1) {
                    $other_seasons[] = (string) $invoice->season;
                } else {
                    $small_seasons[] = (string) $invoice->season;
                }
            }
            // Both site-time datetimes, so comparing the strings is safe.
            $covered = intval($invoice->payment_arrangement) === 1
                && ((string) $invoice->fee_raised_at === '' || (string) $invoice->fee_raised_at <= (string) $invoice->payment_arrangement_at);
            if ($covered) {
                $arrangement = true;
                continue;
            }
            $flag_overdue += $owed;
            if ($fell_behind) {
                if ($owed >= 1 && ($flag_since === null || $fell_behind < $flag_since)) {
                    $flag_since = $fell_behind;
                }
                if ($flag_small_since === null || $fell_behind > $flag_small_since) {
                    $flag_small_since = $fell_behind;
                }
            }
        }
        if ($since === null) {
            $since = $small_since;
            // No single invoice is $1 overdue: if they're behind, the
            // small ones are what make them so, so name their seasons.
            if ($overdue >= 1) {
                $other_seasons = array_merge($other_seasons, $small_seasons);
            }
        }
        if ($flag_since === null) {
            $flag_since = $flag_small_since;
        }

        $behind = $overdue >= 1;
        $days_behind = $behind ? $days_since($since) : 0;
        $flag_days = $flag_overdue >= 1 ? $days_since($flag_since) : 0;
        $flagged = $flag_overdue >= 1 && $flag_days >= self::STANDING_FLAG_DAYS;
        $other_seasons = array_values(array_unique($other_seasons));
        sort($other_seasons);

        if ($flagged) {
            $state = 'flagged';
        } elseif ($behind && $flag_overdue < 1) {
            $state = 'arrangement';
        } elseif ($behind) {
            $state = 'behind';
        } elseif ($fee < 0.01) {
            $state = 'none';
        } elseif ($fee - $paid < 0.01) {
            $state = 'paid';
        } else {
            $state = $scheduled ? 'ontrack' : 'unscheduled';
        }

        return array(
            'has_invoice' => $has_invoice,
            'fee' => round($fee, 2),
            'paid' => round($paid, 2),
            'paid_pct' => $fee >= 0.01 ? (int) floor(max(0, min(1, $paid / $fee)) * 100) : null,
            'scheduled' => $scheduled,
            'overdue' => round($overdue, 2),
            'days_behind' => $days_behind,
            'flag_days' => $flag_days,
            'flagged' => $flagged,
            'arrangement' => $arrangement,
            'arrangement_held' => $held,
            'other_seasons' => $other_seasons,
            'state' => $state,
            'due_pct' => $season_schedule ? $season_schedule['due_pct'] : null,
            'window_from' => $season_schedule ? $season_schedule['window_from'] : null,
            'window_to' => $season_schedule ? $season_schedule['window_to'] : null,
            'stopped_on' => $season_schedule ? $season_schedule['stopped_on'] : null,
        );
    }

    /**
     * Record or end a payment arrangement (Payment Management). It covers
     * the person's debt, not one season: recording marks the chosen invoice
     * and every other invoice of theirs with money still owing, so an
     * earlier season's leftover is covered too; ending clears every one of
     * theirs that has it. Those invoices still count as behind, but never
     * flag the player as not to train. Invoices belong to their account
     * (one with no account goes by its email). The note is for admins only.
     * Logged once. Returns false when the invoice doesn't exist.
     */
    public static function set_payment_arrangement($invoice_id, $on, $note = '') {
        global $wpdb;

        $invoice = $wpdb->get_row($wpdb->prepare("
            SELECT id, user_id, email, season FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", intval($invoice_id)));
        if (!$invoice) {
            return false;
        }

        $user_id = intval($invoice->user_id) > 0 ? intval($invoice->user_id) : max(0, intval(TeamOversight_Fees::resolve_user_id($invoice->email)));
        $emails = array(strtolower((string) $invoice->email));
        $account = $user_id ? get_userdata($user_id) : null;
        if ($account && $account->user_email) {
            $emails[] = strtolower($account->user_email);
        }
        $emails = array_values(array_unique($emails));
        // The same identity rule as get_fee_standings(): with an account,
        // its invoices plus no-account ones under its emails; without one,
        // everything under the email.
        $in = implode(',', array_fill(0, count($emails), '%s'));
        if ($user_id > 0) {
            $mine = "((user_id > 0 AND user_id = %d) OR ((user_id IS NULL OR user_id = 0) AND email IN ($in)))";
            $params = array_merge(array(intval($invoice->id), $user_id), $emails);
        } else {
            $mine = "email IN ($in)";
            $params = array_merge(array(intval($invoice->id)), $emails);
        }
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT id, season FROM {$wpdb->prefix}team_invoices
            WHERE id = %d
                OR ($mine AND " . ($on ? 'outstanding_amount > 0' : 'payment_arrangement = 1') . ")
            ORDER BY season, id
        ", $params));

        $note = mb_substr(trim((string) $note), 0, 255);
        $fields = $on
            ? array('payment_arrangement' => 1, 'payment_arrangement_note' => $note, 'payment_arrangement_at' => current_time('mysql'), 'payment_arrangement_by' => get_current_user_id())
            : array('payment_arrangement' => 0, 'payment_arrangement_note' => null, 'payment_arrangement_at' => null, 'payment_arrangement_by' => null);
        $seasons = array();
        $ids = array();
        foreach ($rows as $row) {
            $wpdb->update("{$wpdb->prefix}team_invoices", $fields, array('id' => $row->id));
            $seasons[] = $row->season;
            $ids[] = '#' . $row->id;
        }

        TeamOversight_Log::add(
            'payment_arrangement',
            ($on ? 'Payment arrangement recorded' : 'Payment arrangement ended') . ' for ' . implode(', ', array_unique($seasons)) . ' fees (invoice ' . implode(', ', $ids) . ')' . ($on && $note !== '' ? ': ' . $note : ''),
            array('user_id' => $user_id)
        );
        return true;
    }

    /**
     * One person's standing in words, without dollar amounts (the coach
     * portal shows percentages only): "40% paid · 3 weeks behind".
     */
    public static function describe_standing($standing) {
        if ($standing['state'] === 'none') {
            return !empty($standing['has_invoice']) ? 'no fee' : 'no fee yet';
        }
        if ($standing['state'] === 'paid') {
            return 'paid in full';
        }
        $lead = array();
        if ($standing['paid_pct'] !== null) {
            $lead[] = $standing['paid_pct'] . '% paid';
        }
        if ($standing['other_seasons']) {
            $lead[] = implode(', ', $standing['other_seasons']) . ' fees owing';
        }
        $parts = $lead ? array(implode(', ', $lead)) : array();
        // Time behind leaves out invoices with an arrangement (the flag's
        // measure).
        $behind = self::describe_behind($standing['flag_days']);
        if ($standing['state'] === 'flagged') {
            $parts[] = $behind . ' — no training';
        } elseif ($standing['state'] === 'behind') {
            $parts[] = $behind;
        } elseif ($standing['state'] === 'arrangement') {
            $parts[] = 'payment arrangement';
        } elseif ($standing['state'] === 'ontrack') {
            $parts[] = 'on track';
        }
        return implode(' · ', $parts);
    }

    /**
     * One person's fee standing as the pill coaches see on the team list
     * (and admins on Member Lookup's Fee timeline card): percentage paid
     * and how far behind, never an amount (fees differ by class, and some
     * are set by hand, so a reduced fee would show). More than a month
     * behind is flagged: they shouldn't train until it's sorted with the
     * club. The tooltip explains the schedule: for 2026 and earlier the
     * season-long one, as before; for 2027+ (1.70.2) the player's own
     * window, in percentages and dates only. $standing: one
     * get_fee_standings() entry. Style it with standing_pill_css().
     */
    public static function render_standing_pill($standing, $season) {
        $pill = self::standing_pill_parts($standing, $season);
        return '<span class="cac-fee cac-fee-' . esc_attr($pill['state']) . '" title="' . esc_attr($pill['title']) . '">'
            . ($pill['flag'] ? '&#9888; ' : '')
            . esc_html($pill['text']) . '</span>';
    }

    /**
     * What render_standing_pill() draws, as plain text: state (the
     * cac-fee-<state> class), title (the tooltip), text ("Fees: ...") and
     * flag (the warning sign in front). The How it works calculator sends
     * these to its script, which builds the same pill with textContent.
     * Percentages and dates only, never an amount.
     */
    public static function standing_pill_parts($standing, $season) {
        $season = (string) $season;
        // Before release a $0 invoice is a fee taken back until then (any
        // payment kept as credit), not an exemption.
        if ($standing['state'] === 'none' && !TeamOversight_Fees::fees_released($season)) {
            $standing['has_invoice'] = false;
        }
        if ($standing['state'] === 'none') {
            $title = !empty($standing['has_invoice']) ? 'They have no fee to pay for ' . $season . '.' : 'No ' . $season . ' fee has been issued for them yet.';
        } else {
            if (TeamOversight_Fees::timeline_applies($season)) {
                $title = self::standing_schedule_title($standing, $season);
            } else {
                $dates = TeamOversight_Fees::get_season_dates($season);
                $factor = self::get_expected_factor($season);
                $title = ($dates && $factor !== null)
                    ? 'Fees fall due evenly across the season (' . date('j M', strtotime($dates['start'])) . ' – ' . date('j M Y', strtotime($dates['end'])) . '), and ' . intval(round($factor * 100)) . '% of it has gone.'
                    : 'No season dates are set yet, so nothing falls due on a schedule.';
            }
            if ($standing['other_seasons']) {
                $title .= ' Includes fees still owing from ' . implode(', ', $standing['other_seasons']) . '.';
            }
            if ($standing['arrangement']) {
                $title .= ' The club has agreed a payment arrangement.';
            }
            $title .= ' A month or more behind means they shouldn\'t train until it\'s sorted with the club.';
        }
        return array(
            'state' => (string) $standing['state'],
            'title' => $title,
            'text' => 'Fees: ' . self::describe_standing($standing),
            'flag' => $standing['state'] === 'flagged',
        );
    }

    /**
     * The 2027+ pill tooltip's first sentence: the player's own schedule
     * from the standing's due_pct / window_from / window_to / stopped_on.
     * Percentages and dates only, never an amount.
     */
    private static function standing_schedule_title($standing, $season) {
        if (!TeamOversight_Fees::get_season_dates($season)) {
            return 'No season dates are set yet, so nothing falls due on a schedule.';
        }
        if (!isset($standing['due_pct']) || $standing['due_pct'] === null) {
            return 'No ' . $season . ' fee has been issued for them yet.';
        }
        $today = current_time('Y-m-d');
        $fmt = array('TeamOversight_Fee_Timeline', 'format_date');
        $stopped_on = !empty($standing['stopped_on']) ? (string) $standing['stopped_on'] : '';
        if ($stopped_on !== '' && $today >= $stopped_on) {
            return 'They stopped on ' . call_user_func($fmt, $stopped_on) . ', so everything for the time played is due now.';
        }
        if (empty($standing['window_from']) || empty($standing['window_to'])) {
            return 'The ' . $season . ' season is over, so everything still owing is due now.';
        }
        if ($standing['window_from'] >= $standing['window_to']) {
            $title = 'They started on or after the paid-in-full date, so all of it ' . ($today >= $standing['window_from'] ? 'fell' : 'falls') . ' due on ' . call_user_func($fmt, $standing['window_from']) . '.';
        } else {
            $pct = intval($standing['due_pct']);
            $title = 'Fees fall due evenly from ' . call_user_func($fmt, $standing['window_from']) . ' to ' . call_user_func($fmt, $standing['window_to']) . '; '
                . ($pct >= 100 ? 'all of it is due now' : ($pct <= 0 ? 'nothing is due yet' : $pct . '% is due now')) . '.';
        }
        if ($stopped_on !== '') {
            $title .= ' They stop on ' . call_user_func($fmt, $stopped_on) . ', when the rest for the time played falls due.';
        }
        return $title;
    }

    /**
     * The fee standing pill's CSS, every rule under $scope (a selector such
     * as '.coach-portal' or '.murvc-lookup'), shared by the coach portal and
     * Member Lookup. Sizes follow the coach portal's --cp-* tokens where the
     * page defines them.
     */
    public static function standing_pill_css($scope) {
        $scope = trim(preg_replace('/[^A-Za-z0-9_.#\- ]/', '', (string) $scope));
        $rules = array(
            '.cac-fee' => 'display: inline-flex; align-items: center; justify-content: center; box-sizing: border-box; min-height: var(--cp-control-h, 0); padding: 4px 12px; font-size: 13px; font-weight: 600; line-height: 1.25; text-align: center; border: 1px solid var(--cp-border, #c3c4c7); border-radius: var(--cp-radius, 4px); background: #f6f7f7; color: var(--cp-text, #1d2327); cursor: help;',
            '.cac-fee-paid, .cac-fee-ontrack' => 'background: #e8f5ea; border-color: #2e8540; color: #1e6b2a;',
            '.cac-fee-behind' => 'background: #fff4e0; border-color: #d18a00; color: #7a4a00;',
            '.cac-fee-flagged' => 'background: #fce8e8; border-color: #c62d2d; color: #a00;',
            '.cac-fee-arrangement' => 'background: #e8f0fb; border-color: #4f7cc0; color: #1d4f91;',
            '.cac-fee-none' => 'font-weight: 400; color: var(--cp-muted, #646970);',
        );
        $css = '';
        foreach ($rules as $selectors => $body) {
            $scoped = array();
            foreach (explode(',', $selectors) as $selector) {
                $scoped[] = trim($scope . ' ' . trim($selector));
            }
            $css .= implode(', ', $scoped) . ' { ' . $body . " }\n";
        }
        return $css;
    }

    /**
     * Thin progress bar: green/red fill = fraction paid, dark marker = where
     * the schedule says you should be today. Empty string without dates.
     */
    public static function render_fee_progress($invoice_amount, $outstanding_amount, $season) {
        $parts = self::fee_progress_parts($invoice_amount, $outstanding_amount, $season);
        if ($parts === null) {
            return '';
        }
        $paid_pct = $parts['paid_pct'];
        $sched_pct = $parts['due_pct'];

        return '<div class="fee-progress" title="Paid ' . $paid_pct . '% — schedule expects ' . $sched_pct . '%">'
            . '<div class="fee-progress-fill fee-progress-' . $parts['state'] . '" style="width: ' . min(100, $paid_pct) . '%;"></div>'
            . '<div class="fee-progress-marker" style="left: ' . min(100, $sched_pct) . '%;"></div>'
            . '</div>'
            . '<p class="fee-progress-caption">Paid ' . $paid_pct . '% &middot; season ' . $sched_pct . '% elapsed</p>';
    }

    /**
     * render_fee_progress()'s numbers (2026 and earlier) as plain parts, for
     * the email's copy of the bar: paid_pct, due_pct (the marker), state
     * ('ontrack' when the rounded paid % is at least the schedule's),
     * caption. Null when there's no bar (no season dates, or no fee).
     */
    private static function fee_progress_parts($invoice_amount, $outstanding_amount, $season) {
        $expected = self::get_expected_factor($season);
        $invoice_amount = floatval($invoice_amount);
        if ($expected === null || $invoice_amount <= 0) {
            return null;
        }

        $paid_pct = (int) round(max(0, min(1, ($invoice_amount - floatval($outstanding_amount)) / $invoice_amount)) * 100);
        $sched_pct = (int) round($expected * 100);
        return array(
            'paid_pct' => $paid_pct,
            'due_pct' => $sched_pct,
            'state' => $paid_pct >= $sched_pct ? 'ontrack' : 'behind',
            'caption' => 'Paid ' . $paid_pct . '% · season ' . $sched_pct . '% elapsed',
        );
    }

    /**
     * The pay box, shared by [member_fees] and the Ready to Play fees
     * step. Members kept missing that the amount is theirs to choose —
     * a prefilled box reads as fixed — so the choice is now explicit
     * radio options and the button states exactly what it will charge.
     * The chosen option is resolved server-side, so it holds without JS.
     *
     * $options (1.76.0) turns it into the DEPOSIT box of an accepted offer,
     * drawn by render_deposit_pay_box(); empty = the box exactly as it
     * always was (this function is otherwise unchanged from 1.75.3).
     */
    public static function render_pay_box($outstanding, $overdue, $class = 'member-fees-pay-form', $options = array()) {
        if (is_array($options) && !empty($options['action'])) {
            return self::render_deposit_pay_box($outstanding, $class, $options);
        }
        $outstanding = round(floatval($outstanding), 2);
        $overdue = round(min(floatval($overdue), $outstanding), 2);
        $show_overdue = ($overdue >= 1 && $overdue < $outstanding);
        $uid = 'murvc-pay-' . wp_rand(1000, 9999);

        ob_start();
        ?>
        <form method="post" class="<?php echo esc_attr($class); ?> murvc-pay-box" id="<?php echo esc_attr($uid); ?>">
            <h4>Make a payment</h4>
            <p class="murvc-pay-intro">You can pay <strong>any amount, any time</strong> — pay it off gradually or all at once.</p>

            <?php if ($show_overdue): ?>
                <label class="murvc-pay-option">
                    <input type="radio" name="murvc_pay_choice" value="overdue" checked>
                    <span>Pay what's <strong>overdue now</strong> — $<?php echo number_format($overdue, 2); ?></span>
                </label>
            <?php endif; ?>

            <label class="murvc-pay-option">
                <input type="radio" name="murvc_pay_choice" value="full" <?php checked(!$show_overdue); ?>>
                <span>Pay the <strong>full remaining balance</strong> — $<?php echo number_format($outstanding, 2); ?></span>
            </label>

            <label class="murvc-pay-option">
                <input type="radio" name="murvc_pay_choice" value="other">
                <span>Pay a <strong>different amount</strong></span>
            </label>

            <p class="murvc-pay-custom">
                <label for="<?php echo esc_attr($uid); ?>-amount">Amount ($)</label>
                <input type="number" name="murvc_pay_amount" id="<?php echo esc_attr($uid); ?>-amount"
                       min="1" max="<?php echo esc_attr(number_format($outstanding, 2, '.', '')); ?>" step="0.01"
                       placeholder="e.g. 50.00">
                <small>Anything from $1 up to $<?php echo number_format($outstanding, 2); ?>.</small>
            </p>

            <input type="hidden" name="murvc_pay_action" value="pay_fees">
            <?php wp_nonce_field('murvc_pay_fees', 'murvc_pay_nonce'); ?>
            <button type="submit" class="button button-primary murvc-pay-submit">Continue to payment</button>
        </form>

        <script>
        (function () {
            var form = document.getElementById(<?php echo wp_json_encode($uid); ?>);
            if (!form) { return; }
            var custom = form.querySelector('.murvc-pay-custom');
            var amount = form.querySelector('input[name="murvc_pay_amount"]');
            var button = form.querySelector('.murvc-pay-submit');
            var amounts = {
                overdue: <?php echo wp_json_encode(number_format($overdue, 2, '.', '')); ?>,
                full: <?php echo wp_json_encode(number_format($outstanding, 2, '.', '')); ?>
            };

            function sync() {
                var choice = form.querySelector('input[name="murvc_pay_choice"]:checked').value;
                var isOther = choice === 'other';
                custom.style.display = isOther ? '' : 'none';
                amount.required = isOther;
                if (isOther) {
                    button.textContent = amount.value ? 'Pay $' + parseFloat(amount.value).toFixed(2) + ' now' : 'Continue to payment';
                } else {
                    button.textContent = 'Pay $' + parseFloat(amounts[choice]).toFixed(2) + ' now';
                }
            }

            form.querySelectorAll('input[name="murvc_pay_choice"]').forEach(function (radio) {
                radio.addEventListener('change', sync);
            });
            amount.addEventListener('input', sync);
            sync();
        })();
        </script>

        <style>
        .murvc-pay-box .murvc-pay-intro { font-size: 13px; color: #555; margin: 0 0 10px 0; }
        .murvc-pay-box .murvc-pay-option { display: block; margin: 0 0 6px 0; cursor: pointer; }
        .murvc-pay-box .murvc-pay-option input { margin-right: 8px; }
        .murvc-pay-box .murvc-pay-custom { margin: 8px 0 12px 26px; }
        .murvc-pay-box .murvc-pay-custom input { width: 130px; margin: 0 8px; }
        .murvc-pay-box .murvc-pay-custom small { display: block; color: #666; font-size: 12px; margin-top: 4px; }
        .murvc-pay-box .murvc-pay-submit { margin-top: 4px; }
        </style>
        <?php
        return ob_get_clean();
    }

    /**
     * The DEPOSIT pay box of an accepted offer
     * (TeamOversight_Offers_Player::render_deposit_box() calls it through
     * render_pay_box($outstanding, 0, $class, $options)). The deposit is paid
     * in ONE payment of one fixed amount (club decision, 28 Oct 2026): no choice of
     * amount, no part payment, no typed amount. The form is the contract in
     * design/offer-api.md section 6.11; its receiver is
     * TeamOversight_Offers::maybe_start_deposit_payment(), which charges
     * exactly the remaining deposit and refuses any other figure.
     * Keys of $options: action (the murvc_pay_action value, 'pay_deposit'),
     * nonce_action (the nonce action for the murvc_pay_nonce field), hidden
     * (name => value hidden fields, the murvc_offer_id), amount (the remaining
     * deposit in dollars; $outstanding when absent), heading and intro (plain
     * text). The amount is posted back as the hidden murvc_pay_amount, so a
     * stale page is refused rather than charged a figure the player didn't
     * see.
     */
    private static function render_deposit_pay_box($outstanding, $class, array $options) {
        $amount = round(floatval(isset($options['amount']) ? $options['amount'] : $outstanding), 2);
        $heading = !empty($options['heading']) ? (string) $options['heading'] : 'Pay your deposit';
        $intro = !empty($options['intro']) ? (string) $options['intro'] : '';

        ob_start();
        ?>
        <form method="post" class="<?php echo esc_attr($class); ?> murvc-pay-box murvc-pay-deposit">
            <h4><?php echo esc_html($heading); ?></h4>
            <?php if ($intro !== ''): ?>
                <p class="murvc-pay-intro"><?php echo esc_html($intro); ?></p>
            <?php endif; ?>
            <p class="murvc-pay-fixed">Amount to pay: <strong>$<?php echo number_format($amount, 2); ?></strong></p>
            <input type="hidden" name="murvc_pay_amount" value="<?php echo esc_attr(number_format($amount, 2, '.', '')); ?>">
            <input type="hidden" name="murvc_pay_action" value="<?php echo esc_attr($options['action']); ?>">
            <?php if (!empty($options['hidden']) && is_array($options['hidden'])): ?>
                <?php foreach ($options['hidden'] as $hidden_name => $hidden_value): ?>
                    <input type="hidden" name="<?php echo esc_attr($hidden_name); ?>" value="<?php echo esc_attr($hidden_value); ?>">
                <?php endforeach; ?>
            <?php endif; ?>
            <input type="hidden" name="murvc_pay_nonce" value="<?php echo esc_attr(wp_create_nonce(isset($options['nonce_action']) ? (string) $options['nonce_action'] : 'murvc_pay_fees')); ?>">
            <button type="submit" class="button button-primary murvc-pay-submit">Pay $<?php echo number_format($amount, 2); ?> now</button>
        </form>

        <style>
        .murvc-pay-box .murvc-pay-intro { font-size: 13px; color: #555; margin: 0 0 10px 0; }
        .murvc-pay-box .murvc-pay-fixed { margin: 0 0 10px 0; }
        .murvc-pay-box .murvc-pay-submit { margin-top: 4px; }
        </style>
        <?php
        return ob_get_clean();
    }

    public static function get_payment_product() {
        if (!function_exists('wc_get_product')) {
            return null;
        }
        $product_id = intval(get_option(self::PAYMENT_PRODUCT_OPTION));
        if (!$product_id) {
            return null;
        }
        $product = wc_get_product($product_id);
        return $product ? $product : null;
    }

    /**
     * What the offers code says about an invoice's money for the player
     * (1.76.0): TeamOversight_Offers::deposit_stage() (stage, words ...), or
     * null for an invoice with no offer, a plain fee invoice, an empty holding
     * invoice, a season before 2027, or if anything goes wrong. A pure read.
     */
    private static function deposit_stage_for($invoice) {
        if (!class_exists('TeamOversight_Offers') || !isset($invoice->season) || !TeamOversight_Offers::applies($invoice->season)) {
            return null;
        }
        try {
            $stage = TeamOversight_Offers::deposit_stage($invoice);
        } catch (\Throwable $e) {
            return null;
        }
        return (is_array($stage) && !empty($stage['stage'])) ? $stage : null;
    }

    /**
     * All invoices for a user (matched by user_id with email fallback),
     * newest season first, each with created_ts (what invoice_schedule()
     * floors the behind clock with).
     */
    public static function get_user_invoices($user) {
        global $wpdb;

        return $wpdb->get_results($wpdb->prepare("
            SELECT *, UNIX_TIMESTAMP(created_date) AS created_ts FROM {$wpdb->prefix}team_invoices
            WHERE user_id = %d OR ((user_id IS NULL OR user_id = 0) AND email = %s)
            ORDER BY season DESC, id
        ", $user->ID, $user->user_email));
    }

    // ------------------------------------------------------------------
    // Member-facing balance + payment form: [member_fees]
    // ------------------------------------------------------------------

    /**
     * [player_fees] — a compact overdue-fees flag. Completely invisible
     * (renders nothing at all) unless the logged-in viewer has overdue
     * fees; when they do, it shows the amount and sends them to the
     * Player Checklist page to pay. Safe to drop on any page.
     *
     * Attributes: url — where the button goes (default /player-checklist/).
     */
    public function render_player_fees($atts = array()) {
        if (!is_user_logged_in()) {
            return '';
        }

        $atts = shortcode_atts(array(
            'url' => home_url('/player-checklist/'),
        ), $atts, 'player_fees');

        $invoices = self::get_user_invoices(wp_get_current_user());
        if (empty($invoices)) {
            return '';
        }

        $overdue = 0;
        foreach ($invoices as $invoice) {
            $overdue += self::invoice_overdue($invoice);
        }
        if ($overdue <= 0) {
            return '';
        }

        return '<div class="murvc-fees-flag">'
            . '<p><strong>You have overdue club fees: $' . number_format($overdue, 2) . '</strong></p>'
            . '<p>Please make a payment to stay on court.</p>'
            . '<p><a class="button button-primary" href="' . esc_url($atts['url']) . '">Go to your Player Checklist</a></p>'
            . '<style>.murvc-fees-flag{border:2px solid #dc3232;background:#fdf0f0;border-radius:8px;padding:14px 18px;max-width:560px;margin:0 0 40px 0;clear:both;overflow:hidden;}.murvc-fees-flag p{margin:5px 0;}</style>'
            . '</div>';
    }

    public function render_member_fees() {
        if (!is_user_logged_in()) {
            $login_url = function_exists('um_get_core_page')
                ? add_query_arg('redirect_to', urlencode(get_permalink()), um_get_core_page('login'))
                : wp_login_url(get_permalink());
            return '<div class="member-fees-panel"><p><strong>Please log in to view your club fees.</strong></p>'
                . '<p><a class="button button-primary" href="' . esc_url($login_url) . '">Log in</a></p></div>';
        }

        $user = wp_get_current_user();
        $invoices = self::get_user_invoices($user);

        if (empty($invoices)) {
            // Deliberately silent. Saying "your fees would appear here"
            // implies the club has nothing on record for them, which isn't
            // safe while legacy fees exist outside this system — better to
            // show nothing than to imply they're square.
            return '';
        }

        $payment_product = self::get_payment_product();
        $total_outstanding = 0;
        $total_overdue = 0;
        // The same schedules maybe_start_payment() charges by (invoice_schedule()).
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);

        ob_start();
        ?>
        <div class="member-fees-panel">
            <h3>Your Club Fees</h3>

            <?php $any_fee = false; ?>
            <?php foreach ($invoices as $invoice): ?>
                <?php
                $paid = self::get_ledger_paid($invoice->id);
                // 1.76.0: a $0 holding invoice that carries an offer's deposit
                // is not a fee, before or after the release: say what the
                // money is (deposit paid, fee not set yet, held for a refund)
                // instead of $0 figures, "in credit" or "all paid up". Null
                // for everyone with no offer, so nothing changes for them.
                $stage = self::deposit_stage_for($invoice);
                $stage_words = $stage ? trim((string) $stage['words']) : '';
                if ($stage_words !== '' && floatval($invoice->invoice_amount) <= 0 && floatval($invoice->outstanding_amount) <= 0):
                    ?>
                    <div class="member-fees-season">
                        <h4><?php echo esc_html($invoice->season); ?> Season</h4>
                        <p class="member-fees-schedule"><?php echo esc_html($stage_words); ?></p>
                    </div>
                    <?php
                    continue;
                endif;
                // Before the club releases a season's fees, an invoice with
                // nothing owing is only a placeholder ($0, or an early
                // payment held as credit): say when the fee comes instead of
                // showing $0 figures. A fee set by hand before the release
                // (money owing) shows as usual.
                if (!TeamOversight_Fees::fees_released($invoice->season) && floatval($invoice->outstanding_amount) <= 0):
                    $release_date = TeamOversight_Fees::get_fee_release_date($invoice->season);
                    ?>
                    <div class="member-fees-season">
                        <h4><?php echo esc_html($invoice->season); ?> Season</h4>
                        <p class="member-fees-schedule"><?php echo esc_html('This season\'s fee hasn\'t been released yet'
                            . ($release_date !== '' ? ': it will appear here on ' . TeamOversight_Fee_Timeline::format_date($release_date) : '') . '.'
                            . ($paid >= 0.01 ? ' The $' . number_format($paid, 2) . ' you\'ve already paid will come off it.' : ' Nothing to pay until then.')); ?></p>
                    </div>
                    <?php
                    continue;
                endif;
                $any_fee = true;
                $credit = round($paid - floatval($invoice->invoice_amount), 2);
                $schedule = self::invoice_schedule($invoice);
                $timeline = $schedule['engine'] === 'timeline';
                $overdue = $schedule['overdue'];
                $total_outstanding += floatval($invoice->outstanding_amount);
                $total_overdue += $overdue;
                $dates = TeamOversight_Fees::get_season_dates($invoice->season);
                ?>
                <div class="member-fees-season">
                    <h4><?php echo esc_html($invoice->season); ?> Season</h4>
                    <?php if ($dates && $timeline): ?>
                        <p class="member-fees-schedule"><?php echo esc_html('Fees cover ' . TeamOversight_Fee_Timeline::format_date($dates['start']) . ' – ' . TeamOversight_Fee_Timeline::format_date($dates['end']) . '. ' . self::describe_member_schedule($schedule)); ?> Pay any amount, as often as you like, as long as you keep ahead of your schedule.</p>
                    <?php elseif ($dates): ?>
                        <p class="member-fees-schedule">Season runs <?php echo esc_html(date('j M Y', strtotime($dates['start']))); ?> &ndash; <?php echo esc_html(date('j M Y', strtotime($dates['end']))); ?>. Fees fall due progressively across the season — pay any amount, as often as you like, as long as you keep ahead of the schedule.</p>
                    <?php endif; ?>
                    <table class="member-fees-table">
                        <tr><th>Season fee</th><td>$<?php echo number_format($invoice->invoice_amount, 2); ?></td></tr>
                        <tr><th>Paid so far</th><td>$<?php echo number_format(max(0, $paid), 2); ?></td></tr>
                        <tr class="member-fees-owing"><th>Remaining</th><td>$<?php echo number_format($invoice->outstanding_amount, 2); ?></td></tr>
                        <?php if ($timeline && $schedule['scheduled']): ?>
                            <tr><th>Due by today</th><td>$<?php echo number_format($schedule['due_today'], 2); ?></td></tr>
                        <?php endif; ?>
                        <tr class="<?php echo $overdue > 0 ? 'member-fees-overdue' : ''; ?>"><th>Overdue now</th><td>$<?php echo number_format($overdue, 2); ?></td></tr>
                        <?php if ($credit >= 0.01 && floatval($invoice->outstanding_amount) <= 0): ?>
                            <tr class="member-fees-uptodate"><th>In credit</th><td>$<?php echo number_format($credit, 2); ?> — you've paid more than this season's fee; the club will offset or refund it.</td></tr>
                        <?php endif; ?>
                        <?php $paid_through = $schedule['next_due']; ?>
                        <?php if ($overdue <= 0 && floatval($invoice->outstanding_amount) > 0 && $paid_through): ?>
                            <tr class="member-fees-uptodate"><th>Next payment due</th><td><?php echo esc_html(date('j M Y', strtotime($paid_through))); ?></td></tr>
                        <?php endif; ?>
                    </table>
                    <?php echo $schedule['progress_html']; ?>
                    <?php if ($stage_words !== ''): ?>
                        <p class="member-fees-schedule"><?php echo esc_html($stage_words); ?></p>
                    <?php endif; ?>
                </div>
            <?php endforeach; ?>

            <?php if ($total_outstanding > 0 && $payment_product): ?>
                <?php echo self::render_pay_box($total_outstanding, $total_overdue); ?>
            <?php elseif ($total_outstanding > 0): ?>
                <p><em>Online payment isn't available yet — please contact the club to arrange payment.</em></p>
            <?php elseif ($any_fee): ?>
                <p><strong>You're all paid up — thank you!</strong></p>
            <?php endif; ?>
        </div>

        <style>
        .member-fees-panel {
            border: 2px solid #e0e0e0;
            border-radius: 8px;
            padding: 20px;
            background: #f9f9f9;
            max-width: 560px;
            /* Breathing room + float containment so the panel never
               collides with UM profile headers rendered below it. */
            margin: 0 0 40px 0;
            clear: both;
            overflow: hidden;
        }

        .member-fees-season {
            background: #fff;
            border: 1px solid #e5e5e5;
            border-radius: 6px;
            padding: 12px 16px;
            margin-bottom: 15px;
        }

        .member-fees-season h4 {
            margin: 0 0 6px 0;
        }

        .member-fees-schedule {
            font-size: 13px;
            color: #666;
        }

        .member-fees-table {
            border-collapse: collapse;
            width: 100%;
        }

        .member-fees-table th {
            text-align: left;
            font-weight: 600;
            color: #444;
            padding: 4px 0;
            width: 50%;
        }

        .member-fees-table td {
            text-align: right;
            padding: 4px 0;
        }

        .member-fees-owing th, .member-fees-owing td {
            border-top: 1px solid #ddd;
            font-weight: 700;
        }

        .member-fees-overdue th, .member-fees-overdue td {
            color: #a00;
            font-weight: 700;
        }

        .member-fees-uptodate th, .member-fees-uptodate td {
            color: #155724;
            font-weight: 600;
        }

        .fee-progress {
            position: relative;
            height: 10px;
            background: #e8e8e8;
            border-radius: 5px;
            margin: 10px 0 2px 0;
            overflow: visible;
        }

        .fee-progress-fill {
            height: 100%;
            border-radius: 5px;
        }

        .fee-progress-ontrack { background: #46b450; }
        .fee-progress-behind { background: #dc3232; }

        .fee-progress-marker {
            position: absolute;
            top: -3px;
            width: 2px;
            height: 16px;
            background: #333;
        }

        .fee-progress-caption {
            font-size: 12px;
            color: #666;
            margin: 2px 0 0 0;
        }

        .member-fees-pay-form input[type="number"] {
            width: 120px;
            padding: 6px;
            font-size: 16px;
        }
        </style>
        <?php
        return ob_get_clean();
    }

    // ------------------------------------------------------------------
    // Pay-any-amount flow
    // ------------------------------------------------------------------

    public function maybe_start_payment() {
        if (!isset($_POST['murvc_pay_action']) || $_POST['murvc_pay_action'] !== 'pay_fees') {
            return;
        }

        if (!is_user_logged_in()) {
            return;
        }

        // 2.3.2: the body is process_pay_post(), so the tests can run it.
        $out = self::process_pay_post($_POST, get_current_user_id());
        if (!empty($out['ok'])) {
            // The notice names the total, whatever the number of season lines.
            wp_safe_redirect(self::to_cart('Your club fee payment of ' . self::money_text($out['amount']) . ' is in your cart.'));
            exit;
        }
    }

    /**
     * The pay box's post ($post as posted, slashed like $_POST) for
     * $user_id, who must be the signed-in user (2.3.2: maybe_start_payment()'s
     * body, public for the tests). The amount is worked out exactly as
     * before: the choice resolved server-side (full, overdue or other),
     * nothing below $1 or with nothing owing, never more than the balance.
     * 2.3.2 (club decision, 11 Dec 2026): the amount is planned oldest
     * season first over the member's invoices (plan_parts(), the same rule
     * the order hook applies), and the cart gets ONE fee payment line PER
     * SEASON (season_lines(), add_fee_payments_to_cart()), so each line is
     * named with its season at checkout and applied only to that season when
     * paid. A season that isn't a plain year makes it one line for every
     * season, as before 2.3.2.
     *
     * Returns array(handled, ok, code, amount, lines): handled = a pay box
     * post; ok = the cart holds the payment; code says why not ('user',
     * 'nonce', 'product', 'amount', 'cart'; 'added' when ok); amount = the
     * total (what the notice names); lines = what was planned for the cart,
     * each array(amount, season), oldest season first, filled before the
     * cart is touched (season '' for the one line of the old way).
     */
    public static function process_pay_post(array $post, $user_id) {
        $out = array('handled' => false, 'ok' => false, 'code' => '', 'amount' => 0.0, 'lines' => array());
        if (!isset($post['murvc_pay_action']) || $post['murvc_pay_action'] !== 'pay_fees') {
            return $out;
        }
        $out['handled'] = true;

        $user_id = intval($user_id);
        if ($user_id <= 0 || get_current_user_id() !== $user_id) {
            $out['code'] = 'user';
            return $out;
        }
        if (!isset($post['murvc_pay_nonce']) || !wp_verify_nonce($post['murvc_pay_nonce'], 'murvc_pay_fees')) {
            $out['code'] = 'nonce';
            return $out;
        }

        $product = self::get_payment_product();
        if (!$product || !function_exists('WC')) {
            $out['code'] = 'product';
            return $out;
        }

        $user = get_userdata($user_id);
        if (!$user) {
            $out['code'] = 'user';
            return $out;
        }
        $invoices = self::get_user_invoices($user);
        $total_outstanding = 0;
        foreach ($invoices as $invoice) {
            $total_outstanding += floatval($invoice->outstanding_amount);
        }

        // Resolve the chosen option server-side so the amount charged is
        // always the one the button named, with or without JS.
        $choice = isset($post['murvc_pay_choice']) ? sanitize_text_field($post['murvc_pay_choice']) : 'other';
        if ($choice === 'full') {
            $amount = round($total_outstanding, 2);
        } elseif ($choice === 'overdue') {
            // The same schedules [member_fees] and Ready to Play show.
            $overdue = 0;
            foreach ($invoices as $invoice) {
                $overdue += self::invoice_overdue($invoice);
            }
            $amount = round(min($overdue, $total_outstanding), 2);
        } else {
            $amount = round(floatval(isset($post['murvc_pay_amount']) ? $post['murvc_pay_amount'] : 0), 2);
        }

        if ($amount < 1 || $total_outstanding <= 0) {
            $out['code'] = 'amount';
            return $out;
        }
        $amount = min($amount, round($total_outstanding, 2));
        $out['amount'] = $amount;

        $lines = self::season_lines(array_reverse($invoices), $amount); // oldest season first
        if ($lines === null) {
            $out['lines'] = array(array('amount' => $amount, 'season' => ''));
            $added = self::add_fee_payment_to_cart($user, $amount);
        } else {
            $out['lines'] = $lines;
            $added = self::add_fee_payments_to_cart($user, $lines);
        }
        $out['ok'] = (bool) $added;
        $out['code'] = $added ? 'added' : 'cart';
        return $out;
    }

    /**
     * How $amount is spread over invoices, oldest season first (pure; 2.3.2:
     * moved here from handle_payment_order(), which still uses it, so the
     * cart's plan and the ledger can't drift). Each part: invoice_id,
     * amount, over (false), season (the invoice's). An invoice owing nothing
     * is skipped. Paid more than is owed (e.g. a cart left over from before a
     * cash payment or fee change): the rest is one more part, over true, on
     * the LAST invoice given (the newest), as credit for the treasurer to
     * offset or refund. No invoices: no parts.
     */
    public static function plan_parts(array $invoices_oldest_first, $amount) {
        $remaining = $amount;
        $parts = array();
        foreach ($invoices_oldest_first as $invoice) {
            if ($remaining <= 0) {
                break;
            }
            $outstanding = floatval($invoice->outstanding_amount);
            if ($outstanding <= 0) {
                continue;
            }

            $applied = min($remaining, $outstanding);
            $parts[] = array('invoice_id' => $invoice->id, 'amount' => $applied, 'over' => false, 'season' => isset($invoice->season) ? (string) $invoice->season : '');
            $remaining = round($remaining - $applied, 2);
        }
        if ($remaining >= 0.005 && !empty($invoices_oldest_first)) {
            $newest = end($invoices_oldest_first);
            $parts[] = array('invoice_id' => $newest->id, 'amount' => $remaining, 'over' => true, 'season' => isset($newest->season) ? (string) $newest->season : '');
        }
        return $parts;
    }

    /**
     * 2.3.2: the cart lines for a payment of $amount: plan_parts() added up
     * per season, each array(amount, season), oldest season first, in whole
     * cents adding up to exactly $amount. null when any part's season isn't
     * a plain year or nothing is planned (the caller then puts in one line
     * with no season, as before 2.3.2). Pure.
     */
    public static function season_lines(array $invoices_oldest_first, $amount) {
        $cents = array();
        foreach (self::plan_parts($invoices_oldest_first, $amount) as $part) {
            $season = self::clean_season($part['season']);
            if ($season === '') {
                return null;
            }
            $key = 's' . $season; // never a numeric array key
            if (!isset($cents[$key])) {
                $cents[$key] = 0;
            }
            $cents[$key] += (int) round(floatval($part['amount']) * 100);
        }
        if (empty($cents)) {
            return null;
        }
        // Whole cents that add up to the amount the notice names.
        $want = (int) round(floatval($amount) * 100);
        $gap = $want - array_sum($cents);
        if ($gap !== 0) {
            end($cents);
            $last = key($cents);
            $cents[$last] += $gap;
        }
        $lines = array();
        foreach ($cents as $key => $c) {
            if ($c <= 0) {
                return null;
            }
            $lines[] = array('amount' => round($c / 100, 2), 'season' => substr($key, 1));
        }
        return $lines;
    }

    /** A season that is a plain four-digit year (TeamOversight_Line_Year::clean_year()), else ''. */
    private static function clean_season($value) {
        $value = is_scalar($value) ? (string) $value : '';
        if (class_exists('TeamOversight_Line_Year')) {
            return TeamOversight_Line_Year::clean_year($value);
        }
        return preg_match('/^(19|20|21)\d{2}$/D', $value) ? $value : '';
    }

    /**
     * The second sentence of every "it's in your cart" notice (1.96.6).
     */
    const CART_CHECK_WORDS = 'Remove anything you don\'t want to pay for now, then go to checkout.';

    /**
     * 1.96.6 (club decision, 25 Nov 2026): a fee payment, an offer deposit or
     * a trial fee goes in the cart and the member is taken to the CART, never
     * straight to the checkout, so they see everything they are about to pay
     * for (the checkout page lists the items but can't remove one). The one
     * place that decides where they go: it leaves "$first In your cart ...
     * Remove anything ..." as a WooCommerce notice above the cart (plain text,
     * escaped here; nothing is added without a WooCommerce session, e.g. a
     * test run from the command line before any cart was loaded) and returns
     * the cart's address.
     */
    public static function to_cart($first = '') {
        if ($first !== '' && function_exists('wc_add_notice') && function_exists('WC') && WC()->session) {
            wc_add_notice(esc_html(trim($first . ' ' . self::CART_CHECK_WORDS)), 'notice');
        }
        return function_exists('wc_get_cart_url') ? (string) wc_get_cart_url() : home_url('/');
    }

    /** "$1,234.50" from a money value, plain text, for the cart notice. */
    private static function money_text($amount) {
        return '$' . number_format((float) $amount, 2);
    }

    /**
     * Put the fee payment line of $amount in the cart, replacing any fee
     * payment already there (one at a time), and return whether it was added
     * (the caller redirects to checkout). The generic pay-any-amount flow and
     * the offers' deposit payment share it, so the two cannot drift. $extra
     * (1.76.0) is more keys for the cart line's murvc_fee_payment data: a
     * deposit carries purpose, offer_id, invoice_id, season, team and expected.
     * user_id and amount can't be overridden by it. Returns false with no
     * payment product, no WooCommerce or no cart.
     */
    public static function add_fee_payment_to_cart($user, $amount, array $extra = array()) {
        $product = self::get_payment_product();
        if (!$product || !function_exists('WC') || !is_object($user)) {
            return false;
        }

        if (WC()->cart === null && function_exists('wc_load_cart')) {
            wc_load_cart();
        }
        if (WC()->cart === null) {
            return false;
        }

        // One fee payment line at a time.
        foreach (WC()->cart->get_cart() as $key => $item) {
            if (!empty($item['murvc_fee_payment'])) {
                WC()->cart->remove_cart_item($key);
            }
        }

        $added = WC()->cart->add_to_cart($product->get_id(), 1, 0, array(), array(
            'murvc_fee_payment' => array_merge($extra, array(
                'user_id' => $user->ID,
                'amount' => $amount,
            )),
        ));

        return (bool) $added;
    }

    /**
     * 2.3.2: a general fee payment as one fee payment line PER SEASON.
     * $parts: each array(amount, season), oldest season first (as
     * season_lines() gives them). Every fee payment line already in the cart
     * is removed once, then each part is added with the cart data
     * {user_id, amount, season} (each season's data gives its own cart line,
     * so the product stays sold individually). On any failure the lines it
     * added are removed again and it returns false; true when all are in.
     * The deposit keeps add_fee_payment_to_cart() (one line).
     */
    public static function add_fee_payments_to_cart($user, array $parts) {
        $product = self::get_payment_product();
        if (!$product || !function_exists('WC') || !is_object($user) || empty($parts)) {
            return false;
        }

        if (WC()->cart === null && function_exists('wc_load_cart')) {
            wc_load_cart();
        }
        if (WC()->cart === null) {
            return false;
        }

        foreach (WC()->cart->get_cart() as $key => $item) {
            if (!empty($item['murvc_fee_payment'])) {
                WC()->cart->remove_cart_item($key);
            }
        }

        $added = array();
        foreach ($parts as $part) {
            $amount = (is_array($part) && isset($part['amount'])) ? round(floatval($part['amount']), 2) : 0;
            $season = (is_array($part) && isset($part['season'])) ? (string) $part['season'] : '';
            $key = false;
            if ($amount > 0 && self::clean_season($season) !== '') {
                $key = WC()->cart->add_to_cart($product->get_id(), 1, 0, array(), array(
                    'murvc_fee_payment' => array(
                        'user_id' => $user->ID,
                        'amount' => $amount,
                        'season' => $season,
                    ),
                ));
            }
            if (!$key) {
                foreach ($added as $done) {
                    WC()->cart->remove_cart_item($done);
                }
                return false;
            }
            $added[] = $key;
        }
        return true;
    }

    public function apply_cart_payment_amount($cart) {
        if (!is_object($cart)) {
            return;
        }
        foreach ($cart->get_cart() as $item) {
            if (!empty($item['murvc_fee_payment']['amount']) && isset($item['data'])) {
                $item['data']->set_price(floatval($item['murvc_fee_payment']['amount']));
            }
        }
    }

    public function display_payment_in_cart($item_data, $cart_item) {
        if (!empty($cart_item['murvc_fee_payment'])) {
            $line = $cart_item['murvc_fee_payment'];
            $applies_to = 'Outstanding club fees';
            // 1.76.0: a deposit says which offer it is for.
            if (isset($line['purpose']) && $line['purpose'] === 'deposit') {
                $season = isset($line['season']) ? (string) $line['season'] : '';
                $team = isset($line['team']) ? (string) $line['team'] : '';
                $applies_to = 'Deposit for your ' . $season . ' offer' . ($team !== '' ? ': ' . (class_exists('TeamOversight_Offers') ? TeamOversight_Offers::team_name($season, $team) : $team) : '');
            } elseif (isset($line['season']) && self::clean_season($line['season']) !== '') {
                // 2.3.2: one line per season.
                $applies_to = self::clean_season($line['season']) . ' club fees';
            }
            $item_data[] = array(
                'key' => 'Applies to',
                'value' => $applies_to,
            );
        }
        return $item_data;
    }

    public function attach_payment_to_order_item($item, $cart_item_key, $values) {
        if (!empty($values['murvc_fee_payment'])) {
            $line = $values['murvc_fee_payment'];
            $item->add_meta_data('_murvc_fee_payment_user', intval($line['user_id']), true);
            // 1.76.0: a deposit names the offer, the invoice and the season it
            // is for, so the order hook applies it to that season only (never
            // oldest-first) and can check it against what the cart expected.
            if (isset($line['purpose']) && $line['purpose'] === 'deposit') {
                $item->add_meta_data('_murvc_fee_payment_purpose', 'deposit', true);
                $item->add_meta_data('_murvc_fee_payment_offer', isset($line['offer_id']) ? intval($line['offer_id']) : 0, true);
                $item->add_meta_data('_murvc_fee_payment_invoice', isset($line['invoice_id']) ? intval($line['invoice_id']) : 0, true);
                $item->add_meta_data('_murvc_fee_payment_season', isset($line['season']) ? (string) $line['season'] : '', true);
                $item->add_meta_data('_murvc_fee_payment_expected', isset($line['expected']) ? number_format((float) $line['expected'], 2, '.', '') : '', true);
                // 2.3.2: named as a deposit whatever the payment product is
                // called; TeamOversight_Line_Year puts the season in front
                // after this (priority 90).
                $item->set_name(self::DEPOSIT_LINE_NAME);
            } elseif (isset($line['season']) && self::clean_season($line['season']) !== '') {
                // 2.3.2: a general line for one season's fees, applied only
                // to that season when paid (handle_payment_order()).
                $item->add_meta_data('_murvc_fee_payment_season', self::clean_season($line['season']), true);
            }
        }
    }

    /**
     * 2.3.2: the year of a fee payment order line for TeamOversight_Line_Year
     * (its FILTER; added once by its register_hooks()). A deposit and a
     * general line with a season: that season. A general line without one
     * (a cart from before 2.3.2): only when plan_parts() over the payer's
     * invoices now covers exactly one season, that season; otherwise none.
     * Any other line, or a year another plugin already gave: $year as it is.
     */
    public static function line_year($year, $item = null, $values = array(), $order = null) {
        if (is_scalar($year) && (string) $year !== '') {
            return $year;
        }
        try {
            if (!($item instanceof WC_Order_Item_Product)) {
                return $year;
            }
            $line = (is_array($values) && !empty($values['murvc_fee_payment']) && is_array($values['murvc_fee_payment'])) ? $values['murvc_fee_payment'] : null;
            $payer_id = ($line !== null && isset($line['user_id'])) ? intval($line['user_id']) : intval($item->get_meta('_murvc_fee_payment_user', true));
            if ($line === null && $payer_id <= 0) {
                return $year; // not a fee payment line
            }
            $season = ($line !== null && isset($line['season'])) ? self::clean_season($line['season']) : '';
            if ($season === '') {
                $season = self::clean_season($item->get_meta('_murvc_fee_payment_season', true));
            }
            if ($season !== '') {
                return $season;
            }
            $purpose = ($line !== null && isset($line['purpose'])) ? (string) $line['purpose'] : (string) $item->get_meta('_murvc_fee_payment_purpose', true);
            if ($purpose === 'deposit' || $payer_id <= 0) {
                return $year;
            }
            $payer = get_userdata($payer_id);
            if (!$payer) {
                return $year;
            }
            $amount = ($line !== null && isset($line['amount']))
                ? round(floatval($line['amount']), 2)
                : round(floatval($item->get_total()) + floatval($item->get_total_tax()), 2);
            if ($amount <= 0) {
                return $year;
            }
            $seasons = array();
            foreach (self::plan_parts(array_reverse(self::get_user_invoices($payer)), $amount) as $part) {
                $seasons[(string) $part['season']] = true;
            }
            if (count($seasons) === 1) {
                reset($seasons);
                $only = self::clean_season((string) key($seasons));
                if ($only !== '') {
                    return $only;
                }
            }
        } catch (Throwable $e) {
            return $year;
        }
        return $year;
    }

    /** 2.3.2: the product screen's words for the payment product (TeamOversight_Line_Year's RULE_FILTER). */
    public static function line_year_rule($words, $product_id = 0) {
        if (is_scalar($words) && (string) $words !== '') {
            return $words;
        }
        $product_id = intval($product_id);
        $payment_product_id = intval(get_option(self::PAYMENT_PRODUCT_OPTION));
        if ($product_id > 0 && $payment_product_id > 0
            && ($product_id === $payment_product_id || intval(wp_get_post_parent_id($payment_product_id)) === $product_id)) {
            return 'the season of the offer or invoices it pays (set by Club Manager)';
        }
        return $words;
    }

    /**
     * 2.3.2: TeamOversight_Memberships' LINE_WINDOW_FILTER for a fee
     * payment line. Every fee payment line grants a membership through its
     * product (one grant per line); a payment now split into one line per
     * season must still grant once per order, as one line did. So a fee
     * payment line with an EARLIER fee payment line in the same order gives
     * no grant (false). Any answer already given is left alone, and any other
     * product is never answered for.
     */
    public static function line_grant_window($window, $item = null, $order = null, $mapping = null, $start = '') {
        if ($window !== null) {
            return $window;
        }
        try {
            if (!($item instanceof WC_Order_Item_Product) || !is_object($order) || !method_exists($order, 'get_items')) {
                return $window;
            }
            $payment_product_id = intval(get_option(self::PAYMENT_PRODUCT_OPTION));
            if ($payment_product_id <= 0 || !self::is_payment_line($item, $payment_product_id)) {
                return $window;
            }
            $this_id = intval($item->get_id());
            foreach ($order->get_items() as $other_id => $other) {
                if (intval($other_id) === $this_id) {
                    break;
                }
                if ($other instanceof WC_Order_Item_Product && self::is_payment_line($other, $payment_product_id)) {
                    return false;
                }
            }
        } catch (Throwable $e) {
            return $window;
        }
        return $window;
    }

    /** A line of the payment product (its product or its variation). */
    private static function is_payment_line($item, $payment_product_id) {
        return in_array(intval($payment_product_id), array(intval($item->get_product_id()), intval($item->get_variation_id())), true);
    }

    /** The payment product is one line of the chosen amount: quantity 2 would charge it twice. */
    public function payment_product_sold_individually($sold_individually, $product) {
        $payment_product_id = intval(get_option(self::PAYMENT_PRODUCT_OPTION));
        if ($payment_product_id && is_object($product)
            && in_array($payment_product_id, array(intval($product->get_id()), intval($product->get_parent_id())), true)) {
            return true;
        }
        return $sold_individually;
    }

    /**
     * Paid order containing a fee payment: reduce the member's outstanding
     * balances (oldest season first) and record it in the ledger.
     *
     * The ledger's UNIQUE order_item_id allows one row per order item, so
     * only the first part of a split carries the item id — that insert is
     * the claim, and a hook that loses it writes nothing. Later parts
     * carry the order id with a note naming the item. Anything paid above
     * the balance goes on the newest invoice, where it shows as credit.
     * Money that can't go in the ledger is logged as an unapplied payment.
     *
     * 2.3.2: a general line carrying _murvc_fee_payment_season (one line per
     * season, named with that season at checkout) is applied ONLY to that
     * season's invoices, oldest first (plan_parts()); anything over what the
     * season owes now stays as credit on that season's newest invoice (the
     * treasurer moves it by hand if it belongs elsewhere), and with no invoice
     * for the season the line is flagged unapplied and other seasons are left
     * alone. So the year in the line's name always matches where the ledger
     * put the money. A general line without the meta (a cart from before
     * 2.3.2, or a bare purchase) keeps the oldest-first path over every
     * season exactly as before; a deposit is unchanged.
     */
    public function handle_payment_order($order_id) {
        if (!function_exists('wc_get_order')) {
            return;
        }

        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }

        global $wpdb;

        foreach ($order->get_items() as $item_id => $item) {
            $payer_id = intval($item->get_meta('_murvc_fee_payment_user'));
            if (!$payer_id) {
                continue;
            }

            // Dedupe: each order item is applied once (or flagged once as
            // unapplied, below — the treasurer takes it from there).
            $already = $wpdb->get_var($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_invoice_payments WHERE order_item_id = %d
            ", $item_id));
            if ($already || $item->get_meta('_murvc_fee_payment_unapplied')) {
                continue;
            }

            $amount = round(floatval($item->get_total()) + floatval($item->get_total_tax()), 2);
            if ($amount <= 0) {
                continue;
            }

            $payer = get_userdata($payer_id);

            // 1.76.0: a deposit item (the cart named an offer and its invoice)
            // goes to that player's invoice for THAT season only, whatever
            // else they owe: deposit money is never spread over an older
            // season's balance, and never falls through to the oldest-first
            // allocation below. Without the offers code, or if it finds
            // nothing sensible, it has no parts and is flagged unapplied.
            $is_deposit = (string) $item->get_meta('_murvc_fee_payment_purpose') === 'deposit';
            $line_season = $is_deposit ? '' : (string) $item->get_meta('_murvc_fee_payment_season');
            if ($is_deposit) {
                $parts = array();
                if (class_exists('TeamOversight_Offers')) {
                    $parts = TeamOversight_Offers::deposit_parts(
                        $payer_id,
                        intval($item->get_meta('_murvc_fee_payment_invoice')),
                        (string) $item->get_meta('_murvc_fee_payment_season'),
                        $amount,
                        $item_id
                    );
                }
            } else {
                $invoices = $payer ? array_reverse(self::get_user_invoices($payer)) : array(); // oldest season first
                if ($line_season !== '') {
                    // 2.3.2: a season line: that season's invoices only, in the same order.
                    $invoices = array_values(array_filter($invoices, function ($invoice) use ($line_season) {
                        return (string) $invoice->season === $line_season;
                    }));
                }

                // Work out every part before writing any. Paid more than is
                // owed (e.g. a cart left over from before a cash payment or
                // fee change): the rest stays on the newest invoice, as
                // credit for the treasurer to offset or refund.
                $parts = self::plan_parts($invoices, $amount);
            }

            if (empty($parts)) {
                // No invoice to hold it at all: flag it once per item.
                if (class_exists('TeamOversight_Log') && wc_add_order_item_meta($item_id, '_murvc_fee_payment_unapplied', current_time('mysql'), true)) {
                    TeamOversight_Log::add(
                        'payment_unapplied',
                        'Online fee payment (order #' . intval($order_id) . ') not applied — '
                            . ($is_deposit
                                ? 'a deposit for a ' . (string) $item->get_meta('_murvc_fee_payment_season') . ' offer, and no invoice for that season and player could be found or made (older balances were left alone)'
                                : (!$payer
                                    ? 'the member account no longer exists'
                                    : ($line_season !== ''
                                        ? 'a payment for ' . $line_season . ' club fees, and no ' . $line_season . ' fee invoice on record for this member (other seasons were left alone)'
                                        : 'no fee invoice on record')))
                            . '; offset or refund it',
                        array('user_id' => $payer_id, 'amount' => $amount)
                    );
                    if ($is_deposit) {
                        TeamOversight_Log::add('offer_alert', 'A deposit payment (order #' . intval($order_id) . ') could not be applied to the player\'s ' . (string) $item->get_meta('_murvc_fee_payment_season') . ' invoice: the Logs page lists it as an unapplied payment for the treasurer.', array('user_id' => $payer_id, 'amount' => $amount));
                    }
                }
                continue;
            }

            $count = count($parts);
            foreach ($parts as $n => $part) {
                $label = ($count > 1 ? 'part ' . ($n + 1) . ' of ' . $count . ' of ' : '') . 'order item #' . intval($item_id);
                if (!empty($part['note'])) {
                    // A part that brings its own words (a deposit: "Deposit for 2027 SL2M offer #12, order item #34").
                    $note = (string) $part['note'];
                } elseif ($part['over']) {
                    $note = 'Overpayment, ' . $label;
                } else {
                    $note = $count > 1 ? ucfirst($label) : '';
                }
                $recorded = self::record_payment($part['invoice_id'], $part['amount'], 'online', $note, $order_id, $n === 0 ? $item_id : null);
                if ($recorded) {
                    continue;
                }
                if ($n === 0) {
                    $claimed = $wpdb->get_var($wpdb->prepare("
                        SELECT id FROM {$wpdb->prefix}team_invoice_payments WHERE order_item_id = %d
                    ", $item_id));
                    // No claim either (its invoice went, or a DB error):
                    // flag it once so no later hook applies it behind the
                    // treasurer's back, and tell the treasurer.
                    if (!$claimed && class_exists('TeamOversight_Log') && wc_add_order_item_meta($item_id, '_murvc_fee_payment_unapplied', current_time('mysql'), true)) {
                        TeamOversight_Log::add(
                            'payment_unapplied',
                            'Online fee payment (order #' . intval($order_id) . ') could not be recorded — record it with Record Payment',
                            array('user_id' => $payer_id, 'amount' => $amount)
                        );
                    }
                    break; // otherwise another hook claimed this item first
                }
                // A later part failed (its invoice went, or a DB error). The
                // claim is in, so no hook retries it: the treasurer must.
                if (class_exists('TeamOversight_Log')) {
                    TeamOversight_Log::add(
                        'payment_unapplied',
                        'Online fee payment (order #' . intval($order_id) . '): ' . $label . ' could not be recorded — record it with Record Payment',
                        array('user_id' => $payer_id, 'amount' => $part['amount'])
                    );
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // Refunds and cancellations: alert, never reverse
    // ------------------------------------------------------------------

    /**
     * The order's fee-payment items that reached the books: the item holds
     * the ledger claim, or was flagged unapplied (logged for the treasurer
     * to record). item id => array(item, payer_id). An order that never got
     * that far (unpaid, then cancelled by the stock-hold timeout) has none,
     * so it raises no alert.
     */
    private function recorded_fee_items($order) {
        global $wpdb;

        $items = array();
        foreach ($order->get_items() as $item_id => $item) {
            $payer_id = intval($item->get_meta('_murvc_fee_payment_user'));
            if (!$payer_id) {
                continue;
            }
            $claimed = $wpdb->get_var($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_invoice_payments WHERE order_item_id = %d
            ", $item_id));
            if ($claimed || $item->get_meta('_murvc_fee_payment_unapplied')) {
                $items[$item_id] = array('item' => $item, 'payer_id' => $payer_id);
            }
        }
        return $items;
    }

    /**
     * What an order put in the ledger, by season: "2026 fees $100.00, 2027
     * fees $50.00" ('' for nothing). 2.3.2: with $item_ids, only what those
     * order lines put there: each line's claim row (order_item_id) and its
     * later parts, whose notes end "order item #ID" ("Part 2 of 3 of order
     * item #ID", "Overpayment, order item #ID", a deposit's own words).
     */
    private static function describe_order_ledger($order_id, $item_ids = null) {
        global $wpdb;

        $where = '';
        $args = array($order_id);
        if (is_array($item_ids)) {
            $item_ids = array_values(array_filter(array_map('intval', $item_ids)));
            if (empty($item_ids)) {
                return '';
            }
            $match = array();
            foreach ($item_ids as $item_id) {
                $match[] = 'p.order_item_id = %d OR p.note LIKE %s';
                $args[] = $item_id;
                $args[] = '%' . $wpdb->esc_like('order item #' . $item_id);
            }
            $where = ' AND (' . implode(' OR ', $match) . ')';
        }

        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT i.season, SUM(p.amount) AS amount
            FROM {$wpdb->prefix}team_invoice_payments p
            LEFT JOIN {$wpdb->prefix}team_invoices i ON i.id = p.invoice_id
            WHERE p.order_id = %d AND p.source = 'online'{$where}
            GROUP BY i.season
            ORDER BY i.season
        ", $args));

        $parts = array();
        foreach ($rows as $row) {
            $parts[] = ($row->season !== null ? $row->season . ' fees ' : '') . '$' . number_format(floatval($row->amount), 2);
        }
        return implode(', ', $parts);
    }

    /**
     * 2.3.2: an order can hold a recorded fee line and an unapplied one (one
     * season line recorded, another flagged because its season had no
     * invoice). For the refund and cancel alerts, the unapplied lines among
     * $item_ids: 'list' ('$40.00 for 2027 club fees', joined with 'and'),
     * 'cents' (their sum) and 'n' (how many; 0 when none was flagged). Each
     * line's amount is $amounts[ID] when given (what an itemised refund
     * returned on it), else the line's total; a line at $0.00 is left out.
     */
    private static function unapplied_items($fee_items, $item_ids, $amounts = null) {
        $parts = array();
        $cents = 0;
        foreach ($item_ids as $item_id) {
            if (!isset($fee_items[$item_id])) {
                continue;
            }
            $item = $fee_items[$item_id]['item'];
            if (!$item->get_meta('_murvc_fee_payment_unapplied')) {
                continue;
            }
            $amount = (is_array($amounts) && isset($amounts[$item_id]))
                ? floatval($amounts[$item_id])
                : floatval($item->get_total()) + floatval($item->get_total_tax());
            $line_cents = (int) round(abs($amount) * 100);
            if ($line_cents <= 0) {
                continue;
            }
            $cents += $line_cents;
            $season = self::clean_season($item->get_meta('_murvc_fee_payment_season'));
            $what = (string) $item->get_meta('_murvc_fee_payment_purpose') === 'deposit'
                ? ($season !== '' ? 'a ' . $season . ' deposit' : 'a deposit')
                : ($season !== '' ? $season . ' club fees' : 'club fees');
            $parts[] = '$' . number_format($line_cents / 100, 2) . ' for ' . $what;
        }
        $list = count($parts) > 1
            ? implode(', ', array_slice($parts, 0, -1)) . ' and ' . end($parts)
            : (empty($parts) ? '' : $parts[0]);
        return array('list' => $list, 'cents' => $cents, 'n' => count($parts));
    }

    /**
     * 2.3.2: what follows the unapplied lines in the refund and cancel alerts
     * (' was logged as unapplied, so the plugin never recorded it: leave it
     * out of the negative payment unless you have since recorded it by
     * hand.'), with the hand-recorded caveat the all-unapplied alerts carry,
     * as the unapplied log asked the treasurer to offset or refund it. A
     * refund typed as an amount can't say how much of it went back, so
     * $share words that.
     */
    private static function unapplied_caveat($n, $share = false) {
        $it = $n > 1 ? 'them' : 'it';
        return ($n > 1 ? ' were' : ' was') . ' logged as unapplied, so the plugin never recorded ' . $it . ': leave '
            . ($share ? 'whatever of ' . $it . ' this refund returned' : $it)
            . ' out of the negative payment unless you have since recorded ' . $it . ' by hand.';
    }

    /**
     * 1.76.0: has a deposit paid by this order since been forfeited? The
     * invoices the order paid into are checked for forfeit lines (the offers
     * class writes a negative 'forfeit' line when it keeps a deposit, and a
     * positive 'forfeit_undo' line when that is reversed), netted per offer.
     * Returns a short sentence for the refund and cancel alerts ("$30.00 was
     * forfeited under offer #12, so the ledger already nets to $0: refund
     * only money that really goes back"), or '' when nothing was forfeited.
     */
    private static function describe_order_forfeits($order_id) {
        global $wpdb;

        $invoice_ids = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT invoice_id FROM {$wpdb->prefix}team_invoice_payments WHERE order_id = %d AND source = 'online'
        ", $order_id));
        $sentences = array();
        foreach ($invoice_ids as $invoice_id) {
            $lines = $wpdb->get_results($wpdb->prepare("
                SELECT amount, note FROM {$wpdb->prefix}team_invoice_payments
                WHERE invoice_id = %d AND source IN ('forfeit', 'forfeit_undo') ORDER BY id
            ", $invoice_id));
            $net = array();
            foreach ($lines as $line) {
                if (preg_match('/offer #(\d+)/', (string) $line->note, $m)) {
                    $net[$m[1]] = (isset($net[$m[1]]) ? $net[$m[1]] : 0) + floatval($line->amount);
                }
            }
            foreach ($net as $offer_id => $amount) {
                if ($amount <= -0.005) {
                    $sentences[] = '$' . number_format(abs($amount), 2) . ' was forfeited under offer #' . intval($offer_id);
                }
            }
        }
        return empty($sentences)
            ? ''
            : ' ' . ucfirst(implode(', ', $sentences)) . ', so the ledger already nets lower: refund only money that really goes back.';
    }

    /**
     * A fee-payment order refunded in WooCommerce, fully or partly (setting
     * the status to Refunded creates a refund too). Called with the refund,
     * or with just the order on the status change, when every refund on it
     * is checked. Each refund alerts once (order item meta); the ledger is
     * left alone for the treasurer to put right with Record Payment.
     */
    public function handle_payment_refund($order_id, $refund_id = 0) {
        if (!function_exists('wc_get_order') || !class_exists('TeamOversight_Log')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order || !is_callable(array($order, 'get_refunds'))) {
            return;
        }
        $fee_items = $this->recorded_fee_items($order);
        if (empty($fee_items)) {
            return;
        }

        $other_products = false;
        foreach ($order->get_items() as $item) {
            if (!intval($item->get_meta('_murvc_fee_payment_user'))) {
                $other_products = true;
            }
        }
        reset($fee_items);
        $first_id = key($fee_items);
        $refunds = $refund_id ? array(wc_get_order($refund_id)) : $order->get_refunds();

        foreach ($refunds as $refund) {
            if (!$refund || !is_callable(array($refund, 'get_amount'))) {
                continue;
            }

            // How much of the refund was the fee payment. A refund with no
            // line items (just an amount typed in) can't say, so all of it
            // counts, flagged when the order held other products too.
            $refunded = 0.0;
            $itemised = false;
            $refunded_ids = array();
            foreach ($refund->get_items() as $refund_item) {
                $itemised = true;
                $refunded_item_id = intval($refund_item->get_meta('_refunded_item_id'));
                if (isset($fee_items[$refunded_item_id])) {
                    $line_refund = abs(floatval($refund_item->get_total()) + floatval($refund_item->get_total_tax()));
                    $refunded += $line_refund;
                    $refunded_ids[$refunded_item_id] = (isset($refunded_ids[$refunded_item_id]) ? $refunded_ids[$refunded_item_id] : 0.0) + $line_refund;
                }
            }
            if (!$itemised) {
                $refunded = abs(floatval($refund->get_amount()));
            }
            if ($refunded < 0.005) {
                continue; // it refunded other products only
            }

            if (!wc_add_order_item_meta($first_id, '_murvc_refund_alerted_' . intval($refund->get_id()), current_time('mysql'), true)) {
                continue; // already alerted
            }

            // 2.3.2: an itemised refund is described by the lines it names
            // only (an order can hold a line per season now); one typed as an
            // amount by every fee line of the order, as before. When it also
            // names an unapplied line, the part that still counts as paid is
            // named as a figure, as the unapplied part was never recorded.
            $scope = $itemised ? array_keys($refunded_ids) : array_keys($fee_items);
            $recorded = self::describe_order_ledger($order_id, $itemised ? $scope : null);
            $unapplied = $recorded === '' ? array('n' => 0) : self::unapplied_items($fee_items, $scope, $itemised ? $refunded_ids : null);
            $message = 'Order #' . intval($order_id) . ': $' . number_format($refunded, 2) . ' refunded in WooCommerce'
                . (!$itemised && $other_products ? ' (not itemised, and the order has other products too: check how much was the fee payment)' : '');
            if ($recorded === '') {
                $message .= '. Its fee payment was logged as unapplied, so the plugin never recorded it: record only what the club kept, if anything. If you have since recorded it by hand, record a negative payment with Record Payment to match.';
            } elseif ($unapplied['n'] === 0) {
                $message .= ', but its fee payment still counts as paid (' . $recorded . '). Record a negative payment with Record Payment to match.';
            } elseif (!$itemised) {
                $message .= ', but its fee payment still counts as paid (' . $recorded . '). Record a negative payment with Record Payment to match. The order also holds '
                    . $unapplied['list'] . ', which' . self::unapplied_caveat($unapplied['n'], true);
            } else {
                $paid_cents = max(0, (int) round($refunded * 100) - $unapplied['cents']);
                $message .= $paid_cents > 0
                    ? '. $' . number_format($paid_cents / 100, 2) . ' of it was for fees that still count as paid (' . $recorded . '): record a negative payment of $'
                        . number_format($paid_cents / 100, 2) . ' with Record Payment to match. The rest, ' . $unapplied['list'] . ',' . self::unapplied_caveat($unapplied['n'])
                    : '. It was for ' . $unapplied['list'] . ', which' . self::unapplied_caveat($unapplied['n']);
            }
            $message .= self::describe_order_forfeits($order_id);
            TeamOversight_Log::add('payment_refunded', $message, array('user_id' => $fee_items[$first_id]['payer_id'], 'amount' => $refunded));
        }
    }

    /**
     * A fee-payment order cancelled after its payment reached the books.
     * Cancelling doesn't return the money by itself, so the treasurer is
     * asked to check, once per order; the ledger is left alone.
     */
    public function handle_payment_cancelled($order_id) {
        if (!function_exists('wc_get_order') || !class_exists('TeamOversight_Log')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $fee_items = $this->recorded_fee_items($order);
        if (empty($fee_items)) {
            return;
        }

        reset($fee_items);
        $first_id = key($fee_items);
        if (!wc_add_order_item_meta($first_id, '_murvc_refund_alerted_cancelled', current_time('mysql'), true)) {
            return; // already alerted
        }

        $amount = 0.0;
        foreach ($fee_items as $fee_item) {
            $amount += floatval($fee_item['item']->get_total()) + floatval($fee_item['item']->get_total_tax());
        }
        $recorded = self::describe_order_ledger($order_id);
        $unapplied = $recorded === '' ? array('n' => 0) : self::unapplied_items($fee_items, array_keys($fee_items));
        $paid_cents = $unapplied['n'] > 0 ? max(0, (int) round($amount * 100) - $unapplied['cents']) : 0;
        $message = 'Order #' . intval($order_id) . ' was cancelled in WooCommerce after its $' . number_format($amount, 2) . ' fee payment';
        if ($recorded === '') {
            $message .= ' was logged as unapplied, so the plugin never recorded it: record it only if the club kept the money. If you have since recorded it by hand and the money went back, record a negative payment with Record Payment to match.';
        } elseif ($unapplied['n'] === 0) {
            $message .= ' was recorded (' . $recorded . '). It still counts as paid: if the money went back, record a negative payment with Record Payment.';
        } else {
            // 2.3.2: a line per season, one recorded and one unapplied: only
            // the recorded part is called recorded.
            $message .= '. $' . number_format($paid_cents / 100, 2) . ' of it was recorded (' . $recorded . ') and still counts as paid: if the money went back, record a negative payment of $'
                . number_format($paid_cents / 100, 2) . ' with Record Payment. The rest, ' . $unapplied['list'] . ',' . self::unapplied_caveat($unapplied['n']);
        }
        $message .= self::describe_order_forfeits($order_id);
        TeamOversight_Log::add('payment_refunded', $message, array('user_id' => $fee_items[$first_id]['payer_id'], 'amount' => $amount));
    }

    /** Payment Management: recent refunds and cancellations to put right by hand. */
    public function render_refund_notice() {
        if (!class_exists('TeamOversight_Log') || !isset($_GET['page']) || $_GET['page'] !== 'team-oversight-invoices') {
            return;
        }
        TeamOversight_Log::render_alert_notice(
            array('payment_refunded'),
            'Fee payments refunded or cancelled in WooCommerce in the last 30 days. The ledger never changes by itself: put each one right with Record Payment (a negative amount), with the order number in the note, for example Refund order #123. That note shows on Logs and Member Lookup, so check there first: an entry stays on this list after it has been put right.'
        );
    }
}
