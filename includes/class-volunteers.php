<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Helping at the club (2.0.2, club decision 7 Dec 2026): the rules and the
 * readers behind Club Membership -> Happy to help, and the stamp of when a
 * person's answers last changed.
 *
 * The answers are an optional section of the sign-up form and the profile
 * form. Those fields live in the Ultimate Member forms (a site setting, set
 * up by a script kept with the design documents, outside this repository),
 * and UM writes them to user meta under the volunteer_* keys below. This
 * class reads them, stamps volunteer_updated, clears every key when a save
 * leaves "Happy to help" unticked, drops the details of an option that isn't
 * ticked (drop_withdrawn()), and takes the answers out of UM's own copy of
 * the sign-up form, the user meta submitted (forget_submitted()), after every
 * sign-up and profile save, so the volunteer_* keys are the only copy.
 *
 * The rules (committee members may rename option labels in the form
 * builder, so no label is ever matched exactly):
 *  - listed: volunteer_interest holds at least one value;
 *  - a parent or guardian offered: a value matching /parent/i;
 *  - the member offered: any other value;
 *  - best number: volunteer_phone when the member offered and gave one,
 *    else the profile's mobile_number;
 *  - parent details count only when a parent or guardian offered (UM's
 *    conditional logic only hides a field in the browser: a hidden value is
 *    still posted and saved, so the readers ignore it, and drop_withdrawn()
 *    deletes it after the save);
 *  - under 18: birth_date (YYYY/MM/DD or YYYY-MM-DD) after today less 18
 *    years; no usable date counts as an adult.
 *
 * The stamp is written from Ultimate Member's own hooks, never from user
 * meta observers: inside UM's updating_process window avoid_banned_keys()
 * silently drops a key the form doesn't list, volunteer_updated among them.
 *  - um_user_edit_profile priority 9: a snapshot of the answers, before
 *    UM's own handler (10) writes the form;
 *  - um_user_after_updating_profile priority 5: compare and stamp (it fires
 *    after every write and before UM's redirect; the yearly profile check, a
 *    site snippet, uses the same hook at 10);
 *  - um_registration_set_extra_data priority 20: after UM saved the sign-up
 *    form's fields and its submitted copy, well before its redirect.
 * Not UM's um_before_save_filter_submitted filter for the submitted copy:
 * UM hands that same array to update_profile(), so the answers would never
 * be saved.
 *
 * Nothing here sends mail, logs member data, or touches the UM forms.
 */
class TeamOversight_Volunteers {

    const INTEREST = 'volunteer_interest';
    const STAMP = 'volunteer_updated';
    /** The answers, in form order (the stamp is not an answer). */
    const ANSWER_KEYS = array(
        'volunteer_interest', 'volunteer_phone', 'volunteer_parent_name', 'volunteer_parent_email',
        'volunteer_parent_phone', 'volunteer_skills', 'volunteer_skills_other', 'volunteer_roles', 'volunteer_roles_other',
    );
    /** The UM checkboxes among them (stored as lists). */
    const LIST_KEYS = array('volunteer_interest', 'volunteer_skills', 'volunteer_roles');
    /** Every key this feature keeps on an account: the answers and the stamp. */
    const ALL_KEYS = array(
        'volunteer_interest', 'volunteer_phone', 'volunteer_parent_name', 'volunteer_parent_email',
        'volunteer_parent_phone', 'volunteer_skills', 'volunteer_skills_other', 'volunteer_roles', 'volunteer_roles_other',
        'volunteer_updated',
    );
    /** Who offered, in words (who_key() => words). */
    const WHO_WORDS = array('self' => 'Member', 'parent' => 'Parent or guardian', 'both' => 'Both');

    private static $hooks_registered = false;
    /** user id => answers() snapshot taken before a profile save. */
    private static $before = array();

    // ------------------------------------------------------------------
    // Hooks
    // ------------------------------------------------------------------

