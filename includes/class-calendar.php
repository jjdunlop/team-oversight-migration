<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The club calendar (2.1.0, club request 8 Dec 2026): one private calendar
 * link per account. The member adds it once to Google, Apple or Outlook
 * calendar and it updates itself. Club Programs sessions are its first
 * events (TeamOversight_Program_Calendar); later parts of the site add theirs
 * through the same filter.
 *
 * The link: admin-post.php?action=murvc_calendar&c=ID.SIG, where SIG is the
 * first 32 hex characters of HMAC-SHA256 over murvc-calendar|ID|GEN, keyed
 * with the site key SECRET_OPTION (read straight from the options table,
 * made once with random_bytes() and INSERT IGNORE, never autoloaded, never
 * replaced, never the site's salts). GEN is the usermeta GEN_META, a whole
 * number from 1; none means the account has no link yet, and Make a new
 * link adds 1. An admin-post address skips the page caches, and the link
 * holds no email or username, so an email change never breaks it.
 *
 * The feed: feed_answer($method, $get) works out the whole answer (status,
 * headers, body) and handle_feed() only prints it. A current link answers
 * the account's events; a once-valid link (an older generation, or any
 * generation 1 to OLD_GENS of an account that no longer exists) answers an
 * empty calendar so the old subscription empties; anything else is 404 and
 * never says whether the account exists. While the calendar is switched
 * off a member's link answers 503 for OFF_GRACE_DAYS and an empty calendar
 * after that; an administrator's link answers as usual (the live test).
 * The finished calendar is cached per account for CACHE_SECONDS in the
 * transient CACHE_PREFIX + ID, keyed with GEN and the version option, which
 * every change members can see raises (bump_version()). No fetch is logged.
 *
 * Sources: apply_filters(SOURCES_FILTER, array()) gives key => callable
 * ($user_id, $from, $to), local Y-m-d dates. Each runs inside try/catch:
 * one failing makes the answer a 503 (apps keep what they have), logged at
 * most once an hour. Events are checked here (normalise_event()); a bad one
 * is dropped and the rest kept. A venue code becomes the LOCATION through
 * TeamOversight_Venues; a code not on the list reads as no location, kept,
 * logged at most once an hour.
 *
 * The rules: the link never goes in an email, a log line, an admin list or
 * any address other than the feed itself. The My calendar page
 * ([club_calendar]) shows it to its own account only, and its Google and
 * Outlook buttons hand it to those services when the member presses them.
 */
class TeamOversight_Calendar {

    /** admin-post action of the feed (signed in or not). */
    const ACTION = 'murvc_calendar';
    /** admin-post action of the settings form and Refresh every calendar. */
    const SETTINGS_ACTION = 'murvc_calendar_settings';
    const SETTINGS_NONCE = 'murvc_calendar_settings';
    /** admin-post action of Member Lookup's Make a new link (nonce ADMIN_NONCE_PREFIX + user id). */
    const ADMIN_ACTION = 'murvc_calendar_admin';
    const ADMIN_NONCE_PREFIX = 'murvc_calendar_admin_';
    /** The My calendar page's own posts (template_redirect, never admin-post): field, nonce field, nonce prefix + user id. */
    const MEMBER_FIELD = 'murvc_calendar_action';
    const MEMBER_NONCE_FIELD = 'murvc_calendar_nonce';
    const MEMBER_NONCE_PREFIX = 'murvc_calendar_member_';
    const MEMBER_ACTIONS = array('new_link', 'reminders');

    const SECRET_OPTION = 'murvc_calendar_secret';
    const GEN_META = 'murvc_calendar_gen';
    /** on, off_since, name, page_id; autoloaded (the feed reads it on every fetch). */
    const SETTINGS_OPTION = 'murvc_calendar_settings';
    /** A whole number, autoloaded; raised by bump_version(). */
    const VERSION_OPTION = 'murvc_calendar_version';
    const CACHE_PREFIX = 'murvc_cal_';
    const CACHE_SECONDS = 1800;
    /** 2.1.0 review: transient DROP_PREFIX + ID, set by drop_cache(); a build stores its copy only when it is unchanged. */
    const DROP_PREFIX = 'murvc_cal_drop_';
    const BACK_DAYS = 56;
    const AHEAD_DAYS = 400;
    const MAX_EVENTS = 600;
    /** How many generations before the current one still answer an empty calendar. */
    const OLD_GENS = 20;
    /** Switched off for up to this many days: 503; after it: an empty calendar. */
    const OFF_GRACE_DAYS = 7;
    /** Usermeta: 'off' when the member turned day-before reminders off; deleted when on. */
    const REMINDERS_META = 'murvc_program_reminders';
    const LOG_TYPE = 'calendar';
    const PAGE_SLUG = 'club-membership-calendar';
    const SHORTCODE = 'club_calendar';
    const SOURCES_FILTER = 'murvc_calendar_sources';

    const MEMBER_FLASH_PREFIX = 'murvc_calendar_flash_';
    const SETTINGS_FLASH_PREFIX = 'murvc_calendar_settings_flash_';
    const FLASH_SECONDS = 300;
    /** Transients that keep a source failure and an unknown venue code to one log line an hour. */
    const SOURCE_LOG_MARK = 'murvc_cal_source_logged';
    const VENUE_LOG_MARK = 'murvc_cal_venue_logged';

    const NAME_MAX = 80;
    const SOURCE_KEY_PATTERN = '/^[a-z0-9-]{1,30}$/D';
    const EVENT_ID_PATTERN = '/^[a-z0-9-]{1,80}$/D';
    const TITLE_MAX = 120;
    const LOCATION_MAX = 300;
    const NOTES_MAX = 1500;
    const NEXT_COUNT = 10;
    const UID_DOMAIN = 'club-calendar';
    const PRODID = '-//Club Manager//Club calendar//EN';
    const FOLD_BYTES = 75;

    const NOT_FOUND_WORDS = 'Not found.';
    const UNAVAILABLE_WORDS = 'The calendar isn\'t available right now. Try again later.';
    /** Signed out: the sentence above the Log in button (2.1.1: it no longer starts with "Log in"). */
    const SIGNED_OUT_WORDS = 'Your booked sessions and your calendar link show here once you log in.';
    /** 2.1.1: the line above the Add it to your calendar buttons. */
    const ADD_INTRO_WORDS = 'Add it once and it keeps itself up to date: a new booking appears and a cancelled session goes.';
    const ANDROID_WORDS = 'On an Android phone, add it at calendar.google.com on a computer. It then shows on the phone.';
    /** 2.1.1: the Google Calendar app's sync steps, drawn by google_app_steps_html(). */
    const GOOGLE_APP_TITLE = 'Using the Google Calendar app on your phone?';
    const GOOGLE_APP_LEAD = 'A calendar you\'ve just added often has phone sync turned off. To turn it on (Android and iPhone):';
    /** In order; *word* is drawn bold and {name} is the calendar's name (calendar_name()). */
    const GOOGLE_APP_STEPS = array(
        'Open the Google Calendar app on your phone.',
        'Tap the Menu icon (☰) in the top-left corner.',
        'Scroll to the bottom and tap *Settings*.',
        'Find your Google account. If the club calendar isn\'t listed, tap *Show more*.',
        'Tap {name}.',
        'Turn *Sync* on. Give it a few minutes, then tap Menu (☰) and *Refresh*.',
    );
    /** 2.1.1: the link and Copy link, for any other calendar app. */
    const OTHER_APP_TITLE = 'Another calendar app?';
    const COPIED_WORDS = 'Copied';
    const COPIED_STATUS_WORDS = 'Link copied';
    /** 2.1.1: the privacy note in two parts; the first is drawn bold. */
    const PRIVACY_KEEP_WORDS = 'Anyone with this link can see your calendar, so keep it to yourself.';
    const PRIVACY_DELAY_WORDS = 'Google can take several hours to show a change; the club still emails you when a session is cancelled.';
    /** 2.1.1: inside the Someone else has your link? card, once Make a new link is opened. */
    const NEW_LINK_WORDS = 'Your old link stops working. Remove the old calendar from your phone and add the new one.';
    const REMINDER_WORDS = 'Email me the day before each session I\'ve booked';
    const OFF_ADMIN_WORDS = 'The club calendar is switched off (Club Membership → Calendar).';
    /** 2.1.1: a member's line above the Reminders card while the calendar is switched off. */
    const OFF_MEMBER_WORDS = 'The club calendar isn\'t switched on yet.';

