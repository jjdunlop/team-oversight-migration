<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Coaches on the website (1.82.0): the [club_coaches] shortcode, which draws
 * every public coach list from the coach profiles, the card renderer, the
 * style block and the Our coaches filter script. Since 1.83.0 it also
 * draws the home page scroller (mode="scroll"): a slowly looping row of
 * strip cards, moved by CSS alone, with no script. Since 2.0.3 (club request,
 * 7 Dec 2026) the Our coaches grid is a wall of portrait tiles, wider than the
 * content column on a page with no sidebar, and its script opens a coach in a
 * sheet (a native dialog) with Previous and Next. The Coaches editor's card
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
    /**
     * A grid tile photo's sizes value (2.0.3): the tile's width at each
     * screen width, for the wall's 2, 3 and 4 columns (4 only on a page
     * with no sidebar). No image size is added: 2x phones take the 600px
     * file, as WordPress has none between 300 and 600. The numbers mirror
     * grid_css()'s --cw-wall (at most 1216px), its --cw-gap steps and the
     * theme's 840px content column: change one and work these out again.
     */
    const GRID_SIZES = '(min-width: 1297px) 290px, (min-width: 960px) calc(25vw - 35px), (min-width: 904px) 270px, (min-width: 700px) calc(33.33vw - 32px), (min-width: 480px) calc(50vw - 38px), calc(50vw - 30px)';
    /** The grid's first tiles whose photos load at once (2.0.3: a row of four). */
    const GRID_EAGER = 4;
    /** The arrow after Read more on a grid tile (2.0.3). */
    const ARROW = '<svg aria-hidden="true" focusable="false" width="16" height="16" viewBox="0 0 16 16"><path d="M2.5 8h10M8.5 3.5 13 8l-4.5 4.5" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"/></svg>';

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
     * grid and the scroller of every coach) by their best rank across every
     * public role, then (2.0.6, club request 8 Dec 2026) by where the
     * program of that best role sits in programs() (Programs and settings'
     * Order; with the best rank on two programs, the earlier one; a role on
     * a program programs() no longer lists after every listed one), so the
     * State League head coaches come before the Youth State League ones;
     * then by name, compared with accents folded (Élodie among the E's) and
     * naturally (strnatcasecmp), then by profile id. Returns a list.
     */
    public static function sort_cards(array $cards, array $ctx) {
        $program = isset($ctx['program']) && is_string($ctx['program']) ? $ctx['program'] : '';
        $position = array_flip(array_keys(self::programs()));
        $list = array();
        foreach ($cards as $card) {
            $programs = isset($card['programs']) && is_array($card['programs']) ? $card['programs'] : array();
            if ($program !== '' && isset($programs[$program])) {
                $rank = self::rank($programs[$program]);
                $place = 0;
            } else {
                $rank = 3;
                $place = PHP_INT_MAX;
                foreach ($programs as $key => $role) {
                    $role_rank = self::rank($role);
                    $at = isset($position[$key]) ? $position[$key] : PHP_INT_MAX;
                    if ($role_rank < $rank || ($role_rank === $rank && $at < $place)) {
                        $rank = $role_rank;
                        $place = $at;
                    }
                }
            }
            $list[] = array($rank, $place, remove_accents(isset($card['name']) ? (string) $card['name'] : ''), intval(isset($card['id']) ? $card['id'] : 0), $card);
        }
        usort($list, function ($a, $b) {
            if ($a[0] !== $b[0]) {
                return $a[0] < $b[0] ? -1 : 1;
            }
            if ($a[1] !== $b[1]) {
                return $a[1] < $b[1] ? -1 : 1;
            }
            $by_name = strnatcasecmp($a[2], $b[2]);
            if ($by_name !== 0) {
                return $by_name;
            }
            return $a[3] === $b[3] ? 0 : ($a[3] < $b[3] ? -1 : 1);
        });
        $out = array();
        foreach ($list as $item) {
            $out[] = $item[4];
        }
        return $out;
    }

    /**
     * A card's roles as parts, in programs() order with the $first
     * program's part moved to the front. Each part is array(text, accent,
     * key, word, team, rank). The text is the role's word
     * (TeamOversight_Coaches::role_label(): the program's top role is Lead
     * coach or Head coach), then the role's Which team when one is set
     * ("Head coach, State League 2 Women"), else the program's name ("Lead
     * coach, Junior Academy"). The program decides the accent either way.
     * 2.0.3 added the rest for the grid tile, which prints the word and the
     * team apart: key (the program's), word, team (the Which team, else the
     * program's name) and rank (RANKS: 0 top role, 1 coach, 2 assistant).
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
            $team = $detail !== '' ? $detail : $program['label'];
            $parts[$key] = array(
                'text' => $word . ', ' . $team,
                'accent' => $program['accent'],
                'key' => (string) $key,
                'word' => $word,
                'team' => $team,
                'rank' => self::rank($roles[$key]),
            );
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
     * plus eager, so the first three photos load at once; a grid loads its
     * first GRID_EAGER, four)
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
     * The grid (Our coaches), since 2.0.3 a wall of portrait tiles:
     * <div class="murvc-coaches murvc-coaches--grid murvc-coaches--wide">,
     * then, with no program, the bar (div.murvc-cw-bar: filter_bar()'s
     * tools when a filter button would match a card, and the count line
     * p.murvc-cw-count, "10 coaches", which the script rewrites for a
     * filter), then the Full profiles' tiles in ul.murvc-cw-grid and the
     * Name only profiles' slim rows in ul.murvc-cw-names (each list only
     * when it has one), each card an li from render_card(). The index of a
     * tile counts tiles only, so the first GRID_EAGER photos load at once.
     * --wide lets styles() widen the wall past the content column, to four
     * across, on a page with no sidebar (body.no-sidebar). The script
     * follows every grid, once (2.0.3: the sheet is how a tile opens, so a
     * grid with a program gets it too; with no script a tile's Read more
     * opens in place).
     */
    private static function render_grid(array $cards, array $use) {
        $tiles = '';
        $rows = '';
        $have = array();
        $index = 0;
        foreach (array_values($cards) as $card) {
            if (isset($card['display']) && $card['display'] === 'full') {
                $tiles .= self::render_card($card, array('program' => $use['program'], 'index' => $index), 'grid');
                $index++;
            } else {
                $rows .= self::render_card($card, array('program' => $use['program'], 'index' => 0), 'grid');
            }
            foreach (self::filter_keys($card) as $key) {
                $have[$key] = true;
            }
        }
        $bar = '';
        if ($use['program'] === '') {
            $count = count($cards);
            $bar = '<div class="murvc-cw-bar">' . self::filter_bar($have)
                . '<p class="murvc-cw-count" aria-live="polite">' . esc_html($count . ($count === 1 ? ' coach' : ' coaches')) . '</p></div>';
        }
        $html = '<div class="murvc-coaches murvc-coaches--grid murvc-coaches--wide">' . $bar
            . ($tiles !== '' ? '<ul class="murvc-cw-grid" role="list">' . $tiles . '</ul>' : '')
            . ($rows !== '' ? '<ul class="murvc-cw-names" role="list">' . $rows . '</ul>' : '')
            . '</div>';
        return self::styles(true) . $html . self::filter_script();
    }

    /**
     * The grid's tools (2.0.3): All, then one button per program with its
     * filter on, in their order, leaving out any that would match no card
     * ($have: filter key => true), each after a dot in the program's colour
     * (div.murvc-cw-filters, role group, labelled Show coaches for); then
     * the same choice as a select (label.murvc-cw-pick: Show coaches for,
     * All programs, each program), which styles() shows in place of the
     * buttons under 700px. '' when only All would be left. The tools
     * (div.murvc-cw-tools) stay hidden until the script shows them, so
     * without JavaScript every coach shows and nobody sees controls that do
     * nothing.
     */
    private static function filter_bar(array $have) {
        $buttons = array();
        foreach (self::programs() as $key => $program) {
            if (!empty($program['filter']) && isset($have[$key])) {
                $buttons[$key] = array(intval($program['order']), $key, $program['label'], $program['accent']);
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
        $html = '<div class="murvc-cw-tools" hidden><div class="murvc-cw-filters" role="group" aria-label="' . esc_attr('Show coaches for') . '">'
            . '<button type="button" data-filter="all" aria-pressed="true">' . esc_html('All') . '</button>';
        $options = '<option value="all">' . esc_html('All programs') . '</option>';
        foreach ($buttons as $button) {
            $dot = 'murvc-cw-dot' . ($button[3] === 'red' ? ' murvc-cw-dot--red' : '');
            $html .= '<button type="button" data-filter="' . esc_attr($button[1]) . '" aria-pressed="false"><span class="' . esc_attr($dot) . '" aria-hidden="true"></span>' . esc_html($button[2]) . '</button>';
            $options .= '<option value="' . esc_attr($button[1]) . '">' . esc_html($button[2]) . '</option>';
        }
        return $html . '</div><label class="murvc-cw-pick"><span class="murvc-cw-pick-label">' . esc_html('Show coaches for') . '</span>'
            . '<select autocomplete="off">' . $options . '</select></label></div>';
    }

    /**
     * One card's HTML: $mode 'strip' (an <li>, for a .murvc-coach-list) or
     * 'grid' (2.0.3: an <li class="murvc-cw-item">, for ul.murvc-cw-grid or
     * ul.murvc-cw-names; grid_item() draws it); '' for any other mode.
     * $ctx: program (the strip's or the selected grid's program: its role
     * comes first, and a strip shows only that role; with none, or a card
     * without it, the card's first role is used), index (the card's place
     * in the list: the first three strip photos load at once where eager is
     * set, the first GRID_EAGER grid tile photos always), eager (optional,
     * 1.83.0: true loads a strip card's photo at once too when its index is
     * under three; the scroller passes it) and grid_url (optional; the Our
     * coaches address the strip card's name and Read more link to, else
     * grid_url()).
     *
     * A strip card is the face, the role, the name (linked to its grid card
     * for a Full profile when there is a grid page), the chips when set, the
     * intro and (1.82.1), when there is a grid page and has_more(), a Read
     * more link to the same grid card; a grid tile has every role and, for a
     * Full profile when has_more(), Read more. has_more() decides both, so
     * they never disagree. A Name only strip card (--min) is the role and
     * the name only. --red when the first role shown is on a red program.
     * The editor's preview calls this with card_from_row()'s card and wraps
     * it as the site does: a strip card inside
     * .murvc-coaches.murvc-coaches--strip > .murvc-coach-strip >
     * ul.murvc-coach-list, a grid card (2.0.3) inside
     * .murvc-coaches.murvc-coaches--grid > ul.murvc-cw-grid, with
     * --cw-cols:3 and no --wide, after styles().
     */
    public static function render_card(array $card, array $ctx, $mode) {
        if ($mode !== 'strip' && $mode !== 'grid') {
            return '';
        }
        if ($mode === 'grid') {
            return self::grid_item($card, $ctx);
        }
        $id = intval(isset($card['id']) ? $card['id'] : 0);
        $full = isset($card['display']) && $card['display'] === 'full';
        $program = isset($ctx['program']) && is_string($ctx['program']) ? $ctx['program'] : '';
        $index = isset($ctx['index']) ? max(0, intval($ctx['index'])) : 0;
        $eager = !empty($ctx['eager']);
        $parts = array_slice(self::role_parts($card, $program), 0, 1);

        $classes = 'murvc-coach-card';
        if (!empty($parts) && $parts[0]['accent'] === 'red') {
            $classes .= ' murvc-coach-card--red';
        }
        if (!$full) {
            $classes .= ' murvc-coach-card--min';
        }

        $body = '';
        if (!empty($parts)) {
            $body .= '<p class="murvc-coach-role">' . esc_html($parts[0]['text']) . '</p>';
        }
        $plain_name = isset($card['name']) ? (string) $card['name'] : '';
        $name = esc_html($plain_name);
        // The strip card's links (a Full profile's name, and Read more) go to its card on the Our coaches page.
        $link = '';
        if ($full && $id > 0) {
            $url = array_key_exists('grid_url', $ctx) ? (string) $ctx['grid_url'] : self::grid_url();
            if ($url !== '') {
                $link = $url . '#coach-' . $id;
                $name = '<a href="' . esc_url($link) . '">' . $name . '</a>';
            }
        }
        $body .= '<h3 class="murvc-coach-name">' . $name . '</h3>';
        if ($full) {
            foreach (self::chip_list($card) as $chip) {
                $body .= '<p class="murvc-coach-chip"' . ($chip['title'] !== '' ? ' title="' . esc_attr($chip['title']) . '"' : '') . '>' . esc_html($chip['text']) . '</p>';
            }
            if (!empty($card['intro'])) {
                $body .= '<p class="murvc-coach-intro">' . esc_html((string) $card['intro']) . '</p>';
            }
            if ($link !== '' && self::has_more($card)) {
                $body .= '<p class="murvc-coach-more"><a href="' . esc_url($link) . '" aria-label="' . esc_attr('Read more about ' . $plain_name) . '">' . esc_html('Read more') . '</a></p>';
            }
        }
        $inner = ($full ? self::face($card, false, $index, $eager) : '') . '<div class="murvc-coach-body">' . $body . '</div>';
        return '<li class="' . esc_attr($classes) . '">' . $inner . '</li>';
    }

    /**
     * A grid card (2.0.3), as the Our coaches wall draws it. Both kinds are
     * <li class="murvc-cw-item" data-filters="KEYS"> (filter_keys(),
     * space-separated; the script hides the li) holding an
     * <article id="coach-<id>">, with murvc-cw-red when the first role
     * shown is on a red program.
     *
     * A Full profile is a tile, article.murvc-cw-tile (plus
     * murvc-cw-tile--more when has_more()): div.murvc-cw-photo (face()),
     * then div.murvc-cw-body with h2.murvc-cw-name, div.murvc-cw-roles
     * (every role, role_html(), the ctx program's first), the chips
     * (ul.murvc-cw-chips, an li each with its title), the intro
     * (p.murvc-cw-intro) and, when has_more(), a hidden
     * button.murvc-cw-open (Read more, with about NAME for screen readers;
     * the script shows it and opens the sheet from it) and more()'s
     * details.murvc-cw-more (it opens in place without the script). A Name
     * only profile is a slim row, article.murvc-cw-row: the h2 and the
     * roles only.
     */
    private static function grid_item(array $card, array $ctx) {
        $id = intval(isset($card['id']) ? $card['id'] : 0);
        $full = isset($card['display']) && $card['display'] === 'full';
        $program = isset($ctx['program']) && is_string($ctx['program']) ? $ctx['program'] : '';
        $index = isset($ctx['index']) ? max(0, intval($ctx['index'])) : 0;
        $parts = self::role_parts($card, $program);
        $red = !empty($parts) && $parts[0]['accent'] === 'red';
        $plain_name = isset($card['name']) ? (string) $card['name'] : '';

        $body = '<h2 class="murvc-cw-name">' . esc_html($plain_name) . '</h2>';
        if (!empty($parts)) {
            $body .= '<div class="murvc-cw-roles">';
            foreach ($parts as $part) {
                $body .= self::role_html($part);
            }
            $body .= '</div>';
        }
        $open = '<li class="murvc-cw-item" data-filters="' . esc_attr(implode(' ', self::filter_keys($card))) . '">';
        if (!$full) {
            return $open . '<article class="' . esc_attr('murvc-cw-row' . ($red ? ' murvc-cw-red' : '')) . '" id="coach-' . $id . '">' . $body . '</article></li>';
        }

        $chips = '';
        foreach (self::chip_list($card) as $chip) {
            $chips .= '<li' . ($chip['title'] !== '' ? ' title="' . esc_attr($chip['title']) . '"' : '') . '>' . esc_html($chip['text']) . '</li>';
        }
        if ($chips !== '') {
            $body .= '<ul class="murvc-cw-chips" role="list">' . $chips . '</ul>';
        }
        if (!empty($card['intro'])) {
            $body .= '<p class="murvc-cw-intro">' . esc_html((string) $card['intro']) . '</p>';
        }
        $more = self::has_more($card);
        if ($more) {
            $body .= '<button type="button" class="murvc-cw-open" aria-haspopup="dialog" hidden>' . self::read_more_words($plain_name) . '</button>'
                . self::more($card);
        }
        $classes = 'murvc-cw-tile' . ($more ? ' murvc-cw-tile--more' : '') . ($red ? ' murvc-cw-red' : '');
        return $open . '<article class="' . esc_attr($classes) . '" id="coach-' . $id . '">'
            . self::face($card, true, $index, true) . '<div class="murvc-cw-body">' . $body . '</div></article></li>';
    }

    /**
     * One role on a grid card (2.0.3): p.murvc-cw-role (plus
     * murvc-cw-role--red on a red program) with data-program (the program's
     * key) and data-rank (0 top role, 1 coach, 2 assistant), which the
     * script reads to put the chosen program's role first and its lead
     * coaches first. Inside: Also: (styles() shows it before the second
     * role only), the role's word, a comma for screen readers and the team
     * (the Which team, else the program's name).
     */
    private static function role_html(array $part) {
        $classes = 'murvc-cw-role' . ($part['accent'] === 'red' ? ' murvc-cw-role--red' : '');
        return '<p class="' . esc_attr($classes) . '" data-program="' . esc_attr($part['key']) . '" data-rank="' . intval($part['rank']) . '">'
            . '<span class="murvc-cw-also">' . esc_html('Also: ') . '</span>'
            . '<span class="murvc-cw-role-word">' . esc_html($part['word']) . '</span>'
            . '<span class="murvc-cw-sep">' . esc_html(', ') . '</span>'
            . '<span class="murvc-cw-role-team">' . esc_html($part['team']) . '</span></p>';
    }

    /** Read more, then about NAME for screen readers, then the arrow: a grid tile's button and its details' summary (2.0.3). */
    private static function read_more_words($name) {
        return esc_html('Read more') . '<span class="murvc-cw-sr">' . esc_html(' about ' . $name) . '</span>' . self::ARROW;
    }

    /** A card's accreditation chips that have text, in order, each array(text, title). */
    private static function chip_list(array $card) {
        $out = array();
        foreach (isset($card['chips']) && is_array($card['chips']) ? $card['chips'] : array() as $chip) {
            $text = is_array($chip) && isset($chip['text']) ? trim((string) $chip['text']) : '';
            if ($text === '') {
                continue;
            }
            $out[] = array('text' => $text, 'title' => isset($chip['title']) ? (string) $chip['title'] : '');
        }
        return $out;
    }

    /**
     * The photo, only when card_from_row() kept it (the cleared photo, an
     * image), else the initials. alt is empty because the name is printed
     * beside it. wp_get_attachment_image(), never the post-thumbnail
     * functions, so the site's featured-image filters never run on it; its
     * output is not escaped again. A strip card's face: div.murvc-coach-face
     * with img.murvc-coach-img (sizes 64px) or span.murvc-coach-initials;
     * with $eager the first three ($index under 3) load at once (the
     * scroller), every other photo lazily. A grid tile's (2.0.3):
     * div.murvc-cw-photo with img.murvc-cw-img (sizes GRID_SIZES) or
     * span.murvc-cw-mono (the initials on the program's colour); the first
     * GRID_EAGER load at once.
     */
    private static function face(array $card, $grid, $index, $eager = false) {
        $photo = intval(isset($card['photo_id']) ? $card['photo_id'] : 0);
        $img = '';
        if ($photo > 0) {
            $img = (string) wp_get_attachment_image($photo, 'medium', false, array(
                'class' => $grid ? 'murvc-cw-img' : 'murvc-coach-img',
                'alt' => '',
                'loading' => ($eager && $index < ($grid ? self::GRID_EAGER : 3)) ? 'eager' : 'lazy',
                'decoding' => 'async',
                'sizes' => $grid ? self::GRID_SIZES : '64px',
            ));
        }
        $initials = esc_html(self::initials(isset($card['name']) ? $card['name'] : ''));
        if ($grid) {
            return '<div class="murvc-cw-photo">' . ($img !== '' ? $img : '<span class="murvc-cw-mono" aria-hidden="true">' . $initials . '</span>') . '</div>';
        }
        if ($img === '') {
            $img = '<span class="murvc-coach-initials" aria-hidden="true">' . $initials . '</span>';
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

    /**
     * Read more on a grid tile (Full profile; 2.0.3):
     * details.murvc-cw-more > summary (read_more_words()) and
     * div.murvc-cw-panel: the bio's paragraphs (a blank line starts one),
     * Highlights (h3.murvc-cw-label) over ul.murvc-cw-highlights, and the
     * playing background (p.murvc-cw-background); '' unless has_more(). The
     * intro stays on the tile (the sheet copies it from there). The script
     * hides the details and opens the sheet in its place; without it the
     * details open in place.
     */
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
            $html .= '<h3 class="murvc-cw-label">' . esc_html('Highlights') . '</h3><ul class="murvc-cw-highlights" role="list">';
            foreach ($highlights as $item) {
                $html .= '<li>' . esc_html((string) $item) . '</li>';
            }
            $html .= '</ul>';
        }
        if (!empty($card['background'])) {
            $html .= '<p class="murvc-cw-background">' . esc_html($card['background']) . '</p>';
        }
        $name = isset($card['name']) ? (string) $card['name'] : '';
        return $html === '' ? '' : '<details class="murvc-cw-more"><summary>' . self::read_more_words($name) . '</summary><div class="murvc-cw-panel">' . $html . '</div></details>';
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
     *
     * The grid (2.0.3) has its own rules, grid_css(), every rule scoped to
     * .murvc-coaches--grid or body.no-sidebar .murvc-coaches--wide, so no
     * strip or scroller rule changed. They print only when asked for with
     * $grid true (render_grid() and the editor's preview), once per request
     * like the rest and in the same <style> element when both are due, so a
     * program page or the home page never carries the wall's CSS. A tile with
     * no Read more is ringed at a #coach-<id> address, script or not, since
     * nothing opens for it. Columns: --cw-cols 2, 3 from 700px,
     * and 4 from 960px only for --wide under body.no-sidebar, where the
     * lists widen to --cw-wall (at most 1216px) around the content
     * column's centre; the bar keeps the column. The select shows under
     * 700px, the buttons from 700px (an unpressed button's border is
     * #6b7890, 3:1). A tile's intro shows from 600px: on a tile with Read
     * more two lines, or as many as --cw-lines says (the script sets it to
     * fill the room a tile has, 2.0.4; printing keeps two); on a phone
     * screen only where the script finds room for a whole line (the class
     * murvc-cw-intro--fill and --cw-lines, 2.0.6; a page printed under
     * 600px hides it, as before), else not at all. The sheet (dialog.murvc-cw-sheet,
     * made by the script) fills a phone screen under 760px; under 360px its
     * Previous and Next buttons say only that. Without the script
     * (.murvc-cw-js not set) Read more opens the tile full width in place,
     * and a #coach-<id> address does too where ::details-content is
     * supported, else rings it; the photo of an opened tile is never wider
     * than a closed tile (GRID_SIZES describes that width). Reduced motion
     * stops every animation; forced colours get borders.
     */
    public static function styles($grid = false) {
        $css = '';
        if (empty(self::$printed['styles'])) {
            self::$printed['styles'] = true;
            $css .= self::base_css();
        }
        if ($grid && empty(self::$printed['grid_styles'])) {
            self::$printed['grid_styles'] = true;
            $css .= self::grid_css();
        }
        return $css === '' ? '' : '<style>' . $css . "\n        </style>";
    }

    /** The strip, card and scroller rules (2.0.1's, the 1.82.0 grid's rules taken out). */
    private static function base_css() {
        return '
        .murvc-coaches{--cc-blue:var(--wp--preset--color--accent-2,#1f4e9c);--cc-red:var(--wp--preset--color--accent-1,#c8102e);--cc-navy:var(--wp--preset--color--accent-3,#0f2a52);--cc-muted:var(--wp--preset--color--accent-4,#5b6474);--cc-bg:var(--wp--preset--color--accent-5,#f3f5f8);--cc-border:var(--wp--preset--color--accent-6,#d9dee6);--cc-tint-red:#fbe9ec;--cc-tint-blue:#e8eef8;margin:16px 0}
        .murvc-coaches ul{list-style:none;margin:0;padding:0}
        .murvc-coach-strip{overflow-x:auto;scroll-snap-type:x mandatory;overscroll-behavior-x:contain;padding-bottom:6px}
        .murvc-coach-strip:focus-visible{outline:2px solid var(--cc-blue);outline-offset:2px}
        .murvc-coach-list{display:flex;gap:12px}
        .murvc-coaches--strip .murvc-coach-card{flex:0 0 78%;scroll-snap-align:start}
        @media (min-width:600px){.murvc-coaches--strip .murvc-coach-card{flex-basis:calc((100% - 12px)/2.3)}}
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
        @media (prefers-reduced-motion:reduce){.murvc-coaches--loop,.murvc-coaches--loop:has(a:focus-visible){overflow-x:auto;overflow-y:hidden;padding-bottom:6px}.murvc-coaches--loop .murvc-coach-track{animation:none}.murvc-coaches--scroll .murvc-coach-list[aria-hidden=true]{display:none}}';
    }

    /** The Our coaches wall's rules (2.0.3): only a page with a grid, or the editor's preview, prints them. */
    private static function grid_css() {
        return '
        .murvc-coaches--grid{--cw-cols:2;--cw-gap:12px;--cw-radius:14px;--cw-text:#3a4352;--cw-line:#6b7890;--cw-title:var(--title-font,"Raleway",arial,helvetica,sans-serif);--cw-wall:min(1216px,calc(100vw - 81px));margin:20px 0 40px}
        @media (min-width:600px){.murvc-coaches--grid{--cw-gap:16px}}
        @media (min-width:700px){.murvc-coaches--grid{--cw-cols:3}}
        @media (min-width:960px){.murvc-coaches--grid{--cw-gap:20px}body.no-sidebar .murvc-coaches--wide{--cw-cols:4}}
        @media (min-width:1320px){.murvc-coaches--grid{--cw-gap:24px}}
        @media (min-width:960px){body.no-sidebar .murvc-coaches--wide .murvc-cw-grid,body.no-sidebar .murvc-coaches--wide .murvc-cw-names{box-sizing:border-box;width:var(--cw-wall);max-width:none;margin-left:calc(50% - var(--cw-wall) / 2);margin-right:0}body.no-sidebar .murvc-coaches--wide .murvc-cw-bar{margin-right:calc(50% - var(--cw-wall) / 2)}}
        .murvc-coaches--grid .murvc-cw-sr,.murvc-coaches--grid .murvc-cw-sep{position:absolute;width:1px;height:1px;margin:-1px;padding:0;border:0;overflow:hidden;clip:rect(0,0,0,0);clip-path:inset(50%);white-space:nowrap}
        .murvc-coaches--grid button{-webkit-appearance:none;appearance:none;margin:0;font:inherit;letter-spacing:normal;text-transform:none;text-decoration:none;text-shadow:none;box-shadow:none;cursor:pointer}
        .murvc-coaches--grid .murvc-cw-dot{display:inline-block;flex:none;width:8px;height:8px;border-radius:50%;background:var(--cc-blue)}
        .murvc-coaches--grid .murvc-cw-dot--red{background:var(--cc-red)}
        .murvc-coaches--grid .murvc-cw-bar{margin:0 0 20px}
        .murvc-coaches--grid .murvc-cw-tools[hidden],.murvc-coaches--grid .murvc-cw-grid[hidden],.murvc-coaches--grid .murvc-cw-names[hidden]{display:none}
        .murvc-coaches--grid .murvc-cw-filters{display:none;flex-wrap:wrap;gap:8px}
        .murvc-coaches--grid .murvc-cw-filters button{display:inline-flex;align-items:center;gap:7px;min-height:44px;padding:10px 15px;border:1px solid var(--cw-line);border-radius:999px;background:#fff;color:var(--cc-navy);font-size:14px;font-weight:500;line-height:1.2;white-space:nowrap;transition:background-color .15s,border-color .15s,color .15s}
        .murvc-coaches--grid .murvc-cw-filters button:hover,.murvc-coaches--grid .murvc-cw-filters button:focus,.murvc-coaches--grid .murvc-cw-filters button:active{background:#fff;border-color:var(--cc-blue);color:var(--cc-blue)}
        .murvc-coaches--grid .murvc-cw-filters button[aria-pressed=true],.murvc-coaches--grid .murvc-cw-filters button[aria-pressed=true]:hover,.murvc-coaches--grid .murvc-cw-filters button[aria-pressed=true]:focus{background:var(--cc-blue);border-color:var(--cc-blue);color:#fff}
        .murvc-coaches--grid .murvc-cw-filters button[aria-pressed=true] .murvc-cw-dot{box-shadow:0 0 0 2px #fff}
        .murvc-coaches--grid .murvc-cw-filters button:focus{outline:none}
        .murvc-coaches--grid .murvc-cw-filters button:focus-visible{outline:2px solid var(--cc-navy);outline-offset:2px}
        .murvc-coaches--grid .murvc-cw-pick{display:block;margin:0}
        .murvc-coaches--grid .murvc-cw-pick-label{display:block;margin:0 0 6px;font-size:12px;font-weight:700;line-height:1.3;letter-spacing:.07em;text-transform:uppercase;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-pick select{-webkit-appearance:none;appearance:none;display:block;box-sizing:border-box;width:100%;max-width:100%;height:auto;min-height:48px;margin:0;padding:11px 44px 11px 14px;border:1px solid #6b7890;border-radius:10px;background:#fff url("data:image/svg+xml,%3Csvg xmlns=\'http://www.w3.org/2000/svg\' width=\'14\' height=\'9\' viewBox=\'0 0 14 9\'%3E%3Cpath d=\'M1 1l6 6 6-6\' fill=\'none\' stroke=\'%230f2a52\' stroke-width=\'2.4\'/%3E%3C/svg%3E") no-repeat right 16px center;color:var(--cc-navy);font:inherit;font-size:16px;font-weight:600;line-height:1.3;text-transform:none;cursor:pointer}
        .murvc-coaches--grid .murvc-cw-pick select:focus{outline:none;border-color:var(--cc-blue)}
        .murvc-coaches--grid .murvc-cw-pick select:focus-visible{outline:2px solid var(--cc-blue);outline-offset:2px}
        @media (min-width:700px){.murvc-coaches--grid .murvc-cw-filters{display:flex}.murvc-coaches--grid .murvc-cw-pick{display:none}}
        .murvc-coaches--grid .murvc-cw-count{margin:14px 0 0;font-size:15px;line-height:1.4;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-count strong{font-family:var(--cw-title);font-size:19px;font-weight:700;color:var(--cc-navy)}
        .murvc-coaches--grid .murvc-cw-count .murvc-cw-dot{width:10px;height:10px;margin:0 9px 2px 0;vertical-align:middle}
        .murvc-coaches--grid .murvc-cw-grid,.murvc-coaches--grid .murvc-cw-names{display:flex;flex-wrap:wrap;justify-content:center;gap:var(--cw-gap);margin:0;padding:0;list-style:none}
        .murvc-coaches--grid .murvc-cw-names{row-gap:12px;margin-top:calc(var(--cw-gap) + 8px)}
        .murvc-coaches--grid .murvc-cw-item{display:flex;flex:0 0 calc((100% - (var(--cw-cols) - 1) * var(--cw-gap)) / var(--cw-cols) - .1px);min-width:0;margin:0;padding:0}
        .murvc-coaches--grid .murvc-cw-item[hidden]{display:none}
        .murvc-coaches--grid .murvc-cw-tile{--cw-accent:var(--cc-blue);position:relative;display:flex;flex-direction:column;flex:1 1 auto;min-width:0;margin:0;border-radius:var(--cw-radius);background:var(--cc-bg);color:var(--cw-text);box-shadow:0 1px 2px rgba(15,42,82,.07);scroll-margin-top:96px;transition:box-shadow .2s ease,transform .2s ease}
        .murvc-coaches--grid .murvc-cw-row{--cw-accent:var(--cc-blue);display:block;flex:1 1 auto;min-width:0;margin:0;padding:12px 14px 10px;border-left:4px solid var(--cw-accent);border-radius:10px;background:var(--cc-bg);color:var(--cw-text);overflow-wrap:break-word;scroll-margin-top:96px}
        .murvc-coaches--grid .murvc-cw-red{--cw-accent:var(--cc-red)}
        .murvc-coaches--grid .murvc-cw-photo{container-type:inline-size;aspect-ratio:1/1;overflow:hidden;border-radius:var(--cw-radius) var(--cw-radius) 0 0;border-bottom:4px solid var(--cw-accent);background:#dfe5ee}
        .murvc-coaches--grid .murvc-cw-photo img{display:block;width:100%;height:100%;max-width:none;margin:0;object-fit:cover;object-position:50% 25%;transition:transform .35s ease}
        .murvc-coaches--grid .murvc-cw-mono{display:flex;align-items:center;justify-content:center;width:100%;height:100%;background:repeating-linear-gradient(135deg,rgba(255,255,255,.07) 0 2px,transparent 2px 14px),linear-gradient(150deg,#2c64c0 0%,var(--cc-blue) 48%,var(--cc-navy) 100%);color:#fff;font-family:var(--cw-title);font-size:56px;font-size:30cqi;font-weight:700;line-height:1;letter-spacing:.03em;text-shadow:0 2px 14px rgba(8,22,46,.3)}
        .murvc-coaches--grid .murvc-cw-red .murvc-cw-mono{background:repeating-linear-gradient(135deg,rgba(255,255,255,.08) 0 2px,transparent 2px 14px),linear-gradient(150deg,#e0304a 0%,var(--cc-red) 48%,#7a0a1c 100%)}
        .murvc-coaches--grid .murvc-cw-body{display:flex;flex-direction:column;flex:1 1 auto;min-width:0;padding:12px 12px 14px;overflow-wrap:break-word}
        .murvc-coaches--grid .murvc-cw-name{clear:none;margin:0 0 6px;padding:0;font-family:var(--cw-title);font-size:16px;font-weight:700;line-height:1.25;letter-spacing:0;text-transform:none;text-wrap:pretty;color:var(--cc-navy)}
        .murvc-coaches--grid .murvc-cw-roles{margin:0}
        .murvc-coaches--grid .murvc-cw-role{margin:0 0 6px;font-size:14px;line-height:1.35;color:var(--cw-text)}
        .murvc-coaches--grid .murvc-cw-role-word{display:block;margin:0 0 1px;font-size:12px;font-weight:700;line-height:1.3;letter-spacing:.06em;text-transform:uppercase;color:var(--cc-blue)}
        .murvc-coaches--grid .murvc-cw-role--red .murvc-cw-role-word{color:var(--cc-red)}
        .murvc-coaches--grid .murvc-cw-role-team{display:block;text-wrap:pretty}
        .murvc-coaches--grid .murvc-cw-also{display:none}
        .murvc-coaches--grid .murvc-cw-role+.murvc-cw-role{position:relative;margin:0 0 4px;padding:0 0 0 14px;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-role+.murvc-cw-role::before{content:"";position:absolute;top:.45em;left:1px;width:7px;height:7px;border-radius:50%;background:var(--cc-blue)}
        .murvc-coaches--grid .murvc-cw-role+.murvc-cw-role--red::before{background:var(--cc-red)}
        .murvc-coaches--grid .murvc-cw-role+.murvc-cw-role .murvc-cw-role-word,.murvc-coaches--grid .murvc-cw-role+.murvc-cw-role .murvc-cw-role-team{display:inline;margin:0;font-size:inherit;font-weight:inherit;letter-spacing:normal;text-transform:none;color:inherit}
        .murvc-coaches--grid .murvc-cw-role+.murvc-cw-role .murvc-cw-sep{position:static;width:auto;height:auto;margin:0;overflow:visible;clip:auto;clip-path:none;white-space:normal}
        .murvc-coaches--grid .murvc-cw-role:nth-child(2) .murvc-cw-also{display:inline;font-weight:600;color:var(--cw-text)}
        .murvc-coaches--grid .murvc-cw-chips{display:flex;flex-wrap:wrap;gap:5px;margin:6px 0 0;padding:0;list-style:none}
        .murvc-coaches--grid .murvc-cw-chips li{max-width:100%;margin:0;padding:3px 9px;border:1px solid var(--cc-border);border-radius:12px;background:#fff;font-size:12px;font-weight:600;line-height:1.35;color:var(--cc-navy)}
        .murvc-coaches--grid .murvc-cw-intro{margin:8px 0 0;font-size:14px;line-height:1.45;color:var(--cc-muted)}
        @media (max-width:599px){.murvc-coaches--grid .murvc-cw-tile--more .murvc-cw-intro{display:none}}
        @media screen and (max-width:599px){.murvc-coaches--grid .murvc-cw-tile--more .murvc-cw-intro.murvc-cw-intro--fill{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:var(--cw-lines,1);line-clamp:var(--cw-lines,1);overflow:hidden}}
        @media (min-width:600px){.murvc-coaches--grid .murvc-cw-tile--more .murvc-cw-intro{display:-webkit-box;-webkit-box-orient:vertical;-webkit-line-clamp:var(--cw-lines,2);line-clamp:var(--cw-lines,2);overflow:hidden}}
        @media print{.murvc-coaches--grid .murvc-cw-tile--more .murvc-cw-intro{-webkit-line-clamp:2;line-clamp:2}}
        .murvc-coaches--grid .murvc-cw-open,.murvc-coaches--grid .murvc-cw-more>summary{display:inline-flex;align-items:center;gap:6px;align-self:flex-start;min-height:32px;margin:auto 0 0;padding:10px 0 0;border:0;background:none;color:var(--cc-blue);font-size:14px;font-weight:600;line-height:1.3}
        .murvc-coaches--grid .murvc-cw-open[hidden]{display:none}
        .murvc-coaches--grid .murvc-cw-open:hover,.murvc-coaches--grid .murvc-cw-open:focus,.murvc-coaches--grid .murvc-cw-open:active{background:none;color:var(--cc-navy);outline:none}
        .murvc-coaches--grid .murvc-cw-open svg,.murvc-coaches--grid .murvc-cw-more>summary svg{flex:none;transition:transform .2s ease}
        .murvc-coaches--grid .murvc-cw-open::after,.murvc-coaches--grid .murvc-cw-more>summary::after{content:"";position:absolute;top:0;right:0;bottom:0;left:0;z-index:1;border-radius:var(--cw-radius)}
        .murvc-coaches--grid .murvc-cw-open:focus-visible::after,.murvc-coaches--grid .murvc-cw-more>summary:focus-visible::after{outline:3px solid var(--cc-blue);outline-offset:3px}
        .murvc-coaches--grid .murvc-cw-more{margin:auto 0 0}
        .murvc-coaches--grid .murvc-cw-more>summary{list-style:none;cursor:pointer}
        .murvc-coaches--grid .murvc-cw-more>summary::-webkit-details-marker{display:none}
        .murvc-coaches--grid .murvc-cw-more>summary:focus{outline:none}
        .murvc-coaches--grid .murvc-cw-more[open]>summary::after{content:none}
        .murvc-coaches--grid .murvc-cw-more[open]>summary svg{transform:rotate(90deg)}
        .murvc-coaches--grid .murvc-cw-more[open]>summary:focus-visible{outline:3px solid var(--cc-blue);outline-offset:2px}
        .murvc-coaches--grid.murvc-cw-js .murvc-cw-more{display:none}
        .murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target,.murvc-coaches--grid .murvc-cw-tile:not(.murvc-cw-tile--more):target,.murvc-coaches--grid .murvc-cw-row:target{outline:3px solid var(--cc-blue);outline-offset:3px}
        .murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover{box-shadow:0 12px 28px rgba(15,42,82,.16);transform:translateY(-3px)}
        .murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover .murvc-cw-photo img{transform:scale(1.04)}
        .murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover .murvc-cw-open svg{transform:translateX(3px)}
        @media (min-width:600px){.murvc-coaches--grid .murvc-cw-body{padding:16px 16px 18px}.murvc-coaches--grid .murvc-cw-name{font-size:18px}.murvc-coaches--grid .murvc-cw-role{font-size:15px}.murvc-coaches--grid .murvc-cw-role+.murvc-cw-role{font-size:14px}.murvc-coaches--grid .murvc-cw-row .murvc-cw-name{font-size:16px}}
        @media (min-width:1100px){.murvc-coaches--grid .murvc-cw-body{padding:18px 20px 20px}.murvc-coaches--grid .murvc-cw-name{font-size:19px}.murvc-coaches--grid .murvc-cw-chips li{font-size:12.5px}.murvc-coaches--grid .murvc-cw-intro{font-size:14.5px}}
        .murvc-coaches--grid .murvc-cw-row .murvc-cw-name{margin-bottom:4px}
        .murvc-coaches--grid .murvc-cw-row .murvc-cw-role{margin-bottom:2px}
        .murvc-coaches--grid .murvc-cw-item:has(.murvc-cw-more[open]){flex-basis:100%}
        .murvc-coaches--grid .murvc-cw-tile:has(.murvc-cw-more[open]) .murvc-cw-intro{display:block;-webkit-line-clamp:none;line-clamp:none;overflow:visible;font-size:17px;font-weight:500;line-height:1.45;color:var(--cc-navy)}
        @media (min-width:600px){.murvc-coaches--grid .murvc-cw-tile:has(.murvc-cw-more[open]){display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);align-items:start}.murvc-coaches--grid .murvc-cw-tile:has(.murvc-cw-more[open]) .murvc-cw-photo{margin:18px 0 18px 18px;border-radius:12px}}
        @supports selector(::details-content){.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target .murvc-cw-more::details-content{content-visibility:visible}.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-item:has(.murvc-cw-tile:target){flex-basis:100%}.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target .murvc-cw-intro{display:block;-webkit-line-clamp:none;line-clamp:none;overflow:visible;font-size:17px;font-weight:500;line-height:1.45;color:var(--cc-navy)}.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target .murvc-cw-more>summary{display:none}}
        @media (min-width:600px){@supports selector(::details-content){.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target{display:grid;grid-template-columns:minmax(0,1fr) minmax(0,2fr);align-items:start}.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target .murvc-cw-photo{margin:18px 0 18px 18px;border-radius:12px}}}
        @media (max-width:599px){.murvc-coaches--grid .murvc-cw-tile:has(.murvc-cw-more[open]) .murvc-cw-photo{width:calc((100% - (var(--cw-cols) - 1) * var(--cw-gap)) / var(--cw-cols));margin:16px 0 0 16px;border-radius:12px}}
        @media (min-width:960px){body.no-sidebar .murvc-coaches--wide .murvc-cw-tile:has(.murvc-cw-more[open]){grid-template-columns:minmax(0,1fr) minmax(0,3fr)}}
        @supports selector(::details-content){@media (max-width:599px){.murvc-coaches--grid:not(.murvc-cw-js) .murvc-cw-tile:target .murvc-cw-photo{width:calc((100% - (var(--cw-cols) - 1) * var(--cw-gap)) / var(--cw-cols));margin:16px 0 0 16px;border-radius:12px}}@media (min-width:960px){body.no-sidebar .murvc-coaches--wide:not(.murvc-cw-js) .murvc-cw-tile:target{grid-template-columns:minmax(0,1fr) minmax(0,3fr)}}}
        .murvc-coaches--grid .murvc-cw-panel{margin:14px 0 0;font-size:15.5px;line-height:1.6;color:var(--cw-text)}
        .murvc-coaches--grid .murvc-cw-panel p{margin:0 0 12px;font-size:inherit;line-height:inherit}
        .murvc-coaches--grid .murvc-cw-panel .murvc-cw-label{clear:none;margin:18px 0 8px;padding:0;font-family:inherit;font-size:12px;font-weight:700;line-height:1.3;letter-spacing:.08em;text-transform:uppercase;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-highlights{margin:0 0 14px;padding:0;list-style:none}
        .murvc-coaches--grid .murvc-cw-highlights li{position:relative;margin:0 0 8px;padding:0 0 0 22px}
        .murvc-coaches--grid .murvc-cw-highlights li::before{content:"";position:absolute;top:.6em;left:3px;width:8px;height:8px;border-radius:2px;background:var(--cw-accent);transform:rotate(45deg)}
        .murvc-coaches--grid .murvc-cw-panel .murvc-cw-background{margin:16px 0 0;padding:12px 0 0;border-top:1px solid var(--cc-border);font-size:14px;line-height:1.5;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-sheet{--cw-accent:var(--cc-blue);box-sizing:border-box;width:min(940px,calc(100vw - 48px));max-width:none;height:-webkit-fit-content;height:fit-content;max-height:calc(100vh - 2 * min(8vh,72px));max-height:calc(100dvh - 2 * min(8dvh,72px));margin:min(8vh,72px) auto auto;margin:min(8dvh,72px) auto auto;padding:0;border:0;border-radius:18px;overflow:hidden;background:#fff;color:var(--cw-text);box-shadow:0 30px 80px rgba(8,22,46,.4)}
        .murvc-coaches--grid .murvc-cw-sheet.murvc-cw-red{--cw-accent:var(--cc-red)}
        .murvc-coaches--grid .murvc-cw-sheet[open]{display:flex;flex-direction:column;animation:murvc-cw-in .22s ease-out}
        .murvc-coaches--grid .murvc-cw-sheet::backdrop{background:rgba(8,22,46,.6);animation:murvc-cw-fade .22s ease-out}
        @keyframes murvc-cw-in{from{opacity:0;transform:translateY(16px)}to{opacity:1;transform:none}}
        @keyframes murvc-cw-fade{from{opacity:0}to{opacity:1}}
        .murvc-coaches--grid .murvc-cw-sheet-scroll{flex:1 1 auto;min-height:0;overflow-y:auto;overscroll-behavior:contain;display:grid;grid-template-columns:340px minmax(0,1fr)}
        .murvc-coaches--grid .murvc-cw-sheet-photo{padding:28px 0 42px 28px}
        .murvc-coaches--grid .murvc-cw-sheet-frame{position:-webkit-sticky;position:sticky;top:28px;z-index:0;isolation:isolate;container-type:inline-size}
        .murvc-coaches--grid .murvc-cw-sheet-frame::before{content:"";position:absolute;z-index:-1;right:-14px;bottom:-14px;width:70%;height:62%;border-radius:14px;background:var(--cw-accent)}
        .murvc-coaches--grid .murvc-cw-sheet-frame>img,.murvc-coaches--grid .murvc-cw-sheet-frame>.murvc-cw-mono{display:flex;width:100%;height:auto;max-width:none;aspect-ratio:1/1;margin:0;border-radius:14px;object-fit:cover;object-position:50% 20%}
        .murvc-coaches--grid .murvc-cw-sheet-frame>img{display:block;background:#dfe5ee}
        .murvc-coaches--grid .murvc-cw-sheet-text{min-width:0;padding:30px 32px 30px 34px;overflow-wrap:break-word}
        .murvc-coaches--grid .murvc-cw-sheet-name{clear:none;margin:0 52px 12px 0;padding:0;font-family:var(--cw-title);font-size:30px;font-weight:700;line-height:1.2;letter-spacing:0;text-transform:none;color:var(--cc-navy);outline:none}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-role{margin:0 0 8px;font-size:16px}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-role+.murvc-cw-role{font-size:15px}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-chips{margin:12px 0 0}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-chips li{padding:3px 11px;background:var(--cc-bg);font-size:12.5px}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-panel{margin:20px 0 0;padding:20px 0 0;border-top:1px solid var(--cc-border);font-size:16px}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-intro{display:block;margin:0 0 16px;font-family:var(--cw-title);font-size:19px;font-weight:600;line-height:1.45;color:var(--cc-navy)}
        .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-highlights{padding:14px 16px 6px;border-radius:12px;background:var(--cc-bg)}
        .murvc-coaches--grid .murvc-cw-close{position:absolute;top:14px;right:14px;z-index:2;display:flex;align-items:center;justify-content:center;width:44px;height:44px;padding:0;border:0;border-radius:50%;background:#fff;color:var(--cc-navy);box-shadow:0 2px 10px rgba(8,22,46,.22)}
        .murvc-coaches--grid .murvc-cw-close:hover,.murvc-coaches--grid .murvc-cw-close:focus,.murvc-coaches--grid .murvc-cw-close:active{background:var(--cc-bg);color:var(--cc-navy);outline:none}
        .murvc-coaches--grid .murvc-cw-close:focus-visible{outline:3px solid var(--cc-blue);outline-offset:2px}
        .murvc-coaches--grid .murvc-cw-sheet-foot{display:grid;grid-template-columns:minmax(0,1fr) auto minmax(0,1fr);gap:8px;align-items:stretch;margin:26px 0 0;padding:18px 0 0;border-top:1px solid var(--cc-border)}
        .murvc-coaches--grid .murvc-cw-step{grid-column:1;grid-row:1;display:flex;flex-direction:column;justify-content:center;align-items:flex-start;gap:2px;min-width:0;min-height:52px;padding:8px 12px;border:1px solid var(--cc-border);border-radius:12px;background:#fff;color:var(--cc-navy);text-align:left;line-height:1.3}
        .murvc-coaches--grid .murvc-cw-step[data-step="1"]{grid-column:3;align-items:flex-end;text-align:right}
        .murvc-coaches--grid .murvc-cw-step[hidden]{display:none}
        .murvc-coaches--grid .murvc-cw-step:hover,.murvc-coaches--grid .murvc-cw-step:focus,.murvc-coaches--grid .murvc-cw-step:active{border-color:var(--cc-blue);background:#f7f9fc;color:var(--cc-navy);outline:none}
        .murvc-coaches--grid .murvc-cw-step-label{font-size:11.5px;font-weight:700;letter-spacing:.07em;text-transform:uppercase;color:var(--cc-muted)}
        .murvc-coaches--grid .murvc-cw-step-name{max-width:100%;overflow:hidden;font-family:var(--cw-title);font-size:15px;font-weight:700;text-overflow:ellipsis;white-space:nowrap}
        .murvc-coaches--grid .murvc-cw-done{grid-column:2;grid-row:1;display:inline-flex;align-items:center;justify-content:center;gap:6px;min-height:52px;padding:0 16px;border:1px solid var(--cc-navy);border-radius:12px;background:var(--cc-navy);color:#fff;font-size:15px;font-weight:600;line-height:1.2}
        .murvc-coaches--grid .murvc-cw-done:hover,.murvc-coaches--grid .murvc-cw-done:focus,.murvc-coaches--grid .murvc-cw-done:active{border-color:var(--cc-blue);background:var(--cc-blue);color:#fff;outline:none}
        .murvc-coaches--grid .murvc-cw-step:focus-visible,.murvc-coaches--grid .murvc-cw-done:focus-visible{outline:3px solid var(--cc-blue);outline-offset:2px}
        @media (max-width:759px){
            .murvc-coaches--grid .murvc-cw-sheet{width:100%;height:100%;max-width:100%;max-height:100%;margin:0;border-radius:0}
            .murvc-coaches--grid .murvc-cw-sheet[open]{animation-name:murvc-cw-up}
            .murvc-coaches--grid .murvc-cw-sheet-scroll{display:block}
            .murvc-coaches--grid .murvc-cw-sheet-photo{padding:0}
            .murvc-coaches--grid .murvc-cw-sheet-frame{position:static;isolation:auto}
            .murvc-coaches--grid .murvc-cw-sheet-frame::before{content:none}
            .murvc-coaches--grid .murvc-cw-sheet-frame>img{max-height:62vh;max-height:62svh;border-radius:0;border-bottom:4px solid var(--cw-accent);object-position:50% 15%}
            .murvc-coaches--grid .murvc-cw-sheet-frame>.murvc-cw-mono{aspect-ratio:2/1;border-radius:0;font-size:18cqi}
            .murvc-coaches--grid .murvc-cw-sheet-text{padding:20px 20px calc(24px + env(safe-area-inset-bottom,0px))}
            .murvc-coaches--grid .murvc-cw-sheet-name{margin-right:0;font-size:25px}
            .murvc-coaches--grid .murvc-cw-sheet .murvc-cw-intro{font-size:18px}
            .murvc-coaches--grid .murvc-cw-close{top:12px;right:12px}
            .murvc-coaches--grid .murvc-cw-sheet-foot{margin-top:22px}
            .murvc-coaches--grid .murvc-cw-step{padding:8px 10px}
            .murvc-coaches--grid .murvc-cw-step-name{font-size:14px}
            .murvc-coaches--grid .murvc-cw-done{padding:0 14px}
        }
        @media (max-width:359px){.murvc-coaches--grid .murvc-cw-step-name,.murvc-coaches--grid .murvc-cw-done svg{display:none}.murvc-coaches--grid .murvc-cw-step,.murvc-coaches--grid .murvc-cw-step[data-step="1"]{align-items:center;text-align:center}.murvc-coaches--grid .murvc-cw-step-label{font-size:14px;font-weight:600;letter-spacing:0;text-transform:none;color:var(--cc-navy)}}
        @keyframes murvc-cw-up{from{opacity:0;transform:translateY(32px)}to{opacity:1;transform:none}}
        @media (prefers-reduced-motion:reduce){
            .murvc-coaches--grid .murvc-cw-tile,.murvc-coaches--grid .murvc-cw-photo img,.murvc-coaches--grid .murvc-cw-open svg,.murvc-coaches--grid .murvc-cw-more>summary svg,.murvc-coaches--grid .murvc-cw-filters button{transition:none}
            .murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover,.murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover .murvc-cw-photo img,.murvc-coaches--grid.murvc-cw-js .murvc-cw-tile--more:hover .murvc-cw-open svg{transform:none}
            .murvc-coaches--grid .murvc-cw-sheet[open],.murvc-coaches--grid .murvc-cw-sheet::backdrop{animation:none}
        }
        @media (forced-colors:active){.murvc-coaches--grid .murvc-cw-filters button[aria-pressed=true]{border-width:3px;text-decoration:underline}.murvc-coaches--grid .murvc-cw-tile,.murvc-coaches--grid .murvc-cw-row,.murvc-coaches--grid .murvc-cw-sheet{border:2px solid CanvasText}.murvc-coaches--grid .murvc-cw-dot,.murvc-coaches--grid .murvc-cw-role+.murvc-cw-role::before{forced-color-adjust:none;background:CanvasText}.murvc-coaches--grid .murvc-cw-pick select{-webkit-appearance:auto;appearance:auto;background-image:none;padding-right:14px}}';
    }

    /**
     * The grid's script (2.0.3; filter_script() since 1.82.0), printed once
     * per request after the first grid. It builds every node with
     * createElement and textContent or moves the page's own nodes, and
     * stores and sends nothing. For each .murvc-coaches--grid:
     *  - The filter, when the grid has tools: shows them, keeps the buttons
     *    (aria-pressed) and the select in step, hides each li whose
     *    data-filters lacks the key, hides a list left empty, puts the
     *    program's role first on each card (re-tinting it, murvc-cw-red) and
     *    its lead coaches first (data-rank), and rewrites the count line
     *    (10 coaches; Junior Academy: 3 coaches, after the program's dot). A
     *    #key address (Meet all our coaches links to #academy) picks that
     *    filter on load and on hashchange, except when the address only went
     *    back from a #coach-<id> one, so closing a coach never undoes the
     *    filter the visitor chose. Filters are never query arguments, which
     *    would split the page cache.
     *  - The sheet, where the browser has a modal dialog: one
     *    dialog.murvc-cw-sheet (named by its h2), filled from the tile (the
     *    photo with sizes for the sheet, the roles, chips, intro and the
     *    details' panel), with Close (x and a button), Previous and Next
     *    (the tiles with Read more shown on screen, in screen order; a tile
     *    with only an intro and a Name only row are skipped). It shows each tile's
     *    button.murvc-cw-open and hides the details (.murvc-cw-js). Opening
     *    from a tile adds #coach-<id> to the history, so Back closes it;
     *    Previous and Next replace it; closing goes back (then lines the
     *    tile up again once the address has changed, as going back restores
     *    the page's old scroll); after arriving on a link it clears the
     *    address and stays put. Focus goes to the name, and back to the
     *    tile's Read more on close; on arrival by link it is put back on the
     *    name if the browser takes it away. The page does not scroll behind
     *    it; the backdrop closes it only when pressed and released outside.
     *  - More intro where a tile has room (2.0.4): the tiles in a row are as
     *    tall as the tallest, so a tile with no chips or Also: line has a gap
     *    above Read more. From 600px, once a frame at most (on load, when the
     *    fonts are ready, on resize, after a filter and when the sheet
     *    closes), every tile with Read more goes back to two lines, then a
     *    cut intro gets --cw-lines (2 plus the whole lines its gap holds,
     *    measured against half the cut intro's own height), so the row never
     *    grows and the last line keeps its ellipsis. Below 600px (2.0.6, club
     *    request 8 Dec 2026) the intro is hidden, so the same gap is filled
     *    by phone(): the gap measured with the intro hidden, then one line
     *    shown on every tile with a gap (the class murvc-cw-intro--fill) to
     *    measure its margin and line box, then --cw-lines set to the whole
     *    lines that fit, or the class taken off when not even one does (the
     *    class works on screen only, so a page printed under 600px hides
     *    the intro as before). The sheet's copy of the intro drops both;
     *    printing keeps two lines.
     *  - A #coach-<id> address, on load and on hashchange, opens that coach
     *    (back on All first if a filter hid it); without the sheet it opens
     *    the details in place and scrolls to the tile. A coach with no Read
     *    more closes any open sheet, and when the address came from another
     *    coach's (Back to where the visitor arrived) nothing else moves. It
     *    is never read as a filter key (the key pattern has no hyphen).
     *  One grid per page: coach ids repeat across grids, so a #coach-<id>
     *  address always finds the first; a program grid is the same wall and
     *  belongs on a page without the Our coaches grid.
     */
    private static function filter_script() {
        if (!empty(self::$printed['script'])) {
            return '';
        }
        self::$printed['script'] = true;
        return '<script>
        (function () {
            "use strict";
            var HASH = /^#coach-(\d+)$/, KEY = /^[a-z0-9_]{1,30}$/, SHEET_SIZES = "(min-width: 760px) 312px, 100vw", walls = [], doc = document;
            var canSheet = typeof window.HTMLDialogElement === "function" && typeof doc.createElement("dialog").showModal === "function";
            function each(list, fn) { Array.prototype.forEach.call(list, fn); }
            function slice(list) { return Array.prototype.slice.call(list); }
            function make(tag, cls, text) {
                var n = doc.createElement(tag);
                if (cls) { n.className = cls; }
                if (text) { n.textContent = text; }
                return n;
            }
            function icon(d) {
                var ns = "http://www.w3.org/2000/svg", s = doc.createElementNS(ns, "svg"), p = doc.createElementNS(ns, "path");
                s.setAttribute("viewBox", "0 0 24 24"); s.setAttribute("width", "20"); s.setAttribute("height", "20");
                s.setAttribute("aria-hidden", "true"); s.setAttribute("focusable", "false");
                p.setAttribute("d", d); p.setAttribute("fill", "none"); p.setAttribute("stroke", "currentColor");
                p.setAttribute("stroke-width", "2.2"); p.setAttribute("stroke-linecap", "round");
                s.appendChild(p);
                return s;
            }
            function card(li) { return li.firstElementChild; }
            function nameOf(li) { var h = li.querySelector(".murvc-cw-name"); return h ? h.textContent : ""; }
            // Absolute addresses, so a <base> element can never point the history at another site.
            function here(hash) { return location.href.split("#")[0] + (hash || ""); }
            function remember(state, hash, push) {
                try { history[push ? "pushState" : "replaceState"](state, "", here(hash)); return true; } catch (e) { return false; }
            }
            // Was this address (the oldURL of a hashchange event) a #coach-<id> one?
            function coachUrl(url) { return HASH.test("#" + (String(url || "").split("#")[1] || "")); }
            function rankOn(li, k) {
                var rank = 3;
                li.murvcRoles.forEach(function (r) { if (r.getAttribute("data-program") === k) { rank = parseInt(r.getAttribute("data-rank"), 10) || 0; } });
                return rank;
            }

            function setup(root, index) {
                if (root.getAttribute("data-ready")) { return; }
                root.setAttribute("data-ready", "1");
                var w = { root: root, index: index, items: slice(root.querySelectorAll(".murvc-cw-item")), pick: function () {}, has: function () { return false; } };
                w.items.forEach(function (li, i) {
                    li.murvcIndex = i;
                    li.murvcRoles = slice(li.querySelectorAll(".murvc-cw-roles > .murvc-cw-role"));
                });
                w.fit = function () { fit(w); };
                filters(w);
                if (canSheet) { sheet(w); }
                walls.push(w);
            }

            // More of the intro where a tile has room (2.0.4): the tiles in a row are as tall as the tallest, so a tile with
            // no chips or Also: line has a gap above Read more. From 600px every tile with Read more goes back to two lines
            // (the CSS default), then each cut intro gets the whole lines its gap holds, so the row never grows; the last line
            // keeps its ellipsis. Below 600px see phone(); printing keeps two lines (the CSS).
            var WIDE = window.matchMedia ? window.matchMedia("(min-width: 600px)") : null, fitting = 0;
            function fit(w) {
                var found = [];
                w.items.forEach(function (li) {
                    var tile = card(li), p = tile.querySelector(".murvc-cw-intro"), b = tile.querySelector(".murvc-cw-open");
                    if (!p || !b || !tile.classList.contains("murvc-cw-tile--more")) { return; }
                    p.style.removeProperty("--cw-lines");
                    p.classList.remove("murvc-cw-intro--fill");
                    if (WIDE && !li.hidden && !b.hidden) { found.push({ p: p, b: b }); }
                });
                if (found.length && !WIDE.matches) { phone(found); return; }
                found.forEach(function (x) {
                    // Only a cut intro needs more, and a cut intro is two lines tall, so half its height is the real line box.
                    var r = x.p.getBoundingClientRect(), line = x.p.scrollHeight > x.p.clientHeight + 1 ? r.height / 2 : 0, room = x.b.getBoundingClientRect().top - r.bottom;
                    x.more = line > 0 && room > 0 ? Math.floor((room + 0.01) / line) : 0;
                });
                found.forEach(function (x) { if (x.more > 0) { x.p.style.setProperty("--cw-lines", String(2 + x.more)); } });
            }
            // Below 600px a tile with Read more hides its intro (the CSS), so a tile with no chips or Also: line has a gap
            // above Read more instead (2.0.6). Each tile gets the whole lines of its intro that fit in that gap: the gap is
            // measured with the intro hidden, then every tile with a gap shows one line at once, so the margin and the line
            // box are measured too, never worked out; a tile whose gap holds less than one line hides it again. The row never
            // grows, and the last line keeps its ellipsis.
            function phone(found) {
                found.forEach(function (x) {
                    var e = x.p.previousElementSibling;
                    while (e && !e.getClientRects().length) { e = e.previousElementSibling; }
                    x.above = e;
                    x.room = e ? x.b.getBoundingClientRect().top - e.getBoundingClientRect().bottom : 0;
                });
                found.forEach(function (x) { if (x.above && x.room > 0) { x.p.classList.add("murvc-cw-intro--fill"); } });
                found.forEach(function (x) {
                    x.lines = 0;
                    if (!x.above || x.room <= 0) { return; }
                    var r = x.p.getBoundingClientRect(), need = r.bottom - x.above.getBoundingClientRect().bottom;
                    if (r.height > 0 && need <= x.room + 0.01) { x.lines = 1 + Math.floor((x.room - need + 0.01) / r.height); }
                });
                found.forEach(function (x) {
                    if (x.lines > 1) { x.p.style.setProperty("--cw-lines", String(x.lines)); }
                    if (x.lines < 1) { x.p.classList.remove("murvc-cw-intro--fill"); }
                });
            }
            // Once a frame at most: on resize, when the fonts and the page have loaded, after a filter and when the sheet closes.
            function refit() {
                if (fitting) { return; }
                var run = function () { fitting = 0; walls.forEach(function (w) { w.fit(); }); };
                fitting = window.requestAnimationFrame ? window.requestAnimationFrame(run) : setTimeout(run, 50);
            }

            // The program filter: buttons from 700px, the same choice as a native select below that (kept in step), the
            // count line, and on each card the chosen program role first; the program lead coaches come first too.
            function filters(w) {
                var root = w.root, tools = root.querySelector(".murvc-cw-tools"), bar = root.querySelector(".murvc-cw-filters"),
                    select = root.querySelector(".murvc-cw-pick select"), count = root.querySelector(".murvc-cw-count"),
                    lists = slice(root.querySelectorAll(".murvc-cw-grid, .murvc-cw-names"));
                if (!tools || !bar) { return; }
                var buttons = slice(bar.querySelectorAll("button[data-filter]"));
                function button(k) { return buttons.filter(function (b) { return b.getAttribute("data-filter") === k; })[0] || null; }
                tools.hidden = false;
                w.has = function (k) { return !!button(k); };
                w.pick = function (k) {
                    var chosen = button(k), n = 0;
                    if (!chosen) { return; }
                    buttons.forEach(function (b) { b.setAttribute("aria-pressed", b === chosen ? "true" : "false"); });
                    if (select && select.value !== k) { select.value = k; }
                    w.items.forEach(function (li) {
                        var on = k === "all" || (" " + li.getAttribute("data-filters") + " ").indexOf(" " + k + " ") > -1, roles = li.murvcRoles, lead = roles[0];
                        li.hidden = !on;
                        if (on) { n++; }
                        li.murvcRank = k === "all" ? 0 : rankOn(li, k);
                        if (roles.length > 1) {
                            roles.forEach(function (r) { if (k !== "all" && lead === roles[0] && r.getAttribute("data-program") === k) { lead = r; } });
                            roles.forEach(function (r) { r.parentNode.appendChild(r); });
                            lead.parentNode.insertBefore(lead, lead.parentNode.firstChild);
                            card(li).classList.toggle("murvc-cw-red", lead.classList.contains("murvc-cw-role--red"));
                        }
                    });
                    lists.forEach(function (ul) {
                        var kids = w.items.filter(function (li) { return li.parentNode === ul; });
                        kids.sort(function (a, b) { return (a.murvcRank - b.murvcRank) || (a.murvcIndex - b.murvcIndex); });
                        kids.forEach(function (li) { ul.appendChild(li); });
                        ul.hidden = !kids.some(function (li) { return !li.hidden; });
                    });
                    if (count) {
                        var words = n + (n === 1 ? " coach" : " coaches"), dot = chosen.querySelector(".murvc-cw-dot");
                        count.textContent = "";
                        if (k === "all") {
                            count.textContent = words;
                        } else {
                            if (dot) { count.appendChild(dot.cloneNode(true)); }
                            count.appendChild(make("strong", "", chosen.textContent.replace(/^\s+|\s+$/g, "")));
                            count.appendChild(doc.createTextNode(": " + words));
                        }
                    }
                    refit();
                };
                bar.addEventListener("click", function (e) {
                    var b = e.target.closest("button[data-filter]");
                    if (b) { w.pick(b.getAttribute("data-filter")); }
                });
                if (select) { select.addEventListener("change", function () { w.pick(select.value); }); }
                var h = location.hash.slice(1);
                if (KEY.test(h) && button(h)) { w.pick(h); }
            }

            // The sheet: one native modal dialog per grid (focus moves in and stays, Esc closes), filled from the card.
            function sheet(w) {
                var dlg = make("dialog", "murvc-cw-sheet"), x = make("button", "murvc-cw-close"), scroll = make("div", "murvc-cw-sheet-scroll"),
                    photo = make("div", "murvc-cw-sheet-photo"), frame = make("div", "murvc-cw-sheet-frame"), text = make("div", "murvc-cw-sheet-text"),
                    name = make("h2", "murvc-cw-sheet-name"), body = make("div", "murvc-cw-sheet-body"), foot = make("div", "murvc-cw-sheet-foot"),
                    done = make("button", "murvc-cw-done"), steps = [], saved = null, downOutside = false, pending = null, pendingTimer = 0;
                x.type = "button";
                x.appendChild(icon("M6 6l12 12M18 6 6 18"));
                x.appendChild(make("span", "murvc-cw-sr", "Close"));
                done.type = "button";
                done.appendChild(icon("M7 7l10 10M17 7 7 17"));
                done.appendChild(doc.createTextNode("Close"));
                name.id = "murvc-cw-sheet-name-" + w.index;
                name.tabIndex = -1;
                dlg.setAttribute("aria-labelledby", name.id);
                [-1, 1].forEach(function (d) {
                    var b = make("button", "murvc-cw-step");
                    b.type = "button";
                    b.setAttribute("data-step", String(d));
                    b.appendChild(make("span", "murvc-cw-step-label", d < 0 ? "Previous" : "Next"));
                    b.appendChild(make("span", "murvc-cw-step-name"));
                    b.addEventListener("click", function () { w.step(d); });
                    steps.push(b);
                });
                foot.appendChild(steps[0]); foot.appendChild(done); foot.appendChild(steps[1]);
                photo.appendChild(frame);
                text.appendChild(name); text.appendChild(body); text.appendChild(foot);
                scroll.appendChild(photo); scroll.appendChild(text);
                dlg.appendChild(x); dlg.appendChild(scroll);
                w.root.appendChild(dlg);
                w.root.classList.add("murvc-cw-js");
                each(w.root.querySelectorAll(".murvc-cw-open"), function (b) { b.hidden = false; });
                w.dlg = dlg; w.current = null; w.pushed = false; w.quiet = false;

                function shown() { return w.items.filter(function (li) { return !li.hidden && li.querySelector(".murvc-cw-open"); }).sort(function (a, b) { return a.compareDocumentPosition(b) & 4 ? -1 : 1; }); }
                function lock(on) {
                    var s = doc.documentElement.style;
                    if (on && !saved) {
                        saved = [s.overflow, s.scrollbarGutter];
                        if (window.innerWidth > doc.documentElement.clientWidth) { s.scrollbarGutter = "stable"; }
                        s.overflow = "hidden";
                    } else if (!on && saved) {
                        s.overflow = saved[0]; s.scrollbarGutter = saved[1]; saved = null;
                    }
                }
                function fill(li) {
                    var tile = card(li), img = tile.querySelector(".murvc-cw-photo img"), mono = tile.querySelector(".murvc-cw-mono"),
                        intro = tile.querySelector(".murvc-cw-intro"), panel = tile.querySelector(".murvc-cw-panel"), list = shown(), i = list.indexOf(li);
                    w.current = li;
                    frame.textContent = "";
                    if (img) {
                        var c = img.cloneNode(false);
                        c.removeAttribute("class"); c.removeAttribute("loading"); c.removeAttribute("fetchpriority");
                        c.setAttribute("sizes", SHEET_SIZES);
                        frame.appendChild(c);
                    } else if (mono) {
                        frame.appendChild(mono.cloneNode(true));
                    }
                    name.textContent = nameOf(li);
                    body.textContent = "";
                    [".murvc-cw-roles", ".murvc-cw-chips"].forEach(function (s) {
                        var n = tile.querySelector(s);
                        if (n) { body.appendChild(n.cloneNode(true)); }
                    });
                    if (intro || panel) {
                        var p = make("div", "murvc-cw-panel");
                        if (intro) { var ic = intro.cloneNode(true); ic.removeAttribute("style"); ic.classList.remove("murvc-cw-intro--fill"); p.appendChild(ic); }
                        if (panel) { each(panel.childNodes, function (n) { p.appendChild(n.cloneNode(true)); }); }
                        body.appendChild(p);
                    }
                    dlg.classList.toggle("murvc-cw-red", tile.classList.contains("murvc-cw-red"));
                    steps[1].hidden = list.length < 2 || i < 0;
                    steps[0].hidden = list.length < 3 || i < 0;
                    if (!steps[1].hidden) {
                        steps[0].lastChild.textContent = nameOf(list[(i - 1 + list.length) % list.length]);
                        steps[1].lastChild.textContent = nameOf(list[(i + 1) % list.length]);
                    }
                }
                // Focus back on the coach Read more, with the tile in view.
                function lineUp(li) {
                    var b = li && li.querySelector(".murvc-cw-open");
                    if (b && !li.hidden) {
                        b.focus({ preventScroll: true });
                        card(li).scrollIntoView({ block: "nearest" });
                    }
                }
                w.show = function (li, push) {
                    if (!li || !li.querySelector(".murvc-cw-open")) { return false; }
                    if (li.hidden) { w.pick("all"); }
                    fill(li);
                    if (!dlg.open) { lock(true); dlg.showModal(); }
                    scroll.scrollTop = 0;
                    name.focus({ preventScroll: true });
                    if (push && location.hash !== "#" + card(li).id) { w.pushed = remember({ murvcCoach: card(li).id }, "#" + card(li).id, true); }
                    return true;
                };
                w.step = function (d) {
                    var list = shown(), i = list.indexOf(w.current);
                    if (list.length < 2 || i < 0) { return; }
                    var li = list[(i + d + list.length) % list.length];
                    fill(li);
                    scroll.scrollTop = 0;
                    name.focus({ preventScroll: true });
                    if (HASH.test(location.hash)) { remember(w.pushed ? { murvcCoach: card(li).id } : history.state, "#" + card(li).id, false); }
                };
                // Arriving by a #coach-<id> address: the browser applies the address to the tile just after the sheet has
                // opened, which takes focus off the name and leaves it on the page. Put it back (when the page has loaded,
                // and whenever focus drops to the page) until the visitor presses a key or the pointer, or the sheet closes.
                w.arm = function () {
                    var armed = true;
                    function home() {
                        if (armed && dlg.open && !dlg.contains(doc.activeElement)) { name.focus({ preventScroll: true }); }
                    }
                    function lost(e) { if (!e.relatedTarget) { setTimeout(home, 0); } }
                    function off() {
                        armed = false;
                        dlg.removeEventListener("focusout", lost);
                        doc.removeEventListener("pointerdown", off, true);
                        doc.removeEventListener("keydown", off, true);
                        dlg.removeEventListener("close", off);
                        window.removeEventListener("load", home);
                    }
                    dlg.addEventListener("focusout", lost);
                    doc.addEventListener("pointerdown", off, true);
                    doc.addEventListener("keydown", off, true);
                    dlg.addEventListener("close", off);
                    if (doc.readyState !== "complete") { window.addEventListener("load", home); }
                };
                // After Previous or Next, going back puts the page where it was when the sheet opened, which can be far
                // from this coach: the tile is lined up again once the address has changed back (sync() calls this),
                // or after a moment if that never comes.
                w.settled = function () {
                    var li = pending;
                    if (!li) { return; }
                    pending = null;
                    clearTimeout(pendingTimer);
                    if (!li.hidden && doc.activeElement === li.querySelector(".murvc-cw-open")) {
                        card(li).scrollIntoView({ block: "nearest" });
                        if (window.requestAnimationFrame) { window.requestAnimationFrame(function () { card(li).scrollIntoView({ block: "nearest" }); }); }
                    }
                };
                w.root.addEventListener("click", function (e) {
                    var b = e.target.closest(".murvc-cw-open");
                    if (b) { w.show(b.closest(".murvc-cw-item"), true); }
                });
                x.addEventListener("click", function () { dlg.close(); });
                done.addEventListener("click", function () { dlg.close(); });
                // The backdrop closes the sheet only when the press and the release are both outside it, so a text
                // selection dragged out of the sheet never closes it.
                function outside(e) {
                    if (e.target !== dlg) { return false; }
                    var r = dlg.getBoundingClientRect();
                    return e.clientX < r.left || e.clientX > r.right || e.clientY < r.top || e.clientY > r.bottom;
                }
                dlg.addEventListener("pointerdown", function (e) { downOutside = outside(e); });
                dlg.addEventListener("click", function (e) {
                    if (downOutside && outside(e)) { dlg.close(); }
                    downOutside = false;
                });
                dlg.addEventListener("close", function () {
                    var li = w.current;
                    lock(false);
                    refit();
                    lineUp(li);
                    if (w.quiet) { w.quiet = false; w.pushed = false; return; }
                    if (w.pushed) {
                        w.pushed = false;
                        pending = li;
                        clearTimeout(pendingTimer);
                        pendingTimer = setTimeout(w.settled, 600);
                        history.back();
                        return;
                    }
                    if (HASH.test(location.hash)) { remember(history.state, "", false); }
                });
            }

            // A #coach-<id> address (a strip card link, Back or Forward) opens that coach; a program key (#academy) picks
            // that program, unless the address is only going back from a coach (closing the sheet), which keeps the
            // filter the visitor chose; any other address closes the sheet. So does a coach with no Read more (a tile
            // with only an intro, a Name only row): coming to one from the address of another coach (Back to where
            // the visitor arrived) leaves the filter, the focus and the scroll where they are.
            function sync(e) {
                walls.forEach(function (w) { if (w.settled) { w.settled(); } });
                var m = HASH.exec(location.hash), key = location.hash.slice(1), el = m ? doc.getElementById("coach-" + m[1]) : null, li = el ? el.closest(".murvc-cw-item") : null, owner = null;
                walls.forEach(function (w) { if (li && w.root.contains(li)) { owner = w; } });
                var can = !!(owner && owner.show && li.querySelector(".murvc-cw-open"));
                walls.forEach(function (w) { if ((w !== owner || !can) && w.dlg && w.dlg.open) { w.quiet = true; w.dlg.close(); } });
                if (!owner) {
                    if (e && !m && KEY.test(key) && !coachUrl(e.oldURL)) { walls.forEach(function (w) { if (w.has(key)) { w.pick(key); } }); }
                    return false;
                }
                if (!can && e && coachUrl(e.oldURL)) { return false; }
                if (li.hidden) { owner.pick("all"); }
                if (owner.show && owner.show(li, false)) {
                    // Reached by a link on this page or by Forward: the browser added the entry, so closing goes back to it.
                    if (e && e.oldURL) { owner.pushed = !coachUrl(e.oldURL); }
                    if (!e) { owner.arm(); }
                    return true;
                }
                var more = el.querySelector("details.murvc-cw-more");
                if (more) { more.open = true; }
                el.scrollIntoView();
                return false;
            }
            // Arriving at #coach-<id> without the sheet: once fonts and photos have settled, line the coach up again,
            // unless the visitor has started scrolling or typing.
            function settle() {
                if (!HASH.test(location.hash)) { return; }
                var moved = false, stop = function () { moved = true; };
                ["wheel", "touchstart", "keydown", "mousedown"].forEach(function (t) { window.addEventListener(t, stop, { once: true, passive: true }); });
                function again() {
                    var m = HASH.exec(location.hash), el = m ? doc.getElementById("coach-" + m[1]) : null;
                    if (moved || !el || !el.closest(".murvc-cw-item") || walls.some(function (w) { return w.dlg && w.dlg.open; })) { return; }
                    el.scrollIntoView();
                }
                window.addEventListener("load", again);
                if (doc.fonts && doc.fonts.ready) { doc.fonts.ready.then(again); }
            }
            function init() {
                each(doc.querySelectorAll(".murvc-coaches--grid"), setup);
                if (!sync()) { settle(); }
                refit();
                if (doc.fonts && doc.fonts.ready) { doc.fonts.ready.then(refit); }
            }
            window.addEventListener("hashchange", sync);
            window.addEventListener("resize", refit);
            window.addEventListener("load", refit);
            if (doc.readyState === "loading") { doc.addEventListener("DOMContentLoaded", init); } else { init(); }
        })();
        </script>';
    }
}
