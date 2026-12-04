<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * A member's email follows their account (2.0.0, club request 3 Dec 2026;
 * design/email-change-2000.md section 1).
 *
 * Whenever an account's user_email changes, by any route (Member Lookup's
 * Change email, Ultimate Member's Account page, WooCommerce's Account
 * details, an administrator's wp-admin profile edit, WordPress's own
 * confirmation link, WP-CLI, the REST API), `profile_update` runs the
 * follow-through once: the old address is told (a club email showing only
 * the new address's first letter and domain), the club's stored copies of
 * the address are rewritten to the new one, rows with no account under the
 * old address are joined to the account when an administrator made the
 * change (Member Lookup, wp-admin, WP-CLI; on the member's own routes and
 * in the daily check they are flagged instead, because nothing there shows
 * the member owned that address), the billing email follows when it was
 * the old address, and one journal row and one activity-log line (never an
 * address) record it. The daily check (`sweep()`) finishes any change the
 * follow-through didn't see or couldn't finish.
 *
 * What it writes: the email copy (and, for a row with no account, the
 * account id) in every table of TeamOversight_Account_Merge::person_tables(),
 * team_attendance's email (and a legacy tick's person_key and user_id),
 * team_accreditations.user_id (never its email: Volleyball Victoria's copy),
 * the billing_email user meta, SEEN_META, its own journal and the log.
 * And the username (section 10, club decision 4 Dec 2026): an account
 * whose user_login is an email address gets the new email as its username
 * (with the nicename WordPress made from the old one, and a display name
 * that was the old username or old email), the account's sessions end
 * (this browser is signed in again when it is the member's own change),
 * never on a change of letter case only (see follow_username()).
 * The follow-through changes identity only: never an amount, date, role,
 * status or name (a display name that is an old address is an address),
 * never a re-price, never a team_assignment_changes row,
 * never a TeamOversight_Fee_Timeline writer. With the account merge it is
 * one of the two identity-only writers of 2027+ team places, and it takes
 * the merge's named lock, so the two never write one person's rows at once.
 *
 * What it leaves alone (history): team_mailout_recipients,
 * team_account_merges, team_activity_log, WooCommerce orders and their
 * _billing_email, team_accreditations.email, Square, Ultimate Member's
 * `submitted` meta.
 *
 * Public API (the Member Lookup tool, the CLI and the tests use these):
 *
 * - SEEN_META ('murvc_email_seen'), NOTICE_OPTION
 *   ('team_oversight_email_change_notice', missing = on), ACTION
 *   ('murvc_account_email_changed': do_action($user_id, $old, $new,
 *   $journal_id) after the lock is released), LOG_TYPE ('email_change').
 * - table(), table_sql(): the journal `{prefix}team_email_changes`.
 * - preview($user_id, $new_email): read only, writes nothing. Returns
 *     ok               bool, true when there is no refusal
 *     refusals         list of plain sentences (nothing can be saved)
 *     warnings         list of plain sentences (the save is still allowed)
 *     counts           plural table words => rows that would be rewritten
 *                      or joined to the account, e.g. 'team places' => 4
 *     adopt            number of rows with no account that would be joined
 *     billing          'update' / 'keep' / 'none'
 *     new_address_rows number of rows with no account already under the
 *                      new address (never joined)
 *     username_is_old  bool, the username is the current address
 *     username         'change' / 'keep' / 'none': whether the username
 *                      follows (section 10)
 *     username_note    when keep: long, chars, taken or illegal
 *     username_words   the sentence for the check panel (change) or the
 *                      warning (keep, also in warnings); '' for none.
 *                      For an administrator's own account (they stay
 *                      signed in here) the change sentence says so
 *     coupons          number of coupons limited to the current address
 *     typo             '' or the suggested domain (e.g. 'gmail.com')
 *   and, beside the spec's keys:
 *     refusals_html, warnings_html  the same sentences as escaped HTML, in
 *                      the same order, another account's name linked to its
 *                      Member Lookup page and "Duplicate accounts" to that page
 *     counts_by_table  table short name => rows (feed it to count_words())
 *     total            all rows that would change
 *     flags            list of flags (see below) the change would raise
 *     flag_words       the flags in plain words, same order
 *     billing_email    the stored billing email ('' when none)
 *     takes_mail       true / false / null (check_address()'s third value)
 *     case_only        bool, only the letter case differs
 *     current          the account's stored email
 *     new              the address checked (trimmed)
 * - change($user_id, $new_email, $actor_id, $args): the tool's save.
 *   $args: tell (bool, default true: tell the member at both addresses),
 *   reason (plain text, cut to 200 characters, administrators only see it),
 *   expected_current (REQUIRED: the email the page was drawn with; refused
 *   unless it equals the stored user_email exactly). Returns
 *     ok          bool
 *     message     a plain sentence for the page ("Email changed to ... N club
 *                 records updated.", or the refusal)
 *     journal_id  the journal row written (0 when the club records waited
 *                 for the daily check, or on a refusal)
 *     refusals    list of plain sentences
 *     journal     the journal row as history() formats it, or null
 *     busy        bool, the club records weren't updated yet (lock busy)
 *   It goes through wp_update_user(), so WordPress's own checks and the same
 *   follow-through run.
 * - history($user_id, $limit = 20): journal rows newest first, each
 *     id, user_id, old_email, new_email, case_only (bool), route,
 *     route_words, changed_by, who ('the member', 'the daily check',
 *     'WP-CLI', 'the site' or a display name), reason, summary (array),
 *     flags (list), flag_words (list), total, counts (table => rows),
 *     count_words ("4 team places and 1 invoice"), notice ('queued', 'sent',
 *     'failed', 'off', 'not_told', 'none'), backfill (bool), username
 *     ('changed', 'kept', 'none', 'failed'), username_note, old_username,
 *     username_only (bool, a row of align_usernames()), sessions
 *     ('kept_here', 'ended', 'none'), created_at.
 * - previous_address_matches($term, $limit = 26): user id => the earlier
 *   addresses (journal old_email, summary old_username) containing $term
 *   that the account no longer has (Member Lookup's search).
 * - check_address($email, $lookup = true): array(refusal or '', typo domain
 *   or '', takes mail true / false / null). $lookup false skips the DNS
 *   lookup (third value null).
 * - sweep($limit = 50), run_sweep(), backfill($dry_run = true,
 *   $only_user_ids = null), fill_seen_meta($only_user_ids = null),
 *   align_usernames($dry_run = true, $only_user_ids = null) (section 10.7),
 *   count_words($counts_by_table), flag_words($flag), route($user_id),
 *   route_from($facts) (the pure first-match rule route() applies),
 *   notice_on(), render_notice($kind, $user_id, $old, $new, $ts, $facts),
 *   send_notices(), restore_kept_billing($user_id), flush_cache().
 * - $test_sign_in_here: the tests' seam for the sessions step (see there).
 *
 * The journal summary's username keys (section 10.4): username (changed,
 * kept, none, failed), username_note, old_username, nicename 1 and
 * display_name 1 when they changed, sessions (kept_here, ended, none),
 * username_only 1 on align_usernames()'s rows.
 *
 * A flag is array(type, table, season, ids (at most 500), count, note):
 * two_invoices, season_left (a season's other rows with no account, left
 * with its flagged invoices so the season is never split),
 * attendance_clash, new_address_on_other_rows, old_address_taken,
 * old_address_rows_left (a member's own change: rows with no account under
 * the old address are listed, never joined), username_kept (note = long,
 * chars, taken, illegal or moved), failed (note = the step: select, adopt,
 * rewrite, billing, username). A failed step leaves SEEN_META as it was,
 * so the daily check runs the follow-through again.
 *
 * No address goes in a URL, the PHP error log (the follow-through's
 * queries run with $wpdb->suppress_errors()) or an activity-log message.
 */
class TeamOversight_Email_Change {

    const SEEN_META = 'murvc_email_seen';
    /**
     * The lower-cased old address of an administrator's change (an
     * ADOPT_ROUTES route) that didn't finish: it met a busy lock or a step
     * failed. The daily check then joins the rows with no account under that
     * address as the administrator's change would have. Deleted when
     * SEEN_META is written. Never copied by the account merge.
     */
    const ADOPT_PENDING_META = 'murvc_email_adopt_pending';
    const NOTICE_OPTION = 'team_oversight_email_change_notice';
    const LOG_TYPE = 'email_change';
    const ACTION = 'murvc_account_email_changed';

    /** Row ids kept per table in a journal row (the true count is kept beside them). */
    const ROWS_CAP = 500;
    const REASON_MAX = 200;
    const EMAIL_MAX = 100;

    /** Seconds the follow-through waits for the account merge's lock. */
    const LOCK_WAIT = 10;

    /** users.user_login is varchar(60); a nicename has at most 50 characters. */
    const LOGIN_MAX = 60;
    const NICENAME_MAX = 50;

    /**
     * Why a username was kept (section 10.1), as the end of a sentence:
     * flag_words() reads "Username not changed: ...", preview()'s warning
     * "Their username stays OLD: ...".
     */
    const USERNAME_KEPT_WORDS = array(
        'long' => 'the new email is too long for a username',
        'chars' => 'the new email has a character a username can\'t have',
        'taken' => 'the new email is already another account\'s username',
        'illegal' => 'the new email isn\'t allowed as a username',
        'moved' => 'the username or email changed while this ran',
    );

    const ROUTE_WORDS = array(
        'member_lookup' => 'Member Lookup (Change email)',
        'sweep' => 'the daily check',
        'cli' => 'WP-CLI',
        'rest' => 'the REST API',
        'um_account' => 'the member, on their Account page',
        'woocommerce_account' => 'the member, on My Account → Account details',
        'wp_admin' => 'an administrator, on the user\'s WordPress profile',
        'wp_admin_self' => 'the member, on their WordPress profile',
        'other' => 'another route',
    );

    /**
     * The routes on which an administrator made the change: only these join
     * rows with no account under the old address. A member's own change (and
     * the daily check, which can't tell how a change was made) lists them as
     * old_address_rows_left instead, because nothing there shows the member
     * ever owned that address.
     */
    const ADOPT_ROUTES = array('member_lookup', 'wp_admin', 'cli');

    /** Table => array(one, many): how a count of its rows reads. */
    const TABLE_WORDS = array(
        'team_assignments' => array('team place', 'team places'),
        'team_invoices' => array('invoice', 'invoices'),
        'trial_applications' => array('trial application', 'trial applications'),
        'team_fee_segments' => array('fee history row', 'fee history rows'),
        'team_assignment_changes' => array('fee timeline change', 'fee timeline changes'),
        'team_positions' => array('team position', 'team positions'),
        'team_offers' => array('offer', 'offers'),
        'team_attendance' => array('training attendance tick', 'training attendance ticks'),
        'team_accreditations' => array('coach accreditation', 'coach accreditations'),
    );

    /** Known misspellings => the domain meant (section 1.8). */
    const TYPO_DOMAINS = array(
        'gmial.com' => 'gmail.com',
        'gmai.com' => 'gmail.com',
        'gmal.com' => 'gmail.com',
        'gamil.com' => 'gmail.com',
        'gnail.com' => 'gmail.com',
        'gmail.co' => 'gmail.com',
        'gmail.con' => 'gmail.com',
        'gmail.cm' => 'gmail.com',
        'gmail.om' => 'gmail.com',
        'gmaill.com' => 'gmail.com',
        'hotmial.com' => 'hotmail.com',
        'hotmail.con' => 'hotmail.com',
        'hotnail.com' => 'hotmail.com',
        'outlook.con' => 'outlook.com',
        'outlok.com' => 'outlook.com',
        'yahoo.con' => 'yahoo.com',
        'yaho.com' => 'yahoo.com',
        'icloud.con' => 'icloud.com',
        'iclod.com' => 'icloud.com',
        'live.con' => 'live.com',
        'bigpond.con' => 'bigpond.com',
    );

    const COMMON_DOMAINS = array(
        'gmail.com', 'hotmail.com', 'outlook.com', 'yahoo.com', 'icloud.com', 'live.com', 'bigpond.com', 'me.com',
        'hotmail.com.au', 'outlook.com.au', 'yahoo.com.au', 'live.com.au', 'student.unimelb.edu.au', 'unimelb.edu.au',
    );

    /**
     * Real domains close to a common one, never suggested a fix: the
     * spec's six, and a few more real ones the distance rule would catch.
     */
    const REAL_SHORT_DOMAINS = array(
        'qq.com', 'me.com', 'mac.com', 'aol.com', 'gmx.com', 'ymail.com',
        'msn.com', 'mail.com', 'live.ca', 'live.co.uk', 'yahoo.ca', 'hotmail.ca', 'hotmail.co.uk', 'yahoo.co.uk',
    );

    private static $hooked = false;

    /** Set by change() around its wp_update_user() call. */
    private static $tool_route = '';
    private static $tool_tell = true;
    private static $tool_reason = '';
    private static $tool_actor = 0;

    /** Set by sweep() around each follow-through. */
    private static $sweep_route = false;

    /** The journal row the last follow-through wrote, for change(). */
    private static $last_journal_id = 0;
    private static $last_outcome = null;

    /** id|old|new => journal id: a second profile_update in one request does nothing. */
    private static $done = array();

    /** Notices waiting for shutdown. */
    private static $queue = array();
    private static $shutdown_added = false;

    /**
     * user id => a billing email chosen on purpose, kept through a change on
     * WooCommerce's Account details (restore_kept_billing()).
     */
    private static $wc_keep_billing = array();

    private static $table_cache = array();
    private static $column_cache = array();
    private static $dns_cache = array();

    /**
     * Tests only (they run under WP-CLI, where a rename never signs this
     * request in again). True lets the next follow-through's sessions step
     * take its "signed in on this request" branch although WP_CLI is
     * defined and headers may count as sent; the account must still be the
     * current user (wp_set_current_user()) and it is still never taken from
     * cron. A test stops the real cookies with the send_auth_cookies filter
     * and watches set_logged_in_cookie; that branch also puts the new
     * cookies in $_COOKIE (the test unsets them). Used once: the next
     * follow-through takes it and sets it back to false before anything
     * else, and flush_cache() clears it too. preview() reads it without
     * using it up (its username line for an administrator's own account).
     */
    public static $test_sign_in_here = false;

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Adds the hooks once per request (called from team_oversight_init()). */
    public static function register_hooks() {
        if (self::$hooked) {
            return;
        }
        self::$hooked = true;
        add_action('profile_update', array(__CLASS__, 'on_profile_update'), 20, 3);
        add_action('user_register', array(__CLASS__, 'on_user_register'), 20, 1);
        add_action('deleted_user', array(__CLASS__, 'on_deleted_user'), 10, 1);
        add_filter('send_email_change_email', array(__CLASS__, 'filter_core_notice'), 99, 1);
        $cron = class_exists('TeamOversight_Memberships') ? TeamOversight_Memberships::CRON_HOOK : 'team_oversight_membership_sync';
        add_action($cron, array(__CLASS__, 'run_sweep'), 30, 0);
        add_action('woocommerce_save_account_details_errors', array(__CLASS__, 'woocommerce_guard'), 10, 2);
        add_action('woocommerce_save_account_details', array(__CLASS__, 'restore_kept_billing'), 10, 1);
        add_filter('rest_pre_insert_user', array(__CLASS__, 'rest_guard'), 10, 2);
        add_filter('rest_request_before_callbacks', array(__CLASS__, 'rest_request_guard'), 10, 3);
    }

    /**
     * profile_update: run the follow-through when the email really changed
     * (exact compare). Nothing else runs before that compare, because
     * WooCommerce calls wp_update_user() on every checkout.
     */
    public static function on_profile_update($user_id, $old_user_data = null, $userdata = array()) {
        if (!($old_user_data instanceof WP_User)) {
            return;
        }
        $now = get_userdata((int) $user_id);
        if (!$now) {
            return;
        }
        // wp_insert_user() slashes the old email on the object it passes
        // ("to compare it later with slashed new user email"), so an
        // address with an apostrophe would otherwise read as changed on
        // every save (WooCommerce saves the account at every checkout).
        $old = wp_unslash((string) $old_user_data->user_email);
        $new = (string) $now->user_email;
        if ($old === $new) {
            return;
        }
        try {
            self::follow((int) $user_id, $old, $new, self::route($user_id));
        } catch (Throwable $e) {
            // Never stop the member's own save.
            self::log((int) $user_id, 'Account email changed; the club records step stopped (' . get_class($e) . '). The daily check will finish it.');
        }
    }

    /** user_register: a new account's seen address (the write carries it, so errors are suppressed). */
    public static function on_user_register($user_id) {
        global $wpdb;
        $suppress = $wpdb->suppress_errors(true);
        try {
            $user = get_userdata((int) $user_id);
            if ($user) {
                update_user_meta((int) $user_id, self::SEEN_META, strtolower((string) $user->user_email));
            }
        } catch (Throwable $e) {
            return; // the daily check fills it
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    /**
     * deleted_user: the account's journal rows go (they hold its old
     * addresses). Not during a merge: the merge re-points them to the kept
     * account before it deletes, and its undo needs them back.
     */
    public static function on_deleted_user($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !self::table_ready()) {
            return;
        }
        if (class_exists('TeamOversight_Account_Merge') && get_transient(TeamOversight_Account_Merge::BLOCK_TRANSIENT . $user_id)) {
            return;
        }
        $wpdb->delete(self::table(), array('user_id' => $user_id), array('%d'));
    }

    /**
     * WordPress's own plain "email changed" notice (it shows the new address
     * in full) never goes while ours is on (ours replaces it on every route),
     * and never from Member Lookup's tool, whose own notices and check panel
     * decide what is sent: with the tick on Account Emails off, or Tell the
     * member unticked, nothing goes to the old address. On the other routes,
     * with the tick off, it is left to WordPress.
     */
    public static function filter_core_notice($send) {
        if (self::notice_on()) {
            return false;
        }
        if (self::$tool_route === 'member_lookup') {
            return false;
        }
        return $send;
    }

    /** Whether the notice to the old address is on (missing = on). */
    public static function notice_on() {
        return (string) get_option(self::NOTICE_OPTION, '1') !== '0';
    }

    /**
     * How the change was made, first match wins (section 1.2): one of the
     * ROUTE_WORDS keys.
     */
    public static function route($user_id = 0) {
        if (self::$tool_route !== '') {
            return self::$tool_route;
        }
        if (self::$sweep_route) {
            return 'sweep';
        }
        return self::route_from(array(
            'cli' => defined('WP_CLI') && WP_CLI,
            'rest' => defined('REST_REQUEST') && REST_REQUEST,
            'um' => did_action('um_account_pre_update_profile') > 0,
            'wc' => did_action('woocommerce_save_account_details_errors') > 0,
            'admin' => is_admin(),
            'me' => get_current_user_id(),
            'user_id' => (int) $user_id,
        ));
    }

    /**
     * route()'s first-match rule after the tool and the daily check, as a
     * pure function of the request's facts (so the tests can reach every
     * branch outside WP-CLI): cli, rest, um (Ultimate Member's Account page
     * ran), wc (WooCommerce's Account details ran), admin (is_admin()), me
     * (the signed-in account id), user_id (the account changed). Missing
     * facts read as false / 0.
     */
    public static function route_from(array $f) {
        if (!empty($f['cli'])) {
            return 'cli';
        }
        if (!empty($f['rest'])) {
            return 'rest';
        }
        if (!empty($f['um'])) {
            return 'um_account';
        }
        if (!empty($f['wc'])) {
            return 'woocommerce_account';
        }
        if (!empty($f['admin'])) {
            $me = isset($f['me']) ? (int) $f['me'] : 0;
            $user_id = isset($f['user_id']) ? (int) $f['user_id'] : 0;
            return ($me > 0 && $me === $user_id) ? 'wp_admin_self' : 'wp_admin';
        }
        return 'other';
    }

    public static function route_words($route) {
        $words = self::ROUTE_WORDS;
        return isset($words[$route]) ? $words[$route] : $words['other'];
    }

    // ------------------------------------------------------------------
    // The follow-through
    // ------------------------------------------------------------------

    /**
     * Steps 1 to 11 of section 1.3 for one change. Returns the journal id
     * (0 when the lock wasn't granted, nothing was left to do, or no journal
     * could be written). Inside the lock the stored email and seen address
     * are read again: the rows follow the address the account holds now
     * (summary `superseded` when that isn't $new), the daily check starts
     * from the seen address as it is now and does nothing when another run
     * already finished it (last_outcome `skipped`), and SEEN_META is left as
     * it is while an earlier change is unfinished (summary `earlier_pending`).
     * Section 10: after the billing step the username follows
     * (follow_username(), inside the lock); after the lock is released and
     * before the action, a renamed account's sessions end or this browser is
     * signed in again (end_sessions()).
     */
    private static function follow($user_id, $old, $new, $route) {
        global $wpdb;
        // The tests' seam is used by one follow-through at most.
        $test_here = (bool) self::$test_sign_in_here;
        self::$test_sign_in_here = false;
        $user_id = (int) $user_id;
        $old = (string) $old;
        $new = (string) $new;
        $new_asked = $new;
        $key = $user_id . '|' . $old . '|' . $new;
        if (isset(self::$done[$key])) {
            return self::$done[$key];
        }
        self::$done[$key] = 0;
        self::$last_journal_id = 0;
        self::$last_outcome = array('journal_id' => 0, 'busy' => false, 'failed' => false, 'skipped' => false, 'total' => 0, 'flags' => 0, 'username' => 'none', 'sessions' => 'none');

        $case_only = strcasecmp($old, $new) === 0;
        $tool = $route === 'member_lookup';
        $tell = $tool ? (bool) self::$tool_tell : true;

        // Step 1: the notices are queued before any club write, so a failed
        // write never leaves the old address untold. Sent at shutdown.
        $notice = 'none';
        $new_notice = 'none';
        $queued = array();
        try {
            // Not when the email was blanked (there is no new address to
            // point to; the change that sets one tells them).
            if (!$case_only && $route !== 'sweep' && is_email($old) && is_email($new)) {
                if (!$tell) {
                    $notice = 'not_told';
                } elseif ($route === 'cli' && has_filter('send_email_change_email', '__return_false') !== false) {
                    // wp user update --skip-email: the operator asked for no email.
                    $notice = 'not_told';
                } elseif (!self::notice_on()) {
                    $notice = 'off';
                } else {
                    $queued[] = self::queue_notice('old', $user_id, $old, $new);
                    $notice = 'queued';
                }
            }
            if ($tool && !$case_only) {
                if ($tell && is_email($new)) {
                    $queued[] = self::queue_notice('new', $user_id, $old, $new);
                    $new_notice = 'queued';
                } else {
                    $new_notice = 'not_told';
                }
            }
        } catch (Throwable $e) {
            $notice = 'failed';
        }

        // WooCommerce's Account details sets the billing email to the new
        // account email straight after this save, whatever it was. A billing
        // email chosen on purpose (not blank, not the old or the new address)
        // is noted here and put back by restore_kept_billing() once
        // WooCommerce has saved, so step 6's rule holds on that route too.
        if ($route === 'woocommerce_account') {
            try {
                $kept = (string) get_user_meta($user_id, 'billing_email', true);
                if ($kept !== '' && strcasecmp($kept, $old) !== 0 && strcasecmp($kept, $new) !== 0) {
                    self::$wc_keep_billing[$user_id] = $kept;
                }
            } catch (Throwable $e) {
                unset(self::$wc_keep_billing[$user_id]);
            }
        }

        // Step 2: the account merge's lock. Every query from here carries an
        // address, so a failing one must not reach the PHP error log.
        $suppress = $wpdb->suppress_errors(true);
        $lock = self::lock_name();
        $granted = false;
        try {
            $granted = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) === '1';
        } catch (Throwable $e) {
            $granted = false;
        }
        if (!$granted) {
            // Seen meta untouched, so the daily check retries; an
            // administrator's change also leaves the adopt marker, so the
            // check joins its rows with no account as this run would have.
            if (!$case_only && in_array($route, self::ADOPT_ROUTES, true)) {
                try {
                    update_user_meta($user_id, self::ADOPT_PENDING_META, strtolower($old));
                } catch (Throwable $e) {
                    // The check then only lists those rows.
                }
            }
            $wpdb->suppress_errors($suppress);
            self::log($user_id, 'Account email changed; club records not updated yet (another merge or email change was running). The daily check will finish it.');
            self::$last_outcome['busy'] = true;
            return 0;
        }

        $journal_id = 0;
        $flags = array();
        $written = self::empty_written();
        $billing = 'none';
        $uname = self::username_none();
        $here = false;
        try {
            // The account as the database holds it now, read inside the lock.
            // A run that waited (the daily check read its list before an
            // administrator's change, or two changes came close together)
            // follows through to the address the account holds now, never
            // back to a superseded one. The notices queued above keep the
            // change that was really made.
            clean_user_cache($user_id);
            $stored = self::stored_email($user_id);
            $seen_now = self::stored_seen($user_id);
            $skip = '';
            if ($stored === '') {
                $exists = (int) $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $user_id)) > 0;
                $skip = $exists ? 'blank' : 'gone';
            } elseif ($route === 'sweep' && $seen_now !== '' && strtolower($seen_now) === strtolower($stored)) {
                $skip = 'done'; // another follow-through finished it meanwhile
            } else {
                if ($route === 'sweep' && $seen_now !== '') {
                    $old = $seen_now;
                }
                if ($stored !== $new) {
                    $new = $stored;
                }
                if ($old === $new) {
                    $skip = 'done';
                }
            }
            if ($skip !== '') {
                if ($skip === 'gone') {
                    self::log($user_id, 'Account email changed, but the account was gone before its club records could be updated.');
                } elseif ($skip === 'blank' && $route !== 'sweep') {
                    // Seen meta stays, so the change that sets an address
                    // follows through from the one before the blank.
                    self::log($user_id, 'Account email was cleared; club records keep their address until a new one is set.');
                }
                self::$last_outcome['skipped'] = true;
                return 0;
            }
            $superseded = $new !== $new_asked;
            $case_only = strcasecmp($old, $new) === 0;
            // Rows with no account under the old address are joined only on
            // an administrator's change; a member's own change (and the daily
            // check) lists them as old_address_rows_left.
            $adopt = !$case_only && in_array($route, self::ADOPT_ROUTES, true);
            // The daily check finishing an administrator's change that met a
            // busy lock or a failed step joins them as that change would have
            // (the marker names the address it was leaving).
            $pending = '';
            if ($route === 'sweep' && !$case_only) {
                $pending = self::stored_meta($user_id, self::ADOPT_PENDING_META);
                if ($pending !== '' && $pending === strtolower($old)) {
                    $adopt = true;
                }
            }
            $leave = !$case_only && !$adopt;
            // An earlier change is still unfinished when the seen address is
            // neither this change's old address nor its new one (it met a busy
            // lock, a step failed, or it was made outside WordPress, and then
            // a second change came before the daily check).
            $seen_ok = $route === 'sweep' || $seen_now === '' || strcasecmp($seen_now, $old) === 0 || strcasecmp($seen_now, $new) === 0;

            // Steps 3, 4 and 7: the rows (adopt and step 7 skipped for a
            // change of letter case only: those rows already read as this
            // account's).
            $sel = null;
            try {
                $sel = self::select_rows($user_id, $old, $new, $adopt, !$case_only, $leave);
            } catch (Throwable $e) {
                $flags[] = self::flag('failed', '', '', array(), 0, 'select');
            }
            if ($sel !== null) {
                $flags = array_merge($flags, $sel['flags']);
                try {
                    $written = self::write_rows($user_id, $old, $new, $sel, $flags);
                } catch (Throwable $e) {
                    $flags[] = self::flag('failed', '', '', array(), 0, 'rewrite');
                }
            }

            // Step 5: history is left alone: team_mailout_recipients,
            // team_account_merges, team_activity_log, WooCommerce orders and
            // their _billing_email, team_accreditations.email (Volleyball
            // Victoria's copy), Square, Ultimate Member's `submitted` meta.

            // Step 6: the billing email, only when it was blank or the old address.
            try {
                $billing = self::follow_billing($user_id, $old, $new);
            } catch (Throwable $e) {
                $flags[] = self::flag('failed', '', '', array(), 0, 'billing');
            }

            // Step 6b (section 10): an email-shaped username becomes the
            // address the account holds now (read fresh inside
            // follow_username()). Never for a change of letter case only:
            // logins compare without case. A database error is a failed
            // step (the daily check runs it again); a username kept for a
            // reason is a flag and the change still goes through.
            if (!$case_only) {
                try {
                    $uname = self::follow_username($user_id, $old);
                } catch (Throwable $e) {
                    $uname = self::username_none();
                    $uname['username'] = 'failed';
                }
                if ($uname['username'] === 'failed') {
                    $flags[] = self::flag('failed', '', '', array(), 0, 'username');
                } elseif ($uname['username'] === 'kept') {
                    $flags[] = self::flag('username_kept', '', '', array(), 0, $uname['note']);
                }
            }
            // Every login cookie carries the username: decided here (so the
            // journal says it), done after the lock is released.
            $here = $uname['username'] === 'changed' && self::signed_in_here($user_id, $test_here);

            // Step 8: request caches that may hold the old rows.
            self::flush_club_caches();

            $failed = false;
            foreach ($flags as $f) {
                if ($f['type'] === 'failed') {
                    $failed = true;
                }
            }

            // Step 9: the journal row and the log line (no address).
            try {
                $journal_id = self::write_journal(array(
                    'user_id' => $user_id,
                    'old_email' => $old,
                    'new_email' => $new,
                    'case_only' => $case_only,
                    'route' => $route,
                    'changed_by' => $tool ? (int) self::$tool_actor : get_current_user_id(),
                    'reason' => $tool ? self::$tool_reason : '',
                    'summary' => array(
                        'counts' => $written['counts'],
                        'adopted' => $written['adopted'],
                        'rewritten' => $written['rewritten'],
                        'total' => $written['total'],
                        'billing' => $billing,
                        'notice' => $notice,
                        'new_notice' => $new_notice,
                        'rows' => $written['rows'],
                    ) + self::username_summary($uname, $here ? 'kept_here' : 'ended')
                        + ($superseded ? array('superseded' => 1) : array()) + ($seen_ok ? array() : array('earlier_pending' => 1)),
                    'flags' => $flags,
                ));
                if ($journal_id < 0) {
                    $failed = true;
                    $journal_id = 0;
                }
            } catch (Throwable $e) {
                $failed = true;
            }
            self::log($user_id, self::log_message($route, $written['total'], count($flags), $uname['username'] === 'changed'));

            // Step 10: the address handled, unless a step failed (the daily
            // check then runs the follow-through again), or an earlier change
            // is still unfinished: the seen address then stays, so the daily
            // check follows through from it and handles that address too.
            if (!$failed && $seen_ok) {
                try {
                    update_user_meta($user_id, self::SEEN_META, strtolower($new));
                } catch (Throwable $e) {
                    $failed = true;
                }
                if (!$failed && $pending !== '') {
                    try {
                        delete_user_meta($user_id, self::ADOPT_PENDING_META);
                    } catch (Throwable $e) {
                        // A stale marker only matters while its address is the seen one.
                    }
                } elseif (!$failed && $route !== 'sweep' && metadata_exists('user', $user_id, self::ADOPT_PENDING_META)) {
                    try {
                        delete_user_meta($user_id, self::ADOPT_PENDING_META);
                    } catch (Throwable $e) {
                        // As above.
                    }
                }
            }
            // An administrator's change that failed part way: the daily check
            // runs it again and joins its rows with no account as it would have.
            if ($failed && $adopt && $seen_ok) {
                try {
                    update_user_meta($user_id, self::ADOPT_PENDING_META, strtolower($old));
                } catch (Throwable $e) {
                    // The check then only lists those rows.
                }
            }
            self::$last_outcome['failed'] = $failed;
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $wpdb->suppress_errors($suppress);
        }

        // Section 10.3: a renamed account's login cookies no longer match
        // it. This browser is signed in again when the account is the one
        // signed in on this request; otherwise every session ends. The
        // journal already says what was planned; a different outcome is
        // written over it.
        $sessions = 'none';
        if ($uname['username'] === 'changed') {
            $sessions = self::end_sessions($user_id, $here);
            $planned = $here ? 'kept_here' : 'ended';
            if ($journal_id > 0 && $sessions !== $planned) {
                try {
                    self::set_summary_value($journal_id, 'sessions', $sessions);
                } catch (Throwable $e) {
                    // The journal keeps the planned value.
                }
            }
        }

        foreach ($queued as $k) {
            if (isset(self::$queue[$k])) {
                self::$queue[$k]['journal_id'] = $journal_id;
                // The new-address notice says "signed out" only when it is true.
                self::$queue[$k]['signed_out'] = $sessions === 'ended';
            }
        }
        self::$done[$key] = $journal_id;
        self::$last_journal_id = $journal_id;
        self::$last_outcome['journal_id'] = $journal_id;
        self::$last_outcome['total'] = $written['total'];
        self::$last_outcome['flags'] = count($flags);
        self::$last_outcome['username'] = $uname['username'];
        self::$last_outcome['sessions'] = $sessions;

        // Step 11: tell other code (the Social League listens from 0.28.0).
        try {
            do_action(self::ACTION, $user_id, $old, $new, $journal_id);
        } catch (Throwable $e) {
            self::log($user_id, 'Account email changed, but other code listening for the change stopped (' . get_class($e) . ').');
        }
        return $journal_id;
    }

    /**
     * The rows a change touches, shared by the follow-through (which writes
     * them), preview() and backfill() (which count them). $from is the
     * address rows with no account are matched by ('' = none), $new the
     * address the account's copies must carry. $adopt joins the rows with
     * no account under $from (an administrator's change, preview(),
     * backfill()); $leave (a member's own change, the daily check) only
     * lists them, as old_address_rows_left. Returns
     *   rewrite   table => id => the email the row carries now (step 4)
     *   adopt     table => id => the row's season as a string ('' for a
     *             table with no season column; true for attendance and
     *             accreditations) (step 3)
     *   new_rows  table => rows with no account already under $new (step 7)
     *   flags     the flags (two_invoices, season_left, attendance_clash,
     *             old_address_taken, old_address_rows_left,
     *             new_address_on_other_rows)
     */
    private static function select_rows($user_id, $from, $new, $adopt, $new_rows, $leave = false) {
        global $wpdb;
        $user_id = (int) $user_id;
        $from = (string) $from;
        $new = (string) $new;
        $adopt = $adopt && $from !== '';
        $leave = !$adopt && $leave && $from !== '';
        $look = $adopt || $leave;
        $new_rows = $new_rows && $new !== '' && strcasecmp($from, $new) !== 0;
        $sel = array('rewrite' => array(), 'adopt' => array(), 'new_rows' => array(), 'flags' => array());
        $tables = self::person_tables();

        // Anything at all with no account under the old address stays put
        // when that address is now another account's.
        $taken = 0;
        if ($look) {
            $taken = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE user_email = %s AND ID <> %d ORDER BY ID LIMIT 1",
                $from, $user_id
            ));
        }

        // One invoice per person per season, decided before the loop (team
        // places come before invoices in person_tables()). A season whose
        // legacy invoices are flagged (the account already holds an invoice
        // for it, or it has two legacy invoices) keeps ALL its rows with no
        // account under the old address, so the season is never split
        // between the account and the address: a re-price would otherwise
        // make a second invoice and leave what was paid on the legacy one.
        $flagged_seasons = array();
        if ($adopt && !$taken && isset($tables['team_invoices'])) {
            $icols = $tables['team_invoices'];
            $iu = isset($icols[0]) && $icols[0] !== '' ? (string) $icols[0] : 'user_id';
            $ie = isset($icols[1]) ? (string) $icols[1] : '';
            $is = isset($icols[3]) ? (string) $icols[3] : '';
            $inv = $wpdb->prefix . 'team_invoices';
            if ($ie !== '' && $is !== '' && self::table_exists($inv)) {
                $held = array();
                foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT DISTINCT `$is` FROM `$inv` WHERE `$iu` = %d", $user_id)) as $s) {
                    $held[(string) $s] = true;
                }
                $per_season = array();
                foreach ((array) $wpdb->get_col($wpdb->prepare("SELECT `$is` FROM `$inv` WHERE (`$iu` IS NULL OR `$iu` = 0) AND `$ie` = %s", $from)) as $s) {
                    $s = (string) $s;
                    $per_season[$s] = (isset($per_season[$s]) ? $per_season[$s] : 0) + 1;
                }
                foreach ($per_season as $s => $n) {
                    if (isset($held[(string) $s]) || $n > 1) {
                        $flagged_seasons[(string) $s] = true;
                    }
                }
            }
        }

        foreach ($tables as $short => $cols) {
            $table = $wpdb->prefix . $short;
            $ucol = isset($cols[0]) && $cols[0] !== '' ? (string) $cols[0] : 'user_id';
            $ecol = isset($cols[1]) ? (string) $cols[1] : '';
            $scol = isset($cols[3]) ? (string) $cols[3] : '';
            if ($ecol === '' || !self::table_exists($table)) {
                continue;
            }

            // Step 4: the account's copies (binary compare, so a change of
            // letter case rewrites too).
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, `$ecol` AS email FROM `$table` WHERE `$ucol` = %d AND CAST(`$ecol` AS BINARY) <> CAST(%s AS BINARY) ORDER BY id",
                $user_id, $new
            ), ARRAY_A);
            foreach ((array) $rows as $r) {
                $sel['rewrite'][$short][(int) $r['id']] = (string) $r['email'];
            }

            // Step 3: rows with no account under the old address.
            if ($look) {
                $season_sql = $scol !== '' ? "`$scol`" : "''";
                $legacy = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, $season_sql AS season FROM `$table` WHERE (`$ucol` IS NULL OR `$ucol` = 0) AND `$ecol` = %s ORDER BY id",
                    $from
                ), ARRAY_A);
                if (!empty($legacy)) {
                    $ids = array_map('intval', wp_list_pluck($legacy, 'id'));
                    if ($taken) {
                        $sel['flags'][] = self::flag('old_address_taken', $short, '', $ids, count($ids));
                    } elseif (!$adopt) {
                        $sel['flags'][] = self::flag('old_address_rows_left', $short, '', $ids, count($ids));
                    } else {
                        $by_season = array();
                        foreach ($legacy as $r) {
                            $by_season[(string) $r['season']][] = (int) $r['id'];
                        }
                        foreach ($by_season as $season => $season_ids) {
                            $season = (string) $season;
                            if ($scol !== '' && isset($flagged_seasons[$season])) {
                                // The season's invoices are flagged: its
                                // invoices (two_invoices) and every other row
                                // of it (season_left) stay with the address.
                                $type = $short === 'team_invoices' ? 'two_invoices' : 'season_left';
                                $sel['flags'][] = self::flag($type, $short, $season, $season_ids, count($season_ids));
                            } else {
                                foreach ($season_ids as $id) {
                                    $sel['adopt'][$short][$id] = $season;
                                }
                            }
                        }
                    }
                }
            }

            // Step 7: rows with no account already under the new address
            // (a parent's address on another child's place): never joined.
            if ($new_rows) {
                $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                    "SELECT id FROM `$table` WHERE (`$ucol` IS NULL OR `$ucol` = 0) AND `$ecol` = %s ORDER BY id",
                    $new
                )));
                if (!empty($ids)) {
                    $sel['new_rows'][$short] = count($ids);
                    $sel['flags'][] = self::flag('new_address_on_other_rows', $short, '', $ids, count($ids));
                }
            }
        }

        // Training attendance (not a person table: person_key is 'u<id>', or
        // the lower-cased email for a tick with no account).
        $att = $wpdb->prefix . 'team_attendance';
        if (self::table_exists($att)) {
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT id, email FROM `$att` WHERE user_id = %d AND CAST(email AS BINARY) <> CAST(%s AS BINARY) ORDER BY id",
                $user_id, $new
            ), ARRAY_A);
            foreach ((array) $rows as $r) {
                $sel['rewrite']['team_attendance'][(int) $r['id']] = (string) $r['email'];
            }
            if ($look) {
                $legacy = $wpdb->get_results($wpdb->prepare(
                    "SELECT id, team, session_date FROM `$att` WHERE (user_id IS NULL OR user_id = 0) AND person_key = %s ORDER BY id",
                    strtolower($from)
                ), ARRAY_A);
                if (!empty($legacy)) {
                    $ids = array_map('intval', wp_list_pluck($legacy, 'id'));
                    if ($taken) {
                        $sel['flags'][] = self::flag('old_address_taken', 'team_attendance', '', $ids, count($ids));
                    } elseif (!$adopt) {
                        $sel['flags'][] = self::flag('old_address_rows_left', 'team_attendance', '', $ids, count($ids));
                    } else {
                        $have = array();
                        $mine = $wpdb->get_results($wpdb->prepare(
                            "SELECT team, session_date FROM `$att` WHERE person_key = %s",
                            'u' . $user_id
                        ), ARRAY_A);
                        foreach ((array) $mine as $m) {
                            $have[strtolower((string) $m['team']) . '|' . (string) $m['session_date']] = true;
                        }
                        $clash = array();
                        foreach ($legacy as $r) {
                            if (isset($have[strtolower((string) $r['team']) . '|' . (string) $r['session_date']])) {
                                $clash[] = (int) $r['id'];
                            } else {
                                $sel['adopt']['team_attendance'][(int) $r['id']] = true;
                            }
                        }
                        if (!empty($clash)) {
                            $sel['flags'][] = self::flag('attendance_clash', 'team_attendance', '', $clash, count($clash));
                        }
                    }
                }
            }
        }

        // Coach accreditations: the account id only (section 3); the email
        // stays Volleyball Victoria's copy.
        $acc = $wpdb->prefix . 'team_accreditations';
        if ($look && self::table_exists($acc) && self::has_column($acc, 'user_id')) {
            $ids = array_map('intval', (array) $wpdb->get_col($wpdb->prepare(
                "SELECT id FROM `$acc` WHERE (user_id IS NULL OR user_id = 0) AND email = %s ORDER BY id",
                $from
            )));
            if (!empty($ids)) {
                if ($taken) {
                    $sel['flags'][] = self::flag('old_address_taken', 'team_accreditations', '', $ids, count($ids));
                } elseif (!$adopt) {
                    $sel['flags'][] = self::flag('old_address_rows_left', 'team_accreditations', '', $ids, count($ids));
                } else {
                    foreach ($ids as $id) {
                        $sel['adopt']['team_accreditations'][$id] = true;
                    }
                }
            }
        }

        return $sel;
    }

    /**
     * Steps 3 and 4: the compare-and-set writes, one UPDATE per row id, so
     * every write is idempotent and a row someone changed meanwhile is left
     * alone. Adds a flag for a tick that clashes on the way, for a legacy
     * invoice stopped because the account gained an invoice for its season
     * meanwhile (two_invoices, with that season's other rows as
     * season_left), and for a table whose writes failed. Returns counts
     * (table => rows written),
     * rows (table => ids, at most ROWS_CAP), adopted, rewritten, total.
     */
    private static function write_rows($user_id, $from, $new, $sel, &$flags) {
        global $wpdb;
        $user_id = (int) $user_id;
        $out = self::empty_written();
        $tables = self::person_tables();

        // Invoices first. A legacy invoice is joined only while the account
        // still holds no invoice for its season, checked in the UPDATE itself
        // (an invoice can be made for the account between select_rows() and
        // here: the fee engine doesn't take this lock). A season stopped that
        // way keeps its other rows with no account too, as select_rows()
        // does for a season it flags.
        $adopt = $sel['adopt'];
        if (isset($adopt['team_invoices'])) {
            $adopt = array('team_invoices' => $adopt['team_invoices']) + $adopt;
        }
        $blocked = array();
        $joined = array();
        $left = array();

        foreach ($adopt as $short => $ids) {
            $table = $wpdb->prefix . $short;
            $failed_ids = array();
            $clash = array();
            $stopped = array();
            try {
                foreach ($ids as $id => $season) {
                    $id = (int) $id;
                    $season = is_string($season) ? $season : '';
                    if ($short === 'team_attendance') {
                        $n = $wpdb->query($wpdb->prepare(
                            "UPDATE `$table` SET person_key = %s, user_id = %d, email = %s WHERE id = %d AND (user_id IS NULL OR user_id = 0) AND person_key = %s",
                            'u' . $user_id, $user_id, $new, $id, strtolower($from)
                        ));
                        if ($n === false) {
                            // The unique key (person_key, team, session_date):
                            // a tick for the same session arrived meanwhile.
                            if (stripos((string) $wpdb->last_error, 'Duplicate') !== false) {
                                $clash[] = $id;
                            } else {
                                $failed_ids[] = $id;
                            }
                            continue;
                        }
                    } elseif ($short === 'team_accreditations') {
                        $n = $wpdb->query($wpdb->prepare(
                            "UPDATE `$table` SET user_id = %d WHERE id = %d AND (user_id IS NULL OR user_id = 0) AND email = %s",
                            $user_id, $id, $from
                        ));
                    } else {
                        if (!isset($tables[$short])) {
                            continue;
                        }
                        $ucol = $tables[$short][0];
                        $ecol = $tables[$short][1];
                        $scol = isset($tables[$short][3]) ? (string) $tables[$short][3] : '';
                        if ($scol !== '' && $short !== 'team_invoices' && isset($blocked[$season])) {
                            $left[$short][$season][] = $id;
                            continue;
                        }
                        if ($short === 'team_invoices' && $scol !== '') {
                            // The derived table with a LIMIT is built first,
                            // so MySQL allows reading the table it updates.
                            $n = $wpdb->query($wpdb->prepare(
                                "UPDATE `$table` SET `$ucol` = %d, `$ecol` = %s WHERE id = %d AND (`$ucol` IS NULL OR `$ucol` = 0) AND `$ecol` = %s"
                                . " AND NOT EXISTS (SELECT 1 FROM (SELECT id FROM `$table` WHERE `$ucol` = %d AND `$scol` = %s LIMIT 1) held)",
                                $user_id, $new, $id, $from, $user_id, $season
                            ));
                            if ($n === 0) {
                                $still = (int) $wpdb->get_var($wpdb->prepare(
                                    "SELECT COUNT(*) FROM `$table` WHERE id = %d AND (`$ucol` IS NULL OR `$ucol` = 0) AND `$ecol` = %s",
                                    $id, $from
                                ));
                                if ($still > 0) {
                                    $stopped[$season][] = $id;
                                    $blocked[$season] = true;
                                }
                                continue;
                            }
                        } else {
                            $n = $wpdb->query($wpdb->prepare(
                                "UPDATE `$table` SET `$ucol` = %d, `$ecol` = %s WHERE id = %d AND (`$ucol` IS NULL OR `$ucol` = 0) AND `$ecol` = %s",
                                $user_id, $new, $id, $from
                            ));
                        }
                    }
                    if ($n === false) {
                        $failed_ids[] = $id;
                        // A legacy invoice that couldn't be joined stops its
                        // season like one that was stopped: its other rows
                        // stay with it, never split from it.
                        if ($short === 'team_invoices') {
                            $blocked[$season] = true;
                        }
                    } elseif ($n > 0) {
                        self::count_written($out, $short, $id, 'adopted');
                        if ($short === 'team_invoices') {
                            $joined[$season] = true;
                        }
                    }
                }
            } catch (Throwable $e) {
                if ($short === 'team_invoices') {
                    // Every season whose invoice wasn't joined before the throw.
                    foreach ($ids as $sid => $s) {
                        $s = is_string($s) ? $s : '';
                        if (!isset($joined[$s])) {
                            $blocked[$s] = true;
                        }
                    }
                }
                $flags[] = self::flag('failed', $short, '', $failed_ids, count($failed_ids), 'adopt');
                continue;
            }
            foreach ($stopped as $season => $season_ids) {
                $flags[] = self::flag('two_invoices', $short, (string) $season, $season_ids, count($season_ids));
            }
            if (!empty($clash)) {
                $flags[] = self::flag('attendance_clash', $short, '', $clash, count($clash));
            }
            if (!empty($failed_ids)) {
                $flags[] = self::flag('failed', $short, '', $failed_ids, count($failed_ids), 'adopt');
            }
        }
        foreach ($left as $short => $by_season) {
            foreach ($by_season as $season => $season_ids) {
                $flags[] = self::flag('season_left', $short, (string) $season, $season_ids, count($season_ids));
            }
        }

        foreach ($sel['rewrite'] as $short => $list) {
            $table = $wpdb->prefix . $short;
            if ($short === 'team_attendance') {
                $ucol = 'user_id';
                $ecol = 'email';
            } elseif (isset($tables[$short])) {
                $ucol = $tables[$short][0];
                $ecol = $tables[$short][1];
            } else {
                continue;
            }
            $failed_ids = array();
            try {
                foreach ($list as $id => $was) {
                    $n = $wpdb->query($wpdb->prepare(
                        "UPDATE `$table` SET `$ecol` = %s WHERE id = %d AND `$ucol` = %d AND CAST(`$ecol` AS BINARY) = CAST(%s AS BINARY)",
                        $new, (int) $id, $user_id, (string) $was
                    ));
                    if ($n === false) {
                        $failed_ids[] = (int) $id;
                    } elseif ($n > 0) {
                        self::count_written($out, $short, (int) $id, 'rewritten');
                    }
                }
            } catch (Throwable $e) {
                $failed_ids[] = 0;
            }
            if (!empty($failed_ids)) {
                $ids = array_values(array_filter($failed_ids));
                $flags[] = self::flag('failed', $short, '', $ids, max(1, count($ids)), 'rewrite');
            }
        }
        return $out;
    }

    private static function empty_written() {
        return array('counts' => array(), 'rows' => array(), 'adopted' => 0, 'rewritten' => 0, 'total' => 0);
    }

    private static function count_written(&$out, $short, $id, $kind) {
        $out['counts'][$short] = (isset($out['counts'][$short]) ? $out['counts'][$short] : 0) + 1;
        if (!isset($out['rows'][$short])) {
            $out['rows'][$short] = array();
        }
        if (count($out['rows'][$short]) < self::ROWS_CAP) {
            $out['rows'][$short][] = (int) $id;
        }
        $out[$kind]++;
        $out['total']++;
    }

    /**
     * Step 6: update_user_meta only (never WC_Customer->save() or
     * wp_update_user(), which would run profile_update again). Returns
     * 'updated', 'kept' (another address, chosen on purpose) or 'none'.
     */
    private static function follow_billing($user_id, $old, $new) {
        $billing = (string) get_user_meta($user_id, 'billing_email', true);
        if ($billing === $new) {
            return 'none';
        }
        if ($billing === '' || strcasecmp($billing, $old) === 0) {
            update_user_meta($user_id, 'billing_email', $new);
            return 'updated';
        }
        return 'kept';
    }

    /**
     * woocommerce_save_account_details (after WooCommerce's own customer
     * save, which sets the billing email to the new account email whenever
     * the account email changed): a billing email chosen on purpose, noted
     * by the follow-through, is put back with update_user_meta() only (never
     * WC_Customer->save() or wp_update_user(), which would run
     * profile_update again). Public for the tests.
     */
    public static function restore_kept_billing($user_id) {
        global $wpdb;
        $user_id = (int) $user_id;
        if (!isset(self::$wc_keep_billing[$user_id])) {
            return;
        }
        $kept = (string) self::$wc_keep_billing[$user_id];
        unset(self::$wc_keep_billing[$user_id]);
        $suppress = $wpdb->suppress_errors(true);
        try {
            if ((string) get_user_meta($user_id, 'billing_email', true) !== $kept) {
                update_user_meta($user_id, 'billing_email', $kept);
            }
        } catch (Throwable $e) {
            return; // WooCommerce's value stays, as before 2.0.0
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    // ------------------------------------------------------------------
    // The username follows the email (section 10)
    // ------------------------------------------------------------------

    /** follow_username()'s answer when nothing was done. */
    private static function username_none() {
        return array('username' => 'none', 'note' => '', 'old_username' => '', 'nicename' => false, 'display_name' => false);
    }

    /**
     * The journal summary's username keys: username (changed, kept, none,
     * failed), username_note (kept: long, chars, taken, illegal, moved),
     * old_username (the username before; admin-only like the addresses),
     * nicename 1 and display_name 1 when they changed, sessions (kept_here,
     * ended, or none when the username didn't change).
     */
    private static function username_summary($uname, $sessions) {
        $out = array('username' => (string) $uname['username']);
        if ($uname['username'] === 'none') {
            $out['sessions'] = 'none';
            return $out;
        }
        if ($uname['note'] !== '') {
            $out['username_note'] = (string) $uname['note'];
        }
        if ($uname['old_username'] !== '') {
            $out['old_username'] = (string) $uname['old_username'];
        }
        if ($uname['username'] === 'changed') {
            if (!empty($uname['nicename'])) {
                $out['nicename'] = 1;
            }
            if (!empty($uname['display_name'])) {
                $out['display_name'] = 1;
            }
            $out['sessions'] = (string) $sessions;
        } else {
            $out['sessions'] = 'none';
        }
        return $out;
    }

    /**
     * Whether the username follows the email (section 10.1), read only:
     * array(action, note). 'none' when the username isn't an email address,
     * when $email isn't one, or when the username already is $email
     * ignoring letter case; 'keep' with the reason (long: over LOGIN_MAX
     * characters; chars: validate_username() refuses it; taken: another
     * account's user_login is $email, the database's compare, so letter
     * case doesn't matter; illegal: in illegal_user_logins); else 'change'.
     * The caller rules out a change of letter case only.
     */
    private static function username_plan($user_id, $login, $email) {
        global $wpdb;
        $login = (string) $login;
        $email = (string) $email;
        if ($email === '' || !is_email($login) || !is_email($email) || strcasecmp($login, $email) === 0) {
            return array('none', '');
        }
        $length = function_exists('mb_strlen') ? mb_strlen($email, 'UTF-8') : strlen($email);
        if ($length > self::LOGIN_MAX) {
            return array('keep', 'long');
        }
        if (!validate_username($email)) {
            return array('keep', 'chars');
        }
        $other = (int) $wpdb->get_var($wpdb->prepare(
            "SELECT ID FROM {$wpdb->users} WHERE user_login = %s AND ID <> %d ORDER BY ID LIMIT 1",
            $email, (int) $user_id
        ));
        if ($other > 0) {
            return array('keep', 'taken');
        }
        $illegal = array_map('strtolower', array_map('strval', (array) apply_filters('illegal_user_logins', array())));
        if (in_array(strtolower($email), $illegal, true)) {
            return array('keep', 'illegal');
        }
        return array('change', '');
    }

    /**
     * The rename (section 10.2). Reads the account's row fresh from the
     * database and, when username_plan() says so, writes ONE compare-and-set
     * UPDATE on the users table by ID, the old user_login and the email
     * (both by bytes), and, in the same statement, that no other account
     * holds the new login: user_login = the email exactly as user_email
     * stores it; user_nicename only when it is the one WordPress made from
     * the old username (made from the new one, unique as wp_insert_user()
     * makes it); display_name = the email only when it is the old username
     * or $old_email (null: the account email) ignoring case. Never
     * wp_update_user() or wp_insert_user(): they can't change a login and
     * would run profile_update again. Then the caches: clean_user_cache()
     * with the OLD user object (its login and slug keys go), the new login
     * and slug keys, and Ultimate Member's copy. The caller holds the merge
     * lock and has errors suppressed (the row carries an address).
     * Returns username_none()'s keys: username changed / kept (note long,
     * chars, taken, illegal, moved) / none / failed (a database error).
     */
    private static function follow_username($user_id, $old_email = null) {
        global $wpdb;
        $user_id = (int) $user_id;
        $out = self::username_none();
        $row = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->users} WHERE ID = %d", $user_id));
        if (!$row) {
            if ((string) $wpdb->last_error !== '') {
                $out['username'] = 'failed';
            }
            return $out;
        }
        $login = (string) $row->user_login;
        $email = (string) $row->user_email;
        $old_email = $old_email === null ? $email : (string) $old_email;
        list($action, $note) = self::username_plan($user_id, $login, $email);
        if ((string) $wpdb->last_error !== '') {
            $out['username'] = 'failed';
            return $out;
        }
        if ($action === 'none') {
            return $out;
        }
        $out['old_username'] = $login;
        if ($action === 'keep') {
            $out['username'] = 'kept';
            $out['note'] = $note;
            return $out;
        }

        $nicename = (string) $row->user_nicename;
        $new_nicename = '';
        if (self::nicename_from_login($nicename, $login)) {
            $new_nicename = self::unique_nicename($email, $user_id);
            if ($new_nicename === $nicename) {
                $new_nicename = '';
            }
        }
        $display = (string) $row->display_name;
        $plain_display = trim(html_entity_decode($display, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $set_display = $display !== $email
            && (strcasecmp($plain_display, $login) === 0 || ($old_email !== '' && strcasecmp($plain_display, $old_email) === 0));

        $sets = array('user_login = %s');
        $args = array($email);
        $where = 'ID = %d AND CAST(user_login AS BINARY) = CAST(%s AS BINARY) AND CAST(user_email AS BINARY) = CAST(%s AS BINARY)';
        $where_args = array($user_id, $login, $email);
        if ($new_nicename !== '') {
            $sets[] = 'user_nicename = %s';
            $args[] = $new_nicename;
            $where .= ' AND CAST(user_nicename AS BINARY) = CAST(%s AS BINARY)';
            $where_args[] = $nicename;
        }
        if ($set_display) {
            $sets[] = 'display_name = %s';
            $args[] = $email;
            $where .= ' AND CAST(display_name AS BINARY) = CAST(%s AS BINARY)';
            $where_args[] = $display;
        }
        // The derived table with a LIMIT is built first, so MySQL allows
        // reading the table it updates (no unique key on user_login).
        $where .= " AND NOT EXISTS (SELECT 1 FROM (SELECT ID FROM {$wpdb->users} WHERE user_login = %s AND ID <> %d LIMIT 1) other_login)";
        $where_args[] = $email;
        $where_args[] = $user_id;
        $n = $wpdb->query($wpdb->prepare(
            "UPDATE {$wpdb->users} SET " . implode(', ', $sets) . " WHERE $where",
            array_merge($args, $where_args)
        ));
        if ($n === false) {
            $out['username'] = 'failed';
            return $out;
        }
        if ((int) $n === 0) {
            // Nothing written: another account took the login, or the row
            // changed since it was read.
            $now = $wpdb->get_row($wpdb->prepare("SELECT user_login FROM {$wpdb->users} WHERE ID = %d", $user_id));
            if ($now && (string) $now->user_login === $email) {
                $out['old_username'] = '';
                return $out; // already the email: nothing to do
            }
            $taken = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE user_login = %s AND ID <> %d ORDER BY ID LIMIT 1",
                $email, $user_id
            ));
            $out['username'] = 'kept';
            $out['note'] = $taken > 0 ? 'taken' : 'moved';
            return $out;
        }

        $out['username'] = 'changed';
        $out['nicename'] = $new_nicename !== '';
        $out['display_name'] = $set_display;
        try {
            self::clear_user_caches($user_id, $row, $email, $new_nicename);
        } catch (Throwable $e) {
            // The rename stands; the caches expire on their own.
        }
        // After the caches, so WooCommerce reads the new username.
        try {
            self::refresh_wc_customer($user_id);
        } catch (Throwable $e) {
            // WooCommerce refreshes it itself on the member's next sign-in.
        }
        return $out;
    }

    /**
     * WooCommerce Analytics keeps a copy of each customer's username in
     * {prefix}wc_customer_lookup. WooCommerce refreshes it on profile_update
     * at priority 10, before the rename (priority 20), and the rename fires
     * no profile_update, so the copy would keep the old username (usually
     * the old address) until the member next signed in. Only an existing row
     * is refreshed (WooCommerce's own update_registered_customer(), as the
     * account merge calls it); an account with none gets none here. The
     * caller has errors suppressed (the row carries an address).
     */
    private static function refresh_wc_customer($user_id) {
        $store = '\Automattic\WooCommerce\Admin\API\Reports\Customers\DataStore';
        if (!class_exists($store) || !method_exists($store, 'update_registered_customer') || !method_exists($store, 'get_customer_id_by_user_id')) {
            return;
        }
        if ((int) call_user_func(array($store, 'get_customer_id_by_user_id'), (int) $user_id) > 0) {
            call_user_func(array($store, 'update_registered_customer'), (int) $user_id);
        }
    }

    /**
     * After a rename: clean_user_cache() with the OLD user object (so its
     * login, slug and email keys go), the new login and slug keys, Ultimate
     * Member's own copy of the account, and the signed-in user object of
     * this request when it is this account (it would keep the old login).
     */
    private static function clear_user_caches($user_id, $old_row, $new_login, $new_nicename) {
        clean_user_cache(new WP_User($old_row));
        wp_cache_delete($new_login, 'userlogins');
        if ($new_nicename !== '') {
            wp_cache_delete($new_nicename, 'userslugs');
        }
        $um_done = false;
        if (function_exists('UM')) {
            try {
                $um = UM();
                if (is_object($um) && is_callable(array($um, 'user'))) {
                    $um_user = $um->user();
                    if (is_object($um_user) && method_exists($um_user, 'remove_cache')) {
                        $um_user->remove_cache($user_id);
                        $um_done = true;
                    }
                }
            } catch (Throwable $e) {
                $um_done = false;
            }
        }
        if (!$um_done) {
            delete_option('um_cache_userdata_' . (int) $user_id);
        }
        if (get_current_user_id() === (int) $user_id) {
            $fresh = get_userdata($user_id);
            $me = wp_get_current_user();
            if ($fresh && $me instanceof WP_User && (int) $me->ID === (int) $user_id) {
                $me->init($fresh->data);
            }
        }
    }

    /**
     * Whether $nicename is the one WordPress made from $login:
     * sanitize_title(mb_substr($login, 0, 50)), or that cut to make room for
     * "-N" (N from 2), as wp_insert_user() makes a taken one unique.
     */
    private static function nicename_from_login($nicename, $login) {
        $nicename = (string) $nicename;
        $base = self::nicename_base($login);
        if ($base === '' || $nicename === '') {
            return false;
        }
        if ($nicename === $base) {
            return true;
        }
        if (preg_match('/^(.+)-(\d+)$/D', $nicename, $m) === 1 && (int) $m[2] >= 2) {
            return $m[1] === self::cut($base, self::NICENAME_MAX - 1 - strlen($m[2]));
        }
        return false;
    }

    /** The nicename WordPress makes from a login, before it is made unique. */
    private static function nicename_base($login) {
        return (string) sanitize_title(self::cut((string) $login, self::NICENAME_MAX));
    }

    /**
     * The nicename for $login, unique among the other accounts as
     * wp_insert_user() makes it (-2, -3 ... within 50 characters). '' when
     * none can be made.
     */
    private static function unique_nicename($login, $user_id) {
        global $wpdb;
        $base = self::nicename_base($login);
        $length = function_exists('mb_strlen') ? mb_strlen($base, 'UTF-8') : strlen($base);
        if ($base === '' || $length > self::NICENAME_MAX) {
            return '';
        }
        $candidate = $base;
        for ($suffix = 2; $suffix < 1000; $suffix++) {
            $other = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT ID FROM {$wpdb->users} WHERE user_nicename = %s AND ID <> %d LIMIT 1",
                $candidate, (int) $user_id
            ));
            if ($other <= 0) {
                return $candidate;
            }
            $candidate = self::cut($base, self::NICENAME_MAX - 1 - strlen((string) $suffix)) . '-' . $suffix;
        }
        return '';
    }

    private static function cut($text, $max) {
        return function_exists('mb_substr') ? mb_substr((string) $text, 0, max(0, (int) $max), 'UTF-8') : substr((string) $text, 0, max(0, (int) $max));
    }

    /**
     * Whether the renamed account is the one signed in on this request and
     * this request can sign it in again: not WP-CLI, not cron, headers not
     * sent. $test_here (the tests' seam, $test_sign_in_here) lets the
     * WP-CLI and headers rules pass; the account must still be the current
     * user and it is never cron. $check_headers false leaves the headers
     * rule out: preview() asks a request before the save's.
     */
    private static function signed_in_here($user_id, $test_here = false, $check_headers = true) {
        $user_id = (int) $user_id;
        if ($user_id <= 0 || get_current_user_id() !== $user_id) {
            return false;
        }
        if (function_exists('wp_doing_cron') ? wp_doing_cron() : (defined('DOING_CRON') && DOING_CRON)) {
            return false;
        }
        if ($test_here) {
            return true;
        }
        if (defined('WP_CLI') && WP_CLI) {
            return false;
        }
        return !$check_headers || !headers_sent();
    }

    /**
     * Section 10.3. $here: destroy all the account's sessions, then sign
     * this browser in again the way wp_update_user() does after a password
     * change (remember-me when the logged_in cookie's expiry is further off
     * than the default 2-day life), and put the new cookies in $_COOKIE so
     * the rest of this request reads them (wp_update_user() re-reads the
     * logged_in cookie when the same save changes the password, and nonces
     * use its token). Otherwise every session ends. Returns 'kept_here',
     * 'ended', or 'none' when the sessions couldn't be ended.
     */
    private static function end_sessions($user_id, $here) {
        $user_id = (int) $user_id;
        $ended = false;
        try {
            if (!$here) {
                WP_Session_Tokens::get_instance($user_id)->destroy_all();
                return 'ended';
            }
            $cookie = wp_parse_auth_cookie('', 'logged_in');
            $life = (int) apply_filters('auth_cookie_expiration', 2 * DAY_IN_SECONDS, $user_id, false);
            $remember = $cookie !== false && ((int) $cookie['expiration'] - time()) > $life;
            WP_Session_Tokens::get_instance($user_id)->destroy_all();
            $ended = true;
            wp_clear_auth_cookie();
            $set = array();
            $catch_logged_in = function ($value) use (&$set) {
                $set['logged_in'] = (string) $value;
            };
            $catch_auth = function ($value, $expire = 0, $expiration = 0, $uid = 0, $scheme = '') use (&$set) {
                $set[(string) $scheme] = (string) $value;
            };
            add_action('set_logged_in_cookie', $catch_logged_in, 10, 1);
            add_action('set_auth_cookie', $catch_auth, 10, 5);
            try {
                wp_set_auth_cookie($user_id, $remember);
            } finally {
                remove_action('set_logged_in_cookie', $catch_logged_in, 10);
                remove_action('set_auth_cookie', $catch_auth, 10);
            }
            if (isset($set['logged_in']) && $set['logged_in'] !== '' && defined('LOGGED_IN_COOKIE')) {
                $_COOKIE[LOGGED_IN_COOKIE] = $set['logged_in'];
            }
            if (isset($set['secure_auth']) && $set['secure_auth'] !== '' && defined('SECURE_AUTH_COOKIE')) {
                $_COOKIE[SECURE_AUTH_COOKIE] = $set['secure_auth'];
            } elseif (isset($set['auth']) && $set['auth'] !== '' && defined('AUTH_COOKIE')) {
                $_COOKIE[AUTH_COOKIE] = $set['auth'];
            }
            return isset($set['logged_in']) ? 'kept_here' : 'ended';
        } catch (Throwable $e) {
            return $ended ? 'ended' : 'none';
        }
    }

    private static function flush_club_caches() {
        foreach (array('TeamOversight_Fee_Timeline', 'TeamOversight_Offers', 'TeamOversight_Fee_Cover') as $class) {
            if (class_exists($class) && method_exists($class, 'flush_cache')) {
                try {
                    call_user_func(array($class, 'flush_cache'));
                } catch (Throwable $e) {
                    continue;
                }
            }
        }
    }

    private static function flag($type, $table, $season, $ids, $count, $note = '') {
        $ids = array_values(array_map('intval', (array) $ids));
        return array(
            'type' => (string) $type,
            'table' => (string) $table,
            'season' => (string) $season,
            'ids' => array_slice($ids, 0, self::ROWS_CAP),
            'count' => (int) $count,
            'note' => (string) $note,
        );
    }

    /**
     * One journal row. Returns its id, 0 when the table isn't there yet
     * (the migration makes it), or -1 when the insert failed.
     */
    private static function write_journal($row) {
        global $wpdb;
        if (!self::table_ready()) {
            return 0;
        }
        $reason = isset($row['reason']) ? (string) $row['reason'] : '';
        $ok = $wpdb->insert(self::table(), array(
            'user_id' => (int) $row['user_id'],
            'old_email' => substr((string) $row['old_email'], 0, self::EMAIL_MAX),
            'new_email' => substr((string) $row['new_email'], 0, self::EMAIL_MAX),
            'case_only' => !empty($row['case_only']) ? 1 : 0,
            'route' => substr((string) $row['route'], 0, 30),
            'changed_by' => (int) $row['changed_by'],
            'reason' => $reason !== '' ? $reason : null,
            'summary' => wp_json_encode($row['summary']),
            'flags' => wp_json_encode(array_values($row['flags'])),
            'created_at' => current_time('mysql'),
        ), array('%d', '%s', '%s', '%d', '%s', '%d', '%s', '%s', '%s', '%s'));
        if (!$ok) {
            return -1;
        }
        return (int) $wpdb->insert_id;
    }

    /** One value of a journal row's summary (the notices' outcome at shutdown). */
    private static function set_summary_value($journal_id, $key, $value) {
        global $wpdb;
        $journal_id = (int) $journal_id;
        if ($journal_id <= 0 || !self::table_ready()) {
            return;
        }
        $suppress = $wpdb->suppress_errors(true);
        try {
            $summary = json_decode((string) $wpdb->get_var($wpdb->prepare('SELECT summary FROM ' . self::table() . ' WHERE id = %d', $journal_id)), true);
            if (!is_array($summary)) {
                $summary = array();
            }
            $summary[$key] = $value;
            $wpdb->update(self::table(), array('summary' => wp_json_encode($summary)), array('id' => $journal_id), array('%s'), array('%d'));
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    /** The activity-log line: never an address. */
    private static function log($user_id, $message) {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        try {
            TeamOversight_Log::add(self::LOG_TYPE, $message, array('user_id' => (int) $user_id));
        } catch (Throwable $e) {
            return;
        }
    }

    private static function log_message($route, $total, $flag_count, $renamed = false) {
        $message = 'Account email changed by ' . self::route_words($route) . ': ' . self::plural((int) $total, 'club record') . ' updated.';
        if ($renamed) {
            $message .= ' Username changed too.';
        }
        if ($flag_count > 0) {
            $message .= ' ' . self::plural((int) $flag_count, 'flag') . ' to check on Member Lookup.';
        }
        return $message;
    }

    // ------------------------------------------------------------------
    // Notices
    // ------------------------------------------------------------------

    private static function queue_notice($kind, $user_id, $old, $new) {
        self::$queue[] = array(
            'kind' => $kind,
            'user_id' => (int) $user_id,
            'old' => (string) $old,
            'new' => (string) $new,
            'ts' => time(),
            'journal_id' => 0,
        );
        if (!self::$shutdown_added) {
            self::$shutdown_added = true;
            add_action('shutdown', array(__CLASS__, 'send_notices'), 5);
        }
        end(self::$queue);
        return key(self::$queue);
    }

    /**
     * Send the queued notices (on shutdown; the tests call it to send them
     * at once) and record each outcome in its journal row's summary
     * (notice / new_notice: sent or failed).
     */
    public static function send_notices() {
        $queue = self::$queue;
        self::$queue = array();
        foreach ($queue as $item) {
            $ok = false;
            try {
                $facts = array('signed_out' => !empty($item['signed_out']));
                list($subject, $email) = self::render_notice($item['kind'], $item['user_id'], $item['old'], $item['new'], $item['ts'], $facts);
                $to = $item['kind'] === 'old' ? $item['old'] : $item['new'];
                $ok = TeamOversight_Email::send($to, $subject, $email, self::notice_headers());
            } catch (Throwable $e) {
                $ok = false;
            }
            if (!empty($item['journal_id'])) {
                self::set_summary_value($item['journal_id'], $item['kind'] === 'old' ? 'notice' : 'new_notice', $ok ? 'sent' : 'failed');
            }
        }
    }

    /**
     * The notice to the old address ($kind 'old') or the new one ('new'),
     * in the club look. Returns array(subject, email) with email = render()'s
     * array(html, text, id). $facts: signed_out (bool, the new-address
     * notice says the member was signed out: the username changed and their
     * sessions ended, section 10.6).
     */
    public static function render_notice($kind, $user_id, $old, $new, $ts = null, $facts = array()) {
        $facts = is_array($facts) ? $facts : array();
        $user = get_userdata((int) $user_id);
        $name = $user ? (string) $user->display_name : '';
        $ts = $ts ? (int) $ts : time();
        // An account with no names greets by its display name, which the
        // rename may have made the NEW address (section 10.2): the old
        // address must never see it in full, so an address is no greeting.
        $greet = trim((string) TeamOversight_Email::first_name((int) $user_id, $name));
        if (strpos($greet, '@') !== false || is_email($greet)) {
            $greet = '';
        }
        $hi = $greet !== '' ? 'Hi {first_name},' : 'Hi,';
        $vars = array(
            '{first_name}' => $greet,
            '{date}' => function_exists('wp_date') ? wp_date('j M Y', $ts) : date_i18n('j M Y', $ts),
            '{masked}' => self::masked($new),
        );
        if ($kind === 'new') {
            // A billing email kept on purpose still gets the shop's receipts
            // (never printed here: this address may be a mistyped stranger's).
            $billing = $user_id ? (string) get_user_meta((int) $user_id, 'billing_email', true) : '';
            $where = ($billing !== '' && strcasecmp($billing, (string) $new) !== 0)
                ? 'Fee reminders and team emails will come here. Shop receipts still go to the billing email saved on your account.'
                : 'Receipts, fee reminders and team emails will come here.';
            // Signed out only when the username changed and their sessions
            // ended (section 10.6); an administrator changing their own
            // email stays signed in where they made it.
            $signed_out = !empty($facts['signed_out']) ? ' You\'ve been signed out, so sign in again.' : '';
            $subject = 'Your Renegades account now uses this email';
            $email = TeamOversight_Email::render(array(
                'program' => 'Your club account',
                'heading' => 'This is your account email now',
                'preheader' => 'Use this address to sign in from now on.',
                'body' => $hi . "\n\nYour Melbourne University Renegades account now uses this email address. Sign in with this email address and use it to reset your password from now on." . $signed_out . ' ' . $where . "\n\nIf you didn't expect this, reply to this email.",
                'vars' => $vars,
                'why' => 'You\'re getting this because it\'s about your Renegades account.',
            ));
            return array($subject, $email);
        }
        $subject = 'Your Renegades account email was changed';
        $email = TeamOversight_Email::render(array(
            'program' => 'Your club account',
            'heading' => 'Your account email was changed',
            'preheader' => 'Club emails now go to a different address.',
            // True whether or not the username changed: the club's login
            // form looks an address up by email only (section 10.6).
            'body' => $hi . "\n\nThe email address on your Melbourne University Renegades account was changed on {date}. Club emails now go to {masked}. To sign in, use your new email address.\n\nIf you made this change, there's nothing more to do. If you didn't, reply to this email and we'll put it right.",
            'vars' => $vars,
            'why' => 'You\'re getting this because it\'s about your Renegades account.',
        ));
        return array($subject, $email);
    }

    /** "j…@gmail.com": the new address is never shown in full. */
    private static function masked($email) {
        $email = (string) $email;
        $at = strrpos($email, '@');
        if ($at === false || $at === 0) {
            return '';
        }
        $first = function_exists('mb_substr') ? mb_substr($email, 0, 1, 'UTF-8') : substr($email, 0, 1);
        return $first . "\u{2026}" . substr($email, $at);
    }

    /**
     * From and Reply-To as the fee reminders send them; with no Reply-To
     * there, Ultimate Member's From address (what the other account emails
     * reply to). Never a Cc.
     */
    private static function notice_headers() {
        $headers = array();
        if (class_exists('TeamOversight_Payments') && method_exists('TeamOversight_Payments', 'get_email_headers')) {
            $headers = (array) TeamOversight_Payments::get_email_headers();
        }
        foreach ($headers as $header) {
            if (stripos((string) $header, 'Reply-To:') === 0) {
                return $headers;
            }
        }
        if (function_exists('UM')) {
            $address = sanitize_email((string) UM()->options()->get('mail_from_addr'));
            if ($address !== '') {
                $headers[] = 'Reply-To: ' . $address;
            }
        }
        return $headers;
    }

    // ------------------------------------------------------------------
    // Member Lookup's tool
    // ------------------------------------------------------------------

    /**
     * What changing the account's email to $new_email would do, without
     * writing anything. See the class docblock for the keys.
     */
    public static function preview($user_id, $new_email) {
        global $wpdb;
        $out = array(
            'ok' => false,
            'refusals' => array(),
            'warnings' => array(),
            'counts' => array(),
            'adopt' => 0,
            'billing' => 'none',
            'new_address_rows' => 0,
            'username_is_old' => false,
            'username' => 'none',
            'username_note' => '',
            'username_words' => '',
            'coupons' => 0,
            'typo' => '',
            'refusals_html' => array(),
            'warnings_html' => array(),
            'counts_by_table' => array(),
            'total' => 0,
            'flags' => array(),
            'flag_words' => array(),
            'billing_email' => '',
            'takes_mail' => null,
            'case_only' => false,
            'current' => '',
            'new' => '',
        );
        $user_id = (int) $user_id;
        $new = is_string($new_email) ? trim($new_email) : '';
        $out['new'] = $new;
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        if (!$user) {
            self::say($out, 'refusals', 'That account doesn\'t exist.');
            return $out;
        }

        $suppress = $wpdb->suppress_errors(true);
        try {
            $current = self::stored_email($user_id);
            $out['current'] = $current;

            list($refusal, $typo, $takes) = self::check_address($new);
            if ($refusal !== '') {
                self::say($out, 'refusals', $refusal);
                return $out;
            }
            if ($new === $current) {
                self::say($out, 'refusals', 'That\'s already their email.');
                return $out;
            }
            $case_only = strcasecmp($new, $current) === 0;
            $out['case_only'] = $case_only;
            if (!$case_only) {
                $other = $wpdb->get_row($wpdb->prepare(
                    "SELECT ID, display_name FROM {$wpdb->users} WHERE user_email = %s AND ID <> %d ORDER BY ID LIMIT 1",
                    $new, $user_id
                ));
                if ($other) {
                    $name = self::plain_name($other->display_name, (int) $other->ID);
                    $out['refusals'][] = $new . ' is already the email of another account: ' . $name . '. If it\'s the same person, merge them on Duplicate accounts.';
                    $out['refusals_html'][] = esc_html($new . ' is already the email of another account: ')
                        . '<a href="' . esc_url(self::lookup_url((int) $other->ID)) . '">' . esc_html($name) . '</a>'
                        . esc_html('. If it\'s the same person, merge them on ')
                        . '<a href="' . esc_url(admin_url('admin.php?page=club-membership-duplicates')) . '">Duplicate accounts</a>.';
                    return $out;
                }
            }

            // Warnings: the save is still allowed.
            $out['typo'] = $typo;
            $out['takes_mail'] = $takes;
            $at = strrpos($new, '@');
            $local = substr($new, 0, $at);
            $domain = substr($new, $at + 1);
            if ($typo !== '') {
                self::say($out, 'warnings', 'Did you mean ' . $local . '@' . $typo . '?');
            }
            if ($takes === false) {
                self::say($out, 'warnings', 'Nothing at ' . $domain . ' takes email. Check the address.');
            }
            if (!$case_only) {
                $meta_words = array('billing_email' => 'billing email', 'secondary_user_email' => 'secondary email');
                foreach ($meta_words as $meta_key => $words) {
                    $ids = $wpdb->get_col($wpdb->prepare(
                        "SELECT DISTINCT m.user_id FROM {$wpdb->usermeta} m JOIN {$wpdb->users} u ON u.ID = m.user_id WHERE m.meta_key = %s AND m.meta_value = %s AND m.user_id <> %d ORDER BY m.user_id LIMIT 3",
                        $meta_key, $new, $user_id
                    ));
                    foreach ((array) $ids as $other_id) {
                        self::say_account($out, $new . ' is the ' . $words . ' of another account: ', (int) $other_id, '.');
                    }
                }
                $ids = $wpdb->get_col($wpdb->prepare(
                    "SELECT ID FROM {$wpdb->users} WHERE user_login = %s AND ID <> %d ORDER BY ID LIMIT 3",
                    $new, $user_id
                ));
                foreach ((array) $ids as $other_id) {
                    self::say_account($out, $new . ' is the username of another account: ', (int) $other_id, '.');
                }
            }

            // The rows, exactly as the follow-through would choose them.
            $sel = self::select_rows($user_id, $current, $new, !$case_only, !$case_only);
            $by_table = array();
            $adopt = 0;
            foreach (array('rewrite', 'adopt') as $part) {
                foreach ($sel[$part] as $short => $ids) {
                    $by_table[$short] = (isset($by_table[$short]) ? $by_table[$short] : 0) + count($ids);
                    if ($part === 'adopt') {
                        $adopt += count($ids);
                    }
                }
            }
            $out['counts_by_table'] = $by_table;
            foreach ($by_table as $short => $n) {
                $label = self::table_label($short, 2);
                $out['counts'][$label] = (isset($out['counts'][$label]) ? $out['counts'][$label] : 0) + $n;
            }
            $out['adopt'] = $adopt;
            $out['total'] = array_sum($by_table);
            $out['flags'] = $sel['flags'];
            $out['flag_words'] = array_map(array(__CLASS__, 'flag_words'), $sel['flags']);
            $out['new_address_rows'] = array_sum($sel['new_rows']);
            if ($out['new_address_rows'] > 0) {
                $n = (int) $out['new_address_rows'];
                self::say($out, 'warnings', self::plural($n, 'club record') . ' with no account already ' . ($n === 1 ? 'uses ' : 'use ') . $new . '; once changed ' . ($n === 1 ? 'it reads' : 'they read') . ' as this member\'s.');
            }

            $billing = (string) get_user_meta($user_id, 'billing_email', true);
            $out['billing_email'] = $billing;
            if ($billing === $new) {
                $out['billing'] = 'none';
            } elseif ($billing === '' || strcasecmp($billing, $current) === 0) {
                $out['billing'] = 'update';
            } else {
                $out['billing'] = 'keep';
            }

            // The username follows an email-shaped username (section 10),
            // decided as the follow-through will, on the stored username.
            $login = (string) $wpdb->get_var($wpdb->prepare("SELECT user_login FROM {$wpdb->users} WHERE ID = %d", $user_id));
            $out['username_is_old'] = strcasecmp($login, $current) === 0;
            if (!$case_only) {
                list($action, $note) = self::username_plan($user_id, $login, $new);
                if ($action === 'change') {
                    $out['username'] = 'change';
                    // An administrator changing their own email stays signed
                    // in here (kept_here), decided as the save will (headers
                    // aside: the panel is drawn on the next page).
                    $out['username_words'] = self::signed_in_here($user_id, (bool) self::$test_sign_in_here, false)
                        ? 'Username: changes to the new email too. You\'ll stay signed in here and be signed out on your other devices.'
                        : 'Username: changes to the new email too. They\'ll be signed out on every device and sign in again with the new email.';
                } elseif ($action === 'keep') {
                    $kept = self::USERNAME_KEPT_WORDS;
                    $out['username'] = 'keep';
                    $out['username_note'] = $note;
                    $out['username_words'] = 'Their username stays ' . $login . ': ' . (isset($kept[$note]) ? $kept[$note] : 'it can\'t be changed') . '.';
                    self::say($out, 'warnings', $out['username_words']);
                }
            }

            if (!$case_only) {
                $out['coupons'] = self::coupon_count($current);
                if ($out['coupons'] > 0) {
                    $n = (int) $out['coupons'];
                    self::say($out, 'warnings', self::plural($n, 'coupon') . ($n === 1 ? ' is' : ' are') . ' limited to the old address; edit ' . ($n === 1 ? 'it' : 'them') . ' by hand.');
                }
            }
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        $out['ok'] = empty($out['refusals']);
        return $out;
    }

    /**
     * The tool's save (see the class docblock). Nothing is written on a
     * refusal; otherwise wp_update_user() makes the change and the same
     * follow-through runs through profile_update.
     */
    public static function change($user_id, $new_email, $actor_id, $args = array()) {
        $result = array('ok' => false, 'message' => '', 'journal_id' => 0, 'refusals' => array(), 'journal' => null, 'busy' => false);
        $args = is_array($args) ? $args : array();
        $user_id = (int) $user_id;
        $actor_id = (int) $actor_id;
        $new = is_string($new_email) ? trim($new_email) : '';

        $refuse = function ($sentences) use (&$result) {
            $result['refusals'] = array_values((array) $sentences);
            $result['message'] = implode(' ', $result['refusals']);
            return $result;
        };
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            return $refuse('Only an administrator can change a member\'s email.');
        }
        if ($user_id <= 0 || !get_userdata($user_id)) {
            return $refuse('That account doesn\'t exist.');
        }
        clean_user_cache($user_id);
        $stored = self::stored_email($user_id);
        $expected = isset($args['expected_current']) && is_string($args['expected_current']) ? $args['expected_current'] : null;
        if ($expected === null || $expected !== $stored) {
            return $refuse('This member\'s email changed since the page was opened. Reload it and try again.');
        }
        $preview = self::preview($user_id, $new);
        if (!$preview['ok']) {
            return $refuse($preview['refusals']);
        }

        self::$tool_route = 'member_lookup';
        self::$tool_tell = array_key_exists('tell', $args) ? (bool) $args['tell'] : true;
        self::$tool_reason = self::clean_reason(isset($args['reason']) ? $args['reason'] : '');
        self::$tool_actor = $actor_id;
        self::$last_journal_id = 0;
        self::$last_outcome = null;
        try {
            $updated = wp_update_user(wp_slash(array('ID' => $user_id, 'user_email' => $new)));
        } finally {
            self::$tool_route = '';
            self::$tool_tell = true;
            self::$tool_reason = '';
            self::$tool_actor = 0;
        }
        if (is_wp_error($updated)) {
            return $refuse($updated->get_error_message());
        }

        clean_user_cache($user_id);
        $now = self::stored_email($user_id);
        if ($now !== $new) {
            return $refuse('WordPress didn\'t save the new email. Reload the page and check it.');
        }
        $outcome = is_array(self::$last_outcome) ? self::$last_outcome : array('journal_id' => 0, 'busy' => false, 'failed' => false, 'total' => 0, 'flags' => 0);
        $result['ok'] = true;
        $result['journal_id'] = (int) self::$last_journal_id;
        $result['busy'] = !empty($outcome['busy']);
        if ($result['busy']) {
            $result['message'] = 'Email changed to ' . $new . '. The club records weren\'t updated yet because another merge or email change was running; the daily check will finish them.';
        } else {
            $result['message'] = 'Email changed to ' . $new . '. ' . self::plural((int) $outcome['total'], 'club record') . ' updated.';
            if (isset($outcome['username']) && $outcome['username'] === 'changed') {
                $sessions = isset($outcome['sessions']) ? (string) $outcome['sessions'] : 'none';
                if ($sessions === 'ended') {
                    $result['message'] .= ' Username changed too; they\'ve been signed out.';
                } elseif ($sessions === 'kept_here') {
                    // An administrator who changed their own email.
                    $result['message'] .= ' Username changed too; you\'ve been signed out on your other devices.';
                } else {
                    $result['message'] .= ' Username changed too.';
                }
            }
            if (!empty($outcome['failed'])) {
                $result['message'] .= ' Some records couldn\'t be updated; the daily check will try again.';
            }
        }
        if ($result['journal_id'] > 0) {
            $result['journal'] = self::journal_row($result['journal_id']);
        }
        return $result;
    }

    /** Journal rows for an account, newest first (see the class docblock). */
    public static function history($user_id, $limit = 20) {
        global $wpdb;
        $user_id = (int) $user_id;
        if ($user_id <= 0 || !self::table_ready()) {
            return array();
        }
        $limit = max(1, min(500, (int) $limit));
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT * FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT %d',
            $user_id, $limit
        ), ARRAY_A);
        return array_map(array(__CLASS__, 'format_row'), (array) $rows);
    }

    /**
     * Accounts that used an address containing $term before (Member Lookup's
     * search): the journal's old_email, and its summary's old_username (an
     * email-shaped username that followed). Returns user id => the matching
     * earlier addresses (newest first, each once, never the account's email
     * now), for at most $limit accounts. After a change the old address is
     * gone from the account (the username follows it), and the old-address
     * notice asks the owner to reply from it, so this is how the account is
     * found again. The term may be an address: run with errors suppressed.
     */
    public static function previous_address_matches($term, $limit = 26) {
        global $wpdb;
        $term = is_string($term) ? trim($term) : '';
        $limit = max(1, min(200, (int) $limit));
        if ($term === '' || !self::table_ready()) {
            return array();
        }
        $like = '%' . $wpdb->esc_like($term) . '%';
        $out = array();
        $suppress = $wpdb->suppress_errors(true);
        try {
            $rows = $wpdb->get_results($wpdb->prepare(
                'SELECT j.user_id, j.old_email, j.summary, u.user_email FROM ' . self::table() . " j JOIN {$wpdb->users} u ON u.ID = j.user_id"
                . ' WHERE j.old_email LIKE %s OR j.summary LIKE %s ORDER BY j.id DESC LIMIT 500',
                $like, '%"old_username":"%' . $wpdb->esc_like($term) . '%'
            ));
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        foreach ((array) $rows as $row) {
            $uid = (int) $row->user_id;
            if (!isset($out[$uid]) && count($out) >= $limit) {
                continue;
            }
            $summary = json_decode((string) $row->summary, true);
            $found = array((string) $row->old_email);
            if (is_array($summary) && isset($summary['old_username']) && is_string($summary['old_username'])) {
                $found[] = $summary['old_username'];
            }
            foreach ($found as $address) {
                if ($address === '' || stripos($address, $term) === false || strcasecmp($address, (string) $row->user_email) === 0) {
                    continue;
                }
                $known = isset($out[$uid]) ? $out[$uid] : array();
                foreach ($known as $k) {
                    if (strcasecmp($k, $address) === 0) {
                        continue 2;
                    }
                }
                $out[$uid][] = $address;
            }
        }
        return $out;
    }

    private static function journal_row($id) {
        global $wpdb;
        if (!self::table_ready()) {
            return null;
        }
        $row = $wpdb->get_row($wpdb->prepare('SELECT * FROM ' . self::table() . ' WHERE id = %d', (int) $id), ARRAY_A);
        return $row ? self::format_row($row) : null;
    }

    private static function format_row($row) {
        $summary = json_decode((string) $row['summary'], true);
        $summary = is_array($summary) ? $summary : array();
        $flags = json_decode((string) $row['flags'], true);
        $flags = is_array($flags) ? array_values(array_filter($flags, 'is_array')) : array();
        $counts = isset($summary['counts']) && is_array($summary['counts']) ? $summary['counts'] : array();
        $route = (string) $row['route'];
        $changed_by = (int) $row['changed_by'];
        $user_id = (int) $row['user_id'];
        if ($route === 'sweep') {
            $who = 'the daily check';
        } elseif ($changed_by > 0 && $changed_by === $user_id) {
            $who = 'the member';
        } elseif ($changed_by > 0) {
            $by = get_userdata($changed_by);
            $who = $by ? self::plain_name($by->display_name, $changed_by) : 'account #' . $changed_by;
        } elseif ($route === 'cli') {
            $who = 'WP-CLI';
        } else {
            $who = 'the site';
        }
        return array(
            'id' => (int) $row['id'],
            'user_id' => $user_id,
            'old_email' => (string) $row['old_email'],
            'new_email' => (string) $row['new_email'],
            'case_only' => !empty($row['case_only']),
            'route' => $route,
            'route_words' => self::route_words($route),
            'changed_by' => $changed_by,
            'who' => $who,
            'reason' => (string) $row['reason'],
            'summary' => $summary,
            'flags' => $flags,
            'flag_words' => array_map(array(__CLASS__, 'flag_words'), $flags),
            'total' => isset($summary['total']) ? (int) $summary['total'] : (int) array_sum($counts),
            'counts' => $counts,
            'count_words' => self::count_words($counts),
            'notice' => isset($summary['notice']) ? (string) $summary['notice'] : 'none',
            'backfill' => !empty($summary['backfill']),
            'username' => isset($summary['username']) ? (string) $summary['username'] : 'none',
            'username_note' => isset($summary['username_note']) ? (string) $summary['username_note'] : '',
            'old_username' => isset($summary['old_username']) ? (string) $summary['old_username'] : '',
            'username_only' => !empty($summary['username_only']),
            'sessions' => isset($summary['sessions']) ? (string) $summary['sessions'] : 'none',
            'created_at' => (string) $row['created_at'],
        );
    }

    /**
     * Rows per table in words: team places, invoices and trial applications
     * by name, the rest together ("4 team places, 1 invoice and 3 other club
     * records"; "no club records" for none).
     */
    public static function count_words($counts_by_table) {
        $counts = is_array($counts_by_table) ? $counts_by_table : array();
        $named = array('team_assignments', 'team_invoices', 'trial_applications');
        $parts = array();
        foreach ($named as $short) {
            if (!empty($counts[$short])) {
                $parts[] = self::table_words($short, (int) $counts[$short]);
            }
        }
        $other = 0;
        foreach ($counts as $short => $n) {
            if (!in_array($short, $named, true)) {
                $other += (int) $n;
            }
        }
        if ($other > 0) {
            $parts[] = empty($parts) ? self::plural($other, 'club record') : self::plural($other, 'other club record');
        }
        if (empty($parts)) {
            return 'no club records';
        }
        if (count($parts) === 1) {
            return $parts[0];
        }
        $last = array_pop($parts);
        return implode(', ', $parts) . ' and ' . $last;
    }

    /** A flag in plain words (admin-only text). */
    public static function flag_words($flag) {
        if (!is_array($flag)) {
            return '';
        }
        $type = isset($flag['type']) ? (string) $flag['type'] : '';
        $table = isset($flag['table']) ? (string) $flag['table'] : '';
        $season = isset($flag['season']) ? (string) $flag['season'] : '';
        $n = isset($flag['count']) ? max(1, (int) $flag['count']) : 1;
        $one = $n === 1;
        $what = self::table_words($table !== '' ? $table : 'other', $n);
        switch ($type) {
            case 'two_invoices':
                return $what . ' for ' . $season . ' with no account ' . ($one ? 'was' : 'were') . ' left alone: joining '
                    . ($one ? 'it' : 'them') . ' would give this member two invoices for ' . $season . '. Check '
                    . ($one ? 'it' : 'them') . ' on Payment Management.';
            case 'season_left':
                return $what . ' for ' . $season . ' with no account ' . ($one ? 'was' : 'were') . ' left alone too, so '
                    . $season . ' isn\'t split between this member and the old address. Check '
                    . ($one ? 'it' : 'them') . ' with the ' . $season . ' invoice on Payment Management.';
            case 'old_address_rows_left':
                return $what . ' with no account still ' . ($one ? 'uses' : 'use') . ' the old address. '
                    . ($one ? 'It wasn\'t' : 'They weren\'t') . ' joined to this member, because only an administrator\'s change joins records; check whose '
                    . ($one ? 'it is' : 'they are') . '.';
            case 'attendance_clash':
                return $what . ' with no account ' . ($one ? 'was' : 'were') . ' left alone: this member already has a tick for the same team and session.';
            case 'new_address_on_other_rows':
                return $what . ' with no account already ' . ($one ? 'uses' : 'use') . ' the new address. '
                    . ($one ? 'It wasn\'t' : 'They weren\'t') . ' joined to this member; check whose ' . ($one ? 'it is' : 'they are') . '.';
            case 'old_address_taken':
                return $what . ' with no account under the old address ' . ($one ? 'was' : 'were') . ' left alone: another account now uses that address.';
            case 'username_kept':
                $kept = self::USERNAME_KEPT_WORDS;
                $note = isset($flag['note']) ? (string) $flag['note'] : '';
                return 'Username not changed' . (isset($kept[$note]) ? ': ' . $kept[$note] : '') . '.';
            case 'failed':
                $steps = array(
                    'select' => 'finding the club records',
                    'adopt' => 'joining records with no account',
                    'rewrite' => 'updating the email on club records',
                    'billing' => 'updating the billing email',
                    'username' => 'changing the username',
                );
                $note = isset($flag['note']) ? (string) $flag['note'] : '';
                $step = isset($steps[$note]) ? $steps[$note] : 'one step';
                return 'Something went wrong ' . ($note !== '' && isset($steps[$note]) ? 'while ' . $step : 'at ' . $step)
                    . ($table !== '' ? ' (' . self::table_label($table, 2) . ')' : '') . '. The daily check will try again.';
        }
        return '';
    }

    // ------------------------------------------------------------------
    // Address checks
    // ------------------------------------------------------------------

    /**
     * The format and typo rules (section 1.8): array(refusal or '', typo
     * domain or '', takes mail true / false / null). Only the first refuses;
     * the typo and the mail check are warnings. $lookup false skips the DNS
     * lookup (the third value is then null).
     */
    public static function check_address($email, $lookup = true) {
        $email = is_string($email) ? trim($email) : '';
        if ($email === '') {
            return array('Type the new email address.', '', null);
        }
        if (strlen($email) > self::EMAIL_MAX) {
            return array('That address is too long: an account email can have at most ' . self::EMAIL_MAX . ' characters.', '', null);
        }
        // '&' passes is_email() but WordPress's save (wp_filter_kses on
        // pre_user_email) stores it as '&amp;', which takes no mail.
        if (!is_email($email) || sanitize_email($email) !== $email || strpos($email, '&') !== false) {
            return array('That isn\'t a valid email address.', '', null);
        }
        $at = strrpos($email, '@');
        $domain = strtolower(substr($email, $at + 1));

        $typo = '';
        $known = self::TYPO_DOMAINS;
        if (isset($known[$domain])) {
            $typo = $known[$domain];
        } elseif (!in_array($domain, self::COMMON_DOMAINS, true) && !in_array($domain, self::REAL_SHORT_DOMAINS, true)) {
            $best = 3;
            foreach (self::COMMON_DOMAINS as $common) {
                // Every two-letter .com is within 2 of me.com: a short
                // domain only counts at distance 1.
                $max = strlen($common) <= 6 ? 1 : 2;
                $distance = levenshtein($domain, $common);
                if ($distance > 0 && $distance <= $max && $distance < $best) {
                    $best = $distance;
                    $typo = $common;
                }
            }
        }

        $takes = null;
        if ($lookup && function_exists('checkdnsrr')) {
            if (!array_key_exists($domain, self::$dns_cache)) {
                self::$dns_cache[$domain] = (@checkdnsrr($domain . '.', 'MX') || @checkdnsrr($domain . '.', 'A'));
            }
            $takes = (bool) self::$dns_cache[$domain];
        }
        return array('', $typo, $takes);
    }

    // ------------------------------------------------------------------
    // The backstop: seen meta, the daily check and the backfill
    // ------------------------------------------------------------------

    /**
     * Fill SEEN_META (the lower-cased email) for every account that has
     * none, or only for $only_user_ids. Returns the number filled, or false
     * when a query failed.
     */
    public static function fill_seen_meta($only_user_ids = null) {
        global $wpdb;
        $only = self::id_list($only_user_ids);
        if (is_array($only) && empty($only)) {
            return 0;
        }
        $scope = is_array($only) ? ' AND u.ID IN (' . implode(',', $only) . ')' : '';
        $suppress = $wpdb->suppress_errors(true);
        try {
            $missing = $wpdb->get_col($wpdb->prepare(
                "SELECT u.ID FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s WHERE m.umeta_id IS NULL" . $scope . ' ORDER BY u.ID',
                self::SEEN_META
            ));
            if ($wpdb->last_error !== '') {
                return false;
            }
            $filled = 0;
            foreach (array_chunk(array_map('intval', (array) $missing), 500) as $chunk) {
                $n = $wpdb->query($wpdb->prepare(
                    "INSERT INTO {$wpdb->usermeta} (user_id, meta_key, meta_value) SELECT u.ID, %s, LOWER(u.user_email) FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s WHERE m.umeta_id IS NULL AND u.ID IN (" . implode(',', $chunk) . ')',
                    self::SEEN_META, self::SEEN_META
                ));
                if ($n === false) {
                    return false;
                }
                $filled += (int) $n;
                foreach ($chunk as $id) {
                    wp_cache_delete($id, 'user_meta');
                }
            }
            return $filled;
        } finally {
            $wpdb->suppress_errors($suppress);
        }
    }

    /**
     * The daily check (section 1.7): accounts whose seen address isn't their
     * email (one SQL join, never the object cache), oldest id first, at most
     * $limit; each is followed through from the seen address with route
     * `sweep` (no notice; rows with no account under the seen address are
     * listed as old_address_rows_left, never joined: the check can't tell
     * how the change was made). Accounts with no seen meta get it filled and
     * nothing else. An account another run finished after the list was read
     * is skipped (inside the lock the seen address already matches).
     * Stops at the first account whose lock wasn't granted. Returns
     * array(checked, followed, records, failed, busy, filled, reset, skipped).
     */
    public static function sweep($limit = 50) {
        global $wpdb;
        $out = array('checked' => 0, 'followed' => 0, 'records' => 0, 'failed' => 0, 'busy' => 0, 'filled' => 0, 'reset' => 0, 'skipped' => 0);
        $limit = max(1, min(1000, (int) $limit));
        $filled = self::fill_seen_meta();
        $out['filled'] = $filled === false ? 0 : (int) $filled;

        $suppress = $wpdb->suppress_errors(true);
        try {
            // LOWER() on both sides: the seen value was lower-cased by PHP,
            // and a change of letter case only is not the check's business.
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT u.ID, u.user_email, m.meta_value AS seen FROM {$wpdb->users} u JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s WHERE u.user_email <> '' AND CAST(LOWER(m.meta_value) AS BINARY) <> CAST(LOWER(u.user_email) AS BINARY) ORDER BY u.ID ASC LIMIT %d",
                self::SEEN_META, $limit
            ));
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        $seen_ids = array();
        foreach ((array) $rows as $row) {
            $id = (int) $row->ID;
            if (isset($seen_ids[$id])) {
                continue;
            }
            $seen_ids[$id] = true;
            $out['checked']++;
            $seen = (string) $row->seen;
            $now = (string) $row->user_email;
            if ($seen === '') {
                // The write carries the address: errors suppressed.
                $suppress = $wpdb->suppress_errors(true);
                try {
                    update_user_meta($id, self::SEEN_META, strtolower($now));
                } catch (Throwable $e) {
                    $out['failed']++;
                    continue;
                } finally {
                    $wpdb->suppress_errors($suppress);
                }
                $out['reset']++;
                continue;
            }
            self::$sweep_route = true;
            self::$last_outcome = null;
            try {
                self::follow($id, $seen, $now, 'sweep');
            } catch (Throwable $e) {
                $out['failed']++;
                continue;
            } finally {
                self::$sweep_route = false;
            }
            $outcome = is_array(self::$last_outcome) ? self::$last_outcome : array();
            if (!empty($outcome['busy'])) {
                $out['busy']++;
                break;
            }
            if (!empty($outcome['skipped'])) {
                $out['skipped']++;
                continue;
            }
            $out['followed']++;
            $out['records'] += isset($outcome['total']) ? (int) $outcome['total'] : 0;
            if (!empty($outcome['failed'])) {
                $out['failed']++;
            }
        }
        return $out;
    }

    /** The membership cron's step (priority 30). */
    public static function run_sweep() {
        try {
            self::sweep(50);
        } catch (Throwable $e) {
            self::log(0, 'The daily email check stopped (' . get_class($e) . '). It runs again tomorrow.');
        }
    }

    /**
     * The one-off backfill (section 1.9): accounts whose club rows carry an
     * email copy that isn't the account's current email, or rows with no
     * account under an account's current email. A dry run counts only;
     * $dry_run false rewrites and joins them (the same compare-and-set
     * writes, one journal row with route `cli` per account touched, no
     * notices, no billing change) and fills missing seen meta.
     * $only_user_ids (a list of account ids) keeps it to those accounts, rows
     * and seen meta (the tests use it). Returns
     *   dry_run, accounts (accounts with something to do), stale (table =>
     *   rows with an account whose copy differs), adopt (table => rows with
     *   no account to join), flags (type => rows flagged), flagged_only
     *   (accounts whose only findings are flags an earlier backfill already
     *   journalled: not counted in accounts, not journalled or logged
     *   again), no_seen (accounts with no seen meta), and after an apply:
     *   written (table => rows), journal_rows, busy (accounts skipped: lock
     *   busy), seen_filled.
     */
    public static function backfill($dry_run = true, $only_user_ids = null) {
        global $wpdb;
        $only = self::id_list($only_user_ids);
        $out = array(
            'dry_run' => (bool) $dry_run,
            'accounts' => 0,
            'stale' => array(),
            'adopt' => array(),
            'flags' => array(),
            'flagged_only' => 0,
            'no_seen' => 0,
            'written' => array(),
            'journal_rows' => 0,
            'busy' => 0,
            'seen_filled' => 0,
        );
        if (is_array($only) && empty($only)) {
            return $out;
        }
        $suppress = $wpdb->suppress_errors(true);
        try {
            $scope = is_array($only) ? ' AND u.ID IN (' . implode(',', $only) . ')' : '';
            $out['no_seen'] = (int) $wpdb->get_var($wpdb->prepare(
                "SELECT COUNT(*) FROM {$wpdb->users} u LEFT JOIN {$wpdb->usermeta} m ON m.user_id = u.ID AND m.meta_key = %s WHERE m.umeta_id IS NULL" . $scope,
                self::SEEN_META
            ));
            foreach (self::backfill_candidates($only) as $uid) {
                $current = self::stored_email($uid);
                if ($current === '') {
                    continue;
                }
                $sel = self::select_rows($uid, $current, $current, true, false);
                if (empty($sel['rewrite']) && empty($sel['adopt']) && empty($sel['flags'])) {
                    continue;
                }
                if (empty($sel['rewrite']) && empty($sel['adopt']) && self::flags_recorded($uid, $sel['flags'])) {
                    $out['flagged_only']++;
                    continue;
                }
                $out['accounts']++;
                foreach ($sel['rewrite'] as $short => $ids) {
                    $out['stale'][$short] = (isset($out['stale'][$short]) ? $out['stale'][$short] : 0) + count($ids);
                }
                foreach ($sel['adopt'] as $short => $ids) {
                    $out['adopt'][$short] = (isset($out['adopt'][$short]) ? $out['adopt'][$short] : 0) + count($ids);
                }
                foreach ($sel['flags'] as $f) {
                    $out['flags'][$f['type']] = (isset($out['flags'][$f['type']]) ? $out['flags'][$f['type']] : 0) + (int) $f['count'];
                }
                if (!$dry_run) {
                    self::backfill_account($uid, $out);
                }
            }
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        if (!$dry_run) {
            $filled = self::fill_seen_meta($only);
            $out['seen_filled'] = $filled === false ? 0 : (int) $filled;
        }
        return $out;
    }

    /** The apply half of backfill() for one account, under the merge's lock. */
    private static function backfill_account($uid, &$out) {
        global $wpdb;
        $lock = self::lock_name();
        if ((string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) !== '1') {
            $out['busy']++;
            return;
        }
        try {
            clean_user_cache($uid);
            $current = self::stored_email($uid);
            if ($current === '') {
                return;
            }
            // Read again inside the lock: the rows as they are now.
            $sel = self::select_rows($uid, $current, $current, true, false);
            $flags = $sel['flags'];
            $written = self::write_rows($uid, $current, $current, $sel, $flags);
            foreach ($written['counts'] as $short => $n) {
                $out['written'][$short] = (isset($out['written'][$short]) ? $out['written'][$short] : 0) + $n;
            }
            if ($written['total'] > 0) {
                self::flush_club_caches();
            }
            // Nothing written and nothing new to flag (an earlier run already
            // journalled these flags): no second journal row or log line.
            if ($written['total'] <= 0 && (empty($flags) || self::flags_recorded($uid, $flags))) {
                return;
            }
            // The journal's "old" address: the first stale copy replaced.
            $old = $current;
            foreach ($sel['rewrite'] as $list) {
                foreach ($list as $was) {
                    $old = (string) $was;
                    break 2;
                }
            }
            $journal_id = self::write_journal(array(
                'user_id' => $uid,
                'old_email' => $old,
                'new_email' => $current,
                'case_only' => false,
                'route' => 'cli',
                'changed_by' => get_current_user_id(),
                'reason' => '',
                'summary' => array(
                    'counts' => $written['counts'],
                    'adopted' => $written['adopted'],
                    'rewritten' => $written['rewritten'],
                    'total' => $written['total'],
                    'billing' => 'none',
                    'notice' => 'none',
                    'new_notice' => 'none',
                    'rows' => $written['rows'],
                    'backfill' => 1,
                ),
                'flags' => $flags,
            ));
            if ($journal_id > 0) {
                $out['journal_rows']++;
            }
            $message = 'Backfill by WP-CLI: ' . self::plural($written['total'], 'club record') . ' now ' . ($written['total'] === 1 ? 'carries' : 'carry') . ' the account\'s current email.';
            if (!empty($flags)) {
                $message .= ' ' . self::plural(count($flags), 'flag') . ' to check on Member Lookup.';
            }
            self::log($uid, $message);
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
        }
    }

    /**
     * Whether every flag in $flags is already in an earlier backfill journal
     * row of the account (same type, table, season and ids; the order of the
     * ids and the count don't matter). Never true for a `failed` flag, which
     * is always journalled, as the daily check does.
     */
    private static function flags_recorded($user_id, $flags) {
        global $wpdb;
        if (empty($flags) || !self::table_ready()) {
            return false;
        }
        $want = array();
        foreach ((array) $flags as $f) {
            if (!is_array($f) || !isset($f['type']) || $f['type'] === 'failed') {
                return false;
            }
            $want[self::flag_key($f)] = true;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            'SELECT summary, flags FROM ' . self::table() . ' WHERE user_id = %d ORDER BY id DESC LIMIT 50',
            (int) $user_id
        ), ARRAY_A);
        $have = array();
        foreach ((array) $rows as $r) {
            $summary = json_decode((string) $r['summary'], true);
            if (!is_array($summary) || empty($summary['backfill'])) {
                continue;
            }
            foreach ((array) json_decode((string) $r['flags'], true) as $f) {
                if (is_array($f)) {
                    $have[self::flag_key($f)] = true;
                }
            }
        }
        foreach (array_keys($want) as $k) {
            if (!isset($have[$k])) {
                return false;
            }
        }
        return true;
    }

    /** type|table|season|sorted ids: a flag's identity for flags_recorded(). */
    private static function flag_key($flag) {
        $ids = isset($flag['ids']) ? array_map('intval', (array) $flag['ids']) : array();
        sort($ids);
        return (isset($flag['type']) ? (string) $flag['type'] : '') . '|'
            . (isset($flag['table']) ? (string) $flag['table'] : '') . '|'
            . (isset($flag['season']) ? (string) $flag['season'] : '') . '|'
            . implode(',', $ids);
    }

    /**
     * The accounts backfill() looks at: those with a row whose copy differs
     * from their current email, and those whose current email is on a row
     * with no account. Ascending ids.
     */
    private static function backfill_candidates($only) {
        global $wpdb;
        $ids = array();
        $list = is_array($only) ? implode(',', $only) : '';
        $users = $wpdb->users;
        foreach (self::person_tables() as $short => $cols) {
            $table = $wpdb->prefix . $short;
            $ucol = isset($cols[0]) && $cols[0] !== '' ? (string) $cols[0] : 'user_id';
            $ecol = isset($cols[1]) ? (string) $cols[1] : '';
            if ($ecol === '' || !self::table_exists($table)) {
                continue;
            }
            $ids = array_merge($ids, (array) $wpdb->get_col(
                "SELECT DISTINCT t.`$ucol` FROM `$table` t JOIN $users u ON u.ID = t.`$ucol` WHERE t.`$ucol` > 0 AND CAST(t.`$ecol` AS BINARY) <> CAST(u.user_email AS BINARY)"
                . ($list !== '' ? " AND u.ID IN ($list)" : '')
            ));
            $ids = array_merge($ids, (array) $wpdb->get_col(
                "SELECT DISTINCT u.ID FROM `$table` t JOIN $users u ON u.user_email = t.`$ecol` WHERE (t.`$ucol` IS NULL OR t.`$ucol` = 0)"
                . ($list !== '' ? " AND u.ID IN ($list)" : '')
            ));
        }
        $att = $wpdb->prefix . 'team_attendance';
        if (self::table_exists($att)) {
            $ids = array_merge($ids, (array) $wpdb->get_col(
                "SELECT DISTINCT t.user_id FROM `$att` t JOIN $users u ON u.ID = t.user_id WHERE t.user_id > 0 AND CAST(t.email AS BINARY) <> CAST(u.user_email AS BINARY)"
                . ($list !== '' ? " AND u.ID IN ($list)" : '')
            ));
            $ids = array_merge($ids, (array) $wpdb->get_col(
                "SELECT DISTINCT u.ID FROM `$att` t JOIN $users u ON u.user_email = t.person_key WHERE (t.user_id IS NULL OR t.user_id = 0)"
                . ($list !== '' ? " AND u.ID IN ($list)" : '')
            ));
        }
        $acc = $wpdb->prefix . 'team_accreditations';
        if (self::table_exists($acc) && self::has_column($acc, 'user_id')) {
            $ids = array_merge($ids, (array) $wpdb->get_col(
                "SELECT DISTINCT u.ID FROM `$acc` t JOIN $users u ON u.user_email = t.email WHERE (t.user_id IS NULL OR t.user_id = 0)"
                . ($list !== '' ? " AND u.ID IN ($list)" : '')
            ));
        }
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids), function ($id) {
            return $id > 0;
        })));
        sort($ids);
        return $ids;
    }

    /**
     * Usernames left behind before 2.0.0 (section 10.7): accounts whose
     * username is an email address other than the account email (ignoring
     * letter case). A dry run counts only. $dry_run false renames each
     * through the follow-through's own rename, per account under the merge
     * lock (waiting LOCK_WAIT like the follow-through), ends its sessions
     * after the lock, and writes one journal row (route `cli`, old_email =
     * new_email = the account email, summary.username_only 1) and one log
     * line (no address); no notice, no club row touched. A username kept
     * for a reason gets no journal row (it is only counted). $only_user_ids
     * keeps it to those accounts, which a test must always pass. Returns
     *   dry_run, checked (accounts found), change (would change, or were
     *   changed after an apply), kept (reason => accounts), and after an
     *   apply: changed, failed, busy (lock not granted), journal_rows.
     */
    public static function align_usernames($dry_run = true, $only_user_ids = null) {
        global $wpdb;
        $only = self::id_list($only_user_ids);
        $out = array(
            'dry_run' => (bool) $dry_run,
            'checked' => 0,
            'change' => 0,
            'kept' => array(),
            'changed' => 0,
            'failed' => 0,
            'busy' => 0,
            'journal_rows' => 0,
        );
        if (is_array($only) && empty($only)) {
            return $out;
        }
        $suppress = $wpdb->suppress_errors(true);
        try {
            $scope = is_array($only) ? ' AND ID IN (' . implode(',', $only) . ')' : '';
            $rows = $wpdb->get_results($wpdb->prepare(
                "SELECT ID, user_login, user_email FROM {$wpdb->users} WHERE user_email <> '' AND user_login LIKE %s AND CAST(LOWER(user_login) AS BINARY) <> CAST(LOWER(user_email) AS BINARY)" . $scope . ' ORDER BY ID',
                '%@%'
            ));
            $plans = array();
            foreach ((array) $rows as $row) {
                if (!is_email((string) $row->user_login) || strcasecmp((string) $row->user_login, (string) $row->user_email) === 0) {
                    continue;
                }
                $out['checked']++;
                $plans[(int) $row->ID] = self::username_plan((int) $row->ID, (string) $row->user_login, (string) $row->user_email);
            }
        } finally {
            $wpdb->suppress_errors($suppress);
        }
        foreach ($plans as $id => $plan) {
            list($action, $note) = $plan;
            if ($dry_run) {
                if ($action === 'change') {
                    $out['change']++;
                } elseif ($action === 'keep') {
                    $out['kept'][$note] = (isset($out['kept'][$note]) ? $out['kept'][$note] : 0) + 1;
                }
                continue;
            }
            self::align_account($id, $out);
        }
        if (!$dry_run) {
            $out['change'] = $out['changed'];
        }
        return $out;
    }

    /** The apply half of align_usernames() for one account. */
    private static function align_account($user_id, &$out) {
        global $wpdb;
        $user_id = (int) $user_id;
        $lock = self::lock_name();
        $suppress = $wpdb->suppress_errors(true);
        $granted = false;
        try {
            $granted = (string) $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, %d)', $lock, self::LOCK_WAIT)) === '1';
        } catch (Throwable $e) {
            $granted = false;
        }
        if (!$granted) {
            $wpdb->suppress_errors($suppress);
            $out['busy']++;
            return;
        }
        $uname = self::username_none();
        $journal_id = 0;
        try {
            clean_user_cache($user_id);
            try {
                $uname = self::follow_username($user_id, null);
            } catch (Throwable $e) {
                $uname = self::username_none();
                $uname['username'] = 'failed';
            }
            if ($uname['username'] === 'failed') {
                $out['failed']++;
            } elseif ($uname['username'] === 'kept') {
                $note = (string) $uname['note'];
                $out['kept'][$note] = (isset($out['kept'][$note]) ? $out['kept'][$note] : 0) + 1;
            } elseif ($uname['username'] === 'changed') {
                $out['changed']++;
                $email = self::stored_email($user_id);
                try {
                    $journal_id = self::write_journal(array(
                        'user_id' => $user_id,
                        'old_email' => $email,
                        'new_email' => $email,
                        'case_only' => false,
                        'route' => 'cli',
                        'changed_by' => get_current_user_id(),
                        'reason' => '',
                        'summary' => array(
                            'counts' => array(),
                            'adopted' => 0,
                            'rewritten' => 0,
                            'total' => 0,
                            'billing' => 'none',
                            'notice' => 'none',
                            'new_notice' => 'none',
                            'rows' => array(),
                            'username_only' => 1,
                        ) + self::username_summary($uname, 'ended'),
                        'flags' => array(),
                    ));
                } catch (Throwable $e) {
                    $journal_id = 0;
                }
                if ($journal_id > 0) {
                    $out['journal_rows']++;
                }
                self::log($user_id, 'Username set to the account email by ' . self::route_words('cli') . '.');
            }
        } finally {
            $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            $wpdb->suppress_errors($suppress);
        }
        if ($uname['username'] === 'changed') {
            // Every login cookie carries the old username: all sessions end.
            $sessions = self::end_sessions($user_id, false);
            if ($journal_id > 0 && $sessions !== 'ended') {
                try {
                    self::set_summary_value($journal_id, 'sessions', $sessions);
                } catch (Throwable $e) {
                    // The journal keeps the planned value.
                }
            }
        }
    }

    // ------------------------------------------------------------------
    // The same rule on every route (section 6)
    // ------------------------------------------------------------------

    /**
     * WooCommerce's Account details: changing the email (more than its
     * letter case) needs the current password, as Ultimate Member's Account
     * page asks, and the address must pass check_address()'s format rule.
     * WooCommerce's own "Please fill out all password fields." (it reads a
     * current password with no new one as a half-done password change) is
     * dropped for that save, or no member could ever change their email
     * there without changing their password too.
     */
    public static function woocommerce_guard($errors, $user = null) {
        try {
            if (!($errors instanceof WP_Error) || !is_object($user) || empty($user->ID)) {
                return;
            }
            if (!isset($_POST['account_email']) || !is_string($_POST['account_email'])) {
                return;
            }
            $current = get_user_by('id', (int) $user->ID);
            if (!$current) {
                return;
            }
            $posted = trim((string) wp_unslash($_POST['account_email']));
            if ($posted === '' || strcasecmp($posted, (string) $current->user_email) === 0) {
                return; // no change, or letter case only
            }
            // The format, only when WooCommerce's own check passed (it
            // sanitises first, so it would accept an address with a space
            // taken out).
            if (is_email(sanitize_email($posted))) {
                list($refusal) = self::check_address($posted, false);
                if ($refusal !== '') {
                    $errors->add('account_email', $refusal, array('id' => 'account_email'));
                }
            }
            // A password change is left to WooCommerce, which checks the
            // current password itself, but only when WooCommerce will read it
            // as one: it tests the fields with empty(), so "0" is no new
            // password there and must not skip our check either.
            $new_1 = isset($_POST['password_1']) ? $_POST['password_1'] : '';
            $new_2 = isset($_POST['password_2']) ? $_POST['password_2'] : '';
            if (!empty($new_1) || !empty($new_2)) {
                return;
            }
            $pass = isset($_POST['password_current']) && is_string($_POST['password_current']) ? (string) $_POST['password_current'] : '';
            if ($pass === '') {
                $errors->add('password_current', 'To change your email, type your current password.', array('id' => 'password_current'));
                return;
            }
            self::drop_wc_notice(__('Please fill out all password fields.', 'woocommerce'));
            $hash = (string) $current->user_pass;
            $right = wp_check_password($pass, $hash, (int) $current->ID) || wp_check_password(wp_unslash($pass), $hash, (int) $current->ID);
            if (!$right) {
                $errors->add('password_current', 'That isn\'t your current password. To change your email, type your current password.', array('id' => 'password_current'));
            }
        } catch (Throwable $e) {
            if ($errors instanceof WP_Error) {
                $errors->add('account_email', 'Your email couldn\'t be changed just now. Try again in a minute.', array('id' => 'account_email'));
            }
        }
    }

    /** One WooCommerce error notice taken out of this request's notices. */
    private static function drop_wc_notice($text) {
        if (!function_exists('wc_get_notices') || !function_exists('wc_set_notices')) {
            return;
        }
        $all = wc_get_notices();
        if (!is_array($all) || empty($all['error']) || !is_array($all['error'])) {
            return;
        }
        $kept = array();
        $dropped = false;
        foreach ($all['error'] as $notice) {
            $message = is_array($notice) && isset($notice['notice']) ? $notice['notice'] : $notice;
            if (!$dropped && is_string($message) && $message === $text) {
                $dropped = true;
                continue;
            }
            $kept[] = $notice;
        }
        if (!$dropped) {
            return;
        }
        if (empty($kept)) {
            unset($all['error']);
        } else {
            $all['error'] = $kept;
        }
        wc_set_notices($all);
    }

    /**
     * REST (rest_pre_insert_user): a change of email for an existing user
     * by someone without edit_users is refused. WordPress's users controller
     * doesn't stop on a WP_Error from this filter when it updates, so
     * rest_request_guard() refuses the same request before it runs.
     */
    public static function rest_guard($prepared_user, $request = null) {
        if (!is_object($prepared_user) || is_wp_error($prepared_user) || empty($prepared_user->ID) || !isset($prepared_user->user_email)) {
            return $prepared_user;
        }
        if (current_user_can('edit_users')) {
            return $prepared_user;
        }
        $user = get_userdata((int) $prepared_user->ID);
        if (!$user || (string) $prepared_user->user_email === (string) $user->user_email) {
            return $prepared_user;
        }
        return self::rest_error();
    }

    /** rest_request_before_callbacks: the same refusal before the users controller runs. */
    public static function rest_request_guard($response, $handler = null, $request = null) {
        if (is_wp_error($response) || !($request instanceof WP_REST_Request)) {
            return $response;
        }
        if (!in_array(strtoupper((string) $request->get_method()), array('POST', 'PUT', 'PATCH'), true)) {
            return $response;
        }
        if (!preg_match('#^/wp/v2/users/(me|\d+)/?$#', (string) $request->get_route(), $m)) {
            return $response;
        }
        $email = $request->get_param('email');
        if ($email === null || current_user_can('edit_users')) {
            return $response;
        }
        $user_id = $m[1] === 'me' ? get_current_user_id() : (int) $m[1];
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        if (!$user || (is_string($email) && $email === (string) $user->user_email)) {
            return $response;
        }
        return self::rest_error();
    }

    private static function rest_error() {
        return new WP_Error('murvc_email_change_rest', 'Change your email on your Account page.', array('status' => 403));
    }

    // ------------------------------------------------------------------
    // The journal table
    // ------------------------------------------------------------------

    public static function table() {
        global $wpdb;
        return $wpdb->prefix . 'team_email_changes';
    }

    /** The journal's one CREATE statement (migrate_database(), create_tables(), team_oversight_create_tables()). */
    public static function table_sql() {
        global $wpdb;
        $charset_collate = $wpdb->get_charset_collate();
        $table = self::table();
        return "CREATE TABLE $table (
                id bigint(20) unsigned NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                old_email varchar(100) NOT NULL,
                new_email varchar(100) NOT NULL,
                case_only tinyint(1) NOT NULL DEFAULT 0,
                route varchar(30) NOT NULL,
                changed_by bigint(20) unsigned DEFAULT NULL,
                reason varchar(200) DEFAULT NULL,
                summary longtext DEFAULT NULL,
                flags longtext DEFAULT NULL,
                created_at datetime NOT NULL,
                PRIMARY KEY (id),
                KEY user_id (user_id),
                KEY old_email (old_email),
                KEY new_email (new_email)
            ) ENGINE=InnoDB $charset_collate;";
    }

    /**
     * Forget the request caches (tables seen, DNS answers) and the
     * once-per-request guard, so a test can make the same change twice.
     */
    public static function flush_cache() {
        self::$table_cache = array();
        self::$column_cache = array();
        self::$dns_cache = array();
        self::$done = array();
        self::$last_journal_id = 0;
        self::$last_outcome = null;
        self::$test_sign_in_here = false;
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    private static function person_tables() {
        return class_exists('TeamOversight_Account_Merge') ? TeamOversight_Account_Merge::person_tables() : array();
    }

    private static function lock_name() {
        global $wpdb;
        return class_exists('TeamOversight_Account_Merge') ? TeamOversight_Account_Merge::lock_name() : 'murvc_account_merge_' . $wpdb->prefix;
    }

    private static function table_ready() {
        return self::table_exists(self::table());
    }

    private static function table_exists($table) {
        global $wpdb;
        if (!isset(self::$table_cache[$table])) {
            self::$table_cache[$table] = (bool) $wpdb->get_var($wpdb->prepare('SHOW TABLES LIKE %s', $wpdb->esc_like($table)));
        }
        return self::$table_cache[$table];
    }

    private static function has_column($table, $column) {
        global $wpdb;
        $key = $table . '.' . $column;
        if (!isset(self::$column_cache[$key])) {
            self::$column_cache[$key] = self::table_exists($table) && !empty($wpdb->get_results($wpdb->prepare("SHOW COLUMNS FROM `$table` LIKE %s", $column)));
        }
        return self::$column_cache[$key];
    }

    /** The email as the database holds it now (never the object cache). */
    private static function stored_email($user_id) {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare("SELECT user_email FROM {$wpdb->users} WHERE ID = %d", (int) $user_id));
    }

    /** SEEN_META as the database holds it now ('' when none; never the object cache). */
    private static function stored_seen($user_id) {
        return self::stored_meta($user_id, self::SEEN_META);
    }

    /** One user meta value as the database holds it now ('' when none; never the object cache). */
    private static function stored_meta($user_id, $key) {
        global $wpdb;
        return (string) $wpdb->get_var($wpdb->prepare(
            "SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id LIMIT 1",
            (int) $user_id, (string) $key
        ));
    }

    /** Coupons whose "Allowed emails" list holds $email exactly (ignoring case). */
    private static function coupon_count($email) {
        global $wpdb;
        $email = (string) $email;
        if ($email === '') {
            return 0;
        }
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT pm.post_id, pm.meta_value FROM {$wpdb->postmeta} pm JOIN {$wpdb->posts} p ON p.ID = pm.post_id WHERE pm.meta_key = 'customer_email' AND p.post_type = 'shop_coupon' AND p.post_status NOT IN ('trash', 'auto-draft') AND pm.meta_value LIKE %s",
            '%' . $wpdb->esc_like($email) . '%'
        ), ARRAY_A);
        $lower = strtolower($email);
        $coupons = array();
        foreach ((array) $rows as $r) {
            $list = maybe_unserialize($r['meta_value']);
            if (!is_array($list)) {
                $list = explode(',', (string) $list);
            }
            foreach ($list as $entry) {
                if (is_string($entry) && strtolower(trim($entry)) === $lower) {
                    $coupons[(int) $r['post_id']] = true;
                    break;
                }
            }
        }
        return count($coupons);
    }

    private static function id_list($ids) {
        if (!is_array($ids)) {
            return null;
        }
        $out = array();
        foreach ($ids as $id) {
            $id = (int) $id;
            if ($id > 0) {
                $out[$id] = $id;
            }
        }
        return array_values($out);
    }

    private static function clean_reason($reason) {
        $reason = is_string($reason) ? sanitize_text_field($reason) : '';
        if (function_exists('mb_substr')) {
            return mb_substr($reason, 0, self::REASON_MAX, 'UTF-8');
        }
        return substr($reason, 0, self::REASON_MAX);
    }

    /** "1 invoice", "3 team places"; any table not listed reads as club records. */
    private static function table_words($short, $n) {
        return (int) $n . ' ' . self::table_label($short, (int) $n);
    }

    private static function table_label($short, $n) {
        $words = self::TABLE_WORDS;
        $pair = isset($words[$short]) ? $words[$short] : array('club record', 'club records');
        return (int) $n === 1 ? $pair[0] : $pair[1];
    }

    private static function plural($n, $one) {
        return (int) $n . ' ' . $one . ((int) $n === 1 ? '' : 's');
    }

    /** A display name as plain text (they are stored encoded). */
    private static function plain_name($name, $user_id) {
        $name = trim(html_entity_decode((string) $name, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        return $name !== '' ? $name : 'account #' . (int) $user_id;
    }

    private static function lookup_url($user_id) {
        if (class_exists('TeamOversight_Member_Lookup') && method_exists('TeamOversight_Member_Lookup', 'profile_url')) {
            return TeamOversight_Member_Lookup::profile_url((int) $user_id);
        }
        return admin_url('user-edit.php?user_id=' . (int) $user_id);
    }

    /** A plain sentence and its escaped HTML twin. */
    private static function say(&$out, $list, $sentence) {
        $out[$list][] = $sentence;
        $out[$list . '_html'][] = esc_html($sentence);
    }

    /** A sentence naming another account, linked to its Member Lookup page in the HTML. */
    private static function say_account(&$out, $before, $other_id, $after) {
        $other = get_userdata((int) $other_id);
        $name = $other ? self::plain_name($other->display_name, (int) $other_id) : 'account #' . (int) $other_id;
        $out['warnings'][] = $before . $name . $after;
        $out['warnings_html'][] = esc_html($before) . '<a href="' . esc_url(self::lookup_url((int) $other_id)) . '">' . esc_html($name) . '</a>' . esc_html($after);
    }
}
