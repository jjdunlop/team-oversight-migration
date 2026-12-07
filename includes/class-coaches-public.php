<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Coaches on the website (1.82.0): the [club_coaches] shortcode, which draws
 * every public coach list from the coach profiles, the card renderer, the
 * style block and the Our coaches filter script. Since 1.83.0 it also
 * draws the home page scroller (mode="scroll"): a slowly looping row of
 * strip cards, moved by CSS alone, with no script. The Coaches editor's card
 * preview builds and draws its card with the same card_from_row() and
 * render_card(), so the preview and the site never differ.
 *
 * The rules, in one place:
 *  - Only published profiles that pass TeamOversight_Coaches::guard_sql()
 *    are read (Query A, once per request), and a card is a whitelist built
 *    by card_from_row(): no consent, age, guardian, account or email field
 *    is ever copied in, so nothing here can print one. A Name only card
 *    carries the name and the roles, nothing else.
 *  - The output never depends on the viewer, writes nothing, sets no nonce
 *    and never asks for the page not to be cached or indexed: the coach
 *    pages are public, kept by the site's page cache (TeamOversight_Coaches
 *    asks it to refresh when coaches change) and indexed. Any problem and
 *    any empty list is '', so a shortcode placed early shows nothing; the
 *    To do panel names the problem. normalise_atts() is the one reading of
 *    the attributes, shared with TeamOversight_Coaches::pages().
 *  - A photo shows only while it is the cleared photo and an image in the
 *    Media Library, else the initials. The attachment caches are primed
 *    once, before any card is built, so a grid costs the same queries
 *    however many photos it shows.
 *  - Every text node goes through esc_html(), every attribute through
 *    esc_attr() and every URL through esc_url(); card ids and filter keys
 *    come from integers and validated keys. The filter script uses
 *    textContent only.
 *  - Team lists are programs (club decision, 2 Nov 2026): a team such as
 *    State League is a program the committee adds, with a strip like any
 *    other. A role's Which team (program_details) is printed in place of
 *    the program's name ("Head coach, State League 2 Women"), and the top
 *    role's word comes from the program (TeamOversight_Coaches::
 *    role_label()). The shortcode takes program and mode only: team,
 *    group, season and mode="line" are refused with a sentence.
 *
 * Contract: design/coach-bios-tech-design.md sections 5.3 to 5.5 and 9.
 */
class TeamOversight_Coaches_Public {

    const SHORTCODE = 'club_coaches';
    /**
     * The shortcode's attributes and their defaults (shortcode_atts()):
     * program and mode, plus team, group and season, which are read only so
     * that normalise_atts() can refuse them (team lists are programs now).
     * Modes: strip, grid and (1.83.0) scroll, the home page scroller.
     */
    const ATTS = array('program' => '', 'team' => '', 'group' => '', 'season' => '', 'mode' => '');
    const MODES = array('strip', 'grid', 'scroll');
    /** A scroller loops (and so carries its aria-hidden copy) only from this many cards: fewer can't fill the row (1.83.0). */
    const SCROLL_LOOP_MIN = 4;
    /** Role => rank in every ordering: the top role (Lead coach or Head coach) first, then Coach, then assistants. */
    const RANKS = array('lead' => 0, 'coach' => 1, 'assistant' => 2);

    /** Request caches; flush_cache() resets them (tests). */
    private static $rows = null;
    private static $data = null;
    private static $programs = null;
    private static $grid_url = null;
    /** What has been printed this request (styles, script): once each. flush_cache() leaves it alone. */
    private static $printed = array();

    /** Add the shortcode on init, once per request (team_oversight_init() calls this). Static and guarded, never from a constructor. */
    public static function register_hooks() {
        static $done = false;
        if ($done) {
            return;
        }
        $done = true;
        if (did_action('init')) {
            self::register_shortcode();
        } else {
            add_action('init', array(__CLASS__, 'register_shortcode'));
        }
    }

    public static function register_shortcode() {
        add_shortcode(self::SHORTCODE, array(__CLASS__, 'render_shortcode'));
    }

    /** Forget everything read this request (tests). The print-once flags are kept. */
    public static function flush_cache() {
        self::$rows = null;
        self::$data = null;
        self::$programs = null;
        self::$grid_url = null;
    }

    // ------------------------------------------------------------------
    // The shortcode
    // ------------------------------------------------------------------

    /**
     * [club_coaches]: a program strip ([club_coaches program="academy"]),
     * the Our coaches grid ([club_coaches], filter buttons included) or
     * (1.83.0) the home page scroller ([club_coaches mode="scroll"]: every
     * shown coach, or one program's with program). Returns
     * the HTML and never echoes; '' for a render inside wp_head (so it can't
     * use up the print-once styles), for any attribute problem (a team,
     * group or season attribute or mode="line" included) and for an empty
     * list. Writes nothing, and nothing in it depends on who is looking.
     */
    public static function render_shortcode($atts = array()) {
        if (doing_action('wp_head')) {
            return '';
        }
        $use = self::normalise_atts(shortcode_atts(self::ATTS, is_array($atts) ? $atts : array(), self::SHORTCODE));
        if (!$use['ok']) {
            return '';
        }
        $data = self::data();
        $cards = array();
        foreach ($data['cards'] as $card) {
            if (self::card_in_use($card, $use)) {
                $cards[] = $card;
            }
        }
        if (empty($cards)) {
            return '';
        }
        $cards = self::sort_cards($cards, array('mode' => $use['mode'], 'program' => $use['program']));
        if ($use['mode'] === 'strip') {
            return self::render_strip($cards, $use);
        }
        return $use['mode'] === 'scroll' ? self::render_scroll($cards, $use) : self::render_grid($cards, $use);
    }

