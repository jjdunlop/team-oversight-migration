<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The Club Programs booking emails (2.1.0, spec 2.4 to 2.6): You're booked,
 * Session cancelled, the day-before reminder and Venue changed; 2.2.0 adds
 * Booking changed (a member's own change or cancel on the Book page, never
 * with a money figure) and the Session cancelled skip for a member who had
 * already cancelled their own place.
 *
 * Every email to a member goes through the outbox table (one row per email
 * to one account; INSERT IGNORE on dedupe_key is the claim), queued by the
 * order and session hooks and the reminder planner, and sent by the
 * five-minute tick, which judges each row again before it sends. Only the
 * [TEST] sends of the Emails tab go out directly. The wording and the
 * switches live in the program's setup (TeamOversight_Program_Setup's
 * mail_* fields; '' = the built-in wording of get_events()); the Emails tab
 * is drawn by render_tab(), its boxes post to the setup's own admin-post.
 *
 * Nothing here ever puts the calendar feed's link in an email: the button
 * and the reminders note point at the My calendar page, which needs a
 * sign-in. Log lines carry counts and row ids only, never an address or a
 * name.
 */
class TeamOversight_Program_Emails {

    /** {prefix}team_program_emails. */
    const TABLE_SUFFIX = 'team_program_emails';
    /** The five-minute tick (on murvc_five_minutes). */
    const TICK_HOOK = 'murvc_program_mail_tick';
    /** Club Membership → Logs (the membership channel). */
    const LOG_TYPE = 'program_emails';

    /** The cron schedule, registered here too (same name and interval as the mailouts' one). */
    const SCHEDULE = 'murvc_five_minutes';
    const SCHEDULE_SECONDS = 300;
    /** The tick's named lock: this prefix + md5 of the table prefix. */
    const LOCK_PREFIX = 'murvc_program_mail_';
    /** 2.2.0: changed (Booking changed), one row per member change (changed|CHANGEID). */
    const KINDS = array('booked', 'cancelled', 'reminder', 'venue', 'changed');

    /** Spec 2.6.3 and 2.6.6: when a row is due, how often it is tried, how long a claim may last. */
    const BOOKED_DELAY = 180;
    const CANCEL_DELAY = 600;
    const VENUE_DELAY = 600;
    const RETRY_DELAY = 300;
    const MAX_TRIES = 3;
    const STUCK_SECONDS = 600;
    /** Each tick: at most this many rows, within this many seconds. */
    const BATCH = 30;
    const TICK_SECONDS = 20;
    /** Sent rows in any hour and in any day (sent_ts in this table). */
    const HOUR_CAP = 200;
    const DAY_CAP = 500;
    /** A booking email: the order paid within 48 hours to be queued, sent within 24 hours of payment. */
    const PAID_WITHIN = 172800;
    const BOOKED_LATE = 86400;
    /** A reminder goes no later than 2 hours before the start. */
    const REMINDER_LEAD = 7200;
    /** Reminders are planned from 12:00 until 17:00 site time and are due at 17:00. */
    const PLAN_FROM = 12;
    const PLAN_UNTIL = 17;
    const REMINDER_AT = '17:00';
    /** {sessions}: at most this many lines; upcoming() is read this many days ahead. */
    const SESSIONS_MAX = 60;
    /** 2.2.0: {changes}: at most this many changes in one Booking changed email (the rest go in the next). */
    const CHANGES_MAX = 60;
    /** 2.2.0: {sessions} in Booking changed when nothing is booked from today on. */
    const CHANGED_NONE_WORDS = 'None booked from today on.';
    const AHEAD_DAYS = 730;
    const RECENT_MAX = 50;

    /** The Emails tab's test send (admin-post), its nonce action prefix + the program key. */
    const TEST_ACTION = 'murvc_program_email_test';
    const TEST_NONCE_PREFIX = 'murvc_program_email_test_';

    const GATE_WORDS = 'This copy of the site can\'t send emails. Nothing is sent, and nothing waits to be sent later.';
    const WHY = 'You\'re getting this because you booked a {program} session.';
    const REMINDER_NOTE = 'Don\'t want these reminders?';
    const REMINDER_LINK = 'Turn them off on your calendar page.';
    const CANCEL_SESSIONS_HEAD = 'Your other sessions are still on:';
    const SAMPLE_REASON = 'The reason typed when the session is cancelled.';

    /** Recent emails: a row's status and reason in plain words. */
    const STATUS_WORDS = array(
        'queued' => 'Waiting',
        'sending' => 'Sending',
        'sent' => 'Sent',
        'skipped' => 'Not sent',
        'failed' => 'Failed',
        'unknown' => 'Unknown: it may have gone',
    );
    const REASON_WORDS = array(
        'off' => 'The email was switched off',
        'gate_closed' => 'This copy of the site can\'t send emails',
        'no_account' => 'No account or email address',
        'no_order' => 'The order is gone',
        'not_paid' => 'The order was refunded or cancelled',
        'unchanged' => 'The sessions moved back',
        'duplicate' => 'This account already got it',
        'nothing_ahead' => 'No sessions ahead',
        'late' => 'Too late to send',
        'undone' => 'The cancel was undone',
        'cancelled' => 'The session was cancelled',
        'not_booked' => 'No longer booked',
        'member_off' => 'The member turned reminders off',
        'merged' => 'Covered by another email',
        'send_failed' => 'The mail system refused it',
        'error' => 'Something went wrong building it',
        'stuck' => 'Stopped part way through sending',
        // 2.2.0: Booking changed whose change row isn't done; Session cancelled to a member who cancelled it first.
        'not_done' => 'The change didn\'t finish',
        'member_cancelled' => 'They had already cancelled it themselves',
    );

    private static $registered = false;
    private static $table_ok = null;

    /** The outbox's full name. */
    public static function table() {
        global $wpdb;
        return $wpdb->prefix . self::TABLE_SUFFIX;
    }

