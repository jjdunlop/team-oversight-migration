<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * The club's venue list (2.1.0): one place for every venue a Club Programs
 * session (and later a league game or a VVL training) is held at, so a
 * session stores only a short code and the calendar, the emails, the
 * Sessions tab and the Book page all print the same name and address.
 *
 * One option, OPTION, not autoloaded: rev (a whole number, up by one on
 * every write) and venues, code => name, address, map, retired. A code is 2
 * to 6 capital letters or digits and never changes; only its name, address
 * and map link do. A venue is never deleted, only retired: a session keeps
 * its code for good, so the code must keep resolving. A retired venue drops
 * out of every picker (active()) and still shows wherever it is used, and it
 * can be brought back. Retiring is refused while any program's default
 * venue (TeamOversight_Program_Setup field venue) is that code. No account
 * id is stored, so there is nothing for the account merge. Venue names and
 * addresses live only in the option, never in code, tests or docs.
 *
 * Readers: all(), active(), get(), exists(), is_active(), name(), label(),
 * map_url(), rev(); request cache dropped by flush_cache(). The one writer:
 * save() (administrators only), under the program setup's own named lock,
 * so a setup save that picks a default venue and a retire never interleave.
 * The box: render_box() returns the HTML for Club Membership -> Calendar;
 * its forms post to admin-post ACTION (handle_admin_post(), process_post()).
 */
class TeamOversight_Venues {

    const OPTION = 'team_oversight_venues';
    /** admin-post action of the box's forms. */
    const ACTION = 'murvc_venues';
    const NONCE_ACTION = 'murvc_venues';
    const NONCE_FIELD = 'murvc_venues_nonce';
    /** The notice (and, after a refused add or edit, what was typed) for one redisplay: + user id. */
    const FLASH_PREFIX = 'murvc_venues_flash_';
    const FLASH_SECONDS = 300;
    /** Club Membership -> Logs (the membership channel). */
    const LOG_TYPE = 'calendar';
    /** The Calendar page and the box's anchor. */
    const RETURN_PAGE = 'club-membership-calendar';
    const ANCHOR = 'venues';

    const CODE_PATTERN = '/^[A-Z0-9]{2,6}$/D';
    const NAME_MAX = 80;
    const ADDRESS_MAX = 200;
    const MAP_MAX = 500;
    const MAX_VENUES = 100;
    const OPS = array('add', 'edit', 'retire', 'restore');
    /** With no map link of its own, a venue's map is this search plus its address, rawurlencoded. */
    const MAP_SEARCH = 'https://www.google.com/maps/search/?api=1&query=';

    private static $registered = false;
    /** normalise()'d option for this request, or null. */
    private static $stored = null;