    /**
     * The one reading of a [club_coaches] use: shortcode_atts()' output, or
     * shortcode_parse_atts()' (a missing attribute is '', an unknown one is
     * ignored). Returns array(ok, problem, mode, program). ok is false with
     * one plain sentence in problem (no page title in it; the To do panel
     * adds that) when: it has a team, group or season attribute, or
     * mode="line" (team lists are programs now: each sentence says so and
     * gives the fix); program isn't a key of programs(); mode isn't strip,
     * grid or scroll; a strip names no program. An empty mode is strip with
     * a program, else grid (a grid with a program has no filter buttons). A
     * scroll (1.83.0) takes a program or none (none: every shown coach).
     * Program and mode are read case-insensitively. A failed use still
     * carries what was typed, for the Pages list.
     */
    public static function normalise_atts(array $atts) {
        $read = function ($key) use ($atts) {
            return isset($atts[$key]) && is_scalar($atts[$key]) ? trim((string) $atts[$key]) : '';
        };
        $program = strtolower($read('program'));
        $mode = strtolower($read('mode'));
        $out = array('ok' => false, 'problem' => '', 'mode' => $mode, 'program' => $program);
        $fail = function ($problem) use (&$out) {
            $out['problem'] = $problem;
            return $out;
        };

        // Team lists are programs (2 Nov 2026), so the team-coaching settings are refused, each with its fix.
        $fix = 'use program=KEY from Coach bios → Programs and settings.';
        if ($read('team') !== '') {
            return $fail('There is no team attribute any more: teams are programs, ' . $fix);
        }
        if ($read('group') !== '') {
            return $fail('There is no group attribute any more: teams are programs, ' . $fix);
        }
        if ($read('season') !== '') {
            return $fail('There is no season attribute any more: teams are programs, which always show their current coaches, so take season out.');
        }
        if ($mode === 'line') {
            return $fail('There is no line mode any more: teams are programs, so use a strip or a grid with program=KEY from Coach bios → Programs and settings.');
        }
        $programs = self::programs();
        if ($program !== '' && !isset($programs[$program])) {
            return $fail('There is no program ' . self::quoted($program) . ': copy the code line from Coach bios → Programs and settings.');
        }
        if ($mode === '') {
            $mode = $program !== '' ? 'strip' : 'grid';
            $out['mode'] = $mode;
        }
        if (!in_array($mode, self::MODES, true)) {
            return $fail('Its mode ' . self::quoted($mode) . ' isn\'t strip, grid or scroll.');
        }
        if ($mode === 'strip' && $program === '') {
            return $fail('A strip (mode="strip") needs a program.');
        }
        $out['ok'] = true;
        return $out;
    }

    /** A typed value inside a problem sentence: quoted, at most 40 characters. */
    private static function quoted($value) {
        $value = (string) $value;
        return '"' . (mb_strlen($value, 'UTF-8') > 40 ? mb_substr($value, 0, 40, 'UTF-8') . '…' : $value) . '"';
    }

    /**
     * Does this use list this card? (A normalise_atts() result that is ok,
     * and a card from card_from_row().) A program use (a strip, a grid for
     * one program, a scroll with a program): a role on that program. No
     * program (the grid, or the scroller of every coach): a role on any
     * program. The shortcode selects with this, and so does the editor's
     * Appears on.
     */
    public static function card_in_use(array $card, array $use) {
        if (empty($use['ok'])) {
            return false;
        }
        $programs = isset($card['programs']) && is_array($card['programs']) ? $card['programs'] : array();
        if (isset($use['program']) && $use['program'] !== '') {
            return isset($programs[$use['program']]);
        }
        return !empty($programs);
    }

    // ------------------------------------------------------------------
    // The data: one read per request, never one per card
    // ------------------------------------------------------------------

    /**
     * What every [club_coaches] on the page draws from, read once per
     * request: array(cards => profile id => card (card_from_row())), from
     * Query A (the published, guarded profiles), with the cleared photos
     * primed before any card is built. The editor's preview never reads
     * it: it builds its card from the form.
     */
    public static function data() {
        if (self::$data !== null) {
            return self::$data;
        }
        $cards = array();
        foreach (self::published_rows() as $row) {
            $cards[intval($row->id)] = self::card_from_row($row);
        }
        self::$data = array('cards' => $cards);
        return self::$data;
    }

    /**
     * Query A, once per request: every published profile that passes
     * guard_sql(), with only the columns a card is built from (no account
     * is joined). Consent columns appear in the WHERE clause only and are
     * never selected. Then one _prime_post_caches() over
     * the cleared photos of Full profiles, because building a card asks
     * wp_attachment_is_image() (the post and its file meta); a cleared photo
     * no longer in Media is taken off the row there (photo_cleared_id 0),
     * so no card costs a query of its own.
     */
    private static function published_rows() {
        global $wpdb;
        if (self::$rows !== null) {
            return self::$rows;
        }
        $rows = $wpdb->get_results(
            'SELECT p.id, p.display_mode, p.public_name, p.intro, p.bio, p.accreditation, p.accreditation_other,
                    p.highlights, p.playing_background, p.program_roles, p.program_details, p.photo_id, p.photo_cleared_id
             FROM ' . TeamOversight_Coaches::profiles_table() . " p
             WHERE p.status = 'published' AND " . TeamOversight_Coaches::guard_sql('p') . '
             ORDER BY p.id LIMIT ' . intval(TeamOversight_Coaches::LIST_MAX)
        );
        $rows = is_array($rows) ? $rows : array();
        $photos = array();
        foreach ($rows as $row) {
            $photo = intval($row->photo_id);
            if ($photo > 0 && intval($row->photo_cleared_id) === $photo && (string) $row->display_mode === 'full') {
                $photos[$photo] = $photo;
            }
        }
        if (!empty($photos)) {
            _prime_post_caches(array_values($photos), false, true);
            // A cleared photo deleted in Media (To do's photo_gone) is still missing after the prime, and core
            // never remembers a missing post, so its card would query again. Take it off this request's row:
            // the card shows initials, as it would anyway, from the same reads.
            $cached = wp_cache_get_multiple(array_values($photos), 'posts');
            foreach ($rows as $row) {
                $photo = intval($row->photo_id);
                if (isset($photos[$photo]) && empty($cached[$photo])) {
                    $row->photo_cleared_id = 0;
                }
            }
        }
        self::$rows = $rows;
        return $rows;
    }