    /**
     * The outbox (spec 2.6.1), shared by migrate_database() (behind SHOW
     * TABLES), create_tables() and team_oversight_create_tables(). One row
     * per email to one account; INSERT IGNORE on dedupe_key is the claim.
     * kind: booked, cancelled, reminder, venue. status: queued, sending,
     * sent, skipped, failed, unknown. stamp: a cancel row's cancel time or a
     * venue row's change time. No email column: the address is read at send
     * time. user_id is in the account merge's id_columns(); no unique key
     * holds it.
     */
    public static function table_sql() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = self::table();
        return "CREATE TABLE $table (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                dedupe_key varchar(120) NOT NULL,
                program varchar(64) NOT NULL DEFAULT '',
                kind varchar(12) NOT NULL DEFAULT '',
                user_id bigint(20) unsigned NOT NULL DEFAULT 0,
                product_id bigint(20) unsigned NOT NULL DEFAULT 0,
                variation_id bigint(20) unsigned NOT NULL DEFAULT 0,
                order_id bigint(20) unsigned NOT NULL DEFAULT 0,
                stamp int(10) unsigned NOT NULL DEFAULT 0,
                status varchar(12) NOT NULL DEFAULT 'queued',
                reason varchar(40) NOT NULL DEFAULT '',
                tries tinyint(3) unsigned NOT NULL DEFAULT 0,
                due_ts int(10) unsigned NOT NULL DEFAULT 0,
                claimed_ts int(10) unsigned NOT NULL DEFAULT 0,
                sent_ts int(10) unsigned NOT NULL DEFAULT 0,
                created_ts int(10) unsigned NOT NULL DEFAULT 0,
                PRIMARY KEY  (id),
                UNIQUE KEY dedupe_key (dedupe_key),
                KEY user_id (user_id),
                KEY status_due (status, due_ts),
                KEY program_kind (program, kind)
            ) ENGINE=InnoDB $charset_collate;";
    }

    /** Whether the outbox exists (one SHOW TABLES per request; $fresh asks again). */
    public static function table_exists($fresh = false) {
        global $wpdb;
        if (self::$table_ok === null || $fresh) {
            $table = self::table();
            self::$table_ok = ((string) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table))) === $table);
        }
        return self::$table_ok;
    }

    /** The tick's named lock. */
    public static function lock_name() {
        global $wpdb;
        return self::LOCK_PREFIX . md5($wpdb->prefix);
    }

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /**
     * Added once, from team_oversight_init(): the five-minute schedule, the
     * tick and its heal on init, the booking hooks (priority 30, after the
     * membership grant and the analytics import queue), the three session
     * actions and the test send's admin-post.
     */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        add_action(self::TICK_HOOK, array(__CLASS__, 'cron_tick'));
        add_action('init', array(__CLASS__, 'heal_on_init'), 30);
        add_action('woocommerce_order_status_processing', array(__CLASS__, 'queue_booked'), 30, 1);
        add_action('woocommerce_order_status_completed', array(__CLASS__, 'queue_booked'), 30, 1);
        add_action('murvc_program_session_cancelled', array(__CLASS__, 'on_cancelled'), 10, 4);
        add_action('murvc_program_session_restored', array(__CLASS__, 'on_restored'), 10, 4);
        add_action('murvc_program_sessions_venue_changed', array(__CLASS__, 'on_venue_changed'), 10, 4);
        add_action('admin_post_' . self::TEST_ACTION, array(__CLASS__, 'handle_test'));
    }

    /** cron_schedules: murvc_five_minutes, unless the mailouts already added it. */
    public static function cron_schedules($schedules) {
        $schedules = is_array($schedules) ? $schedules : array();
        if (!isset($schedules[self::SCHEDULE])) {
            $schedules[self::SCHEDULE] = array('interval' => self::SCHEDULE_SECONDS, 'display' => 'Every five minutes (Club Programs emails)');
        }
        return $schedules;
    }

    /** The cron event's callback (WP-cron passes nothing; tick()'s own arguments must stay null). */
    public static function cron_tick() {
        self::tick();
    }

    /** init: put the five-minute event back when it is missing (the cron option is autoloaded, so no query). */
    public static function heal_on_init() {
        if (function_exists('wp_installing') && wp_installing()) {
            return;
        }
        if (!wp_next_scheduled(self::TICK_HOOK)) {
            self::ensure_schedule();
        }
    }

    /** The tick's event, scheduled once. */
    public static function ensure_schedule() {
        if (!has_filter('cron_schedules', array(__CLASS__, 'cron_schedules'))) {
            add_filter('cron_schedules', array(__CLASS__, 'cron_schedules'));
        }
        if (!wp_next_scheduled(self::TICK_HOOK)) {
            wp_schedule_event(time(), self::SCHEDULE, self::TICK_HOOK);
        }
    }

    // ------------------------------------------------------------------
    // The emails and their settings
    // ------------------------------------------------------------------

    /**
     * The emails' built-in wording and facts (spec 2.5; 2.2.0 adds changed), kind =>
     * label, when, who (the catalogue), subject, heading, preheader, body,
     * placeholders and blocks (what check_text() accepts).
     * TeamOversight_Program_Setup::builtin_wording() reads subject, heading
     * and body from here.
     */
    public static function get_events() {
        $copies = ', with copies to the extra addresses on their account. Reply-To the fee reminders\' Reply-To.';
        return array(
            'booked' => array(
                'label' => 'You\'re booked',
                'when' => '3 minutes after an order with this program\'s sessions is paid. Orders paid within those minutes send one email.',
                'who' => 'The member who paid' . $copies,
                'subject' => 'You\'re booked: {program}',
                'heading' => 'You\'re booked',
                'preheader' => 'Your {program} sessions',
                'body' => "Hi {first_name},\n\n"
                    . "You're booked for {program}. These are all your upcoming sessions:\n\n"
                    . "{sessions}\n\n"
                    . "{details}\n\n"
                    . "{button}\n\n"
                    . "Questions about your booking? Reply to this email.",
                'placeholders' => array('{first_name}', '{program}'),
                'blocks' => array('sessions', 'details', 'button'),
            ),
            'cancelled' => array(
                'label' => 'Session cancelled',
                'when' => '10 minutes after a session is cancelled. Undo the cancel within those 10 minutes and none go.',
                'who' => 'Each member who paid for the session' . $copies,
                'subject' => 'Cancelled: {program} on {session_date}',
                'heading' => 'Session cancelled',
                'preheader' => 'Your {program} session on {session_date} is off.',
                'body' => "Hi {first_name},\n\n"
                    . "The {program} session on {session_date}, {session_time}, is cancelled.\n\n"
                    . "Reason: {reason}\n\n"
                    . "{sessions}\n\n"
                    . "{button}\n\n"
                    . "Questions about your booking? Reply to this email.",
                'placeholders' => array('{first_name}', '{program}', '{session_date}', '{session_time}', '{reason}'),
                'blocks' => array('sessions', 'details', 'button'),
            ),
            'reminder' => array(
                'label' => 'Reminder',
                'when' => 'At 5pm the day before a session, unless the member turned reminders off.',
                'who' => 'Each member who paid for the session' . $copies,
                'subject' => 'Tomorrow: {program}, {session_time}',
                'heading' => 'See you tomorrow',
                'preheader' => '{program} tomorrow, {session_time}.',
                'body' => "Hi {first_name},\n\n"
                    . "You're booked for {program} tomorrow, {session_date}, {session_time}.\n\n"
                    . "{details}",
                'placeholders' => array('{first_name}', '{program}', '{session_date}', '{session_time}'),
                'blocks' => array('sessions', 'details'),
            ),
            'venue' => array(
                'label' => 'Venue changed',
                'when' => '10 minutes after sessions get a new venue, when the change\'s Email tick is ticked. One email per member for each change, and none when the sessions are moved back before it goes.',
                'who' => 'Each member booked on a session that moved' . $copies,
                'subject' => 'New venue: {program}',
                'heading' => 'New venue',
                'preheader' => 'Some of your {program} sessions have moved.',
                'body' => "Hi {first_name},\n\n"
                    . "Some of your {program} sessions have a new venue. These are all your upcoming sessions and where each one is:\n\n"
                    . "{sessions}\n\n"
                    . "{details}\n\n"
                    . "{button}\n\n"
                    . "Questions about your booking? Reply to this email.",
                'placeholders' => array('{first_name}', '{program}'),
                'blocks' => array('sessions', 'details', 'button'),
            ),
            // 2.2.0 (spec 4.11): a member's own change or cancel. Never a money figure: copies go to the
            // account's extra addresses, which receipts don't.
            'changed' => array(
                'label' => 'Booking changed',
                'when' => '3 minutes after a member changes or cancels a session on the Book page. Changes made within those minutes send one email.',
                'who' => 'The member who made the change' . $copies,
                'subject' => 'Booking changed: {program}',
                'heading' => 'Your booking changed',
                'preheader' => 'Changes to your {program} bookings.',
                'body' => "Hi {first_name},\n\n"
                    . "These changes were made to your {program} bookings on the Book page:\n"
                    . "{changes}\n\n"
                    . "Your sessions now:\n"
                    . "{sessions}\n\n"
                    . "{button:Your bookings}",
                'placeholders' => array('{first_name}', '{program}'),
                'blocks' => array('changes', 'sessions', 'button'),
            ),
        );
    }

    /**
     * One program's emails as they are used: kind => on, since,
     * subject, heading, body (the stored wording, else the built-in) and
     * customised (any of the three stored). Read from the setup only.
     */
    public static function settings($key) {
        $events = self::get_events();
        $setup = class_exists('TeamOversight_Program_Setup') ? TeamOversight_Program_Setup::get((string) $key) : array();
        $out = array();
        foreach ($events as $kind => $event) {
            $stored = (isset($setup['mail_' . $kind]) && is_array($setup['mail_' . $kind])) ? $setup['mail_' . $kind] : array();
            $typed = array();
            foreach (array('subject', 'heading', 'body') as $part) {
                $typed[$part] = (isset($stored[$part]) && is_string($stored[$part])) ? trim($stored[$part]) : '';
            }
            $out[$kind] = array(
                'on' => !empty($stored['on']),
                'since' => isset($stored['since']) ? intval($stored['since']) : 0,
                'subject' => $typed['subject'] !== '' ? $typed['subject'] : $event['subject'],
                'heading' => $typed['heading'] !== '' ? $typed['heading'] : $event['heading'],
                'body' => $typed['body'] !== '' ? $typed['body'] : $event['body'],
                'customised' => $typed['subject'] !== '' || $typed['heading'] !== '' || $typed['body'] !== '',
            );
        }
        return $out;
    }

    /** An email's switch straight from the setup: array(on, since). */
    private static function mail_switch($key, $kind) {
        if (!class_exists('TeamOversight_Program_Setup')) {
            return array('on' => false, 'since' => 0);
        }
        $setup = TeamOversight_Program_Setup::get((string) $key);
        $mail = (isset($setup['mail_' . $kind]) && is_array($setup['mail_' . $kind])) ? $setup['mail_' . $kind] : array();
        return array('on' => !empty($mail['on']), 'since' => isset($mail['since']) ? intval($mail['since']) : 0);
    }

    /** Programs with a dated product (the Emails tab's own test): key => name, for the catalogue. */
    public static function programs() {
        $out = array();
        if (!class_exists('TeamOversight_Programs')) {
            return $out;
        }
        foreach (TeamOversight_Programs::get_programs() as $key => $program) {
            if (!is_array($program)) {
                continue;
            }
            foreach (TeamOversight_Programs::program_products((string) $key) as $product) {
                if ($product['kind'] === 'dated') {
                    $out[(string) $key] = self::program_name((string) $key);
                    break;
                }
            }
        }
        return $out;
    }

    /** The program's name as plain text (its key when it has none). */
    private static function program_name($key) {
        $program = class_exists('TeamOversight_Programs') ? TeamOversight_Programs::get_program((string) $key) : null;
        $name = (is_array($program) && isset($program['name']) && is_scalar($program['name'])) ? trim(TeamOversight_Email::decode((string) $program['name'])) : '';
        return $name !== '' ? $name : (string) $key;
    }

    /** From and Reply-To (the Sender box), and with $copies the header that asks for copies. */
    public static function headers($copies = true) {
        $headers = class_exists('TeamOversight_Payments') ? TeamOversight_Payments::get_email_headers() : array();
        if ($copies && class_exists('TeamOversight_Email_Copies') && method_exists('TeamOversight_Email_Copies', 'member_header')) {
            $headers[] = TeamOversight_Email_Copies::member_header();
        }
        return $headers;
    }

    // ------------------------------------------------------------------
    // Queuing (spec 2.6.3)
    // ------------------------------------------------------------------

    /** One row (INSERT IGNORE). Returns the new row's id, 0 when the key was already there. */
    private static function insert_row(array $f) {
        global $wpdb;
        $num = function ($name) use ($f) {
            return isset($f[$name]) ? max(0, intval($f[$name])) : 0;
        };
        $done = $wpdb->query($wpdb->prepare(
            'INSERT IGNORE INTO ' . self::table()
            . ' (dedupe_key, program, kind, user_id, product_id, variation_id, order_id, stamp, status, reason, tries, due_ts, claimed_ts, sent_ts, created_ts)'
            . " VALUES (%s, %s, %s, %d, %d, %d, %d, %d, 'queued', '', 0, %d, 0, 0, %d)",
            (string) $f['dedupe_key'], (string) $f['program'], (string) $f['kind'], $num('user_id'), $num('product_id'),
            $num('variation_id'), $num('order_id'), $num('stamp'), $num('due_ts'), time()
        ));
        return intval($done) === 1 ? intval($wpdb->insert_id) : 0;
    }

    /** An order's paid time, else its created time (0 when neither). */
    private static function paid_ts($order) {
        $date = $order->get_date_paid();
        if (!$date) {
            $date = $order->get_date_created();
        }
        return $date ? intval($date->getTimestamp()) : 0;
    }

    /** Distinct accounts (user id > 0) of get_line_attendees() cards, in card order. */
    private static function accounts(array $cards) {
        $out = array();
        foreach ($cards as $card) {
            $uid = isset($card['user_id']) ? intval($card['user_id']) : 0;
            if ($uid > 0 && !in_array($uid, $out, true)) {
                $out[] = $uid;
            }
        }
        return $out;
    }

    /** The customer's cached calendar dropped (the calendar's own reader decides what it holds). */
    private static function drop_calendar($user_id) {
        if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'drop_cache')) {
            TeamOversight_Calendar::drop_cache(intval($user_id));
        }
    }

    /**
     * woocommerce_order_status_processing / _completed (priority 30): for
     * each program of the order's dated session lines whose You're booked
     * email is on and was switched on at or before the payment, one row
     * booked|ORDER|KEY due in 3 minutes, when the order has a customer and
     * was paid (else created) within 48 hours. The customer's calendar
     * cache is dropped whenever the order holds program sessions. Never
     * throws. Returns how many rows were queued.
     */
    public static function queue_booked($order_id) {
        try {
            return self::queue_booked_now(intval($order_id));
        } catch (\Throwable $e) {
            error_log('Club Manager: a Club Programs booking email was not queued: ' . $e->getMessage());
            return 0;
        }
    }

    private static function queue_booked_now($order_id) {
        if ($order_id <= 0 || !function_exists('wc_get_order') || !class_exists('TeamOversight_Program_Booking')
            || !method_exists('TeamOversight_Program_Booking', 'order_program_keys')) {
            return 0;
        }
        $order = wc_get_order($order_id);
        if (!($order instanceof WC_Order)) {
            return 0;
        }
        $user_id = intval($order->get_customer_id());
        if ($user_id <= 0) {
            return 0;
        }
        $keys = TeamOversight_Program_Booking::order_program_keys($order);
        if (empty($keys)) {
            return 0;
        }
        self::drop_calendar($user_id);
        if (!self::table_exists()) {
            return 0;
        }
        $paid = self::paid_ts($order);
        $now = time();
        if ($paid <= 0 || $now - $paid > self::PAID_WITHIN) {
            return 0;
        }
        $queued = 0;
        foreach ($keys as $key) {
            $key = (string) $key;
            $mail = self::mail_switch($key, 'booked');
            if (!$mail['on'] || $mail['since'] > $paid || $key === '' || strlen($key) > 64) {
                continue;
            }
            $id = self::insert_row(array(
                'dedupe_key' => 'booked|' . $order_id . '|' . $key,
                'program' => $key,
                'kind' => 'booked',
                'user_id' => $user_id,
                'order_id' => $order_id,
                'due_ts' => $now + self::BOOKED_DELAY,
            ));
            if ($id > 0) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * murvc_program_session_cancelled: while Session cancelled is on and the
     * session hasn't started, one row cancelled|VARIATION|STAMP|USER per
     * account holding a line on it (part or fully refunded lines in a paid
     * order included), due in 10 minutes. Never throws.
     */
    public static function on_cancelled($key, $product_id = 0, $variation_id = 0, $stamp = 0) {
        try {
            return self::on_cancelled_now((string) $key, intval($product_id), intval($variation_id), intval($stamp));
        } catch (\Throwable $e) {
            error_log('Club Manager: Club Programs cancel emails were not queued: ' . $e->getMessage());
            return 0;
        }
    }

    private static function on_cancelled_now($key, $pid, $vid, $stamp) {
        if ($key === '' || strlen($key) > 64 || $vid <= 0 || $stamp <= 0 || !self::table_exists()
            || !class_exists('TeamOversight_Programs') || !method_exists('TeamOversight_Programs', 'get_line_attendees')
            || !class_exists('TeamOversight_Program_Sessions')) {
            return 0;
        }
        $mail = self::mail_switch($key, 'cancelled');
        if (!$mail['on']) {
            return 0;
        }
        if ($pid <= 0) {
            $pid = intval(wp_get_post_parent_id($vid));
        }
        $kids = TeamOversight_Program_Sessions::children($pid);
        if (!isset($kids[$vid]) || $kids[$vid]['date'] === '' || self::session_start($kids[$vid]) <= time()) {
            return 0;
        }
        $due = time() + self::CANCEL_DELAY;
        $queued = 0;
        foreach (self::accounts(TeamOversight_Programs::get_line_attendees($pid, array($vid), true)) as $uid) {
            $id = self::insert_row(array(
                'dedupe_key' => 'cancelled|' . $vid . '|' . $stamp . '|' . $uid,
                'program' => $key,
                'kind' => 'cancelled',
                'user_id' => $uid,
                'product_id' => $pid,
                'variation_id' => $vid,
                'stamp' => $stamp,
                'due_ts' => $due,
            ));
            if ($id > 0) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * murvc_program_session_restored: that cancel's rows still waiting are
     * marked skipped (undone) at once (the send-time check would catch them
     * too). Returns how many.
     */
    public static function on_restored($key, $product_id = 0, $variation_id = 0, $stamp = 0) {
        global $wpdb;
        $vid = intval($variation_id);
        $stamp = intval($stamp);
        if ($vid <= 0 || $stamp <= 0 || !self::table_exists()) {
            return 0;
        }
        return intval($wpdb->query($wpdb->prepare('UPDATE ' . self::table()
            . " SET status = 'skipped', reason = 'undone' WHERE kind = 'cancelled' AND variation_id = %d AND stamp = %d AND status = 'queued'", $vid, $stamp)));
    }

    /**
     * murvc_program_sessions_venue_changed: one row venue|KEY|STAMP|USER per
     * account booked on any of the sessions (paid, not fully refunded), due
     * in 10 minutes. The row keeps the earliest by date of that account's
     * moved sessions (its venue is the email's Venue row). $before (2.1.0
     * review) is variation id => the venue code each session had before
     * the change; it is kept per change (moves_name()) so the send can
     * judge each account against what it was last told (baseline()) and
     * skip one whose sessions all moved back before its email went. Never
     * throws.
     */
    public static function on_venue_changed($key, $variation_ids = array(), $stamp = 0, $before = array()) {
        try {
            return self::on_venue_changed_now((string) $key, is_array($variation_ids) ? $variation_ids : array(), intval($stamp), is_array($before) ? $before : array());
        } catch (\Throwable $e) {
            error_log('Club Manager: Club Programs venue emails were not queued: ' . $e->getMessage());
            return 0;
        }
    }

    /** 2.1.0 review: one transient per venue change (variation id => venue code before), kept for MOVES_KEEP. */
    const MOVES_PREFIX = 'murvc_venue_moves_';
    const MOVES_KEEP = 86400;

    /** The transient name of change $stamp of program $key: one per change, so two changes never overwrite each other. */
    public static function moves_name($key, $stamp) {
        return self::MOVES_PREFIX . md5((string) $key . '|' . intval($stamp));
    }

    /** The venue codes before the change $stamp of program $key (variation id => code), or null when none are kept. */
    public static function venue_moves($key, $stamp) {
        $map = get_transient(self::moves_name($key, $stamp));
        return is_array($map) ? $map : null;
    }

    /**
     * What an account was last told about the program's session venues:
     * variation id => the venue code before the first change it hasn't
     * been emailed about (the changes after its last sent, maybe-sent
     * (unknown) or merged Venue changed row, oldest first, each session's
     * first code kept; a merged row's change was made before the email
     * that merged it was drawn, so that email showed it). Null when none of
     * those changes kept its codes, or when one made within MOVES_KEEP has
     * lost them (the email then goes as before 2.1.0's review: never
     * skipped on half a record). A change older than MOVES_KEEP is left
     * out.
     */
    private static function baseline($key, $user_id) {
        global $wpdb;
        $table = self::table();
        $last = intval($wpdb->get_var($wpdb->prepare("SELECT MAX(stamp) FROM {$table} WHERE kind = 'venue' AND program = %s AND user_id = %d AND (status IN ('sent', 'unknown') OR (status = 'skipped' AND reason = 'merged'))",
            (string) $key, intval($user_id))));
        $stamps = $wpdb->get_col($wpdb->prepare("SELECT DISTINCT stamp FROM {$table} WHERE kind = 'venue' AND program = %s AND user_id = %d AND stamp > %d ORDER BY stamp ASC",
            (string) $key, intval($user_id), $last));
        $out = null;
        $now = time();
        foreach ((array) $stamps as $stamp) {
            $map = self::venue_moves($key, intval($stamp));
            if ($map === null) {
                if (intval($stamp) > $now - self::MOVES_KEEP) {
                    return null;
                }
                continue;
            }
            $out = is_array($out) ? $out : array();
            foreach ($map as $vid => $code) {
                if (!array_key_exists(intval($vid), $out)) {
                    $out[intval($vid)] = (string) $code;
                }
            }
        }
        return $out;
    }

    /** Keep one change's before codes (variation id => code) for MOVES_KEEP. */
    private static function keep_moves($key, $stamp, array $before, array $vids) {
        $name = self::moves_name($key, $stamp);
        // Two changes in the same second share a stamp (and an outbox row per account): the first code of each session stays.
        $map = get_transient($name);
        $map = is_array($map) ? $map : array();
        foreach ($vids as $vid) {
            if (array_key_exists($vid, $map) || !array_key_exists($vid, $before) || !is_scalar($before[$vid])) {
                continue;
            }
            $map[$vid] = strtoupper((string) $before[$vid]);
        }
        if (empty($map)) {
            return;
        }
        set_transient($name, $map, self::MOVES_KEEP);
    }

    private static function on_venue_changed_now($key, array $variation_ids, $stamp, array $before = array()) {
        if ($key === '' || strlen($key) > 64 || $stamp <= 0 || !self::table_exists()
            || !class_exists('TeamOversight_Programs') || !method_exists('TeamOversight_Programs', 'get_line_attendees')) {
            return 0;
        }
        $vids = array_values(array_unique(array_filter(array_map('intval', $variation_ids), function ($id) {
            return $id > 0;
        })));
        sort($vids);
        if (empty($vids) || !self::mail_switch($key, 'venue')['on']) {
            return 0;
        }
        $norm = array();
        foreach ($before as $vid => $code) {
            $norm[intval($vid)] = $code;
        }
        self::keep_moves($key, $stamp, $norm, $vids);
        $by_parent = array();
        foreach ($vids as $vid) {
            $parent = intval(wp_get_post_parent_id($vid));
            if ($parent > 0) {
                $by_parent[$parent][] = $vid;
            }
        }
        // 2.1.0 review: each account's earliest moved session by date and start, not by id.
        $first = array();
        $when = array();
        foreach ($by_parent as $pid => $list) {
            $children = class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::children($pid) : array();
            foreach (TeamOversight_Programs::get_line_attendees($pid, $list, false) as $card) {
                $uid = intval($card['user_id']);
                $vid = intval($card['variation_id']);
                if ($uid <= 0 || $vid <= 0 || (isset($card['qty']) && intval($card['qty']) <= 0)) {
                    continue;
                }
                $at = isset($children[$vid]) ? self::session_start($children[$vid]) : 0;
                $sort = sprintf('%012d-%012d', $at > 0 ? $at : 999999999999, $vid);
                if (!isset($first[$uid]) || strcmp($sort, $when[$uid]) < 0) {
                    $first[$uid] = array($pid, $vid);
                    $when[$uid] = $sort;
                }
            }
        }
        $due = time() + self::VENUE_DELAY;
        $queued = 0;
        foreach ($first as $uid => $session) {
            $id = self::insert_row(array(
                'dedupe_key' => 'venue|' . $key . '|' . $stamp . '|' . $uid,
                'program' => $key,
                'kind' => 'venue',
                'user_id' => $uid,
                'product_id' => $session[0],
                'variation_id' => $session[1],
                'stamp' => $stamp,
                'due_ts' => $due,
            ));
            if ($id > 0) {
                $queued++;
            }
        }
        return $queued;
    }

    /**
     * 2.2.0 (spec 4.11): the Booking changed row of one member change, once
     * it is done. One row changed|CHANGEID (stamp = the change id), the
     * change's account and program, due in 3 minutes, only while the
     * program's Booking changed email is on and was switched on at or
     * before the change (its claimed_ts). Called by every writer that makes
     * a change done (TeamOversight_Program_Changes); the dedupe key stops a
     * second row for the same change. Never throws. Returns the new row's
     * id, 0 when none was queued.
     */
    public static function queue_changed($change_id) {
        try {
            return self::queue_changed_now(intval($change_id));
        } catch (\Throwable $e) {
            error_log('Club Manager: a Booking changed email was not queued: ' . $e->getMessage());
            return 0;
        }
    }

    private static function queue_changed_now($change_id) {
        if ($change_id <= 0 || !self::table_exists()) {
            return 0;
        }
        $change = self::change_row($change_id);
        if ($change === null || !self::change_done($change, '')) {
            return 0;
        }
        $key = (string) $change['program'];
        $uid = intval($change['user_id']);
        if ($key === '' || strlen($key) > 64 || $uid <= 0) {
            return 0;
        }
        $mail = self::mail_switch($key, 'changed');
        $at = intval($change['claimed_ts']) > 0 ? intval($change['claimed_ts']) : intval($change['created_ts']);
        if (!$mail['on'] || $mail['since'] > $at) {
            return 0;
        }
        $vid = (string) $change['kind'] === 'swap' ? intval($change['to_variation']) : intval($change['from_variation']);
        return self::insert_row(array(
            'dedupe_key' => 'changed|' . $change_id,
            'program' => $key,
            'kind' => 'changed',
            'user_id' => $uid,
            'product_id' => $vid > 0 ? intval(wp_get_post_parent_id($vid)) : 0,
            'variation_id' => $vid,
            'order_id' => intval($change['order_id']),
            'stamp' => $change_id,
            'due_ts' => time() + self::BOOKED_DELAY,
        ));
    }

    /** A member change's journal row (TeamOversight_Program_Changes::row()), or null. */
    private static function change_row($change_id) {
        if (intval($change_id) <= 0 || !class_exists('TeamOversight_Program_Changes') || !method_exists('TeamOversight_Program_Changes', 'row')) {
            return null;
        }
        $row = TeamOversight_Program_Changes::row(intval($change_id));
        return is_array($row) ? $row : null;
    }

    /** Whether a journal row is a done change (a move or a cancel) of program $key ('' for any program). */
    private static function change_done(array $change, $key) {
        return isset($change['kind'], $change['state'], $change['program'])
            && in_array((string) $change['kind'], array('swap', 'cancel'), true)
            && (string) $change['state'] === 'done'
            && ((string) $key === '' || (string) $change['program'] === (string) $key);
    }

    /** Whether the reminder planner runs at this time: from 12:00 until 17:00, site time. */
    public static function planning_window($now = null) {
        $hour = intval(wp_date('G', $now === null ? time() : intval($now)));
        return $hour >= self::PLAN_FROM && $hour < self::PLAN_UNTIL;
    }

    /**
     * The reminder planner (spec 2.6.3): for each program with Reminder on,
     * the sessions dated tomorrow (site date of $now) of its dated current
     * and prepared products, not cancelled and not in the Bin; one row
     * reminder|VARIATION|USER per account booked on one (paid, not fully
     * refunded), due at 17:00 today. Pairs already in the table are skipped
     * before any INSERT. The tick calls it only inside planning_window().
     * Returns key => rows queued (programs that queued none left out).
     */
    public static function plan_reminders($now = null) {
        try {
            return self::plan_now($now === null ? time() : intval($now));
        } catch (\Throwable $e) {
            error_log('Club Manager: Club Programs reminders were not planned: ' . $e->getMessage());
            return array();
        }
    }

    private static function plan_now($now) {
        if (!self::table_exists() || !class_exists('TeamOversight_Programs') || !class_exists('TeamOversight_Program_Sessions')
            || !method_exists('TeamOversight_Programs', 'get_line_attendees')) {
            return array();
        }
        $tz = wp_timezone();
        $today = wp_date('Y-m-d', $now);
        try {
            $tomorrow = (new DateTimeImmutable($today . ' 00:00:00', $tz))->modify('+1 day')->format('Y-m-d');
            $due = (new DateTimeImmutable($today . ' ' . self::REMINDER_AT . ':00', $tz))->getTimestamp();
        } catch (Exception $e) {
            return array();
        }
        $out = array();
        foreach (TeamOversight_Programs::get_programs() as $key => $program) {
            $key = (string) $key;
            if (!is_array($program) || $key === '' || strlen($key) > 64 || !self::mail_switch($key, 'reminder')['on']) {
                continue;
            }
            $pids = array();
            foreach (array('current', 'prepared') as $role) {
                $pid = intval(TeamOversight_Program_Sessions::target_product($key, $role));
                if ($pid > 0 && !in_array($pid, $pids, true)) {
                    $pids[] = $pid;
                }
            }
            $n = 0;
            foreach ($pids as $pid) {
                $vids = array();
                foreach (TeamOversight_Program_Sessions::children($pid) as $row) {
                    if ($row['date'] === $tomorrow && $row['status'] !== 'trash' && $row['state'] !== 'cancelled') {
                        $vids[] = intval($row['id']);
                    }
                }
                if (empty($vids)) {
                    continue;
                }
                $have = self::reminder_pairs($vids);
                foreach (TeamOversight_Programs::get_line_attendees($pid, $vids, false) as $card) {
                    $uid = intval($card['user_id']);
                    $vid = intval($card['variation_id']);
                    if ($uid <= 0 || $vid <= 0 || isset($have[$vid . '|' . $uid])) {
                        continue;
                    }
                    $have[$vid . '|' . $uid] = true;
                    $id = self::insert_row(array(
                        'dedupe_key' => 'reminder|' . $vid . '|' . $uid,
                        'program' => $key,
                        'kind' => 'reminder',
                        'user_id' => $uid,
                        'product_id' => $pid,
                        'variation_id' => $vid,
                        'due_ts' => $due,
                    ));
                    if ($id > 0) {
                        $n++;
                    }
                }
            }
            if ($n > 0) {
                $out[$key] = $n;
            }
        }
        return $out;
    }

    /** The reminder rows already in the table for these sessions, as "VARIATION|USER" => true. */
    private static function reminder_pairs(array $vids) {
        global $wpdb;
        $ids = implode(',', array_map('intval', $vids));
        $rows = $wpdb->get_results('SELECT variation_id, user_id FROM ' . self::table() . " WHERE kind = 'reminder' AND variation_id IN ($ids)");
        $out = array();
        foreach ((array) $rows as $row) {
            $out[intval($row->variation_id) . '|' . intval($row->user_id)] = true;
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // The tick (spec 2.6.4 to 2.6.6)
    // ------------------------------------------------------------------

    /**
     * One run, under the named lock (no wait; busy when another run holds
     * it): rows claimed more than 10 minutes ago and still sending become
     * unknown; the reminder planner runs inside its window; then due queued
     * rows are sent, at most 30, within 20 seconds and within the caps.
     * $ids (tests): only these rows are looked at, and no reminders are
     * planned. $now (tests): the clock the rules read (the planning window,
     * due times, a session's start, a payment's age); claims, sends, the
     * caps and the stuck check always read the real clock. One log line
     * per program that queued, sent or skipped anything. Returns the counts.
     */
    public static function tick($ids = null, $now = null) {
        global $wpdb;
        $out = array('ok' => false, 'busy' => false, 'planned' => 0, 'sent' => 0, 'skipped' => 0, 'merged' => 0,
            'retry' => 0, 'failed' => 0, 'unknown' => 0, 'room' => 0);
        if (!self::table_exists()) {
            return $out;
        }
        $only = null;
        if (is_array($ids)) {
            $only = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
                return $id > 0;
            })));
            if (empty($only)) {
                $out['ok'] = true;
                return $out;
            }
        }
        $lock = self::lock_name();
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 0)', $lock));
        if ((string) $got !== '1') {
            $out['busy'] = true;
            // 2.1.0 review: 0 is another tick running; NULL is the database refusing the lock, and
            // nothing would ever send, so say so (at most once an hour).
            if ($got === null && get_transient('murvc_program_mail_lock_err') === false) {
                set_transient('murvc_program_mail_lock_err', 1, HOUR_IN_SECONDS);
                self::log('Club Programs emails: the database refused the outbox lock, so nothing was sent this time.');
            }
            return $out;
        }
        $tally = array();
        try {
            $clock = $now === null ? time() : intval($now);
            if (class_exists('TeamOversight_Program_Booking') && method_exists('TeamOversight_Program_Booking', 'flush_cache')) {
                TeamOversight_Program_Booking::flush_cache();
            }
            foreach (self::mark_unknown($only) as $key => $n) {
                self::tally($tally, $key, 'unknown', $n);
                $out['unknown'] += $n;
            }
            if ($only === null && self::planning_window($clock)) {
                foreach (self::plan_reminders($clock) as $key => $n) {
                    self::tally($tally, $key, 'queued', $n);
                    $out['planned'] += $n;
                }
            }
            $rows = self::due_rows($clock, $only);
            if (!empty($rows)) {
                $room = self::room();
                $out['room'] = $room;
                $deadline = microtime(true) + self::TICK_SECONDS;
                $cache = array();
                foreach (array_slice($rows, 0, $room) as $row) {
                    if (microtime(true) > $deadline) {
                        break;
                    }
                    $result = self::send_row($row, $clock, $cache);
                    if ($result === null) {
                        continue;
                    }
                    $key = (string) $row->program;
                    list($status, $reason, $merged) = $result;
                    if ($status === 'sent') {
                        self::tally($tally, $key, 'sent', 1);
                        $out['sent']++;
                        if ($merged > 0) {
                            self::tally($tally, $key, 'skipped', $merged, 'merged');
                            $out['merged'] += $merged;
                        }
                    } elseif ($status === 'skipped') {
                        self::tally($tally, $key, 'skipped', 1, $reason);
                        $out['skipped']++;
                    } elseif ($status === 'failed') {
                        self::tally($tally, $key, 'failed', 1);
                        $out['failed']++;
                    } else {
                        self::tally($tally, $key, 'retry', 1);
                        $out['retry']++;
                    }
                }
            }
            self::write_tick_log($tally);
            $out['ok'] = true;
        } catch (\Throwable $e) {
            error_log('Club Manager: the Club Programs email tick stopped: ' . $e->getMessage());
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
        return $out;
    }

    /** Add $n to a program's count (skipped counts by reason). */
    private static function tally(array &$tally, $key, $what, $n, $reason = '') {
        if (!isset($tally[$key])) {
            $tally[$key] = array('queued' => 0, 'sent' => 0, 'skipped' => array(), 'retry' => 0, 'failed' => 0, 'unknown' => 0);
        }
        if ($what === 'skipped') {
            $tally[$key]['skipped'][$reason] = (isset($tally[$key]['skipped'][$reason]) ? $tally[$key]['skipped'][$reason] : 0) + intval($n);
        } else {
            $tally[$key][$what] += intval($n);
        }
    }

    /** The tick's log lines, counts only: "NAME: 2 queued, 3 sent, 2 skipped (1 undone, 1 late)." */
    private static function write_tick_log(array $tally) {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        foreach ($tally as $key => $t) {
            $parts = array();
            if ($t['queued'] > 0) {
                $parts[] = $t['queued'] . ' queued';
            }
            if ($t['sent'] > 0) {
                $parts[] = $t['sent'] . ' sent';
            }
            $skipped = array_sum($t['skipped']);
            if ($skipped > 0) {
                if (count($t['skipped']) === 1) {
                    $why = (string) key($t['skipped']);
                } else {
                    $bits = array();
                    foreach ($t['skipped'] as $reason => $n) {
                        $bits[] = $n . ' ' . $reason;
                    }
                    $why = implode(', ', $bits);
                }
                $parts[] = $skipped . ' skipped (' . $why . ')';
            }
            if ($t['retry'] > 0) {
                $parts[] = $t['retry'] . ' to try again';
            }
            if ($t['failed'] > 0) {
                $parts[] = $t['failed'] . ' failed';
            }
            if ($t['unknown'] > 0) {
                $parts[] = $t['unknown'] . ' unknown';
            }
            if (!empty($parts)) {
                TeamOversight_Log::add(self::LOG_TYPE, self::program_name($key) . ': ' . implode(', ', $parts) . '.');
            }
        }
    }

    /** Rows claimed more than 10 minutes ago and still sending become unknown (never resent). Returns key => count. */
    private static function mark_unknown($only) {
        global $wpdb;
        $table = self::table();
        $cut = time() - self::STUCK_SECONDS;
        $in = $only !== null ? ' AND id IN (' . implode(',', array_map('intval', $only)) . ')' : '';
        $rows = $wpdb->get_results($wpdb->prepare("SELECT id, program FROM {$table} WHERE status = 'sending' AND claimed_ts < %d" . $in, $cut));
        if (empty($rows)) {
            return array();
        }
        $out = array();
        foreach ($rows as $row) {
            $done = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'unknown', reason = 'stuck' WHERE id = %d AND status = 'sending' AND claimed_ts < %d", intval($row->id), $cut));
            if (intval($done) === 1) {
                $key = (string) $row->program;
                $out[$key] = (isset($out[$key]) ? $out[$key] : 0) + 1;
            }
        }
        return $out;
    }

    /** Due queued rows, oldest due first, at most BATCH. */
    private static function due_rows($clock, $only) {
        global $wpdb;
        $in = $only !== null ? ' AND id IN (' . implode(',', array_map('intval', $only)) . ')' : '';
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table()
            . " WHERE status = 'queued' AND due_ts <= %d" . $in . ' ORDER BY due_ts, id LIMIT %d', intval($clock), self::BATCH));
    }

    /** How many rows this tick may send: BATCH, less what the hour and day caps have left. */
    public static function room() {
        global $wpdb;
        $table = self::table();
        $now = time();
        $hour = intval($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status = 'sent' AND sent_ts > %d", $now - HOUR_IN_SECONDS)));
        $day = intval($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE status = 'sent' AND sent_ts > %d", $now - DAY_IN_SECONDS)));
        return max(0, min(self::BATCH, self::HOUR_CAP - $hour, self::DAY_CAP - $day));
    }

    /**
     * Claim one row (one affected row is the claim), judge it again, then
     * build and send it. Returns null when another run took it, else
     * array(status (sent, skipped, retry, failed), reason, rows merged).
     */
    private static function send_row($row, $clock, array &$cache) {
        global $wpdb;
        $table = self::table();
        $id = intval($row->id);
        $claimed = $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'sending', claimed_ts = %d WHERE id = %d AND status = 'queued'", time(), $id));
        if (intval($claimed) !== 1) {
            return null;
        }
        $key = (string) $row->program;
        $kind = (string) $row->kind;
        $uid = intval($row->user_id);
        $sent = false;
        $error = false;
        // 2.1.0 review: the merge cut-off is taken once, before judge() reads the account's sessions,
        // so a row made while this email was being built is never marked merged.
        $send_start = time();
        try {
            list($reason, $context) = self::judge($row, $clock, $cache, $send_start);
            if ($reason !== '') {
                $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'skipped', reason = %s WHERE id = %d AND status = 'sending'", $reason, $id));
                return array('skipped', $reason, 0);
            }
            $user = get_userdata($uid);
            list($subject, $email) = self::render($key, $kind, $uid, $context);
            if ($subject === '' || empty($email['html'])) {
                throw new RuntimeException('the email came out empty');
            }
            $sent = (bool) TeamOversight_Email::send($user->user_email, $subject, $email, self::headers(true));
        } catch (\Throwable $e) {
            $sent = false;
            $error = true;
        }
        if ($sent) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'sent', reason = '', sent_ts = %d WHERE id = %d AND status = 'sending'", time(), $id));
            $merged = 0;
            if ($kind === 'booked' || $kind === 'venue') {
                // The email just listed every upcoming session, so the account's other waiting emails of this kind are covered.
                $merged = intval($wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'skipped', reason = 'merged'
                    WHERE kind = %s AND program = %s AND user_id = %d AND status = 'queued' AND id <> %d AND created_ts < %d",
                    $kind, $key, $uid, $id, $send_start)));
            } elseif ($kind === 'changed' && !empty($context['merge'])) {
                // 2.2.0: exactly the rows whose changes the email listed (judge() picked them: queued, made
                // before the send began, their change still done); any other waits to be judged on its own.
                $merge_ids = implode(',', array_map('intval', (array) $context['merge']));
                $merged = intval($wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'skipped', reason = 'merged'
                    WHERE kind = 'changed' AND program = %s AND user_id = %d AND status = 'queued' AND id IN ({$merge_ids})", $key, $uid)));
            }
            return array('sent', '', $merged);
        }
        $tries = intval($row->tries) + 1;
        $reason = $error ? 'error' : 'send_failed';
        $name = self::program_name($key);
        if ($tries >= self::MAX_TRIES) {
            $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'failed', tries = %d, reason = %s WHERE id = %d AND status = 'sending'", $tries, $reason, $id));
            self::log($name . ': email #' . $id . ' didn\'t send after ' . self::MAX_TRIES . ' tries and is marked failed.');
            return array('failed', $reason, 0);
        }
        $wpdb->query($wpdb->prepare("UPDATE {$table} SET status = 'queued', tries = %d, reason = %s, due_ts = %d, claimed_ts = 0 WHERE id = %d AND status = 'sending'",
            $tries, $reason, time() + self::RETRY_DELAY, $id));
        self::log($name . ': email #' . $id . ' didn\'t send (try ' . $tries . ' of ' . self::MAX_TRIES . '); it is tried again in 5 minutes.');
        return array('retry', $reason, 0);
    }

    private static function log($message) {
        if (class_exists('TeamOversight_Log')) {
            TeamOversight_Log::add(self::LOG_TYPE, $message);
        }
    }

    /**
     * Spec 2.6.5: a row judged again at send time. Returns array(reason,
     * context): reason '' to send it, with the context render() needs (the
     * upcoming rows already read, the session; for Booking changed the
     * changes to list and the outbox rows they came from, `merge`).
     * $send_start: when the send began (2.2.0, the Booking changed merge).
     */
    private static function judge($row, $clock, array &$cache, $send_start = 0) {
        $key = (string) $row->program;
        $kind = (string) $row->kind;
        $uid = intval($row->user_id);
        $vid = intval($row->variation_id);
        $pid = intval($row->product_id);
        $stamp = intval($row->stamp);
        $context = array('now' => $clock);
        if (!in_array($kind, self::KINDS, true) || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))
            || !self::mail_switch($key, $kind)['on']) {
            return array('off', $context);
        }
        if (!class_exists('TeamOversight_Offers') || !method_exists('TeamOversight_Offers', 'emails_live') || !TeamOversight_Offers::emails_live()) {
            return array('gate_closed', $context);
        }
        $user = $uid > 0 ? get_userdata($uid) : false;
        if (!$user || !is_email((string) $user->user_email)) {
            return array('no_account', $context);
        }
        if (self::duplicate($row)) {
            return array('duplicate', $context);
        }
        if ($kind === 'changed') {
            // 2.2.0 (spec 4.11): the change must still be done. Member reminder settings don't apply: this
            // confirms something the member did. The account's other waiting Booking changed rows of the
            // program made before the send began, whose changes are done, go in this email too (merged).
            $change = self::change_row($stamp);
            if ($change === null || !self::change_done($change, $key)) {
                return array('not_done', $context);
            }
            $changes = array(intval($change['id']) => $change);
            $merge = array();
            foreach (self::waiting_changed($row, $send_start > 0 ? $send_start : time()) as $other) {
                $other_change = self::change_row(intval($other->stamp));
                if ($other_change === null || !self::change_done($other_change, $key) || isset($changes[intval($other_change['id'])])) {
                    continue;
                }
                $changes[intval($other_change['id'])] = $other_change;
                $merge[] = intval($other->id);
            }
            ksort($changes);
            $context['changes'] = array_values($changes);
            $context['merge'] = $merge;
            $context['rows'] = self::cached_upcoming($key, $uid, $clock, $cache);
            return array('', $context);
        }
        if ($kind === 'booked') {
            $order = function_exists('wc_get_order') ? wc_get_order(intval($row->order_id)) : false;
            if (!($order instanceof WC_Order)) {
                return array('no_order', $context);
            }
            // 2.1.0 review: an order refunded or cancelled while the email waited.
            $paid = function_exists('wc_get_is_paid_statuses') ? wc_get_is_paid_statuses() : array('processing', 'completed');
            if (!in_array($order->get_status(), $paid, true)) {
                return array('not_paid', $context);
            }
            if ($clock - self::paid_ts($order) > self::BOOKED_LATE) {
                return array('late', $context);
            }
            $rows = self::cached_upcoming($key, $uid, $clock, $cache);
            if (empty($rows)) {
                return array('nothing_ahead', $context);
            }
            $context['rows'] = $rows;
            return array('', $context);
        }
        if ($kind === 'venue') {
            $rows = self::cached_upcoming($key, $uid, $clock, $cache);
            if (empty($rows)) {
                return array('nothing_ahead', $context);
            }
            $context['rows'] = $rows;
            // 2.1.0 review: against what the account was last told (baseline()), it must still hold a
            // moved session, and at least one of them must be somewhere else now (a move undone before
            // its email went emails nobody). The lead session is the earliest still moved.
            $moves = self::baseline($key, $uid);
            if ($moves !== null) {
                $held = 0;
                $lead = null;
                foreach ($rows as $up) {
                    $up_vid = intval($up['variation_id']);
                    if (!array_key_exists($up_vid, $moves)) {
                        continue;
                    }
                    $held++;
                    if ($lead === null && strtoupper((string) $up['venue']) !== (string) $moves[$up_vid]) {
                        $lead = $up;
                    }
                }
                if ($held === 0) {
                    return array('not_booked', $context);
                }
                if ($lead === null) {
                    return array('unchanged', $context);
                }
                $vid = intval($lead['variation_id']);
                $pid = intval($lead['product_id']);
            }
            $session = $vid > 0 ? self::cached_session($pid, $vid, $cache) : null;
            if ($session !== null && $session['status'] !== 'trash') {
                $context['session'] = self::session_context($key, $session);
            }
            return array('', $context);
        }
        $session = $vid > 0 ? self::cached_session($pid, $vid, $cache) : null;
        if ($kind === 'cancelled') {
            if ($session === null || $session['state'] !== 'cancelled' || intval($session['cancelled_at']) !== $stamp) {
                return array('undone', $context);
            }
            if (self::session_start($session) <= $clock) {
                return array('late', $context);
            }
            // 2.2.0 (spec 4.11): every line of the account on the session is a member cancel that went
            // through (done or unrecorded, handled or not): they cancelled it themselves before the club did.
            if (self::member_cancelled($pid, $vid, $uid, $cache)) {
                return array('member_cancelled', $context);
            }
        } else {
            if ($session === null || $session['status'] === 'trash' || $session['state'] === 'cancelled') {
                return array('cancelled', $context);
            }
            $booked = self::cached_attendees($pid, $vid, $cache);
            if (!isset($booked[$uid])) {
                return array('not_booked', $context);
            }
            if (self::reminders_off($uid)) {
                return array('member_off', $context);
            }
            if (self::session_start($session) - $clock < self::REMINDER_LEAD) {
                return array('late', $context);
            }
        }
        $context['session'] = self::session_context($key, $session);
        return array('', $context);
    }

    /** Another sent row of the same email for the same account (an account merge leaves the old id in a dedupe key). */
    private static function duplicate($row) {
        global $wpdb;
        $table = self::table();
        $kind = (string) $row->kind;
        if ($kind === 'cancelled') {
            $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE kind = 'cancelled' AND variation_id = %d AND stamp = %d AND user_id = %d AND status = 'sent' AND id <> %d",
                intval($row->variation_id), intval($row->stamp), intval($row->user_id), intval($row->id)));
        } elseif ($kind === 'reminder') {
            $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE kind = 'reminder' AND variation_id = %d AND user_id = %d AND status = 'sent' AND id <> %d",
                intval($row->variation_id), intval($row->user_id), intval($row->id)));
        } elseif ($kind === 'venue') {
            $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE kind = 'venue' AND program = %s AND stamp = %d AND user_id = %d AND status = 'sent' AND id <> %d",
                (string) $row->program, intval($row->stamp), intval($row->user_id), intval($row->id)));
        } elseif ($kind === 'changed') {
            $n = $wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$table} WHERE kind = 'changed' AND stamp = %d AND user_id = %d AND status = 'sent' AND id <> %d",
                intval($row->stamp), intval($row->user_id), intval($row->id)));
        } else {
            return false;
        }
        return intval($n) > 0;
    }

    /**
     * 2.2.0: the account's other waiting Booking changed rows of the row's
     * program, made before $before, oldest first, at most CHANGES_MAX - 1
     * (the rest go in a later email).
     */
    private static function waiting_changed($row, $before) {
        global $wpdb;
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table()
            . " WHERE kind = 'changed' AND program = %s AND user_id = %d AND status = 'queued' AND id <> %d AND created_ts < %d ORDER BY id LIMIT %d",
            (string) $row->program, intval($row->user_id), intval($row->id), intval($before), self::CHANGES_MAX - 1));
    }

    /**
     * 2.2.0 (spec 4.11): whether every line the account holds on the session
     * (refunded lines included) is a member cancel that went through
     * (TeamOversight_Program_Changes::member_cancelled_items(), which reads
     * went_through(): done or unrecorded, handled or not). False when the
     * account holds no line there, or the journal isn't in this build.
     */
    private static function member_cancelled($pid, $vid, $uid, array &$cache) {
        if (!class_exists('TeamOversight_Program_Changes') || !method_exists('TeamOversight_Program_Changes', 'member_cancelled_items')) {
            return false;
        }
        $ck = 'all|' . intval($vid);
        if (!isset($cache[$ck])) {
            if ($pid <= 0) {
                $pid = intval(wp_get_post_parent_id($vid));
            }
            $cache[$ck] = TeamOversight_Programs::get_line_attendees($pid, array(intval($vid)), true);
        }
        $items = array();
        foreach ($cache[$ck] as $card) {
            if (intval($card['user_id']) === intval($uid) && intval($card['order_item_id']) > 0) {
                $items[] = intval($card['order_item_id']);
            }
        }
        if (empty($items)) {
            return false;
        }
        $cancelled = TeamOversight_Program_Changes::member_cancelled_items($items);
        foreach ($items as $item_id) {
            if (!isset($cancelled[$item_id])) {
                return false;
            }
        }
        return true;
    }

    /** Reminders off for this account: the calendar's own reader, else the usermeta it keeps (off = 'off'). */
    private static function reminders_off($user_id) {
        if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'reminders_off') && TeamOversight_Calendar::reminders_off($user_id)) {
            return true;
        }
        $meta = defined('TeamOversight_Calendar::REMINDERS_META') ? TeamOversight_Calendar::REMINDERS_META : 'murvc_program_reminders';
        return get_user_meta(intval($user_id), $meta, true) === 'off';
    }

    /** A session's start (site time zone) as a timestamp; 0 when unreadable. */
    private static function session_start(array $row) {
        if (!class_exists('TeamOversight_Program_Sessions')) {
            return 0;
        }
        return intval(TeamOversight_Program_Sessions::start_ts(isset($row['date']) ? (string) $row['date'] : '', isset($row['slot']) ? (string) $row['slot'] : ''));
    }

    /** A children() row, read once per product per tick. */
    private static function cached_session($pid, $vid, array &$cache) {
        if ($pid <= 0) {
            $pid = intval(wp_get_post_parent_id($vid));
        }
        if ($pid <= 0 || !class_exists('TeamOversight_Program_Sessions')) {
            return null;
        }
        if (!isset($cache['children'][$pid])) {
            $cache['children'][$pid] = TeamOversight_Program_Sessions::children($pid);
        }
        return isset($cache['children'][$pid][$vid]) ? $cache['children'][$pid][$vid] : null;
    }

    /** The accounts booked on one session (paid, not fully refunded), read once per session per tick: user id => true. */
    private static function cached_attendees($pid, $vid, array &$cache) {
        $ck = 'att|' . $vid;
        if (!isset($cache[$ck])) {
            if ($pid <= 0) {
                $pid = intval(wp_get_post_parent_id($vid));
            }
            $booked = array();
            foreach (TeamOversight_Programs::get_line_attendees($pid, array($vid), false) as $card) {
                if (intval($card['user_id']) > 0 && intval($card['qty']) > 0) {
                    $booked[intval($card['user_id'])] = true;
                }
            }
            $cache[$ck] = $booked;
        }
        return $cache[$ck];
    }

    /** upcoming_rows(), read once per account and program per tick. */
    private static function cached_upcoming($key, $uid, $clock, array &$cache) {
        $ck = 'up|' . $key . '|' . $uid;
        if (!isset($cache[$ck])) {
            $cache[$ck] = self::upcoming_rows($key, $uid, $clock);
        }
        return $cache[$ck];
    }

    /**
     * The account's paid sessions of the program from today (site date of
     * $clock) to AHEAD_DAYS ahead, through TeamOversight_Program_Calendar::
     * upcoming() (the one reader), each array(variation_id, product_id,
     * date, start, end, venue, qty), in its order.
     */
    private static function upcoming_rows($key, $user_id, $clock) {
        if (!class_exists('TeamOversight_Program_Calendar') || !method_exists('TeamOversight_Program_Calendar', 'upcoming') || intval($user_id) <= 0) {
            return array();
        }
        $today = wp_date('Y-m-d', $clock);
        try {
            $to = (new DateTimeImmutable($today . ' 00:00:00', wp_timezone()))->modify('+' . self::AHEAD_DAYS . ' days')->format('Y-m-d');
        } catch (Exception $e) {
            return array();
        }
        $out = array();
        foreach ((array) TeamOversight_Program_Calendar::upcoming((string) $key, intval($user_id), $today, $to) as $row) {
            if (is_array($row) && !empty($row['date'])) {
                $out[] = self::upcoming_shape($row);
            }
        }
        return $out;
    }

    /** One {sessions} row with every key set. */
    private static function upcoming_shape(array $row) {
        return array(
            'variation_id' => isset($row['variation_id']) ? intval($row['variation_id']) : 0,
            'product_id' => isset($row['product_id']) ? intval($row['product_id']) : 0,
            'date' => isset($row['date']) ? (string) $row['date'] : '',
            'start' => isset($row['start']) ? (string) $row['start'] : '',
            'end' => isset($row['end']) ? (string) $row['end'] : '',
            'venue' => isset($row['venue']) && is_scalar($row['venue']) ? (string) $row['venue'] : '',
            'qty' => isset($row['qty']) ? max(1, intval($row['qty'])) : 1,
        );
    }

    /** A children() row as render()'s session: date, start, end, venue (the session's, else the default), reason. */
    private static function session_context($key, array $row) {
        $end = class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::session_end($row) : (isset($row['end']) ? (string) $row['end'] : '');
        $venue = (class_exists('TeamOversight_Program_Sessions') && method_exists('TeamOversight_Program_Sessions', 'session_venue'))
            ? TeamOversight_Program_Sessions::session_venue($row, (string) $key) : (isset($row['venue']) ? (string) $row['venue'] : '');
        return array(
            'date' => isset($row['date']) ? (string) $row['date'] : '',
            'start' => isset($row['slot']) ? (string) $row['slot'] : '',
            'end' => (string) $end,
            'venue' => (string) $venue,
            'reason' => isset($row['cancel_reason']) ? (string) $row['cancel_reason'] : '',
        );
    }

    /**
     * Spec 2.6.7: whether any row of that cancel was sent. A row sending or
     * unknown counts too (it may well have gone), so the Undo message asks
     * the committee to tell members whenever an email may have reached them.
     */
    public static function cancel_sent($variation_id, $stamp) {
        global $wpdb;
        $vid = intval($variation_id);
        $stamp = intval($stamp);
        if ($vid <= 0 || $stamp <= 0 || !self::table_exists()) {
            return false;
        }
        $n = $wpdb->get_var($wpdb->prepare('SELECT COUNT(*) FROM ' . self::table()
            . " WHERE kind = 'cancelled' AND variation_id = %d AND stamp = %d AND status IN ('sent', 'sending', 'unknown')", $vid, $stamp));
        return intval($n) > 0;
    }

    // ------------------------------------------------------------------
    // Building an email
    // ------------------------------------------------------------------

    /**
     * One email for one account, in the program's wording (stored, else
     * built in). $context: rows (the {sessions} rows; read through
     * upcoming() when missing and the email needs them), session (array of
     * date, start, end, venue, reason; or variation_id to read it), now
     * (the clock). Returns array(subject, email) as TeamOversight_Email::
     * render() builds it; an unknown kind gives array('', empty email).
     */
    public static function render($key, $kind, $user_id, $context = array()) {
        $empty = array('', array('html' => '', 'text' => '', 'id' => ''));
        $events = self::get_events();
        if (!isset($events[$kind]) || !class_exists('TeamOversight_Email')) {
            return $empty;
        }
        $event = $events[$kind];
        $key = (string) $key;
        $user_id = intval($user_id);
        $context = is_array($context) ? $context : array();
        $clock = isset($context['now']) ? intval($context['now']) : time();
        $settings = self::settings($key);
        $s = $settings[$kind];
        $name = self::program_name($key);
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        $first = TeamOversight_Email::first_name($user_id, $user ? (string) $user->display_name : '');
        $session = self::context_session($key, $context);

        $vars = array('{first_name}' => $first, '{program}' => $name);
        if (in_array('{session_date}', $event['placeholders'], true)) {
            $vars['{session_date}'] = $session !== null ? TeamOversight_Program_Sessions::date_label($session['date']) : '';
            $vars['{session_time}'] = $session !== null ? self::time_words($session['start'], $session['end']) : '';
        }
        if (in_array('{reason}', $event['placeholders'], true)) {
            $vars['{reason}'] = $session !== null ? $session['reason'] : '';
        }

        $body = str_replace(array("\r\n", "\r"), "\n", (string) $s['body']);
        $rows = null;
        if (isset($context['rows']) && is_array($context['rows'])) {
            $rows = array();
            foreach ($context['rows'] as $row) {
                if (is_array($row) && !empty($row['date'])) {
                    $rows[] = self::upcoming_shape($row);
                }
            }
        }
        $wants_sessions = self::has_token($body, 'sessions');
        $wants_details = self::has_token($body, 'details');
        if ($rows === null && ($wants_sessions || ($wants_details && ($kind === 'booked' || $session === null)))) {
            $rows = self::upcoming_rows($key, $user_id, $clock);
        }
        $rows = $rows === null ? array() : $rows;
        $blocks = array();
        if ($wants_sessions) {
            $blocks['sessions'] = self::sessions_block($kind, $rows);
        }
        if ($wants_details) {
            $blocks['details'] = self::details_block($key, $kind, $session, $rows);
        }
        if (self::has_token($body, 'changes')) {
            $blocks['changes'] = self::changes_block(isset($context['changes']) && is_array($context['changes']) ? $context['changes'] : array());
        }
        if ($kind === 'reminder') {
            // The fixed note after the message: the body's own {next_steps} lines go, the note's line is added last.
            $body = rtrim(preg_replace('/^[ \t]*\{\s*next_steps\s*(?::[^{}\n]*)?\}[ \t]*$/mi', '', $body));
            $note = self::reminder_note();
            if ($note !== null) {
                $body .= "\n\n{next_steps}";
                $blocks['next_steps'] = $note;
            }
        }
        $email = TeamOversight_Email::render(array(
            'program' => $name,
            'heading' => $s['heading'],
            'body' => $body,
            'vars' => $vars,
            'blocks' => $blocks,
            'button' => self::button_for($key, $kind),
            'preheader' => $event['preheader'],
            'why' => TeamOversight_Email::fill(self::WHY, array('{program}' => $name)),
        ));
        return array(TeamOversight_Email::fill($s['subject'], $vars), $email);
    }

    /** The session render() works from: the context's session, else the one its variation_id names, else null. */
    private static function context_session($key, array $context) {
        if (isset($context['session']) && is_array($context['session'])) {
            $s = $context['session'];
            return array(
                'date' => isset($s['date']) ? (string) $s['date'] : '',
                'start' => isset($s['start']) ? (string) $s['start'] : '',
                'end' => isset($s['end']) ? (string) $s['end'] : '',
                'venue' => isset($s['venue']) && is_scalar($s['venue']) ? (string) $s['venue'] : '',
                'reason' => isset($s['reason']) && is_scalar($s['reason']) ? (string) $s['reason'] : '',
            );
        }
        $vid = isset($context['variation_id']) ? intval($context['variation_id']) : 0;
        if ($vid > 0 && class_exists('TeamOversight_Program_Sessions')) {
            $kids = TeamOversight_Program_Sessions::children(intval(wp_get_post_parent_id($vid)));
            if (isset($kids[$vid])) {
                return self::session_context($key, $kids[$vid]);
            }
        }
        return null;
    }

    /** A block token on a line of its own in the body. */
    private static function has_token($body, $token) {
        return preg_match('/^[ \t]*\{\s*' . preg_quote($token, '/') . '\s*(?::[^{}\n]*)?\}[ \t]*$/mi', (string) $body) === 1;
    }

    /** "5:00pm to 7:00pm" (the Book page's spelling), the start alone when there is no end. */
    private static function time_words($start, $end) {
        if (class_exists('TeamOversight_Program_Booking') && method_exists('TeamOversight_Program_Booking', 'group_label')) {
            return (string) TeamOversight_Program_Booking::group_label((string) $start, (string) $end);
        }
        return class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::time_label((string) $start) : '';
    }

    /** A venue's name as plain text ('' for none or an unknown code). */
    private static function venue_name($code) {
        $code = (string) $code;
        if ($code === '' || !class_exists('TeamOversight_Venues')) {
            return '';
        }
        return trim(TeamOversight_Email::decode(TeamOversight_Venues::name($code)));
    }

    /**
     * {sessions}: one line per session, "Sun 24 Jan 2027, 5:00pm to
     * 7:00pm", then ", 2 places" when qty > 1, then the venue's name when
     * the listed sessions use more than one venue (always in the venue
     * email); at most SESSIONS_MAX lines and "and N more on your Book page".
     * The cancel email heads it "Your other sessions are still on:". No
     * rows: an empty block (render() then leaves it out); in Booking
     * changed (2.2.0) CHANGED_NONE_WORDS instead.
     */
    private static function sessions_block($kind, array $rows) {
        if (empty($rows)) {
            if ($kind === 'changed') {
                return array(
                    'html' => TeamOversight_Email::box(TeamOversight_Email::paragraph(esc_html(self::CHANGED_NONE_WORDS), 15, TeamOversight_Email::INK, '0'), TeamOversight_Email::LIGHT, false),
                    'text' => self::CHANGED_NONE_WORDS,
                );
            }
            return array('html' => '', 'text' => '');
        }
        $shown = array_slice($rows, 0, self::SESSIONS_MAX);
        $codes = array();
        foreach ($shown as $row) {
            $codes[$row['venue']] = true;
        }
        $named = ($kind === 'venue') || count($codes) > 1;
        $lines = array();
        foreach ($shown as $row) {
            $line = TeamOversight_Program_Sessions::date_label($row['date']);
            $time = self::time_words($row['start'], $row['end']);
            if ($time !== '') {
                $line .= ', ' . $time;
            }
            if ($row['qty'] > 1) {
                $line .= ', ' . $row['qty'] . ' places';
            }
            if ($named) {
                $venue = self::venue_name($row['venue']);
                if ($venue !== '') {
                    $line .= ', ' . $venue;
                }
            }
            $lines[] = $line;
        }
        $more = count($rows) - count($shown);
        if ($more > 0) {
            $lines[] = 'and ' . $more . ' more on your Book page';
        }
        $head = $kind === 'cancelled' ? self::CANCEL_SESSIONS_HEAD : '';
        $inner = ($head !== '' ? TeamOversight_Email::paragraph('<strong>' . esc_html($head) . '</strong>', 15, TeamOversight_Email::INK, '0 0 6px') : '')
            . TeamOversight_Email::paragraph(implode('<br>', array_map('esc_html', $lines)), 15, TeamOversight_Email::INK, '0');
        return array(
            'html' => TeamOversight_Email::box($inner, TeamOversight_Email::LIGHT, false),
            'text' => ($head !== '' ? $head . "\n" : '') . implode("\n", $lines),
        );
    }

    /**
     * 2.2.0 {changes} (spec 4.11): one line per member change, oldest first,
     * at most CHANGES_MAX: "Moved: Sun 24 Jan 2027, 5:00pm → Sun 31 Jan
     * 2027, 5:00pm" or "Cancelled: Sun 7 Feb 2027, 5:00pm to 7:00pm".
     * Dates, times and nothing else: never a money figure (the email goes
     * to the account's copy addresses too). No changes: an empty block.
     */
    private static function changes_block(array $changes) {
        $lines = array();
        foreach (array_slice($changes, 0, self::CHANGES_MAX) as $change) {
            $line = is_array($change) ? self::change_line($change) : '';
            if ($line !== '') {
                $lines[] = $line;
            }
        }
        if (empty($lines)) {
            return array('html' => '', 'text' => '');
        }
        return array(
            'html' => TeamOversight_Email::box(TeamOversight_Email::paragraph(implode('<br>', array_map('esc_html', $lines)), 15, TeamOversight_Email::INK, '0'), TeamOversight_Email::LIGHT, false),
            'text' => implode("\n", $lines),
        );
    }

    /** One {changes} line from a journal row (a swap or a cancel); '' for anything else. */
    private static function change_line(array $change) {
        $kind = isset($change['kind']) ? (string) $change['kind'] : '';
        $from = self::change_session(isset($change['from_date']) ? $change['from_date'] : '', isset($change['from_slot']) ? $change['from_slot'] : '', '');
        if ($kind === 'swap') {
            $to = self::change_session(isset($change['to_date']) ? $change['to_date'] : '', isset($change['to_slot']) ? $change['to_slot'] : '', '');
            return 'Moved: ' . $from . ' → ' . $to;
        }
        if ($kind === 'cancel') {
            $vid = isset($change['from_variation']) ? intval($change['from_variation']) : 0;
            $end = $vid > 0 && class_exists('TeamOversight_Program_Sessions') ? (string) get_post_meta($vid, TeamOversight_Program_Sessions::META_END, true) : '';
            return 'Cancelled: ' . self::change_session(isset($change['from_date']) ? $change['from_date'] : '', isset($change['from_slot']) ? $change['from_slot'] : '', $end);
        }
        return '';
    }

    /** "Sun 24 Jan 2027, 5:00pm", or with an end "Sun 24 Jan 2027, 5:00pm to 7:00pm". */
    private static function change_session($date, $slot, $end) {
        $date = (string) $date;
        $words = $date !== '' && class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::date_label($date) : $date;
        $time = (string) $slot === '' ? '' : ((string) $end !== '' ? self::time_words((string) $slot, (string) $end)
            : (class_exists('TeamOversight_Program_Sessions') ? TeamOversight_Program_Sessions::time_label((string) $slot) : (string) $slot));
        return $words . ($time !== '' ? ', ' . $time : '');
    }

    /**
     * {details}: Venue (name, address and an https Map link; in You're
     * booked one row per venue the listed sessions use, in the order they
     * first appear; otherwise the session's venue), What to bring (one item
     * a line) and Good to know. Every label and value escaped here (not
     * TeamOversight_Email::details(), which keeps no line breaks); the text
     * version is "Label: value" lines. An empty row is left out; no rows,
     * an empty block.
     */
    private static function details_block($key, $kind, $session, array $rows) {
        $codes = array();
        if ($kind === 'booked' || $session === null) {
            foreach ($rows as $row) {
                if ($row['venue'] !== '' && !in_array($row['venue'], $codes, true)) {
                    $codes[] = $row['venue'];
                }
            }
        } elseif ($session['venue'] !== '') {
            $codes[] = $session['venue'];
        }
        $items = array();
        foreach ($codes as $code) {
            $venue = self::venue_detail($code);
            if ($venue !== null) {
                $items[] = array('Venue', $venue[0], $venue[1]);
            }
        }
        $setup = class_exists('TeamOversight_Program_Setup') ? TeamOversight_Program_Setup::get((string) $key) : array();
        $bring = array();
        foreach (explode("\n", str_replace(array("\r\n", "\r"), "\n", TeamOversight_Email::decode(isset($setup['bring']) ? (string) $setup['bring'] : ''))) as $line) {
            $line = trim($line);
            if ($line !== '') {
                $bring[] = $line;
            }
        }
        if (!empty($bring)) {
            $items[] = array('What to bring', implode('<br>', array_map('esc_html', $bring)), implode('; ', $bring));
        }
        $good = trim(str_replace(array("\r\n", "\r"), "\n", TeamOversight_Email::decode(isset($setup['good_to_know']) ? (string) $setup['good_to_know'] : '')));
        if ($good !== '') {
            $items[] = array('Good to know', nl2br(esc_html($good), false), $good);
        }
        if (empty($items)) {
            return array('html' => '', 'text' => '');
        }
        $cell = 'padding:5px 0;font-family:' . TeamOversight_Email::FONT . ';font-size:15px;line-height:1.45;vertical-align:top;';
        $inner = '<table role="presentation" width="100%" cellpadding="0" cellspacing="0" border="0">';
        $text = array();
        foreach ($items as $item) {
            $inner .= '<tr><td width="34%" style="' . $cell . 'padding-right:12px;color:' . TeamOversight_Email::MUTED . ';">' . esc_html($item[0]) . '</td>'
                . '<td style="' . $cell . 'color:' . TeamOversight_Email::INK . ';word-break:break-word;">' . $item[1] . '</td></tr>';
            $text[] = $item[0] . ': ' . $item[2];
        }
        $inner .= '</table>';
        return array('html' => TeamOversight_Email::box($inner, TeamOversight_Email::LIGHT, false), 'text' => implode("\n", $text));
    }

    /** A venue's Venue row: array(html, text), or null for an unknown code. */
    private static function venue_detail($code) {
        if (!class_exists('TeamOversight_Venues')) {
            return null;
        }
        $venue = TeamOversight_Venues::get($code);
        if (!is_array($venue)) {
            return null;
        }
        $name = trim(TeamOversight_Email::decode(isset($venue['name']) ? (string) $venue['name'] : ''));
        if ($name === '') {
            return null;
        }
        $address = trim(TeamOversight_Email::decode(isset($venue['address']) ? (string) $venue['address'] : ''));
        $map = trim((string) TeamOversight_Venues::map_url($code));
        $map_href = ($map !== '' && stripos($map, 'https://') === 0) ? esc_url($map, array('https')) : '';
        $html = esc_html($name) . ($address !== '' ? '<br>' . esc_html($address) : '');
        $text = $name . ($address !== '' ? ', ' . $address : '');
        if ($map_href !== '') {
            $html .= '<br><a href="' . $map_href . '" style="color:' . TeamOversight_Email::BLUE . ';">Map</a>';
            $text .= "\nMap: " . $map;
        }
        return array($html, $text);
    }

    /** The reminder's fixed note, linked to the My calendar page; null with no page. */
    private static function reminder_note() {
        $url = self::calendar_page();
        if ($url === '') {
            return null;
        }
        return array(
            'html' => TeamOversight_Email::note(esc_html(self::REMINDER_NOTE) . ' <a href="' . esc_url($url) . '" style="color:' . TeamOversight_Email::BLUE . ';">' . esc_html(self::REMINDER_LINK) . '</a>'),
            'text' => self::REMINDER_NOTE . ' ' . rtrim(self::REMINDER_LINK, '.') . ': ' . $url,
        );
    }

    /** The My calendar page's address ('' when the calendar has none). Never the feed. */
    private static function calendar_page() {
        if (!class_exists('TeamOversight_Calendar') || !method_exists('TeamOversight_Calendar', 'page_url')) {
            return '';
        }
        $url = TeamOversight_Calendar::page_url();
        return is_string($url) ? trim($url) : '';
    }

    /** The program's Book page address when it is published, else ''. */
    private static function book_url($key) {
        if (!class_exists('TeamOversight_Program_Setup')) {
            return '';
        }
        $setup = TeamOversight_Program_Setup::get((string) $key);
        $page = isset($setup['booking_page']) ? intval($setup['booking_page']) : 0;
        if ($page <= 0 || get_post_status($page) !== 'publish') {
            return '';
        }
        $url = get_permalink($page);
        return is_string($url) ? $url : '';
    }

    /**
     * {button}: You're booked: Add to your calendar (the My calendar page)
     * while the calendar is on and its page is set, else Your bookings (the
     * Book page); Session cancelled and Venue changed: Your bookings; the
     * reminder none. null drops the button.
     */
    private static function button_for($key, $kind) {
        if ($kind === 'reminder') {
            return null;
        }
        if ($kind === 'booked' && class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'on') && TeamOversight_Calendar::on()) {
            $page = self::calendar_page();
            if ($page !== '') {
                return array('url' => $page, 'label' => 'Add to your calendar');
            }
        }
        $book = self::book_url($key);
        return $book !== '' ? array('url' => $book, 'label' => 'Your bookings') : null;
    }

    // ------------------------------------------------------------------
    // The Emails tab (spec 2.4)
    // ------------------------------------------------------------------

    /**
     * The tab: the flash (the Setup class's, for this tab only), the gate
     * sentence, the Session details box, a card per email, Send me the
     * test emails and Recent emails. manage_options only; reads and takes
     * the user's flash, writes nothing else.
     */
    public static function render_tab($key) {
        $key = (string) $key;
        if (!current_user_can('manage_options') || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))) {
            return '';
        }
        if (!class_exists('TeamOversight_Program_Setup') || !method_exists('TeamOversight_Program_Setup', 'form_open') || !method_exists('TeamOversight_Program_Setup', 'take_flash')) {
            return '<p>The Club Programs emails need the program setup, which isn\'t in this build.</p>';
        }
        $flash = TeamOversight_Program_Setup::take_flash($key, 'emails');
        $flash_box = (is_array($flash) && isset($flash['box']) && is_string($flash['box'])) ? $flash['box'] : '';
        $typed = (is_array($flash) && isset($flash['typed']) && is_array($flash['typed'])) ? $flash['typed'] : null;
        $setup = TeamOversight_Program_Setup::get($key);
        $rev = intval($setup['rev']);
        $out = (method_exists('TeamOversight_Program_Setup', 'tab_styles') ? TeamOversight_Program_Setup::tab_styles() : '') . self::styles()
            . '<div class="murvc-setup-tab murvc-emails-tab">' . self::flash_html($flash);
        $live = class_exists('TeamOversight_Offers') && method_exists('TeamOversight_Offers', 'emails_live') && TeamOversight_Offers::emails_live();
        if (!$live) {
            $out .= '<div class="notice notice-warning inline"><p>' . esc_html(self::GATE_WORDS) . '</p></div>';
        }
        if (method_exists('TeamOversight_Program_Setup', 'details_box')) {
            $out .= TeamOversight_Program_Setup::details_box($key, $flash_box === 'details' ? $typed : null);
        }
        $out .= '<p class="description">' . TeamOversight_Email::format_help() . ' Clear a subject, heading or message and save to go back to the built-in wording.</p>';
        $settings = self::settings($key);
        $preview = self::preview_context($key, get_current_user_id());
        foreach (self::get_events() as $kind => $event) {
            $out .= self::card($key, $kind, $event, $settings[$kind], $rev, $flash_box === 'mail_' . $kind ? $typed : null, $preview[$kind]);
        }
        $out .= self::test_box($key) . self::recent_box($key) . '</div>';
        return $out;
    }

    private static function styles() {
        return '<style>
        .murvc-emails-tab .murvc-email-custom { color: #996800; font-size: 12px; font-weight: normal; }
        .murvc-emails-tab .murvc-email-warning { color: #b32d2e; margin: 4px 0; }
        .murvc-emails-tab .murvc-email-preview { margin: 8px 0 4px; }
        .murvc-emails-tab .murvc-email-preview summary { cursor: pointer; }
        .murvc-emails-tab .murvc-email-subject { background: #f0f0f1; padding: 6px 10px; border-radius: 4px; margin: 6px 0; }
        .murvc-emails-tab table.murvc-email-recent { max-width: 980px; }
        </style>';
    }

    /** The flash, drawn as the Setup tab draws its own. */
    private static function flash_html($flash) {
        if (!is_array($flash) || empty($flash['messages'])) {
            return '';
        }
        $out = '<div class="notice ' . (!empty($flash['ok']) ? 'notice-success' : 'notice-error') . ' murvc-setup-flash"><ul>';
        foreach ((array) $flash['messages'] as $message) {
            $out .= '<li>' . esc_html((string) $message) . '</li>';
        }
        $out .= '</ul></div>';
        if (!empty($flash['notes']) && is_array($flash['notes'])) {
            $out .= '<div class="notice notice-warning murvc-setup-flash"><ul>';
            foreach ($flash['notes'] as $note) {
                $out .= '<li>' . esc_html((string) $note) . '</li>';
            }
            $out .= '</ul></div>';
        }
        return $out;
    }

    /** One email's card: its own form (box=mail_KIND), the warnings, the built-in wording and the preview. */
    private static function card($key, $kind, array $event, array $s, $rev, $typed, array $preview) {
        $box = 'mail_' . $kind;
        $typed = is_array($typed) ? $typed : null;
        $pick = function ($part) use ($typed, $s) {
            return ($typed !== null && isset($typed[$part]) && is_string($typed[$part])) ? $typed[$part] : (string) $s[$part];
        };
        $on = $typed !== null ? (isset($typed['on']) && (string) $typed['on'] === '1') : !empty($s['on']);
        $subject = $pick('subject');
        $heading = $pick('heading');
        $body = $pick('body');
        $max = function ($name, $default) {
            return defined('TeamOversight_Program_Setup::' . $name) ? intval(constant('TeamOversight_Program_Setup::' . $name)) : $default;
        };
        $warnings = array_merge(
            TeamOversight_Email::check_text($subject, $event['placeholders'], array()),
            TeamOversight_Email::check_text($heading, $event['placeholders'], array()),
            TeamOversight_Email::check_text($body, $event['placeholders'], $event['blocks'])
        );
        $codes = function (array $list, $braces) {
            return implode(' ', array_map(function ($item) use ($braces) {
                return '<code>' . esc_html($braces ? '{' . $item . '}' : $item) . '</code>';
            }, $list));
        };
        $html = '<div class="murvc-setup-box murvc-email-card" id="' . esc_attr($box) . '">'
            . '<h2>' . esc_html($event['label']) . (!empty($s['customised']) ? ' <span class="murvc-email-custom">customised</span>' : '') . '</h2>'
            . '<p class="description">' . esc_html($event['when']) . '</p>';
        if (!empty($s['on']) && intval($s['since']) > 0) {
            $html .= '<p class="description">On since ' . esc_html(wp_date('j M Y, g:ia', intval($s['since']))) . '.</p>';
        }
        $html .= TeamOversight_Program_Setup::form_open($key, 'box', $box, $rev)
            . '<p><input type="hidden" name="on" value="0"><label><input type="checkbox" name="on" value="1"' . checked($on, true, false) . '> <strong>Send this email</strong></label></p>'
            . '<p><label>Subject<br><input type="text" name="subject" class="large-text" maxlength="' . $max('MAIL_SUBJECT_MAX', 150) . '" value="' . esc_attr($subject) . '"></label></p>'
            . '<p><label>Heading<br><input type="text" name="heading" class="large-text" maxlength="' . $max('MAIL_HEADING_MAX', 120) . '" value="' . esc_attr($heading) . '"></label></p>'
            . '<p><label>Message<br><textarea name="body" rows="12" class="large-text" maxlength="' . $max('MAIL_BODY_MAX', 4000) . '">' . esc_textarea($body) . '</textarea></label></p>'
            . '<p class="description">Fills in: ' . $codes($event['placeholders'], false) . '. On a line of their own: ' . $codes($event['blocks'], true) . '.'
            . ($kind === 'reminder' ? ' A note about turning reminders off, linked to the My calendar page, is added after the message.' : '') . '</p>';
        foreach ($warnings as $warning) {
            $html .= '<p class="murvc-email-warning">&#9888; ' . esc_html($warning) . '</p>';
        }
        $html .= TeamOversight_Email::wording_footer(array('subject', 'heading', 'body'), array($event['subject'], $event['heading'], $event['body']), !empty($s['customised']))
            . '<p><button type="submit" class="button button-primary">Save</button></p></form>';
        try {
            list($p_subject, $p_email) = self::render($key, $kind, get_current_user_id(), $preview);
            $html .= '<details class="murvc-email-preview"><summary>Preview</summary>'
                . '<p class="murvc-email-subject"><strong>Subject:</strong> ' . esc_html($p_subject) . '</p>'
                . TeamOversight_Email::preview_frame($p_email['html']) . '</details>';
        } catch (\Throwable $e) {
            $html .= '<p class="murvc-email-warning">The preview couldn\'t be drawn.</p>';
        }
        return $html . '</div>';
    }

    /**
     * The previews' and test sends' context per kind: the program's next
     * three sessions (a sample a week ahead when it has none); the cancel
     * email lists the other two.
     */
    private static function preview_context($key, $user_id) {
        $rows = self::next_sessions($key, 3);
        if (empty($rows)) {
            $date = wp_date('Y-m-d', time() + 7 * DAY_IN_SECONDS);
            $venue = (class_exists('TeamOversight_Program_Sessions') && method_exists('TeamOversight_Program_Sessions', 'default_venue')) ? TeamOversight_Program_Sessions::default_venue($key) : '';
            $rows = array(array('variation_id' => 0, 'product_id' => 0, 'date' => $date, 'start' => '17:00', 'end' => '19:00', 'venue' => (string) $venue, 'qty' => 1));
        }
        $first = $rows[0];
        $session = array('date' => $first['date'], 'start' => $first['start'], 'end' => $first['end'], 'venue' => $first['venue'], 'reason' => self::SAMPLE_REASON);
        // 2.2.0: Booking changed's sample changes: the first session moved a week on, and one cancelled a week before it.
        $tz = wp_timezone();
        $moved_from = (new DateTimeImmutable($first['date'] . ' 00:00:00', $tz))->modify('-7 days')->format('Y-m-d');
        $cancelled = (new DateTimeImmutable($first['date'] . ' 00:00:00', $tz))->modify('-14 days')->format('Y-m-d');
        $changes = array(
            array('kind' => 'swap', 'from_date' => $moved_from, 'from_slot' => $first['start'], 'to_date' => $first['date'], 'to_slot' => $first['start'], 'from_variation' => 0),
            array('kind' => 'cancel', 'from_date' => $cancelled, 'from_slot' => $first['start'], 'from_variation' => intval($first['variation_id'])),
        );
        return array(
            'booked' => array('rows' => $rows),
            'cancelled' => array('rows' => array_slice($rows, 1), 'session' => $session),
            'reminder' => array('rows' => $rows, 'session' => $session),
            'venue' => array('rows' => $rows, 'session' => $session),
            'changed' => array('rows' => $rows, 'changes' => $changes),
        );
    }

    /** The program's next sessions from today (dated current and prepared products; not cancelled, not in the Bin), as {sessions} rows. */
    private static function next_sessions($key, $limit) {
        if (!class_exists('TeamOversight_Program_Sessions')) {
            return array();
        }
        $today = current_time('Y-m-d');
        $rows = array();
        $seen = array();
        foreach (array('current', 'prepared') as $role) {
            $pid = intval(TeamOversight_Program_Sessions::target_product($key, $role));
            if ($pid <= 0 || isset($seen[$pid])) {
                continue;
            }
            $seen[$pid] = true;
            foreach (TeamOversight_Program_Sessions::children($pid) as $row) {
                if ($row['date'] === '' || $row['date'] < $today || $row['status'] === 'trash' || $row['state'] === 'cancelled') {
                    continue;
                }
                $context = self::session_context($key, $row);
                $rows[] = array('variation_id' => intval($row['id']), 'product_id' => $pid, 'date' => $context['date'], 'start' => $context['start'],
                    'end' => $context['end'], 'venue' => $context['venue'], 'qty' => 1);
            }
        }
        usort($rows, function ($a, $b) {
            $by = strcmp($a['date'] . ' ' . $a['start'], $b['date'] . ' ' . $b['start']);
            return $by !== 0 ? $by : ($a['variation_id'] - $b['variation_id']);
        });
        return array_slice($rows, 0, intval($limit));
    }

    /** Send me the test emails: its own form, to admin-post TEST_ACTION. */
    private static function test_box($key) {
        $user = wp_get_current_user();
        return '<div class="murvc-setup-box" id="test-emails"><h2>Test emails</h2>'
            . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::TEST_ACTION) . '">'
            . '<input type="hidden" name="key" value="' . esc_attr($key) . '">'
            . wp_nonce_field(self::TEST_NONCE_PREFIX . $key, '_wpnonce', true, false)
            . '<p class="description">Every email above goes to ' . esc_html($user ? (string) $user->user_email : 'you') . ' with [TEST] before the subject, in the saved wording, including any switched off. No copies go to extra addresses.</p>'
            . '<p><button type="submit" class="button">Send me the test emails</button></p></form></div>';
    }

    /** The last RECENT_MAX outbox rows of a program, newest first. */
    public static function recent($key, $limit = self::RECENT_MAX) {
        global $wpdb;
        if (!self::table_exists()) {
            return array();
        }
        return (array) $wpdb->get_results($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE program = %s ORDER BY id DESC LIMIT %d', (string) $key, max(1, intval($limit))));
    }

    /** Recent emails: when, which email, the session, the account (linked to Member Lookup), status and reason. */
    private static function recent_box($key) {
        $rows = self::recent($key);
        $events = self::get_events();
        $out = '<div class="murvc-setup-box" id="recent-emails"><h2>Recent emails</h2>';
        if (empty($rows)) {
            return $out . '<p class="murvc-setup-note">No emails yet.</p></div>';
        }
        $children = array();
        $out .= '<table class="widefat striped murvc-email-recent"><thead><tr><th>When</th><th>Email</th><th>Session</th><th>Account</th><th>Status</th><th>Reason</th></tr></thead><tbody>';
        foreach ($rows as $row) {
            $status = (string) $row->status;
            if ($status === 'sent') {
                $when = intval($row->sent_ts);
            } elseif ($status === 'queued') {
                $when = intval($row->due_ts);
            } else {
                $when = intval($row->claimed_ts) > 0 ? intval($row->claimed_ts) : intval($row->created_ts);
            }
            $label = isset($events[(string) $row->kind]) ? $events[(string) $row->kind]['label'] : (string) $row->kind;
            $session = '';
            if ((string) $row->kind === 'booked') {
                $session = 'Order #' . intval($row->order_id);
            } elseif ((string) $row->kind === 'changed') {
                $session = 'Order #' . intval($row->order_id) . ', change #' . intval($row->stamp);
            } elseif (intval($row->variation_id) > 0 && class_exists('TeamOversight_Program_Sessions')) {
                $pid = intval($row->product_id) > 0 ? intval($row->product_id) : intval(wp_get_post_parent_id(intval($row->variation_id)));
                if (!isset($children[$pid])) {
                    $children[$pid] = $pid > 0 ? TeamOversight_Program_Sessions::children($pid) : array();
                }
                $vid = intval($row->variation_id);
                if (isset($children[$pid][$vid])) {
                    $c = $children[$pid][$vid];
                    $session = TeamOversight_Program_Sessions::date_label($c['date']);
                    $time = self::time_words($c['slot'], TeamOversight_Program_Sessions::session_end($c));
                    if ($time !== '') {
                        $session .= ', ' . $time;
                    }
                } else {
                    $session = 'Session #' . $vid;
                }
            }
            $uid = intval($row->user_id);
            $user = $uid > 0 ? get_userdata($uid) : false;
            if ($user) {
                $name = esc_html(TeamOversight_Email::decode((string) $user->display_name));
                $account = class_exists('TeamOversight_Member_Lookup') && method_exists('TeamOversight_Member_Lookup', 'profile_url')
                    ? '<a href="' . esc_url(TeamOversight_Member_Lookup::profile_url($uid)) . '">' . $name . '</a>' : $name;
            } else {
                $account = esc_html('Account #' . $uid . ' (gone)');
            }
            $reason = (string) $row->reason;
            $reason_words = $reason === '' ? '' : (array_key_exists($reason, self::REASON_WORDS) ? self::REASON_WORDS[$reason] : $reason);
            if ($status === 'queued' && intval($row->tries) > 0) {
                $reason_words .= ($reason_words !== '' ? '; ' : '') . 'tried ' . intval($row->tries) . ' of ' . self::MAX_TRIES;
            }
            $out .= '<tr><td data-sort="' . esc_attr((string) $when) . '">' . esc_html($when > 0 ? wp_date('j M Y, g:ia', $when) : '') . '</td>'
                . '<td>' . esc_html($label) . '</td><td>' . esc_html($session) . '</td><td>' . $account . '</td>'
                . '<td>' . esc_html(array_key_exists($status, self::STATUS_WORDS) ? self::STATUS_WORDS[$status] : $status) . '</td>'
                . '<td>' . esc_html($reason_words) . '</td></tr>';
        }
        return $out . '</tbody></table></div>';
    }

    // ------------------------------------------------------------------
    // Send me the test emails
    // ------------------------------------------------------------------

    /**
     * The test send ($post unslashed; public for the tests): manage_options,
     * the signed-in user, the program's nonce. Every email goes to the
     * administrator's own address with "[TEST] " + the subject, in the
     * stored wording even when switched off, with no copies header, drawn
     * like the previews. Returns array(ok, messages, sent, failed, key).
     */
    public static function process_test(array $post, $user_id) {
        $user_id = intval($user_id);
        $key = isset($post['key']) && is_scalar($post['key']) ? sanitize_key((string) $post['key']) : '';
        $out = array('ok' => false, 'messages' => array(), 'sent' => 0, 'failed' => 0, 'key' => $key);
        if ($user_id <= 0 || $user_id !== get_current_user_id() || !user_can($user_id, 'manage_options')) {
            $out['messages'][] = 'Only the committee can send the test emails.';
            return $out;
        }
        $nonce = isset($post['_wpnonce']) && is_scalar($post['_wpnonce']) ? (string) $post['_wpnonce'] : '';
        if ($key === '' || !wp_verify_nonce($nonce, self::TEST_NONCE_PREFIX . $key)) {
            $out['messages'][] = 'This page has expired. Reload it and try again.';
            return $out;
        }
        if (!class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))) {
            $out['messages'][] = 'That program isn\'t set up.';
            return $out;
        }
        $user = get_userdata($user_id);
        if (!$user || !is_email((string) $user->user_email)) {
            $out['messages'][] = 'Your account has no email address to send to.';
            return $out;
        }
        $context = self::preview_context($key, $user_id);
        foreach (array_keys(self::get_events()) as $kind) {
            $sent = false;
            try {
                list($subject, $email) = self::render($key, $kind, $user_id, $context[$kind]);
                $sent = $subject !== '' && TeamOversight_Email::send($user->user_email, '[TEST] ' . $subject, $email, self::headers(false));
            } catch (\Throwable $e) {
                $sent = false;
            }
            if ($sent) {
                $out['sent']++;
            } else {
                $out['failed']++;
            }
        }
        $total = $out['sent'] + $out['failed'];
        if ($out['failed'] > 0) {
            $out['messages'][] = $out['failed'] . ' of the ' . $total . ' test emails didn\'t send. Check the site\'s email setup.';
        } else {
            $out['ok'] = true;
            $out['messages'][] = 'The ' . $total . ' test emails went to ' . $user->user_email . '.';
        }
        return $out;
    }

    /** admin-post murvc_program_email_test: manage_options, the nonce, process_test(), the Emails tab's flash, back to the tab. */
    public static function handle_test() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }
        $post = wp_unslash($_POST);
        $post = is_array($post) ? $post : array();
        $key = isset($post['key']) && is_scalar($post['key']) ? sanitize_key((string) $post['key']) : '';
        if ($key === '' || !class_exists('TeamOversight_Programs') || !is_array(TeamOversight_Programs::get_program($key))
            || !class_exists('TeamOversight_Program_Setup')) {
            wp_safe_redirect(admin_url('admin.php?page=club-programs-settings'));
            exit;
        }
        check_admin_referer(self::TEST_NONCE_PREFIX . $key);
        $result = self::process_test($post, get_current_user_id());
        set_transient(TeamOversight_Program_Setup::FLASH_PREFIX . get_current_user_id(), array(
            'key' => $key,
            'tab' => 'emails',
            'box' => 'test',
            'ok' => !empty($result['ok']),
            'messages' => $result['messages'],
            'notes' => array(),
            'links' => array(),
            'typed' => null,
        ), 300);
        wp_safe_redirect(TeamOversight_Program_Setup::return_url($key, 'emails') . '#test-emails');
        exit;
    }
}