    /** admin_post_murvc_venues, once per request. */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_action('admin_post_' . self::ACTION, array(__CLASS__, 'handle_admin_post'));
    }

    // ------------------------------------------------------------------
    // Readers
    // ------------------------------------------------------------------

    /** Drop the request cache (every writer and the tests call it). */
    public static function flush_cache() {
        self::$stored = null;
    }

    /**
     * The option as stored, normalised: array(rev, venues). Read straight
     * from the database (TeamOversight_Program_Setup::read_option_fresh(),
     * never a cached copy) once per request; get_option() only when that
     * class is missing or the read failed.
     */
    private static function stored() {
        if (self::$stored !== null) {
            return self::$stored;
        }
        $raw = null;
        if (class_exists('TeamOversight_Program_Setup') && method_exists('TeamOversight_Program_Setup', 'read_option_fresh')) {
            $raw = TeamOversight_Program_Setup::read_option_fresh(self::OPTION);
        }
        if ($raw === null) {
            $raw = get_option(self::OPTION, array());
        }
        self::$stored = self::normalise($raw);
        return self::$stored;
    }

    /**
     * Structural only, never refuses: a whole-number rev from 0, and each
     * venue with a valid code and a name; address and map as strings (a map
     * that isn't https reads as none); retired a bool. Codes in name order.
     */
    public static function normalise($raw) {
        $out = array('rev' => 0, 'venues' => array());
        if (!is_array($raw)) {
            return $out;
        }
        if (isset($raw['rev']) && is_scalar($raw['rev']) && ctype_digit((string) $raw['rev'])) {
            $out['rev'] = intval($raw['rev']);
        }
        if (!isset($raw['venues']) || !is_array($raw['venues'])) {
            return $out;
        }
        foreach ($raw['venues'] as $code => $venue) {
            $code = (string) $code;
            if (!self::valid_code($code) || !is_array($venue)) {
                continue;
            }
            $name = (isset($venue['name']) && is_string($venue['name'])) ? trim($venue['name']) : '';
            if ($name === '') {
                continue;
            }
            $address = (isset($venue['address']) && is_string($venue['address'])) ? trim($venue['address']) : '';
            $map = (isset($venue['map']) && is_string($venue['map'])) ? trim($venue['map']) : '';
            if ($map !== '' && !self::valid_map($map)) {
                $map = '';
            }
            $out['venues'][$code] = array(
                'name' => $name,
                'address' => $address,
                'map' => $map,
                'retired' => !empty($venue['retired']),
            );
        }
        uksort($out['venues'], function ($a, $b) use ($out) {
            $by_name = strcasecmp($out['venues'][$a]['name'], $out['venues'][$b]['name']);
            return $by_name !== 0 ? $by_name : strcmp((string) $a, (string) $b);
        });
        return $out;
    }

    /** The stored rev (0 before the first save). */
    public static function rev() {
        $stored = self::stored();
        return $stored['rev'];
    }

    /** Every venue, retired ones included: code => array(code, name, address, map, retired), in name order. */
    public static function all() {
        $stored = self::stored();
        $out = array();
        foreach ($stored['venues'] as $code => $venue) {
            $out[$code] = array('code' => (string) $code) + $venue;
        }
        return $out;
    }

    /** The venues for pickers: all() less the retired ones. */
    public static function active() {
        $out = array();
        foreach (self::all() as $code => $venue) {
            if (!$venue['retired']) {
                $out[$code] = $venue;
            }
        }
        return $out;
    }

    /** One venue (retired or not) as all() gives it, or null. */
    public static function get($code) {
        $code = is_scalar($code) ? (string) $code : '';
        if ($code === '') {
            return null;
        }
        $all = self::all();
        return isset($all[$code]) ? $all[$code] : null;
    }

    /** True for a code on the list, retired or not. */
    public static function exists($code) {
        return self::get($code) !== null;
    }

    /** True for a code on the list and not retired (what a picker may offer). */
    public static function is_active($code) {
        $venue = self::get($code);
        return $venue !== null && !$venue['retired'];
    }

    /** The venue's name, or '' for an unknown code. */
    public static function name($code) {
        $venue = self::get($code);
        return $venue !== null ? $venue['name'] : '';
    }

    /** "NAME, ADDRESS" (the name alone with no address), or '' for an unknown code. */
    public static function label($code) {
        $venue = self::get($code);
        if ($venue === null) {
            return '';
        }
        return $venue['address'] !== '' ? $venue['name'] . ', ' . $venue['address'] : $venue['name'];
    }

    /** The venue's own map link, else a map search for its address, else ''. */
    public static function map_url($code) {
        $venue = self::get($code);
        if ($venue === null) {
            return '';
        }
        if ($venue['map'] !== '') {
            return $venue['map'];
        }
        return $venue['address'] !== '' ? self::MAP_SEARCH . rawurlencode($venue['address']) : '';
    }

    /** 2 to 6 capital letters or digits. */
    public static function valid_code($code) {
        return is_string($code) && preg_match(self::CODE_PATTERN, $code) === 1;
    }

    /** An https address that esc_url_raw() leaves as it is. */
    private static function valid_map($map) {
        if (!is_string($map) || strlen($map) > self::MAP_MAX || stripos($map, 'https://') !== 0) {
            return false;
        }
        return esc_url_raw($map, array('https')) === $map;
    }

    private static function length($text) {
        return function_exists('mb_strlen') ? mb_strlen((string) $text, 'UTF-8') : strlen((string) $text);
    }

    // ------------------------------------------------------------------
    // The writer
    // ------------------------------------------------------------------

    private static function result($ok, $changed, $message, array $errors, $rev) {
        return array('ok' => (bool) $ok, 'changed' => (bool) $changed, 'message' => (string) $message, 'errors' => $errors, 'rev' => intval($rev));
    }

    /**
     * Add, edit, retire or bring back one venue. $fields: op (OPS), code,
     * and for add and edit name, address and map (plain text, unslashed and
     * already through sanitize_text_field(); text it would still change is
     * refused). $rev is the rev the page was drawn from. Administrators only.
     *
     * Under TeamOversight_Program_Setup::lock_name() (a 0 refuses, NULL runs
     * unlocked, the setup's convention): the option read fresh (a failed read
     * refuses), a rev from another page refused, a retire refused while a
     * program's default venue is the code (the setup row read fresh inside
     * the lock too), the write (autoload off) and a read-back. Then one
     * calendar log line and the calendar version up.
     * Returns array(ok, changed, message, errors, rev).
     */
    public static function save($fields, $rev, $actor) {
        $fields = is_array($fields) ? $fields : array();
        $actor = intval($actor);
        if ($actor <= 0 || !user_can($actor, 'manage_options')) {
            return self::result(false, false, 'Only an administrator can change the venues. Nothing was saved.', array(), self::rev());
        }
        $op = (isset($fields['op']) && is_string($fields['op'])) ? $fields['op'] : '';
        if (!in_array($op, self::OPS, true)) {
            return self::result(false, false, 'Nothing was saved.', array('That isn\'t a venue change this page knows.'), self::rev());
        }
        $code = (isset($fields['code']) && is_scalar($fields['code'])) ? strtoupper(trim((string) $fields['code'])) : '';
        $errors = array();
        if (!self::valid_code($code)) {
            $errors[] = 'A code is 2 to 6 capital letters or digits.';
        }
        $entry = null;
        if ($op === 'add' || $op === 'edit') {
            $entry = array('name' => '', 'address' => '', 'map' => '', 'retired' => false);
            $text = array('name' => array('Name', self::NAME_MAX), 'address' => array('Address', self::ADDRESS_MAX));
            foreach ($text as $field => $def) {
                $value = (isset($fields[$field]) && is_scalar($fields[$field])) ? trim((string) $fields[$field]) : '';
                if ($value !== sanitize_text_field($value)) {
                    $errors[] = $def[0] . ' must be plain text.';
                } elseif (self::length($value) > $def[1]) {
                    $errors[] = $def[0] . ' can be at most ' . $def[1] . ' characters.';
                }
                $entry[$field] = $value;
            }
            if ($entry['name'] === '') {
                $errors[] = 'Give the venue a name.';
            }
            $map = (isset($fields['map']) && is_scalar($fields['map'])) ? trim((string) $fields['map']) : '';
            if ($map !== '' && !self::valid_map($map)) {
                $errors[] = 'The map link must be an https address of at most ' . self::MAP_MAX . ' characters, or left blank.';
            }
            $entry['map'] = $map;
        }
        if (!empty($errors)) {
            return self::result(false, false, 'Nothing was saved.', $errors, self::rev());
        }

        global $wpdb;
        $lock = TeamOversight_Program_Setup::lock_name();
        $got = $wpdb->get_var($wpdb->prepare('SELECT GET_LOCK(%s, 10)', $lock));
        if ($got !== null && intval($got) !== 1) {
            return self::result(false, false, 'Someone else is saving a program\'s setup or the venues. Try again in a minute. Nothing was saved.', array(), self::rev());
        }
        $before = null;
        $after = null;
        try {
            wp_cache_delete(self::OPTION, 'options');
            self::flush_cache();
            $raw = TeamOversight_Program_Setup::read_option_fresh(self::OPTION);
            if ($raw === null) {
                return self::result(false, false, 'The venues couldn\'t be read, so nothing was saved. Reload and try again.', array(), 0);
            }
            $current = self::normalise($raw);
            if (intval($rev) !== $current['rev']) {
                return self::result(false, false, 'The venues changed since this page was opened. Reload the page and try again. Nothing was saved.', array(), $current['rev']);
            }
            $venues = $current['venues'];
            $known = isset($venues[$code]);
            $before = $known ? $venues[$code] : null;
            if ($op === 'add') {
                if ($known) {
                    $problem = $before['retired'] ? $code . ' is already on the list, retired: bring it back instead.' : $code . ' is already on the list.';
                    return self::result(false, false, 'Nothing was saved.', array($problem), $current['rev']);
                }
                if (count($venues) >= self::MAX_VENUES) {
                    return self::result(false, false, 'Nothing was saved.', array('The list holds at most ' . self::MAX_VENUES . ' venues.'), $current['rev']);
                }
                $venues[$code] = $entry;
            } elseif (!$known) {
                return self::result(false, false, 'Nothing was saved.', array($code . ' isn\'t on the list.'), $current['rev']);
            } elseif ($op === 'edit') {
                $entry['retired'] = $before['retired'];
                if ($entry === $before) {
                    return self::result(true, false, 'Nothing changed for ' . $code . '.', array(), $current['rev']);
                }
                $venues[$code] = $entry;
            } elseif ($op === 'retire') {
                if ($before['retired']) {
                    return self::result(true, false, $code . ' is already retired.', array(), $current['rev']);
                }
                $setup = TeamOversight_Program_Setup::read_option_fresh(TeamOversight_Program_Setup::OPTION);
                if ($setup === null) {
                    return self::result(false, false, 'The programs\' setup couldn\'t be read, so nothing was saved. Reload and try again.', array(), $current['rev']);
                }
                $users = array();
                foreach ($setup as $key => $program_setup) {
                    if (is_array($program_setup) && isset($program_setup['venue']) && $program_setup['venue'] === $code) {
                        $users[] = self::program_name((string) $key);
                    }
                }
                if (!empty($users)) {
                    return self::result(false, false, 'Nothing was saved.', array($code . ' is the default venue of ' . implode(' and ', $users) . '. Choose another default venue on the program\'s Emails tab first.'), $current['rev']);
                }
                $venues[$code]['retired'] = true;
            } else {
                if (!$before['retired']) {
                    return self::result(true, false, $code . ' isn\'t retired.', array(), $current['rev']);
                }
                $venues[$code]['retired'] = false;
            }
            $after = array('rev' => $current['rev'] + 1, 'venues' => $venues);
            update_option(self::OPTION, $after, false);
            wp_cache_delete(self::OPTION, 'options');
            $check = TeamOversight_Program_Setup::read_option_fresh(self::OPTION);
            if (!is_array($check) || self::normalise($check) !== self::normalise($after)) {
                return self::result(false, false, 'The database did not take the change. Nothing was saved: try again.', array(), $current['rev']);
            }
        } finally {
            if ($got !== null) {
                $wpdb->query($wpdb->prepare('SELECT RELEASE_LOCK(%s)', $lock));
            }
            self::flush_cache();
        }

        TeamOversight_Log::add(self::LOG_TYPE, self::log_line($op, $code, $before, $after['venues'][$code]));
        if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'bump_version')) {
            TeamOversight_Calendar::bump_version();
        }
        $words = array('add' => 'added', 'edit' => 'saved', 'retire' => 'retired: it is gone from the pickers, and sessions that use it still show it', 'restore' => 'brought back');
        return self::result(true, true, $code . ' ' . $words[$op] . '.', array(), $after['rev']);
    }

    /** A program's name for a refusal, else its key. */
    private static function program_name($key) {
        if (class_exists('TeamOversight_Programs') && method_exists('TeamOversight_Programs', 'get_program')) {
            $program = TeamOversight_Programs::get_program($key);
            if (is_array($program) && !empty($program['name']) && is_string($program['name'])) {
                return $program['name'];
            }
        }
        return $key;
    }

    /** The one calendar log line of a venue save (cut under the log's 500 bytes by add()). */
    private static function log_line($op, $code, $before, array $after) {
        if ($op === 'add') {
            return 'Venue ' . $code . ' added: ' . ($after['address'] !== '' ? $after['name'] . ', ' . $after['address'] : $after['name']) . '.';
        }
        if ($op === 'retire') {
            return 'Venue ' . $code . ' retired.';
        }
        if ($op === 'restore') {
            return 'Venue ' . $code . ' brought back.';
        }
        $parts = array();
        if ($before['name'] !== $after['name']) {
            $parts[] = 'name ' . $before['name'] . ' -> ' . $after['name'];
        }
        if ($before['address'] !== $after['address']) {
            $parts[] = 'address ' . ($before['address'] !== '' ? $before['address'] : '(none)') . ' -> ' . ($after['address'] !== '' ? $after['address'] : '(none)');
        }
        if ($before['map'] !== $after['map']) {
            $parts[] = 'map link ' . ($after['map'] !== '' ? 'changed' : 'removed');
        }
        return 'Venue ' . $code . ' changed: ' . implode('; ', $parts) . '.';
    }

    // ------------------------------------------------------------------
    // The handler (Post/Redirect/Get)
    // ------------------------------------------------------------------

    /** admin-post murvc_venues: manage_options, process_post(), back to the Calendar page #venues. */
    public static function handle_admin_post() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions.');
        }
        self::process_post($_POST, get_current_user_id());
        wp_safe_redirect(admin_url('admin.php?page=' . self::RETURN_PAGE) . '#' . self::ANCHOR);
        exit;
    }

    /**
     * The save behind the handler. $post is the request as WordPress gives
     * it (slashed). The poster must be the signed-in administrator and the
     * nonce good. Leaves the notice (and, after a refused add or edit, what
     * was typed) in the poster's flash. Returns save()'s result.
     */
    public static function process_post($post, $user_id) {
        $user_id = intval($user_id);
        $post = is_array($post) ? wp_unslash($post) : array();
        $fields = self::fields_from_post($post);
        $rev = (isset($post['rev']) && is_scalar($post['rev']) && ctype_digit((string) $post['rev'])) ? intval($post['rev']) : -1;
        if ($user_id <= 0 || get_current_user_id() !== $user_id || !user_can($user_id, 'manage_options')) {
            $result = self::result(false, false, 'Only an administrator can change the venues. Nothing was saved.', array(), self::rev());
        } elseif (!isset($post[self::NONCE_FIELD]) || !is_string($post[self::NONCE_FIELD]) || !wp_verify_nonce($post[self::NONCE_FIELD], self::NONCE_ACTION)) {
            $result = self::result(false, false, 'This page has expired. Reload it and try again. Nothing was saved.', array(), self::rev());
        } else {
            $result = self::save($fields, $rev, $user_id);
        }
        if ($user_id > 0) {
            set_transient(self::FLASH_PREFIX . $user_id, array(
                'ok' => $result['ok'],
                'message' => $result['message'],
                'errors' => $result['errors'],
                'op' => $fields['op'],
                'code' => $fields['code'],
                'typed' => ($result['ok'] || !in_array($fields['op'], array('add', 'edit'), true)) ? null : $fields,
            ), self::FLASH_SECONDS);
        }
        return $result;
    }

    /** One form's fields from the unslashed post: op, code (upper case), name, address, map. */
    public static function fields_from_post(array $post) {
        $text = function ($name, $max) use ($post) {
            if (!isset($post[$name]) || !is_scalar($post[$name])) {
                return '';
            }
            return sanitize_text_field(TeamOversight_Log::cut_bytes((string) $post[$name], $max * 4));
        };
        // The map link is not cleaned here: save() takes it only when it is
        // already an https address esc_url_raw() leaves as it is.
        $map = (isset($post['map']) && is_scalar($post['map'])) ? trim(substr((string) $post['map'], 0, self::MAP_MAX + 1)) : '';
        return array(
            'op' => (isset($post['op']) && is_scalar($post['op'])) ? sanitize_key((string) $post['op']) : '',
            'code' => strtoupper($text('code', 6)),
            'name' => $text('name', self::NAME_MAX),
            'address' => $text('address', self::ADDRESS_MAX),
            'map' => $map,
        );
    }

    /** The poster's flash, used up. */
    private static function take_flash() {
        $name = self::FLASH_PREFIX . get_current_user_id();
        $flash = get_transient($name);
        if ($flash !== false) {
            delete_transient($name);
        }
        return is_array($flash) ? $flash : null;
    }

    // ------------------------------------------------------------------
    // The box (Club Membership -> Calendar)
    // ------------------------------------------------------------------

    /** One form's opening tag and hidden fields. */
    private static function form_open($id, $op, $code, $rev) {
        return '<form id="' . esc_attr($id) . '" method="post" action="' . esc_url(admin_url('admin-post.php')) . '">'
            . '<input type="hidden" name="action" value="' . esc_attr(self::ACTION) . '">'
            . '<input type="hidden" name="op" value="' . esc_attr($op) . '">'
            . ($code !== '' ? '<input type="hidden" name="code" value="' . esc_attr($code) . '">' : '')
            . '<input type="hidden" name="rev" value="' . esc_attr((string) intval($rev)) . '">'
            . '<input type="hidden" name="' . esc_attr(self::NONCE_FIELD) . '" value="' . esc_attr(wp_create_nonce(self::NONCE_ACTION)) . '">';
    }

    /**
     * The Venues box, `#venues`, for administrators ('' for anyone else).
     * Returns the HTML; the caller echoes it. Each listed venue's inputs
     * belong to that venue's own form through the form attribute, so the
     * table holds no form.
     */
    public static function render_box() {
        if (!current_user_can('manage_options')) {
            return '';
        }
        $flash = self::take_flash();
        $typed = ($flash !== null && isset($flash['typed']) && is_array($flash['typed'])) ? $flash['typed'] : null;
        $rev = self::rev();
        $all = self::all();
        $html = '<div id="' . esc_attr(self::ANCHOR) . '" class="murvc-venues" style="background:#fff;border:1px solid #ccd0d4;padding:15px 20px;margin:20px 0;">';
        $html .= '<h2 style="margin-top:0;">Venues</h2>';
        $html .= '<p class="description">Sessions follow their program\'s default venue unless one is given its own. A venue is never deleted: retire it and it leaves the pickers, and sessions that already use it still show it. A code can\'t be changed.</p>';
        if ($flash !== null) {
            $class = !empty($flash['ok']) ? 'notice-success' : 'notice-error';
            $html .= '<div class="notice ' . $class . ' inline"><p>' . esc_html((string) $flash['message']) . '</p>';
            if (!empty($flash['errors']) && is_array($flash['errors'])) {
                $html .= '<ul style="list-style:disc;margin-left:20px;">';
                foreach ($flash['errors'] as $error) {
                    $html .= '<li>' . esc_html((string) $error) . '</li>';
                }
                $html .= '</ul>';
            }
            $html .= '</div>';
        }

        $forms = '';
        $live = array();
        $retired = array();
        foreach ($all as $code => $venue) {
            if ($venue['retired']) {
                $retired[$code] = $venue;
            } else {
                $live[$code] = $venue;
            }
        }
        if (empty($live)) {
            $html .= '<p>No venues yet.</p>';
        } else {
            $html .= '<table class="widefat striped" data-nosort><thead><tr><th scope="col">Code</th><th scope="col">Name</th><th scope="col">Address</th><th scope="col">Map link (optional)</th><th scope="col"><span class="screen-reader-text">Actions</span></th></tr></thead><tbody>';
            foreach ($live as $code => $venue) {
                $values = $venue;
                if ($typed !== null && isset($flash['op'], $flash['code']) && $flash['op'] === 'edit' && $flash['code'] === $code) {
                    $values = array_merge($venue, array_intersect_key($typed, array('name' => 1, 'address' => 1, 'map' => 1)));
                }
                $edit = 'murvc-venue-edit-' . strtolower($code);
                $retire = 'murvc-venue-retire-' . strtolower($code);
                $forms .= self::form_open($edit, 'edit', $code, $rev) . '</form>';
                $forms .= self::form_open($retire, 'retire', $code, $rev) . '</form>';
                $html .= '<tr><td><strong>' . esc_html($code) . '</strong></td>'
                    . '<td><input type="text" form="' . esc_attr($edit) . '" name="name" value="' . esc_attr($values['name']) . '" maxlength="' . self::NAME_MAX . '" required aria-label="' . esc_attr($code . ' name') . '" style="width:100%;"></td>'
                    . '<td><input type="text" form="' . esc_attr($edit) . '" name="address" value="' . esc_attr($values['address']) . '" maxlength="' . self::ADDRESS_MAX . '" aria-label="' . esc_attr($code . ' address') . '" style="width:100%;"></td>'
                    . '<td><input type="url" form="' . esc_attr($edit) . '" name="map" value="' . esc_attr($values['map']) . '" maxlength="' . self::MAP_MAX . '" placeholder="https://" aria-label="' . esc_attr($code . ' map link') . '" style="width:100%;">'
                    . (self::map_url($code) !== '' ? '<br><a href="' . esc_url(self::map_url($code)) . '" target="_blank" rel="noopener">Open the map</a>' : '') . '</td>'
                    . '<td style="white-space:nowrap;"><button type="submit" class="button" form="' . esc_attr($edit) . '">Save</button> '
                    . '<button type="submit" class="button-link" form="' . esc_attr($retire) . '">Retire</button></td></tr>';
            }
            $html .= '</tbody></table>';
        }
        if (!empty($retired)) {
            $html .= '<h3>Retired</h3><ul>';
            foreach ($retired as $code => $venue) {
                $restore = 'murvc-venue-restore-' . strtolower($code);
                $html .= '<li>' . self::form_open($restore, 'restore', $code, $rev) . esc_html($venue['name']) . ' (' . esc_html($code) . ') '
                    . '<button type="submit" class="button button-small">Bring back</button></form></li>';
            }
            $html .= '</ul>';
        }

        $add = array('code' => '', 'name' => '', 'address' => '', 'map' => '');
        if ($typed !== null && isset($flash['op']) && $flash['op'] === 'add') {
            $add = array_merge($add, array_intersect_key($typed, $add));
        }
        $html .= '<h3>Add a venue</h3>' . self::form_open('murvc-venue-add', 'add', '', $rev);
        $html .= '<table class="form-table" role="presentation"><tbody>'
            . '<tr><th scope="row"><label for="murvc-venue-code">Code</label></th><td><input type="text" id="murvc-venue-code" name="code" value="' . esc_attr($add['code']) . '" maxlength="6" pattern="[A-Za-z0-9]{2,6}" required style="width:8em;text-transform:uppercase;"> <span class="description">2 to 6 letters or digits. It can\'t be changed later.</span></td></tr>'
            . '<tr><th scope="row"><label for="murvc-venue-name">Name</label></th><td><input type="text" id="murvc-venue-name" name="name" value="' . esc_attr($add['name']) . '" maxlength="' . self::NAME_MAX . '" required class="regular-text"></td></tr>'
            . '<tr><th scope="row"><label for="murvc-venue-address">Address</label></th><td><input type="text" id="murvc-venue-address" name="address" value="' . esc_attr($add['address']) . '" maxlength="' . self::ADDRESS_MAX . '" class="large-text"></td></tr>'
            . '<tr><th scope="row"><label for="murvc-venue-map">Map link (optional)</label></th><td><input type="url" id="murvc-venue-map" name="map" value="' . esc_attr($add['map']) . '" maxlength="' . self::MAP_MAX . '" placeholder="https://" class="large-text"> <span class="description">Left blank, the map link searches for the address.</span></td></tr>'
            . '</tbody></table><p><button type="submit" class="button button-primary">Add venue</button></p></form>';
        $html .= $forms . '</div>';
        return $html;
    }
}