    /**
     * The one function that turns a profile row into a card, so the
     * editor's preview and the site never differ. $row carries Query A's
     * columns (a full profile row from get_profile() does too, and the
     * editor's preview passes one built from the form). It checks neither
     * status nor consent: data() passes only published, guarded rows, and
     * the preview deliberately draws a draft. The card is a whitelist:
     *   id, name, display (full | name_only),
     *   intro, bio, chips (2.0.1: the accreditation chips in order, each
     *   array(text, title): the VA level's, then the Other accreditation's,
     *   each only when set; empty when neither is; it replaced 1.81.0's
     *   single chip and chip_title), highlights (a list), background,
     *   photo_id (0 unless it is the cleared photo and an image),
     *   programs (program key => lead | coach | assistant, programs that
     *   exist only), details (program key => Which team, only where the
     *   card has a role on that program).
     * A Name only card keeps only id, name, display and the roles with
     * their teams: its other fields are blank, so no renderer can print
     * them.
     */
    public static function card_from_row($row) {
        $row = (object) $row;
        $roles = TeamOversight_Coaches::program_roles_of($row);
        $full = isset($row->display_mode) && (string) $row->display_mode === 'full';
        $photo = intval(isset($row->photo_id) ? $row->photo_id : 0);
        $cleared = intval(isset($row->photo_cleared_id) ? $row->photo_cleared_id : 0);
        // 2.0.1: the VA level and the Other accreditation are separate chips. A row saved before 2.0.1 with
        // 'other' (no VA level then) shows its Other text alone, exactly as it did.
        $chips = array();
        $acc = isset($row->accreditation) ? (string) $row->accreditation : '';
        if ($acc !== '' && array_key_exists($acc, TeamOversight_Coaches::VA_LEVELS)) {
            $chips[] = array('text' => 'VA ' . TeamOversight_Coaches::VA_LEVELS[$acc], 'title' => 'Volleyball Australia coaching accreditation');
        }
        $other = trim(isset($row->accreditation_other) ? (string) $row->accreditation_other : '');
        if ($other !== '') {
            $chips[] = array('text' => $other, 'title' => 'Coaching accreditation');
        }
        return array(
            'id' => intval(isset($row->id) ? $row->id : 0),
            'name' => trim(isset($row->public_name) ? (string) $row->public_name : ''),
            'display' => $full ? 'full' : 'name_only',
            'intro' => $full ? trim(isset($row->intro) ? (string) $row->intro : '') : '',
            'bio' => $full ? trim(isset($row->bio) ? (string) $row->bio : '') : '',
            'chips' => $full ? $chips : array(),
            'highlights' => $full ? TeamOversight_Coaches::highlights_of($row) : array(),
            'background' => $full ? trim(isset($row->playing_background) ? (string) $row->playing_background : '') : '',
            'photo_id' => ($full && $photo > 0 && $cleared === $photo && wp_attachment_is_image($photo)) ? $photo : 0,
            'programs' => $roles,
            'details' => array_intersect_key(TeamOversight_Coaches::program_details_of($row), $roles),
        );
    }

    /** programs(), read once per request. */
    private static function programs() {
        if (self::$programs === null) {
            self::$programs = TeamOversight_Coaches::programs();
        }
        return self::$programs;
    }

    /**
     * The Our coaches page's address ('' when no page has a grid), read
     * once per request and never stored: with the pages list's transient
     * missing or expired, the render reads the pages for this request only
     * and leaves the refill (and the removal of an expired list) to a
     * request that may write. The editor's live preview reads it the same
     * way.
     */
    private static function grid_url() {
        if (self::$grid_url === null) {
            self::$grid_url = (string) TeamOversight_Coaches::grid_url(false);
        }
        return self::$grid_url;
    }

    // ------------------------------------------------------------------
    // Ordering and role lines (no order field: make someone Lead coach to put them first)
    // ------------------------------------------------------------------

    private static function rank($role) {
        return array_key_exists((string) $role, self::RANKS) ? self::RANKS[(string) $role] : 3;
    }

    /**
     * The cards in display order: with $ctx['program'] (a program strip, or
     * a grid for one program) by their rank on that program, else (the
     * grid) by their best rank across every public role; then by name,
     * compared with accents folded (Élodie among the E's) and naturally
     * (strnatcasecmp), then by profile id. Returns a list.
     */
    public static function sort_cards(array $cards, array $ctx) {
        $program = isset($ctx['program']) && is_string($ctx['program']) ? $ctx['program'] : '';
        $list = array();
        foreach ($cards as $card) {
            $programs = isset($card['programs']) && is_array($card['programs']) ? $card['programs'] : array();
            if ($program !== '' && isset($programs[$program])) {
                $rank = self::rank($programs[$program]);
            } else {
                $rank = 3;
                foreach ($programs as $role) {
                    $rank = min($rank, self::rank($role));
                }
            }
            $list[] = array($rank, remove_accents(isset($card['name']) ? (string) $card['name'] : ''), intval(isset($card['id']) ? $card['id'] : 0), $card);
        }
        usort($list, function ($a, $b) {
            if ($a[0] !== $b[0]) {
                return $a[0] < $b[0] ? -1 : 1;
            }
            $by_name = strnatcasecmp($a[1], $b[1]);
            if ($by_name !== 0) {
                return $by_name;
            }
            return $a[2] === $b[2] ? 0 : ($a[2] < $b[2] ? -1 : 1);
        });
        $out = array();
        foreach ($list as $item) {
            $out[] = $item[3];
        }
        return $out;
    }

