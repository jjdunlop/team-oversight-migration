<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Member Lookup: search any account on the site and see everything the club
 * holds about that one person on one screen — profile and emergency
 * contacts, membership grants, team history, fees and payments, trial
 * applications, recent orders and activity.
 *
 * Deliberately search-first. The site has thousands of accounts, so this
 * page never lists them: nothing is queried until a search term is entered,
 * results are capped, and the detail view costs one person's worth of
 * queries. It also covers *every* account, not just people on the
 * membership ledger — casual program participants and lapsed members have
 * emergency contacts too.
 *
 * 2.0.0: the Profile card's Change email (admin-post murvc_email_change:
 * Check shows what TeamOversight_Email_Change::preview() finds, Change
 * email saves through TeamOversight_Email_Change::change()), a Billing
 * email row when it differs from the account email, and the Email history
 * card from the change journal. Addresses never go in a URL.
 *
 * 2.1.0: the Profile card's Calendar row (Link made / No link yet) and, for
 * administrators, Make a new link (TeamOversight_Calendar handles the post).
 */
class TeamOversight_Member_Lookup {

    /** Most search results shown at once. */
    const RESULT_LIMIT = 25;

    /** Minimum search length — stops a stray keystroke scanning the table. */
    const MIN_TERM = 2;

    /** Profile fields worth searching, beyond the users table itself. */
    const SEARCH_META = array(
        'first_name', 'last_name', 'full_name', 'mobile_number', 'StudentID',
        'emergency_contact_name', 'emergency_contact_number',
        'emergency_contact_name_37', 'emergency_contact_number_38',
    );

    /** The subset of the above that identifies someone's emergency contact. */
    const EMERGENCY_META = array(
        'emergency_contact_name' => 'emergency_contact_number',
        'emergency_contact_name_37' => 'emergency_contact_number_38',
    );

    /** 1.97.0: the Club news emails row's two administrator buttons (admin-post). */
    const NEWS_ACTION = 'murvc_news_admin';
    const NEWS_FLASH_PREFIX = 'murvc_lookup_news_flash_';

    /** 2.0.5: the Club email copies box's Allow again button (admin-post; its notice uses NEWS_FLASH_PREFIX). */
    const COPIES_ACTION = 'murvc_copies_admin';

    /**
     * 2.0.0: the Profile card's Change email (admin-post). The nonce is
     * EMAIL_ACTION . '_' . user id; the flash is EMAIL_FLASH_PREFIX . the
     * administrator's id, for EMAIL_FLASH_SECONDS.
     */
    const EMAIL_ACTION = 'murvc_email_change';
    const EMAIL_FLASH_PREFIX = 'murvc_lookup_email_flash_';
    const EMAIL_FLASH_SECONDS = 300;

    /** What was typed is kept for one redisplay, cut to this many characters. */
    const EMAIL_TYPED_MAX = 254;

    private static $hooks_registered = false;

    /** The last search's accounts found by an earlier email: user id => addresses (2.0.0). */
    private $previous_matches = array();

