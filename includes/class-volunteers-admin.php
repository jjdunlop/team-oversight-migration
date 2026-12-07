<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Club Membership -> Happy to help (2.0.2, club decision 7 Dec 2026): the
 * members, and parents of members, who ticked Helping at the club on the
 * sign-up or profile form, with their skills and what they would like to
 * help with. Administrators only (manage_options, as Mailouts and Member
 * Lookup), read only: every rule is TeamOversight_Volunteers'.
 *
 * Filters (GET: role, skill, who) are built from the stored answers; a
 * value that isn't one of them reads as Any. The CSV is admin-post
 * murvc_happy_to_help_csv (nonce murvc_happy_to_help_csv, no-cache headers):
 * member-typed text goes through TeamOversight_Exports::csv_cell(), and a
 * phone column only when it isn't a plain number or starts with +
 * (phone_cell()), so a local number is never changed and nothing typed into
 * a phone box can run as a formula. Rows are written with no escape
 * character (fputcsv()'s fifth argument ''), so a backslash before a quote
 * can't end a cell early and start an unguarded one. Display names are
 * decoded once and escaped once.
 */
class TeamOversight_Volunteers_Admin {

    /** Starts with club-membership: TeamOversight_Table_Sort takes the page's tables. */
    const PAGE_SLUG = 'club-membership-happy-to-help';
    const CSV_ACTION = 'murvc_happy_to_help_csv';
    const CSV_NONCE = 'murvc_happy_to_help_csv';
    /** A formatted phone number that is only a number (digits, spaces, brackets, dots, dashes, a leading +). */
    const PLAIN_PHONE = '/^\+?[0-9(][0-9 ().-]*$/D';
    const CSV_HEADER = array(
        'Name', 'Email', 'Who offered', 'Best number', 'Under 18', 'Member now', 'Parent or guardian', 'Their email',
        'Their number', 'Skills', 'Other skills', 'Would like to help with', 'Other help', 'Since',
    );

    private static $hooks_registered = false;

    /** Added once, from team_oversight_init(). */
    public static function register_hooks() {
        if (self::$hooks_registered) {
            return;
        }
        self::$hooks_registered = true;
        add_action('admin_post_' . self::CSV_ACTION, array(__CLASS__, 'handle_csv'));
        if (is_admin()) {
            // After TeamOversight_Admin::add_admin_menu() (priority 10) has made Club Membership.
            add_action('admin_menu', array(__CLASS__, 'add_menu'), 20);
        }
    }

    public static function add_menu() {
        add_submenu_page('club-membership', 'Happy to help', 'Happy to help', 'manage_options', self::PAGE_SLUG, array(__CLASS__, 'render_page'));
    }

    // ------------------------------------------------------------------
    // Small helpers
    // ------------------------------------------------------------------

    public static function page_url($args = array()) {
        return add_query_arg($args, admin_url('admin.php?page=' . self::PAGE_SLUG));
    }

    /** Who offered, in words (Member, Parent or guardian, Both). */
    private static function who_words($key) {
        $words = TeamOversight_Volunteers::WHO_WORDS;
        return isset($words[$key]) ? $words[$key] : '';
    }

    /**
     * The filters from a request (unslashed): role, skill and who as strings.
     * A role or skill is kept only when it is one of $choices (from
     * TeamOversight_Volunteers::choices()), who only when 'self' or
     * 'parent'; anything else is '' (any).
     */
    public static function filters_from(array $get, array $choices) {
        $read = function ($key) use ($get) {
            return isset($get[$key]) && is_scalar($get[$key]) ? trim((string) $get[$key]) : '';
        };
        $roles = isset($choices['roles']) ? (array) $choices['roles'] : array();
        $skills = isset($choices['skills']) ? (array) $choices['skills'] : array();
        $role = $read('role');
        $skill = $read('skill');
        $who = $read('who');
        return array(
            'role' => in_array($role, $roles, true) ? $role : '',
            'skill' => in_array($skill, $skills, true) ? $skill : '',
            'who' => in_array($who, array('self', 'parent'), true) ? $who : '',
        );
    }

    private static function has_filters(array $filters) {
        return $filters['role'] !== '' || $filters['skill'] !== '' || $filters['who'] !== '';
    }

    /** The CSV link for these filters (values URL-encoded: add_query_arg() doesn't encode). */
    public static function csv_url(array $filters) {
        $args = array('action' => self::CSV_ACTION);
        foreach (array('role', 'skill', 'who') as $key) {
            if (isset($filters[$key]) && is_scalar($filters[$key]) && (string) $filters[$key] !== '') {
                $args[$key] = (string) $filters[$key];
            }
        }
        $args['_wpnonce'] = wp_create_nonce(self::CSV_NONCE);
        return add_query_arg(array_map('rawurlencode', $args), admin_url('admin-post.php'));
    }

    /** Is a formatted phone number only a number? */
    private static function is_plain_phone($formatted) {
        return preg_match(self::PLAIN_PHONE, (string) $formatted) === 1;
    }

    /** A phone number on the screen: formatted and escaped, a tel: link only when it is a plain number. */
    private static function phone_html($raw) {
        $f = TeamOversight_Coach_Portal::format_phone($raw);
        if ($f === '') {
            return '';
        }
        if (self::is_plain_phone($f)) {
            return '<a href="' . esc_url('tel:' . TeamOversight_Coach_Portal::phone_tel_href($raw)) . '">' . esc_html($f) . '</a>';
        }
        return esc_html($f);
    }

    /**
     * A phone number for the CSV: formatted, and through csv_cell() unless it
     * is a plain number that doesn't start with +. A spreadsheet reads a
     * leading + as a formula (+44 7700 900123 is an error, +1-2 is -1), and
     * format_phone() only turns +61 numbers into the local form.
     */
    public static function phone_cell($raw) {
        $f = TeamOversight_Coach_Portal::format_phone($raw);
        return (self::is_plain_phone($f) && $f[0] !== '+') ? $f : TeamOversight_Exports::csv_cell($f);
    }

    private static function since_words($ymd) {
        $date = $ymd !== '' ? DateTime::createFromFormat('!Y-m-d', $ymd, new DateTimeZone('UTC')) : false;
        return $date ? $date->format('j M Y') : '';
    }

    private static function email_html($email) {
        $email = (string) $email;
        if ($email === '') {
            return '';
        }
        return is_email($email) ? '<a href="' . esc_url('mailto:' . $email) . '">' . esc_html($email) . '</a>' : esc_html($email);
    }

    /** A list and its Other text: "A, B" then "Other: ..." on its own line. */
    private static function list_html(array $items, $other) {
        $html = esc_html(implode(', ', $items));
        if ((string) $other !== '') {
            $html .= ($html !== '' ? '<br>' : '') . '<span class="mv-other">Other: ' . esc_html($other) . '</span>';
        }
        return $html;
    }

    // ------------------------------------------------------------------
    // The page
    // ------------------------------------------------------------------

    public static function render_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('You do not have permission to view this page.'), '', array('response' => 403));
        }
        $get = wp_unslash($_GET);
        $all = TeamOversight_Volunteers::rows();
        $choices = TeamOversight_Volunteers::choices($all);
        $filters = self::filters_from(is_array($get) ? $get : array(), $choices);
        $rows = TeamOversight_Volunteers::filter_rows($all, $filters);
        $filtered = self::has_filters($filters);

        echo '<div class="wrap murvc-volunteers-admin">';
        self::styles();
        echo '<h1>Happy to help</h1>';
        echo '<p>Members, and parents of members, who ticked <em>Helping at the club</em> on the sign-up or profile form. Unticking both boxes and saving takes someone off this list and clears their answers; unticking one clears the details that went with it. The answers aren\'t shown on profiles.</p>';

        $self_count = 0;
        foreach ($all as $row) {
            if (!empty($row['self'])) {
                $self_count++;
            }
        }
        if ($self_count > 0 && class_exists('TeamOversight_Mailouts_Admin')) {
            echo '<p>To email the people who offered themselves, use <a href="' . esc_url(TeamOversight_Mailouts_Admin::page_url()) . '">Mailouts</a> and the group <em>Happy to help at the club</em>. Offers made only for a parent or guardian aren\'t in that group.</p>';
        }

        self::render_filters($choices, $filters);
        self::render_count($all, $rows, $filters);
        self::render_table($rows, $filtered, count($all));
        echo '</div>';
    }

    private static function render_filters(array $choices, array $filters) {
        echo '<form method="get" action="' . esc_url(admin_url('admin.php')) . '" class="mv-filters">'
            . '<input type="hidden" name="page" value="' . esc_attr(self::PAGE_SLUG) . '">';
        $select = function ($name, $label, $any, array $options, $current) {
            $html = '<label>' . esc_html($label) . ' <select name="' . esc_attr($name) . '">'
                . '<option value=""' . selected($current, '', false) . '>' . esc_html($any) . '</option>';
            foreach ($options as $value => $words) {
                $html .= '<option value="' . esc_attr($value) . '"' . selected($current, (string) $value, false) . '>' . esc_html($words) . '</option>';
            }
            return $html . '</select></label> ';
        };
        if ($choices['roles']) {
            echo $select('role', 'Would like to help with', 'Any', array_combine($choices['roles'], $choices['roles']), $filters['role']);
        }
        if ($choices['skills']) {
            echo $select('skill', 'Skill', 'Any', array_combine($choices['skills'], $choices['skills']), $filters['skill']);
        }
        echo $select('who', 'Who offered', 'Anyone', array('self' => 'The member (or both)', 'parent' => 'A parent or guardian (or both)'), $filters['who']);
        echo '<button type="submit" class="button">Filter</button>';
        if (self::has_filters($filters)) {
            echo ' <a href="' . esc_url(self::page_url()) . '">Clear</a>';
        }
        echo '</form>';
    }

    private static function render_count(array $all, array $rows, array $filters) {
        $n = count($rows);
        if (!$all && !self::has_filters($filters)) {
            return;
        }
        if (self::has_filters($filters)) {
            $line = 'Showing ' . number_format($n) . ' of ' . number_format(count($all)) . '.';
        } else {
            $counts = array('self' => 0, 'parent' => 0, 'both' => 0);
            foreach ($all as $row) {
                if (isset($counts[$row['who']])) {
                    $counts[$row['who']]++;
                }
            }
            $line = number_format($n) . ' ' . ($n === 1 ? 'person' : 'people') . ' offered: ' . number_format($counts['self']) . ' the member, '
                . number_format($counts['parent']) . ' a parent or guardian, ' . number_format($counts['both']) . ' both.';
        }
        echo '<p class="mv-count">' . esc_html($line);
        if ($n > 0) {
            echo ' <a class="button" href="' . esc_url(self::csv_url($filters)) . '">Download CSV</a>';
        }
        echo '</p>';
    }

    private static function render_table(array $rows, $filtered, $total) {
        if (!$rows) {
            echo '<p>' . esc_html($filtered && $total > 0 ? 'Nobody matches these filters.' : 'Nobody has offered yet.') . '</p>';
            return;
        }
        $lookup = class_exists('TeamOversight_Member_Lookup');
        echo '<table class="widefat striped mv-table"><thead><tr>'
            . '<th>Name</th><th>Email</th><th>Who offered</th><th>Best number</th><th>Under 18</th><th>Member now</th>'
            . '<th>Parent or guardian</th><th>Skills</th><th>Would like to help with</th><th>Since</th>'
            . '</tr></thead><tbody>';
        foreach ($rows as $row) {
            $id = intval($row['user_id']);
            $name = esc_html($row['name']);
            if ($lookup) {
                $name = '<a href="' . esc_url(TeamOversight_Member_Lookup::profile_url($id)) . '">' . $name . '</a>';
            }
            $who = self::who_words($row['who']);
            $phone = self::phone_html($row['phone']);
            if ($phone !== '' && $row['phone_from'] === 'mobile' && !empty($row['self'])) {
                $phone .= ' <span class="mv-note">(mobile)</span>';
            }
            $parent = array();
            if ($row['parent_name'] !== '') {
                $parent[] = esc_html($row['parent_name']);
            }
            if ($row['parent_email'] !== '') {
                $parent[] = self::email_html($row['parent_email']);
            }
            if ($row['parent_phone'] !== '') {
                $parent[] = self::phone_html($row['parent_phone']);
            }
            $since = self::since_words($row['since']);
            echo '<tr>'
                . '<td>' . $name . '</td>'
                . '<td>' . self::email_html($row['email']) . '</td>'
                . '<td>' . esc_html($who) . '</td>'
                . '<td>' . $phone . '</td>'
                . '<td data-sort="' . ($row['under_18'] ? '1' : '0') . '">' . ($row['under_18'] ? 'Under 18' : '') . '</td>'
                . '<td>' . ($row['member'] ? 'Yes' : 'No') . '</td>'
                . '<td>' . implode('<br>', $parent) . '</td>'
                . '<td>' . self::list_html($row['skills'], $row['skills_other']) . '</td>'
                . '<td>' . self::list_html($row['roles'], $row['roles_other']) . '</td>'
                . '<td data-sort="' . esc_attr($row['since']) . '">' . ($since !== '' ? esc_html($since) : '&mdash;') . '</td>'
                . '</tr>';
        }
        echo '</tbody></table>';
    }

    private static function styles() {
        echo '<style>
.murvc-volunteers-admin .mv-filters { margin: 12px 0; }
.murvc-volunteers-admin .mv-filters label { margin-right: 10px; }
.murvc-volunteers-admin .mv-count { margin: 12px 0; }
.murvc-volunteers-admin .mv-note, .murvc-volunteers-admin .mv-other { color: #50575e; }
.murvc-volunteers-admin .mv-note { font-size: 12px; }
.murvc-volunteers-admin .mv-table td { vertical-align: top; }
</style>';
    }

    // ------------------------------------------------------------------
    // The CSV
    // ------------------------------------------------------------------

    /** admin-post murvc_happy_to_help_csv: the list as filtered on the screen. Read-only. */
    public static function handle_csv() {
        $payload = self::csv_payload(wp_unslash($_GET), get_current_user_id());
        if (!$payload['ok']) {
            wp_die(esc_html($payload['message']), '', array('response' => $payload['status']));
        }
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        nocache_headers();
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="' . $payload['filename'] . '"');
        header('X-Content-Type-Options: nosniff');
        echo $payload['csv'];
        exit;
    }

    /**
     * The CSV for a request (unslashed): role, skill, who (as the screen's
     * filters) and _wpnonce. Returns array(ok, status, message, filename, csv).
     */
    public static function csv_payload(array $request, $user_id) {
        $fail = function ($status, $message) {
            return array('ok' => false, 'status' => $status, 'message' => $message, 'filename' => '', 'csv' => '');
        };
        if (intval($user_id) <= 0 || !user_can(intval($user_id), 'manage_options')) {
            return $fail(403, 'Only administrators can download this.');
        }
        $nonce = isset($request['_wpnonce']) && is_string($request['_wpnonce']) ? $request['_wpnonce'] : '';
        if ($nonce === '' || !wp_verify_nonce($nonce, self::CSV_NONCE)) {
            return $fail(403, 'This link has expired. Go back, reload the page and try again.');
        }
        $all = TeamOversight_Volunteers::rows();
        $rows = TeamOversight_Volunteers::filter_rows($all, self::filters_from($request, TeamOversight_Volunteers::choices($all)));

        $cell = array('TeamOversight_Exports', 'csv_cell');
        $out = fopen('php://temp', 'w+');
        fwrite($out, "\xEF\xBB\xBF");
        // No escape character (PHP 7.4+): with PHP's default backslash, a typed \" is written without
        // its quote doubled, so a spreadsheet ends the cell there and reads what follows as new cells.
        fputcsv($out, self::CSV_HEADER, ',', '"', '');
        foreach ($rows as $row) {
            $who = self::who_words($row['who']);
            fputcsv($out, array(
                call_user_func($cell, $row['name']),
                call_user_func($cell, $row['email']),
                $who,
                self::phone_cell($row['phone']),
                $row['under_18'] ? 'Yes' : '',
                $row['member'] ? 'Yes' : 'No',
                call_user_func($cell, $row['parent_name']),
                call_user_func($cell, $row['parent_email']),
                self::phone_cell($row['parent_phone']),
                call_user_func($cell, implode('; ', $row['skills'])),
                call_user_func($cell, $row['skills_other']),
                call_user_func($cell, implode('; ', $row['roles'])),
                call_user_func($cell, $row['roles_other']),
                (string) $row['since'],
            ), ',', '"', '');
        }
        rewind($out);
        $csv = (string) stream_get_contents($out);
        fclose($out);
        return array(
            'ok' => true,
            'status' => 200,
            'message' => '',
            'filename' => 'happy-to-help-' . current_time('Y-m-d') . '.csv',
            'csv' => $csv,
        );
    }
}