    /**
     * A card's roles as parts, each array(text, accent), in programs()
     * order with the $first program's part moved to the front. The text is
     * the role's word (TeamOversight_Coaches::role_label(): the program's
     * top role is Lead coach or Head coach), then the role's Which team
     * when one is set ("Head coach, State League 2 Women"), else the
     * program's name ("Lead coach, Junior Academy"). The program decides
     * the accent either way.
     */
    private static function role_parts(array $card, $first = '') {
        $parts = array();
        $roles = isset($card['programs']) && is_array($card['programs']) ? $card['programs'] : array();
        $details = isset($card['details']) && is_array($card['details']) ? $card['details'] : array();
        foreach (self::programs() as $key => $program) {
            $word = isset($roles[$key]) ? TeamOversight_Coaches::role_label($program, $roles[$key]) : '';
            if ($word === '') {
                continue;
            }
            $detail = isset($details[$key]) && is_scalar($details[$key]) ? trim((string) $details[$key]) : '';
            $parts[$key] = array('text' => $word . ', ' . ($detail !== '' ? $detail : $program['label']), 'accent' => $program['accent']);
        }
        if ($first !== '' && isset($parts[$first])) {
            $parts = array($first => $parts[$first]) + $parts;
        }
        return array_values($parts);
    }

    /** The grid filter keys a card answers to: its program keys. Never 'all', which is the All button. */
    private static function filter_keys(array $card) {
        $keys = array();
        foreach (array_keys(isset($card['programs']) && is_array($card['programs']) ? $card['programs'] : array()) as $key) {
            $key = (string) $key;
            if ($key !== 'all' && preg_match('/^[a-z0-9_]{1,30}$/D', $key) === 1) {
                $keys[$key] = true;
            }
        }
        return array_keys($keys);
    }

    // ------------------------------------------------------------------
    // Rendering
    // ------------------------------------------------------------------

    /** A program strip: the cards in a row that swipes sideways, then Meet all our coaches when there is a grid page. */
    private static function render_strip(array $cards, array $use) {
        $programs = self::programs();
        $key = $use['program'];
        $label = isset($programs[$key]) ? $programs[$key]['label'] : '';
        $items = '';
        foreach (array_values($cards) as $i => $card) {
            $items .= self::render_card($card, array('program' => $key, 'index' => $i), 'strip');
        }
        $html = '<div class="murvc-coaches murvc-coaches--strip">'
            . '<div class="murvc-coach-strip" role="region" aria-label="' . esc_attr(trim($label . ' coaches')) . '" tabindex="0">'
            . '<ul class="murvc-coach-list">' . $items . '</ul></div>';
        $grid = self::grid_url();
        if ($grid !== '') {
            $html .= '<p class="murvc-coach-all"><a href="' . esc_url($grid . '#' . $key) . '">' . esc_html('Meet all our coaches') . '</a></p>';
        }
        return self::styles() . $html . '</div>';
    }

    /**
     * The home page scroller (1.83.0): the cards of a strip (render_card()'s
     * strip card, with the ctx a strip passes: the use's program, which is
     * '' for every coach so each card shows its first role, and the index;
     * plus eager, so the first three photos load at once as the grid's do)
     * in one row, with --murvc-cards set to how many there are. From
     * SCROLL_LOOP_MIN cards it loops (murvc-coaches--loop): the list is
     * followed by an identical aria-hidden copy whose links take no tab stop
     * (tabindex -1, added to the plugin's own escaped copy), so keyboard and
     * screen-reader users meet each coach once, and styles() slides the
     * track left by one list's width, about six seconds a card, then starts
     * again; it pauses while the pointer is on it, and while keyboard focus
     * is in the track it stops and goes back to the start (a paused track
     * could hold a focused link out of sight past the left edge, where the
     * browser can't scroll to it). The wrapper clips (overflow clip, so it is
     * no scroll container and keeps no offset) except while focus is in it,
     * when it may scroll a focused card into view. Focus here means a link that matches :focus-visible, through :has() (1.83.1), so a mouse click or a tap never moves the row out from under the pointer, which broke every link in 1.83.0; a browser without :has() just keeps the row moving under keyboard focus. For anyone whose device
     * asks for reduced motion it stops, drops the copy and becomes a row
     * scrolled by hand. The loop has no gap only while the row is no wider
     * than one list (N x 312px, N x 272px under 600px wide: 1248px for four
     * cards), so it suits a content column, not a full-width layout. Fewer
     * cards are a still row that never moves, with tabindex 0 (as a strip's
     * region has) so it can be scrolled from the keyboard. Then Meet all our
     * coaches, as under a strip. CSS only: no script. '' for no cards.
     */
    private static function render_scroll(array $cards, array $use) {
        $cards = array_values($cards);
        $count = count($cards);
        if ($count === 0) {
            return '';
        }
        $programs = self::programs();
        $key = isset($use['program']) && is_string($use['program']) ? $use['program'] : '';
        $label = ($key !== '' && isset($programs[$key])) ? trim($programs[$key]['label'] . ' coaches') : 'Our coaches';
        $items = '';
        foreach ($cards as $i => $card) {
            $items .= self::render_card($card, array('program' => $key, 'index' => $i, 'eager' => true), 'strip');
        }
        $loop = $count >= self::SCROLL_LOOP_MIN;
        $track = '<ul class="murvc-coach-list">' . $items . '</ul>';
        if ($loop) {
            // The copy fills the row while the first list slides out. Its links take no tab stop, so each coach is one
            // stop; the markup is the plugin's own escaped output, where every typed < is &lt;, so '<a ' is only a link.
            $track .= '<ul class="murvc-coach-list" aria-hidden="true">' . str_replace('<a ', '<a tabindex="-1" ', $items) . '</ul>';
        }
        $html = '<div class="murvc-coaches murvc-coaches--scroll' . ($loop ? ' murvc-coaches--loop' : '') . '" role="region" aria-label="' . esc_attr($label) . '" style="' . esc_attr('--murvc-cards:' . $count) . '"' . ($loop ? '' : ' tabindex="0"') . '>'
            . '<div class="murvc-coach-track">' . $track . '</div>';
        $grid = self::grid_url();
        if ($grid !== '') {
            $html .= '<p class="murvc-coach-all"><a href="' . esc_url($key !== '' ? $grid . '#' . $key : $grid) . '">' . esc_html('Meet all our coaches') . '</a></p>';
        }
        return self::styles() . $html . '</div>';
    }