    private static $registered = false;
    /** The signing key, once read in this request. */
    private static $secret = null;
    /** One unknown-venue log check per request. */
    private static $venue_logged = false;
    private static $page_assets_done = false;

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Added once, from team_oversight_init(). */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle_feed'));
        add_action('admin_post_nopriv_' . self::ACTION, array(__CLASS__, 'handle_feed'));
        add_action('admin_post_' . self::SETTINGS_ACTION, array(__CLASS__, 'handle_settings'));
        add_action('admin_post_' . self::ADMIN_ACTION, array(__CLASS__, 'handle_admin_reset'));
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'render_shortcode'));
        add_action('template_redirect', array(__CLASS__, 'maybe_no_cache'), 9);
        add_action('template_redirect', array(__CLASS__, 'handle_member_post'), 10);
        // An order of theirs with program lines paid, cancelled or refunded: that account's calendar is built again.
        add_action('woocommerce_order_status_changed', array(__CLASS__, 'order_changed'), 20, 1);
        add_action('woocommerce_order_refunded', array(__CLASS__, 'order_changed'), 20, 1);
        // A merge or its undo: every account in it is built again.
        add_action('murvc_account_merged', array(__CLASS__, 'after_merge'), 10, 2);
        add_action('murvc_account_merge_undone', array(__CLASS__, 'after_merge'), 10, 2);
    }

    // ------------------------------------------------------------------
    // The signing key
    // ------------------------------------------------------------------

    /**
     * The key links are signed with, read straight from the table (never
     * get_option(): a stale "doesn't exist" must never lead to a new key),
     * made once with random_bytes() and INSERT IGNORE when there is none,
     * then read back. Throws when it can't be read.
     */
    private static function secret() {
        if (is_string(self::$secret) && strlen(self::$secret) >= 32) {
            return self::$secret;
        }
        $stored = self::read_secret();
        if ($stored === null) {
            global $wpdb;
            try {
                $fresh = bin2hex(random_bytes(32));
            } catch (\Throwable $e) {
                throw new \RuntimeException('The calendar signing key could not be made.');
            }
            $wpdb->query($wpdb->prepare(
                "INSERT IGNORE INTO {$wpdb->options} (option_name, option_value, autoload) VALUES (%s, %s, 'no')",
                self::SECRET_OPTION, $fresh
            ));
            wp_cache_delete(self::SECRET_OPTION, 'options');
            $notoptions = wp_cache_get('notoptions', 'options');
            if (is_array($notoptions) && isset($notoptions[self::SECRET_OPTION])) {
                unset($notoptions[self::SECRET_OPTION]);
                wp_cache_set('notoptions', $notoptions, 'options');
            }
            $stored = self::read_secret();
        }
        if ($stored === null || strlen($stored) < 32) {
            throw new \RuntimeException('The calendar signing key could not be read.');
        }
        self::$secret = $stored;
        return $stored;
    }

    /** The stored key, or null when there is no row. Throws when the read fails. */
    private static function read_secret() {
        global $wpdb;
        $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::SECRET_OPTION));
        if ((string) $wpdb->last_error !== '') {
            throw new \RuntimeException('The calendar signing key could not be read.');
        }
        return $row ? (string) $row->option_value : null;
    }

    /** Activation: make the key when there is none. Never throws. */
    public static function ensure_secret() {
        try {
            self::secret();
            return true;
        } catch (\Throwable $e) {
            return false;
        }
    }

    /** Tests only: forget the key this request read. */
    public static function forget_secret() {
        self::$secret = null;
    }

    // ------------------------------------------------------------------
    // Links
    // ------------------------------------------------------------------

    /** The account's link generation (0: no link yet). */
    public static function gen($user_id) {
        $uid = intval($user_id);
        if ($uid <= 0) {
            return 0;
        }
        $gen = get_user_meta($uid, self::GEN_META, true);
        return (is_scalar($gen) && ctype_digit(trim((string) $gen))) ? intval(trim((string) $gen)) : 0;
    }

    /** Whether the account has a link (Member Lookup's Calendar row). */
    public static function has_link($user_id) {
        return self::gen($user_id) >= 1;
    }

    /** SIG for an account and a generation. Throws when the key can't be read. */
    private static function signature($user_id, $gen) {
        return substr(hash_hmac('sha256', 'murvc-calendar|' . intval($user_id) . '|' . intval($gen), self::secret()), 0, 32);
    }

    /** The feed address for a token ID.SIG. */
    private static function feed_url($token) {
        return admin_url('admin-post.php?action=' . self::ACTION . '&c=' . rawurlencode((string) $token));
    }

    /**
     * The account's link (https), or '' when it has none and $make is false,
     * or the account is gone. With $make, an account with no link gets its
     * first (GEN 1, logged as made by the member). Throws when the key can't
     * be read.
     */
    public static function link_for($user_id, $make = false) {
        $uid = intval($user_id);
        if ($uid <= 0 || !get_userdata($uid)) {
            return '';
        }
        self::secret();
        $gen = self::gen($uid);
        if ($gen < 1) {
            if (!$make) {
                return '';
            }
            $gen = self::new_link($uid, 'member');
            if ($gen < 1) {
                return '';
            }
        }
        return self::feed_url($uid . '.' . self::signature($uid, $gen));
    }

    /**
     * A new link: GEN up by one (1 for the first), the cached calendar
     * dropped, one calendar log line. $by: member or admin. Returns the new
     * GEN, 0 for an account that doesn't exist.
     */
    public static function new_link($user_id, $by = 'member') {
        $uid = intval($user_id);
        if ($uid <= 0 || !get_userdata($uid)) {
            return 0;
        }
        $old = self::gen($uid);
        $gen = $old + 1;
        update_user_meta($uid, self::GEN_META, $gen);
        self::drop_cache($uid);
        self::log(($old < 1 ? 'Club calendar link made' : 'Club calendar link made new') . ' for user #' . $uid
            . ($by === 'admin' ? ' by an administrator.' : ' by the member.'), $uid);
        return $gen;
    }

    /**
     * A token's account: array(user_id, state) with state current (the
     * account's GEN) or old (one of the OLD_GENS generations before it; for
     * an account that no longer exists, merged away or deleted, any GEN 1 to
     * OLD_GENS), else null. Compared with hash_equals(). Throws when the key
     * can't be read.
     */
    public static function check($c) {
        if (!is_string($c) || preg_match('/^([1-9][0-9]{0,17})\.([0-9a-f]{32})$/D', $c, $m) !== 1) {
            return null;
        }
        $uid = intval($m[1]);
        $sig = $m[2];
        self::secret();
        if (get_userdata($uid)) {
            $gen = self::gen($uid);
            if ($gen >= 1 && hash_equals(self::signature($uid, $gen), $sig)) {
                return array('user_id' => $uid, 'state' => 'current');
            }
            $low = $gen >= 1 ? max(1, $gen - self::OLD_GENS) : 1;
            $high = $gen >= 1 ? $gen - 1 : self::OLD_GENS;
        } else {
            $low = 1;
            $high = self::OLD_GENS;
        }
        for ($g = $low; $g <= $high; $g++) {
            if (hash_equals(self::signature($uid, $g), $sig)) {
                // 2.1.0 review: an old link answers an empty calendar, which wipes the member's
                // events from their app. Confirm it straight from the database first; a failed read
                // throws (503, try again), and a GEN the cache missed makes the link current.
                $fresh = self::fresh_gen($uid);
                if ($fresh >= 1 && hash_equals(self::signature($uid, $fresh), $sig)) {
                    return array('user_id' => $uid, 'state' => 'current');
                }
                return array('user_id' => $uid, 'state' => 'old');
            }
        }
        return null;
    }

    /**
     * 2.1.0 review: the account's GEN read straight from the database (0 for
     * an account that doesn't exist or has none). Throws on a failed read,
     * so a database error is never taken for a gone account.
     */
    private static function fresh_gen($user_id) {
        global $wpdb;
        $uid = intval($user_id);
        $wpdb->last_error = '';
        $exists = $wpdb->get_var($wpdb->prepare("SELECT ID FROM {$wpdb->users} WHERE ID = %d", $uid));
        if ($wpdb->last_error !== '') {
            throw new RuntimeException('the account could not be read');
        }
        if ($exists === null) {
            return 0;
        }
        $gen = $wpdb->get_var($wpdb->prepare("SELECT meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key = %s ORDER BY umeta_id DESC LIMIT 1", $uid, self::GEN_META));
        if ($wpdb->last_error !== '') {
            throw new RuntimeException('the account could not be read');
        }
        return (is_scalar($gen) && ctype_digit(trim((string) $gen))) ? intval(trim((string) $gen)) : 0;
    }

    // ------------------------------------------------------------------
    // The feed
    // ------------------------------------------------------------------

    /** admin_post(_nopriv)_murvc_calendar: prints feed_answer() and stops. */
    public static function handle_feed() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $answer = self::feed_answer($method, wp_unslash($_GET));
        if (!headers_sent()) {
            status_header($answer['status']);
            header_remove('Last-Modified');
            foreach ($answer['headers'] as $name => $value) {
                header($name . ': ' . $value, true);
            }
        }
        if ($method !== 'HEAD') {
            echo $answer['body']; // text/calendar or text/plain built here, sent with nosniff.
        }
        exit;
    }

    /**
     * The whole answer to one fetch, without output (the tests call it):
     * array(status, headers, body). $get is the unslashed query.
     */
    public static function feed_answer($method, $get) {
        $method = strtoupper((string) $method);
        $get = is_array($get) ? $get : array();
        if ($method !== 'GET' && $method !== 'HEAD') {
            $out = self::answer(405, 'text/plain; charset=utf-8', 'Use GET.');
            $out['headers']['Allow'] = 'GET, HEAD';
            return $out;
        }
        $c = isset($get['c']) && is_string($get['c']) ? trim($get['c']) : '';
        try {
            $found = self::check($c);
        } catch (\Throwable $e) {
            return self::head_only($method, self::unavailable(300));
        }
        if ($found === null) {
            return self::head_only($method, self::answer(404, 'text/plain; charset=utf-8', self::NOT_FOUND_WORDS));
        }
        $settings = self::settings();
        $name = self::calendar_name($settings);
        if ($found['state'] === 'old') {
            return self::head_only($method, self::calendar_answer(self::ics(array(), $name, time())));
        }
        $uid = intval($found['user_id']);
        if (empty($settings['on']) && !user_can($uid, 'manage_options')) {
            // 2.1.0 review: confirm "off" from the database, so a failed settings read is never
            // taken for long off (an empty calendar); a failed read asks the app to try again.
            if (class_exists('TeamOversight_Program_Setup') && method_exists('TeamOversight_Program_Setup', 'read_option_fresh')) {
                $raw = TeamOversight_Program_Setup::read_option_fresh(self::SETTINGS_OPTION);
                if ($raw === null) {
                    return self::head_only($method, self::unavailable(300));
                }
                $settings = self::normalise_settings($raw);
            }
        }
        if (empty($settings['on']) && !user_can($uid, 'manage_options')) {
            if (self::off_long($settings)) {
                return self::head_only($method, self::calendar_answer(self::ics(array(), $name, time())));
            }
            return self::head_only($method, self::unavailable(3600));
        }
        try {
            $body = self::cached_build($uid);
        } catch (\Throwable $e) {
            return self::head_only($method, self::unavailable(300));
        }
        return self::head_only($method, self::calendar_answer($body));
    }

    /** A HEAD answer keeps the headers and drops the body. */
    private static function head_only($method, array $answer) {
        if ($method === 'HEAD') {
            $answer['body'] = '';
        }
        return $answer;
    }

    /** Switched off for more than OFF_GRACE_DAYS (never switched on counts as long ago). */
    private static function off_long(array $settings) {
        $since = intval($settings['off_since']);
        return $since <= 0 || time() - $since > self::OFF_GRACE_DAYS * DAY_IN_SECONDS;
    }

    /** WordPress's no-cache headers (an Expires in the past, no-store), noindex and nosniff. */
    private static function base_headers() {
        $base = function_exists('wp_get_nocache_headers') ? wp_get_nocache_headers() : array();
        $out = array();
        foreach (is_array($base) ? $base : array() as $name => $value) {
            if (is_string($value) && $value !== '') {
                $out[$name] = $value;
            }
        }
        if (!isset($out['Cache-Control'])) {
            $out['Cache-Control'] = 'no-cache, must-revalidate, max-age=0, no-store, private';
        } elseif (stripos($out['Cache-Control'], 'no-store') === false) {
            $out['Cache-Control'] .= ', no-store, private';
        }
        if (!isset($out['Expires'])) {
            $out['Expires'] = 'Wed, 11 Jan 1984 05:00:00 GMT';
        }
        $out['X-Robots-Tag'] = 'noindex, nofollow';
        $out['X-Content-Type-Options'] = 'nosniff';
        return $out;
    }

    private static function answer($status, $type, $body) {
        $headers = self::base_headers();
        $headers['Content-Type'] = $type;
        return array('status' => intval($status), 'headers' => $headers, 'body' => (string) $body);
    }

    private static function calendar_answer($body) {
        $out = self::answer(200, 'text/calendar; charset=utf-8', $body);
        $out['headers']['Content-Disposition'] = 'inline; filename="calendar.ics"';
        return $out;
    }

    private static function unavailable($retry) {
        $out = self::answer(503, 'text/plain; charset=utf-8', self::UNAVAILABLE_WORDS);
        $out['headers']['Retry-After'] = (string) intval($retry);
        return $out;
    }

    /**
     * The account's calendar from the cache (same GEN and version) or built
     * and kept for CACHE_SECONDS. Throws when a source failed.
     */
    private static function cached_build($user_id) {
        $uid = intval($user_id);
        $gen = self::gen($uid);
        $version = self::version();
        $cached = get_transient(self::CACHE_PREFIX . $uid);
        if (is_array($cached) && isset($cached['gen'], $cached['version'], $cached['body']) && is_string($cached['body'])
            && intval($cached['gen']) === $gen && intval($cached['version']) === $version) {
            return $cached['body'];
        }
        $mark = get_transient(self::DROP_PREFIX . $uid);
        $body = self::build($uid);
        if (get_transient(self::DROP_PREFIX . $uid) === $mark) {
            set_transient(self::CACHE_PREFIX . $uid, array('gen' => $gen, 'version' => $version, 'body' => $body), self::CACHE_SECONDS);
        }
        return $body;
    }

    /** Tests: the account's cached copy (gen, version, body), or null. */
    public static function cached($user_id) {
        $cached = get_transient(self::CACHE_PREFIX . intval($user_id));
        return is_array($cached) ? $cached : null;
    }

    /**
     * The account's calendar: the events from BACK_DAYS before today (site
     * date) to AHEAD_DAYS after, at most MAX_EVENTS (past ones dropped
     * first, oldest first, then the furthest ahead). Throws when a source
     * failed.
     */
    public static function build($user_id, $now = null) {
        $today = current_time('Y-m-d');
        $events = self::events_for(intval($user_id), self::add_days($today, -self::BACK_DAYS), self::add_days($today, self::AHEAD_DAYS));
        return self::ics(self::cap($events, $today), self::calendar_name(), $now === null ? time() : intval($now));
    }

    /** At most MAX_EVENTS of events sorted by start: past ones (before $today) go first, oldest first, then the furthest ahead. */
    public static function cap(array $events, $today) {
        $over = count($events) - self::MAX_EVENTS;
        if ($over <= 0) {
            return $events;
        }
        $past = 0;
        foreach ($events as $event) {
            if ($event['date'] < $today) {
                $past++;
            }
        }
        $drop_past = min($over, $past);
        $events = array_slice($events, $drop_past);
        $over -= $drop_past;
        if ($over > 0) {
            $events = array_slice($events, 0, count($events) - $over);
        }
        return array_values($events);
    }

    // ------------------------------------------------------------------
    // Sources and events
    // ------------------------------------------------------------------

    /**
     * Every source's events for the account from $from to $to (local Y-m-d,
     * both included), checked (normalise_event()), each UID once, sorted by
     * start. Throws when a source throws or returns something that isn't a
     * list (logged at most once an hour).
     */
    public static function events_for($user_id, $from, $to) {
        $uid = intval($user_id);
        $sources = apply_filters(self::SOURCES_FILTER, array());
        $out = array();
        $seen = array();
        foreach (is_array($sources) ? $sources : array() as $key => $callable) {
            $key = (string) $key;
            if (preg_match(self::SOURCE_KEY_PATTERN, $key) !== 1 || !is_callable($callable)) {
                continue;
            }
            try {
                $list = call_user_func($callable, $uid, (string) $from, (string) $to);
                if (!is_array($list)) {
                    throw new \UnexpectedValueException('The source returned no list of events.');
                }
            } catch (\Throwable $e) {
                self::log_source_failure($key, $e);
                throw new \RuntimeException('The calendar source ' . $key . ' failed.', 0, $e);
            }
            foreach ($list as $raw) {
                $event = self::normalise_event($key, $raw, $uid);
                if ($event === null || $event['date'] < $from || $event['date'] > $to || isset($seen[$event['uid']])) {
                    continue;
                }
                $seen[$event['uid']] = true;
                $out[] = $event;
            }
        }
        usort($out, function ($a, $b) {
            if ($a['start_ts'] !== $b['start_ts']) {
                return $a['start_ts'] < $b['start_ts'] ? -1 : 1;
            }
            return strcmp($a['uid'], $b['uid']);
        });
        return $out;
    }

    /**
     * One source event checked and filled in, or null when it breaks a rule
     * (an id of the wrong shape, a bad date or time, an empty title).
     * Returns uid, source, id, date, start, end (HH:MM; '' all day), all_day,
     * start_ts, end_ts, end_date (the day after, all day), title, venue (a
     * code on the list, else ''), venue_name, location, notes, url.
     */
    public static function normalise_event($source, $raw, $user_id) {
        if (!is_array($raw) || preg_match(self::SOURCE_KEY_PATTERN, (string) $source) !== 1) {
            return null;
        }
        $id = isset($raw['id']) && is_scalar($raw['id']) ? (string) $raw['id'] : '';
        $date = isset($raw['date']) && is_scalar($raw['date']) ? trim((string) $raw['date']) : '';
        $start = isset($raw['start']) && is_scalar($raw['start']) ? trim((string) $raw['start']) : '';
        $end = isset($raw['end']) && is_scalar($raw['end']) ? trim((string) $raw['end']) : '';
        if (preg_match(self::EVENT_ID_PATTERN, $id) !== 1 || !self::valid_date($date)
            || ($start !== '' && !self::valid_time($start)) || ($end !== '' && !self::valid_time($end))) {
            return null;
        }
        $title = self::clean_text(isset($raw['title']) ? $raw['title'] : '', self::TITLE_MAX, false);
        if ($title === '') {
            return null;
        }
        $all_day = $start === '';
        if ($all_day) {
            $start_ts = self::local_ts($date, '00:00');
            $end_ts = $start_ts;
            $end = '';
        } else {
            $start_ts = self::local_ts($date, $start);
            if ($end === '') {
                $end_ts = $start_ts === null ? null : $start_ts + HOUR_IN_SECONDS;
                $end = $end_ts === null ? '' : wp_date('H:i', $end_ts);
            } else {
                $end_ts = self::local_ts($end <= $start ? self::add_days($date, 1) : $date, $end);
            }
        }
        if ($start_ts === null || $end_ts === null) {
            return null;
        }
        $venue = isset($raw['venue']) && is_scalar($raw['venue']) ? trim((string) $raw['venue']) : '';
        $location = '';
        $venue_name = '';
        if ($venue !== '') {
            $label = class_exists('TeamOversight_Venues') ? (string) TeamOversight_Venues::label($venue) : '';
            if ($label === '') {
                self::log_unknown_venue($venue);
                $venue = '';
            } else {
                $location = self::clean_text($label, self::LOCATION_MAX, false);
                $venue_name = self::clean_text(TeamOversight_Venues::name($venue), self::LOCATION_MAX, false);
            }
        } else {
            $location = self::clean_text(isset($raw['location']) ? $raw['location'] : '', self::LOCATION_MAX, false);
            $venue_name = $location;
        }
        $url = isset($raw['url']) && is_string($raw['url']) ? trim($raw['url']) : '';
        if ($url !== '' && !self::own_url($url)) {
            $url = '';
        }
        $source = (string) $source;
        return array(
            'uid' => $source . '-' . $id . '-u' . intval($user_id) . '@' . self::UID_DOMAIN,
            'source' => $source,
            'id' => $id,
            'date' => $date,
            'start' => $start,
            'end' => $end,
            'all_day' => $all_day,
            'start_ts' => $start_ts,
            'end_ts' => $end_ts,
            'end_date' => $all_day ? self::add_days($date, 1) : '',
            'title' => $title,
            'venue' => $venue,
            'venue_name' => $venue_name,
            'location' => $location,
            'notes' => self::clean_text(isset($raw['notes']) ? $raw['notes'] : '', self::NOTES_MAX, true),
            'url' => $url,
        );
    }

    /** An address on this site (it starts with home_url()) that esc_url_raw() leaves as it is. */
    private static function own_url($url) {
        $home = untrailingslashit(home_url());
        if ($url !== $home && strpos($url, $home . '/') !== 0 && strpos($url, $home . '?') !== 0) {
            return false;
        }
        return esc_url_raw($url, array('http', 'https')) === $url;
    }

    /** Plain text: valid UTF-8, no control characters (line breaks kept when $multiline), trimmed, at most $max characters. */
    private static function clean_text($value, $max, $multiline) {
        if (!is_scalar($value)) {
            return '';
        }
        $text = function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8((string) $value, true) : (string) $value;
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        if (!$multiline) {
            $text = str_replace("\n", ' ', $text);
        }
        $text = trim((string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $text));
        if ($multiline) {
            $text = (string) preg_replace("/\n{3,}/", "\n\n", $text);
        }
        $length = function_exists('mb_strlen') ? mb_strlen($text, 'UTF-8') : strlen($text);
        if ($length > $max) {
            $text = rtrim(function_exists('mb_substr') ? mb_substr($text, 0, $max, 'UTF-8') : substr($text, 0, $max));
        }
        return $text;
    }

    /** A real Y-m-d. */
    private static function valid_date($ymd) {
        return is_string($ymd) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $ymd, $m) === 1 && checkdate(intval($m[2]), intval($m[3]), intval($m[1]));
    }

    /** HH:MM, 24 hour. */
    private static function valid_time($hm) {
        return is_string($hm) && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $hm) === 1;
    }

    /** Y-m-d plus whole days (calendar days, no clock). */
    private static function add_days($ymd, $days) {
        $parts = array_map('intval', explode('-', (string) $ymd));
        if (count($parts) !== 3) {
            return (string) $ymd;
        }
        return gmdate('Y-m-d', gmmktime(0, 0, 0, $parts[1], $parts[2], $parts[0]) + intval($days) * DAY_IN_SECONDS);
    }

    /** A local wall-clock date and time (the site's zone) as a timestamp, or null. */
    private static function local_ts($date, $hm) {
        if (!self::valid_date($date) || !self::valid_time($hm)) {
            return null;
        }
        try {
            $when = new DateTimeImmutable($date . ' ' . $hm . ':00', wp_timezone());
            return $when->getTimestamp();
        } catch (\Exception $e) {
            return null;
        }
    }

    /** A local date and time (the site's zone, daylight saving included) in UTC as YYYYMMDDTHHMMSSZ; '' for bad input. */
    public static function to_utc($date, $hm) {
        $ts = self::local_ts((string) $date, (string) $hm);
        return $ts === null ? '' : gmdate('Ymd\THis\Z', $ts);
    }

    /** A TEXT value: backslash, semicolon, comma and line breaks escaped; other control characters dropped. */
    public static function escape_text($text) {
        $text = function_exists('wp_check_invalid_utf8') ? wp_check_invalid_utf8((string) $text, true) : (string) $text;
        $text = str_replace(array("\r\n", "\r"), "\n", $text);
        $text = (string) preg_replace('/[\x00-\x09\x0B-\x1F\x7F]/', '', $text);
        return str_replace(array('\\', ';', ',', "\n"), array('\\\\', '\\;', '\\,', '\\n'), $text);
    }

    /**
     * One content line folded at FOLD_BYTES bytes (each continuation line
     * starts with a space), never inside a UTF-8 character. No line end:
     * ics() joins the lines with CRLF.
     */
    public static function fold($line) {
        $line = (string) $line;
        $out = '';
        $limit = self::FOLD_BYTES;
        while (strlen($line) > $limit) {
            $cut = $limit;
            while ($cut > 0 && (ord($line[$cut]) & 0xC0) === 0x80) {
                $cut--;
            }
            if ($cut <= 0) {
                $cut = $limit;
            }
            $out .= substr($line, 0, $cut) . "\r\n ";
            $line = (string) substr($line, $cut);
            $limit = self::FOLD_BYTES - 1;
        }
        return $out . $line;
    }

    /**
     * The calendar text (pure): the header, one VEVENT per event as
     * normalise_event() gives them, every line folded and ended with CRLF.
     * $now is DTSTAMP's time.
     */
    public static function ics(array $events, $name, $now) {
        $lines = array(
            'BEGIN:VCALENDAR',
            'VERSION:2.0',
            'PRODID:' . self::PRODID,
            'CALSCALE:GREGORIAN',
            'METHOD:PUBLISH',
            'X-WR-CALNAME:' . self::escape_text($name),
            'X-WR-TIMEZONE:' . self::escape_text(wp_timezone_string()),
            'REFRESH-INTERVAL;VALUE=DURATION:PT3H',
            'X-PUBLISHED-TTL:PT3H',
        );
        $stamp = gmdate('Ymd\THis\Z', intval($now));
        foreach ($events as $event) {
            if (!is_array($event) || !isset($event['uid'], $event['start_ts'], $event['end_ts'], $event['title'])) {
                continue;
            }
            $lines[] = 'BEGIN:VEVENT';
            $lines[] = 'UID:' . $event['uid'];
            $lines[] = 'DTSTAMP:' . $stamp;
            if (!empty($event['all_day'])) {
                $lines[] = 'DTSTART;VALUE=DATE:' . str_replace('-', '', (string) $event['date']);
                $lines[] = 'DTEND;VALUE=DATE:' . str_replace('-', '', (string) $event['end_date']);
            } else {
                $lines[] = 'DTSTART:' . gmdate('Ymd\THis\Z', intval($event['start_ts']));
                $lines[] = 'DTEND:' . gmdate('Ymd\THis\Z', intval($event['end_ts']));
            }
            $lines[] = 'SUMMARY:' . self::escape_text($event['title']);
            if (isset($event['location']) && (string) $event['location'] !== '') {
                $lines[] = 'LOCATION:' . self::escape_text($event['location']);
            }
            if (isset($event['notes']) && (string) $event['notes'] !== '') {
                $lines[] = 'DESCRIPTION:' . self::escape_text($event['notes']);
            }
            if (isset($event['url']) && (string) $event['url'] !== '') {
                $lines[] = 'URL:' . preg_replace('/[\x00-\x20\x7F]/', '', (string) $event['url']);
            }
            $lines[] = 'STATUS:CONFIRMED';
            $lines[] = 'TRANSP:OPAQUE';
            $lines[] = 'END:VEVENT';
        }
        $lines[] = 'END:VCALENDAR';
        return implode("\r\n", array_map(array(__CLASS__, 'fold'), $lines)) . "\r\n";
    }

    // ------------------------------------------------------------------
    // Logging (at most once an hour)
    // ------------------------------------------------------------------

    private static function log($message, $user_id = 0) {
        if (!class_exists('TeamOversight_Log')) {
            return;
        }
        $args = intval($user_id) > 0 ? array('user_id' => intval($user_id)) : array();
        TeamOversight_Log::add(self::LOG_TYPE, $message, $args);
    }

    private static function log_source_failure($key, $e) {
        if (get_transient(self::SOURCE_LOG_MARK) !== false) {
            return;
        }
        set_transient(self::SOURCE_LOG_MARK, 1, HOUR_IN_SECONDS);
        self::log('Club calendar: the ' . $key . ' source failed (' . get_class($e) . '), so calendar fetches answered try again later. Logged at most once an hour.');
    }

    private static function log_unknown_venue($code) {
        if (self::$venue_logged) {
            return;
        }
        self::$venue_logged = true;
        if (get_transient(self::VENUE_LOG_MARK) !== false) {
            return;
        }
        set_transient(self::VENUE_LOG_MARK, 1, HOUR_IN_SECONDS);
        $shown = substr((string) preg_replace('/[^A-Za-z0-9-]/', '', (string) $code), 0, 12);
        self::log('Club calendar: an event names the venue code ' . ($shown !== '' ? $shown : '(unreadable)') . ', which isn\'t on the venue list, so it shows with no location. Logged at most once an hour.');
    }

    // ------------------------------------------------------------------
    // The cache and the version
    // ------------------------------------------------------------------

    /** One account's cached calendar dropped (built again on its next fetch). */
    public static function drop_cache($user_id) {
        $uid = intval($user_id);
        if ($uid > 0) {
            delete_transient(self::CACHE_PREFIX . $uid);
            // 2.1.0 review: a mark a build already running reads again before it stores, so it
            // never puts back a copy made before this drop (a payment landing mid-build).
            set_transient(self::DROP_PREFIX . $uid, uniqid('', true), self::CACHE_SECONDS);
        }
    }

    /** The calendar version (0 before the first bump). */
    public static function version() {
        $value = get_option(self::VERSION_OPTION, 0);
        return is_scalar($value) ? max(0, intval($value)) : 0;
    }

    /** The version as stored, read past the object cache (pre_option filters still apply); 0 when none or unreadable. */
    private static function fresh_version() {
        global $wpdb;
        $pre = apply_filters('pre_option_' . self::VERSION_OPTION, false, self::VERSION_OPTION, 0);
        $pre = apply_filters('pre_option', $pre, self::VERSION_OPTION, 0);
        if ($pre !== false) {
            return is_scalar($pre) ? max(0, intval($pre)) : 0;
        }
        $raw = $wpdb->get_var($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::VERSION_OPTION));
        if ($raw === null || (string) $wpdb->last_error !== '') {
            return 0;
        }
        $value = maybe_unserialize($raw);
        return is_scalar($value) ? max(0, intval($value)) : 0;
    }

    /**
     * Every account's calendar is built again on its next fetch: the version
     * up by one, under a short named lock, from the stored value (never a
     * cached copy alone), autoloaded. Never throws.
     */
    public static function bump_version() {
        global $wpdb;
        try {
            $lock = 'murvc_calendar_version_' . md5((string) $wpdb->prefix);
            $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 2)', $lock));
            try {
                $next = max(self::fresh_version(), self::version()) + 1;
                wp_cache_delete('alloptions', 'options');
                wp_cache_delete(self::VERSION_OPTION, 'options');
                update_option(self::VERSION_OPTION, $next, true);
            } finally {
                if ($got !== null && intval($got) === 1) {
                    $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
                }
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /** woocommerce_order_status_changed / woocommerce_order_refunded: an order with program lines drops its customer's calendar. */
    public static function order_changed($order_id) {
        try {
            $order = function_exists('wc_get_order') ? wc_get_order(intval($order_id)) : false;
            if (!($order instanceof WC_Order)) {
                return;
            }
            $uid = intval($order->get_customer_id());
            if ($uid <= 0 || !class_exists('TeamOversight_Program_Sessions')) {
                return;
            }
            foreach ($order->get_items() as $item) {
                if ($item instanceof WC_Order_Item_Product && TeamOversight_Program_Sessions::program_of_product(intval($item->get_product_id())) !== null) {
                    self::drop_cache($uid);
                    return;
                }
            }
        } catch (\Throwable $e) {
            return;
        }
    }

    /** murvc_account_merged / murvc_account_merge_undone: every account in it is built again. */
    public static function after_merge($keep_id, $other_ids = array()) {
        self::drop_cache($keep_id);
        foreach ((array) $other_ids as $uid) {
            self::drop_cache($uid);
        }
    }

    // ------------------------------------------------------------------
    // Settings
    // ------------------------------------------------------------------

    /** The settings as stored, cleaned: on, off_since, name, page_id. */
    public static function normalise_settings($raw) {
        $raw = is_array($raw) ? $raw : array();
        $name = isset($raw['name']) && is_string($raw['name']) ? trim($raw['name']) : '';
        return array(
            'on' => !empty($raw['on']),
            'off_since' => isset($raw['off_since']) && is_scalar($raw['off_since']) ? max(0, intval($raw['off_since'])) : 0,
            'name' => $name,
            'page_id' => isset($raw['page_id']) && is_scalar($raw['page_id']) ? max(0, intval($raw['page_id'])) : 0,
        );
    }

    public static function settings() {
        return self::normalise_settings(get_option(self::SETTINGS_OPTION, array()));
    }

    /** Whether the calendar is switched on. */
    public static function on() {
        $settings = self::settings();
        return $settings['on'];
    }

    /** The calendar's name: the setting, else the site's name. */
    public static function calendar_name($settings = null) {
        $settings = is_array($settings) ? $settings : self::settings();
        if ($settings['name'] !== '') {
            return $settings['name'];
        }
        $site = trim(html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'));
        return $site !== '' ? $site : 'Club calendar';
    }

    /** A published page holding [club_calendar]. */
    private static function page_ok($page_id) {
        $post = intval($page_id) > 0 ? get_post(intval($page_id)) : null;
        return $post instanceof WP_Post && $post->post_type === 'page' && $post->post_status === 'publish'
            && has_shortcode((string) $post->post_content, self::SHORTCODE);
    }

    /** The My calendar page's address when it is set, published and holds [club_calendar]; else ''. */
    public static function page_url() {
        $settings = self::settings();
        if (!self::page_ok($settings['page_id'])) {
            return '';
        }
        $url = get_permalink($settings['page_id']);
        return is_string($url) ? $url : '';
    }

    /** Whether the member turned day-before reminders off on the My calendar page. */
    public static function reminders_off($user_id) {
        $uid = intval($user_id);
        return $uid > 0 && get_user_meta($uid, self::REMINDERS_META, true) === 'off';
    }

    private static function result($ok, $changed, $message, array $errors = array()) {
        return array('ok' => (bool) $ok, 'changed' => (bool) $changed, 'message' => (string) $message, 'errors' => $errors);
    }

    /**
     * The one writer of the settings. $fields: on (bool), name (plain text,
     * unslashed and through sanitize_text_field(); text it would still
     * change is refused), page_id (0 = none, else a published page holding
     * [club_calendar]). Administrators only. Under a named lock, the row read
     * fresh, off_since stamped (switched off: now; switched on: 0; still
     * off: kept), written autoloaded, read back; then one calendar log line
     * and the version raised. Returns array(ok, changed, message, errors).
     */
    public static function save_settings($fields, $actor) {
        $fields = is_array($fields) ? $fields : array();
        $actor = intval($actor);
        if ($actor <= 0 || !user_can($actor, 'manage_options')) {
            return self::result(false, false, 'Only an administrator can change the calendar settings. Nothing was saved.');
        }
        $on = !empty($fields['on']);
        $name = isset($fields['name']) && is_scalar($fields['name']) ? trim((string) $fields['name']) : '';
        $page_id = isset($fields['page_id']) && is_scalar($fields['page_id']) && ctype_digit((string) $fields['page_id']) ? intval($fields['page_id']) : -1;
        $errors = array();
        if ($name !== sanitize_text_field($name)) {
            $errors[] = 'The calendar name must be plain text.';
        } elseif ((function_exists('mb_strlen') ? mb_strlen($name, 'UTF-8') : strlen($name)) > self::NAME_MAX) {
            $errors[] = 'The calendar name can be at most ' . self::NAME_MAX . ' characters.';
        }
        if ($page_id < 0) {
            $errors[] = 'Choose a page from the list, or none.';
        } elseif ($page_id > 0 && !self::page_ok($page_id)) {
            $errors[] = 'The My calendar page must be a published page holding [' . self::SHORTCODE . ']. Add it to the page first.';
        }
        if (!empty($errors)) {
            return self::result(false, false, 'Nothing was saved.', $errors);
        }

        global $wpdb;
        $lock = 'murvc_calendar_settings_' . md5((string) $wpdb->prefix);
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 5)', $lock));
        if ($got !== null && intval($got) !== 1) {
            return self::result(false, false, 'Someone else is saving the calendar settings. Try again in a minute. Nothing was saved.');
        }
        try {
            $raw = class_exists('TeamOversight_Program_Setup') && method_exists('TeamOversight_Program_Setup', 'read_option_fresh')
                ? TeamOversight_Program_Setup::read_option_fresh(self::SETTINGS_OPTION)
                : get_option(self::SETTINGS_OPTION, array());
            if ($raw === null) {
                return self::result(false, false, 'The calendar settings couldn\'t be read, so nothing was saved. Reload and try again.');
            }
            $before = self::normalise_settings($raw);
            $after = array(
                'on' => $on,
                'off_since' => $on ? 0 : ($before['on'] ? time() : $before['off_since']),
                'name' => $name,
                'page_id' => $page_id,
            );
            if ($after === $before) {
                return self::result(true, false, 'Nothing changed.');
            }
            wp_cache_delete('alloptions', 'options');
            wp_cache_delete(self::SETTINGS_OPTION, 'options');
            update_option(self::SETTINGS_OPTION, $after, true);
            wp_cache_delete(self::SETTINGS_OPTION, 'options');
            $check = class_exists('TeamOversight_Program_Setup') && method_exists('TeamOversight_Program_Setup', 'read_option_fresh')
                ? TeamOversight_Program_Setup::read_option_fresh(self::SETTINGS_OPTION)
                : get_option(self::SETTINGS_OPTION, array());
            if (!is_array($check) || self::normalise_settings($check) !== $after) {
                return self::result(false, false, 'The database did not take the change. Nothing was saved: try again.');
            }
        } finally {
            if ($got !== null) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
        }
        self::log('Club calendar settings saved: ' . implode('; ', self::settings_changes($before, $after)) . '.');
        self::bump_version();
        return self::result(true, true, 'Saved.');
    }

    /** What a settings save changed, in words for the log line. */
    private static function settings_changes(array $before, array $after) {
        $parts = array();
        if ($before['on'] !== $after['on']) {
            $parts[] = $after['on'] ? 'switched on' : 'switched off';
        }
        if ($before['name'] !== $after['name']) {
            $parts[] = 'name ' . ($before['name'] !== '' ? $before['name'] : '(the site name)') . ' -> ' . ($after['name'] !== '' ? $after['name'] : '(the site name)');
        }
        if ($before['page_id'] !== $after['page_id']) {
            $parts[] = 'My calendar page ' . ($after['page_id'] > 0 ? '#' . $after['page_id'] . ' ' . (string) get_post_field('post_title', $after['page_id'], 'raw') : 'none');
        }
        if (empty($parts)) {
            $parts[] = 'off since kept';
        }
        return $parts;
    }

    /** admin-post murvc_calendar_settings: Save or Refresh every calendar, then back to the page. */
    public static function handle_settings() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can do this.'), '', array('response' => 403));
        }
        self::process_settings($_POST, get_current_user_id());
        wp_safe_redirect(admin_url('admin.php?page=' . self::PAGE_SLUG));
        exit;
    }

    /**
     * The settings post without the redirect (the tests call it). $post is
     * slashed, as WordPress gives it: do (save | refresh), on, name, page_id
     * and _wpnonce for SETTINGS_NONCE. The poster must be the signed-in
     * administrator. Leaves the outcome (and after a refused save what was
     * typed) in the poster's flash. Returns save_settings()'s result.
     */
    public static function process_settings($post, $user_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $uid = intval($user_id);
        $do = isset($p['do']) && is_string($p['do']) ? sanitize_key($p['do']) : 'save';
        $typed = array(
            'on' => isset($p['on']) && is_scalar($p['on']) && (string) $p['on'] === '1',
            'name' => isset($p['name']) && is_scalar($p['name']) ? sanitize_text_field(TeamOversight_Log::cut_bytes((string) $p['name'], self::NAME_MAX * 4)) : '',
            'page_id' => isset($p['page_id']) && is_scalar($p['page_id']) ? trim((string) $p['page_id']) : '0',
        );
        $nonce = isset($p['_wpnonce']) && is_string($p['_wpnonce']) ? $p['_wpnonce'] : '';
        if ($uid <= 0 || get_current_user_id() !== $uid || !user_can($uid, 'manage_options')) {
            return self::result(false, false, 'Only an administrator can change the calendar settings. Nothing was saved.');
        }
        if ($nonce === '' || !wp_verify_nonce($nonce, self::SETTINGS_NONCE)) {
            $result = self::result(false, false, 'This page has expired. Reload it and try again. Nothing was saved.');
        } elseif ($do === 'refresh') {
            self::bump_version();
            self::log('Club calendar: every calendar refreshed (each is built again on its next fetch).');
            $result = self::result(true, true, 'Done. Every calendar is built again on its next fetch.');
        } else {
            $result = self::save_settings($typed, $uid);
        }
        set_transient(self::SETTINGS_FLASH_PREFIX . $uid, array(
            'ok' => $result['ok'],
            'changed' => $result['changed'],
            'message' => $result['message'],
            'errors' => $result['errors'],
            'typed' => ($result['ok'] || $do === 'refresh') ? null : $typed,
        ), self::FLASH_SECONDS);
        return $result;
    }

    private static function take_settings_flash() {
        $name = self::SETTINGS_FLASH_PREFIX . get_current_user_id();
        $flash = get_transient($name);
        if ($flash !== false) {
            delete_transient($name);
        }
        return is_array($flash) ? $flash : null;
    }

    /** How many accounts have a link (the GEN meta rows). */
    public static function link_count() {
        global $wpdb;
        return intval($wpdb->get_var($wpdb->prepare("SELECT COUNT(*) FROM {$wpdb->usermeta} WHERE meta_key = %s", self::GEN_META)));
    }

    /** Club Membership → Calendar (manage_options). */
    public static function render_admin_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can see this page.'));
        }
        $flash = self::take_settings_flash();
        $stored = self::settings();
        $typed = ($flash !== null && isset($flash['typed']) && is_array($flash['typed'])) ? $flash['typed'] : null;
        $form = $typed !== null
            ? array('on' => !empty($typed['on']), 'name' => (string) $typed['name'], 'page_id' => intval($typed['page_id']))
            : array('on' => $stored['on'], 'name' => $stored['name'], 'page_id' => $stored['page_id']);
        $site = trim(html_entity_decode((string) get_bloginfo('name'), ENT_QUOTES, 'UTF-8'));
        $pages = get_pages(array('post_status' => 'publish', 'sort_column' => 'post_title', 'sort_order' => 'ASC'));
        $count = self::link_count();
        $page_url = self::page_url();
        echo '<div class="wrap"><h1>Calendar</h1>';
        echo '<p class="description" style="max-width:760px;">Each member has one private calendar link, shown on the My calendar page. They add it once to Google, Apple or Outlook calendar and it updates itself: a new booking appears and a cancelled session goes. Club Programs sessions are in it.</p>';
        if ($flash !== null) {
            $type = empty($flash['ok']) ? 'error' : (!empty($flash['changed']) ? 'success' : 'info');
            echo '<div class="notice notice-' . esc_attr($type) . ' inline"><p>' . esc_html(isset($flash['message']) && is_scalar($flash['message']) ? (string) $flash['message'] : '') . '</p>';
            if (!empty($flash['errors']) && is_array($flash['errors'])) {
                echo '<ul style="list-style:disc;margin-left:20px;">';
                foreach ($flash['errors'] as $error) {
                    if (is_scalar($error)) {
                        echo '<li>' . esc_html((string) $error) . '</li>';
                    }
                }
                echo '</ul>';
            }
            if ($typed !== null) {
                echo '<p>The form below still holds what you typed.</p>';
            }
            echo '</div>';
        }

        echo '<div style="background:#fff;border:1px solid #ccd0d4;padding:15px 20px;margin:20px 0;">';
        echo '<h2 style="margin-top:0;">Settings</h2>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SETTINGS_ACTION) . '"><input type="hidden" name="do" value="save">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::SETTINGS_NONCE)) . '">';
        echo '<table class="form-table" role="presentation"><tbody>';
        $off_line = '';
        if (!$stored['on'] && $stored['off_since'] > 0) {
            $off_line = 'Switched off on ' . wp_date('j M Y, g:ia', $stored['off_since']) . '. '
                . (self::off_long($stored) ? 'Members\' calendars now answer empty.' : 'Members\' calendars answer try again later until 7 days after that, then empty.');
        }
        echo '<tr><th scope="row">Calendar</th><td><label><input type="checkbox" name="on" value="1"' . checked($form['on'], true, false) . '> Switched on</label>'
            . '<p class="description">While it is off, members\' links answer try again later for 7 days, then an empty calendar, and the My calendar page shows no link. An administrator\'s own link still answers, to test it.</p>'
            . ($off_line !== '' ? '<p>' . esc_html($off_line) . '</p>' : '') . '</td></tr>';
        echo '<tr><th scope="row"><label for="murvc-cal-name">Calendar name</label></th><td><input type="text" id="murvc-cal-name" name="name" class="regular-text" maxlength="' . self::NAME_MAX . '" value="' . esc_attr($form['name']) . '" placeholder="' . esc_attr($site) . '">'
            . '<p class="description">What calendar apps call it. Blank: the site\'s name.</p></td></tr>';
        echo '<tr><th scope="row"><label for="murvc-cal-page">My calendar page</label></th><td><select id="murvc-cal-page" name="page_id"><option value="0">None</option>';
        foreach ((array) $pages as $page) {
            if (!($page instanceof WP_Post)) {
                continue;
            }
            $holds = has_shortcode((string) $page->post_content, self::SHORTCODE);
            echo '<option value="' . intval($page->ID) . '"' . selected($form['page_id'], intval($page->ID), false) . '>'
                . esc_html(get_the_title($page) . ($holds ? ' (holds [' . self::SHORTCODE . '])' : '')) . '</option>';
        }
        echo '</select><p class="description">A published page holding [' . esc_html(self::SHORTCODE) . ']. The emails and the Book pages link to it.'
            . ($page_url !== '' ? ' Now: <a href="' . esc_url($page_url) . '">' . esc_html($page_url) . '</a>' : '') . '</p></td></tr>';
        echo '</tbody></table><p><button type="submit" class="button button-primary">Save</button></p></form>';
        echo '</div>';

        echo '<div style="background:#fff;border:1px solid #ccd0d4;padding:15px 20px;margin:20px 0;">';
        echo '<h2 style="margin-top:0;">Refresh every calendar</h2>';
        echo '<p class="description">Each calendar is kept for 30 minutes after it is built. Saving the venues, a program\'s session details or these settings, renaming a program, and cancelling a session already make every calendar build again; use this after any other change members should see.</p>';
        echo '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '">';
        echo '<input type="hidden" name="action" value="' . esc_attr(self::SETTINGS_ACTION) . '"><input type="hidden" name="do" value="refresh">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::SETTINGS_NONCE)) . '">';
        echo '<p><button type="submit" class="button">Refresh every calendar</button></p></form>';
        echo '<p>' . esc_html($count === 1 ? '1 account has a calendar link.' : number_format_i18n($count) . ' accounts have a calendar link.') . '</p>';
        echo '</div>';

        if (class_exists('TeamOversight_Venues') && method_exists('TeamOversight_Venues', 'render_box')) {
            echo TeamOversight_Venues::render_box(); // Built from escaped parts; carries id="venues".
        }
        echo '</div>';
    }

    // ------------------------------------------------------------------
    // Member Lookup: Make a new link
    // ------------------------------------------------------------------

    /** admin-post murvc_calendar_admin: Make a new link for one account, then back to their Member Lookup page. */
    public static function handle_admin_reset() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can do this.'), '', array('response' => 403));
        }
        $out = self::process_admin_reset($_POST, get_current_user_id());
        wp_safe_redirect($out['redirect']);
        exit;
    }

    /**
     * Make a new link without the redirect (the tests call it). $post: the
     * slashed request (user, _wpnonce for ADMIN_NONCE_PREFIX + user id).
     * Administrators only; the new link is never shown to them (the member
     * opens My calendar). Leaves a notice for the person's page. Returns
     * array(ok, message, redirect, refused ('' or cap, nonce, missing, none,
     * key)).
     */
    public static function process_admin_reset($post, $actor_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $actor = intval($actor_id);
        $uid = isset($p['user']) && is_scalar($p['user']) ? absint($p['user']) : 0;
        $lookup = class_exists('TeamOversight_Member_Lookup') && method_exists('TeamOversight_Member_Lookup', 'profile_url');
        $out = array(
            'ok' => false,
            'message' => '',
            'redirect' => ($lookup && $uid > 0) ? TeamOversight_Member_Lookup::profile_url($uid) : admin_url('admin.php?page=club-membership-lookup'),
            'refused' => '',
        );
        if ($actor <= 0 || !user_can($actor, 'manage_options')) {
            $out['message'] = 'Only administrators can do this.';
            $out['refused'] = 'cap';
            return $out;
        }
        $flash = class_exists('TeamOversight_Member_Lookup') ? TeamOversight_Member_Lookup::NEWS_FLASH_PREFIX : 'murvc_lookup_news_flash_';
        $finish = function ($ok, $message, $refused = '') use (&$out, $actor, $flash) {
            $out['ok'] = $ok;
            $out['message'] = $message;
            $out['refused'] = $refused;
            set_transient($flash . $actor, array($ok ? 'success' : 'error', $message), 5 * MINUTE_IN_SECONDS);
            return $out;
        };
        $nonce = isset($p['_wpnonce']) && is_string($p['_wpnonce']) ? $p['_wpnonce'] : '';
        if ($uid <= 0 || $nonce === '' || !wp_verify_nonce($nonce, self::ADMIN_NONCE_PREFIX . $uid)) {
            return $finish(false, 'This page has expired, so nothing was changed. Reload it and try again.', 'nonce');
        }
        if (!get_userdata($uid)) {
            return $finish(false, 'No account with that ID. It may have been deleted.', 'missing');
        }
        if (!self::has_link($uid)) {
            return $finish(false, 'This account has no calendar link yet, so nothing was changed.', 'none');
        }
        try {
            self::secret();
        } catch (\Throwable $e) {
            return $finish(false, 'The calendar\'s key can\'t be read, so nothing was changed. Try again in a few minutes.', 'key');
        }
        self::new_link($uid, 'admin');
        return $finish(true, 'Done. Their old calendar link has stopped working. They add the new one from the My calendar page.');
    }

    // ------------------------------------------------------------------
    // The My calendar page ([club_calendar])
    // ------------------------------------------------------------------

    /** The page being drawn holds [club_calendar] in its own content. */
    private static function on_calendar_page() {
        if (is_admin() || !function_exists('get_queried_object')) {
            return false;
        }
        $post = get_queried_object();
        return $post instanceof WP_Post && has_shortcode((string) $post->post_content, self::SHORTCODE);
    }

    /** The page being drawn, else the My calendar page, else home. */
    private static function current_page_url() {
        $id = function_exists('get_queried_object_id') ? intval(get_queried_object_id()) : 0;
        $url = $id > 0 ? get_permalink($id) : '';
        if (!is_string($url) || $url === '') {
            $url = self::page_url();
        }
        return $url !== '' ? $url : home_url('/');
    }

    /** Never cached or indexed (the Club Programs portal's own rule when it is there). */
    private static function no_cache() {
        if (class_exists('TeamOversight_Programs') && method_exists('TeamOversight_Programs', 'no_cache')) {
            TeamOversight_Programs::no_cache();
            return;
        }
        if (!defined('DONOTCACHEPAGE')) {
            define('DONOTCACHEPAGE', true);
        }
        if (!headers_sent()) {
            nocache_headers();
            header('X-Robots-Tag: noindex, nofollow', true);
        }
    }

    /** template_redirect 9: before any output, when the page's own content holds [club_calendar]. */
    public static function maybe_no_cache() {
        if (self::on_calendar_page()) {
            self::no_cache();
        }
    }

    /** template_redirect 10: the page's two member posts, then back to the page (Post/Redirect/Get). */
    public static function handle_member_post() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : '';
        if ($method !== 'POST' || !isset($_POST[self::MEMBER_FIELD]) || !self::on_calendar_page() || !is_user_logged_in()) {
            return;
        }
        self::process_member_post($_POST, get_current_user_id());
        wp_safe_redirect(self::current_page_url(), 303);
        exit;
    }

    /** Whether the account's link part is shown: the calendar is on, or an administrator (to test it while off). */
    private static function link_shown($user_id) {
        return self::on() || user_can(intval($user_id), 'manage_options');
    }

    /**
     * One member post (the tests call it). $post is slashed, as WordPress
     * gives it: MEMBER_FIELD (new_link | reminders), MEMBER_NONCE_FIELD for
     * MEMBER_NONCE_PREFIX + the account id, and reminders = 1 when ticked.
     * Only the signed-in account ($user_id must be it) is ever changed.
     * Leaves a notice in the member's flash. Returns array(ok, message,
     * refused ('' or action, user, nonce, off, key)).
     */
    public static function process_member_post($post, $user_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $uid = intval($user_id);
        $do = isset($p[self::MEMBER_FIELD]) && is_string($p[self::MEMBER_FIELD]) ? sanitize_key($p[self::MEMBER_FIELD]) : '';
        $out = array('ok' => false, 'message' => '', 'refused' => '');
        if (!in_array($do, self::MEMBER_ACTIONS, true)) {
            $out['refused'] = 'action';
            return $out;
        }
        if ($uid <= 0 || get_current_user_id() !== $uid || !get_userdata($uid)) {
            $out['refused'] = 'user';
            return $out;
        }
        $finish = function ($ok, $message, $refused = '') use (&$out, $uid) {
            $out['ok'] = $ok;
            $out['message'] = $message;
            $out['refused'] = $refused;
            set_transient(self::MEMBER_FLASH_PREFIX . $uid, array('ok' => $ok, 'message' => $message), self::FLASH_SECONDS);
            return $out;
        };
        $nonce = isset($p[self::MEMBER_NONCE_FIELD]) && is_string($p[self::MEMBER_NONCE_FIELD]) ? $p[self::MEMBER_NONCE_FIELD] : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, self::MEMBER_NONCE_PREFIX . $uid)) {
            return $finish(false, 'This page has expired, so nothing was changed. Try again.', 'nonce');
        }
        if ($do === 'reminders') {
            $want = isset($p['reminders']) && is_scalar($p['reminders']) && (string) $p['reminders'] === '1';
            if ($want) {
                delete_user_meta($uid, self::REMINDERS_META);
                return $finish(true, 'Saved. You\'ll get an email the day before each session you\'ve booked.');
            }
            update_user_meta($uid, self::REMINDERS_META, 'off');
            return $finish(true, 'Saved. No reminder emails.');
        }
        if (!self::link_shown($uid)) {
            return $finish(false, 'The club calendar is switched off, so no link was made.', 'off');
        }
        try {
            self::secret();
        } catch (\Throwable $e) {
            return $finish(false, 'Your link can\'t be made right now. Try again in a few minutes.', 'key');
        }
        self::new_link($uid, 'member');
        return $finish(true, 'Done. Your old link has stopped working. Add the new one below to your calendar.');
    }

    private static function take_member_flash($user_id) {
        $name = self::MEMBER_FLASH_PREFIX . intval($user_id);
        $flash = get_transient($name);
        if ($flash !== false) {
            delete_transient($name);
        }
        return is_array($flash) ? $flash : null;
    }

    /** A date as "Sun 24 Jan 2027" (the sessions' one spelling when it is there). */
    private static function date_words($ymd) {
        if (class_exists('TeamOversight_Program_Sessions') && method_exists('TeamOversight_Program_Sessions', 'date_label')) {
            $label = TeamOversight_Program_Sessions::date_label($ymd);
            if ($label !== '') {
                return $label;
            }
        }
        $parts = array_map('intval', explode('-', (string) $ymd));
        return count($parts) === 3 ? gmdate('D j M Y', gmmktime(0, 0, 0, $parts[1], $parts[2], $parts[0])) : (string) $ymd;
    }

    /** An event's time as "5:00pm to 7:00pm" (the Book page's spelling), or All day. */
    private static function time_words(array $event) {
        if (!empty($event['all_day'])) {
            return 'All day';
        }
        if (class_exists('TeamOversight_Program_Booking') && method_exists('TeamOversight_Program_Booking', 'group_label')) {
            $label = TeamOversight_Program_Booking::group_label($event['start'], $event['end']);
            if ($label !== '') {
                return $label;
            }
        }
        return (string) $event['start'] . ($event['end'] !== '' ? ' to ' . $event['end'] : '');
    }

    /**
     * The next NEXT_COUNT events from now: the same reader as the feed.
     * array(ok, events); ok false when a source failed.
     */
    public static function next_events($user_id, $count = self::NEXT_COUNT) {
        $today = current_time('Y-m-d');
        try {
            $events = self::events_for(intval($user_id), $today, self::add_days($today, self::AHEAD_DAYS));
        } catch (\Throwable $e) {
            return array('ok' => false, 'events' => array());
        }
        $now = time();
        $out = array();
        foreach ($events as $event) {
            if (empty($event['all_day']) && $event['end_ts'] < $now) {
                continue;
            }
            $out[] = $event;
            if (count($out) >= intval($count)) {
                break;
            }
        }
        return array('ok' => true, 'events' => $out);
    }

    /**
     * The page's styles and its Copy link script, once per request.
     * 2.1.1: cards, and every button drawn explicitly on a, button and
     * summary (the theme styles button elements only and resets summary).
     */
    private static function page_assets() {
        if (self::$page_assets_done) {
            return '';
        }
        self::$page_assets_done = true;
        $blue = 'var(--wp--preset--color--accent-2,#1f4e9c)';
        $btn = '.murvc-cal a.murvc-cal-btn,.murvc-cal button.murvc-cal-btn,.murvc-cal summary.murvc-cal-btn';
        $btn_on = '.murvc-cal a.murvc-cal-btn:hover,.murvc-cal button.murvc-cal-btn:hover,.murvc-cal summary.murvc-cal-btn:hover,'
            . '.murvc-cal a.murvc-cal-btn:focus,.murvc-cal button.murvc-cal-btn:focus,.murvc-cal summary.murvc-cal-btn:focus';
        $sec = '.murvc-cal a.murvc-cal-btn.murvc-cal-btn-secondary,.murvc-cal button.murvc-cal-btn.murvc-cal-btn-secondary,.murvc-cal summary.murvc-cal-btn.murvc-cal-btn-secondary';
        $sec_on = '.murvc-cal a.murvc-cal-btn.murvc-cal-btn-secondary:hover,.murvc-cal button.murvc-cal-btn.murvc-cal-btn-secondary:hover,.murvc-cal summary.murvc-cal-btn.murvc-cal-btn-secondary:hover,'
            . '.murvc-cal a.murvc-cal-btn.murvc-cal-btn-secondary:focus,.murvc-cal button.murvc-cal-btn.murvc-cal-btn-secondary:focus,.murvc-cal summary.murvc-cal-btn.murvc-cal-btn-secondary:focus';
        $ring = '.murvc-cal a.murvc-cal-btn:focus,.murvc-cal button.murvc-cal-btn:focus,.murvc-cal summary.murvc-cal-btn:focus,'
            . '.murvc-cal summary.murvc-cal-more-sum:focus,.murvc-cal a.murvc-cal-textlink:focus,.murvc-cal input.murvc-cal-link:focus,.murvc-cal input.murvc-cal-tick:focus';
        $ring_mouse = '.murvc-cal a.murvc-cal-btn:focus:not(:focus-visible),.murvc-cal button.murvc-cal-btn:focus:not(:focus-visible),.murvc-cal summary.murvc-cal-btn:focus:not(:focus-visible),'
            . '.murvc-cal summary.murvc-cal-more-sum:focus:not(:focus-visible),.murvc-cal a.murvc-cal-textlink:focus:not(:focus-visible),.murvc-cal input.murvc-cal-tick:focus:not(:focus-visible)';
        $muted = '#5a6372';
        return '<style>'
            . '.murvc-cal{max-width:720px;}'
            . '.murvc-cal .murvc-cal-card{background:#fff;border:1px solid #d9dee6;border-radius:8px;padding:16px 20px;margin:0 0 20px;box-sizing:border-box;}'
            . '.murvc-cal .murvc-cal-card h2{font-size:1.25em;line-height:1.3;margin:0 0 10px;padding:0;}'
            . '.murvc-cal .murvc-cal-card h3{font-size:1.05em;line-height:1.3;margin:0 0 8px;padding:0;}'
            . '.murvc-cal .murvc-cal-card p{margin:0 0 12px;}'
            . '.murvc-cal .murvc-cal-card form{margin:0;}'
            . '.murvc-cal .murvc-cal-card>:last-child,.murvc-cal .murvc-cal-card form>:last-child,.murvc-cal .murvc-cal-box>:last-child{margin-bottom:0;}'
            . '.murvc-cal p.murvc-cal-muted{color:' . $muted . ';font-size:0.9em;}'
            . '.murvc-cal p.murvc-cal-off{margin:0 0 12px;}'
            . '.murvc-cal .murvc-cal-notice{border-left:4px solid ' . $blue . ';background:#f2f5fa;border-radius:0 6px 6px 0;padding:8px 12px;margin:0 0 16px;}'
            . '.murvc-cal .murvc-cal-notice.murvc-cal-error{border-left-color:#c8102e;}'
            // Buttons: primary club blue, secondary white with a club-blue border.
            . '.murvc-cal .murvc-cal-buttons{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px;}'
            . $btn . '{display:inline-block;box-sizing:border-box;margin:0;background:' . $blue . ';color:#fff;border:2px solid ' . $blue . ';border-radius:6px;padding:9px 16px;font:inherit;font-weight:700;line-height:1.3;text-align:center;text-decoration:none;text-transform:none;letter-spacing:normal;box-shadow:none;cursor:pointer;list-style:none;}'
            . $btn_on . '{background:#13254a;border-color:#13254a;color:#fff;text-decoration:none;}'
            . $sec . '{background:#fff;color:' . $blue . ';border-color:' . $blue . ';}'
            . $sec_on . '{background:#eef2f9;color:#13254a;border-color:#13254a;}'
            . '.murvc-cal summary.murvc-cal-btn::-webkit-details-marker{display:none;}'
            . $ring . '{outline:3px solid #c8102e;outline-offset:2px;}'
            . $ring_mouse . '{outline:none;}'
            . '.murvc-cal a.murvc-cal-textlink{color:' . $blue . ';font-weight:600;text-decoration:underline;}'
            . '.murvc-cal a.murvc-cal-textlink:hover{color:#13254a;}'
            // The Google Calendar app's steps: a disclosure that looks clickable.
            . '.murvc-cal details.murvc-cal-more{margin:0 0 4px;}'
            . '.murvc-cal summary.murvc-cal-more-sum{display:inline-block;list-style:none;cursor:pointer;margin:0;padding:4px 2px;background:none;border:0;color:' . $blue . ';font-weight:700;line-height:1.4;text-decoration:none;}'
            . '.murvc-cal summary.murvc-cal-more-sum::-webkit-details-marker{display:none;}'
            . '.murvc-cal summary.murvc-cal-more-sum::before{content:"";display:inline-block;width:0.45em;height:0.45em;margin:0 0.65em 0.15em 0.15em;border-right:2px solid currentColor;border-bottom:2px solid currentColor;transform:rotate(-45deg);vertical-align:middle;transition:transform 0.15s ease;}'
            . '.murvc-cal details[open]>summary.murvc-cal-more-sum::before{transform:rotate(45deg);}'
            . '.murvc-cal summary.murvc-cal-more-sum:hover{color:#13254a;text-decoration:underline;}'
            . '.murvc-cal .murvc-cal-box{margin:8px 0 0;padding:12px 16px;background:#f7f9fc;border-radius:6px;}'
            . '.murvc-cal ol.murvc-cal-steps{list-style:decimal;margin:0;padding:0 0 0 1.4em;}'
            . '.murvc-cal ol.murvc-cal-steps li{margin:0 0 6px;padding:0;}'
            . '.murvc-cal ol.murvc-cal-steps li:last-child{margin-bottom:0;}'
            // Another calendar app: the link with Copy link beside it.
            . '.murvc-cal .murvc-cal-other{margin:16px 0 0;padding:16px 0 0;border-top:1px solid #e6eaf0;}'
            . '.murvc-cal label.murvc-cal-label{display:block;font-weight:600;margin:0 0 4px;}'
            . '.murvc-cal .murvc-cal-copyrow{display:flex;gap:8px;align-items:stretch;}'
            . '.murvc-cal input.murvc-cal-link{flex:1 1 auto;min-width:0;width:auto;max-width:none;margin:0;padding:8px 10px;font-size:14px;line-height:1.3;color:#1a1a1a;background:#f7f9fc;border:1px solid #b8c0cc;border-radius:6px;box-sizing:border-box;}'
            . '.murvc-cal .murvc-cal-copyrow button.murvc-cal-btn{flex:0 0 auto;min-width:7.5em;white-space:nowrap;}'
            . '.murvc-cal p.murvc-cal-copied{min-height:1.4em;margin:6px 0 0;font-size:0.9em;font-weight:600;color:#1d6b35;}'
            // The privacy note as a callout.
            . '.murvc-cal .murvc-cal-privacy{margin:16px 0 0;padding:10px 14px;background:#f2f5fa;border-left:4px solid ' . $blue . ';border-radius:0 6px 6px 0;}'
            . '.murvc-cal .murvc-cal-privacy p{margin:0 0 4px;}'
            . '.murvc-cal .murvc-cal-privacy p:last-child{margin:0;font-size:0.95em;color:#3d4554;}'
            // In your calendar now: one row per event.
            . '.murvc-cal ul.murvc-cal-events{list-style:none;margin:0;padding:0;}'
            . '.murvc-cal li.murvc-cal-event{display:flex;flex-wrap:wrap;align-items:baseline;gap:2px 14px;margin:0;padding:10px 0;border-top:1px solid #e6eaf0;}'
            . '.murvc-cal li.murvc-cal-event:first-child{border-top:0;padding-top:0;}'
            . '.murvc-cal li.murvc-cal-event:last-child{padding-bottom:0;}'
            . '.murvc-cal .murvc-cal-when{flex:0 0 auto;min-width:8.5em;font-weight:700;}'
            . '.murvc-cal .murvc-cal-time{flex:0 0 auto;min-width:10em;color:' . $muted . ';}'
            . '.murvc-cal .murvc-cal-what{flex:1 1 10em;min-width:0;}'
            . '.murvc-cal .murvc-cal-venue{display:block;color:' . $muted . ';font-size:0.9em;}'
            // Reminders: the tick beside its words.
            . '.murvc-cal p.murvc-cal-check label{display:flex;gap:8px;align-items:flex-start;cursor:pointer;}'
            . '.murvc-cal input.murvc-cal-tick{flex:0 0 auto;margin:0.25em 0 0;width:1.1em;height:1.1em;}'
            . '@media (max-width:600px){'
            . '.murvc-cal .murvc-cal-card{padding:14px 16px;}'
            . $btn . '{display:block;width:100%;}'
            . '.murvc-cal .murvc-cal-copyrow{flex-direction:column;}'
            . '.murvc-cal input.murvc-cal-link{font-size:16px;}'
            . '.murvc-cal li.murvc-cal-event{display:block;}'
            . '.murvc-cal .murvc-cal-when,.murvc-cal .murvc-cal-time,.murvc-cal .murvc-cal-what{display:block;min-width:0;}'
            . '}'
            . '@media (prefers-reduced-motion:reduce){.murvc-cal summary.murvc-cal-more-sum::before{transition:none;}}'
            . '</style>'
            . '<script>(function(){document.addEventListener("click",function(e){'
            . 'var b=e.target&&e.target.closest?e.target.closest(".murvc-cal-copy"):null;if(!b){return;}'
            . 'var i=document.getElementById(b.getAttribute("data-target"));if(!i){return;}'
            . 'var s=document.getElementById(b.getAttribute("data-status")||"");'
            . 'var done=function(){b.textContent=b.getAttribute("data-done")||"Copied";if(s){s.textContent=s.getAttribute("data-words")||"";}};'
            . 'var pick=function(){i.focus();i.select();try{if(document.execCommand("copy")){done();}}catch(x){}};'
            . 'if(navigator.clipboard&&window.isSecureContext){navigator.clipboard.writeText(i.value).then(done,pick);}else{pick();}'
            . '});})();</script>';
    }

    /** One of the page's member forms, posting back to the page itself. */
    private static function member_form_open($user_id, $do) {
        return '<form method="post" action="' . esc_url(self::current_page_url()) . '">'
            . '<input type="hidden" name="' . esc_attr(self::MEMBER_FIELD) . '" value="' . esc_attr($do) . '">'
            . '<input type="hidden" name="' . esc_attr(self::MEMBER_NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(self::MEMBER_NONCE_PREFIX . intval($user_id))) . '">';
    }

    /** [club_calendar]: the My calendar page. Never cached; '' inside wp_head. */
    public static function render_shortcode($atts = array()) {
        if (doing_action('wp_head')) {
            return '';
        }
        self::no_cache();
        if (!is_user_logged_in()) {
            return self::page_assets() . '<div class="murvc-cal">' . self::signed_out_card() . '</div>';
        }
        $uid = get_current_user_id();
        $flash = self::take_member_flash($uid);
        $html = self::page_assets() . '<div class="murvc-cal">';
        if ($flash !== null && isset($flash['message']) && is_scalar($flash['message']) && (string) $flash['message'] !== '') {
            $html .= '<p class="murvc-cal-notice' . (empty($flash['ok']) ? ' murvc-cal-error' : '') . '" role="status">' . esc_html((string) $flash['message']) . '</p>';
        }
        $on = self::on();
        $admin = user_can($uid, 'manage_options');
        if (!$on && $admin) {
            $html .= '<p class="murvc-cal-notice">' . esc_html(self::OFF_ADMIN_WORDS) . ' ' . esc_html('Your own link still answers, so you can test it.') . '</p>';
        }
        $last = '';
        if ($on || $admin) {
            $parts = self::link_part($uid);
            $html .= $parts['top'];
            $last = $parts['last'];
        } else {
            $html .= '<p class="murvc-cal-muted murvc-cal-off">' . esc_html(self::OFF_MEMBER_WORDS) . '</p>';
        }
        $html .= self::program_lines_card($uid);
        $html .= '<div class="murvc-cal-card murvc-cal-reminders"><h2>Reminders</h2>' . self::member_form_open($uid, 'reminders')
            . '<p class="murvc-cal-check"><label><input type="checkbox" class="murvc-cal-tick" name="reminders" value="1"' . (self::reminders_off($uid) ? '' : ' checked') . '> <span>' . esc_html(self::REMINDER_WORDS) . '</span></label></p>'
            . '<p><button type="submit" class="murvc-cal-btn">Save</button></p></form></div>';
        return $html . $last . '</div>';
    }

    /**
     * 2.2.0 (spec 4.1): before Reminders, one line per Club Program where
     * the account has a paid session from today on and a member change is
     * open to it, linking to that program's Book page (2.3.0: "NAME: can't
     * make a session? Press Can't make it on its Book page.",
     * TeamOversight_Program_Changes::calendar_lines()); ''
     * when there is none. Never an action itself.
     */
    private static function program_lines_card($uid) {
        if (!class_exists('TeamOversight_Program_Changes') || !method_exists('TeamOversight_Program_Changes', 'calendar_lines')) {
            return '';
        }
        try {
            $lines = TeamOversight_Program_Changes::calendar_lines(intval($uid));
        } catch (Throwable $e) {
            return '';
        }
        if (empty($lines)) {
            return '';
        }
        $html = '<div class="murvc-cal-card murvc-cal-programs"><h2>' . esc_html('Your sessions') . '</h2>';
        foreach ($lines as $line) {
            // 2.3.0 (layout 6.2): one sentence for every open outcome.
            $words = defined('TeamOversight_Program_Changes::CALENDAR_LINE_WORDS') ? TeamOversight_Program_Changes::CALENDAR_LINE_WORDS : $line['what'] . ' a session on its';
            $html .= '<p>' . esc_html($line['name'] . ': ' . $words . ' ')
                . '<a href="' . esc_url($line['url']) . '">Book page</a>.</p>';
        }
        return $html . '</div>';
    }

    /**
     * 2.1.1: signed out, a card with Log in (Ultimate Member's login page
     * with a way back, else WordPress's) and, when the site has a sign-up
     * page, New to the club? Create an account.
     */
    private static function signed_out_card() {
        $back = self::current_page_url();
        $login = class_exists('TeamOversight_Club_Documents_Route') && method_exists('TeamOversight_Club_Documents_Route', 'login_url')
            ? TeamOversight_Club_Documents_Route::login_url($back)
            : wp_login_url($back);
        $register = class_exists('TeamOversight_Program_Booking') && method_exists('TeamOversight_Program_Booking', 'register_url')
            ? (string) TeamOversight_Program_Booking::register_url($back)
            : '';
        $html = '<div class="murvc-cal-card murvc-cal-signin">'
            . '<p>' . esc_html(self::SIGNED_OUT_WORDS) . '</p>'
            . '<p><a class="murvc-cal-btn" href="' . esc_url($login) . '">Log in</a></p>';
        if ($register !== '') {
            $html .= '<p class="murvc-cal-new-account">' . esc_html('New to the club?') . ' <a class="murvc-cal-textlink" href="' . esc_url($register) . '">Create an account</a></p>';
        }
        return $html . '</div>';
    }

    /**
     * 2.1.1: the Google Calendar app's sync steps as an ordered list
     * (GOOGLE_APP_STEPS; *word* drawn bold, {name} the calendar's name).
     */
    public static function google_app_steps_html($name) {
        $items = '';
        foreach (self::GOOGLE_APP_STEPS as $step) {
            $text = (string) preg_replace('/\*([^*]+)\*/', '<strong>$1</strong>', esc_html($step));
            $items .= '<li>' . str_replace('{name}', esc_html((string) $name), $text) . '</li>';
        }
        return '<ol class="murvc-cal-steps">' . $items . '</ol>';
    }

    /**
     * The member's link part as two pieces: top (the Add it to your calendar
     * card: buttons, the Android line, the Google Calendar app's steps, the
     * link with Copy link, the privacy note; then the In your calendar now
     * card) and last (the Someone else has your link? card with Make a new
     * link, drawn after Reminders). When the link can't be read: top says
     * so and last is ''.
     */
    private static function link_part($user_id) {
        try {
            $link = self::link_for($user_id, true);
        } catch (\Throwable $e) {
            $link = '';
        }
        if ($link === '') {
            return array(
                'top' => '<div class="murvc-cal-card murvc-cal-add"><h2>Add it to your calendar</h2><p>' . esc_html('Your calendar link can\'t be shown right now. Try again in a few minutes.') . '</p></div>',
                'last' => '',
            );
        }
        $name = self::calendar_name();
        $webcal = (string) preg_replace('#^https?://#i', 'webcal://', $link);
        $google = 'https://calendar.google.com/calendar/render?cid=' . rawurlencode($webcal);
        $outlook = 'https://outlook.live.com/calendar/0/addfromweb?url=' . rawurlencode($link) . '&name=' . rawurlencode($name);
        $html = '<div class="murvc-cal-card murvc-cal-add"><h2>Add it to your calendar</h2>'
            . '<p>' . esc_html(self::ADD_INTRO_WORDS) . '</p>'
            . '<div class="murvc-cal-buttons">'
            . '<a class="murvc-cal-btn" href="' . esc_url($google) . '" target="_blank" rel="noopener noreferrer">Google Calendar</a>'
            . '<a class="murvc-cal-btn" href="' . esc_url($webcal, array('webcal')) . '">iPhone, iPad and Mac</a>'
            . '<a class="murvc-cal-btn" href="' . esc_url($outlook) . '" target="_blank" rel="noopener noreferrer">Outlook</a>'
            . '</div>'
            . '<p class="murvc-cal-muted murvc-cal-android">' . esc_html(self::ANDROID_WORDS) . '</p>'
            . '<details class="murvc-cal-more"><summary class="murvc-cal-more-sum">' . esc_html(self::GOOGLE_APP_TITLE) . '</summary>'
            . '<div class="murvc-cal-box"><p>' . esc_html(self::GOOGLE_APP_LEAD) . '</p>' . self::google_app_steps_html($name) . '</div></details>'
            . '<div class="murvc-cal-other"><h3>' . esc_html(self::OTHER_APP_TITLE) . '</h3>'
            . '<label class="murvc-cal-label" for="murvc-cal-link">Your calendar link</label>'
            . '<div class="murvc-cal-copyrow">'
            . '<input type="text" id="murvc-cal-link" class="murvc-cal-link" readonly value="' . esc_attr($link) . '">'
            . '<button type="button" class="murvc-cal-btn murvc-cal-btn-secondary murvc-cal-copy" data-target="murvc-cal-link" data-status="murvc-cal-copied" data-done="' . esc_attr(self::COPIED_WORDS) . '">Copy link</button>'
            . '</div>'
            . '<p class="murvc-cal-copied" id="murvc-cal-copied" role="status" aria-live="polite" data-words="' . esc_attr(self::COPIED_STATUS_WORDS) . '"></p>'
            . '</div>'
            . '<div class="murvc-cal-privacy"><p><strong>' . esc_html(self::PRIVACY_KEEP_WORDS) . '</strong></p><p>' . esc_html(self::PRIVACY_DELAY_WORDS) . '</p></div>'
            . '</div>';
        $next = self::next_events($user_id);
        $html .= '<div class="murvc-cal-card murvc-cal-now"><h2>In your calendar now</h2>';
        if (!$next['ok']) {
            $html .= '<p>' . esc_html('What\'s in your calendar can\'t be shown right now. Try again in a few minutes.') . '</p>';
        } elseif (empty($next['events'])) {
            $html .= '<p>' . esc_html('Nothing from today on.') . '</p>';
        } else {
            $html .= '<ul class="murvc-cal-events">';
            foreach ($next['events'] as $event) {
                $html .= '<li class="murvc-cal-event">'
                    . '<strong class="murvc-cal-when">' . esc_html(self::date_words($event['date'])) . '</strong>'
                    . '<span class="murvc-cal-time">' . esc_html(self::time_words($event)) . '</span>'
                    . '<span class="murvc-cal-what"><span class="murvc-cal-title">' . esc_html($event['title']) . '</span>'
                    . ($event['venue_name'] !== '' ? '<span class="murvc-cal-venue">' . esc_html($event['venue_name']) . '</span>' : '')
                    . '</span></li>';
            }
            $html .= '</ul>';
        }
        $html .= '</div>';
        $last = '<div class="murvc-cal-card murvc-cal-reset"><h2>Someone else has your link?</h2>'
            . '<details class="murvc-cal-new"><summary class="murvc-cal-btn murvc-cal-btn-secondary">Make a new link</summary>'
            . '<div class="murvc-cal-box">' . self::member_form_open($user_id, 'new_link')
            . '<p>' . esc_html(self::NEW_LINK_WORDS) . '</p>'
            . '<p><button type="submit" class="murvc-cal-btn">Yes, make a new link</button></p></form></div></details></div>';
        return array('top' => $html, 'last' => $last);
    }
}
