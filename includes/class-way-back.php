<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * TeamOversight_Way_Back (1.99.8, club request 4 Dec 2026): a member keeps the
 * way back to the page they were going to when the site first asks them to
 * confirm their profile for the year.
 *
 * The yearly profile step is a site rule outside this plugin: on
 * template_redirect it sends a logged-in member who hasn't saved their profile
 * this year to the club's profile page in edit mode with update_required=1,
 * and a successful profile save sets the user meta profile_confirmed_year to
 * the year. Every member meets it on their first visit of a year, and every
 * new account meets it straight after signing up, so without this class the
 * page they asked for (the Book page after Log in to book, say) was lost.
 *
 * A. filter_redirect() ('wp_redirect'): the step's redirect, on a front-end
 *    GET by a logged-in member, gets redirect_to = the page asked for.
 * B. after_profile_save() ('um_update_profile_redirect_after'): once the save
 *    has confirmed the year, Ultimate Member sends them to that redirect_to.
 *    Its profile form posts to its own address, so the query string is still
 *    there on the save. keep_target() stops a filter on Ultimate Member's
 *    cancel address (the save's redirect goes through it) changing the target.
 *    carry_step() ('um_edit_profile_url'): a member who presses Cancel lands
 *    on the profile page with both still in the address, and the profile
 *    menu's Edit Profile link keeps them, so that save comes back too.
 * C. register_script() (wp_footer): on Ultimate Member's register page with a
 *    redirect_to, a click on a link to the login page that has none adds it,
 *    the page's own link and links other scripts add later alike.
 *
 * A target is used only when it is on this site (wp_validate_redirect), is not
 * the profile page and is at most MAX_URL characters. Nothing is stored and no
 * user id is kept, so there is nothing for the account merge.
 */
class TeamOversight_Way_Back {

    /** The user meta the yearly profile step sets to the year (wp_date('Y')) on a successful save. */
    const CONFIRM_META = 'profile_confirmed_year';
    /** The query flag the step's redirect carries. */
    const STEP_FLAG = 'update_required';
    /** A longer address is not carried. */
    const MAX_URL = 1000;
    /** How the targets are written into the register page's script. */
    const JSON_FLAGS = JSON_HEX_TAG | JSON_HEX_AMP | JSON_HEX_APOS | JSON_HEX_QUOT;

    private static $registered = false;
    /** Set by template_redirect: this request is Ultimate Member's register page. */
    private static $register_page = false;
    /** The target after_profile_save() chose this request ('' = none). */
    private static $target = '';

    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_filter('wp_redirect', array(__CLASS__, 'filter_redirect'), 10, 2);
        add_filter('um_update_profile_redirect_after', array(__CLASS__, 'after_profile_save'), 10, 3);
        add_filter('um_edit_profile_cancel_uri', array(__CLASS__, 'keep_target'), PHP_INT_MAX);
        add_filter('um_edit_profile_url', array(__CLASS__, 'carry_step'), 10, 2);
        add_action('template_redirect', array(__CLASS__, 'note_register_page'), 1);
        add_action('wp_footer', array(__CLASS__, 'print_register_script'), 20);
    }

    // ------------------------------------------------------------------
    // A. The step's redirect carries the way back
    // ------------------------------------------------------------------

    /** 'wp_redirect': the yearly profile step's redirect gets redirect_to = the page asked for. */
    public static function filter_redirect($location, $status = 302) {
        if (!is_string($location) || !self::is_profile_step($location)) {
            return $location;
        }
        return self::with_way_back($location, self::current_request());
    }

    /**
     * The request as with_way_back() needs it: method, admin, ajax, cron,
     * rest, logged_in and url (the address asked for, '' when unknown).
     */
    public static function current_request() {
        $method = isset($_SERVER['REQUEST_METHOD']) && is_scalar($_SERVER['REQUEST_METHOD'])
            ? strtoupper((string) wp_unslash($_SERVER['REQUEST_METHOD'])) : '';
        $rest = (defined('REST_REQUEST') && REST_REQUEST)
            || (function_exists('wp_is_serving_rest_request') && wp_is_serving_rest_request());
        return array(
            'method' => $method,
            'admin' => is_admin(),
            'ajax' => wp_doing_ajax(),
            'cron' => wp_doing_cron(),
            'rest' => (bool) $rest,
            'logged_in' => is_user_logged_in(),
            'url' => self::requested_url(),
        );
    }

    /**
     * $location with redirect_to added when it is the step's redirect and
     * $request is a front-end GET by a logged-in member for a usable target;
     * else $location unchanged.
     */
    public static function with_way_back($location, array $request) {
        if (!is_string($location) || !self::is_profile_step($location)) {
            return $location;
        }
        $front_get = isset($request['method']) && $request['method'] === 'GET'
            && empty($request['admin']) && empty($request['ajax'])
            && empty($request['cron']) && empty($request['rest'])
            && !empty($request['logged_in']);
        if (!$front_get) {
            return $location;
        }
        $target = self::usable_target(isset($request['url']) ? $request['url'] : '');
        if ($target === '') {
            return $location;
        }
        // add_query_arg() would read an &amp; as part of the next key.
        $location = str_replace(array('&amp;', '&#038;'), '&', $location);
        return add_query_arg('redirect_to', rawurlencode($target), $location);
    }

    /**
     * True for an address on this site (absolute or relative) whose path is
     * the profile page and whose query has update_required=1 and no
     * redirect_to, in any order.
     */
    public static function is_profile_step($location) {
        $location = str_replace(array('&amp;', '&#038;'), '&', trim((string) $location));
        $parts = wp_parse_url($location);
        if (!is_array($parts) || !isset($parts['path'], $parts['query'])) {
            return false;
        }
        if (isset($parts['host']) && !self::same_host($parts['host'])) {
            return false;
        }
        if (!self::is_profile_path($parts['path'], false)) {
            return false;
        }
        parse_str($parts['query'], $query);
        return isset($query[self::STEP_FLAG]) && $query[self::STEP_FLAG] === '1'
            && !array_key_exists('redirect_to', $query);
    }

    /**
     * The address asked for: this site's scheme and host with REQUEST_URI
     * (never home_url() of it, which would repeat a home path). '' when
     * REQUEST_URI isn't a path.
     */
    public static function requested_url() {
        $uri = isset($_SERVER['REQUEST_URI']) && is_scalar($_SERVER['REQUEST_URI'])
            ? (string) wp_unslash($_SERVER['REQUEST_URI']) : '';
        if ($uri === '' || $uri[0] !== '/' || strpos($uri, '//') === 0) {
            return '';
        }
        $home = wp_parse_url(home_url('/'));
        if (!is_array($home) || empty($home['scheme']) || empty($home['host'])) {
            return '';
        }
        $port = isset($home['port']) ? ':' . $home['port'] : '';
        return $home['scheme'] . '://' . $home['host'] . $port . $uri;
    }

    // ------------------------------------------------------------------
    // B. After the confirming save, back to the target
    // ------------------------------------------------------------------

    /** 'um_update_profile_redirect_after': the redirect_to of the step's edit page, once the save confirmed the year. */
    public static function after_profile_save($url, $user_id = 0, $args = array()) {
        return self::target_after_save($url, $user_id, $_GET);
    }

    /**
     * The target in $get when it carries update_required=1 and a usable
     * redirect_to, and the save confirmed this member (the current user) for
     * this year; else $url.
     */
    public static function target_after_save($url, $user_id, array $get) {
        self::$target = '';
        if (self::get_value($get, self::STEP_FLAG) !== '1') {
            return $url;
        }
        $user_id = (int) $user_id;
        if ($user_id <= 0 || $user_id !== get_current_user_id()) {
            return $url;
        }
        if ((string) get_user_meta($user_id, self::CONFIRM_META, true) !== wp_date('Y')) {
            return $url;
        }
        $target = self::usable_target(self::get_value($get, 'redirect_to'));
        if ($target === '') {
            return $url;
        }
        self::$target = $target;
        return $target;
    }

    /**
     * 'um_edit_profile_cancel_uri', last: Ultimate Member passes the save's
     * redirect through its cancel address; once after_profile_save() chose a
     * target, that is the address.
     */
    public static function keep_target($url) {
        if (self::$target === '') {
            return $url;
        }
        $target = self::$target;
        self::$target = '';
        return $target;
    }

    /**
     * 'um_edit_profile_url': the member's own edit link, drawn on a page
     * whose address carries the step (after Cancel, say), keeps it.
     */
    public static function carry_step($url, $user_id = 0) {
        $user_id = (int) $user_id;
        if ($user_id > 0 && $user_id !== get_current_user_id()) {
            return $url;
        }
        return self::edit_url_with_step($url, $_GET);
    }

    /**
     * $url with update_required=1 and the redirect_to of $get added when $get
     * carries update_required=1 and a usable redirect_to, and $url is the
     * profile page on this site with no redirect_to yet; else $url unchanged.
     */
    public static function edit_url_with_step($url, array $get) {
        if (!is_string($url) || self::get_value($get, self::STEP_FLAG) !== '1') {
            return $url;
        }
        $target = self::usable_target(self::get_value($get, 'redirect_to'));
        if ($target === '') {
            return $url;
        }
        $clean = str_replace(array('&amp;', '&#038;'), '&', trim($url));
        $parts = wp_parse_url($clean);
        if (!is_array($parts) || !isset($parts['path']) || !self::is_profile_path($parts['path'], false)) {
            return $url;
        }
        if (isset($parts['host']) && !self::same_host($parts['host'])) {
            return $url;
        }
        $query = array();
        if (isset($parts['query'])) {
            parse_str($parts['query'], $query);
        }
        if (array_key_exists('redirect_to', $query)) {
            return $url;
        }
        return add_query_arg('redirect_to', rawurlencode($target), add_query_arg(self::STEP_FLAG, '1', $clean));
    }

    // ------------------------------------------------------------------
    // C. The register page's login links keep the way back
    // ------------------------------------------------------------------

    /** template_redirect: note whether this is Ultimate Member's register page (the main query's page). */
    public static function note_register_page() {
        self::$register_page = function_exists('um_is_core_page') && um_is_core_page('register');
    }

    /** wp_footer: the register page's script, when there is one. */
    public static function print_register_script() {
        echo self::register_script(self::$register_page, $_GET); // phpcs:ignore WordPress.Security.EscapeOutput -- built from wp_json_encode() with JSON_FLAGS
    }

    /**
     * The script for Ultimate Member's register page: only there, only with a
     * usable redirect_to in $get and a login page to compare with; else ''.
     * A click (or middle click, or a right click for a new tab) on a link to
     * the login page (same origin and path) that has no redirect_to adds it.
     */
    public static function register_script($is_register_page, array $get) {
        if (!$is_register_page) {
            return '';
        }
        $back = self::usable_target(self::get_value($get, 'redirect_to'));
        $login = function_exists('um_get_core_page') ? um_get_core_page('login') : '';
        if ($back === '' || !is_string($login) || $login === '') {
            return '';
        }
        return "<script>\n(function () {\n"
            . '    var back = ' . wp_json_encode($back, self::JSON_FLAGS) . ";\n"
            . '    var login = ' . wp_json_encode($login, self::JSON_FLAGS) . ";\n"
            . "    var page;\n"
            . "    try { page = new URL(login, document.baseURI); } catch (e) { return; }\n"
            . "    function bare(path) { return path.replace(/\\/+$/, ''); }\n"
            . "    function keep(event) {\n"
            . "        var link = event.target && event.target.closest ? event.target.closest('a[href]') : null;\n"
            . "        if (!link || typeof link.href !== 'string') { return; }\n"
            . "        var url;\n"
            . "        try { url = new URL(link.href, document.baseURI); } catch (e) { return; }\n"
            . "        if (url.origin !== page.origin || bare(url.pathname) !== bare(page.pathname) || url.searchParams.has('redirect_to')) { return; }\n"
            . "        url.searchParams.set('redirect_to', back);\n"
            . "        link.href = url.toString();\n"
            . "    }\n"
            . "    ['click', 'auxclick', 'contextmenu'].forEach(function (type) { document.addEventListener(type, keep, true); });\n"
            . "})();\n</script>\n";
    }

    // ------------------------------------------------------------------
    // Shared
    // ------------------------------------------------------------------

    /**
     * $url as wp_validate_redirect() returns it when it is on this site, not
     * the profile page (or under it) and at most MAX_URL characters; else ''.
     */
    public static function usable_target($url) {
        if (!is_string($url)) {
            return '';
        }
        $url = trim($url);
        if ($url === '' || strlen($url) > self::MAX_URL) {
            return '';
        }
        $valid = wp_validate_redirect($url, '');
        if (!is_string($valid) || $valid === '') {
            return '';
        }
        $path = wp_parse_url($valid, PHP_URL_PATH);
        if (self::is_profile_path(is_string($path) ? $path : '', true)) {
            return '';
        }
        return $valid;
    }

    /** True for the profile page's path (trailing slash or not); with $or_under, a path under it too. */
    private static function is_profile_path($path, $or_under) {
        $home = wp_parse_url(home_url('/'), PHP_URL_PATH);
        $profile = strtolower(trim(trim(is_string($home) ? $home : '', '/') . '/' . TeamOversight_Program_Booking::PROFILE_PAGE_PATH, '/'));
        $path = strtolower(trim((string) $path, '/'));
        return $path === $profile || ($or_under && strpos($path, $profile . '/') === 0);
    }

    private static function same_host($host) {
        $home = wp_parse_url(home_url('/'), PHP_URL_HOST);
        return is_string($home) && strtolower((string) $host) === strtolower($home);
    }

    /** One scalar value of a request array, unslashed and trimmed ('' when missing or not scalar). */
    private static function get_value(array $get, $key) {
        return isset($get[$key]) && is_scalar($get[$key]) ? trim(wp_unslash((string) $get[$key])) : '';
    }
}