    /**
     * The grid (Our coaches): the filter bar and the count line (only with
     * no program, and only when a filter button would match a card), then
     * every card with Read more. The filter script follows a grid with no
     * program, once, whether or not it has a bar (1.82.1: it also opens the
     * card a #coach-<id> address names).
     */
    private static function render_grid(array $cards, array $use) {
        $items = '';
        $have = array();
        foreach (array_values($cards) as $i => $card) {
            $items .= self::render_card($card, array('program' => $use['program'], 'index' => $i), 'grid');
            foreach (self::filter_keys($card) as $key) {
                $have[$key] = true;
            }
        }
        $bar = $use['program'] === '' ? self::filter_bar($have) : '';
        $html = '<div class="murvc-coaches murvc-coaches--grid">' . $bar . '<div class="murvc-coach-grid">' . $items . '</div></div>';
        // The script follows every grid with no program, bar or not (1.82.1): that is the page (grid_url()) a
        // strip's #coach-<id> links land on, and the script opens that card's Read more.
        return self::styles() . $html . ($use['program'] === '' ? self::filter_script() : '');
    }

    /**
     * All, then one button per program with its filter on, in their order,
     * leaving out any that would match no card ($have: filter key =>
     * true); '' when only All would be left. The
     * bar stays hidden until the script shows it, so without JavaScript
     * every card shows and nobody sees buttons that do nothing.
     */
    private static function filter_bar(array $have) {
        $buttons = array();
        foreach (self::programs() as $key => $program) {
            if (!empty($program['filter']) && isset($have[$key])) {
                $buttons[$key] = array(intval($program['order']), $key, $program['label']);
            }
        }
        if (empty($buttons)) {
            return '';
        }
        usort($buttons, function ($a, $b) {
            if ($a[0] !== $b[0]) {
                return $a[0] < $b[0] ? -1 : 1;
            }
            return strcmp($a[1], $b[1]);
        });
        $html = '<div class="murvc-coach-filters" role="group" aria-label="Show coaches for" hidden>'
            . '<button type="button" data-filter="all" aria-pressed="true">' . esc_html('All') . '</button>';
        foreach ($buttons as $button) {
            $html .= '<button type="button" data-filter="' . esc_attr($button[1]) . '" aria-pressed="false">' . esc_html($button[2]) . '</button>';
        }
        return $html . '</div><p class="murvc-coach-count" aria-live="polite"></p>';
    }