    /** Added once, from team_oversight_init(). */
    public static function register_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('um_user_edit_profile', array(__CLASS__, 'before_profile_save'), 9, 2);
        add_action('um_user_after_updating_profile', array(__CLASS__, 'after_profile_save'), 5, 3);
        add_action('um_registration_set_extra_data', array(__CLASS__, 'after_registration'), 20, 3);
    }

    /** um_user_edit_profile, priority 9: the answers before UM writes the form (read only). */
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
            self::$before[$uid] = self::answers($uid);
        }
    }

    /**
     * um_user_after_updating_profile, priority 5: stamp when the answers
     * changed, clear them when unticked, then drop a withdrawn option's
     * details and UM's sign-up copy of the answers.
     */
    public static function after_profile_save($to_update, $user_id = 0, $args = array()) {
        $uid = intval($user_id);
        if ($uid <= 0) {
            return;
        }
        $before = array_key_exists($uid, self::$before) ? self::$before[$uid] : null;
        unset(self::$before[$uid]);
        self::settle($uid, $before);
    }

    /**
     * um_registration_set_extra_data, priority 20: a new account's answers (if
     * any) are new. This runs after UM wrote its sign-up copy (the user meta
     * submitted, from set_registration_details()) and saved the fields, and
     * before its notification emails and redirect.
     */
    public static function after_registration($user_id, $args = array(), $form_data = array()) {
        $uid = intval($user_id);
        if ($uid <= 0) {
            return;
        }
        self::settle($uid, self::empty_answers());
    }

    /** The work after a save: the stamp (or the clear), then the tidy. Never breaks the member's save. */
    private static function settle($uid, $before) {
        try {
            $result = self::stamp_if_changed($uid, $before);
            // After the compare, so dropping a stale detail never moves Since.
            if ($result === 'stamped' || $result === 'unchanged') {
                self::drop_withdrawn($uid);
            }
            self::forget_submitted($uid);
        } catch (\Throwable $e) {
            error_log('Club Manager: Happy to help stamp failed for user #' . $uid . ': ' . $e->getMessage());
        }
    }

    /**
     * Drop the details of an option that isn't ticked (UM saves a field its
     * conditions hide): the parent or guardian's name, email and number when
     * no parent value is ticked, the member's best number when no other value
     * is. Nothing when volunteer_interest is empty (stamp_if_changed() clears
     * everything then). Returns the keys deleted.
     */
    public static function drop_withdrawn($user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return array();
        }
        $interest = self::values(get_user_meta($user_id, self::INTEREST, true));
        if (!$interest) {
            return array();
        }
        $who = self::who($interest);
        $keys = array();
        if (!$who['parent']) {
            $keys = array('volunteer_parent_name', 'volunteer_parent_email', 'volunteer_parent_phone');
        }
        if (!$who['self']) {
            $keys[] = 'volunteer_phone';
        }
        $deleted = array();
        foreach ($keys as $key) {
            if (metadata_exists('user', $user_id, $key)) {
                delete_user_meta($user_id, $key);
                $deleted[] = $key;
            }
        }
        if ($deleted) {
            self::forget_um_cache($user_id);
        }
        return $deleted;
    }

    /**
     * Take the answers out of Ultimate Member's own copy of the sign-up form
     * (the user meta submitted, shown in UM's user review panel and its
     * {submitted_registration} emails), so clearing them clears every copy.
     * The answers themselves stay in the volunteer_* keys. Returns true when
     * it wrote.
     */
    public static function forget_submitted($user_id) {
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return false;
        }
        $submitted = get_user_meta($user_id, 'submitted', true);
        if (!is_array($submitted)) {
            return false;
        }
        $changed = false;
        foreach (self::ANSWER_KEYS as $key) {
            if (array_key_exists($key, $submitted)) {
                unset($submitted[$key]);
                $changed = true;
            }
        }
        if (!$changed) {
            return false;
        }
        // Slashed, because update_user_meta() unslashes: the rest of UM's copy goes back exactly as it was read.
        update_user_meta($user_id, 'submitted', wp_slash($submitted));
        self::forget_um_cache($user_id);
        return true;
    }

    /**
     * Stamp volunteer_updated (the site's date) when the answers differ from
     * $before (null = no snapshot: stamp only when there is no stamp yet), or
     * clear every key when volunteer_interest is empty. Returns 'none'
     * (nothing to do), 'cleared', 'stamped' or 'unchanged'.
     */
    public static function stamp_if_changed($user_id, $before, $today = '') {
        $user_id = intval($user_id);
        if ($user_id <= 0) {
            return 'none';
        }
        $after = self::answers($user_id);
        if (!$after[self::INTEREST]) {
            $any = false;
            foreach (self::ALL_KEYS as $key) {
                if (metadata_exists('user', $user_id, $key)) {
                    $any = true;
                    break;
                }
            }
            if (!$any) {
                return 'none';
            }
            foreach (self::ALL_KEYS as $key) {
                delete_user_meta($user_id, $key);
            }
            self::forget_um_cache($user_id);
            return 'cleared';
        }
        $date = $today !== '' ? (string) $today : current_time('Y-m-d');
        if ($before === null) {
            if (self::text(get_user_meta($user_id, self::STAMP, true)) !== '') {
                return 'unchanged';
            }
            update_user_meta($user_id, self::STAMP, $date);
            self::forget_um_cache($user_id);
            return 'stamped';
        }
        if (wp_json_encode($after) !== wp_json_encode($before)) {
            update_user_meta($user_id, self::STAMP, $date);
            self::forget_um_cache($user_id);
            return 'stamped';
        }
        return 'unchanged';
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
    // Readers
    // ------------------------------------------------------------------

    /**
     * A stored checkbox value as a list of strings: serialized or not, any
     * array keys (UM keeps option indexes such as array(1 => '...')), scalar
     * items only, entities decoded, trimmed, blanks and repeats dropped.
     */
    public static function values($raw) {
        $raw = maybe_unserialize($raw);
        $list = is_array($raw) ? $raw : array($raw);
        $out = array();
        $seen = array();
        foreach ($list as $item) {
            if (!is_scalar($item) || is_bool($item)) {
                continue;
            }
            $v = trim(html_entity_decode((string) $item, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
            if ($v === '' || isset($seen[$v])) {
                continue;
            }
            $seen[$v] = true;
            $out[] = $v;
        }
        return $out;
    }

    /** A stored text value: decoded and trimmed; '' for anything that isn't a string or number. */
    public static function text($raw) {
        if (!is_scalar($raw) || is_bool($raw)) {
            return '';
        }
        return trim(html_entity_decode((string) $raw, ENT_QUOTES | ENT_HTML5, 'UTF-8'));
    }

    /** Is this volunteer_interest value the parent or guardian option? (Labels may be renamed: any value saying "parent".) */
    public static function is_parent_value($value) {
        return preg_match('/parent/i', (string) $value) === 1;
    }

    /** Who offered: self = any value that isn't a parent value, parent = any parent value. */
    public static function who(array $interest) {
        $out = array('self' => false, 'parent' => false);
        foreach ($interest as $value) {
            if (self::is_parent_value($value)) {
                $out['parent'] = true;
            } else {
                $out['self'] = true;
            }
        }
        return $out;
    }

    /** 'both', 'self', 'parent', or '' when nobody offered. */
    public static function who_key(array $who) {
        $self = !empty($who['self']);
        $parent = !empty($who['parent']);
        if ($self && $parent) {
            return 'both';
        }
        return $self ? 'self' : ($parent ? 'parent' : '');
    }

    /** Every answer of an account, lists sorted (so two snapshots compare as text). */
    public static function answers($user_id) {
        $user_id = intval($user_id);
        $out = array();
        foreach (self::ANSWER_KEYS as $key) {
            $raw = $user_id > 0 ? get_user_meta($user_id, $key, true) : '';
            if (in_array($key, self::LIST_KEYS, true)) {
                $list = self::values($raw);
                sort($list, SORT_STRING);
                $out[$key] = $list;
            } else {
                $out[$key] = self::text($raw);
            }
        }
        return $out;
    }

    /** answers() of an account with nothing filled in. */
    public static function empty_answers() {
        $out = array();
        foreach (self::ANSWER_KEYS as $key) {
            $out[$key] = in_array($key, self::LIST_KEYS, true) ? array() : '';
        }
        return $out;
    }

    /**
     * Under 18 on $today ('' = the site's today)? $raw is the profile's
     * birth_date (YYYY/MM/DD or YYYY-MM-DD); a missing or invalid date counts
     * as an adult. 18 on the day itself is not under 18.
     */
    public static function is_under_18($raw, $today = '') {
        $today = $today !== '' ? (string) $today : current_time('Y-m-d');
        $dob = TeamOversight_Profile_Rules::parse_date($raw);
        if ($dob === null) {
            return false;
        }
        // A string compare: on 29 Feb the cutoff reads 29 Feb, which sits between 28 Feb and 1 Mar.
        $cutoff = sprintf('%04d', intval(substr($today, 0, 4)) - 18) . substr($today, 4);
        return $dob > $cutoff;
    }

    /** user id => the stored volunteer_interest values, for every account with at least one (one query). */
    private static function interest_by_user() {
        global $wpdb;
        $rows = $wpdb->get_results($wpdb->prepare(
            "SELECT user_id, meta_value FROM {$wpdb->usermeta} WHERE meta_key = %s AND meta_value NOT IN ('', 'a:0:{}') ORDER BY user_id",
            self::INTEREST
        ));
        $out = array();
        foreach ((array) $rows as $r) {
            $id = intval($r->user_id);
            $values = self::values($r->meta_value);
            if ($id <= 0 || !$values) {
                continue;
            }
            // Duplicate meta rows are possible: keep every value seen.
            $out[$id] = isset($out[$id]) ? array_values(array_unique(array_merge($out[$id], $values))) : $values;
        }
        return $out;
    }

    /** For Mailouts: the accounts where the member themselves offered (any value that isn't the parent option). */
    public static function self_offered_ids() {
        $ids = array();
        foreach (self::interest_by_user() as $id => $values) {
            $who = self::who($values);
            if ($who['self']) {
                $ids[] = intval($id);
            }
        }
        return $ids;
    }

    /**
     * The Happy to help list: one row per existing account with a non-empty
     * volunteer_interest, newest Since first (none last), then by name.
     * Each row: user_id, name (decoded), email, self, parent, who, phone,
     * phone_from (volunteer or mobile), parent_name, parent_email,
     * parent_phone, skills, skills_other, roles, roles_other, under_18,
     * member (holds a membership today), since (Y-m-d or '').
     */
    public static function rows($today = '') {
        global $wpdb;
        $today = $today !== '' ? (string) $today : current_time('Y-m-d');
        $ids = array_keys(self::interest_by_user());
        if (!$ids) {
            return array();
        }
        $exists = array();
        foreach (array_chunk($ids, 1000) as $chunk) {
            foreach ((array) $wpdb->get_col('SELECT ID FROM ' . $wpdb->users . ' WHERE ID IN (' . implode(',', array_map('intval', $chunk)) . ')') as $id) {
                $exists[intval($id)] = true;
            }
        }
        $ids = array_values(array_filter(array_map('intval', $ids), function ($id) use ($exists) {
            return isset($exists[$id]);
        }));
        if (!$ids) {
            return array();
        }
        cache_users($ids);
        update_meta_cache('user', $ids);

        $members = array();
        foreach (array_chunk($ids, 1000) as $chunk) {
            $in = implode(',', array_map('intval', $chunk));
            $found = $wpdb->get_col($wpdb->prepare(
                "SELECT DISTINCT user_id FROM {$wpdb->prefix}team_memberships WHERE user_id IN ($in) AND start_date <= %s AND end_date >= %s",
                $today,
                $today
            ));
            foreach ((array) $found as $id) {
                $members[intval($id)] = true;
            }
        }

        $rows = array();
        foreach ($ids as $id) {
            $user = get_userdata($id);
            if (!$user) {
                continue;
            }
            $interest = self::values(get_user_meta($id, self::INTEREST, true));
            if (!$interest) {
                continue;
            }
            $who = self::who($interest);
            $name = trim(self::text($user->display_name));
            if ($name === '') {
                $name = trim(self::text(get_user_meta($id, 'first_name', true)) . ' ' . self::text(get_user_meta($id, 'last_name', true)));
            }
            if ($name === '') {
                $name = '#' . $id;
            }
            $own_phone = self::text(get_user_meta($id, 'volunteer_phone', true));
            if ($who['self'] && $own_phone !== '') {
                $phone = $own_phone;
                $phone_from = 'volunteer';
            } else {
                $phone = self::text(get_user_meta($id, 'mobile_number', true));
                $phone_from = 'mobile';
            }
            $stamp = TeamOversight_Fee_Timeline::parse_date(self::text(get_user_meta($id, self::STAMP, true)));
            $rows[] = array(
                'user_id' => $id,
                'name' => $name,
                'email' => (string) $user->user_email,
                'self' => $who['self'],
                'parent' => $who['parent'],
                'who' => self::who_key($who),
                'phone' => $phone,
                'phone_from' => $phone_from,
                'parent_name' => $who['parent'] ? self::text(get_user_meta($id, 'volunteer_parent_name', true)) : '',
                'parent_email' => $who['parent'] ? self::text(get_user_meta($id, 'volunteer_parent_email', true)) : '',
                'parent_phone' => $who['parent'] ? self::text(get_user_meta($id, 'volunteer_parent_phone', true)) : '',
                'skills' => self::values(get_user_meta($id, 'volunteer_skills', true)),
                'skills_other' => self::text(get_user_meta($id, 'volunteer_skills_other', true)),
                'roles' => self::values(get_user_meta($id, 'volunteer_roles', true)),
                'roles_other' => self::text(get_user_meta($id, 'volunteer_roles_other', true)),
                'under_18' => self::is_under_18(get_user_meta($id, 'birth_date', true), $today),
                'member' => isset($members[$id]),
                'since' => $stamp !== null ? $stamp : '',
            );
        }
        usort($rows, function ($a, $b) {
            if ($a['since'] !== $b['since']) {
                if ($a['since'] === '') {
                    return 1;
                }
                if ($b['since'] === '') {
                    return -1;
                }
                return strcmp($b['since'], $a['since']);
            }
            $c = strcasecmp($a['name'], $b['name']);
            return $c !== 0 ? $c : $a['user_id'] - $b['user_id'];
        });
        return $rows;
    }

    /** The filter choices, built from what is stored (never a fixed list): roles and skills, natural order. */
    public static function choices(array $rows) {
        $out = array('roles' => array(), 'skills' => array());
        foreach (array('roles', 'skills') as $key) {
            $seen = array();
            foreach ($rows as $row) {
                foreach ((array) (isset($row[$key]) ? $row[$key] : array()) as $value) {
                    $seen[(string) $value] = true;
                }
            }
            $list = array_map('strval', array_keys($seen));
            natcasesort($list);
            $out[$key] = array_values($list);
        }
        return $out;
    }

    /**
     * The rows that pass the filters. $f: role, skill (exact values in the
     * row's lists) and who ('self': the member offered, alone or both;
     * 'parent': a parent or guardian offered, alone or both); '' = any.
     */
    public static function filter_rows(array $rows, array $f) {
        $role = isset($f['role']) && is_scalar($f['role']) ? (string) $f['role'] : '';
        $skill = isset($f['skill']) && is_scalar($f['skill']) ? (string) $f['skill'] : '';
        $who = isset($f['who']) && is_scalar($f['who']) ? (string) $f['who'] : '';
        return array_values(array_filter($rows, function ($row) use ($role, $skill, $who) {
            if ($role !== '' && !in_array($role, (array) $row['roles'], true)) {
                return false;
            }
            if ($skill !== '' && !in_array($skill, (array) $row['skills'], true)) {
                return false;
            }
            if ($who === 'self' && empty($row['self'])) {
                return false;
            }
            if ($who === 'parent' && empty($row['parent'])) {
                return false;
            }
            return true;
        }));
    }
}
