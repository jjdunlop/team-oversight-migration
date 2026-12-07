<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Club email copies (2.0.5, club request, 7 Dec 2026): a member can add up
 * to two more email addresses to their account (a junior adds a parent's).
 * Each one gets its own copy of the club's emails to that member: fee
 * reminders, trial emails, offer and not-selected emails, Social League
 * emails and club mailouts. Never sign-in, password or account emails.
 *
 * The addresses are the Ultimate Member fields notify_email_1 and
 * notify_email_2 (plain user meta, written by UM's sign-up and profile
 * forms; the fields themselves are a site setting kept outside this
 * repository). This class checks them on those forms (problems()),
 * tidies them after a save (settle()), sends a heads-up to a new address,
 * and runs the stop link every copy carries.
 *
 * The rules:
 *  - Copies are opt-in per sender: a sender adds the header
 *    X-MURVC-Copies: member to what it passes to TeamOversight_Email::send(),
 *    which always strips it and, only once the email itself went, sends one
 *    copy per address (send_copies()). Without the header nothing is copied.
 *  - Each copy is its own email, to that one address only: never Cc or Bcc,
 *    and the member's own address isn't in its headers.
 *  - A copy never goes to an address that gets the same send (its To, Cc or
 *    Bcc). An address that is another account's own email does get copies
 *    (club decision, 7 Dec 2026: a parent with their own account still gets
 *    copies of their child's emails).
 *  - Every copy carries a note at the top and a stop link (also as
 *    List-Unsubscribe). A stop takes the address off the account and
 *    remembers it (STOPPED_META), so the member can't add it back; an
 *    administrator can allow it again from Member Lookup.
 *  - The heads-up to a new address is limited (the sign-up form is open to
 *    anyone): see heads_up_hold(). One held back is logged; the address
 *    still gets copies, each with its note and stop link.
 *  - Names shown to the extra address (the heads-up, the note, the stop
 *    page) come from safe_name(), so they can't carry link-like text.
 *  - Club mailouts don't use the header: their copies are their own
 *    recipient rows (TeamOversight_Mailouts).
 *
 * Written from Ultimate Member's own hooks, never from user meta observers
 * (inside UM's updating_process window avoid_banned_keys() drops a key the
 * form doesn't list), as TeamOversight_Volunteers does.
 */
class TeamOversight_Email_Copies {

    /** The two extra addresses, in order (UM form fields). */
    const KEYS = array('notify_email_1', 'notify_email_2');
    /** Addresses that used the stop link (a list, lower-cased). */
    const STOPPED_META = 'murvc_copy_stopped';
    /** address => Y-m-d it was first seen on the account (for Member Lookup). */
    const ADDED_META = 'murvc_copy_added';
    /** The header a sender adds to ask for copies (value: member). */
    const HEADER = 'X-MURVC-Copies';
    /** The stop page: admin-post.php?action=murvc_copies&t=TOKEN (signed in or out). */
    const ACTION = 'murvc_copies';
    /** The key stop links are signed with (not autoloaded; made on first use; never the site's salts). */
    const SECRET_OPTION = 'murvc_copy_secret';
    const LOG_TYPE = 'email_copies';
    /** The heads-up to a new address: one single cron event per account and address, about a minute later. */
    const HEADS_UP_HOOK = 'murvc_copy_heads_up';
    const HEADS_UP_DELAY = 60;
    /**
     * The account's heads-up history: sha256 of the lower-cased address =>
     * when its last heads-up went (unix time). Kept when the address is
     * removed, so taking it off and adding it back sends nothing new; an
     * entry older than HEADS_UP_SAME_DAYS limits nothing and is dropped.
     */
    const HEADS_UP_META = 'murvc_copy_heads_up';
    /** Site-wide, per address: a transient named this + the first 40 hex of sha256(address), holding its send times. */
    const HEADS_UP_SEEN_PREFIX = 'murvc_cphu_';
    /** The limits (heads_up_hold()). */
    const HEADS_UP_SAME_DAYS = 90;
    const HEADS_UP_ACCOUNT_DAY = 4;
    const HEADS_UP_ADDRESS_DAY = 1;
    const HEADS_UP_ADDRESS_MONTH = 3;
    const HEADS_UP_MONTH_DAYS = 30;
    const HEADS_UP_HELD_WORDS = array(
        'not_approved' => 'the account isn\'t approved yet',
        'same_address' => 'this account sent it one in the last 90 days',
        'account_day' => 'this account sent 4 in the last 24 hours',
        'address_day' => 'the address had one in the last 24 hours',
        'address_month' => 'the address had 3 in the last 30 days',
    );
    /** safe_name(): at most this many characters, and the words used when no name is safe. */
    const NAME_MAX = 40;
    const NO_NAME = 'A club member';
    const ADDRESS_MAX = 100;
    const VIA = array('link', 'one_click');

    const STOPPED_MESSAGE = 'That address asked to stop getting copies from this account. Contact the club if that\'s a mistake.';

    private static $hooks_registered = false;
    /** user id => addresses() taken before a profile save. */
    private static $before = array();
    /** The signing key, once read in this request. */
    private static $secret = null;

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Added once, from team_oversight_init(). */
    public static function register_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('um_submit_form_errors_hook__profile', array(__CLASS__, 'check_profile_form'), 20, 2);
        add_action('um_submit_form_errors_hook__registration', array(__CLASS__, 'check_registration_form'), 20, 2);
        add_action('um_user_edit_profile', array(__CLASS__, 'before_profile_save'), 9, 2);
        add_action('um_user_after_updating_profile', array(__CLASS__, 'after_profile_save'), 5, 3);
        add_action('um_registration_set_extra_data', array(__CLASS__, 'after_registration'), 20, 3);
        add_action(self::HEADS_UP_HOOK, array(__CLASS__, 'deliver_heads_up'), 10, 2);
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle_stop'));
        add_action('admin_post_nopriv_' . self::ACTION, array(__CLASS__, 'handle_stop'));
        $email_changed = class_exists('TeamOversight_Email_Change') ? TeamOversight_Email_Change::ACTION : 'murvc_account_email_changed';
        add_action($email_changed, array(__CLASS__, 'after_email_change'), 10, 4);
    }

    /** um_submit_form_errors_hook__profile: refuse addresses that can't be used. */
    public static function check_profile_form($submitted_data, $form_data = array()) {
        self::check_form($submitted_data, $form_data, 'profile');
    }

    /** um_submit_form_errors_hook__registration: the same, for a new account. */
    public static function check_registration_form($submitted_data, $form_data = array()) {
        self::check_form($submitted_data, $form_data, 'register');
    }

    private static function check_form($submitted, $form_data, $mode) {
        if (!is_array($submitted) || !function_exists('UM') || !self::form_has_keys($submitted, $form_data)) {
            return;
        }
        $user_id = 0;
        if ($mode === 'profile') {
            $user_id = isset($submitted['user_id']) && is_scalar($submitted['user_id']) ? absint($submitted['user_id']) : 0;
            if ($user_id <= 0) {
                $user_id = get_current_user_id();
            }
        }
        $posted = array();
        foreach (array_merge(self::KEYS, array('user_email', 'username')) as $key) {
            if (array_key_exists($key, $submitted)) {
                $posted[$key] = $submitted[$key];
            }
        }
        $form = UM()->form();
        foreach (self::problems($user_id, $posted) as $key => $message) {
            if (is_object($form) && method_exists($form, 'add_error')) {
                $form->add_error($key, $message);
            }
        }
    }

    /** The form lists one of the KEYS (its fields), else posted one (no field list to read). */
    private static function form_has_keys(array $submitted, $form_data) {
        $fields = is_array($form_data) && isset($form_data['custom_fields']) ? maybe_unserialize($form_data['custom_fields']) : null;
        $names = is_array($fields) ? array_keys($fields) : array_keys($submitted);
        return (bool) array_intersect(self::KEYS, array_map('strval', $names));
    }

    /** um_user_edit_profile, priority 9: the addresses before UM writes the form (read only). */
    public static function before_profile_save($args, $form_data = array()) {
        if (!is_array($args)) {
            return;
        }
        $uid = 0;
        if (isset($args['user_id'])) {
            $uid = intval($args['user_id']);
        } elseif (isset($args['_user_id'])) {
            $uid = intval($args['_user_id']);
        }
        if ($uid > 0) {
            self::$before[$uid] = self::addresses($uid);
        }
    }

    /** um_user_after_updating_profile, priority 5: tidy the saved addresses and greet a new one. */
    public static function after_profile_save($to_update, $user_id = 0, $args = array()) {
        $uid = intval($user_id);
        if ($uid <= 0) {
            return;
        }
        $before = array_key_exists($uid, self::$before) ? self::$before[$uid] : null;
        unset(self::$before[$uid]);
        self::settle($uid, $before);
    }

    /** um_registration_set_extra_data, priority 20: a new account's addresses are all new. */
    public static function after_registration($user_id, $args = array(), $form_data = array()) {
        $uid = intval($user_id);
        if ($uid > 0) {
            self::settle($uid, array());
        }
    }

    /**
     * murvc_account_email_changed: when the account's new email is one of its
     * copy addresses, that key is cleared (no heads-up, no email): the account
     * gets the mail itself now.
     */
    public static function after_email_change($user_id, $old = '', $new = '', $journal_id = 0) {
        try {
            $uid = intval($user_id);
            $new = self::normalise($new);
            if ($uid <= 0 || $new === '') {
                return;
            }
            $cleared = false;
            foreach (self::KEYS as $key) {
                if (self::normalise(get_user_meta($uid, $key, true)) === $new) {
                    delete_user_meta($uid, $key);
                    $cleared = true;
                }
            }
            if (!$cleared) {
                return;
            }
            self::drop_added($uid, array($new));
            self::forget_um_cache($uid);
            TeamOversight_Log::add(self::LOG_TYPE, 'A copy address was taken off: it is now the account\'s own email', array('user_id' => $uid));
        } catch (\Throwable $e) {
            // A listener must never break the email change.
        }
    }

    // ------------------------------------------------------------------
    // Readers
    // ------------------------------------------------------------------

    /** An address as stored and compared: trimmed and lower-cased ('' for anything that isn't text). */
    public static function normalise($value) {
        return is_scalar($value) ? strtolower(trim((string) $value)) : '';
    }

    /** A value that can be an extra address: a valid email, at most ADDRESS_MAX characters, one address only. */
    public static function usable($address) {
        $address = (string) $address;
        return $address !== '' && strlen($address) <= self::ADDRESS_MAX && strpbrk($address, ',<>') === false && is_email($address) !== false;
    }

    /**
     * The extra addresses still on the account, in key order: valid,
     * lower-cased, each once, never the account's own email or an address
     * that stopped. Read when a copy is sent, so a change made any way
     * (the form, WP admin, the CLI) counts.
     */
    public static function addresses($user_id) {
        $user_id = intval($user_id);
        $user = $user_id > 0 ? get_userdata($user_id) : false;
        if (!$user) {
            return array();
        }
        $values = array();
        foreach (self::KEYS as $key) {
            $values[] = get_user_meta($user_id, $key, true);
        }
        return self::pick($values, (string) $user->user_email, self::stopped($user_id));
    }

    /**
     * addresses() for many accounts in two queries (the mailouts' Send and
     * its confirm screen): user id => addresses, only accounts with any.
     */
    public static function addresses_for(array $user_ids) {
        global $wpdb;
        $ids = array_values(array_unique(array_filter(array_map('intval', $user_ids), function ($id) {
            return $id > 0;
        })));
        $out = array();
        $keys = array_merge(self::KEYS, array(self::STOPPED_META));
        $key_sql = implode(',', array_map(function ($k) use ($wpdb) {
            return $wpdb->prepare('%s', $k);
        }, $keys));
        foreach (array_chunk($ids, 500) as $chunk) {
            $in = implode(',', $chunk);
            $meta = array();
            foreach ((array) $wpdb->get_results("SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta} WHERE meta_key IN ($key_sql) AND user_id IN ($in) ORDER BY umeta_id") as $row) {
                $uid = intval($row->user_id);
                // The first row of a key, as get_user_meta($id, $key, true) reads it.
                if (!isset($meta[$uid][$row->meta_key])) {
                    $meta[$uid][$row->meta_key] = $row->meta_value;
                }
            }
            if (!$meta) {
                continue;
            }
            $emails = array();
            foreach ((array) $wpdb->get_results('SELECT ID, user_email FROM ' . $wpdb->users . ' WHERE ID IN (' . implode(',', array_map('intval', array_keys($meta))) . ')') as $u) {
                $emails[intval($u->ID)] = (string) $u->user_email;
            }
            foreach ($meta as $uid => $m) {
                if (!isset($emails[$uid])) {
                    continue;
                }
                $values = array();
                foreach (self::KEYS as $key) {
                    $values[] = isset($m[$key]) ? maybe_unserialize($m[$key]) : '';
                }
                $stopped = self::clean_list(isset($m[self::STOPPED_META]) ? maybe_unserialize($m[self::STOPPED_META]) : array());
                $list = self::pick($values, $emails[$uid], $stopped);
                if ($list) {
                    $out[$uid] = $list;
                }
            }
        }
        return $out;
    }

    /** The rule addresses() and addresses_for() share. */
    private static function pick(array $values, $account_email, array $stopped) {
        $own = self::normalise($account_email);
        $out = array();
        foreach ($values as $value) {
            $address = self::normalise($value);
            if (!self::usable($address) || $address === $own || in_array($address, $stopped, true) || in_array($address, $out, true)) {
                continue;
            }
            $out[] = $address;
        }
        return $out;
    }

    /** The addresses that used the stop link on this account. */
    public static function stopped($user_id) {
        $user_id = intval($user_id);
        return $user_id > 0 ? self::clean_list(get_user_meta($user_id, self::STOPPED_META, true)) : array();
    }

    private static function clean_list($raw) {
        $raw = maybe_unserialize($raw);
        $out = array();
        foreach (is_array($raw) ? $raw : array() as $value) {
            $address = self::normalise($value);
            if ($address !== '' && is_email($address) && !in_array($address, $out, true)) {
                $out[] = $address;
            }
        }
        return $out;
    }

    /** address => Y-m-d first seen on the account. */
    public static function added($user_id) {
        $raw = intval($user_id) > 0 ? maybe_unserialize(get_user_meta(intval($user_id), self::ADDED_META, true)) : array();
        $out = array();
        foreach (is_array($raw) ? $raw : array() as $address => $date) {
            $address = self::normalise($address);
            if ($address !== '' && is_string($date) && preg_match('/^\d{4}-\d{2}-\d{2}$/D', $date)) {
                $out[$address] = $date;
            }
        }
        return $out;
    }

    /**
     * Which of these addresses are some account's own email: lower-cased
     * address => that account's id (the lowest id if two share it). Such an
     * address still gets copies (club decision, 7 Dec 2026); the mailouts
     * use this to leave out a copy whose address gets the mailout itself.
     */
    public static function account_ids(array $addresses) {
        global $wpdb;
        $list = array_values(array_unique(array_filter(array_map(array(__CLASS__, 'normalise'), $addresses), 'strlen')));
        $out = array();
        foreach (array_chunk($list, 200) as $chunk) {
            $in = implode(',', array_fill(0, count($chunk), '%s'));
            foreach ((array) $wpdb->get_results($wpdb->prepare("SELECT ID, user_email FROM {$wpdb->users} WHERE user_email IN ($in) ORDER BY ID", $chunk)) as $row) {
                $email = self::normalise($row->user_email);
                if (!isset($out[$email])) {
                    $out[$email] = intval($row->ID);
                }
            }
        }
        return $out;
    }

    /** Which of these addresses are some account's own email (lower-cased => true): Member Lookup's note. */
    public static function account_emails(array $addresses) {
        return array_fill_keys(array_keys(self::account_ids($addresses)), true);
    }

    /** Does the header list ask for copies (X-MURVC-Copies: member, any case)? */
    public static function wants_copies(array $headers) {
        foreach (self::header_lines($headers) as $line) {
            if (preg_match('/^\s*' . preg_quote(self::HEADER, '/') . '\s*:\s*member\s*$/i', $line)) {
                return true;
            }
        }
        return false;
    }

    /** The headers without any X-MURVC-Copies line (unchanged when there is none). */
    public static function strip_header(array $headers) {
        if (!self::has_header($headers, self::HEADER)) {
            return $headers;
        }
        return array_values(array_filter(self::header_lines($headers), function ($line) {
            return !self::is_header($line, TeamOversight_Email_Copies::HEADER);
        }));
    }

    /** The header a sender adds to ask for copies. */
    public static function member_header() {
        return self::HEADER . ': member';
    }

    /** Every header as one line (an entry holding several lines is split). */
    private static function header_lines(array $headers) {
        $lines = array();
        foreach ($headers as $header) {
            foreach (preg_split('/\r\n|\r|\n/', (string) $header) as $line) {
                if (trim($line) !== '') {
                    $lines[] = $line;
                }
            }
        }
        return $lines;
    }

    private static function is_header($line, $name) {
        return stripos(ltrim((string) $line), $name . ':') === 0;
    }

    private static function has_header(array $headers, $name) {
        foreach (self::header_lines($headers) as $line) {
            if (self::is_header($line, $name)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The member's name as the extra address sees it (the heads-up's subject
     * and body, the copy note, the stop page): the display name when it
     * holds only letters (any script), spaces, hyphens and apostrophes;
     * else the first and last name when they do; else NO_NAME. Anything
     * else in a name (dots, digits, @, slashes, colons) could make it read
     * as a link, and the sign-up form is open to anyone. At most NAME_MAX
     * characters.
     */
    public static function safe_name($user_id) {
        $user = intval($user_id) > 0 ? get_userdata(intval($user_id)) : false;
        if (!$user) {
            return self::NO_NAME;
        }
        $name = self::name_or_blank($user->display_name);
        if ($name === '') {
            $first = get_user_meta($user->ID, 'first_name', true);
            $last = get_user_meta($user->ID, 'last_name', true);
            $name = self::name_or_blank((is_scalar($first) ? (string) $first : '') . ' ' . (is_scalar($last) ? (string) $last : ''));
        }
        return $name !== '' ? $name : self::NO_NAME;
    }

    /** safe_name()'s rule for one piece of text: the name, cut to NAME_MAX, or '' when it holds anything but letters, spaces, hyphens and apostrophes. */
    private static function name_or_blank($text) {
        $name = trim((string) preg_replace('/\s+/u', ' ', TeamOversight_Email::decode(is_scalar($text) ? (string) $text : '')));
        if ($name === '' || preg_match('/^[\p{L}\p{M} \'\x{2019}-]+$/uD', $name) !== 1 || preg_match('/\p{L}/u', $name) !== 1) {
            return '';
        }
        if (preg_match('/^.{' . self::NAME_MAX . '}/us', $name, $m) === 1 && $m[0] !== $name) {
            $name = (string) preg_replace('/[ \'\x{2019}-]+$/u', '', $m[0]);
        }
        return $name;
    }

    /** The first word of safe_name(), for the stop page ('' when no name is safe). */
    private static function safe_first($user_id) {
        $name = self::safe_name($user_id);
        return $name === self::NO_NAME ? '' : (string) strtok($name, ' ');
    }

    /** An address for a log line: p***@e***.test. */
    public static function mask($address) {
        $address = self::normalise($address);
        $at = strrpos($address, '@');
        if ($at === false || $at === 0) {
            return '***';
        }
        $domain = substr($address, $at + 1);
        $dot = strrpos($domain, '.');
        $masked_domain = $dot === false ? substr($domain, 0, 1) . '***' : substr($domain, 0, 1) . '***' . substr($domain, $dot);
        return substr($address, 0, 1) . '***@' . $masked_domain;
    }

    // ------------------------------------------------------------------
    // The form check and the tidy after a save
    // ------------------------------------------------------------------

    /**
     * What's wrong with posted addresses: field => message ('' blank is
     * fine). Only the KEYS present in $posted are checked. The account's own
     * email is the posted user_email when there is one, else the stored one;
     * on a sign-up ($user_id 0) the posted username too when it is an email.
     * Shared by the UM forms and the tests.
     */
    public static function problems($user_id, array $posted) {
        $user_id = intval($user_id);
        $own = array();
        $posted_email = isset($posted['user_email']) && is_scalar($posted['user_email']) ? self::normalise(wp_unslash((string) $posted['user_email'])) : '';
        if ($posted_email !== '') {
            $own[] = $posted_email;
        } elseif ($user_id > 0) {
            $user = get_userdata($user_id);
            if ($user) {
                $own[] = self::normalise($user->user_email);
            }
        }
        if ($user_id <= 0 && isset($posted['username']) && is_scalar($posted['username'])) {
            $username = self::normalise(wp_unslash((string) $posted['username']));
            if ($username !== '' && is_email($username)) {
                $own[] = $username;
            }
        }
        $stopped = $user_id > 0 ? self::stopped($user_id) : array();
        $seen = array();
        $out = array();
        foreach (self::KEYS as $key) {
            if (!array_key_exists($key, $posted)) {
                continue;
            }
            if (!is_scalar($posted[$key])) {
                $out[$key] = 'Enter one email address, or leave this blank.';
                continue;
            }
            $value = trim(wp_unslash((string) $posted[$key]));
            if ($value === '') {
                continue;
            }
            $length = function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
            $address = self::normalise($value);
            if (strpbrk($value, ',<>') !== false) {
                $out[$key] = 'Enter one email address only.';
            } elseif ($length > self::ADDRESS_MAX) {
                $out[$key] = 'That address is too long. Use one of ' . self::ADDRESS_MAX . ' characters or fewer.';
            } elseif (!is_email($value)) {
                $out[$key] = 'Enter a valid email address, or leave this blank.';
            } elseif (in_array($address, $own, true)) {
                $out[$key] = 'That\'s this account\'s own email. Add a different address.';
            } elseif (in_array($address, $seen, true)) {
                $out[$key] = 'That\'s the same address as the one above.';
            } elseif (in_array($address, $stopped, true)) {
                $out[$key] = self::STOPPED_MESSAGE;
            }
            $seen[] = $address;
        }
        return $out;
    }

    /**
     * After a save: the stored values trimmed and lower-cased (written back
     * only when that changes them); each address new since $before (the
     * addresses() list before the save; null = no snapshot, then an address
     * with no added date counts as new) gets its added date and a queued
     * heads-up; an address no longer on the account loses its added date;
     * one log line each way (masked addresses); the KEYS taken out of UM's
     * submitted copy. Returns array(added, removed). Never breaks the save.
     */
    public static function settle($user_id, $before) {
        $report = array('added' => array(), 'removed' => array());
        $uid = intval($user_id);
        if ($uid <= 0) {
            return $report;
        }
        try {
            $wrote = false;
            foreach (self::KEYS as $key) {
                if (!metadata_exists('user', $uid, $key)) {
                    continue;
                }
                $raw = get_user_meta($uid, $key, true);
                $clean = self::normalise($raw);
                if (!is_scalar($raw) || (string) $raw !== $clean) {
                    update_user_meta($uid, $key, $clean);
                    $wrote = true;
                }
            }
            $now = self::addresses($uid);
            $added = self::added($uid);
            $known = is_array($before) ? array_map(array(__CLASS__, 'normalise'), $before) : array_keys($added);
            $today = current_time('Y-m-d');
            $dates_changed = false;
            foreach ($now as $address) {
                if (!in_array($address, $known, true)) {
                    $report['added'][] = $address;
                    $added[$address] = $today;
                    $dates_changed = true;
                    self::send_heads_up($uid, $address);
                } elseif (!isset($added[$address])) {
                    // First seen now (set some other way): dated, no heads-up.
                    $added[$address] = $today;
                    $dates_changed = true;
                }
            }
            foreach ($known as $address) {
                if ($address !== '' && !in_array($address, $now, true)) {
                    $report['removed'][] = $address;
                }
            }
            foreach (array_keys($added) as $address) {
                if (!in_array($address, $now, true)) {
                    unset($added[$address]);
                    $dates_changed = true;
                }
            }
            if ($dates_changed) {
                self::save_added($uid, $added);
                $wrote = true;
            }
            if ($report['added']) {
                TeamOversight_Log::add(self::LOG_TYPE, 'Added a copy address: ' . implode(', ', array_map(array(__CLASS__, 'mask'), $report['added'])), array('user_id' => $uid));
            }
            if ($report['removed']) {
                TeamOversight_Log::add(self::LOG_TYPE, 'Removed a copy address: ' . implode(', ', array_map(array(__CLASS__, 'mask'), $report['removed'])), array('user_id' => $uid));
            }
            if (self::forget_submitted($uid)) {
                $wrote = true;
            }
            if ($wrote) {
                self::forget_um_cache($uid);
            }
        } catch (\Throwable $e) {
            error_log('Club Manager: email copies tidy failed for user #' . $uid . ': ' . $e->getMessage());
        }
        return $report;
    }

    private static function save_added($user_id, array $added) {
        if ($added) {
            ksort($added);
            update_user_meta($user_id, self::ADDED_META, $added);
        } else {
            delete_user_meta($user_id, self::ADDED_META);
        }
    }

    private static function drop_added($user_id, array $addresses) {
        $added = self::added($user_id);
        $before = count($added);
        foreach ($addresses as $address) {
            unset($added[self::normalise($address)]);
        }
        if (count($added) !== $before) {
            self::save_added($user_id, $added);
        }
    }

    /**
     * Take the KEYS out of Ultimate Member's own copy of the sign-up form
     * (the user meta submitted), so the KEYS are the only copy. True when
     * it wrote.
     */
    public static function forget_submitted($user_id) {
        $user_id = intval($user_id);
        $submitted = $user_id > 0 ? get_user_meta($user_id, 'submitted', true) : null;
        if (!is_array($submitted)) {
            return false;
        }
        $changed = false;
        foreach (self::KEYS as $key) {
            if (array_key_exists($key, $submitted)) {
                unset($submitted[$key]);
                $changed = true;
            }
        }
        if ($changed) {
            // Slashed, because update_user_meta() unslashes: the rest of UM's copy goes back as it was read.
            update_user_meta($user_id, 'submitted', wp_slash($submitted));
        }
        return $changed;
    }

    /** Ultimate Member keeps its own copy of a profile; drop it after a write. */
    private static function forget_um_cache($user_id) {
        if (function_exists('UM')) {
            $um_user = UM()->user();
            if (is_object($um_user) && method_exists($um_user, 'remove_cache')) {
                $um_user->remove_cache($user_id);
            }
        }
    }

    // ------------------------------------------------------------------
    // The heads-up to a new address
    // ------------------------------------------------------------------

    /** Queue the heads-up (one single cron event per account and address, about a minute away). */
    public static function send_heads_up($user_id, $address) {
        $args = array(intval($user_id), self::normalise($address));
        if ($args[0] <= 0 || $args[1] === '') {
            return false;
        }
        if (wp_next_scheduled(self::HEADS_UP_HOOK, $args)) {
            return true;
        }
        return wp_schedule_single_event(time() + self::HEADS_UP_DELAY, self::HEADS_UP_HOOK, $args) !== false;
    }

    /**
     * The cron event: send the heads-up while the address is still on the
     * account (addresses(): never a stopped address or the account's own
     * email) and no limit holds it back (heads_up_hold(); one held back is
     * logged, and the address still gets copies, each with its note and
     * stop link). An address that is another account's own email gets one
     * too (club decision, 7 Dec 2026). Returns true when it went.
     */
    public static function deliver_heads_up($user_id, $address) {
        $uid = intval($user_id);
        $address = self::normalise($address);
        if ($uid <= 0 || $address === '' || !in_array($address, self::addresses($uid), true)) {
            return false;
        }
        $held = self::heads_up_hold($uid, $address);
        if ($held !== '') {
            TeamOversight_Log::add(self::LOG_TYPE, 'Heads-up about copies to ' . self::mask($address) . ' held back (' . self::HEADS_UP_HELD_WORDS[$held] . '); its copies still carry the note and the stop link', array('user_id' => $uid));
            return false;
        }
        try {
            list($subject, $email, $headers) = self::heads_up_email($uid, $address);
            $sent = TeamOversight_Email::send($address, $subject, $email, $headers);
        } catch (\Throwable $e) {
            $sent = false;
        }
        if ($sent) {
            self::note_heads_up($uid, $address);
        }
        TeamOversight_Log::add(self::LOG_TYPE, 'Heads-up about copies ' . ($sent ? 'sent to ' : 'to ') . self::mask($address) . ($sent ? '' : ' NOT delivered, check the site\'s mail setup'), array('user_id' => $uid));
        return $sent;
    }

    /**
     * Why a heads-up from this account to this address must wait ('' = it
     * can go; else a key of HEADS_UP_HELD_WORDS). Against abuse of the open
     * sign-up form: the account's Ultimate Member account_status is set and
     * isn't approved; this account sent this address one in the last
     * HEADS_UP_SAME_DAYS days; this account sent HEADS_UP_ACCOUNT_DAY in the
     * last 24 hours; site-wide, the address had HEADS_UP_ADDRESS_DAY in the
     * last 24 hours or HEADS_UP_ADDRESS_MONTH in the last 30 days.
     */
    public static function heads_up_hold($user_id, $address, $now = null) {
        $uid = intval($user_id);
        $address = self::normalise($address);
        $now = $now === null ? time() : intval($now);
        $status = get_user_meta($uid, 'account_status', true);
        if (is_scalar($status) && (string) $status !== '' && (string) $status !== 'approved') {
            return 'not_approved';
        }
        $history = self::heads_up_history($uid);
        $hash = hash('sha256', $address);
        if (isset($history[$hash]) && $now - $history[$hash] < self::HEADS_UP_SAME_DAYS * DAY_IN_SECONDS) {
            return 'same_address';
        }
        $today = 0;
        foreach ($history as $at) {
            $today += ($now - $at < DAY_IN_SECONDS) ? 1 : 0;
        }
        if ($today >= self::HEADS_UP_ACCOUNT_DAY) {
            return 'account_day';
        }
        $day = 0;
        $month = 0;
        foreach (self::heads_up_times($address) as $at) {
            $day += ($now - $at < DAY_IN_SECONDS) ? 1 : 0;
            $month += ($now - $at < self::HEADS_UP_MONTH_DAYS * DAY_IN_SECONDS) ? 1 : 0;
        }
        if ($day >= self::HEADS_UP_ADDRESS_DAY) {
            return 'address_day';
        }
        if ($month >= self::HEADS_UP_ADDRESS_MONTH) {
            return 'address_month';
        }
        return '';
    }

    /** The account's heads-up history (HEADS_UP_META): address hash => unix time, junk left out. */
    public static function heads_up_history($user_id) {
        $raw = intval($user_id) > 0 ? maybe_unserialize(get_user_meta(intval($user_id), self::HEADS_UP_META, true)) : array();
        $out = array();
        foreach (is_array($raw) ? $raw : array() as $hash => $at) {
            if (is_string($hash) && preg_match('/^[0-9a-f]{64}$/D', $hash) === 1 && is_numeric($at) && intval($at) > 0) {
                $out[$hash] = intval($at);
            }
        }
        return $out;
    }

    /** The site-wide transient's name for an address (no address stored: a prefix of its hash). */
    public static function heads_up_key($address) {
        return self::HEADS_UP_SEEN_PREFIX . substr(hash('sha256', self::normalise($address)), 0, 40);
    }

    /** When heads-ups went to this address, site-wide (unix times, the last 30 days). */
    public static function heads_up_times($address) {
        $raw = get_transient(self::heads_up_key($address));
        $out = array();
        foreach (is_array($raw) ? $raw : array() as $at) {
            if (is_numeric($at) && intval($at) > 0) {
                $out[] = intval($at);
            }
        }
        return $out;
    }

    /** A heads-up went: the account's history and the address's site-wide times. */
    private static function note_heads_up($user_id, $address) {
        $now = time();
        $history = array();
        foreach (self::heads_up_history($user_id) as $hash => $at) {
            if ($now - $at < self::HEADS_UP_SAME_DAYS * DAY_IN_SECONDS) {
                $history[$hash] = $at;
            }
        }
        $history[hash('sha256', self::normalise($address))] = $now;
        update_user_meta(intval($user_id), self::HEADS_UP_META, $history);
        $times = array();
        foreach (self::heads_up_times($address) as $at) {
            if ($now - $at < self::HEADS_UP_MONTH_DAYS * DAY_IN_SECONDS) {
                $times[] = $at;
            }
        }
        $times[] = $now;
        set_transient(self::heads_up_key($address), $times, self::HEADS_UP_MONTH_DAYS * DAY_IN_SECONDS);
    }

    /** The heads-up: array(subject, email (render()'s), headers). No copies header. */
    public static function heads_up_email($user_id, $address) {
        $uid = intval($user_id);
        $name = self::safe_name($uid);
        $stop = self::stop_url($uid, $address);
        $built = TeamOversight_Email::render(array(
            'program' => 'Club emails',
            'heading' => 'You\'ll get copies of club emails',
            'body' => "{full_name} added this address to their " . TeamOversight_Email::CLUB_NAME . " account. You'll now get a copy of the club's emails to them: fees, trials and team offers, Social League emails and club news. Never sign-in or password emails.\n\n"
                . "If that's fine, there's nothing to do.\n\n{button}",
            'vars' => array('{full_name}' => $name),
            'button' => array('url' => $stop, 'label' => 'Stop these copies'),
            'why' => 'You\'re getting this because ' . $name . ' added this address to their club account.',
        ));
        $headers = TeamOversight_Payments::get_email_headers();
        $headers[] = 'List-Unsubscribe: <' . $stop . '>';
        $headers[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        return array($name . ' added you to their Renegades club emails', $built, $headers);
    }

    // ------------------------------------------------------------------
    // Sending the copies (TeamOversight_Email::send())
    // ------------------------------------------------------------------

    /**
     * One copy per extra address of each account in $to, each its own email
     * to that address only, with the note and the stop link. Called by
     * TeamOversight_Email::send() only once the email itself went. Skips an
     * address that gets this send itself (in $to, or a Cc or Bcc in
     * $headers) and one already copied in this call. An address that is
     * another account's own email gets its copy (club decision, 7 Dec 2026).
     * A failure is logged (masked address), never thrown. Returns how many
     * copies went.
     */
    public static function send_copies($to, $subject, array $email, array $headers) {
        $sent = 0;
        try {
            $to_list = self::address_list($to);
            $copied = array_fill_keys(array_merge($to_list, self::header_addresses($headers, array('Cc', 'Bcc'))), true);
            foreach ($to_list as $address) {
                $user = get_user_by('email', $address);
                if (!$user) {
                    continue;
                }
                foreach (self::addresses($user->ID) as $copy) {
                    if (isset($copied[$copy])) {
                        continue;
                    }
                    $copied[$copy] = true;
                    if (self::send_copy(intval($user->ID), $copy, $subject, $email, $headers)) {
                        $sent++;
                    }
                }
            }
        } catch (\Throwable $e) {
            error_log('Club Manager: email copies stopped part-way: ' . $e->getMessage());
        }
        return $sent;
    }

    /** $to as lower-cased addresses ("a@x, B <b@x>" or a list). */
    public static function address_list($to) {
        $parts = is_array($to) ? $to : explode(',', (string) $to);
        $out = array();
        foreach ($parts as $part) {
            if (!is_scalar($part)) {
                continue;
            }
            $part = trim((string) $part);
            if (preg_match('/<([^<>]+)>\s*$/', $part, $m)) {
                $part = trim($m[1]);
            }
            $address = self::normalise($part);
            if ($address !== '' && is_email($address) && !in_array($address, $out, true)) {
                $out[] = $address;
            }
        }
        return $out;
    }

    /** The addresses in these headers' lines (e.g. Cc and Bcc), lower-cased, each once. */
    private static function header_addresses(array $headers, array $names) {
        $out = array();
        foreach (self::header_lines($headers) as $line) {
            foreach ($names as $name) {
                if (self::is_header($line, $name)) {
                    $value = substr(ltrim($line), strlen($name) + 1);
                    $out = array_merge($out, self::address_list($value));
                    break;
                }
            }
        }
        return array_values(array_unique($out));
    }

    private static function send_copy($user_id, $address, $subject, array $email, array $headers) {
        $error = '';
        $catch = function ($wp_error) use (&$error) {
            if (is_wp_error($wp_error)) {
                $error = (string) $wp_error->get_error_message();
            }
        };
        $ok = false;
        add_action('wp_mail_failed', $catch);
        try {
            $stop = self::stop_url($user_id, $address);
            $copy = TeamOversight_Email::with_copy_note($email, self::safe_name($user_id), $stop);
            $ok = TeamOversight_Email::send($address, $subject, $copy, self::copy_headers($headers, $stop));
        } catch (\Throwable $e) {
            $ok = false;
            $error = get_class($e);
        } finally {
            remove_action('wp_mail_failed', $catch);
        }
        if ($ok) {
            do_action('murvc_email_copy_sent', $user_id, $address, $subject);
            return true;
        }
        TeamOversight_Log::add(self::LOG_TYPE, TeamOversight_Log::cut_bytes('A copy of a club email to ' . self::mask($address) . ' was NOT delivered (' . ($error !== '' ? $error : 'the mail system reported a failure') . ')', 490), array('user_id' => $user_id));
        return false;
    }

    /**
     * A copy's headers: the sender's, without Cc, Bcc, To, the copies header
     * or any List-Unsubscribe, then the copy's own stop link as
     * List-Unsubscribe (one click, RFC 8058).
     */
    public static function copy_headers(array $headers, $stop_url) {
        $drop = array('Cc', 'Bcc', 'To', self::HEADER, 'List-Unsubscribe', 'List-Unsubscribe-Post');
        $out = array();
        foreach (self::header_lines($headers) as $line) {
            $keep = true;
            foreach ($drop as $name) {
                if (self::is_header($line, $name)) {
                    $keep = false;
                    break;
                }
            }
            if ($keep) {
                $out[] = $line;
            }
        }
        if ((string) $stop_url !== '') {
            $out[] = 'List-Unsubscribe: <' . $stop_url . '>';
            $out[] = 'List-Unsubscribe-Post: List-Unsubscribe=One-Click';
        }
        return $out;
    }

    // ------------------------------------------------------------------
    // The stop link
    // ------------------------------------------------------------------

    /**
     * The key stop links are signed with: its own option, made once with
     * random_bytes() and never autoloaded, never replaced. Not the site's
     * salts (changing those would break every link already sent).
     */
    private static function secret() {
        if (is_string(self::$secret) && strlen(self::$secret) >= 32) {
            return self::$secret;
        }
        // Read from the table itself, never get_option() (a stale "doesn't exist" must never lead to a new key);
        // INSERT IGNORE, so a key that exists is never replaced, then read back.
        $stored = self::read_secret();
        if ($stored === null) {
            global $wpdb;
            try {
                $fresh = bin2hex(random_bytes(32));
            } catch (\Throwable $e) {
                throw new \RuntimeException('The email copies signing key could not be made.');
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
            throw new \RuntimeException('The email copies signing key could not be read.');
        }
        self::$secret = $stored;
        return $stored;
    }

    /** The stored key, or null when there is no row. Throws when the read fails. */
    private static function read_secret() {
        global $wpdb;
        $wpdb->last_error = '';
        $row = $wpdb->get_row($wpdb->prepare("SELECT option_value FROM {$wpdb->options} WHERE option_name = %s LIMIT 1", self::SECRET_OPTION));
        if ((string) $wpdb->last_error !== '') {
            throw new \RuntimeException('The email copies signing key could not be read.');
        }
        return $row ? (string) $row->option_value : null;
    }

    /** Tests only: forget the key this request read. */
    public static function forget_secret() {
        self::$secret = null;
    }

    private static function b64($text) {
        return rtrim(strtr(base64_encode((string) $text), '+/', '-_'), '=');
    }

    private static function unb64($text) {
        $text = strtr((string) $text, '-_', '+/');
        $pad = strlen($text) % 4;
        if ($pad) {
            $text .= str_repeat('=', 4 - $pad);
        }
        $out = base64_decode($text, true);
        return $out === false ? '' : $out;
    }

    private static function signature($payload) {
        return substr(hash_hmac('sha256', 'murvc-copies|' . $payload, self::secret()), 0, 32);
    }

    /** The token for an account and an address: base64url(ID.ADDRESS).SIG (SIG: 32 hex of an HMAC-SHA256). */
    public static function token($user_id, $address) {
        $payload = self::b64(intval($user_id) . '.' . self::normalise($address));
        return $payload . '.' . self::signature($payload);
    }

    /**
     * A token's account and address: array(user_id, address), user_id 0
     * when the account is gone (a merged-away account is followed to the
     * account it was merged into); null for a token that isn't valid.
     * Compared with hash_equals(). Throws when the key can't be read.
     */
    public static function check_token($token) {
        if (!is_string($token) || preg_match('/^([A-Za-z0-9_-]{4,400})\.([0-9a-f]{32})$/D', $token, $m) !== 1) {
            return null;
        }
        if (!hash_equals(self::signature($m[1]), $m[2])) {
            return null;
        }
        if (preg_match('/^([1-9][0-9]{0,19})\.(.+)$/sD', self::unb64($m[1]), $p) !== 1 || !is_email($p[2])) {
            return null;
        }
        $user_id = intval($p[1]);
        if (!get_userdata($user_id)) {
            $user_id = (class_exists('TeamOversight_Account_Merge') && method_exists('TeamOversight_Account_Merge', 'kept_account_for'))
                ? intval(TeamOversight_Account_Merge::kept_account_for($user_id))
                : 0;
        }
        return array('user_id' => $user_id, 'address' => self::normalise($p[2]));
    }

    /** The stop page for an account's copy address (admin-post: never page-cached, works signed out). */
    public static function stop_url($user_id, $address) {
        return self::token_url(self::token($user_id, $address));
    }

    private static function token_url($token) {
        return admin_url('admin-post.php?action=' . self::ACTION . '&t=' . rawurlencode((string) $token));
    }

    /**
     * Stop copies to an address: off the KEYS, onto the stopped list, its
     * added date dropped, UM's cache cleared, one log line, then
     * murvc_copy_stopped. $via: link or one_click. True when it changed
     * something (already stopped and not on the account = false).
     */
    public static function stop($user_id, $address, $via = 'link') {
        $uid = intval($user_id);
        $address = self::normalise($address);
        $via = in_array($via, self::VIA, true) ? $via : 'link';
        if ($uid <= 0 || $address === '' || !get_userdata($uid)) {
            return false;
        }
        $changed = false;
        foreach (self::KEYS as $key) {
            if (self::normalise(get_user_meta($uid, $key, true)) === $address) {
                delete_user_meta($uid, $key);
                $changed = true;
            }
        }
        $stopped = self::stopped($uid);
        if (!in_array($address, $stopped, true)) {
            $stopped[] = $address;
            update_user_meta($uid, self::STOPPED_META, $stopped);
            $changed = true;
        }
        self::drop_added($uid, array($address));
        if (!$changed) {
            return false;
        }
        self::forget_um_cache($uid);
        TeamOversight_Log::add(self::LOG_TYPE, 'Copies to ' . self::mask($address) . ' stopped (' . ($via === 'one_click' ? 'one click in their email program' : 'email link') . ')', array('user_id' => $uid));
        do_action('murvc_copy_stopped', $uid, $address);
        return true;
    }

    /** An administrator takes an address off the stopped list, so the member can add it again. True when it changed. */
    public static function allow_again($user_id, $address, $actor) {
        $uid = intval($user_id);
        $address = self::normalise($address);
        if ($uid <= 0 || !user_can(intval($actor), 'manage_options')) {
            return false;
        }
        $stopped = self::stopped($uid);
        $left = array_values(array_diff($stopped, array($address)));
        if (count($left) === count($stopped)) {
            return false;
        }
        if ($left) {
            update_user_meta($uid, self::STOPPED_META, $left);
        } else {
            delete_user_meta($uid, self::STOPPED_META);
        }
        self::forget_um_cache($uid);
        $actor_user = get_userdata(intval($actor));
        TeamOversight_Log::add(self::LOG_TYPE, 'Copies to ' . self::mask($address) . ' allowed again by ' . ($actor_user ? TeamOversight_Email::decode((string) $actor_user->display_name) : 'user #' . intval($actor)), array('user_id' => $uid));
        return true;
    }

    /** admin_post(_nopriv)_murvc_copies: the stop page, its button and the one-click POST. */
    public static function handle_stop() {
        $method = isset($_SERVER['REQUEST_METHOD']) ? strtoupper((string) $_SERVER['REQUEST_METHOD']) : 'GET';
        $result = self::stop_request($method, wp_unslash($_GET), wp_unslash($_POST));
        nocache_headers();
        header('X-Robots-Tag: noindex, nofollow', true);
        if ($result['redirect'] !== '') {
            wp_safe_redirect($result['redirect'], 303);
            exit;
        }
        status_header($result['status']);
        if ($result['status'] === 503) {
            header('Retry-After: 300', true);
        }
        if ($result['html'] !== '') {
            header('Content-Type: text/html; charset=utf-8', true);
            echo $result['html']; // Built from escaped parts in stop_page().
        }
        exit;
    }

    /**
     * The stop page's logic, without output (the tests call it): returns
     * array(status, html, redirect, done). A GET only draws the page (link
     * scanners follow links, so a GET never stops anything); a POST with
     * List-Unsubscribe=One-Click stops and answers 200 with no page; any
     * other POST is the button, answered with a redirect back to the page.
     */
    public static function stop_request($method, $get, $post) {
        $get = is_array($get) ? $get : array();
        $post = is_array($post) ? $post : array();
        $token = isset($get['t']) && is_string($get['t']) ? $get['t'] : (isset($post['t']) && is_string($post['t']) ? $post['t'] : '');
        $out = array('status' => 200, 'html' => '', 'redirect' => '', 'done' => '');
        $is_post = strtoupper((string) $method) === 'POST';
        $one_click = $is_post && isset($post['List-Unsubscribe']) && is_string($post['List-Unsubscribe']) && trim($post['List-Unsubscribe']) === 'One-Click';
        try {
            $facts = self::check_token($token);
        } catch (\Throwable $e) {
            $out['status'] = 503;
            if (!$one_click) {
                $out['html'] = self::stop_page('error', '', '');
            }
            return $out;
        }
        if ($is_post) {
            if ($one_click) {
                if (!$facts) {
                    $out['status'] = 400;
                    return $out;
                }
                if ($facts['user_id'] > 0) {
                    self::stop($facts['user_id'], $facts['address'], 'one_click');
                }
                $out['done'] = 'one_click';
                return $out;
            }
            if (!$facts) {
                $out['html'] = self::stop_page('bad', '', '');
                return $out;
            }
            $do = isset($post['do']) && is_string($post['do']) ? $post['do'] : '';
            if ($do === 'stop') {
                if ($facts['user_id'] > 0) {
                    self::stop($facts['user_id'], $facts['address'], 'link');
                }
                $out['done'] = 'stop';
            }
            $out['redirect'] = self::token_url($token) . ($out['done'] !== '' ? '&done=1' : '');
            return $out;
        }
        if (!$facts) {
            $out['html'] = self::stop_page('bad', '', '');
            return $out;
        }
        $on = $facts['user_id'] > 0 && in_array($facts['address'], self::addresses($facts['user_id']), true);
        $out['html'] = self::stop_page($on ? 'ask' : 'done', self::safe_first($facts['user_id']), self::token_url($token));
        return $out;
    }

    /**
     * The small page in the club look (TeamOversight_Mailouts::page_html()):
     * 'ask' (Stop these copies), 'done', 'bad', 'error'. Only the member's
     * first name is shown, never an address.
     */
    private static function stop_page($state, $first_name, $action_url) {
        $first = TeamOversight_Email::decode((string) $first_name);
        $whose = $first !== '' ? $first . '\'s' : 'this member\'s';
        if ($state === 'error') {
            $heading = 'Club email copies';
            $body = '<p>Something went wrong on our side. Try the link again in a few minutes.</p>';
        } elseif ($state === 'bad') {
            $club = sanitize_email((string) get_option(TeamOversight_Payments::EMAIL_REPLYTO_OPTION));
            if ($club === '') {
                $club = sanitize_email((string) get_option(TeamOversight_Payments::EMAIL_FROM_OPTION));
            }
            $email_club = $club !== '' ? '<a href="mailto:' . esc_attr($club) . '">Email the club</a>' : 'Email the club';
            $heading = 'Club email copies';
            $body = '<p>This link isn\'t valid. ' . $email_club . ' to stop these copies.</p>';
        } elseif ($state === 'done') {
            $heading = 'Copies stopped';
            $body = '<p>' . esc_html('Done. This address won\'t get copies of ' . $whose . ' club emails any more.') . '</p>';
        } else {
            $heading = 'Stop copies of club emails?';
            $body = '<p>' . esc_html('This address gets a copy of the club\'s emails to ' . ($first !== '' ? $first : 'a member') . '. Stop them and it won\'t get any more.') . '</p>'
                . '<form method="post" action="' . esc_url($action_url) . '"><input type="hidden" name="do" value="stop">'
                . '<button type="submit" class="go">Stop these copies</button></form>';
        }
        return TeamOversight_Mailouts::page_html('Club email copies', $heading, $body);
    }

    // ------------------------------------------------------------------
    // Member Lookup
    // ------------------------------------------------------------------

    /**
     * For the administrator's box: listed = each stored address (as typed,
     * key order) with its added date, whether copies go to it (and why
     * not) and own_account (it is another account's own email: copies still
     * go, club decision 7 Dec 2026; a note for the administrator only);
     * stopped = the stopped list.
     */
    public static function admin_facts($user_id) {
        $uid = intval($user_id);
        $out = array('listed' => array(), 'stopped' => self::stopped($uid));
        $user = $uid > 0 ? get_userdata($uid) : false;
        if (!$user) {
            return $out;
        }
        $going = self::addresses($uid);
        $added = self::added($uid);
        $taken = self::account_emails($going);
        $seen = array();
        foreach (self::KEYS as $key) {
            $address = self::normalise(get_user_meta($uid, $key, true));
            if ($address === '') {
                continue;
            }
            $why = '';
            if (in_array($address, $seen, true)) {
                $why = 'listed twice';
            } elseif (!in_array($address, $going, true)) {
                $why = $address === self::normalise($user->user_email) ? 'it\'s the account\'s own email'
                    : (in_array($address, $out['stopped'], true) ? 'it asked to stop' : 'not a valid address');
            }
            $seen[] = $address;
            $out['listed'][] = array(
                'address' => $address,
                'added' => isset($added[$address]) ? $added[$address] : '',
                'why_not' => $why,
                'own_account' => $why === '' && isset($taken[$address]),
            );
        }
        return $out;
    }
}