    /**
     * One card's HTML: $mode 'strip' (an <li>, for a .murvc-coach-list) or
     * 'grid' (an <article id="coach-<id>">, for a .murvc-coach-grid); ''
     * for any other mode. $ctx: program (the strip's or the selected grid's
     * program: its role comes first, and a strip shows only that role;
     * with none, or a card without it, the card's first role is used),
     * index (the card's place in the list: the first three grid photos load
     * at once), eager (optional, 1.83.0: true loads a strip card's photo at
     * once too when its index is under three; the scroller passes it) and
     * grid_url (optional; the Our coaches address the strip card's name and
     * Read more link to, else grid_url()).
     *
     * A strip card is the face, the role, the name (linked to its grid card
     * for a Full profile when there is a grid page), the chips when set, the
     * intro and (1.82.1), when there is a grid page and has_more(), a Read
     * more link to the same grid card; a grid card has every role on its
     * role line and, for a Full profile when has_more(), the Read more
     * details. has_more() decides both, so they never disagree. A Name only
     * card (--min) is the role and the name only. --red when the first role
     * shown is on a red program. The editor's preview calls
     * this with card_from_row()'s card and wraps it as the site does: a
     * strip card inside .murvc-coaches.murvc-coaches--strip >
     * .murvc-coach-strip > ul.murvc-coach-list, a grid card inside
     * .murvc-coaches.murvc-coaches--grid > .murvc-coach-grid, after styles().
     */
    public static function render_card(array $card, array $ctx, $mode) {
        if ($mode !== 'strip' && $mode !== 'grid') {
            return '';
        }
        $grid = $mode === 'grid';
        $id = intval(isset($card['id']) ? $card['id'] : 0);
        $full = isset($card['display']) && $card['display'] === 'full';
        $program = isset($ctx['program']) && is_string($ctx['program']) ? $ctx['program'] : '';
        $index = isset($ctx['index']) ? max(0, intval($ctx['index'])) : 0;
        $eager = $grid || !empty($ctx['eager']);
        $parts = self::role_parts($card, $program);
        if (!$grid) {
            $parts = array_slice($parts, 0, 1);
        }

        $classes = 'murvc-coach-card';
        if (!empty($parts) && $parts[0]['accent'] === 'red') {
            $classes .= ' murvc-coach-card--red';
        }
        if (!$full) {
            $classes .= ' murvc-coach-card--min';
        }

        $body = '';
        if (!empty($parts)) {
            $texts = array();
            foreach ($parts as $part) {
                $texts[] = $part['text'];
            }
            $body .= '<p class="murvc-coach-role">' . esc_html(implode(' · ', $texts)) . '</p>';
        }
        $plain_name = isset($card['name']) ? (string) $card['name'] : '';
        $name = esc_html($plain_name);
        // The strip card's links (a Full profile's name, and Read more) go to its card on the Our coaches page.
        $link = '';
        if (!$grid && $full && $id > 0) {
            $url = array_key_exists('grid_url', $ctx) ? (string) $ctx['grid_url'] : self::grid_url();
            if ($url !== '') {
                $link = $url . '#coach-' . $id;
                $name = '<a href="' . esc_url($link) . '">' . $name . '</a>';
            }
        }
        $body .= '<h3 class="murvc-coach-name">' . $name . '</h3>';
        if ($full) {
            foreach (isset($card['chips']) && is_array($card['chips']) ? $card['chips'] : array() as $chip) {
                $text = is_array($chip) && isset($chip['text']) ? trim((string) $chip['text']) : '';
                if ($text === '') {
                    continue;
                }
                $title = isset($chip['title']) ? (string) $chip['title'] : '';
                $body .= '<p class="murvc-coach-chip"' . ($title !== '' ? ' title="' . esc_attr($title) . '"' : '') . '>' . esc_html($text) . '</p>';
            }
            if (!empty($card['intro'])) {
                $body .= '<p class="murvc-coach-intro">' . esc_html((string) $card['intro']) . '</p>';
            }
            if ($grid) {
                $body .= self::more($card);
            } elseif ($link !== '' && self::has_more($card)) {
                $body .= '<p class="murvc-coach-more"><a href="' . esc_url($link) . '" aria-label="' . esc_attr('Read more about ' . $plain_name) . '">' . esc_html('Read more') . '</a></p>';
            }
        }
        $inner = ($full ? self::face($card, $grid, $index, $eager) : '') . '<div class="murvc-coach-body">' . $body . '</div>';

        if ($grid) {
            return '<article class="' . esc_attr($classes) . '" id="coach-' . $id . '" data-filters="' . esc_attr(implode(' ', self::filter_keys($card))) . '">' . $inner . '</article>';
        }
        return '<li class="' . esc_attr($classes) . '">' . $inner . '</li>';
    }

    /**
     * The photo, only when card_from_row() kept it (the cleared photo, an
     * image), else the initials. alt is empty because the name is printed
     * beside it. wp_get_attachment_image(), never the post-thumbnail
     * functions, so the site's featured-image filters never run on it; its
     * output is not escaped again. $eager: the first three ($index under 3)
     * load at once (the grid, the scroller), every other photo lazily.
     */
    private static function face(array $card, $grid, $index, $eager = false) {
        $photo = intval(isset($card['photo_id']) ? $card['photo_id'] : 0);
        $img = '';
        if ($photo > 0) {
            $img = (string) wp_get_attachment_image($photo, 'medium', false, array(
                'class' => 'murvc-coach-img',
                'alt' => '',
                'loading' => ($eager && $index < 3) ? 'eager' : 'lazy',
                'decoding' => 'async',
                'sizes' => $grid ? '88px' : '64px',
            ));
        }
        if ($img === '') {
            $img = '<span class="murvc-coach-initials" aria-hidden="true">' . esc_html(self::initials(isset($card['name']) ? $card['name'] : '')) . '</span>';
        }
        return '<div class="murvc-coach-face">' . $img . '</div>';
    }

    /**
     * Has this card more to read than a strip shows (1.82.1)? A Full
     * profile with a bio, a highlight or a playing background. The one
     * condition for both the grid card's Read more details (more()) and the
     * strip card's Read more link (render_card()), so the link never leads
     * to a card with nothing to open.
     */
    public static function has_more(array $card) {
        if (!isset($card['display']) || $card['display'] !== 'full') {
            return false;
        }
        $bio = isset($card['bio']) && is_scalar($card['bio']) ? trim((string) $card['bio']) : '';
        $highlights = isset($card['highlights']) && is_array($card['highlights']) ? $card['highlights'] : array();
        return $bio !== '' || !empty($highlights) || !empty($card['background']);
    }

    /** Read more (grid, Full profile): the bio's paragraphs (a blank line starts one), the highlights and the playing background; '' unless has_more(). */
    private static function more(array $card) {
        if (!self::has_more($card)) {
            return '';
        }
        $html = '';
        $bio = str_replace(array("\r\n", "\r"), "\n", isset($card['bio']) ? (string) $card['bio'] : '');
        foreach (preg_split('/\n[ \t]*\n/', $bio) as $para) {
            $para = trim($para);
            if ($para !== '') {
                $html .= '<p>' . nl2br(esc_html($para), false) . '</p>';
            }
        }
        $highlights = isset($card['highlights']) && is_array($card['highlights']) ? $card['highlights'] : array();
        if (!empty($highlights)) {
            $html .= '<ul class="murvc-coach-highlights">';
            foreach ($highlights as $item) {
                $html .= '<li>' . esc_html((string) $item) . '</li>';
            }
            $html .= '</ul>';
        }
        if (!empty($card['background'])) {
            $html .= '<p class="murvc-coach-background">' . esc_html($card['background']) . '</p>';
        }
        return $html === '' ? '' : '<details class="murvc-coach-more"><summary>' . esc_html('Read more') . '</summary>' . $html . '</details>';
    }