    /** Added once, from team_oversight_init(): the Club news emails buttons' and Change email's handlers. */
    public static function register_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('admin_post_' . self::NEWS_ACTION, array(__CLASS__, 'handle_news_admin'));
        add_action('admin_post_' . self::EMAIL_ACTION, array(__CLASS__, 'handle_email_change'));
        add_action('admin_post_' . self::COPIES_ACTION, array(__CLASS__, 'handle_copies_admin'));
    }

    /** admin-post murvc_copies_admin: Allow again for one stopped address, then back to the person's page. */
    public static function handle_copies_admin() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can do this.'), '', array('response' => 403));
        }
        $out = self::process_copies_admin($_POST, get_current_user_id());
        wp_safe_redirect($out['redirect']);
        exit;
    }

    /**
     * Allow again, without the redirect (the tests call it). $post: the
     * slashed request (user, address, _wpnonce for murvc_copies_admin_<user
     * id>). Administrators only. Leaves a notice for the person's page.
     * Returns array(ok, message, redirect, refused ('' or cap, nonce,
     * missing, address)).
     */
    public static function process_copies_admin($post, $actor_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $actor_id = intval($actor_id);
        $user_id = isset($p['user']) && is_scalar($p['user']) ? absint($p['user']) : 0;
        $address = isset($p['address']) && is_string($p['address']) ? strtolower(trim($p['address'])) : '';
        $out = array('ok' => false, 'message' => '', 'redirect' => $user_id > 0 ? self::profile_url($user_id) . '#email-copies' : admin_url('admin.php?page=club-membership-lookup'), 'refused' => '');
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            $out['message'] = 'Only administrators can do this.';
            $out['refused'] = 'cap';
            return $out;
        }
        $finish = function ($ok, $message, $refused = '') use (&$out, $actor_id) {
            $out['ok'] = $ok;
            $out['message'] = $message;
            $out['refused'] = $refused;
            set_transient(self::NEWS_FLASH_PREFIX . $actor_id, array($ok ? 'success' : 'error', $message), 5 * MINUTE_IN_SECONDS);
            return $out;
        };
        $nonce = isset($p['_wpnonce']) && is_string($p['_wpnonce']) ? $p['_wpnonce'] : '';
        if ($user_id <= 0 || $nonce === '' || !wp_verify_nonce($nonce, self::COPIES_ACTION . '_' . $user_id)) {
            return $finish(false, 'This page has expired, so nothing was changed. Reload it and try again.', 'nonce');
        }
        if (!class_exists('TeamOversight_Email_Copies') || !get_userdata($user_id)) {
            return $finish(false, 'No account with that ID — it may have been deleted.', 'missing');
        }
        if ($address === '' || !in_array($address, TeamOversight_Email_Copies::stopped($user_id), true)) {
            return $finish(false, 'That address isn\'t on this account\'s stopped list any more, so nothing was changed.', 'address');
        }
        TeamOversight_Email_Copies::allow_again($user_id, $address, $actor_id);
        return $finish(true, $address . ' can get copies again once the member adds it back on their profile.');
    }

    /**
     * The Club email copies box (2.0.5), for an account with extra addresses
     * or stopped ones: each address with its added date (and why copies
     * don't go to it, when they don't), each stopped address with Allow
     * again. Addresses in full: Member Lookup is for administrators. ''
     * when there is nothing to show.
     */
    public static function copies_card_html($user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0 || !class_exists('TeamOversight_Email_Copies')) {
            return '';
        }
        $facts = TeamOversight_Email_Copies::admin_facts($user_id);
        if (!$facts['listed'] && !$facts['stopped']) {
            return '';
        }
        $html = '<div class="murvc-card" id="email-copies"><h3>Club email copies</h3>';
        if ($facts['listed']) {
            $html .= '<table class="murvc-kv">';
            foreach ($facts['listed'] as $i => $row) {
                $ts = $row['added'] !== '' ? strtotime($row['added']) : false;
                $html .= '<tr><th>' . ($i === 0 ? 'Copies to' : '&nbsp;') . '</th><td><a href="mailto:' . esc_attr($row['address']) . '">' . esc_html($row['address']) . '</a>'
                    . ($ts ? ' <span class="murvc-muted">added ' . esc_html(date('j M Y', $ts)) . '</span>' : '')
                    . ($row['why_not'] !== '' ? '<br><span class="murvc-muted">' . esc_html('No copies go: ' . $row['why_not'] . '.') . '</span>' : '')
                    . (!empty($row['own_account']) ? '<br><span class="murvc-muted">' . esc_html('This address has its own club account too. Copies still go to it.') . '</span>' : '')
                    . '</td></tr>';
            }
            $html .= '</table>';
        } else {
            $html .= '<p class="murvc-muted">No extra addresses on this account.</p>';
        }
        if ($facts['stopped']) {
            $html .= '<p><strong>Asked to stop</strong> <span class="murvc-muted">(the member can\'t add these back)</span></p><table class="murvc-kv">';
            foreach ($facts['stopped'] as $address) {
                $html .= '<tr><td>' . esc_html($address) . '</td><td>'
                    . '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="murvc-news-form" onsubmit="return confirm(' . esc_attr(wp_json_encode('Only allow it again when the person at that address has asked. Allow copies to ' . $address . ' again?')) . ');">'
                    . '<input type="hidden" name="action" value="' . esc_attr(self::COPIES_ACTION) . '">'
                    . '<input type="hidden" name="user" value="' . $user_id . '">'
                    . '<input type="hidden" name="address" value="' . esc_attr($address) . '">'
                    . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::COPIES_ACTION . '_' . $user_id)) . '">'
                    . '<button type="submit" class="button button-small">Allow again</button></form>'
                    . '</td></tr>';
            }
            $html .= '</table>';
        }
        $html .= '<p class="murvc-muted">Each address gets its own copy of fee, trial, offer, Social League and club mailout emails, never sign-in or password emails. The member changes them on their profile; every copy has a link to stop them.</p>';
        return $html . '</div>';
    }

    /** admin-post murvc_news_admin: Stop club news / Start them again for one account, then back to their page. */
    public static function handle_news_admin() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can do this.'), '', array('response' => 403));
        }
        $out = self::process_news_admin($_POST, get_current_user_id());
        wp_safe_redirect($out['redirect']);
        exit;
    }

    /**
     * The two buttons, without the redirect (the tests call it). $post: the
     * slashed request (user, do = stop | start, _wpnonce for
     * murvc_news_admin_<user id>). Administrators only; Stop records the
     * opt-out as by an administrator (on the person's request), Start
     * removes it (only when the person asks; the button's confirm says so).
     * Leaves a notice for the person's page. Returns array(ok, message,
     * redirect, refused ('' or cap, nonce, missing, action)).
     */
    public static function process_news_admin($post, $actor_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $actor_id = intval($actor_id);
        $user_id = isset($p['user']) && is_scalar($p['user']) ? absint($p['user']) : 0;
        $do = isset($p['do']) && is_string($p['do']) ? sanitize_key($p['do']) : '';
        $out = array('ok' => false, 'message' => '', 'redirect' => $user_id > 0 ? self::profile_url($user_id) : admin_url('admin.php?page=club-membership-lookup'), 'refused' => '');
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            $out['message'] = 'Only administrators can do this.';
            $out['refused'] = 'cap';
            return $out;
        }
        $finish = function ($ok, $message, $refused = '') use (&$out, $actor_id) {
            $out['ok'] = $ok;
            $out['message'] = $message;
            $out['refused'] = $refused;
            set_transient(self::NEWS_FLASH_PREFIX . $actor_id, array($ok ? 'success' : 'error', $message), 5 * MINUTE_IN_SECONDS);
            return $out;
        };
        $nonce = isset($p['_wpnonce']) && is_string($p['_wpnonce']) ? $p['_wpnonce'] : '';
        if ($user_id <= 0 || $nonce === '' || !wp_verify_nonce($nonce, self::NEWS_ACTION . '_' . $user_id)) {
            return $finish(false, 'This page has expired, so nothing was changed. Reload it and try again.', 'nonce');
        }
        if (!class_exists('TeamOversight_Mailouts') || !get_userdata($user_id)) {
            return $finish(false, 'No account with that ID — it may have been deleted.', 'missing');
        }
        if ($do === 'stop') {
            return TeamOversight_Mailouts::opt_out($user_id, 'admin')
                ? $finish(true, 'Club news emails stopped for this account.')
                : $finish(true, 'Club news emails were already stopped for this account.');
        }
        if ($do === 'start') {
            return TeamOversight_Mailouts::opt_in($user_id, 'admin')
                ? $finish(true, 'Club news emails started again for this account.')
                : $finish(true, 'Club news emails were already on for this account.');
        }
        return $finish(false, 'That button isn\'t recognised. Reload the page and try again.', 'action');
    }

    /**
     * The Profile card's Club news emails row (1.97.0): On, or Unsubscribed on
     * DATE (via the email link / via one click / by an administrator), with
     * the administrator's button. '' when mailouts aren't in this build.
     */
    public static function news_row_html($user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0 || !class_exists('TeamOversight_Mailouts')) {
            return '';
        }
        $facts = TeamOversight_Mailouts::optout_facts($user_id);
        $form = function ($do, $label, $confirm) use ($user_id) {
            return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="murvc-news-form"'
                . ($confirm !== '' ? ' onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');"' : '') . '>'
                . '<input type="hidden" name="action" value="' . esc_attr(self::NEWS_ACTION) . '">'
                . '<input type="hidden" name="user" value="' . $user_id . '">'
                . '<input type="hidden" name="do" value="' . esc_attr($do) . '">'
                . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::NEWS_ACTION . '_' . $user_id)) . '">'
                . '<button type="submit" class="button button-small">' . esc_html($label) . '</button></form>';
        };
        if (!$facts['opted_out']) {
            $cell = 'On ' . $form('stop', 'Stop club news', '') . ' <span class="murvc-muted">when they ask you to</span>';
        } else {
            $via = array('link' => '(via the email link)', 'one_click' => '(via one click in their email program)', 'admin' => '(by an administrator)');
            $ts = strtotime($facts['at']);
            $cell = esc_html('Unsubscribed on ' . ($ts ? date('j M Y', $ts) : $facts['at']) . ' ' . (isset($via[$facts['via']]) ? $via[$facts['via']] : $via['link']))
                . ' ' . $form('start', 'Start them again', 'Only start club news again when the person has asked for it. Start sending them club news?');
        }
        return '<tr class="murvc-news-row"><th>Club news emails</th><td>' . $cell . '</td></tr>';
    }

    /**
     * The Profile card's Calendar row (2.1.0): Link made or No link yet. With
     * a link, administrators get Make a new link (for a member whose link
     * was shared): admin-post TeamOversight_Calendar::ADMIN_ACTION, handled
     * and logged by TeamOversight_Calendar::process_admin_reset(). The link
     * itself is never shown here. '' when the calendar isn't in this build.
     */
    public static function calendar_row_html($user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0 || !class_exists('TeamOversight_Calendar') || !method_exists('TeamOversight_Calendar', 'has_link')
            || !method_exists('TeamOversight_Calendar', 'process_admin_reset')) {
            return '';
        }
        if (!TeamOversight_Calendar::has_link($user_id)) {
            return '<tr class="murvc-calendar-row"><th>Calendar</th><td><span class="murvc-muted">No link yet</span></td></tr>';
        }
        $cell = 'Link made';
        if (current_user_can('manage_options')) {
            $confirm = 'Only make a new link when the member asks, for example because their link was shared. Their old link stops working, and they add the new one from the My calendar page. Make a new link?';
            $cell .= ' <form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="murvc-news-form" onsubmit="return confirm(' . esc_attr(wp_json_encode($confirm)) . ');">'
                . '<input type="hidden" name="action" value="' . esc_attr(TeamOversight_Calendar::ADMIN_ACTION) . '">'
                . '<input type="hidden" name="user" value="' . $user_id . '">'
                . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(TeamOversight_Calendar::ADMIN_NONCE_PREFIX . $user_id)) . '">'
                . '<button type="submit" class="button button-small">Make a new link</button></form>';
        }
        return '<tr class="murvc-calendar-row"><th>Calendar</th><td>' . $cell . '</td></tr>';
    }

    // ------------------------------------------------------------------
    // Change email (2.0.0)
    // ------------------------------------------------------------------

    /** admin-post murvc_email_change: Check or Change email for one account, then back to their page #email-change. */
    public static function handle_email_change() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('Only administrators can do this.'), '', array('response' => 403));
        }
        $out = self::process_email_change($_POST, get_current_user_id());
        wp_safe_redirect($out['redirect']);
        exit;
    }

    /**
     * Change email without the redirect (the tests call it). $post: the
     * slashed request: user, step (check | apply), new_email, reason, tell
     * (1 = tell the member at both addresses), current (the email the page
     * was drawn with) and _wpnonce for murvc_email_change_<user id>.
     * Administrators only. Step check runs TeamOversight_Email_Change::
     * preview() and writes nothing; step apply runs ::change(), which goes
     * through wp_update_user(). Either way the outcome and what was typed go
     * in the flash (EMAIL_FLASH_PREFIX + actor id, EMAIL_FLASH_SECONDS) for
     * the person's page to show once. No address goes in the redirect.
     * Returns array(ok, message, redirect, refused ('' or cap, nonce,
     * missing, step, stale, refused), step, preview (preview()'s array or
     * null), result (change()'s array or null), flash (what was stored, or
     * null)).
     */
    public static function process_email_change($post, $actor_id) {
        $p = is_array($post) ? wp_unslash($post) : array();
        $actor_id = intval($actor_id);
        $user_id = isset($p['user']) && is_scalar($p['user']) ? absint($p['user']) : 0;
        $step = isset($p['step']) && is_string($p['step']) ? sanitize_key($p['step']) : '';
        $new = isset($p['new_email']) && is_string($p['new_email']) ? trim($p['new_email']) : '';
        $reason_max = class_exists('TeamOversight_Email_Change') ? TeamOversight_Email_Change::REASON_MAX : 200;
        $reason = isset($p['reason']) && is_string($p['reason']) ? self::cut_chars(sanitize_text_field($p['reason']), $reason_max) : '';
        $tell = !empty($p['tell']);
        $current = isset($p['current']) && is_string($p['current']) ? $p['current'] : '';
        $out = array(
            'ok' => false,
            'message' => '',
            'redirect' => $user_id > 0 ? self::profile_url($user_id) . '#email-change' : admin_url('admin.php?page=club-membership-lookup'),
            'refused' => '',
            'step' => $step,
            'preview' => null,
            'result' => null,
            'flash' => null,
        );
        if ($actor_id <= 0 || !user_can($actor_id, 'manage_options')) {
            $out['message'] = 'Only administrators can do this.';
            $out['refused'] = 'cap';
            return $out;
        }

        // What the person's page shows once: the outcome, and what was typed
        // so a refused check can be put right without typing it again.
        $flash = array(
            'user_id' => $user_id,
            'step' => $step,
            'state' => 'refused',
            'message' => '',
            'refusals' => array(),
            'refusals_html' => array(),
            'new' => self::cut_chars($new, self::EMAIL_TYPED_MAX),
            'reason' => $reason,
            'tell' => $tell,
            'preview' => null,
            'flag_words' => array(),
            'busy' => false,
            'journal_id' => 0,
        );
        $finish = function ($state, $message, $refused = '', $refusals = array(), $refusals_html = null) use (&$out, &$flash, $actor_id) {
            $refusals = array_values(array_map('strval', (array) $refusals));
            if ($refusals_html === null) {
                $refusals_html = array_map('esc_html', $refusals);
            }
            $flash['state'] = $state;
            $flash['message'] = (string) $message;
            $flash['refusals'] = $refusals;
            $flash['refusals_html'] = array_values(array_map('strval', (array) $refusals_html));
            $out['ok'] = $state !== 'refused';
            $out['message'] = (string) $message;
            $out['refused'] = $refused;
            $out['flash'] = $flash;
            set_transient(self::EMAIL_FLASH_PREFIX . $actor_id, $flash, self::EMAIL_FLASH_SECONDS);
            return $out;
        };
        $refuse = function ($refused, $sentence) use ($finish) {
            return $finish('refused', $sentence, $refused, array($sentence));
        };

        $nonce = isset($p['_wpnonce']) && is_string($p['_wpnonce']) ? $p['_wpnonce'] : '';
        if ($user_id <= 0 || $nonce === '' || !wp_verify_nonce($nonce, self::EMAIL_ACTION . '_' . $user_id)) {
            return $refuse('nonce', 'This page has expired, so nothing was changed. Reload it and try again.');
        }
        if (!class_exists('TeamOversight_Email_Change') || !get_userdata($user_id)) {
            return $refuse('missing', 'No account with that ID — it may have been deleted.');
        }

        if ($step === 'check') {
            $preview = TeamOversight_Email_Change::preview($user_id, $new);
            $out['preview'] = $preview;
            if ((string) $preview['current'] !== $current) {
                return $refuse('stale', 'This member\'s email changed since the page was opened. Reload it and try again.');
            }
            if (empty($preview['ok'])) {
                $sentences = (array) $preview['refusals'];
                return $finish('refused', implode(' ', $sentences), 'refused', $sentences, (array) $preview['refusals_html']);
            }
            // The flags the change would record; rows with no account under
            // the new address are already one of the warnings.
            $flag_words = array();
            foreach ((array) $preview['flags'] as $i => $f) {
                if (is_array($f) && isset($f['type']) && $f['type'] === 'new_address_on_other_rows') {
                    continue;
                }
                if (isset($preview['flag_words'][$i]) && $preview['flag_words'][$i] !== '') {
                    $flag_words[] = (string) $preview['flag_words'][$i];
                }
            }
            $flash['preview'] = array(
                'current' => (string) $preview['current'],
                'new' => (string) $preview['new'],
                'case_only' => !empty($preview['case_only']),
                'total' => (int) $preview['total'],
                'counts_by_table' => (array) $preview['counts_by_table'],
                'adopt' => (int) $preview['adopt'],
                'billing' => (string) $preview['billing'],
                'billing_email' => (string) $preview['billing_email'],
                'username' => isset($preview['username']) ? (string) $preview['username'] : 'none',
                'username_words' => isset($preview['username_words']) ? (string) $preview['username_words'] : '',
                'warnings' => array_values((array) $preview['warnings']),
                'warnings_html' => array_values((array) $preview['warnings_html']),
                'flag_words' => $flag_words,
            );
            return $finish('preview', '');
        }

        if ($step === 'apply') {
            $result = TeamOversight_Email_Change::change($user_id, $new, $actor_id, array(
                'tell' => $tell,
                'reason' => $reason,
                'expected_current' => $current,
            ));
            $out['result'] = $result;
            if (empty($result['ok'])) {
                $sentences = !empty($result['refusals']) ? (array) $result['refusals'] : array((string) $result['message']);
                return $finish('refused', (string) $result['message'], 'refused', $sentences);
            }
            $flash['busy'] = !empty($result['busy']);
            $flash['journal_id'] = isset($result['journal_id']) ? (int) $result['journal_id'] : 0;
            if (!empty($result['journal']) && is_array($result['journal']) && !empty($result['journal']['flag_words'])) {
                $flash['flag_words'] = array_values(array_filter(array_map('strval', (array) $result['journal']['flag_words'])));
            }
            return $finish('done', (string) $result['message']);
        }

        return $refuse('step', 'That button isn\'t recognised. Reload the page and try again.');
    }

    /**
     * The Profile card's Change email button: a details element (no script)
     * holding the Check form. $with_id: anchor it at #email-change (the
     * page leaves the anchor to the panel when one is shown). '' when the
     * follow-through isn't in this build.
     */
    public static function email_change_html($user, $with_id = true) {
        if (!($user instanceof WP_User) || !class_exists('TeamOversight_Email_Change')) {
            return '';
        }
        return '<details class="murvc-email-change"' . ($with_id ? ' id="email-change"' : '') . '>'
            . '<summary class="button button-small">Change email</summary>'
            . self::email_form_html($user)
            . '</details>';
    }

    /**
     * The panel the page shows once after Check or Change email (card-wide,
     * #email-change), from the flash process_email_change() stored: the
     * refusal with the form to check again; what the change will do with
     * Change email and Cancel; or the outcome. '' when the flash isn't
     * about this account.
     */
    public static function email_panel_html($user, $flash) {
        if (!($user instanceof WP_User) || !is_array($flash) || !isset($flash['user_id']) || intval($flash['user_id']) !== intval($user->ID)) {
            return '';
        }
        $user_id = intval($user->ID);
        $state = isset($flash['state']) && in_array($flash['state'], array('refused', 'preview', 'done'), true) ? $flash['state'] : 'refused';
        $typed = array(
            'new' => isset($flash['new']) ? (string) $flash['new'] : '',
            'reason' => isset($flash['reason']) ? (string) $flash['reason'] : '',
            'tell' => !empty($flash['tell']),
        );
        $cancel = '<a class="button" href="' . esc_url(self::profile_url($user_id)) . '">Cancel</a>';
        $pv = ($state === 'preview' && isset($flash['preview']) && is_array($flash['preview']) && class_exists('TeamOversight_Email_Change')) ? $flash['preview'] : null;
        if ($state === 'preview' && $pv === null) {
            $state = 'refused';
        }
        // Another change since the check: its preview no longer holds.
        if ($pv !== null && (!isset($pv['current']) || (string) $pv['current'] !== (string) $user->user_email)) {
            $state = 'refused';
            $flash['refusals'] = array('This member\'s email changed since you checked. Check the new address again.');
            $flash['refusals_html'] = array(esc_html($flash['refusals'][0]));
        }

        $html = '<div class="murvc-card card-wide murvc-email-panel is-' . esc_attr($state) . '" id="email-change">'
            . '<h3>Change email</h3>';

        if ($state === 'done') {
            $busy = !empty($flash['busy']);
            $html .= '<div class="notice notice-' . ($busy ? 'warning' : 'success') . ' inline"><p>' . esc_html(isset($flash['message']) ? (string) $flash['message'] : '') . '</p></div>';
            $flags = isset($flash['flag_words']) ? array_values(array_filter((array) $flash['flag_words'])) : array();
            if (!empty($flags)) {
                $html .= '<p class="murvc-email-lead">To check:</p><ul class="murvc-email-list">';
                foreach ($flags as $words) {
                    $html .= '<li>' . esc_html((string) $words) . '</li>';
                }
                $html .= '</ul>';
            }
            if (!empty($flash['journal_id'])) {
                $html .= '<p class="murvc-muted">The change is recorded under Email history below.</p>';
            }
            return $html . '</div>';
        }

        if ($state === 'refused') {
            $sentences = isset($flash['refusals_html']) ? array_values((array) $flash['refusals_html']) : array();
            if (empty($sentences) && !empty($flash['message'])) {
                $sentences = array(esc_html((string) $flash['message']));
            }
            $html .= '<div class="notice notice-error inline">';
            foreach ($sentences as $sentence) {
                $html .= '<p>' . self::kses_links((string) $sentence) . '</p>';
            }
            $html .= '</div>'
                . '<p class="murvc-email-lead">Check the address again:</p>'
                . self::email_form_html($user, $typed, $cancel);
            return $html . '</div>';
        }

        // The check passed: what the change will do.
        $current = (string) $pv['current'];
        $new = (string) $pv['new'];
        $case_only = !empty($pv['case_only']);
        $total = isset($pv['total']) ? intval($pv['total']) : 0;
        $adopt = isset($pv['adopt']) ? intval($pv['adopt']) : 0;
        $html .= '<p class="murvc-email-fromto"><span class="murvc-muted">' . esc_html($current) . '</span> &rarr; <strong>' . esc_html($new) . '</strong></p>';

        $warnings = isset($pv['warnings_html']) ? array_values((array) $pv['warnings_html']) : array();
        if (!empty($warnings)) {
            $html .= '<div class="notice notice-warning inline">';
            foreach ($warnings as $warning) {
                $html .= '<p>' . self::kses_links((string) $warning) . '</p>';
            }
            $html .= '</div>';
        }

        $lines = array();
        if ($case_only) {
            $lines[] = 'Only the letter case changes, so nobody is emailed.';
        }
        if ($total > 0) {
            $counts = isset($pv['counts_by_table']) ? (array) $pv['counts_by_table'] : array();
            $lines[] = ucfirst(TeamOversight_Email_Change::count_words($counts)) . ' will show the new address.';
            if ($adopt > 0) {
                $lines[] = $total === 1 && $adopt === 1
                    ? 'It has no account yet and will become this member\'s.'
                    : 'Of these, ' . $adopt . ($adopt === 1 ? ' has' : ' have') . ' no account yet and will become this member\'s.';
            }
        } else {
            $lines[] = 'No club records need changing.';
        }
        $billing = isset($pv['billing']) ? (string) $pv['billing'] : 'none';
        if ($billing === 'update') {
            $lines[] = 'Billing email: updated too.';
        } elseif ($billing === 'keep') {
            $lines[] = 'Billing email: left as ' . (isset($pv['billing_email']) ? (string) $pv['billing_email'] : '') . ' (it isn\'t the old address).';
        } elseif (isset($pv['billing_email']) && (string) $pv['billing_email'] !== '') {
            $lines[] = 'Billing email: already the new address.';
        }
        // The username follows (a username kept for a reason is one of the
        // warnings above).
        if (isset($pv['username']) && $pv['username'] === 'change' && !empty($pv['username_words'])) {
            $lines[] = (string) $pv['username_words'];
        }
        if (!$case_only) {
            if (!$typed['tell']) {
                $lines[] = 'Nobody will be emailed about this change.';
            } elseif (TeamOversight_Email_Change::notice_on()) {
                $lines[] = 'The member will be told at both addresses.';
            } else {
                $lines[] = 'The member will be told at the new address. The email to the old address is switched off on Account Emails.';
            }
        }
        foreach ($lines as $line) {
            $html .= '<p>' . esc_html($line) . '</p>';
        }
        if ($typed['reason'] !== '') {
            $html .= '<p><span class="murvc-muted">Reason:</span> ' . esc_html($typed['reason']) . '</p>';
        }

        $flags = isset($pv['flag_words']) ? array_values(array_filter((array) $pv['flag_words'])) : array();
        if (!empty($flags)) {
            $html .= '<p class="murvc-email-lead">It will also record these for you to check:</p><ul class="murvc-email-list">';
            foreach ($flags as $words) {
                $html .= '<li>' . esc_html((string) $words) . '</li>';
            }
            $html .= '</ul>';
        }

        $html .= '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="murvc-email-apply">'
            . self::email_hidden_fields($user_id, 'apply', $current)
            . '<input type="hidden" name="new_email" value="' . esc_attr($new) . '">'
            . '<input type="hidden" name="reason" value="' . esc_attr($typed['reason']) . '">'
            . '<input type="hidden" name="tell" value="' . ($typed['tell'] ? '1' : '0') . '">'
            . '<p class="murvc-email-actions"><button type="submit" class="button button-primary">Change email</button> ' . $cancel . '</p>'
            . '</form>';
        return $html . '</div>';
    }

    /**
     * The Profile card's Billing email row: only when the account has a
     * billing email that differs from its email, ignoring case. Plain text
     * (no address in a link).
     */
    public static function billing_row_html($user) {
        if (!($user instanceof WP_User)) {
            return '';
        }
        $billing = (string) get_user_meta($user->ID, 'billing_email', true);
        if ($billing === '' || strcasecmp($billing, (string) $user->user_email) === 0) {
            return '';
        }
        return '<tr class="murvc-billing-row"><th>Billing email</th><td class="murvc-email-cell">' . esc_html($billing)
            . ' <span class="murvc-muted">(shop receipts go here)</span></td></tr>';
    }

    /**
     * The Email history card (card-wide, after Recent activity): the
     * account's journal rows from TeamOversight_Email_Change::history(),
     * newest first, 20 at most. '' when there are none.
     */
    public static function email_history_html($user) {
        if (!($user instanceof WP_User) || !class_exists('TeamOversight_Email_Change')) {
            return '';
        }
        $rows = TeamOversight_Email_Change::history(intval($user->ID), 20);
        if (empty($rows)) {
            return '';
        }
        $dash = '<span class="murvc-muted">&mdash;</span>';
        $html = '<div class="murvc-card card-wide" id="email-history"><h3>Email history</h3>'
            . '<table class="wp-list-table widefat striped murvc-email-history"><thead><tr>'
            . '<th>Date</th><th>Old &rarr; new</th><th>Who</th><th>How</th><th>Records</th><th>To check</th><th>Reason</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $ts = strtotime((string) $row['created_at']);
            $date = $ts ? esc_html(date('j M Y', $ts)) . ' <span class="murvc-muted">' . esc_html(date('g:ia', $ts)) . '</span>' : esc_html((string) $row['created_at']);

            $username_only = !empty($row['username_only']);
            if ($username_only) {
                // wp club-manager email usernames: the username, not the
                // email, changed (old username → the account email).
                $was = isset($row['old_username']) && (string) $row['old_username'] !== '' ? (string) $row['old_username'] : (string) $row['old_email'];
                $change = esc_html($was) . ' &rarr; ' . esc_html((string) $row['new_email']);
            } else {
                $change = esc_html((string) $row['old_email']) . ' &rarr; ' . esc_html((string) $row['new_email']);
            }
            if (!empty($row['case_only'])) {
                $change .= ' <span class="murvc-muted">(letter case only)</span>';
            }
            if (!empty($row['backfill'])) {
                $change .= ' <span class="murvc-muted">(one-off backfill)</span>';
            }

            $total = isset($row['total']) ? intval($row['total']) : 0;
            if ($username_only) {
                $records = esc_html('Username only');
            } else {
                $records = $total > 0
                    ? esc_html($total . ' record' . ($total === 1 ? '' : 's')) . '<br><span class="murvc-muted">' . esc_html((string) $row['count_words']) . '</span>'
                    : '<span class="murvc-muted">none</span>';
                if (isset($row['username']) && $row['username'] === 'changed') {
                    $records .= '<br>' . esc_html('Username changed too');
                }
            }

            $check = array();
            foreach ((array) $row['flag_words'] as $words) {
                if ((string) $words !== '') {
                    $check[] = (string) $words;
                }
            }
            $summary = isset($row['summary']) && is_array($row['summary']) ? $row['summary'] : array();
            if (isset($summary['notice']) && $summary['notice'] === 'failed') {
                $check[] = 'The email to the old address wasn\'t sent.';
            }
            if (isset($summary['new_notice']) && $summary['new_notice'] === 'failed') {
                $check[] = 'The email to the new address wasn\'t sent.';
            }
            $check_html = $dash;
            if (!empty($check)) {
                $check_html = '';
                foreach ($check as $words) {
                    $check_html .= '<p>' . esc_html($words) . '</p>';
                }
            }

            $reason = (string) $row['reason'];
            $html .= '<tr>'
                . '<td data-sort="' . esc_attr((string) $row['created_at']) . '">' . $date . '</td>'
                . '<td class="murvc-email-cell">' . $change . '</td>'
                . '<td>' . esc_html((string) $row['who']) . '</td>'
                . '<td>' . esc_html((string) $row['route_words']) . '</td>'
                . '<td data-sort="' . $total . '">' . $records . '</td>'
                . '<td class="murvc-email-check">' . $check_html . '</td>'
                . '<td>' . ($reason !== '' ? esc_html($reason) : $dash) . '</td>'
                . '</tr>';
        }
        return $html . '</tbody></table></div>';
    }

    /**
     * The Check form: New email, Reason, Tell the member at both addresses.
     * $values (new, reason, tell) refill it after a refusal; $after is
     * extra HTML beside the Check button (the panel's Cancel).
     */
    private static function email_form_html($user, $values = array(), $after = '') {
        $user_id = intval($user->ID);
        $new = isset($values['new']) ? (string) $values['new'] : '';
        $reason = isset($values['reason']) ? (string) $values['reason'] : '';
        $tell = array_key_exists('tell', $values) ? !empty($values['tell']) : true;
        $reason_max = class_exists('TeamOversight_Email_Change') ? TeamOversight_Email_Change::REASON_MAX : 200;
        return '<form method="post" action="' . esc_url(admin_url('admin-post.php')) . '" class="murvc-email-form">'
            . self::email_hidden_fields($user_id, 'check', (string) $user->user_email)
            . '<label>New email<input type="email" name="new_email" value="' . esc_attr($new) . '" required autocomplete="off"></label>'
            . '<label>Reason (optional)<input type="text" name="reason" value="' . esc_attr($reason) . '" maxlength="' . intval($reason_max) . '" autocomplete="off">'
            . '<span class="description">Only committee members see this.</span></label>'
            . '<label class="murvc-email-tell"><input type="checkbox" name="tell" value="1"' . ($tell ? ' checked' : '') . '> Tell the member at both addresses</label>'
            . '<p class="murvc-email-actions"><button type="submit" class="button">Check</button>' . ($after !== '' ? ' ' . $after : '') . '</p>'
            . '</form>';
    }

    /** The hidden fields both forms carry. $current: the email the page was drawn with (in the post, never a URL). */
    private static function email_hidden_fields($user_id, $step, $current) {
        $user_id = intval($user_id);
        return '<input type="hidden" name="action" value="' . esc_attr(self::EMAIL_ACTION) . '">'
            . '<input type="hidden" name="user" value="' . $user_id . '">'
            . '<input type="hidden" name="step" value="' . esc_attr($step) . '">'
            . '<input type="hidden" name="current" value="' . esc_attr($current) . '">'
            . '<input type="hidden" name="_wpnonce" value="' . esc_attr(wp_create_nonce(self::EMAIL_ACTION . '_' . $user_id)) . '">';
    }

    /**
     * The Change email flash for this administrator, when it is about the
     * account being drawn; it is then used up. A flash about someone else is
     * left to expire.
     */
    private static function take_email_flash($actor_id, $user_id) {
        $key = self::EMAIL_FLASH_PREFIX . intval($actor_id);
        $flash = get_transient($key);
        if (!is_array($flash) || !isset($flash['user_id']) || intval($flash['user_id']) !== intval($user_id)) {
            return null;
        }
        delete_transient($key);
        return $flash;
    }

    /** Sentences built by TeamOversight_Email_Change::preview() as escaped HTML: only its links survive. */
    private static function kses_links($html) {
        return wp_kses((string) $html, array('a' => array('href' => true)));
    }

    private static function cut_chars($text, $max) {
        $text = (string) $text;
        return function_exists('mb_substr') ? mb_substr($text, 0, intval($max), 'UTF-8') : substr($text, 0, intval($max));
    }

    public function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die('Insufficient permissions');
        }
        $news_flash = get_transient(self::NEWS_FLASH_PREFIX . get_current_user_id());
        if (is_array($news_flash)) {
            delete_transient(self::NEWS_FLASH_PREFIX . get_current_user_id());
        }

        $term = isset($_GET['s']) ? trim(sanitize_text_field(wp_unslash($_GET['s']))) : '';
        $user_id = isset($_GET['user']) ? intval($_GET['user']) : 0;
        $user = $user_id ? get_user_by('id', $user_id) : null;
        // The Fee timeline card's season: four digits or nothing (then the
        // person's latest 2027+ season).
        $season = (isset($_GET['season']) && is_string($_GET['season']) && preg_match('/^\d{4}$/D', $_GET['season']) === 1) ? $_GET['season'] : '';
        // Change email's outcome (2.0.0): shown once, on this person's page only.
        $email_flash = $user ? self::take_email_flash(get_current_user_id(), $user->ID) : null;

        ?>
        <div class="wrap murvc-lookup">
            <h1>Member Lookup</h1>
            <p class="description" style="max-width: 760px;">
                Search any account on the site — members, casual program participants, lapsed
                accounts, anyone with a login. Emergency contacts, fees, teams and membership
                history for one person, in one place. Searching a name or number also matches
                <strong>emergency contacts</strong>, so an unknown number that rings the club can
                be traced back to whose contact it is. An email also finds an account that used
                it before it was changed.
            </p>

            <?php $this->render_styles(); ?>

            <?php if (is_array($news_flash) && isset($news_flash[0], $news_flash[1])): ?>
                <div class="notice notice-<?php echo esc_attr($news_flash[0] === 'success' ? 'success' : 'error'); ?> is-dismissible"><p><?php echo esc_html((string) $news_flash[1]); ?></p></div>
            <?php endif; ?>

            <form method="get" class="murvc-lookup-search">
                <input type="hidden" name="page" value="club-membership-lookup">
                <input type="search" name="s" value="<?php echo esc_attr($term); ?>"
                       placeholder="Name, email, username, mobile, student ID or emergency contact&hellip;"
                       autofocus autocomplete="off">
                <input type="submit" class="button button-primary" value="Search">
                <?php if ($user): ?>
                    <a class="button" href="<?php echo esc_url(admin_url('admin.php?page=club-membership-lookup' . ($term !== '' ? '&s=' . urlencode($term) : ''))); ?>">&laquo; Back to results</a>
                <?php endif; ?>
            </form>

            <?php
            if ($user) {
                $this->render_profile($user, $season, $email_flash);
            } elseif ($user_id) {
                echo '<div class="notice notice-error"><p>No account with that ID — it may have been deleted.</p></div>';
            } elseif ($term !== '') {
                $this->render_results($term);
            } else {
                echo '<p class="murvc-lookup-empty">Type at least ' . intval(self::MIN_TERM) . ' characters above to find someone.</p>';
            }
            ?>
        </div>
        <?php
    }

    // ------------------------------------------------------------------
    // Search
    // ------------------------------------------------------------------

    /**
     * Accounts matching a term across the users table and the profile
     * fields worth searching — including emergency contacts, so an unknown
     * number that rings the club can be traced back to whose contact it is,
     * and (2.0.0) an email the account had before a change, from
     * TeamOversight_Email_Change::previous_address_matches() (kept in
     * $previous_matches for the labels). Capped at RESULT_LIMIT + 1 so the
     * page can say "narrow this down" without counting the whole table.
     */
    private function search_users($term) {
        global $wpdb;

        $like = '%' . $wpdb->esc_like($term) . '%';
        $meta_clauses = array('m.meta_value LIKE %s');
        $meta_params = array($like);

        // Phone numbers are stored every which way — spaced, +61, and some
        // imports dropped the leading zero — so numeric searches compare
        // digits to digits, with and without that zero.
        foreach ($this->phone_variants($term) as $variant) {
            $meta_clauses[] = self::PHONE_NORMALISE . ' LIKE %s';
            $meta_params[] = '%' . $wpdb->esc_like($variant) . '%';
        }

        $meta_clause = implode(' OR ', $meta_clauses);
        $keys = "'" . implode("', '", self::SEARCH_META) . "'";
        $params = array_merge(array($like, $like, $like), $meta_params, array(self::RESULT_LIMIT + 1));

        // 2.0.0: an address the account used before. A change moves the
        // username (and a display name that was the address) to the new
        // email, so the email change journal is the only place left that
        // knows it; the result is labelled "previous email".
        $this->previous_matches = array();
        if (class_exists('TeamOversight_Email_Change') && method_exists('TeamOversight_Email_Change', 'previous_address_matches')) {
            $this->previous_matches = TeamOversight_Email_Change::previous_address_matches($term, self::RESULT_LIMIT + 1);
        }
        $previous_ids = array_filter(array_map('intval', array_keys($this->previous_matches)));
        $previous_clause = $previous_ids ? ' OR u.ID IN (' . implode(',', $previous_ids) . ')' : '';

        return $wpdb->get_results($wpdb->prepare("
            SELECT u.ID, u.display_name, u.user_email, u.user_login, u.user_registered
            FROM {$wpdb->users} u
            WHERE u.user_email LIKE %s
                OR u.display_name LIKE %s
                OR u.user_login LIKE %s{$previous_clause}
                OR EXISTS (
                    SELECT 1 FROM {$wpdb->usermeta} m
                    WHERE m.user_id = u.ID
                        AND m.meta_key IN ({$keys})
                        AND ({$meta_clause})
                )
            ORDER BY u.display_name
            LIMIT %d
        ", $params));
    }

    /** Strips formatting off a stored number so digits can be compared. */
    const PHONE_NORMALISE = "REPLACE(REPLACE(REPLACE(REPLACE(REPLACE(m.meta_value, ' ', ''), '-', ''), '(', ''), ')', ''), '+', '')";

    /**
     * Digit forms of a search term worth trying against stored numbers:
     * the digits as typed, and the same without a leading zero (so 0411…
     * finds 411… and +61411…). Empty when the term isn't phone-like.
     */
    private function phone_variants($term) {
        $digits = preg_replace('/[^0-9]/', '', $term);
        if (strlen($digits) < 6) {
            return array();
        }

        $variants = array($digits);
        if (strpos($digits, '0') === 0) {
            $variants[] = substr($digits, 1);
        }
        return array_values(array_unique($variants));
    }

    /**
     * For a batch of results, which of their emergency contacts matched the
     * search term — so a hit on someone else's number is labelled as such
     * rather than looking like an unexplained result. One query.
     */
    private function get_emergency_matches($user_ids, $term) {
        global $wpdb;

        $user_ids = array_filter(array_map('intval', (array) $user_ids));
        if (empty($user_ids)) {
            return array();
        }

        $ids = implode(',', $user_ids);
        $keys = "'" . implode("', '", array_merge(array_keys(self::EMERGENCY_META), array_values(self::EMERGENCY_META))) . "'";
        $rows = $wpdb->get_results("
            SELECT user_id, meta_key, meta_value FROM {$wpdb->usermeta}
            WHERE user_id IN ({$ids}) AND meta_key IN ({$keys})
        ");

        $by_user = array();
        foreach ($rows as $row) {
            $by_user[$row->user_id][$row->meta_key] = $row->meta_value;
        }

        $variants = $this->phone_variants($term);
        $matches = array();
        foreach ($by_user as $user_id => $meta) {
            foreach (self::EMERGENCY_META as $name_key => $number_key) {
                $name = isset($meta[$name_key]) ? $meta[$name_key] : '';
                $number = isset($meta[$number_key]) ? $meta[$number_key] : '';
                if ($this->value_matches($name, $term, array()) || $this->value_matches($number, $term, $variants)) {
                    $label = $name !== '' ? $name : 'Unnamed contact';
                    if ($number !== '') {
                        $label .= ' — ' . TeamOversight_Coach_Portal::format_phone($number);
                    }
                    $matches[$user_id][] = $label;
                }
            }
        }
        return $matches;
    }

    /** Same matching rule as the SQL above, applied to one stored value. */
    private function value_matches($value, $term, $phone_variants) {
        if ($value === '' || $term === '') {
            return false;
        }
        if (stripos($value, $term) !== false) {
            return true;
        }

        $value_digits = preg_replace('/[^0-9]/', '', $value);
        if ($value_digits === '') {
            return false;
        }
        foreach ($phone_variants as $variant) {
            if (strpos($value_digits, $variant) !== false) {
                return true;
            }
        }
        return false;
    }

    private function render_results($term) {
        if (strlen($term) < self::MIN_TERM) {
            echo '<p class="murvc-lookup-empty">Search for at least ' . intval(self::MIN_TERM) . ' characters.</p>';
            return;
        }

        $rows = $this->search_users($term);
        $truncated = count($rows) > self::RESULT_LIMIT;
        if ($truncated) {
            $rows = array_slice($rows, 0, self::RESULT_LIMIT);
        }

        if (empty($rows)) {
            echo '<p class="murvc-lookup-empty">No account matches <strong>' . esc_html($term) . '</strong>. Try an email, a surname, or a mobile number.</p>';
            return;
        }

        $tiers = $this->get_active_tiers(wp_list_pluck($rows, 'ID'));
        $tier_labels = TeamOversight_Memberships::get_tiers();
        $emergency = $this->get_emergency_matches(wp_list_pluck($rows, 'ID'), $term);
        ?>
        <p><strong><?php echo count($rows); ?></strong> match<?php echo count($rows) === 1 ? '' : 'es'; ?><?php echo $truncated ? ' (showing the first ' . intval(self::RESULT_LIMIT) . ' — narrow your search)' : ''; ?>.</p>
        <table class="wp-list-table widefat fixed striped">
            <thead>
                <tr>
                    <th style="width: 24%;">Name</th>
                    <th style="width: 26%;">Email</th>
                    <th style="width: 14%;">Mobile</th>
                    <th style="width: 16%;">Membership</th>
                    <th style="width: 12%;">Joined</th>
                    <th style="width: 8%;"></th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($rows as $row):
                    $mobile = get_user_meta($row->ID, 'mobile_number', true);
                    $tier = isset($tiers[$row->ID]) ? $tiers[$row->ID] : '';
                    ?>
                    <tr>
                        <td>
                            <strong><?php echo esc_html($row->display_name); ?></strong>
                            <?php if (!empty($emergency[$row->ID])): ?>
                                <?php foreach ($emergency[$row->ID] as $match): ?>
                                    <div class="murvc-match">emergency contact: <?php echo esc_html($match); ?></div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                            <?php if (!empty($this->previous_matches[$row->ID])): ?>
                                <?php foreach ((array) $this->previous_matches[$row->ID] as $match): ?>
                                    <div class="murvc-match">previous email: <?php echo esc_html($match); ?></div>
                                <?php endforeach; ?>
                            <?php endif; ?>
                        </td>
                        <td><?php echo esc_html($row->user_email); ?></td>
                        <td><?php echo esc_html(TeamOversight_Coach_Portal::format_phone($mobile)); ?></td>
                        <td><?php echo $tier ? esc_html(isset($tier_labels[$tier]) ? $tier_labels[$tier] : $tier) : '<span class="murvc-muted">&mdash;</span>'; ?></td>
                        <td><?php echo esc_html(date('j M Y', strtotime($row->user_registered))); ?></td>
                        <td><a class="button button-small" href="<?php echo esc_url($this->profile_url($row->ID, $term)); ?>">View</a></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    /** user_id => tier for a batch of accounts, in one query. */
    private function get_active_tiers($user_ids) {
        global $wpdb;

        $user_ids = array_filter(array_map('intval', (array) $user_ids));
        if (empty($user_ids)) {
            return array();
        }

        // Active on the site's date (grants are dated in site time; the
        // database clock may be UTC).
        $today = current_time('Y-m-d');
        $placeholders = implode(',', array_fill(0, count($user_ids), '%d'));
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT user_id, tier FROM {$wpdb->prefix}team_memberships
            WHERE user_id IN ({$placeholders})
                AND start_date <= %s AND end_date >= %s
        ", array_merge(array_values($user_ids), array($today, $today))));

        $rank = array(
            TeamOversight_Memberships::TIER_ASSOCIATE => 1,
            TeamOversight_Memberships::TIER_FULL => 2,
            TeamOversight_Memberships::TIER_LIFE => 3,
        );
        $best = array();
        foreach ($rows as $row) {
            $current = isset($best[$row->user_id]) ? $best[$row->user_id] : '';
            $current_rank = isset($rank[$current]) ? $rank[$current] : 0;
            $row_rank = isset($rank[$row->tier]) ? $rank[$row->tier] : 0;
            if ($row_rank >= $current_rank) {
                $best[$row->user_id] = $row->tier;
            }
        }
        return $best;
    }

    /**
     * One person's Member Lookup page. $term: the search to go back to.
     * $season (four digits): open their Fee timeline for that season
     * (&season=YYYY#fee-timeline); anything else is left off.
     */
    public static function profile_url($user_id, $term = '', $season = '') {
        $url = admin_url('admin.php?page=club-membership-lookup&user=' . intval($user_id));
        if ($term !== '') {
            $url .= '&s=' . urlencode($term);
        }
        $season = is_scalar($season) ? (string) $season : '';
        if (preg_match('/^\d{4}$/D', $season) === 1) {
            $url .= '&season=' . $season . '#fee-timeline';
        }
        return $url;
    }

    // ------------------------------------------------------------------
    // One person
    // ------------------------------------------------------------------

    /**
     * $email_flash: Change email's flash for this person (2.0.0), shown as
     * the panel at #email-change above the cards.
     */
    private function render_profile($user, $season = '', $email_flash = null) {
        $meta = get_user_meta($user->ID); // one query for the whole profile
        $email_panel = self::email_panel_html($user, $email_flash);
        $get = function ($key) use ($meta) {
            return isset($meta[$key][0]) ? $meta[$key][0] : '';
        };

        $gender = TeamOversight_Database::get_member_gender($user->ID);

        $tier = $this->get_active_tiers(array($user->ID));
        $tier = isset($tier[$user->ID]) ? $tier[$user->ID] : '';
        $tier_labels = TeamOversight_Memberships::get_tiers();

        $address = array_filter(array($get('street_address'), $get('City'), $get('postal_code'), $get('country')));
        $last_login = $get('_um_last_login');

        ?>
        <div class="murvc-lookup-head">
            <h2><?php echo esc_html($user->display_name); ?></h2>
            <p class="murvc-chips">
                <?php if ($tier): ?>
                    <span class="murvc-chip chip-tier"><?php echo esc_html(isset($tier_labels[$tier]) ? $tier_labels[$tier] : $tier); ?></span>
                <?php else: ?>
                    <span class="murvc-chip chip-none">No current membership</span>
                <?php endif; ?>
                <?php if ($get('account_status') && $get('account_status') !== 'approved'): ?>
                    <span class="murvc-chip chip-warn">Account: <?php echo esc_html($get('account_status')); ?></span>
                <?php endif; ?>
                <?php foreach ($user->roles as $role): ?>
                    <span class="murvc-chip chip-role"><?php echo esc_html($role); ?></span>
                <?php endforeach; ?>
            </p>
            <p class="murvc-lookup-links">
                <a class="button button-small" href="<?php echo esc_url(get_edit_user_link($user->ID)); ?>">WordPress user</a>
                <?php $um_url = $this->um_profile_url($user->ID); ?>
                <?php if ($um_url): ?>
                    <a class="button button-small" href="<?php echo esc_url($um_url); ?>" target="_blank" rel="noopener">Member profile</a>
                <?php endif; ?>
                <a class="button button-small" href="mailto:<?php echo esc_attr($user->user_email); ?>">Email</a>
            </p>
        </div>

        <div class="murvc-cards">

            <?php echo $email_panel; // Change email's panel, built from escaped parts. ?>

            <?php // Emergency contacts first — the reason most people open this page. ?>
            <div class="murvc-card card-emergency">
                <h3>Emergency contacts</h3>
                <?php $contacts = TeamOversight_Coach_Portal::get_emergency_contacts($user->ID); ?>
                <?php if (!empty($contacts)): ?>
                    <?php foreach ($contacts as $contact): ?>
                        <p class="murvc-contact">
                            <strong><?php echo esc_html($contact['name'] ? $contact['name'] : 'Name not recorded'); ?></strong>
                            <?php if ($contact['relationship']): ?><span class="murvc-muted"> (<?php echo esc_html($contact['relationship']); ?>)</span><?php endif; ?>
                            <?php if ($contact['number']): ?>
                                <br><a href="tel:<?php echo esc_attr(TeamOversight_Coach_Portal::phone_tel_href($contact['number'])); ?>"><?php echo esc_html(TeamOversight_Coach_Portal::format_phone($contact['number'])); ?></a>
                            <?php endif; ?>
                        </p>
                    <?php endforeach; ?>
                <?php else: ?>
                    <p class="murvc-muted">Nothing recorded on this profile — worth chasing before they next train or play.</p>
                <?php endif; ?>
            </div>

            <div class="murvc-card">
                <h3>Profile</h3>
                <table class="murvc-kv">
                    <tr class="murvc-email-row"><th>Email</th><td class="murvc-email-cell">
                        <a href="mailto:<?php echo esc_attr($user->user_email); ?>"><?php echo esc_html($user->user_email); ?></a>
                        <?php echo self::email_change_html($user, $email_panel === ''); // Built from escaped parts. ?>
                    </td></tr>
                    <?php echo self::billing_row_html($user); // Built from escaped parts. ?>
                    <tr><th>Mobile</th><td>
                        <?php if ($get('mobile_number')): ?>
                            <a href="tel:<?php echo esc_attr(TeamOversight_Coach_Portal::phone_tel_href($get('mobile_number'))); ?>"><?php echo esc_html(TeamOversight_Coach_Portal::format_phone($get('mobile_number'))); ?></a>
                        <?php else: ?><span class="murvc-muted">&mdash;</span><?php endif; ?>
                    </td></tr>
                    <tr><th>Date of birth</th><td><?php echo esc_html($this->format_dob($get('birth_date'))); ?></td></tr>
                    <tr><th>Gender</th><td><?php echo $gender ? esc_html($gender) : '<span class="murvc-muted">&mdash;</span>'; ?></td></tr>
                    <tr><th>Address</th><td><?php echo !empty($address) ? esc_html(implode(', ', $address)) : '<span class="murvc-muted">&mdash;</span>'; ?></td></tr>
                    <tr><th>MUS category</th><td><?php echo $get('MUSEligibilityCategory') ? esc_html($get('MUSEligibilityCategory')) : '<span class="murvc-muted">&mdash;</span>'; ?></td></tr>
                    <tr><th>Student ID</th><td><?php echo $get('StudentID') ? esc_html($get('StudentID')) : '<span class="murvc-muted">&mdash;</span>'; ?></td></tr>
                    <tr><th>Username</th><td><?php echo esc_html($user->user_login); ?></td></tr>
                    <tr><th>Account created</th><td><?php echo esc_html(date('j M Y', strtotime($user->user_registered))); ?></td></tr>
                    <tr><th>Last login</th><td><?php echo $last_login ? esc_html(date('j M Y', intval($last_login))) : '<span class="murvc-muted">never</span>'; ?></td></tr>
                    <?php echo self::news_row_html($user->ID); // Built from escaped parts. ?>
                    <?php echo self::calendar_row_html($user->ID); // 2.1.0, built from escaped parts. ?>
                </table>
            </div>

            <?php echo self::copies_card_html($user->ID); // Club email copies (2.0.5), built from escaped parts. ?>

            <div class="murvc-card">
                <h3>Membership</h3>
                <?php $this->render_membership($user); ?>
            </div>

            <div class="murvc-card">
                <h3>Teams</h3>
                <?php $this->render_assignments($user); ?>
            </div>

            <div class="murvc-card card-wide">
                <h3>Fees</h3>
                <?php $this->render_fees($user); ?>
            </div>

            <?php $this->render_fee_timeline($user, $season); ?>

            <div class="murvc-card">
                <h3>Trial applications</h3>
                <?php $this->render_trials($user); ?>
            </div>

            <div class="murvc-card">
                <h3>Recent orders</h3>
                <?php $this->render_orders($user); ?>
            </div>

            <div class="murvc-card card-wide">
                <h3>Recent activity</h3>
                <?php $this->render_activity($user); ?>
            </div>

            <?php echo self::email_history_html($user); // Built from escaped parts. ?>

        </div>
        <?php
    }

    private function render_membership($user) {
        global $wpdb;

        $grants = $wpdb->get_results($wpdb->prepare("
            SELECT tier, start_date, end_date, source, note, order_id
            FROM {$wpdb->prefix}team_memberships
            WHERE user_id = %d
            ORDER BY end_date DESC, start_date DESC
            LIMIT 20
        ", $user->ID));

        if (empty($grants)) {
            echo '<p class="murvc-muted">No membership has ever been granted to this account.</p>';
            return;
        }

        $labels = TeamOversight_Memberships::get_tiers();
        $today = current_time('Y-m-d');
        ?>
        <table class="murvc-list">
            <?php foreach ($grants as $grant):
                $current = $grant->start_date <= $today && $grant->end_date >= $today;
                $permanent = $grant->end_date >= '2099-01-01';
                ?>
                <tr class="<?php echo $current ? 'is-current' : ''; ?>">
                    <td><strong><?php echo esc_html(isset($labels[$grant->tier]) ? $labels[$grant->tier] : $grant->tier); ?></strong></td>
                    <td>
                        <?php echo esc_html(date('j M Y', strtotime($grant->start_date))); ?> &rarr;
                        <?php echo $permanent ? 'no expiry' : esc_html(date('j M Y', strtotime($grant->end_date))); ?>
                    </td>
                    <td class="murvc-muted"><?php echo esc_html($grant->source); ?><?php echo $grant->note ? ' — ' . esc_html($grant->note) : ''; ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    private function render_assignments($user) {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT season, team, role, registration_status, is_active
            FROM {$wpdb->prefix}team_assignments
            WHERE user_id = %d OR ((user_id IS NULL OR user_id = 0) AND email = %s)
            ORDER BY season DESC, team
        ", $user->ID, $user->user_email));

        if (empty($rows)) {
            echo '<p class="murvc-muted">Never assigned to a VVL team.</p>';
            return;
        }

        $roles = array(
            'playing_member' => 'Player',
            'training_only' => 'Training only',
            'coach' => 'Coach',
            'assistant_coach' => 'Assistant coach',
            'team_manager' => 'Team manager',
        );
        ?>
        <table class="murvc-list">
            <?php foreach ($rows as $row): ?>
                <tr class="<?php echo $row->is_active ? '' : 'is-inactive'; ?>">
                    <td><strong><?php echo esc_html($row->season); ?></strong></td>
                    <td><?php echo esc_html($row->team); ?></td>
                    <td><?php echo esc_html(isset($roles[$row->role]) ? $roles[$row->role] : $row->role); ?></td>
                    <td class="murvc-muted"><?php echo $row->is_active ? esc_html($row->registration_status) : 'removed'; ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    /**
     * 1.77.0: the person's offers (2027 on), newest first, under the Fees
     * table: team and role, where the offer is up to, and for an accepted or
     * locked-in one the deposit target and what is paid. Prints nothing for
     * a person with no offer (one indexed query).
     */
    private function render_offers($user) {
        if (!class_exists('TeamOversight_Offers') || empty($user->ID)) {
            return;
        }
        $offers = TeamOversight_Offers::for_user(intval($user->ID));
        if (empty($offers)) {
            return;
        }
        $states = TeamOversight_Offers::states();
        $money_offers = array();
        foreach ($offers as $offer) {
            if ($offer->state === TeamOversight_Offers::ACCEPTED || $offer->state === TeamOversight_Offers::LOCKED_IN) {
                $money_offers[] = $offer;
            }
        }
        $paid = $money_offers ? TeamOversight_Offers::paid_toward_deposit_map($money_offers) : array();
        ?>
        <h4 style="margin: 14px 0 6px;">Offers</h4>
        <table class="wp-list-table widefat striped murvc-fees">
            <thead><tr><th>Season</th><th>Team</th><th>State</th><th>Deposit</th><th>Settled</th></tr></thead>
            <tbody>
                <?php foreach ($offers as $offer):
                    $target = TeamOversight_Offers::stored_target_cents($offer);
                    $deposit = '<span class="murvc-muted">&mdash;</span>';
                    if ($offer->state === TeamOversight_Offers::ACCEPTED || $offer->state === TeamOversight_Offers::LOCKED_IN) {
                        $paid_cents = isset($paid[$offer->id]) ? intval($paid[$offer->id]) : 0;
                        $deposit = esc_html('$' . number_format(min($paid_cents, $target) / 100, 2) . ' of $' . number_format($target / 100, 2));
                    } elseif ($offer->deposit_target !== null) {
                        $deposit = esc_html('target $' . number_format($target / 100, 2));
                    }
                    $settled = '<span class="murvc-muted">&mdash;</span>';
                    if (!empty($offer->settlement)) {
                        $settled = esc_html(ucfirst((string) $offer->settlement) . ($offer->settled_amount !== null ? ' $' . number_format($offer->settled_amount, 2) : ''));
                    }
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($offer->season); ?></strong></td>
                        <td><?php echo esc_html($offer->team . ' ' . TeamOversight_Offers::role_name($offer->role)); ?></td>
                        <td><?php echo esc_html(isset($states[$offer->state]) ? $states[$offer->state] : $offer->state); ?></td>
                        <td><?php echo $deposit; ?></td>
                        <td><?php echo $settled; ?></td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
    }

    private function render_fees($user) {
        global $wpdb;

        $invoices = TeamOversight_Payments::get_user_invoices($user);
        if (empty($invoices)) {
            echo '<p class="murvc-muted">No fees have ever been invoiced to this account.</p>';
            $this->render_offers($user);
            return;
        }

        $ids = wp_list_pluck($invoices, 'id');
        $placeholders = implode(',', array_fill(0, count($ids), '%d'));
        $payments = $wpdb->get_results($wpdb->prepare("
            SELECT invoice_id, amount, source, note, created_date
            FROM {$wpdb->prefix}team_invoice_payments
            WHERE invoice_id IN ({$placeholders})
            ORDER BY created_date
        ", array_map('intval', $ids)));

        $by_invoice = array();
        foreach ($payments as $payment) {
            $by_invoice[$payment->invoice_id][] = $payment;
        }
        // Each invoice on its own season's schedule (invoice_schedule():
        // 2026 and earlier the season-long one, 2027+ the player's own).
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);
        ?>
        <table class="wp-list-table widefat striped murvc-fees">
            <thead>
                <tr>
                    <th>Season</th><th>Fee</th><th>Paid</th><th>Outstanding</th><th>Credit</th><th>Due by today</th><th>Overdue</th><th>Payments</th>
                </tr>
            </thead>
            <tbody>
                <?php foreach ($invoices as $invoice):
                    $paid = floatval($invoice->invoice_amount) - floatval($invoice->outstanding_amount);
                    $schedule = TeamOversight_Payments::invoice_schedule($invoice);
                    $overdue = $schedule['overdue'];
                    $rows = isset($by_invoice[$invoice->id]) ? $by_invoice[$invoice->id] : array();
                    $ledger_paid = 0.0;
                    foreach ($rows as $payment) {
                        $ledger_paid += floatval($payment->amount);
                    }
                    $credit = round($ledger_paid - floatval($invoice->invoice_amount), 2);
                    $due_title = '';
                    if ($schedule['engine'] === 'timeline' && $schedule['scheduled'] && !empty($schedule['window_from'])) {
                        $due_title = !empty($schedule['stopped_on']) && current_time('Y-m-d') >= $schedule['stopped_on']
                            ? 'Stopped ' . TeamOversight_Fee_Timeline::format_date($schedule['stopped_on']) . ': everything for the time played is due'
                            : 'Their own schedule: due evenly from ' . TeamOversight_Fee_Timeline::format_date($schedule['window_from']) . ' to ' . TeamOversight_Fee_Timeline::format_date($schedule['window_to']);
                    } elseif ($schedule['scheduled']) {
                        $due_title = 'Season-long schedule (' . $invoice->season . ')';
                    }
                    ?>
                    <tr>
                        <td><strong><?php echo esc_html($invoice->season); ?></strong></td>
                        <td>$<?php echo number_format($invoice->invoice_amount, 2); ?></td>
                        <td>$<?php echo number_format($paid, 2); ?></td>
                        <td><?php echo $invoice->outstanding_amount > 0 ? '<span class="murvc-owing">$' . number_format($invoice->outstanding_amount, 2) . '</span>' : '$0.00'; ?></td>
                        <td><?php echo $credit >= 0.01 ? '$' . number_format($credit, 2) : '<span class="murvc-muted">&mdash;</span>'; ?></td>
                        <td><?php echo empty($schedule['scheduled']) ? '<span class="murvc-muted">&mdash;</span>' : '<span title="' . esc_attr($due_title) . '">$' . number_format($schedule['due_today'], 2) . ' <span class="murvc-muted">(' . intval($schedule['due_pct']) . '%)</span></span>'; ?></td>
                        <td><?php echo $overdue > 0 ? '<span class="murvc-owing">$' . number_format($overdue, 2) . '</span>' : '<span class="murvc-muted">&mdash;</span>'; ?></td>
                        <td>
                            <?php if (empty($rows)): ?>
                                <span class="murvc-muted">none recorded</span>
                            <?php else: ?>
                                <details>
                                    <summary><?php echo count($rows); ?> payment<?php echo count($rows) === 1 ? '' : 's'; ?></summary>
                                    <?php foreach ($rows as $payment): ?>
                                        <div class="murvc-payment">
                                            <?php echo esc_html(date('j M Y', strtotime($payment->created_date))); ?>
                                            &middot; $<?php echo number_format($payment->amount, 2); ?>
                                            &middot; <?php echo esc_html($payment->source); ?>
                                            <?php echo $payment->note ? '<span class="murvc-muted"> — ' . esc_html($payment->note) . '</span>' : ''; ?>
                                        </div>
                                    <?php endforeach; ?>
                                </details>
                            <?php endif; ?>
                        </td>
                    </tr>
                <?php endforeach; ?>
            </tbody>
        </table>
        <?php
        $this->render_offers($user);
    }

    /**
     * The Fee timeline card (1.70.1), card-wide after Fees, anchored at
     * #fee-timeline: the season asked for (?season=), else the person's
     * latest 2027+ season with a team place or an invoice. Someone with
     * nothing on a timeline and no season asked for gets no card; a
     * season before 2027 says timelines start then.
     */
    private function render_fee_timeline($user, $season) {
        if ($season === '') {
            $seasons = TeamOversight_Fee_Timeline::person_seasons($user);
            if (empty($seasons)) {
                return;
            }
            $season = $seasons[0];
        }
        ?>
        <div class="murvc-card card-wide card-timeline" id="fee-timeline">
            <h3>Fee timeline &middot; <?php echo esc_html($season); ?></h3>
            <?php TeamOversight_Fee_Timeline::render_person_card($user, $season); ?>
        </div>
        <?php
    }

    private function render_trials($user) {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT season, trial_number, application_status, assigned_team, created_date
            FROM {$wpdb->prefix}trial_applications
            WHERE user_id = %d OR ((user_id IS NULL OR user_id = 0) AND email = %s)
            ORDER BY season DESC
        ", $user->ID, $user->user_email));

        if (empty($rows)) {
            echo '<p class="murvc-muted">Never applied for VVL trials.</p>';
            return;
        }
        ?>
        <table class="murvc-list">
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td><strong><?php echo esc_html($row->season); ?></strong></td>
                    <td><?php echo $row->trial_number ? '#' . intval($row->trial_number) : ''; ?></td>
                    <td><?php echo esc_html(ucfirst($row->application_status)); ?></td>
                    <td class="murvc-muted"><?php echo esc_html($row->assigned_team); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    private function render_orders($user) {
        if (!function_exists('wc_get_orders')) {
            echo '<p class="murvc-muted">WooCommerce is not active.</p>';
            return;
        }

        $orders = wc_get_orders(array(
            'type' => 'shop_order',
            'customer_id' => $user->ID,
            'limit' => 10,
            'orderby' => 'date',
            'order' => 'DESC',
        ));

        if (empty($orders)) {
            echo '<p class="murvc-muted">No orders placed with this account.</p>';
            return;
        }
        ?>
        <table class="murvc-list">
            <?php foreach ($orders as $order):
                $items = array();
                foreach ($order->get_items() as $item) {
                    $items[] = $item->get_name();
                }
                ?>
                <tr>
                    <td><a href="<?php echo esc_url($order->get_edit_order_url()); ?>">#<?php echo esc_html($order->get_order_number()); ?></a></td>
                    <td><?php echo esc_html($order->get_date_created() ? $order->get_date_created()->date('j M Y') : ''); ?></td>
                    <td>$<?php echo esc_html($order->get_total()); ?></td>
                    <td class="murvc-muted"><?php echo esc_html($order->get_status()); ?> — <?php echo esc_html(implode(', ', $items)); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    private function render_activity($user) {
        global $wpdb;

        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT event_type, message, amount, created_date
            FROM " . TeamOversight_Log::table() . "
            WHERE subject_user_id = %d
            ORDER BY created_date DESC
            LIMIT 15
        ", $user->ID));

        if (empty($rows)) {
            echo '<p class="murvc-muted">Nothing logged against this account yet.</p>';
            return;
        }

        $types = TeamOversight_Log::get_types();
        ?>
        <table class="murvc-list">
            <?php foreach ($rows as $row): ?>
                <tr>
                    <td style="white-space: nowrap;"><?php echo esc_html(date('j M Y', strtotime($row->created_date))); ?></td>
                    <td><?php echo esc_html(isset($types[$row->event_type]) ? $types[$row->event_type] : $row->event_type); ?></td>
                    <td class="murvc-muted"><?php echo esc_html($row->message); ?></td>
                </tr>
            <?php endforeach; ?>
        </table>
        <?php
    }

    // ------------------------------------------------------------------
    // Helpers
    // ------------------------------------------------------------------

    /** UM stores birth dates as YYYY/MM/DD; show the date plus current age. */
    private function format_dob($birth_date) {
        if (!$birth_date) {
            return '—';
        }
        $timestamp = strtotime(str_replace('/', '-', $birth_date));
        if (!$timestamp) {
            return $birth_date;
        }
        $age = date_diff(date_create(date('Y-m-d', $timestamp)), date_create(date('Y-m-d')));
        return date('j M Y', $timestamp) . ' (' . $age->y . ')';
    }

    private function um_profile_url($user_id) {
        if (!function_exists('um_fetch_user') || !function_exists('um_user_profile_url')) {
            return '';
        }
        um_fetch_user($user_id);
        $url = um_user_profile_url();
        if (function_exists('um_reset_user')) {
            um_reset_user();
        }
        return $url;
    }

    private function render_styles() {
        ?>
        <style>
        .murvc-lookup-search { margin: 15px 0 20px; display: flex; gap: 8px; align-items: center; flex-wrap: wrap; }
        .murvc-lookup-search input[type=search] { width: 380px; max-width: 100%; padding: 6px 10px; }
        .murvc-lookup-empty { color: #666; font-style: italic; margin: 25px 0; }
        .murvc-lookup-head { margin: 20px 0 10px; }
        .murvc-lookup-head h2 { margin: 0 0 6px; }
        .murvc-lookup-links { margin: 8px 0 0; }
        .murvc-news-form { display: inline-block; margin: 0 4px; }

        /* Change email (2.0.0): a details element, the check panel and the
           Email history card. Addresses are long, so they may wrap anywhere. */
        .murvc-email-cell { overflow-wrap: anywhere; }
        .murvc-email-change { margin: 6px 0 2px; }
        .murvc-email-change > summary { display: inline-block; list-style: none; cursor: pointer; }
        .murvc-email-change > summary::-webkit-details-marker { display: none; }
        .murvc-email-form { margin: 8px 0 0; padding: 8px 10px; max-width: 420px; box-sizing: border-box; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; }
        .murvc-email-form label { display: block; margin: 0 0 8px; }
        .murvc-email-form input[type=email], .murvc-email-form input[type=text] { display: block; width: 100%; max-width: 100%; box-sizing: border-box; margin-top: 2px; }
        .murvc-email-form .description { display: block; margin: 2px 0 0; font-size: 12px; }
        .murvc-email-form label.murvc-email-tell { display: flex; gap: 6px; align-items: flex-start; }
        .murvc-email-form label.murvc-email-tell input { margin-top: 2px; }
        .murvc-email-actions { display: flex; flex-wrap: wrap; gap: 8px; align-items: center; margin: 10px 0 0; }
        .murvc-email-panel { border-left: 4px solid #2271b1; overflow-wrap: anywhere; }
        .murvc-email-panel.is-refused { border-left-color: #d63638; }
        .murvc-email-panel.is-done { border-left-color: #00a32a; }
        .murvc-email-panel .notice { margin: 0 0 10px; }
        .murvc-email-panel p { max-width: 760px; }
        .murvc-email-fromto { font-size: 14px; margin: 0 0 10px; }
        .murvc-email-lead { margin: 10px 0 4px; font-weight: 600; }
        .murvc-email-list { margin: 0 0 10px 18px; list-style: disc; }
        .murvc-email-history td { vertical-align: top; }
        .murvc-email-history .murvc-email-check p { margin: 0 0 4px; }
        .murvc-chips { margin: 0; }
        .murvc-chip { display: inline-block; padding: 2px 9px; border-radius: 11px; font-size: 12px; margin-right: 5px; background: #eef1f4; color: #333; }
        .murvc-chip.chip-tier { background: #d8f0dd; color: #14611f; font-weight: 600; }
        .murvc-chip.chip-none { background: #f2f2f2; color: #777; }
        .murvc-chip.chip-warn { background: #ffe9cc; color: #8a5000; }
        .murvc-chip.chip-role { background: #e6ecf5; color: #2b4d80; }
        .murvc-cards { display: grid; grid-template-columns: repeat(auto-fit, minmax(min(340px, 100%), 1fr)); gap: 15px; margin-top: 15px; align-items: start; }
        .murvc-card { min-width: 0; }
        .murvc-card { background: #fff; border: 1px solid #ccd0d4; border-radius: 4px; padding: 12px 15px; }
        .murvc-card.card-wide { grid-column: 1 / -1; }
        .murvc-card h3 { margin: 0 0 10px; font-size: 14px; text-transform: uppercase; letter-spacing: .04em; color: #555; }
        .murvc-card.card-emergency { border-left: 4px solid #e07b00; background: #fffaf4; }
        .murvc-contact { margin: 0 0 10px; font-size: 14px; }
        .murvc-contact:last-child { margin-bottom: 0; }
        .murvc-kv { width: 100%; border-collapse: collapse; }
        .murvc-kv th { text-align: left; font-weight: 500; color: #666; padding: 3px 12px 3px 0; width: 38%; vertical-align: top; }
        .murvc-kv td { padding: 3px 0; }
        .murvc-list { width: 100%; border-collapse: collapse; font-size: 13px; }
        .murvc-list td { padding: 4px 10px 4px 0; border-bottom: 1px solid #f0f0f0; vertical-align: top; }
        .murvc-list tr.is-current td { background: #f4fbf5; }
        .murvc-list tr.is-inactive { opacity: .55; }
        .murvc-muted { color: #888; }
        .murvc-match { font-size: 12px; color: #8a5000; background: #fff7ec; border-left: 3px solid #e07b00; padding: 1px 6px; margin-top: 3px; display: inline-block; }
        .murvc-owing { color: #a00; font-weight: 600; }
        .murvc-payment { font-size: 12px; padding: 2px 0 2px 10px; }
        .murvc-fees details summary { cursor: pointer; }

        /* Fee timeline card (1.70.1): server-drawn bars, no library. Every
           width is a percentage or flexible, so it wraps on narrow screens. */
        .murvc-tl { min-width: 0; max-width: 100%; }
        .murvc-tl-intro { margin: 0; }
        .murvc-tl-seasons { margin: 0 0 8px; font-size: 13px; }
        .murvc-tl-notice, .murvc-tl-warn { margin: 0 0 10px !important; }
        .murvc-tl-head { display: flex; flex-wrap: wrap; gap: 6px 28px; margin: 0 0 10px; font-size: 13px; }
        .murvc-tl-head > div { flex: 1 1 220px; min-width: 0; }
        .murvc-tl-head dt { font-weight: 600; color: #555; }
        .murvc-tl-head dd { margin: 0; }
        .murvc-tl-before { font-size: 12px; margin: 0 0 8px; }
        .murvc-tl-sub { margin: 16px 0 8px; font-size: 13px; color: #1d2327; border-bottom: 1px solid #f0f0f1; padding-bottom: 4px; }
        .murvc-tl-bars { margin: 0 0 10px; }
        .murvc-tl-lane { display: flex; flex-wrap: wrap; align-items: center; gap: 2px 12px; margin: 0 0 6px; }
        .murvc-tl-label { flex: 0 1 230px; min-width: 0; font-size: 13px; }
        .murvc-tl-span { display: block; font-size: 12px; color: #646970; }
        .murvc-tl-track { position: relative; flex: 1 1 260px; min-width: 0; height: 24px; background: #f0f0f1; border-radius: 3px; overflow: hidden; }
        .murvc-tl-window { position: absolute; top: 0; bottom: 0; background: rgba(34, 113, 177, .14); border-left: 1px dashed #2271b1; border-right: 1px dashed #2271b1; box-sizing: border-box; }
        .murvc-tl-seg { position: absolute; top: 5px; bottom: 5px; border-radius: 2px; background: #2271b1; }
        .murvc-tl-seg.seg-training { background: #3c8d50; }
        .murvc-tl-seg.seg-staff { background: #7e57b0; }
        .murvc-tl-seg.is-future { background: repeating-linear-gradient(135deg, #2271b1 0, #2271b1 3px, #b9d3ea 3px, #b9d3ea 7px); }
        .murvc-tl-seg.seg-training.is-future { background: repeating-linear-gradient(135deg, #3c8d50 0, #3c8d50 3px, #c3e2cb 3px, #c3e2cb 7px); }
        .murvc-tl-seg.seg-staff.is-future { background: repeating-linear-gradient(135deg, #7e57b0 0, #7e57b0 3px, #dccdee 3px, #dccdee 7px); }
        .murvc-tl-seg.is-unrecorded { opacity: .6; }
        .murvc-tl-stop { position: absolute; top: 1px; bottom: 1px; width: 0; border-left: 3px solid #1d2327; margin-left: -1px; }
        .murvc-tl-today { position: absolute; top: 0; bottom: 0; width: 0; border-left: 2px solid #d63638; margin-left: -1px; }
        .murvc-tl-axis { position: relative; flex: 1 1 260px; min-width: 0; height: 16px; border-top: 1px solid #c3c4c7; }
        .murvc-tl-tick { position: absolute; top: 0; height: 15px; border-left: 1px solid #c3c4c7; padding-left: 3px; font-size: 11px; line-height: 15px; color: #646970; white-space: nowrap; }
        .murvc-tl-legend { margin: 6px 0 0; font-size: 12px; color: #646970; }
        .murvc-tl-key { display: inline-block; width: 14px; height: 10px; vertical-align: middle; margin: 0 2px 0 8px; }
        .murvc-tl-key:first-child { margin-left: 0; }
        .murvc-tl-key.key-window { background: rgba(34, 113, 177, .14); border: 1px dashed #2271b1; box-sizing: border-box; }
        .murvc-tl-key.key-today { width: 0; border-left: 2px solid #d63638; height: 12px; }
        .murvc-tl-key.key-stop { width: 0; border-left: 3px solid #1d2327; height: 12px; }
        .murvc-tl-key.key-future { background: repeating-linear-gradient(135deg, #2271b1 0, #2271b1 3px, #b9d3ea 3px, #b9d3ea 7px); }
        .murvc-tl-badge { display: inline-block; padding: 0 7px; border-radius: 9px; font-size: 11px; font-weight: 600; background: #fcf0e1; color: #8a5000; margin: 2px 4px 0 0; }
        .murvc-tl-badge.badge-warn { background: #fcf9e8; color: #8a6d00; border: 1px solid #dba617; }
        .murvc-tl-place { border-top: 1px solid #f0f0f1; padding: 10px 0 6px; }
        .murvc-tl-place h5 { margin: 0 0 2px; font-size: 13px; }
        .murvc-tl-place-dates { margin: 0 0 8px; font-size: 12px; color: #646970; }
        .murvc-tl-forms { display: flex; flex-wrap: wrap; gap: 8px; }
        .murvc-tl-form { flex: 1 1 260px; min-width: 0; max-width: 100%; box-sizing: border-box; margin: 0; padding: 8px 10px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; }
        .murvc-tl-form label { display: inline-flex; flex-wrap: wrap; align-items: center; gap: 4px; margin: 0 8px 6px 0; max-width: 100%; }
        .murvc-tl-form input[type=date], .murvc-tl-form select { max-width: 100%; }
        .murvc-tl-actions { display: inline-flex; flex-wrap: wrap; gap: 4px; margin: 0 0 4px; }
        .murvc-tl-form .description { margin: 4px 0 0; font-size: 12px; }
        .murvc-tl-form.murvc-tl-remove { background: #fcf3f3; border-color: #f0c5c5; }
        .murvc-tl-form .murvc-tl-danger { color: #b32d2e; border-color: #b32d2e; }
        .murvc-tl-form .murvc-tl-danger:hover, .murvc-tl-form .murvc-tl-danger:focus { color: #8a2424; border-color: #8a2424; }
        .murvc-tl-confirm { font-weight: 600; }
        .murvc-tl-preview-out { margin: 6px 0 0; font-size: 13px; font-weight: 600; color: #1d2327; }
        .murvc-tl-preview-out:empty { display: none; }
        .murvc-tl-preview-out.is-error { color: #b32d2e; }
        .murvc-tl-scroll { max-width: 100%; overflow-x: auto; }
        .murvc-tl-stretches td, .murvc-tl-history td { vertical-align: top; }
        .murvc-tl-money th { width: 26%; }
        .murvc-tl-money .fee-manual { color: #8a5000; }
        /* The coaches' fee pill (the coach portal's own CSS, shared). */
        <?php echo TeamOversight_Payments::standing_pill_css('.murvc-lookup'); ?>
        </style>
        <?php
    }
}