    /** "JD" for "Jo Dee Doe": the first letter of the first and last words, upper-cased (a word's first letter or digit, skipping a leading quote or bracket). */
    public static function initials($name) {
        $words = preg_split('/\s+/u', trim((string) $name), -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($words) || empty($words)) {
            return '';
        }
        $picked = count($words) > 1 ? array($words[0], $words[count($words) - 1]) : array($words[0]);
        $out = '';
        foreach ($picked as $word) {
            $out .= preg_match('/[\p{L}\p{N}]/u', $word, $m) === 1 ? $m[0] : mb_substr($word, 0, 1, 'UTF-8');
        }
        return function_exists('mb_strtoupper') ? mb_strtoupper($out, 'UTF-8') : strtoupper($out);
    }

    // ------------------------------------------------------------------
    // Style and script (each printed once per request)
    // ------------------------------------------------------------------

    /**
     * The coach lists' <style> block, returned (never echoed) the first
     * time it is asked for in a request and '' after that; the shortcode
     * asks only from a render that outputs something, and the editor's
     * preview echoes it before its cards. Everything is scoped under
     * .murvc-coaches with no .button (the theme restyles it), using the
     * theme's colour tokens with the site's colours as fallbacks. The
     * [hidden] rules are what let the filter hide a card. A strip shows
     * 2.3 cards across from 600px (the content column is about 840px wide),
     * one compact card with the next cut off on a phone. The scroller
     * (1.83.0, CSS only): cards of a fixed width (300px, 260px under 600px)
     * in a track as wide as its lists, each list ending in the 12px gap, so
     * sliding the track by -50% moves it exactly one list and the loop joins
     * up; --murvc-cards sets the time (6s a card); it pauses on hover, and
     * keyboard focus in the track stops it at the start (so no focused link
     * is held out of sight to the left; :has(a:focus-visible), 1.83.1, so a
     * mouse click never moves the row); the loop wrapper clips, and scrolls
     * only while such focus is in it, so no offset outlives the focus; reduced
     * motion stops it, hides the copy and lets the row be scrolled by hand.
     * A row too short to loop scrolls by hand, from the keyboard too.
     */
    public static function styles() {
        if (!empty(self::$printed['styles'])) {
            return '';
        }
        self::$printed['styles'] = true;
        return '<style>
        .murvc-coaches{--cc-blue:var(--wp--preset--color--accent-2,#1f4e9c);--cc-red:var(--wp--preset--color--accent-1,#c8102e);--cc-navy:var(--wp--preset--color--accent-3,#0f2a52);--cc-muted:var(--wp--preset--color--accent-4,#5b6474);--cc-bg:var(--wp--preset--color--accent-5,#f3f5f8);--cc-border:var(--wp--preset--color--accent-6,#d9dee6);--cc-tint-red:#fbe9ec;--cc-tint-blue:#e8eef8;margin:16px 0}
        .murvc-coaches ul{list-style:none;margin:0;padding:0}
        .murvc-coach-strip{overflow-x:auto;scroll-snap-type:x mandatory;overscroll-behavior-x:contain;padding-bottom:6px}
        .murvc-coach-strip:focus-visible{outline:2px solid var(--cc-blue);outline-offset:2px}
        .murvc-coach-list{display:flex;gap:12px}
        .murvc-coaches--strip .murvc-coach-card{flex:0 0 78%;scroll-snap-align:start}
        @media (min-width:600px){.murvc-coaches--strip .murvc-coach-card{flex-basis:calc((100% - 12px)/2.3)}}
        .murvc-coach-grid{display:grid;gap:16px;grid-template-columns:repeat(auto-fill,minmax(min(19rem,100%),1fr))}
        .murvc-coach-card{display:flex;gap:12px;align-items:flex-start;min-width:0;box-sizing:border-box;background:var(--cc-bg);border-left:5px solid var(--cc-blue);border-radius:8px;padding:14px 16px}
        .murvc-coach-card[hidden]{display:none}
        .murvc-coach-card--red{border-left-color:var(--cc-red)}
        .murvc-coach-card--min{padding:10px 14px}
        .murvc-coach-face{flex:0 0 64px}
        .murvc-coach-body{flex:1 1 auto;min-width:0;overflow-wrap:break-word}
        .murvc-coach-img,.murvc-coach-initials{width:64px;height:64px;border-radius:50%;object-fit:cover;object-position:50% 25%;display:block}
        .murvc-coach-initials{display:flex;align-items:center;justify-content:center;font-weight:700;background:var(--cc-tint-blue);color:var(--cc-blue)}
        .murvc-coach-card--red .murvc-coach-initials{background:var(--cc-tint-red);color:var(--cc-red)}
        .murvc-coach-role{margin:0 0 4px;font-size:13px;font-weight:700;text-transform:uppercase;color:var(--cc-blue)}
        .murvc-coach-card--red .murvc-coach-role{color:var(--cc-red)}
        .murvc-coach-name{margin:0 0 4px;font-size:1.1em;line-height:1.25;color:var(--cc-navy)}
        .murvc-coach-name a{color:inherit;text-decoration:none}
        .murvc-coach-intro{margin:0 0 4px;font-size:14px;color:var(--cc-muted)}
        .murvc-coach-chip{display:inline-block;margin:2px 6px 6px 0;padding:2px 10px;border-radius:12px;font-size:12px;font-weight:600;background:#fff;border:1px solid var(--cc-border);color:var(--cc-navy)}
        .murvc-coaches--grid .murvc-coach-face{flex-basis:88px}
        .murvc-coaches--grid .murvc-coach-img,.murvc-coaches--grid .murvc-coach-initials{width:88px;height:88px}
        .murvc-coach-filters{display:flex;flex-wrap:wrap;gap:8px;margin:0 0 12px}
        .murvc-coach-filters[hidden]{display:none}
        .murvc-coach-filters button{font:inherit;font-size:14px;padding:6px 14px;border-radius:20px;border:2px solid var(--cc-blue);background:#fff;color:var(--cc-blue);cursor:pointer;text-transform:none}
        .murvc-coach-filters button[aria-pressed=true]{background:var(--cc-blue);color:#fff}
        .murvc-coach-more summary{cursor:pointer;color:var(--cc-blue);font-weight:600}
        .murvc-coach-more p{margin:6px 0}
        .murvc-coaches .murvc-coach-highlights{list-style:disc;margin:6px 0;padding-left:1.2em}
        .murvc-coach-background{color:var(--cc-muted)}
        .murvc-coaches p.murvc-coach-more{margin:6px 0 0;font-size:14px}
        .murvc-coach-all a{display:inline-block;padding:8px 16px;border:2px solid var(--cc-blue);border-radius:6px;color:var(--cc-blue);font-weight:700;text-decoration:none}
        .murvc-coaches--scroll{overflow-x:auto;overflow-y:hidden;padding-bottom:6px}
        .murvc-coaches--scroll:focus-visible{outline:2px solid var(--cc-blue);outline-offset:2px}
        .murvc-coaches--loop{overflow:hidden;overflow:clip;padding-bottom:0}
        .murvc-coaches--loop:has(a:focus-visible){overflow:hidden}
        .murvc-coaches--scroll .murvc-coach-track{display:flex;width:max-content}
        .murvc-coaches--scroll .murvc-coach-list{flex:none;padding-right:12px}
        .murvc-coaches--scroll .murvc-coach-card{flex:0 0 300px;width:300px}
        @media (max-width:599px){.murvc-coaches--scroll .murvc-coach-card{flex-basis:260px;width:260px}}
        .murvc-coaches--scroll .murvc-coach-all{position:sticky;left:0}
        @keyframes murvc-coach-scroll{from{transform:translateX(0)}to{transform:translateX(-50%)}}
        .murvc-coaches--loop .murvc-coach-track{animation:murvc-coach-scroll calc(var(--murvc-cards) * 6s) linear infinite}
        .murvc-coaches--loop:hover .murvc-coach-track{animation-play-state:paused}
        .murvc-coaches--loop .murvc-coach-track:has(a:focus-visible){animation:none}
        @media (prefers-reduced-motion:reduce){.murvc-coaches--loop,.murvc-coaches--loop:has(a:focus-visible){overflow-x:auto;overflow-y:hidden;padding-bottom:6px}.murvc-coaches--loop .murvc-coach-track{animation:none}.murvc-coaches--scroll .murvc-coach-list[aria-hidden=true]{display:none}}
        </style>';
    }

    /**
     * The grid's filter script, once per request, after the first grid
     * with no program: it shows the bar (where there is one), filters cards
     * with the hidden attribute and says how many show, and pre-selects a
     * filter named by the address's #key (Meet all our coaches links to
     * #academy). Filters are never query arguments, which would split the
     * page cache. A #coach-12 address (a strip card's name or Read more,
     * 1.82.1), on load and on hashchange, opens that grid card's Read more
     * (its details element's open property), back on All first if a filter
     * hid it, and scrolls the card into view; it is never read as a filter
     * key (the key pattern has no hyphen).
     */
    private static function filter_script() {
        if (!empty(self::$printed['script'])) {
            return '';
        }
        self::$printed['script'] = true;
        return '<script>
        (function () {
            function init() {
                document.querySelectorAll(".murvc-coaches--grid").forEach(function (g) {
                    var bar = g.querySelector(".murvc-coach-filters");
                    if (!bar || bar.getAttribute("data-ready")) { return; }
                    bar.setAttribute("data-ready", "1");
                    bar.hidden = false;
                    var cards = g.querySelectorAll(".murvc-coach-card"), count = g.querySelector(".murvc-coach-count");
                    function pick(k) {
                        var n = 0;
                        bar.querySelectorAll("button[data-filter]").forEach(function (b) { b.setAttribute("aria-pressed", b.getAttribute("data-filter") === k ? "true" : "false"); });
                        cards.forEach(function (c) {
                            var on = k === "all" || (" " + c.getAttribute("data-filters") + " ").indexOf(" " + k + " ") > -1;
                            c.hidden = !on;
                            if (on) { n++; }
                        });
                        if (count) { count.textContent = "Showing " + n + (n === 1 ? " coach" : " coaches"); }
                    }
                    bar.addEventListener("click", function (e) {
                        var b = e.target.closest("button[data-filter]");
                        if (b) { pick(b.getAttribute("data-filter")); }
                    });
                    var h = location.hash.slice(1);
                    if (/^[a-z0-9_]{1,30}$/.test(h) && bar.querySelector("button[data-filter=\"" + h + "\"]")) { pick(h); }
                });
                openCoach();
            }
            function openCoach() {
                var m = /^#coach-(\d+)$/.exec(location.hash);
                if (!m) { return; }
                var card = document.getElementById("coach-" + m[1]);
                if (!card || !card.matches(".murvc-coaches--grid .murvc-coach-card")) { return; }
                if (card.hidden) {
                    var g = card.closest(".murvc-coaches--grid"), all = g ? g.querySelector(".murvc-coach-filters button[data-filter=\"all\"]") : null;
                    if (all) { all.click(); }
                }
                var more = card.querySelector("details.murvc-coach-more");
                if (more) { more.open = true; }
                card.scrollIntoView();
            }
            window.addEventListener("hashchange", openCoach);
            if (document.readyState === "loading") { document.addEventListener("DOMContentLoaded", init); } else { init(); }
        })();
        </script>';
    }
}
