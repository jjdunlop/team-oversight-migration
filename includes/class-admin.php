<?php

if (!defined('ABSPATH')) {
    exit;
}

class TeamOversight_Admin {
    
    public function __construct() {
        add_action('admin_menu', array($this, 'add_admin_menu'));
        add_action('wp_dashboard_setup', array($this, 'customise_dashboard'), 99);
        add_action('admin_enqueue_scripts', array($this, 'enqueue_admin_scripts'));
        add_action('wp_ajax_search_users', array($this, 'ajax_search_users'));
        add_action('wp_ajax_update_assignment', array($this, 'ajax_update_assignment'));
        add_action('wp_ajax_delete_assignment', array($this, 'ajax_delete_assignment'));
        add_action('wp_ajax_update_invoice', array($this, 'ajax_update_invoice'));
        add_action('wp_ajax_use_calculated_fee', array($this, 'ajax_use_calculated_fee'));
        add_action('wp_ajax_set_payment_arrangement', array($this, 'ajax_set_payment_arrangement'));
        add_action('wp_ajax_record_invoice_payment', array($this, 'ajax_record_invoice_payment'));
        add_action('wp_ajax_delete_invoice', array($this, 'ajax_delete_invoice'));
        add_action('wp_ajax_bulk_accept_trials', array($this, 'ajax_bulk_accept_trials'));
        add_action('wp_ajax_bulk_reject_trials', array($this, 'ajax_bulk_reject_trials'));
    }
    
    public function add_admin_menu() {
        // Club-wide membership management (tiers, grants, member list).
        add_menu_page(
            'Club Membership',
            'Club Membership',
            'manage_options',
            'club-membership',
            array($this, 'members_page'),
            'dashicons-id-alt',
            30
        );

        add_submenu_page(
            'club-membership',
            'Members',
            'Members',
            'manage_options',
            'club-membership',
            array($this, 'members_page')
        );

        add_submenu_page(
            'club-membership',
            'Member Lookup',
            'Member Lookup',
            'manage_options',
            'club-membership-lookup',
            array($this, 'member_lookup_page')
        );

        add_submenu_page(
            'club-membership',
            'Duplicate accounts',
            TeamOversight_Duplicates_Page::menu_title(),
            'manage_options',
            TeamOversight_Duplicates_Page::PAGE_SLUG,
            array('TeamOversight_Duplicates_Page', 'render_page')
        );

        add_submenu_page(
            'club-membership',
            'Membership History',
            'Membership History',
            'manage_options',
            'club-membership-history',
            array($this, 'membership_history_page')
        );

        // 1.78.0: the Ultimate Member account emails' wording (it used to sit on VVL Oversight > Emails).
        $account_emails_hook = add_submenu_page(
            'club-membership',
            'Account Emails',
            'Account Emails',
            'manage_options',
            TeamOversight_Account_Emails::PAGE_SLUG,
            array('TeamOversight_Account_Emails', 'render_page')
        );
        if ($account_emails_hook) {
            add_action('load-' . $account_emails_hook, array('TeamOversight_Account_Emails', 'load_page'));
        }

        // 2.1.0: the club calendar's settings and the club venue list (TeamOversight_Calendar, TeamOversight_Venues).
        if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'render_admin_page')) {
            add_submenu_page(
                'club-membership',
                'Calendar',
                'Calendar',
                'manage_options',
                'club-membership-calendar',
                array('TeamOversight_Calendar', 'render_admin_page')
            );
        }

        add_submenu_page(
            'club-membership',
            'Stats',
            'Stats',
            'manage_options',
            'club-membership-stats',
            array($this, 'stats_page')
        );

        add_submenu_page(
            'club-membership',
            'Logs',
            'Logs',
            'manage_options',
            'club-membership-logs',
            array($this, 'membership_logs_page')
        );

        // VVL competition machinery: teams, trials, assignments, fees.
        add_menu_page(
            'VVL Oversight',
            'VVL Oversight',
            'manage_options',
            'team-oversight',
            array($this, 'dashboard_page'),
            'dashicons-groups',
            31
        );

        add_submenu_page(
            'team-oversight',
            'Dashboard',
            'Dashboard',
            'manage_options',
            'team-oversight',
            array($this, 'dashboard_page')
        );

        add_submenu_page(
            'team-oversight',
            'Trial Applications',
            'Trial Applications',
            'manage_options',
            'team-oversight-trials',
            array($this, 'trials_page')
        );
        
        add_submenu_page(
            'team-oversight',
            'Team Assignments',
            'Team Assignments',
            'manage_options',
            'team-oversight-assignments',
            array($this, 'assignments_page')
        );
        
        add_submenu_page(
            'team-oversight',
            'Payment Management',
            'Payment Management',
            'manage_options',
            'team-oversight-invoices',
            array($this, 'invoices_page')
        );

        add_submenu_page(
            'team-oversight',
            'Player Readiness',
            'Player Readiness',
            'manage_options',
            'team-oversight-readiness',
            array($this, 'readiness_page')
        );

        add_submenu_page(
            'team-oversight',
            'Committee Access',
            'Committee Access',
            'manage_options',
            'team-oversight-committee',
            array('TeamOversight_Committee_Access', 'render_admin_page')
        );

        $emails_hook = add_submenu_page(
            'team-oversight',
            'Emails',
            'Emails',
            'manage_options',
            'team-oversight-emails',
            array($this, 'emails_page')
        );
        if ($emails_hook) {
            // 1.78.0: the page's forms post, run once, and redirect back (Post/Redirect/Get).
            add_action('load-' . $emails_hook, array($this, 'emails_load'));
        }

        add_submenu_page(
            'team-oversight',
            'Logs',
            'Logs',
            'manage_options',
            'team-oversight-logs',
            array($this, 'logs_page')
        );

        // Club Programs: casual programs (Mixed Dev etc.) with a
        // sub-page per configured program plus settings.
        $programs = TeamOversight_Programs::get_programs();
        $first_program = !empty($programs) ? key($programs) : '';

        add_menu_page(
            'Club Programs',
            'Club Programs',
            'manage_options',
            $first_program !== '' ? 'club-programs-' . $first_program : 'club-programs-settings',
            $first_program !== '' ? array($this, 'program_page') : array($this, 'program_settings_page'),
            'dashicons-calendar-alt',
            32
        );

        foreach ($programs as $program_key => $program) {
            add_submenu_page(
                $first_program !== '' ? 'club-programs-' . $first_program : 'club-programs-settings',
                $program['name'],
                $program['name'],
                'manage_options',
                'club-programs-' . $program_key,
                array($this, 'program_page')
            );
        }

        add_submenu_page(
            $first_program !== '' ? 'club-programs-' . $first_program : 'club-programs-settings',
            'Program Settings',
            'Settings',
            'manage_options',
            'club-programs-settings',
            array($this, 'program_settings_page')
        );
        
        add_submenu_page(
            'team-oversight',
            'Configuration',
            'Configuration',
            'manage_options',
            'team-oversight-fees',
            array($this, 'fees_page')
        );
        
        add_submenu_page(
            'team-oversight',
            'Import Data',
            'Import Data',
            'manage_options',
            'team-oversight-import',
            array($this, 'import_page')
        );
        
        add_submenu_page(
            'team-oversight',
            'Export Data',
            'Export Data',
            'manage_options',
            'team-oversight-export',
            array($this, 'export_page')
        );

        // A plain-English guide with the live settings, worked examples and
        // a fee calculator, all priced by the real engine (writes nothing).
        add_submenu_page(
            'team-oversight',
            'How it works',
            'How it works',
            'manage_options',
            TeamOversight_Help_Page::PAGE_SLUG,
            array('TeamOversight_Help_Page', 'render_page')
        );
    }
    
    public function enqueue_admin_scripts() {
        if (isset($_GET['page']) && (strpos($_GET['page'], 'team-oversight') !== false || strpos($_GET['page'], 'club-membership') !== false)) {
            wp_enqueue_style('team-oversight-admin', TEAM_OVERSIGHT_PLUGIN_URL . 'assets/admin.css', array(), TEAM_OVERSIGHT_VERSION);
            wp_enqueue_script('team-oversight-admin', TEAM_OVERSIGHT_PLUGIN_URL . 'assets/admin.js', array('jquery'), TEAM_OVERSIGHT_VERSION, true);
        }
    }
    
    public function dashboard_page() {
        global $wpdb;
        
        $seasons = $this->get_available_seasons('main');
        $current_season = $this->get_current_season();
        
        ?>
        <div class="wrap">
            <h1>VVL Oversight Dashboard</h1>
            
            <div class="season-filter">
                <label for="season-select">Season:</label>
                <select id="season-select" onchange="location.href=this.value;">
                    <?php foreach ($seasons as $season): ?>
                        <option value="<?php echo esc_url(admin_url('admin.php?page=team-oversight&season=' . $season)); ?>"
                                <?php selected($current_season, $season); ?>>
                            <?php echo esc_html($season); ?>
                        </option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <?php $this->render_team_summary_table($current_season); ?>
            <?php $this->render_coaches_table($current_season); ?>
            <?php $this->render_team_detail_table($current_season); ?>
        </div>
        <?php
    }
    
    public function members_page() {
        $members_page = new TeamOversight_Members_Page();
        $members_page->render_page();
    }

    public function membership_history_page() {
        $members_page = new TeamOversight_Members_Page();
        $members_page->render_history_page();
    }

    public function stats_page() {
        $stats_page = new TeamOversight_Stats_Page();
        $stats_page->render_page();
    }

    public function member_lookup_page() {
        $lookup = new TeamOversight_Member_Lookup();
        $lookup->render_page();
    }

    public function trials_page() {
        if (isset($_POST['action']) && $_POST['action'] === 'save_trial_settings') {
            $this->save_trial_settings();
        }

        if (isset($_POST['action']) && $_POST['action'] === 'finalise_selections') {
            $this->finalise_selections();
        }

        if (isset($_POST['action']) && in_array($_POST['action'], array('accept_trial', 'reject_trial', 'undo_trial', 'mark_trial_paid', 'waive_trial_fee', 'delete_trial', 'set_trial_registration', 'set_fee_cover', 'clear_fee_cover'), true)) {
            $this->process_trial_action();
        }

        $this->render_trials_table();
    }

    /**
     * Convert coach "Selected" verdicts into real team assignments + fee
     * invoices, and mark the applications accepted. Idempotent: existing
     * active assignments are skipped, so it can be run repeatedly as
     * coaches make late additions. From 2027 only offers the player has
     * accepted (as a coach recorded) are finalised; it never removes an
     * assignment, even when an acceptance is withdrawn afterwards.
     */
    private function finalise_selections() {
        if (!isset($_POST['finalise_nonce']) || !wp_verify_nonce($_POST['finalise_nonce'], 'finalise_selections')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        global $wpdb;
        $season = $this->get_current_season();

        // 2027+ (fee timeline): one start date for everyone this run
        // places, checked before anything is inserted (a date after the
        // late-join cutoff refuses the whole run).
        $start = null;
        if (TeamOversight_Fees::timeline_applies($season)) {
            $start = isset($_POST['finalise_start_date']) ? sanitize_text_field(wp_unslash($_POST['finalise_start_date'])) : current_time('Y-m-d');
            $invalid = TeamOversight_Fee_Timeline::validate_start($season, $start);
            if ($invalid !== null) {
                echo '<div class="notice notice-error"><p><strong>Nothing was finalised.</strong> ' . esc_html($invalid) . '</p></div>';
                return;
            }
        }

        // One Finalise per season at a time: two admins (or a second click
        // while the first run is still going) must not both pass the
        // "already on the team?" check and insert a player twice. Same
        // pattern as trial submissions — if the database can't do named
        // locks, run unlocked rather than fail.
        $lock = substr('murvc_finalise_' . $wpdb->prefix . intval($season), 0, 64);
        $got_lock = $wpdb->get_var($wpdb->prepare("SELECT GET_LOCK(%s, 10)", $lock));
        if ($got_lock !== null && intval($got_lock) !== 1) {
            echo '<div class="notice notice-warning"><p>Another Finalise for ' . esc_html($season) . ' is still running. Wait a moment, then reload this page and check before running it again.</p></div>';
            return;
        }
        $this->run_finalise_selections($season, $start);
        if ($got_lock !== null) {
            $wpdb->query($wpdb->prepare("SELECT RELEASE_LOCK(%s)", $lock));
        }
    }

    /**
     * Finalise's work, run while holding the season's Finalise lock.
     * $start (2027+, already validated): the start date of every place
     * this run adds, through TeamOversight_Fee_Timeline::add_stretches().
     */
    private function run_finalise_selections($season, $start = null) {
        global $wpdb;

        // From 2027 a Selected / Training Only verdict is an offer: players
        // are placed automatically when they lock in, and Finalise places
        // only locked-in offers whose placement failed (offer_accepted = 1 is
        // the locked-in mirror). Earlier seasons finalise every Selected /
        // Training Only verdict, as before.
        $needs_acceptance = TeamOversight_Coach_Portal::offer_acceptance_applies($season);

        // An offer still out (awaiting approval, sent or accepted) is never
        // placed here: the player is placed when they lock in.
        // The same condition is on both button counts (render_trials_table()).
        $selected = $wpdb->get_results($wpdb->prepare("
            SELECT s.application_id, s.team, s.status, a.user_id, a.email, a.trial_number, a.name
            FROM {$wpdb->prefix}team_trial_selections s
            JOIN {$wpdb->prefix}trial_applications a ON a.id = s.application_id
            WHERE s.status IN ('selected', 'training_only')
                AND a.season = %s
                AND a.application_status IN ('pending', 'accepted')
                " . ($needs_acceptance ? 'AND s.offer_accepted = 1' . self::finalise_offer_guard_sql() : '') . "
            ORDER BY s.application_id, s.team
        ", $season));

        // Coaches can select applicants who haven't paid their trial fee yet
        // (so late applicants can trial). Those stay out of finalisation
        // until paid — but say so, rather than skipping them silently.
        $unpaid_selected = $wpdb->get_col($wpdb->prepare("
            SELECT DISTINCT CONCAT('#', a.trial_number, ' ', a.name)
            FROM {$wpdb->prefix}team_trial_selections s
            JOIN {$wpdb->prefix}trial_applications a ON a.id = s.application_id
            WHERE s.status IN ('selected', 'training_only')
                AND a.season = %s
                AND a.application_status IN ('awaiting_payment', 'expired')
            ORDER BY a.trial_number
        ", $season));
        if (!empty($unpaid_selected)) {
            echo '<div class="notice notice-warning"><p><strong>' . count($unpaid_selected) . ' selected player' . (count($unpaid_selected) === 1 ? ' has' : 's have') . ' not paid the trial fee and ' . (count($unpaid_selected) === 1 ? 'was' : 'were') . ' not finalised:</strong> '
                . esc_html(implode(', ', $unpaid_selected))
                . '. They\'ll finalise on the next run once paid — or use <em>Mark as Paid</em> below if they paid another way.</p></div>';
        }

        // Where the offers it leaves alone are up to is shown by the Trial
        // Applications page, which renders straight after this on every load
        // (report_offers_summary()).

        if (empty($selected)) {
            $none_text = $needs_acceptance ? 'No locked-in players are waiting to be placed for ' : 'No confirmed coach selections to finalise for ';
            echo '<div class="notice notice-info"><p>' . $none_text . esc_html($season) . '.</p></div>';
            return;
        }

        $by_app = array();
        foreach ($selected as $row) {
            $by_app[$row->application_id]['user_id'] = intval($row->user_id);
            $by_app[$row->application_id]['email'] = $row->email;
            $by_app[$row->application_id]['label'] = '#' . intval($row->trial_number) . ' ' . $row->name;
            $by_app[$row->application_id]['teams'][] = array(
                'team' => $row->team,
                // Training Only verdicts finalise as training-only members
                // (and pick up the cheaper training-only fee automatically).
                'role' => $row->status === 'training_only' ? 'training_only' : 'playing_member',
            );
        }

        $fees = new TeamOversight_Fees();
        $released = TeamOversight_Fees::fees_released($season);
        $assignments_created = 0;
        $invoices_created = 0;
        $invoices_repriced = 0;
        $manual_kept = 0;
        $not_invoiced = array();
        $role_differs = array();
        // 2027+: new places go through the fee timeline's add_stretches()
        // from the run's start date (already checked against the cutoff).
        $timeline = TeamOversight_Fees::timeline_applies($season) && $start !== null;
        $not_placed = array();

        foreach ($by_app as $application_id => $info) {
            // Match the person by account as well as email, so a playing
            // row stored under an older email isn't duplicated.
            $uid = $info['user_id'] > 0 ? $info['user_id'] : TeamOversight_Fees::resolve_user_id($info['email']);
            $created_for_app = false;
            $placed_teams = $info['teams'];
            if ($timeline) {
                // One call per application: a team they already hold (an
                // open place, or one covering the start) is skipped, so a
                // re-run adds nothing; an existing role is never changed
                // (a verdict that differs is listed); one re-price, only
                // when it added a place or they have no invoice yet.
                $placed = TeamOversight_Fee_Timeline::add_stretches(array('user_id' => $uid > 0 ? $uid : 0, 'email' => $info['email']), $season, $info['teams'], $start, 'finalise');
                $assignments_created += intval($placed['added']);
                foreach ($placed['skipped'] as $skip) {
                    if ($skip['existing_role'] !== $skip['role']) {
                        $role_differs[] = $info['label'] . ' — ' . $skip['team'] . ': verdict '
                            . ($skip['role'] === 'training_only' ? 'Training Only' : 'Selected')
                            . ', assignment ' . TeamOversight_Fees::role_label($skip['existing_role']);
                    }
                }
                $conflicted = array();
                foreach ($placed['conflicts'] as $conflict) {
                    $not_placed[] = $info['label'] . ' — ' . $conflict['team'] . ': ' . $conflict['message'];
                    $conflicted[] = $conflict['team'];
                }
                if (!$placed['ok'] && empty($placed['conflicts'])) {
                    $not_placed[] = $info['label'] . ': ' . $placed['error'];
                }
                if ($placed['invoiced']) {
                    $invoices_created++;
                } elseif ($placed['repriced']) {
                    $invoices_repriced++;
                } elseif ($placed['manual_kept']) {
                    $manual_kept++; // set with Edit Fee: kept, the calculation logged
                }
                if ($placed['not_priced']) {
                    $not_invoiced[] = $info['label'];
                }
                if (!$placed['ok']) {
                    continue; // nothing placed or held: the application stays as it was
                }
                $placed_teams = array_values(array_filter($info['teams'], function ($t) use ($conflicted) {
                    return !in_array($t['team'], $conflicted, true);
                }));
            } else {
            foreach ($info['teams'] as $team_entry) {
                // Only a playing assignment blocks creation — someone already
                // on the team as coach/manager can still be added as a player.
                $existing_roles = $wpdb->get_col($wpdb->prepare("
                    SELECT role FROM {$wpdb->prefix}team_assignments
                    WHERE (email = %s OR (user_id > 0 AND user_id = %d)) AND season = %s AND team = %s AND is_active = 1
                        AND role IN ('playing_member', 'training_only')
                ", $info['email'], $uid, $season, $team_entry['team']));

                if (empty($existing_roles)) {
                    $inserted = $wpdb->insert(
                        $wpdb->prefix . 'team_assignments',
                        array(
                            'user_id' => $uid > 0 ? $uid : 0,
                            'email' => $info['email'],
                            'season' => $season,
                            'team' => $team_entry['team'],
                            'role' => $team_entry['role'],
                            'registration_status' => 'active',
                            // The site's date, not the server's UTC one
                            // (yesterday until late morning in Melbourne).
                            'start_date' => current_time('Y-m-d'),
                            'is_active' => 1
                        ),
                        array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d')
                    );
                    if ($inserted) {
                        $assignments_created++;
                        $created_for_app = true;
                    }
                } elseif (!in_array($team_entry['role'], $existing_roles, true)) {
                    // The verdict changed after an earlier Finalise (or an
                    // admin changed the role). Never overwrite a role
                    // silently — name it so an admin can decide.
                    $role_differs[] = $info['label'] . ' — ' . $team_entry['team'] . ': verdict '
                        . ($team_entry['role'] === 'training_only' ? 'Training Only' : 'Selected')
                        . ', assignment ' . TeamOversight_Fees::role_label($existing_roles[0]);
                }
            }

            // Invoice only when this run put them on a team, or they have no
            // invoice yet (e.g. no fee could be worked out last time). Anyone
            // else is unchanged since the last run. A fee an admin set with
            // Edit Fee is kept even when it is re-priced here (fee_overridden;
            // the calculated amount is logged). The invoice is looked up
            // under the application's account too (its current email, as
            // Undo Assignment does), so an application made under an older
            // email still finds it.
            $fee_email = $info['email'];
            $fee_account = $uid > 0 ? get_userdata($uid) : false;
            if ($fee_account && $fee_account->user_email) {
                $fee_email = $fee_account->user_email;
            }
            $fee_uid = TeamOversight_Fees::resolve_user_id($fee_email);
            $had_invoice = $wpdb->get_var($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_invoices
                WHERE (user_id = %d OR user_id = %d OR email = %s OR email = %s) AND season = %s
            ", $fee_uid, $uid, $fee_email, $info['email'], $season));
            if ($created_for_app || !$had_invoice) {
                // No invoice anywhere: bill under the account's email, which
                // finds every row of theirs. An existing one is re-priced as
                // it always was.
                if ($fees->generate_invoice($had_invoice ? $info['email'] : $fee_email, $season)) {
                    if ($had_invoice && $fees->last_kept_manual()) {
                        $manual_kept++; // set with Edit Fee: kept, the calculation logged
                    } elseif ($had_invoice) {
                        $invoices_repriced++;
                    } else {
                        $invoices_created++;
                    }
                } elseif ($released && !$had_invoice) {
                    // Released, on a team, and still no fee: the matrix has
                    // no amount for their class/role. Before release, false
                    // is expected — they're invoiced on the release date.
                    $not_invoiced[] = $info['label'];
                }
            }
            }

            $assigned_tokens = array_map(function ($t) {
                return $t['team'] . ($t['role'] === 'training_only' ? ' (T/O)' : '');
            }, $placed_teams);
            if ($needs_acceptance) {
                // Finalise never undoes: a team placed by an earlier run
                // whose offer is no longer locked in stays listed (its
                // assignment is still there), so Undo Assignment still finds it.
                $this_run = array_map(function ($t) {
                    return $t['team'];
                }, $info['teams']);
                $placed = $wpdb->get_var($wpdb->prepare("
                    SELECT assigned_team FROM {$wpdb->prefix}trial_applications
                    WHERE id = %d AND application_status = 'accepted'
                ", $application_id));
                foreach (TeamOversight_Trials::parse_assigned_team($placed) as $earlier) {
                    if (!in_array($earlier['code'], $this_run, true)) {
                        $assigned_tokens[] = $earlier['code'] . ($earlier['training_only'] ? ' (T/O)' : '');
                    }
                }
            }

            $wpdb->update(
                $wpdb->prefix . 'trial_applications',
                array(
                    'application_status' => 'accepted',
                    'assigned_team' => implode(', ', $assigned_tokens)
                ),
                array('id' => $application_id),
                array('%s', '%s'),
                array('%d')
            );
        }

        if ($released) {
            $invoice_note = $invoices_created . ' invoice(s) created' . ($invoices_repriced ? ', ' . $invoices_repriced . ' re-priced' : '')
                . ($manual_kept ? ', ' . $manual_kept . ' fee(s) set with Edit Fee kept as they are' : '');
        } else {
            $invoice_note = 'no invoices yet (' . esc_html($season) . ' fees are released on ' . esc_html(date('j M Y', strtotime(TeamOversight_Fees::get_fee_release_date($season)))) . ', when everyone on a team is invoiced)';
        }
        echo '<div class="notice notice-success"><p>Finalised ' . count($by_app) . ' application(s): ' . $assignments_created . ' new team assignment(s) created'
            . ($timeline ? ' (starting ' . esc_html(TeamOversight_Fee_Timeline::format_date($start)) . ')' : '')
            . ', ' . $invoice_note . ', applications marked accepted.</p></div>';

        if (!empty($not_placed)) {
            echo '<div class="notice notice-warning"><p><strong>' . count($not_placed) . ' place' . (count($not_placed) === 1 ? ' was' : 's were') . ' not added:</strong> '
                . esc_html(implode('; ', $not_placed))
                . '. Fix the dates on the person\'s Fee timeline (Member Lookup), then run Finalise again.</p></div>';
        }

        if (!empty($not_invoiced)) {
            echo '<div class="notice notice-warning"><p><strong>' . count($not_invoiced) . ' player' . (count($not_invoiced) === 1 ? ' was' : 's were') . ' put on teams but not invoiced</strong> — no ' . esc_html($season) . ' fee could be worked out (no fee matrix amount for their fee class and role): '
                . esc_html(implode(', ', $not_invoiced))
                . '. Fill in the ' . esc_html($season) . ' fee matrix on <a href="' . esc_url(admin_url('admin.php?page=team-oversight-fees&season=' . $season)) . '">Configuration</a>, then run Finalise again to invoice them.</p></div>';
        }

        if (!empty($role_differs)) {
            echo '<div class="notice notice-warning"><p><strong>' . count($role_differs) . ' coach verdict' . (count($role_differs) === 1 ? ' differs' : 's differ') . ' from the player\'s existing team role</strong> — Finalise never changes an existing role: '
                . esc_html(implode('; ', $role_differs))
                . ($timeline
                    ? '. If the verdict is right, use Change role or team from [date] on the person\'s Fee timeline (Member Lookup; the fee is re-priced); otherwise ask the coach to update the verdict.</p></div>'
                    : '. If the verdict is right, change the role on <a href="' . esc_url(admin_url('admin.php?page=team-oversight-assignments&season=' . $season)) . '">Team Assignments</a> (the fee is re-priced); otherwise ask the coach to update the verdict.</p></div>');
        }
    }

    /**
     * Finalise's offer condition (2027 on), for its $selected query and both
     * button counts: a locked-in offer behind the verdict
     * (TeamOversight_Offers::finalise_guard_sql(), the one place that reads
     * team_offers for it).
     */
    private static function finalise_offer_guard_sql() {
        return class_exists('TeamOversight_Offers') ? TeamOversight_Offers::finalise_guard_sql('s') : '';
    }

    /**
     * The Trial Applications notice for the offer flow: counts by state with
     * a link to the Offers page, and a warning for each thing that needs a
     * person (locked-in players the club has not placed, pricing errors, a
     * deposit waiting for the treasurer). The problem lines are read live, so
     * they clear when fixed.
     */
    private function report_offers_summary($season) {
        $counts = TeamOversight_Offers::counts_by_state($season);
        $parts = array();
        $labels = array(
            TeamOversight_Offers::AWAITING => 'awaiting committee approval',
            TeamOversight_Offers::SENT => 'sent, waiting for a reply',
            TeamOversight_Offers::ACCEPTED => 'accepted, deposit due',
            TeamOversight_Offers::LOCKED_IN => 'locked in',
        );
        foreach ($labels as $state => $text) {
            if (!empty($counts[$state])) {
                $parts[] = intval($counts[$state]) . ' ' . $text;
            }
        }
        $link = class_exists('TeamOversight_Offers_Admin')
            ? ' <a href="' . esc_url(TeamOversight_Offers_Admin::page_url(array('tab' => 'approve', 'season' => $season))) . '">Open the Offers page</a>.'
            : '';
        echo '<div class="notice notice-info"><p><strong>Offers for ' . esc_html($season) . ':</strong> '
            . ($parts ? esc_html(implode(', ', $parts)) : 'none yet')
            . '. Players are placed on their team automatically when they lock in (accept the offer and pay the deposit); Finalise is the retry for any whose placement failed.' . $link . '</p></div>';
        if (class_exists('TeamOversight_Offers_Admin')) {
            foreach (TeamOversight_Offers_Admin::problems($season) as $problem) {
                echo '<div class="notice notice-warning"><p><strong>Needs attention:</strong> ' . esc_html($problem['text'])
                    . ' <a href="' . esc_url(TeamOversight_Offers_Admin::page_url(array('tab' => $problem['tab'], 'season' => $season))) . '">Open</a>'
                    . '</p></div>';
            }
        }
    }


    private function save_trial_settings() {
        if (!isset($_POST['trial_settings_nonce']) || !wp_verify_nonce($_POST['trial_settings_nonce'], 'save_trial_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        $product_id = intval($_POST['trial_fee_product']);
        update_option(TeamOversight_Trials::FEE_PRODUCT_OPTION, $product_id);
        // 1.93.0: the Youth State League trial fee. A page drawn before 1.93.0 posts no such field: leave it as it is.
        if (isset($_POST['trial_fee_product_ysl'])) {
            update_option(TeamOversight_Trials::YSL_FEE_PRODUCT_OPTION, intval($_POST['trial_fee_product_ysl']));
        }

        $training_url = isset($_POST['training_info_url']) ? esc_url_raw(trim($_POST['training_info_url'])) : '';
        update_option('team_oversight_training_info_url', $training_url);

        $open_seasons = array();
        if (!empty($_POST['open_seasons']) && is_array($_POST['open_seasons'])) {
            foreach ($_POST['open_seasons'] as $s) {
                if (preg_match('/^\d{4}$/', $s)) {
                    $open_seasons[] = $s;
                }
            }
        }
        update_option('team_oversight_trial_open_seasons', $open_seasons);

        if (empty($open_seasons)) {
            echo '<div class="notice notice-warning"><p>Trial settings saved — <strong>applications are CLOSED for all seasons</strong>. The trial form shows a closed notice (existing applicants still see their trial number and status).</p></div>';
        } else {
            echo '<div class="notice notice-success"><p>Trial settings saved — accepting applications for <strong>' . esc_html(implode(', ', $open_seasons)) . '</strong>' . ($product_id ? ' (fee product active)' : ' (no fee — applications submit directly)') . '.</p></div>';
        }
    }

    /**
     * Seasons an admin can open trials for / configure: everything the
     * data knows about plus explicitly created future seasons, current
     * year onward.
     */
    /**
     * The products a trial fee can be (1.93.0): published simple products and
     * the published variations of published variable products, id => label,
     * by name. A variable, grouped or external product itself is left out: it
     * can't go in the cart as a fee.
     */
    private function trial_fee_product_choices() {
        $choices = array();
        $products = get_posts(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'numberposts' => 500,
            'orderby' => 'title',
            'order' => 'ASC',
            'tax_query' => array(array('taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array('variable', 'grouped', 'external'), 'operator' => 'NOT IN')),
        ));
        foreach ($products as $post) {
            $choices[$post->ID] = $post->post_title . ' (#' . $post->ID . ')';
        }
        $variable_ids = get_posts(array(
            'post_type' => 'product',
            'post_status' => 'publish',
            'numberposts' => 500,
            'fields' => 'ids',
            'tax_query' => array(array('taxonomy' => 'product_type', 'field' => 'slug', 'terms' => array('variable'))),
        ));
        if ($variable_ids) {
            $variations = get_posts(array(
                'post_type' => 'product_variation',
                'post_status' => 'publish',
                'post_parent__in' => $variable_ids,
                'numberposts' => 1000,
                'orderby' => 'title',
                'order' => 'ASC',
            ));
            foreach ($variations as $post) {
                $choices[$post->ID] = $post->post_title . ' (#' . $post->ID . ')';
            }
        }
        asort($choices, SORT_NATURAL | SORT_FLAG_CASE);
        return $choices;
    }

    private function get_trial_setting_seasons() {
        $seasons = array_map('strval', $this->get_available_seasons('main'));
        $created = get_option('team_oversight_created_seasons', array());
        if (is_array($created)) {
            $seasons = array_merge($seasons, array_map('strval', $created));
        }
        $seasons = array_values(array_unique(array_filter($seasons, function ($s) {
            return intval($s) >= intval(date('Y'));
        })));
        sort($seasons);
        return $seasons;
    }
    
    public function assignments_page() {
        if (isset($_POST['action']) && $_POST['action'] === 'add_assignment') {
            $this->save_team_assignment();
        }
        
        $this->render_assignments_table();
    }
    
    public function invoices_page() {
        if (isset($_POST['action']) && $_POST['action'] === 'save_payment_settings') {
            $this->save_payment_settings();
        }

        // 1.77.0: things from the offers flow a person has to put right (a
        // deposit that arrived after an offer ended, a payment that could
        // not be applied, a fee that could not be set). Like the refund
        // banner, each stays listed for 30 days whether or not it has been
        // dealt with; the Offers page lists the current problems.
        if (class_exists('TeamOversight_Offers_Admin')) {
            TeamOversight_Log::render_alert_notice(
                array('offer_alert'),
                'Offer and deposit alerts in the last 30 days. Each one stays on this list whether or not it has been dealt with: the Offers page shows what still needs attention right now.'
            );
        }

        $this->render_invoices_table();
    }

    /**
     * A dashboard that loads fast and says something useful: remove the
     * widgets that run slow report queries or phone home, add a club
     * overview built from the plugin's own (indexed, local) tables.
     */
    public function customise_dashboard() {
        if (!current_user_can('manage_options')) {
            return;
        }

        remove_meta_box('dashboard_primary', 'dashboard', 'side');          // WP news — remote HTTP
        remove_meta_box('dashboard_quick_press', 'dashboard', 'side');
        remove_meta_box('dashboard_recent_drafts', 'dashboard', 'side');
        remove_meta_box('dashboard_recent_comments', 'dashboard', 'normal');
        remove_meta_box('dashboard_activity', 'dashboard', 'normal');
        remove_meta_box('woocommerce_dashboard_status', 'dashboard', 'normal'); // heavy report queries
        remove_meta_box('wc_admin_dashboard_setup', 'dashboard', 'normal');
        remove_meta_box('itsec_dashboard_widget', 'dashboard', 'normal');

        wp_add_dashboard_widget('murvc_club_overview', 'MURVC Club Overview', array($this, 'render_dashboard_widget'));

        // Float our widget to the top of the main column.
        global $wp_meta_boxes;
        if (isset($wp_meta_boxes['dashboard']['normal']['core']['murvc_club_overview'])) {
            $ours = $wp_meta_boxes['dashboard']['normal']['core']['murvc_club_overview'];
            unset($wp_meta_boxes['dashboard']['normal']['core']['murvc_club_overview']);
            $wp_meta_boxes['dashboard']['normal']['core'] = array_merge(
                array('murvc_club_overview' => $ours),
                $wp_meta_boxes['dashboard']['normal']['core']
            );
        }
    }

    public function render_dashboard_widget() {
        global $wpdb;

        $today = current_time('Y-m-d');
        $year = wp_date('Y');
        $next = strval(intval($year) + 1);

        $members = intval($wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT user_id) FROM {$wpdb->prefix}team_memberships
            WHERE start_date <= %s AND end_date >= %s
        ", $today, $today)));

        $invoices = $wpdb->get_results("
            SELECT *, UNIX_TIMESTAMP(created_date) AS created_ts
            FROM {$wpdb->prefix}team_invoices WHERE outstanding_amount > 0
        ");
        // Each invoice on its own season's schedule (2027+: the player's
        // own window), preloaded so the tiles cost the same queries however
        // many invoices there are.
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);
        $outstanding_total = 0;
        $overdue_total = 0;
        $overdue_people = 0;
        foreach ($invoices as $invoice) {
            $outstanding_total += floatval($invoice->outstanding_amount);
            $overdue = TeamOversight_Payments::invoice_overdue($invoice);
            if ($overdue >= 1) {
                $overdue_total += $overdue;
                $overdue_people++;
            }
        }

        $pending_trials = intval($wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*) FROM {$wpdb->prefix}trial_applications
            WHERE season IN (%s, %s) AND application_status IN ('pending', 'awaiting_payment')
        ", $year, $next)));

        $selected = intval($wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT COALESCE(NULLIF(user_id, 0), email)) FROM {$wpdb->prefix}team_assignments
            WHERE season IN (%s, %s) AND is_active = 1
        ", $year, $next)));

        $recent = $wpdb->get_results("
            SELECT l.event_type, l.message, l.created_date, u.display_name
            FROM {$wpdb->prefix}team_activity_log l
            LEFT JOIN {$wpdb->users} u ON u.ID = l.subject_user_id
            ORDER BY l.id DESC LIMIT 6
        ");
        $type_labels = TeamOversight_Log::get_types();

        $tiles = array(
            array(admin_url('admin.php?page=club-membership'), number_format($members), 'Current members'),
            array(admin_url('admin.php?page=team-oversight-invoices'), '$' . number_format($outstanding_total, 0), 'Fees outstanding'),
            array(admin_url('admin.php?page=team-oversight-invoices'), $overdue_people . ' / $' . number_format($overdue_total, 0), 'Overdue people / amount'),
            array(admin_url('admin.php?page=team-oversight-trials'), number_format($pending_trials), 'Trial apps awaiting action'),
            array(admin_url('admin.php?page=team-oversight-assignments'), number_format($selected), 'People on teams (' . $year . '/' . $next . ')'),
        );
        // 1.77.0: the committee's queue (the Offers page is always in the
        // menu since 1.79.0). The count is the badge's own option; only when
        // something is waiting does one grouped query pick the season the
        // tile opens (1.79.1: the oldest season with requests waiting).
        if (class_exists('TeamOversight_Offers_Admin')) {
            $offer_args = array('tab' => 'approve');
            if (TeamOversight_Offers::pending_count() > 0) {
                $offer_args['season'] = TeamOversight_Offers_Admin::default_season();
            }
            array_splice($tiles, 4, 0, array(array(
                TeamOversight_Offers_Admin::page_url($offer_args),
                number_format(TeamOversight_Offers::pending_count()),
                'Offers awaiting approval',
            )));
        }

        ?>
        <div style="display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 12px;">
            <?php foreach ($tiles as $tile): ?>
                <a href="<?php echo esc_url($tile[0]); ?>" style="flex: 1; min-width: 105px; text-decoration: none; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 6px; padding: 10px 12px; text-align: center;">
                    <div style="font-size: 20px; font-weight: 600; color: #1d2327;"><?php echo esc_html($tile[1]); ?></div>
                    <div style="font-size: 11px; color: #646970;"><?php echo esc_html($tile[2]); ?></div>
                </a>
            <?php endforeach; ?>
        </div>

        <?php if (!empty($recent)): ?>
            <strong style="font-size: 12px;">Latest activity</strong>
            <ul style="margin: 6px 0 12px 0;">
                <?php foreach ($recent as $row): ?>
                    <li style="font-size: 12px; margin-bottom: 3px; color: #50575e;">
                        <span style="color: #999;"><?php echo esc_html(date('j M', strtotime($row->created_date))); ?></span>
                        <?php echo esc_html(isset($type_labels[$row->event_type]) ? $type_labels[$row->event_type] : $row->event_type); ?><?php echo $row->display_name ? ' — ' . esc_html($row->display_name) : ''; ?>:
                        <?php echo esc_html(mb_strimwidth($row->message, 0, 70, '…')); ?>
                    </li>
                <?php endforeach; ?>
            </ul>
        <?php endif; ?>

        <p style="margin: 0;">
            <?php
            $links = array(
                'Members' => 'club-membership',
                'Payments' => 'team-oversight-invoices',
                'Trials' => 'team-oversight-trials',
                'Readiness' => 'team-oversight-readiness',
                'Stats' => 'club-membership-stats',
                'Emails' => 'team-oversight-emails',
                'Logs' => 'team-oversight-logs',
            );
            $out = array();
            foreach ($links as $label => $slug) {
                $out[] = '<a href="' . esc_url(admin_url('admin.php?page=' . $slug)) . '">' . esc_html($label) . '</a>';
            }
            echo implode(' &middot; ', $out);
            ?>
        </p>
        <?php
    }

    public function logs_page() {
        TeamOversight_Log::render_admin_page('vvl');
    }

    public function program_page() {
        $page = isset($_GET['page']) ? sanitize_key($_GET['page']) : '';
        $program_key = str_replace('club-programs-', '', $page);
        $programs = new TeamOversight_Programs();
        $programs->render_admin_page($program_key);
    }

    public function program_settings_page() {
        $programs = new TeamOversight_Programs();
        $programs->render_settings_page();
    }

    public function membership_logs_page() {
        TeamOversight_Log::render_admin_page('membership');
    }

    /** The Emails page's tabs: slug => label. */
    private function emails_tabs() {
        return array(
            'overview' => 'Overview',
            'reminders' => 'Fee reminders',
            'trials' => 'Trial applicants',
            'offers' => 'Offers and selection',
        );
    }

    private function emails_tab() {
        $tab = isset($_GET['tab']) && is_string($_GET['tab']) ? sanitize_key(wp_unslash($_GET['tab'])) : '';
        return isset($this->emails_tabs()[$tab]) ? $tab : 'overview';
    }

    /** The tab a POST action belongs to (where the page returns after it). */
    private function emails_tab_for_action($action) {
        if (in_array($action, array('save_email_settings', 'send_test_reminder', 'preview_overdue_reminders', 'send_overdue_reminders'), true)) {
            return 'reminders';
        }
        if (in_array($action, array('save_trial_email_settings', 'send_test_trial_emails'), true)) {
            return 'trials';
        }
        if ($action === 'save_sender_settings') {
            return 'overview';
        }
        return 'offers';
    }

    /**
     * load-{page} (1.78.0): run the page's POST action once, keep what it
     * printed and redirect back (Post/Redirect/Get), so refreshing never sends
     * the test emails again or saves twice. Every action still checks its own
     * nonce and manage_options.
     */
    public function emails_load() {
        $action = (isset($_POST['action']) && is_string($_POST['action'])) ? sanitize_key(wp_unslash($_POST['action'])) : '';
        if ($action === '') {
            return;
        }
        $offer_actions = class_exists('TeamOversight_Offer_Emails') ? TeamOversight_Offer_Emails::SETTINGS_ACTIONS : array();
        $known = array('save_email_settings', 'save_sender_settings', 'send_test_reminder', 'preview_overdue_reminders', 'send_overdue_reminders', 'save_trial_email_settings', 'send_test_trial_emails');
        if (!in_array($action, $known, true) && !in_array($action, $offer_actions, true)) {
            return;
        }
        ob_start();
        switch ($action) {
            case 'save_email_settings':
                $this->save_email_settings();
                break;
            case 'save_sender_settings':
                $this->save_sender_settings();
                break;
            case 'send_test_reminder':
                $this->send_test_reminder();
                break;
            case 'preview_overdue_reminders':
            case 'send_overdue_reminders':
                $this->run_overdue_reminders($action === 'preview_overdue_reminders');
                break;
            case 'save_trial_email_settings':
                TeamOversight_Trial_Emails::save_admin_settings();
                break;
            case 'send_test_trial_emails':
                TeamOversight_Trial_Emails::send_test_emails();
                break;
            default:
                TeamOversight_Offer_Emails::handle_settings_post();
        }
        set_transient('murvc_emails_flash_' . get_current_user_id(), ob_get_clean(), 300);
        $tab = $this->emails_tab_for_action($action);
        $anchor = '';
        if ($tab === 'offers') {
            $anchor = array('save_offer_terms' => '#offer-terms', 'save_offer_links' => '#offer-pages', 'create_offer_page' => '#offer-pages', 'save_offer_wording' => '#offer-wording', 'reset_offer_wording' => '#offer-wording')[$action] ?? '#offer-emails';
        }
        wp_safe_redirect(admin_url('admin.php?page=team-oversight-emails&tab=' . $tab) . $anchor);
        exit;
    }

    /** Print (once) what the last handled POST printed. */
    private function emails_flash() {
        $key = 'murvc_emails_flash_' . get_current_user_id();
        $flash = get_transient($key);
        if (is_string($flash) && $flash !== '') {
            delete_transient($key);
            echo $flash; // built from escaped notices by the handlers above
        }
    }

    public function emails_page() {
        if (!current_user_can('manage_options')) {
            wp_die(esc_html('You do not have permission to view this page.'), '', array('response' => 403));
        }
        $tab = $this->emails_tab();
        ?>
        <div class="wrap">
            <h1>Emails</h1>
            <?php
            $this->emails_flash();
            // The email-permission buttons redirect back here with a flash notice.
            if (class_exists('TeamOversight_Offer_Emails')) {
                TeamOversight_Offer_Emails::handle_settings_post();
            }
            ?>
            <h2 class="nav-tab-wrapper" style="margin-top: 10px;">
                <?php foreach ($this->emails_tabs() as $slug => $label): ?>
                    <a class="nav-tab<?php echo $slug === $tab ? ' nav-tab-active' : ''; ?>" href="<?php echo esc_url(admin_url('admin.php?page=team-oversight-emails&tab=' . $slug)); ?>"><?php echo esc_html($label); ?></a>
                <?php endforeach; ?>
            </h2>
            <?php
            switch ($tab) {
                case 'reminders':
                    $this->render_emails_reminders();
                    break;
                case 'trials':
                    TeamOversight_Trial_Emails::render_admin_section();
                    break;
                case 'offers':
                    if (class_exists('TeamOversight_Offer_Emails')) {
                        TeamOversight_Offer_Emails::render_settings_section();
                    }
                    break;
                default:
                    $this->render_emails_overview();
            }
            ?>
        </div>
        <?php
    }

    /** The Overview tab: the shared Sender box, what switches an email on or off, and one table of every email the site sends. */
    private function render_emails_overview() {
        $rows = TeamOversight_Email::catalogue();
        $groups = array();
        foreach ($rows as $row) {
            $groups[$row['group']][] = $row;
        }
        ?>
        <p class="description" style="max-width: 900px;">Every email the club sends from this website: who gets it, when it goes, what switches it on or off, and where its words are edited. They all share one club look (the logo, the program above the heading, your message and the same footer).</p>

        <div id="sender" style="background: #fff; border: 1px solid #ccd0d4; padding: 15px; margin: 15px 0; max-width: 900px;">
            <h2 style="margin-top: 0;">Sender</h2>
            <form method="post">
                <p style="display: flex; gap: 10px; flex-wrap: wrap;">
                    <label style="flex: 1; min-width: 160px;"><strong>From name</strong><br>
                        <input type="text" name="email_from_name" value="<?php echo esc_attr(get_option(TeamOversight_Payments::EMAIL_FROM_NAME_OPTION)); ?>" placeholder="MURVC" style="width: 100%;">
                    </label>
                    <label style="flex: 1.4; min-width: 220px;"><strong>From address</strong><br>
                        <input type="email" name="email_from" value="<?php echo esc_attr(get_option(TeamOversight_Payments::EMAIL_FROM_OPTION)); ?>" placeholder="<?php echo esc_attr(get_option('woocommerce_email_from_address', get_option('admin_email'))); ?>" style="width: 100%;">
                    </label>
                    <label style="flex: 1.4; min-width: 220px;"><strong>Reply-To (fee reminders)</strong><br>
                        <input type="email" name="email_replyto" value="<?php echo esc_attr(get_option(TeamOversight_Payments::EMAIL_REPLYTO_OPTION)); ?>" placeholder="treasurer@renegades.com.au" style="width: 100%;">
                    </label>
                </p>
                <p style="margin: 0 0 8px;"><label><strong>Club contact for offers</strong><br>
                    <input type="email" name="offer_contact" value="<?php echo esc_attr(get_option(TeamOversight_Offers::CONTACT_OPTION, '')); ?>" placeholder="<?php echo esc_attr((string) TeamOversight_Trial_Emails::get_reply_to()); ?>" style="width: 320px;">
                </label>
                <span class="description" style="display: block;">The address a player is pointed to when they can't pay online or have lost an email: write <code>{club_contact}</code> in any offer wording (Offers and selection tab, Offer wording) and it becomes this address. Blank = the trial applications address shown.</span></p>
                <p class="description">The From name and address are used by <strong>every</strong> email in the table below that this website sends: the fee reminders, the trial emails, the offer emails, the coaches' notices and club mailouts (Ultimate Member's account emails use Ultimate Member's own From). From must be an address the site's mail account may send as; otherwise the mail service swaps in its own address. Leave From blank for the site's default sender. Reply-To here is for the fee reminders, and for a club mailout that has no Reply-To of its own: trial emails have their own (Trial applicants tab), offer emails reply to the team's coach, and so does the "not selected" email (the coach who pressed Send, else the team's head coach; the trial applications address when the team has no coach on file).</p>
                <p>
                    <input type="submit" class="button button-primary" value="Save sender settings">
                    <input type="hidden" name="action" value="save_sender_settings">
                    <?php wp_nonce_field('email_settings', 'email_settings_nonce'); ?>
                </p>
            </form>
        </div>

        <div style="background: #fff; border: 1px solid #ccd0d4; padding: 15px; margin: 15px 0; max-width: 900px;">
            <h2 style="margin-top: 0;">What switches an email on or off</h2>
            <ul style="list-style: disc; margin-left: 20px;">
                <li><strong>Fee reminders:</strong> the <em>Send automatically</em> tick on the Fee reminders tab (or the Send reminders now button).</li>
                <li><strong>Trial emails:</strong> one tick on each, on the Trial applicants tab.</li>
                <li><strong>Offer emails:</strong> the offer, its two reminders and the withdrawal are always on (they are the process). The coaches' notices, "you're locked in" and "not selected" have a tick each on the Offers and selection tab. Whether anything leaves the website at all is decided by the <em>permission to send offer emails</em> (a stored copy of the website's address, so a test copy of the site sends nothing). There is no offers on/off switch: from 2027 offers are how selection works, and no offer email goes out before an administrator approves the offer.</li>
                <li><strong>Account emails</strong> (Ultimate Member): switched on or off in Ultimate Member, Settings, Email. Their wording is under <a href="<?php echo esc_url(TeamOversight_Account_Emails::page_url()); ?>">Club Membership, Account Emails</a> (they used to be on this page).</li>
                <li><strong>Club mailouts:</strong> no switch. An administrator writes each one and sends it from <a href="<?php echo esc_url(admin_url('admin.php?page=club-membership-mailouts')); ?>">Club Membership, Mailouts</a>. Like the offer emails, nothing leaves this website while the permission to send offer emails is closed.</li>
            </ul>
        </div>

        <?php foreach ($groups as $group => $list): ?>
            <h2 style="margin-bottom: 4px;"><?php echo esc_html($group); ?></h2>
            <table class="widefat striped" style="max-width: 1100px; margin-bottom: 18px;">
                <thead><tr><th style="width: 22%;">Email</th><th>Who gets it</th><th>Sent when</th><th style="width: 16%;">On or off</th><th style="width: 9%;">Words</th></tr></thead>
                <tbody>
                    <?php foreach ($list as $row): ?>
                        <tr>
                            <td><strong><?php echo esc_html($row['name']); ?></strong></td>
                            <td><?php echo esc_html($row['who']); ?></td>
                            <td><?php echo esc_html($row['when']); ?></td>
                            <td><?php echo esc_html($row['switch']); ?></td>
                            <td><a href="<?php echo esc_url($row['url']); ?>">Edit</a></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        <?php endforeach; ?>
        <?php
    }

    /** The Fee reminders tab: the overdue reminder's settings, wording, test send and a live preview. */
    private function render_emails_reminders() {
        $texts = TeamOversight_Payments::get_reminder_texts();

        // Live preview with a made-up member and sample numbers.
        list($sample_person, $sample_cards, $sample_totals) = TeamOversight_Payments::sample_reminder();
        list($preview_subject, $preview_email) = TeamOversight_Payments::render_reminder_email($sample_person, $sample_cards, $sample_totals);
        ?>
        <p class="description" style="max-width: 900px;">The overdue-fees reminder. Placeholders: <code>{first_name}</code>, <code>{name}</code>, <code>{overdue}</code>, <code>{outstanding}</code>, <code>{time_overdue}</code> ("a week", "3 weeks"), <code>{days_overdue}</code>, <code>{link}</code> (the fees/checklist page from Player Readiness settings). Put <code>{fees}</code> on a line of its own for their fees with the progress bar, as on the Player Checklist. <?php echo TeamOversight_Email::format_help(); ?></p>

            <div style="display: flex; gap: 20px; flex-wrap: wrap; align-items: flex-start;">
                <div style="background: #fff; border: 1px solid #ccd0d4; padding: 15px; min-width: 420px; flex: 1; max-width: 620px;">
                    <h2 style="margin-top: 0;">Overdue fee reminder</h2>
                    <form method="post">
                        <p>
                            <label>
                                <input type="checkbox" name="reminders_enabled" value="1" <?php checked(get_option(TeamOversight_Payments::REMINDERS_ENABLED_OPTION)); ?>>
                                <strong>Send automatically</strong> (each person emailed at most every
                                <input type="number" name="reminder_days" value="<?php echo intval(get_option(TeamOversight_Payments::REMINDER_DAYS_OPTION, 7)); ?>" min="1" max="90" style="width: 55px;"> days)
                            </label>
                        </p>
                        <p>
                            <label>Only email once someone has been behind for
                                <input type="number" name="reminder_grace_days" value="<?php echo intval(TeamOversight_Payments::get_reminder_grace_days()); ?>" min="0" max="90" style="width: 60px;"> days</label>
                            <label style="margin-left: 12px;">and owes at least $<input type="number" name="reminder_minimum" value="<?php echo esc_attr(number_format(TeamOversight_Payments::get_reminder_minimum(), 2, '.', '')); ?>" min="0.01" step="1" style="width: 70px;"></label>
                            <span class="description" style="display: block; margin-top: 4px;">Fees fall due gradually, so everyone tips a few dollars "overdue" almost immediately. Waiting a few days means the email only goes to people who are genuinely behind — and it can say so ("behind for a week") instead of chasing a dollar. Keep the amount at $1 unless you also want to ignore small balances. Members always see their exact figure on the fees page.</span>
                        </p>
                        <p>
                            <label>Send at
                                <select name="reminder_hour">
                                    <?php for ($h = 0; $h < 24; $h++): ?>
                                        <option value="<?php echo $h; ?>" <?php selected(TeamOversight_Payments::get_reminder_hour(), $h); ?>>
                                            <?php echo esc_html(date('g:i a', mktime($h, 0, 0, 1, 1, 2000))); ?>
                                        </option>
                                    <?php endfor; ?>
                                </select>
                            </label>
                            <label style="margin-left: 8px;">
                                <select name="reminder_timezone">
                                    <?php
                                    $current_tz = TeamOversight_Payments::get_reminder_timezone()->getName();
                                    $zones = timezone_identifiers_list(DateTimeZone::AUSTRALIA);
                                    if (!in_array($current_tz, $zones, true)) {
                                        array_unshift($zones, $current_tz);
                                    }
                                    foreach ($zones as $zone):
                                        ?>
                                        <option value="<?php echo esc_attr($zone); ?>" <?php selected($current_tz, $zone); ?>><?php echo esc_html(str_replace('_', ' ', $zone)); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </label>
                            <?php
                            $next = wp_next_scheduled(TeamOversight_Payments::REMINDER_CRON);
                            if ($next):
                                $next_local = new DateTime('@' . $next);
                                $next_local->setTimezone(TeamOversight_Payments::get_reminder_timezone());
                                ?>
                                <span class="description" style="display: block; margin-top: 4px;">
                                    Next run: <strong><?php echo esc_html($next_local->format('D j M, g:i a')); ?></strong> (<?php echo esc_html($current_tz); ?>).
                                    Reminders only go out when the automatic switch above is on.
                                </span>
                            <?php endif; ?>
                        </p>
                        <p class="description">The From name, From address and Reply-To for these emails are set once for the whole site on the <a href="<?php echo esc_url(admin_url('admin.php?page=team-oversight-emails&tab=overview#sender')); ?>">Overview tab</a>.</p>
                        <?php if ($texts['customised']): ?>
                            <p style="color: #996800; margin-bottom: 0;">The wording below has been customised. Clear a field and save to go back to the built-in wording.</p>
                        <?php endif; ?>
                        <p>
                            <label><strong>Subject</strong><br>
                                <input type="text" name="email_subject" value="<?php echo esc_attr($texts['subject']); ?>" style="width: 100%;">
                            </label>
                        </p>
                        <p>
                            <label><strong>Heading</strong><br>
                                <input type="text" name="email_heading" value="<?php echo esc_attr($texts['heading']); ?>" style="width: 100%;">
                            </label>
                        </p>
                        <p>
                            <label><strong>Message</strong><br>
                                <textarea name="email_body" rows="16" style="width: 100%; font-size: 13px;"><?php echo esc_textarea($texts['body']); ?></textarea>
                            </label>
                        </p>
                        <?php foreach (TeamOversight_Payments::check_reminder_body($texts['body']) as $warning): ?>
                            <p style="color: #b32d2e; margin: 4px 0;">&#9888; <?php echo esc_html($warning); ?></p>
                        <?php endforeach; ?>
                        <?php echo TeamOversight_Email::wording_footer(array('email_subject', 'email_heading', 'email_body'), array(TeamOversight_Payments::get_default_reminder_subject(), TeamOversight_Payments::get_default_reminder_heading(), TeamOversight_Payments::get_default_reminder_body()), (bool) $texts['customised']); ?>
                        <p>
                            <input type="submit" class="button button-primary" value="Save Email Settings">
                            <input type="hidden" name="action" value="save_email_settings">
                            <input type="hidden" name="email_format" value="<?php echo esc_attr(TeamOversight_Email::FORM_FORMAT); ?>">
                            <?php wp_nonce_field('email_settings', 'email_settings_nonce'); ?>
                        </p>
                    </form>

                    <form method="post" style="display: inline-block; margin-right: 8px;">
                        <input type="hidden" name="action" value="send_test_reminder">
                        <?php wp_nonce_field('email_settings', 'email_settings_nonce'); ?>
                        <input type="submit" class="button" value="Send test email to me">
                    </form>
                    <form method="post" style="display: inline-block; margin-right: 8px;">
                        <input type="hidden" name="action" value="preview_overdue_reminders">
                        <?php wp_nonce_field('email_settings', 'email_settings_nonce'); ?>
                        <input type="submit" class="button" value="Preview recipients (no emails)">
                    </form>
                    <form method="post" style="display: inline-block;" onsubmit="return confirm('Send overdue reminder emails NOW to everyone in the recipients preview (respecting the per-person interval)?');">
                        <input type="hidden" name="action" value="send_overdue_reminders">
                        <?php wp_nonce_field('email_settings', 'email_settings_nonce'); ?>
                        <input type="submit" class="button" value="Send reminders now">
                    </form>
                </div>

                <div style="background: #fff; border: 1px solid #ccd0d4; padding: 15px; min-width: 380px; flex: 1; max-width: 560px;">
                    <h2 style="margin-top: 0;">Preview <small style="font-weight: normal; color: #666;">(made-up member: Alex Example, $99.60 overdue of $330.00)</small></h2>
                    <p style="background: #f0f0f1; padding: 8px 12px; border-radius: 4px;"><strong>Subject:</strong> <?php echo esc_html($preview_subject); ?></p>
                    <?php echo TeamOversight_Email::preview_frame($preview_email['html'], 900); ?>
                    <p class="description">Saved changes show here immediately. A real reminder shows each person's own fees, worked out the same way as their Player Checklist. "Send test email to me" delivers this preview to your own address.</p>
                </div>
            </div>
        <?php
    }

    /** Save the shared From name, From address and the fee reminders' Reply-To (the Overview tab's Sender box). */
    private function save_sender_settings() {
        if (!isset($_POST['email_settings_nonce']) || !wp_verify_nonce($_POST['email_settings_nonce'], 'email_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }
        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }
        update_option(TeamOversight_Payments::EMAIL_FROM_NAME_OPTION, sanitize_text_field(wp_unslash(isset($_POST['email_from_name']) ? $_POST['email_from_name'] : '')));
        update_option(TeamOversight_Payments::EMAIL_FROM_OPTION, sanitize_email(wp_unslash(isset($_POST['email_from']) ? $_POST['email_from'] : '')));
        update_option(TeamOversight_Payments::EMAIL_REPLYTO_OPTION, sanitize_email(wp_unslash(isset($_POST['email_replyto']) ? $_POST['email_replyto'] : '')));
        if (isset($_POST['offer_contact'])) {
            $contact = sanitize_email(wp_unslash($_POST['offer_contact']));
            if ($contact === '') {
                delete_option(TeamOversight_Offers::CONTACT_OPTION);
            } else {
                update_option(TeamOversight_Offers::CONTACT_OPTION, $contact, false);
            }
            TeamOversight_Offers::flush_cache();
        }
        echo '<div class="notice notice-success"><p>Sender settings saved.</p></div>';
    }

    private function save_email_settings() {
        if (!isset($_POST['email_settings_nonce']) || !wp_verify_nonce($_POST['email_settings_nonce'], 'email_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }
        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        update_option(TeamOversight_Payments::REMINDERS_ENABLED_OPTION, !empty($_POST['reminders_enabled']) ? 1 : 0);
        update_option(TeamOversight_Payments::REMINDER_DAYS_OPTION, max(1, min(90, intval($_POST['reminder_days']))));

        update_option(TeamOversight_Payments::REMINDER_MIN_OPTION, max(0.01, floatval($_POST['reminder_minimum'])));
        update_option(TeamOversight_Payments::REMINDER_GRACE_OPTION, max(0, min(90, intval($_POST['reminder_grace_days']))));

        // Send time: store, then re-anchor the daily cron to it.
        update_option(TeamOversight_Payments::REMINDER_HOUR_OPTION, max(0, min(23, intval($_POST['reminder_hour']))));
        $timezone = sanitize_text_field(wp_unslash($_POST['reminder_timezone']));
        if (in_array($timezone, timezone_identifiers_list(), true)) {
            update_option(TeamOversight_Payments::REMINDER_TZ_OPTION, $timezone);
        }
        $payments = new TeamOversight_Payments();
        $payments->maybe_schedule_reminder_cron();
        // Wording left identical to the default is stored blank ("use the
        // default"), so later improvements to the built-in text reach it.
        // It goes in the 1.72 option only: the 1.71 options keep their
        // plain-text wording for a site put back on 1.71.
        $subject = sanitize_text_field(wp_unslash(isset($_POST['email_subject']) ? $_POST['email_subject'] : ''));
        $heading = sanitize_text_field(wp_unslash(isset($_POST['email_heading']) ? $_POST['email_heading'] : ''));
        $body = sanitize_textarea_field(wp_unslash(isset($_POST['email_body']) ? $_POST['email_body'] : ''));
        // A page opened before 1.72 posts the old plain-text layout: move
        // it to this format, as the update did, so it never comes back.
        $stale = !isset($_POST['email_format']) || wp_unslash($_POST['email_format']) !== TeamOversight_Email::FORM_FORMAT;
        if ($stale) {
            $body = TeamOversight_Email::upgrade_posted($body, 'reminder');
        }
        update_option(TeamOversight_Payments::REMINDER_TEXT_OPTION, array(
            'subject' => trim($subject) === TeamOversight_Payments::get_default_reminder_subject() ? '' : $subject,
            'heading' => trim($heading) === TeamOversight_Payments::get_default_reminder_heading() ? '' : $heading,
            'body' => TeamOversight_Email::normalise($body) === TeamOversight_Email::normalise(TeamOversight_Payments::get_default_reminder_body()) ? '' : TeamOversight_Email::normalise($body),
        ));
        if ($stale) {
            echo '<div class="notice notice-info"><p>This page was opened before the emails were updated, so the reminder wording you saved has been moved to the new layout. Check the preview.</p></div>';
        }
        $warnings = TeamOversight_Payments::check_reminder_body($body !== '' ? $body : TeamOversight_Payments::get_default_reminder_body());
        if ($warnings) {
            echo '<div class="notice notice-warning"><p>Overdue reminder: ' . implode('<br>', array_map('esc_html', $warnings)) . '</p></div>';
        }
        // The sender fields live on the Overview tab now (save_sender_settings()); a page opened before 1.78.0 still posts them.
        if (isset($_POST['email_from_name'], $_POST['email_from'], $_POST['email_replyto'])) {
            update_option(TeamOversight_Payments::EMAIL_FROM_NAME_OPTION, sanitize_text_field(wp_unslash($_POST['email_from_name'])));
            update_option(TeamOversight_Payments::EMAIL_FROM_OPTION, sanitize_email(wp_unslash($_POST['email_from'])));
            update_option(TeamOversight_Payments::EMAIL_REPLYTO_OPTION, sanitize_email(wp_unslash($_POST['email_replyto'])));
        }

        echo '<div class="notice notice-success"><p>Email settings saved.</p></div>';
    }

    private function send_test_reminder() {
        if (!isset($_POST['email_settings_nonce']) || !wp_verify_nonce($_POST['email_settings_nonce'], 'email_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }
        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        $admin = wp_get_current_user();
        list($person, $cards, $totals) = TeamOversight_Payments::sample_reminder($admin->display_name);
        $person['first_name'] = TeamOversight_Email::first_name($admin->ID, $admin->display_name);
        list($subject, $email) = TeamOversight_Payments::render_reminder_email($person, $cards, $totals);
        if (TeamOversight_Email::send($admin->user_email, '[TEST] ' . $subject, $email, TeamOversight_Payments::get_email_headers())) {
            echo '<div class="notice notice-success"><p>Test email sent to ' . esc_html($admin->user_email) . '.</p></div>';
        } else {
            echo '<div class="notice notice-error"><p>Sending failed — check the site\'s email configuration.</p></div>';
        }
    }

    private function run_overdue_reminders($dry_run) {
        if (!isset($_POST['email_settings_nonce']) || !wp_verify_nonce($_POST['email_settings_nonce'], 'email_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }
        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        $payments = new TeamOversight_Payments();
        $report = $payments->send_overdue_reminders(true, $dry_run);

        echo '<div class="notice notice-' . ($dry_run ? 'info' : 'success') . '"><p>';
        echo '<strong>Overdue reminders ' . ($dry_run ? 'preview' : 'sent') . ':</strong> ';
        echo intval($report['sent']) . ($dry_run ? ' would receive an email' : ' emails sent');
        if (!empty($report['failed'])) {
            echo ', <strong>' . intval($report['failed']) . ' NOT delivered</strong> (check the site\'s mail setup; they\'ll be tried again on the next run)';
        }
        if ($report['skipped_recent'] > 0) {
            echo ', ' . intval($report['skipped_recent']) . ' skipped (reminded recently)';
        }
        if ($report['skipped_no_account'] > 0) {
            echo ', ' . intval($report['skipped_no_account']) . ' skipped (no matching account)';
        }
        if (!empty($report['skipped_grace'])) {
            echo ', ' . intval($report['skipped_grace']) . ' skipped (behind less than ' . intval($report['grace_days']) . ' days)';
        }
        if (!empty($report['skipped_small'])) {
            echo ', ' . intval($report['skipped_small']) . ' skipped (under the $' . number_format($report['minimum'], 2) . ' minimum)';
        }
        echo '.';
        if (!empty($report['recipients'])) {
            echo '<br><small>' . implode('<br>', array_map('esc_html', array_slice($report['recipients'], 0, 30)));
            if (count($report['recipients']) > 30) {
                echo '<br>… and ' . (count($report['recipients']) - 30) . ' more';
            }
            echo '</small>';
        }
        echo '</p></div>';
    }

    private function save_payment_settings() {
        if (!isset($_POST['payment_settings_nonce']) || !wp_verify_nonce($_POST['payment_settings_nonce'], 'save_payment_settings')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        $product_id = intval($_POST['payment_product']);
        update_option(TeamOversight_Payments::PAYMENT_PRODUCT_OPTION, $product_id);

        if ($product_id) {
            echo '<div class="notice notice-success"><p>Payment settings saved. Members can pay any amount against their fees via the [member_fees] page.</p></div>';
        } else {
            echo '<div class="notice notice-success"><p>Payment settings saved (online fee payment disabled).</p></div>';
        }
    }
    
    public function readiness_page() {
        $readiness = new TeamOversight_Readiness();
        // 1.92.0: one season at a time, with the same season selector as the dashboard.
        $readiness->render_admin_page($this->get_current_season(), $this->get_available_seasons('main'));
    }

    public function fees_page() {
        $fees = new TeamOversight_Fees();
        $fees->render_fee_matrix_page();
    }
    
    public function import_page() {
        $imports = new TeamOversight_Imports();
        $imports->render_import_page();
    }
    
    public function export_page() {
        $exports = new TeamOversight_Exports();
        $exports->render_export_page();
    }
    
    private function get_seasons() {
        global $wpdb;
        
        $seasons = $wpdb->get_col("
            SELECT DISTINCT season 
            FROM {$wpdb->prefix}team_assignments 
            ORDER BY season DESC
        ");
        
        if (empty($seasons)) {
            $current_year = date('Y');
            $seasons = array($current_year, $current_year - 1, $current_year - 2);
        }
        
        return $seasons;
    }
    
    private function get_remembered_season() {
        $user_id = get_current_user_id();
        if ($user_id > 0) {
            return get_user_meta($user_id, 'team_oversight_selected_season', true);
        }
        return false;
    }
    
    private function remember_season($season) {
        $user_id = get_current_user_id();
        if ($user_id > 0 && !empty($season)) {
            update_user_meta($user_id, 'team_oversight_selected_season', $season);
        }
    }
    
    private function get_current_season() {
        // Priority: URL parameter -> user memory -> current year. Seasons
        // are four-digit years; anything else is ignored (never echoed or
        // remembered), so a crafted ?season= link can't inject markup.
        if (isset($_GET['season']) && is_string($_GET['season']) && preg_match('/^\d{4}$/D', $_GET['season'])) {
            $season = $_GET['season'];
            $this->remember_season($season); // Remember the selection
            return $season;
        }

        $remembered_season = $this->get_remembered_season();
        if (is_string($remembered_season) && preg_match('/^\d{4}$/D', $remembered_season)) {
            return $remembered_season;
        }

        return date('Y');
    }

    public function get_available_seasons($type = 'main') {
        global $wpdb;
        
        // Get all seasons from database (from multiple tables for comprehensive list)
        $seasons_assignments = $wpdb->get_col("SELECT DISTINCT season FROM {$wpdb->prefix}team_assignments ORDER BY season DESC");
        $seasons_invoices = $wpdb->get_col("SELECT DISTINCT season FROM {$wpdb->prefix}team_invoices ORDER BY season DESC");
        $seasons_trials = $wpdb->get_col("SELECT DISTINCT season FROM {$wpdb->prefix}trial_applications ORDER BY season DESC");
        
        // Merge and deduplicate all seasons from different tables, plus
        // explicitly created future seasons (Configuration → Create season).
        $created_seasons = get_option('team_oversight_created_seasons', array());
        $all_seasons = array_unique(array_merge($seasons_assignments, $seasons_invoices, $seasons_trials, is_array($created_seasons) ? $created_seasons : array()));
        rsort($all_seasons); // Sort descending

        $current_year = date('Y');
        $next_year = $current_year + 1;
        $previous_year = $current_year - 1;
        
        // Always ensure current and next year are available
        if (!in_array($current_year, $all_seasons)) {
            $all_seasons[] = $current_year;
        }
        if (!in_array($next_year, $all_seasons)) {
            $all_seasons[] = $next_year;
        }
        
        rsort($all_seasons); // Re-sort after adding current/next year
        
        if ($type === 'export') {
            // Export interfaces show all seasons with data
            return empty($all_seasons) ? array($next_year, $current_year, $previous_year) : $all_seasons;
        } else {
            // Main interfaces show limited recent seasons (previous, current, next)
            $recent_seasons = array($next_year, $current_year, $previous_year);
            // Also include any seasons from database that fall within this range
            $filtered_seasons = array();
            foreach ($all_seasons as $season) {
                if (in_array($season, $recent_seasons)) {
                    $filtered_seasons[] = $season;
                }
            }
            // Ensure we have at least the three key years
            foreach ($recent_seasons as $year) {
                if (!in_array($year, $filtered_seasons)) {
                    $filtered_seasons[] = $year;
                }
            }
            // Explicitly created seasons always show, even beyond next year.
            if (is_array($created_seasons)) {
                foreach ($created_seasons as $created) {
                    if (!in_array($created, $filtered_seasons)) {
                        $filtered_seasons[] = $created;
                    }
                }
            }
            $filtered_seasons = array_unique(array_map('strval', $filtered_seasons));
            rsort($filtered_seasons);
            return array_values($filtered_seasons);
        }
    }
    
    private function render_team_summary_table($season) {
        global $wpdb;
        
        $database = new TeamOversight_Database();
        $teams = $database->get_teams($season);
        
        $team_stats = array();
        
        // 1.92.0 (club decision, 10 Nov 2026): players only (playing places). Coaches,
        // assistant coaches and team managers are in their own table below, one row
        // per person; a player-coach is counted here and listed there. Every team of
        // the season is shown, with its club transfers for 2027 on.
        $transfers = (class_exists('TeamOversight_Transfer_Limits') && TeamOversight_Transfer_Limits::applies($season))
            ? TeamOversight_Transfer_Limits::counts($season, true) : null;
        // 2.0.0: people are counted by account (a legacy place with no
        // user_id by its email), so a player who changed their account email,
        // or holds two places on the team, is one person; accreditations and
        // invoices are paired with the place by account first (see
        // accreditation_join_on() and the invoice pairing below). A legacy
        // place's account is the one its email belongs to (`u`, as in the
        // invoice pairing).
        $acc_on = $this->accreditation_join_on('COALESCE(NULLIF(ta.user_id, 0), u.ID)');
        foreach ($teams as $team_code => $team_name) {
            $member_count = intval($wpdb->get_var($wpdb->prepare("
                SELECT COUNT(DISTINCT COALESCE(NULLIF(ta.user_id, 0), ta.email))
                FROM {$wpdb->prefix}team_assignments ta
                WHERE ta.team = %s AND ta.season = %s AND ta.is_active = 1
                AND ta.role = 'playing_member'
            ", $team_code, $season)));

            $accredited_percentage = 0;
            $outstanding_percentage = 0;
            $total_outstanding = 0;
            if ($member_count > 0) {
                $accredited_count = $wpdb->get_var($wpdb->prepare("
                    SELECT COUNT(DISTINCT COALESCE(NULLIF(ta.user_id, 0), ta.email))
                    FROM {$wpdb->prefix}team_assignments ta
                    LEFT JOIN {$wpdb->users} u ON (ta.user_id IS NULL OR ta.user_id = 0) AND u.user_email = ta.email
                    JOIN {$wpdb->prefix}team_accreditations acc ON {$acc_on}
                    WHERE ta.team = %s AND ta.season = %s AND ta.is_active = 1
                    AND ta.role = 'playing_member'
                    AND acc.vvid IS NOT NULL AND acc.accreditation_list IS NOT NULL
                ", $team_code, $season));

                $accredited_percentage = round(($accredited_count / $member_count) * 100, 1);

                // Each place paired with its invoice as Team Details does
                // (1.96.4): by user_id when both carry one, by email when
                // either has none; a legacy place whose email is an account's
                // takes that account's invoice. People owing are counted by
                // the same person key as Players, and the amount is summed
                // once per invoice, so a person with two places on the team
                // never counts their invoice twice.
                $pairs = $wpdb->get_results($wpdb->prepare("
                    SELECT ta.user_id, ta.email, inv.id AS invoice_id, inv.outstanding_amount
                    FROM {$wpdb->prefix}team_assignments ta
                    LEFT JOIN {$wpdb->users} u ON (ta.user_id IS NULL OR ta.user_id = 0) AND u.user_email = ta.email
                    LEFT JOIN {$wpdb->prefix}team_invoices inv ON inv.season = ta.season
                        AND ((inv.user_id > 0 AND inv.user_id = COALESCE(NULLIF(ta.user_id, 0), u.ID))
                            OR ((inv.user_id IS NULL OR inv.user_id = 0 OR ta.user_id IS NULL OR ta.user_id = 0) AND inv.email = ta.email))
                    WHERE ta.team = %s AND ta.season = %s AND ta.is_active = 1
                    AND ta.role = 'playing_member'
                ", $team_code, $season));
                $owing_people = array();
                $owing_invoices = array();
                foreach ((array) $pairs as $pair) {
                    if ($pair->invoice_id === null || floatval($pair->outstanding_amount) <= 0) {
                        continue;
                    }
                    $uid = intval($pair->user_id);
                    $owing_people[$uid > 0 ? 'u' . $uid : 'e' . strtolower(trim((string) $pair->email))] = true;
                    $owing_invoices[intval($pair->invoice_id)] = (int) round(floatval($pair->outstanding_amount) * 100);
                }

                $outstanding_percentage = round((count($owing_people) / $member_count) * 100, 1);
                $total_outstanding = array_sum($owing_invoices) / 100;
            }

            $transfer_cell = null;
            if ($transfers !== null) {
                $facts = TeamOversight_Transfer_Limits::team_facts($team_code, $season);
                if ($facts['kind'] !== '') {
                    $transfer_cell = array(
                        'selected' => isset($transfers['teams'][$team_code]) ? count($transfers['teams'][$team_code]) : 0,
                        'tentative' => isset($transfers['tentative'][$team_code]) ? count($transfers['tentative'][$team_code]) : 0,
                        'limit' => intval($facts['limit']),
                    );
                }
            }

            $team_stats[$team_code] = array(
                'name' => $team_name,
                'member_count' => $member_count,
                'accredited_percentage' => $accredited_percentage,
                'outstanding_percentage' => $outstanding_percentage,
                'total_outstanding' => $total_outstanding,
                'transfers' => $transfer_cell,
            );
        }

        ?>
        <div style="margin-bottom: 30px;">
            <h2>Team Summary</h2>
            <?php if ($transfers !== null): ?>
                <?php $tl_limits = TeamOversight_Transfer_Limits::limits(); ?>
                <p>
                    <strong>Club transfers selected:</strong>
                    <?php foreach (array('mens' => 'men\'s and boys\' teams', 'womens' => 'women\'s and girls\' teams') as $g => $words): ?>
                        <?php $n = count($transfers['genders'][$g]); ?>
                        <?php $tn = TeamOversight_Transfer_Limits::tentative_people($transfers, $g, $season); ?>
                        <span style="margin-right: 14px;<?php echo $n > $tl_limits[$g] ? ' color:#b32d2e; font-weight:600;' : ''; ?>"><?php echo intval($n); ?> of <?php echo intval($tl_limits[$g]); ?><?php echo $tn ? ' <span style="color:#666; font-weight:normal;">(+' . intval($tn) . ' Tentative)</span>' : ''; ?> across the <?php echo esc_html($words); ?></span>
                    <?php endforeach; ?>
                    <a href="<?php echo esc_url(admin_url('admin.php?page=team-oversight-fees&season=' . $season . '#transfer-limits')); ?>">Limits and exceptions</a>
                </p>
            <?php endif; ?>
            <table class="wp-list-table widefat fixed striped">
                <thead>
                    <tr>
                        <th>Team</th>
                        <th>Players</th>
                        <?php if ($transfers !== null): ?><th title="Club transfers Selected by the coach, of the team's limit; Tentative in brackets">Club transfers</th><?php endif; ?>
                        <th>% Accredited</th>
                        <th>% Outstanding Fees</th>
                        <th>Total Outstanding Amount</th>
                    </tr>
                </thead>
                <tbody>
                    <?php foreach ($team_stats as $team_code => $stats): ?>
                        <tr>
                            <td><strong><?php echo esc_html($stats['name']); ?></strong></td>
                            <td><?php echo intval($stats['member_count']); ?></td>
                            <?php if ($transfers !== null): ?>
                                <td>
                                    <?php if ($stats['transfers'] === null): ?>
                                        —
                                    <?php else: ?>
                                        <?php $t = $stats['transfers']; ?>
                                        <span<?php echo $t['selected'] > $t['limit'] ? ' style="color:#b32d2e; font-weight:600;"' : ''; ?>><?php echo intval($t['selected']); ?> of <?php echo intval($t['limit']); ?></span><?php echo $t['tentative'] ? ' <span style="color:#666;">(+' . intval($t['tentative']) . ' Tentative)</span>' : ''; ?>
                                    <?php endif; ?>
                                </td>
                            <?php endif; ?>
                            <td>
                                <span style="color: <?php echo $stats['accredited_percentage'] >= 80 ? 'green' : ($stats['accredited_percentage'] >= 50 ? 'orange' : 'red'); ?>">
                                    <?php echo $stats['accredited_percentage']; ?>%
                                </span>
                            </td>
                            <td>
                                <span style="color: <?php echo $stats['outstanding_percentage'] <= 20 ? 'green' : ($stats['outstanding_percentage'] <= 50 ? 'orange' : 'red'); ?>">
                                    <?php echo $stats['outstanding_percentage']; ?>%
                                </span>
                            </td>
                            <td>$<?php echo number_format($stats['total_outstanding'], 2); ?></td>
                        </tr>
                    <?php endforeach; ?>
                </tbody>
            </table>
        </div>
        <?php
    }
    
    /**
     * 2.0.0: the ON condition joining `acc` (team_accreditations) to a place
     * `ta`: the place's one accreditation row. $account is the SQL for the
     * place's account id (NULL when it has none): by default the place's own
     * user_id; Team Details passes `u.ID` and Team Summary
     * `COALESCE(NULLIF(ta.user_id, 0), u.ID)`, so a legacy place (no
     * user_id) whose email is an account's reads as that account. A row
     * carrying that account's id first; by email only a row with no account
     * (user_id NULL or 0), so a row that carries another account's id is
     * never taken by email, not even for a legacy place. One row only (the
     * account's own first, then the newest), so a person with two rows is
     * never listed or counted twice. Before the 2.0.0 migration has added the
     * column it is the old email join.
     */
    private function accreditation_join_on($account = 'NULLIF(ta.user_id, 0)') {
        global $wpdb;
        if (!TeamOversight_Imports::accreditations_have_user_id()) {
            return 'acc.email = ta.email';
        }
        $table = $wpdb->prefix . 'team_accreditations';
        return "acc.id = (
                SELECT a2.id FROM {$table} a2
                WHERE (a2.user_id > 0 AND a2.user_id = {$account})
                    OR ((a2.user_id IS NULL OR a2.user_id = 0) AND a2.email = ta.email)
                ORDER BY CASE WHEN a2.user_id > 0 AND a2.user_id = {$account} THEN 0 ELSE 1 END, a2.id DESC
                LIMIT 1
            )";
    }

    /**
     * 1.92.0 (club decision, 10 Nov 2026): coaches, assistant coaches and team
     * managers, one row per person (account, else email), with every team they
     * hold each role on. A player-coach is counted as a player in Team Summary
     * and listed here too, with the teams they play for.
     */
    private function render_coaches_table($season) {
        global $wpdb;
        $staff_roles = array('coach' => 'Coach', 'assistant_coach' => 'Assistant coach', 'team_manager' => 'Team manager');
        $rows = $wpdb->get_results($wpdb->prepare("
            SELECT ta.user_id, ta.email, ta.team, ta.role
            FROM {$wpdb->prefix}team_assignments ta
            WHERE ta.season = %s AND ta.is_active = 1
            ORDER BY ta.team
        ", $season));
        $people = array();
        foreach ((array) $rows as $r) {
            $uid = intval($r->user_id);
            $key = $uid > 0 ? 'u' . $uid : 'e' . strtolower(trim((string) $r->email));
            if (!isset($people[$key])) {
                $people[$key] = array('user_id' => $uid, 'email' => (string) $r->email, 'roles' => array(), 'plays' => array());
            }
            if (isset($staff_roles[$r->role])) {
                $people[$key]['roles'][$r->role][(string) $r->team] = true;
            } elseif (in_array($r->role, array('playing_member', 'training_only'), true)) {
                $people[$key]['plays'][(string) $r->team . ($r->role === 'training_only' ? ' (training only)' : '')] = true;
            }
        }
        $people = array_filter($people, function ($p) {
            return !empty($p['roles']);
        });
        $user_ids = array();
        $emails = array();
        foreach ($people as $p) {
            if ($p['user_id'] > 0) {
                $user_ids[] = $p['user_id'];
            }
            $emails[] = strtolower($p['email']);
        }
        if (!empty($user_ids)) {
            cache_users($user_ids);
        }
        // 1.93.1: a place's email can differ from the account's, so both are
        // looked up. 2.0.0: an account's accreditation row is found by its
        // user_id first; only a row with no account (user_id NULL or 0) is
        // found by email, the account's email first, then the place's, so a
        // row that carries another account's id never shows here. Someone
        // with no account is found by their place's email, again only on a
        // row with no account. Before the 2.0.0 migration every row has no
        // account, which is the 1.93.1 lookup.
        foreach ($people as $key => $p) {
            $people[$key]['place_email'] = strtolower($p['email']);
            $account = $p['user_id'] > 0 ? get_userdata($p['user_id']) : false;
            if ($account && (string) $account->user_email !== '') {
                $emails[] = strtolower((string) $account->user_email);
            }
        }
        $emails = array_values(array_unique(array_filter($emails, 'strlen')));
        $has_acc_uid = TeamOversight_Imports::accreditations_have_user_id();
        $acc_by_uid = array();
        $acc_legacy_by_email = array();
        $acc_where = array();
        $acc_args = array();
        if (!empty($emails)) {
            $acc_where[] = 'LOWER(email) IN (' . implode(',', array_fill(0, count($emails), '%s')) . ')';
            $acc_args = array_merge($acc_args, $emails);
        }
        if ($has_acc_uid && !empty($user_ids)) {
            $acc_where[] = 'user_id IN (' . implode(',', array_fill(0, count($user_ids), '%d')) . ')';
            $acc_args = array_merge($acc_args, array_map('intval', $user_ids));
        }
        if (!empty($acc_where)) {
            $acc_cols = $has_acc_uid ? 'id, user_id, email, vvid, accreditation_list' : 'id, 0 AS user_id, email, vvid, accreditation_list';
            $acc_rows = $wpdb->get_results($wpdb->prepare("SELECT {$acc_cols} FROM {$wpdb->prefix}team_accreditations WHERE " . implode(' OR ', $acc_where) . " ORDER BY id DESC", $acc_args));
            foreach ((array) $acc_rows as $acc) {
                $acc_uid = intval($acc->user_id);
                $acc_email = strtolower((string) $acc->email);
                if ($acc_uid > 0 && !isset($acc_by_uid[$acc_uid])) {
                    $acc_by_uid[$acc_uid] = $acc;
                }
                if ($acc_uid <= 0 && !isset($acc_legacy_by_email[$acc_email])) {
                    $acc_legacy_by_email[$acc_email] = $acc;
                }
            }
        }
        foreach ($people as $key => $p) {
            $user = $p['user_id'] > 0 ? get_userdata($p['user_id']) : false;
            $people[$key]['name'] = $user ? (string) $user->display_name : $p['email'];
            $people[$key]['email'] = $user ? (string) $user->user_email : $p['email'];
            $acc = null;
            if ($p['user_id'] > 0) {
                $account_email = strtolower($people[$key]['email']);
                if (isset($acc_by_uid[$p['user_id']])) {
                    $acc = $acc_by_uid[$p['user_id']];
                } elseif (isset($acc_legacy_by_email[$account_email])) {
                    $acc = $acc_legacy_by_email[$account_email];
                } elseif (isset($acc_legacy_by_email[$people[$key]['place_email']])) {
                    $acc = $acc_legacy_by_email[$people[$key]['place_email']];
                }
            } elseif (isset($acc_legacy_by_email[$people[$key]['place_email']])) {
                $acc = $acc_legacy_by_email[$people[$key]['place_email']];
            }
            $people[$key]['acc'] = $acc;
        }
        uasort($people, function ($a, $b) {
            return strcasecmp($a['name'], $b['name']);
        });
        ?>
        <div style="margin-bottom: 30px;">
            <h2>Coaches and team managers (<?php echo count($people); ?>)</h2>
            <?php if (empty($people)): ?>
                <p>No coaches or team managers on a team for <?php echo esc_html($season); ?> yet.</p>
            <?php else: ?>
                <table class="wp-list-table widefat fixed striped">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Coaching</th>
                            <th>Also plays for</th>
                            <th>Accreditation</th>
                            <th>Email</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($people as $p): ?>
                            <?php
                            $parts = array();
                            foreach ($staff_roles as $role => $label) {
                                if (!empty($p['roles'][$role])) {
                                    $parts[] = $label . ': ' . implode(', ', array_keys($p['roles'][$role]));
                                }
                            }
                            $acc = $p['acc'];
                            ?>
                            <tr>
                                <td><strong><?php echo esc_html($p['name']); ?></strong></td>
                                <td><?php echo esc_html(implode('; ', $parts)); ?></td>
                                <td><?php echo empty($p['plays']) ? '—' : esc_html(implode(', ', array_keys($p['plays']))); ?></td>
                                <td><?php
                                    if ($acc && (string) $acc->accreditation_list !== '') {
                                        echo esc_html((string) $acc->accreditation_list);
                                    } elseif ($acc && (string) $acc->vvid !== '') {
                                        echo 'VVID ' . esc_html((string) $acc->vvid) . ', no accreditation recorded';
                                    } else {
                                        echo '<span style="color:#a00;">None recorded</span>';
                                    }
                                ?></td>
                                <td><a href="mailto:<?php echo esc_attr($p['email']); ?>"><?php echo esc_html($p['email']); ?></a></td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php endif; ?>
        </div>
        <?php
    }

    private function render_team_detail_table($season) {
        global $wpdb;
        
        $database = new TeamOversight_Database();
        $teams = $database->get_teams($season);
        // 2.0.0: the place's accreditation row by account first (accreditation_join_on()).
        // `u` is the place's account (a legacy place's by its email), joined
        // before `acc` below.
        $acc_on = $this->accreditation_join_on('u.ID');

        ?>
        <div>
            <h2>Team Details</h2>
            <?php foreach ($teams as $team_code => $team_name): 
                
                // 1.96.4: a place is matched to its account by user_id, by
                // email only when the row has none (a legacy row), so a player
                // who changed their account email after the place was written
                // stays listed; their invoice is the account's (by email only
                // when either row has no user_id, as before). 2.0.0: their
                // accreditation the same way.
                $team_members = $wpdb->get_results($wpdb->prepare("
                    SELECT 
                        ta.email,
                        ta.team,
                        u.display_name as name,
                        ta.role,
                        acc.vvid,
                        acc.accreditation_list,
                        inv.invoice_amount,
                        inv.outstanding_amount,
                        inv.invoice_reference,
                        um_degree1.meta_value as degree1_type,
                        um_inst1.meta_value as institution1,
                        um_birthdate.meta_value as birth_date
                    FROM {$wpdb->prefix}team_assignments ta
                    JOIN {$wpdb->users} u ON (ta.user_id = u.ID OR ((ta.user_id IS NULL OR ta.user_id = 0) AND ta.email = u.user_email))
                    LEFT JOIN {$wpdb->prefix}team_accreditations acc ON {$acc_on}
                    LEFT JOIN {$wpdb->prefix}team_invoices inv ON inv.season = ta.season
                        AND ((inv.user_id > 0 AND inv.user_id = u.ID)
                            OR ((inv.user_id IS NULL OR inv.user_id = 0 OR ta.user_id IS NULL OR ta.user_id = 0) AND inv.email = ta.email))
                    LEFT JOIN {$wpdb->usermeta} um_degree1 ON u.ID = um_degree1.user_id AND um_degree1.meta_key = 'degree1type'
                    LEFT JOIN {$wpdb->usermeta} um_inst1 ON u.ID = um_inst1.user_id AND um_inst1.meta_key = 'institution1'
                    LEFT JOIN {$wpdb->usermeta} um_birthdate ON u.ID = um_birthdate.user_id AND um_birthdate.meta_key = 'birth_date'
                    WHERE ta.team = %s AND ta.season = %s AND ta.is_active = 1
                    ORDER BY ta.role, u.display_name
                ", $team_code, $season));
                
                if (!empty($team_members)): 
            ?>
                <div style="margin-bottom: 40px;">
                    <h3><?php echo esc_html($team_name); ?></h3>
                    <table class="wp-list-table widefat fixed striped">
                        <thead>
                            <tr>
                                <th>Name</th>
                                <th>Role</th>
                                <th>MUS Category</th>
                                <th>Payment Status</th>
                                <th>Outstanding</th>
                                <th>Accreditations</th>
                            </tr>
                        </thead>
                        <tbody>
                            <?php foreach ($team_members as $member): 
                                $fees = new TeamOversight_Fees();
                                // 1.87.0 (D14): from 2027 the row this team charges (JPL or YSL for a junior on a junior-league team).
                                $mus_category = TeamOversight_Fees::junior_league_split_applies($season)
                                    ? $fees->fee_class_for_team($fees->determine_person_fee_class($member->email, $season), $team_code, $season)
                                    : $fees->determine_fee_class($member->email, $season);
                                
                                $payment_status = 'N/A';
                                $outstanding = 0;
                                if ($member->outstanding_amount !== null) {
                                    $outstanding = $member->outstanding_amount;
                                    if ($outstanding <= 0) {
                                        $payment_status = '✓ Paid';
                                    } elseif ($outstanding < $member->invoice_amount) {
                                        $payment_status = '◐ Partial';
                                    } else {
                                        $payment_status = '⚠ Outstanding';
                                    }
                                }
                                
                                $accreditations = $this->get_member_accreditations($member, $mus_category);
                            ?>
                                <tr>
                                    <td><?php echo esc_html($member->name); ?></td>
                                    <td><?php echo esc_html(str_replace('_', ' ', ucwords($member->role, '_'))); ?></td>
                                    <td>
                                        <?php if ($mus_category === 'Unknown'): ?>
                                            <a href="<?php echo home_url('/account/'); ?>" target="_blank" style="color: #d63384;"><?php echo esc_html($mus_category); ?></a>
                                        <?php else: ?>
                                            <?php echo esc_html($mus_category); ?>
                                        <?php endif; ?>
                                    </td>
                                    <td>
                                        <span style="color: <?php echo strpos($payment_status, '✓') !== false ? 'green' : (strpos($payment_status, '◐') !== false ? 'orange' : (strpos($payment_status, '⚠') !== false ? 'red' : 'gray')); ?>">
                                            <?php echo $payment_status; ?>
                                        </span>
                                    </td>
                                    <td>$<?php echo number_format($outstanding, 2); ?></td>
                                    <td><?php echo $accreditations; ?></td>
                                </tr>
                            <?php endforeach; ?>
                        </tbody>
                    </table>
                </div>
            <?php endif; endforeach; ?>
        </div>
        <?php
    }
    
    private function get_member_accreditations($member, $mus_category) {
        // Handle both JSON format (legacy) and plain text format (current)
        if ($member->accreditation_list) {
            // Try JSON format first (for any legacy data)
            $accreditation_data = json_decode($member->accreditation_list, true);
            if ($accreditation_data && is_array($accreditation_data)) {
                // Handle JSON format (legacy logic)
                $accreditations = array();
                foreach ($accreditation_data as $accreditation) {
                    if (isset($accreditation['Type']) && isset($accreditation['Level']) && isset($accreditation['Status'])) {
                        if ($accreditation['Status'] === 'Current' && in_array($accreditation['Type'], ['VA Coach', 'VA Referee'])) {
                            $type_abbrev = $accreditation['Type'] === 'VA Coach' ? 'VV' : 'VV';
                            $role = $accreditation['Type'] === 'VA Coach' ? 'Coach' : 'Referee';
                            $accreditations[] = $type_abbrev . ' ' . $accreditation['Level'] . ' ' . $role;
                        }
                    }
                }
                return implode(', ', $accreditations);
            } else {
                // Handle plain text format (current CSV import format)
                return esc_html($member->accreditation_list);
            }
        }
        
        // Return empty string if no accreditations
        return '';
    }
    
    private function render_trials_table() {
        global $wpdb;

        $season = $this->get_current_season();

        // Unpaid applications are no longer expired after 7 days (1.63.0):
        // they stay visible to coaches as Payment pending until paid.

        $trials = $wpdb->get_results($wpdb->prepare("
            SELECT * FROM {$wpdb->prefix}trial_applications
            WHERE season = %s
            ORDER BY created_date DESC
        ", $season));

        // Coach selection verdicts for this season, keyed by application.
        $selections_by_app = array();
        $selection_rows = $wpdb->get_results($wpdb->prepare("
            SELECT application_id, team, status, offer_accepted FROM {$wpdb->prefix}team_trial_selections
            WHERE season = %s ORDER BY team
        ", $season));
        foreach ($selection_rows as $selection) {
            $selections_by_app[$selection->application_id][] = $selection;
        }
        // 1.77.0: from 2027 a Selected / Training Only chip says where the
        // offer is up to (never a dollar figure). Before 2027 the 1.75.3
        // chip wording below is unchanged.
        $chip_offers_on = TeamOversight_Coach_Portal::offers_on($season);
        $chip_offer_index = ($chip_offers_on && $selections_by_app) ? TeamOversight_Offers::index_for_applications(array_map('intval', array_keys($selections_by_app))) : array();
        // 1.88.0: the club's fee cover, per application (2027 on; one season_index() for the whole page).
        $fee_cover_on = class_exists('TeamOversight_Fee_Cover') && TeamOversight_Fee_Cover::applies($season);

        // Selected / Training Only verdicts awaiting Finalise: any on a
        // pending application, plus those on accepted applications not yet
        // reflected in team assignments (no active row of the matching role
        // on that team for the person, by account or email) — coaches can
        // still change verdicts after Finalise, or another team can pick
        // the player. Only verdicts new or changed since the last Finalise
        // (not in assigned_team as "TEAM" / "TEAM (T/O)"): one it already
        // placed whose row has since gone (withdrawn on Team Assignments
        // before those edits synced verdicts) must not prompt a re-run that
        // puts the player back. From 2027 only locked-in offers count (the
        // retry for a placement that failed) — the same ones Finalise places.
        $needs_acceptance = TeamOversight_Coach_Portal::offer_acceptance_applies($season);
        // The same condition as run_finalise_selections()' $selected query (an offer still out is never counted).
        $accepted_only = $needs_acceptance ? 'AND s.offer_accepted = 1' . self::finalise_offer_guard_sql() : '';
        $awaiting_finalise = intval($wpdb->get_var($wpdb->prepare("
            SELECT COUNT(DISTINCT s.application_id)
            FROM {$wpdb->prefix}team_trial_selections s
            JOIN {$wpdb->prefix}trial_applications a ON a.id = s.application_id
            WHERE s.status IN ('selected', 'training_only') AND a.season = %s {$accepted_only}
                AND (a.application_status = 'pending' OR (a.application_status = 'accepted' AND NOT EXISTS (
                    SELECT 1 FROM {$wpdb->prefix}team_assignments t
                    WHERE t.season = a.season AND t.team = s.team AND t.is_active = 1
                        AND t.role = IF(s.status = 'training_only', 'training_only', 'playing_member')
                        AND (t.email = a.email OR (a.user_id > 0 AND t.user_id = a.user_id))
                ) AND FIND_IN_SET(CONCAT(s.team, IF(s.status = 'training_only', ' (T/O)', '')), REPLACE(IFNULL(a.assigned_team, ''), ', ', ',')) = 0))
        ", $season)));

        // Finalised players still on the verdict's team with no invoice
        // although fees are released (no fee could be worked out when they
        // were finalised, or the invoice was deleted): Finalise creates one.
        $finalised_uninvoiced = 0;
        if (TeamOversight_Fees::fees_released($season)) {
            $finalised_uninvoiced = intval($wpdb->get_var($wpdb->prepare("
                SELECT COUNT(DISTINCT a.id)
                FROM {$wpdb->prefix}team_trial_selections s
                JOIN {$wpdb->prefix}trial_applications a ON a.id = s.application_id
                WHERE s.status IN ('selected', 'training_only') AND a.season = %s {$accepted_only}
                    AND a.application_status = 'accepted'
                    AND EXISTS (
                        SELECT 1 FROM {$wpdb->prefix}team_assignments t
                        WHERE t.season = a.season AND t.team = s.team AND t.is_active = 1
                            AND t.role IN ('playing_member', 'training_only')
                            AND (t.email = a.email OR (a.user_id > 0 AND t.user_id = a.user_id))
                    )
                    AND NOT EXISTS (
                        SELECT 1 FROM {$wpdb->prefix}team_invoices i
                        WHERE i.season = a.season AND (i.email = a.email OR (a.user_id > 0 AND i.user_id = a.user_id))
                    )
            ", $season)));
        }

        ?>
        <div class="wrap">
            <h1>Trial Applications</h1>

            <div class="season-filter">
                <label for="season-select">Season:</label>
                <select id="season-select" onchange="location.href=this.value;">
                    <?php
                    $available_seasons = $this->get_available_seasons('main');
                    foreach ($available_seasons as $available_season): ?>
                        <option value="<?php echo esc_url(admin_url('admin.php?page=team-oversight-trials&season=' . $available_season)); ?>" <?php selected($season, $available_season); ?>><?php echo esc_html($available_season); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>

            <?php $trial_fee_product_id = intval(get_option('team_oversight_trial_fee_product')); ?>
            <details class="import-export-section" style="margin: 15px 0; padding: 10px 15px; background: #fff; border: 1px solid #ccd0d4;">
                <?php $open_seasons_now = TeamOversight_Trials::get_open_seasons(); ?>
                <summary style="cursor: pointer; font-weight: 600;">
                    Trial settings
                    <?php if (empty($open_seasons_now)): ?>
                        <span style="color: #a00; font-weight: 700;">(APPLICATIONS CLOSED)</span>
                    <?php else: ?>
                        <span style="color: #1a7a2e;">(accepting for <?php echo esc_html(implode(', ', $open_seasons_now)); ?><?php echo $trial_fee_product_id ? ' — fee active' : ' — no fee'; ?>)</span>
                    <?php endif; ?>
                </summary>
                <p class="description">When a product is selected, submitting the trial form saves the application as "Awaiting Payment", puts this product in the cart and takes the applicant there to pay. Unpaid applications stay visible to coaches, flagged Payment pending and listed last; coaches can reject them, but can't mark them Tentative, Selected or Training Only until paid.</p>
                <form method="post">
                    <p style="margin: 0 0 4px 0;"><strong>Accepting trial applications for:</strong>
                        <?php foreach ($this->get_trial_setting_seasons() as $setting_season): ?>
                            <label style="margin-left: 12px;">
                                <input type="checkbox" name="open_seasons[]" value="<?php echo esc_attr($setting_season); ?>" <?php checked(in_array($setting_season, $open_seasons_now, true)); ?>>
                                <?php echo esc_html($setting_season); ?>
                            </label>
                        <?php endforeach; ?>
                    </p>
                    <p class="description" style="margin: 0 0 12px 0;">Only ticked seasons appear in the trial form's season selector. Untick a season once its trials are done — the form rejects it server-side too, and existing applicants keep seeing their trial number and status. Untick everything to close applications entirely. Need a further-out season? Create it on the <a href="<?php echo admin_url('admin.php?page=team-oversight-fees'); ?>">Configuration page</a>.</p>
                    <?php
                    // Simple products and the variations of variable products
                    // (1.93.0): a variable product itself can't be a fee.
                    $fee_choices = $this->trial_fee_product_choices();
                    $trial_ysl_product_id = intval(get_option(TeamOversight_Trials::YSL_FEE_PRODUCT_OPTION));
                    // A saved choice the list leaves out (private, a variable product) stays listed, so saving never clears it.
                    foreach (array($trial_fee_product_id, $trial_ysl_product_id) as $saved_id) {
                        if ($saved_id && !isset($fee_choices[$saved_id])) {
                            $fee_choices[$saved_id] = get_the_title($saved_id) . ' (#' . $saved_id . ', can\'t be bought as it is)';
                        }
                    }
                    ?>
                    <p style="margin: 0 0 4px 0;"><label for="trial_fee_product"><strong>Trial fee</strong></label></p>
                    <select name="trial_fee_product" id="trial_fee_product" style="max-width: 400px;">
                        <option value="0">No fee — applications submit directly</option>
                        <?php foreach ($fee_choices as $choice_id => $choice_label): ?>
                            <option value="<?php echo intval($choice_id); ?>" <?php selected($trial_fee_product_id, $choice_id); ?>><?php echo esc_html($choice_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p style="margin: 12px 0 4px 0;"><label for="trial_fee_product_ysl"><strong>Youth State League trial fee</strong></label></p>
                    <select name="trial_fee_product_ysl" id="trial_fee_product_ysl" style="max-width: 400px;" aria-describedby="trial_fee_product_ysl_note">
                        <option value="0">None — juniors trialling only for YSL trial free</option>
                        <?php foreach ($fee_choices as $choice_id => $choice_label): ?>
                            <option value="<?php echo intval($choice_id); ?>" <?php selected($trial_ysl_product_id, $choice_id); ?>><?php echo esc_html($choice_label); ?></option>
                        <?php endforeach; ?>
                    </select>
                    <p class="description" id="trial_fee_product_ysl_note" style="margin: 4px 0 0 0;">What a junior pays when every team they pick is Youth State League (the age is in the Trial application rules on the Configuration page). Anyone the rules let in free stays free. A junior who paid it and then adds a JPL or senior team pays the difference to the trial fee. Applies only while a trial fee is set.<?php if ($trial_ysl_product_id && !TeamOversight_Trials::fee_product('ysl') && $trial_fee_product_id): ?> <strong style="color: #b32d2e;">The product chosen here can't be bought (unpublished, no price, or a variable product with no variation chosen), so YSL-only juniors trial free.</strong><?php endif; ?></p>
                    <?php if ($trial_fee_product_id && !TeamOversight_Trials::fee_product('full')): ?>
                        <p style="margin: 6px 0 0 0;"><strong style="color: #b32d2e;">The trial fee product can't be bought (unpublished, no price, or a variable product with no variation chosen), so applications submit with no fee.</strong></p>
                    <?php endif; ?>
                    <p style="margin: 12px 0 0 0;">
                        <label for="training_info_url"><strong>Training info page URL</strong></label><br>
                        <input type="url" name="training_info_url" id="training_info_url" value="<?php echo esc_attr(get_option('team_oversight_training_info_url')); ?>" style="width: 420px;" placeholder="https://example.com/training-times/">
                        <span class="description">Linked at the top of the trial form so players can pick teams by training venue and day. Leave empty to hide the link. It is also the Trials &amp; Team Info link in offers for any season that has no page of its own (set a season's page under Emails, Offers and selection, Pages and links).</span>
                    </p>
                    <p>
                        <input type="submit" class="button button-primary" value="Save Trial Settings">
                        <input type="hidden" name="action" value="save_trial_settings">
                        <?php wp_nonce_field('save_trial_settings', 'trial_settings_nonce'); ?>
                    </p>
                </form>
            </details>

            <?php
            // 2027 on: where the offers are up to, and anything that needs a
            // person — shown whether or not there's anything to finalise.
            if ($needs_acceptance) {
                $this->report_offers_summary($season);
            }
            ?>

            <?php if ($awaiting_finalise || $finalised_uninvoiced): ?>
                <div class="notice notice-info" style="padding: 10px 15px; display: flex; align-items: center; gap: 15px;">
                    <span>
                        <?php if ($awaiting_finalise): ?>
                            <?php if ($needs_acceptance): ?>
                            <strong><?php echo $awaiting_finalise; ?> application(s)</strong> have locked-in offers whose player is not on the team yet (their automatic placement did not happen).
                            <?php else: ?>
                            <strong><?php echo $awaiting_finalise; ?> application(s)</strong> have coach selections awaiting finalisation or not yet reflected in their team assignments (team assignment + fee invoice).
                            <?php endif; ?>
                        <?php endif; ?>
                        <?php if ($finalised_uninvoiced): ?>
                            <strong><?php echo $finalised_uninvoiced; ?> finalised player(s)</strong> on teams have no <?php echo esc_html($season); ?> invoice; Finalise will create one.
                        <?php endif; ?>
                        <?php if ($needs_acceptance): ?>
                            <br><small>From <?php echo intval(TeamOversight_Coach_Portal::OFFER_ACCEPTANCE_FROM); ?>, players are placed automatically when they lock in (accept their offer and pay the deposit). This button only retries a placement that failed (the Offers page says why): it places locked-in players who are not on their team yet, and nobody else. It never removes anyone: to take a player off a team, remove just that team on <a href="<?php echo esc_url(admin_url('admin.php?page=team-oversight-assignments&season=' . $season)); ?>">Team Assignments</a> (Undo Assignment takes the player off every team on their application).</small>
                        <?php endif; ?>
                    </span>
                    <form method="post" style="margin: 0;" onsubmit="return confirm('<?php echo $needs_acceptance ? 'Retry the placement of every locked-in player not yet on their team for ' . esc_attr($season) . '?\n\nThis creates their team assignments and fee invoices and marks the applications accepted. Nobody else is placed. Safe to run repeatedly.' : 'Finalise all coach-selected applications for ' . esc_attr($season) . '?\n\nThis creates team assignments for every Selected verdict, generates fee invoices, and marks the applications accepted. Safe to run repeatedly.'; ?>');">
                        <input type="hidden" name="action" value="finalise_selections">
                        <?php wp_nonce_field('finalise_selections', 'finalise_nonce'); ?>
                        <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                            <?php $finalise_cutoff = TeamOversight_Fees::latest_start_date($season); ?>
                            <label style="display: block; margin-bottom: 6px;">Start date for players placed by this run
                                <input type="date" name="finalise_start_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" min="<?php echo esc_attr(TeamOversight_Fee_Timeline::typo_guard($season)); ?>"<?php echo $finalise_cutoff !== null ? ' max="' . esc_attr($finalise_cutoff) . '"' : ''; ?> required>
                            </label>
                            <small style="display: block; margin-bottom: 6px;"><?php echo esc_html(TeamOversight_Fee_Timeline::cutoff_note($season)); ?> Players already on a team keep their own start.</small>
                        <?php endif; ?>
                        <input type="submit" class="button button-primary" value="<?php echo $needs_acceptance ? 'Retry failed placements' : 'Finalise Coach Selections'; ?>">
                    </form>
                </div>
            <?php endif; ?>

            <?php if (!empty($trials)): ?>
                <div class="trials-filters" style="margin: 20px 0; padding: 15px; background: #f9f9f9; border: 1px solid #ddd;">
                    <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                        <div>
                            <label for="search-trials">Search:</label>
                            <input type="text" id="search-trials" placeholder="Search name, email, teams..." style="width: 200px;">
                        </div>
                        <div>
                            <label for="filter-status">Status:</label>
                            <select id="filter-status">
                                <option value="">All Statuses</option>
                                <option value="awaiting_payment">Awaiting Payment</option>
                                <option value="pending">Pending</option>
                                <option value="accepted">Accepted</option>
                                <option value="rejected">Rejected</option>
                                <option value="expired">Expired (unpaid)</option>
                            </select>
                        </div>
                        <div>
                            <label for="filter-transfer">Registration:</label>
                            <select id="filter-transfer">
                                <option value="">All</option>
                                <?php foreach (TeamOversight_Trials::registration_types() as $registration_type): ?>
                                    <option value="<?php echo esc_attr($registration_type); ?>"><?php echo esc_html($registration_type); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                    </div>
                </div>
                
                <!-- Bulk Actions -->
                <div class="bulk-actions" style="margin: 10px 0; padding: 15px; background: #f0f8ff; border: 1px solid #007cba; border-radius: 4px;">
                    <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                        <div>
                            <strong>Bulk Actions:</strong>
                        </div>
                        <div>
                            <label for="bulk-team-select">Assign Selected to Team:</label>
                            <select id="bulk-team-select" style="width: 200px;">
                                <option value="">Select Team</option>
                                <?php 
                                $database = new TeamOversight_Database();
                                $teams = $database->get_teams($season);
                                foreach ($teams as $code => $name): 
                                ?>
                                    <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($code); ?></option>
                                <?php endforeach; ?>
                            </select>
                            <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                                <?php $bulk_cutoff = TeamOversight_Fees::latest_start_date($season); ?>
                                <label for="bulk-start-date">from</label>
                                <input type="date" id="bulk-start-date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" min="<?php echo esc_attr(TeamOversight_Fee_Timeline::typo_guard($season)); ?>"<?php echo $bulk_cutoff !== null ? ' max="' . esc_attr($bulk_cutoff) . '"' : ''; ?> title="<?php echo esc_attr('Start date. ' . TeamOversight_Fee_Timeline::cutoff_note($season)); ?>">
                            <?php endif; ?>
                            <button type="button" id="bulk-accept-btn" class="button button-primary" disabled>Accept Selected</button>
                        </div>
                        <div>
                            <button type="button" id="bulk-reject-btn" class="button" disabled>Reject Selected</button>
                        </div>
                        <div>
                            <span id="selected-count" style="font-style: italic; color: #666;">0 selected</span>
                        </div>
                    </div>
                </div>
                
                <table class="wp-list-table widefat fixed striped" id="trials-table">
                    <thead>
                        <tr>
                            <th style="width: 40px;">
                                <input type="checkbox" id="select-all-trials" title="Select all visible trials">
                            </th>
                            <th style="width: 55px;">Trial #</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Interested Teams</th>
                            <th>Positions</th>
                            <th title="VV registration type: worked out from the application (Youth State League at another club counts as a free agent), or set here by an admin">Registration</th>
                            <?php if ($fee_cover_on): ?>
                                <th title="The club covers this player's playing fee for the season (a Premier League MVP, say): they pay the supporter fee for their category, their offer quotes it and the deposit is all of it. Life members pay their playing fee as usual.">Fee cover</th>
                            <?php endif; ?>
                            <th>Status</th>
                            <th>Payment</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($trials as $trial):
                            $interested_teams = json_decode($trial->interested_teams, true);
                            $positions = json_decode($trial->preferred_positions, true);
                            $form_data = !empty($trial->form_data) ? json_decode($trial->form_data, true) : array();
                            $gender_trialling = isset($form_data['Trialling For']) ? $form_data['Trialling For'] : '';
                            $registration = TeamOversight_Trials::registration_type($trial);
                            $registration_auto = TeamOversight_Trials::worked_out_registration_type($trial);
                            $registration_override = isset($trial->registration_override) ? (string) $trial->registration_override : '';
                        ?>
                            <tr data-trial-id="<?php echo $trial->id; ?>" data-status="<?php echo esc_attr($trial->application_status); ?>" data-transfer="<?php echo esc_attr($registration); ?>">
                                <td>
                                    <?php if ($trial->application_status === 'pending'): ?>
                                        <input type="checkbox" class="trial-checkbox" value="<?php echo $trial->id; ?>" data-email="<?php echo esc_attr($trial->email); ?>" data-season="<?php echo esc_attr($trial->season); ?>">
                                    <?php endif; ?>
                                </td>
                                <td><strong>#<?php echo intval($trial->trial_number); ?></strong></td>
                                <td><?php echo esc_html($trial->name); ?></td>
                                <td><?php echo esc_html($trial->email); ?></td>
                                <td>
                                    <?php echo esc_html(implode(', ', $interested_teams)); ?>
                                    <?php if ($gender_trialling): ?><br><small>(<?php echo esc_html($gender_trialling); ?>)</small><?php endif; ?>
                                    <?php if (!empty($selections_by_app[$trial->id])): ?>
                                        <br>
                                        <?php foreach ($selections_by_app[$trial->id] as $selection):
                                            $chip_classes = array('selected' => 'status-accepted', 'training_only' => 'status-awaiting_payment', 'tentative' => 'status-pending', 'rejected' => 'status-rejected');
                                            $chip_class = isset($chip_classes[$selection->status]) ? $chip_classes[$selection->status] : 'status-pending';
                                        ?>
                                            <span class="<?php echo $chip_class; ?>" style="margin-right: 3px;"><?php
                                                if ($chip_offers_on) {
                                                    $chip_offer = isset($chip_offer_index[$trial->id][$selection->team]) ? $chip_offer_index[$trial->id][$selection->team] : null;
                                                    echo esc_html($selection->team . ': ' . TeamOversight_Offers::chip($chip_offer, $selection->status, array('season' => $season)));
                                                } else {
                                                    echo esc_html($selection->team . ': ' . ucwords(str_replace('_', ' ', $selection->status)));
                                                }
                                            ?></span>
                                        <?php endforeach; ?>
                                    <?php endif; ?>
                                </td>
                                <td><?php echo esc_html(implode(', ', $positions)); ?></td>
                                <td>
                                    <?php // Worked out from the answers (Auto), or the club's call for this application, e.g. a YSL player who also played State League games is a transfer after all. ?>
                                    <form method="post" style="display: inline;">
                                        <input type="hidden" name="trial_id" value="<?php echo intval($trial->id); ?>">
                                        <input type="hidden" name="action" value="set_trial_registration">
                                        <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        <select name="registration_override" onchange="this.form.submit()" style="font-size: 12px; max-width: 170px;" title="Registration type for this application">
                                            <option value=""<?php selected($registration_override, ''); ?>>Auto: <?php echo esc_html($registration_auto !== '' ? $registration_auto : '—'); ?></option>
                                            <?php foreach (TeamOversight_Trials::registration_types() as $registration_type): ?>
                                                <option value="<?php echo esc_attr($registration_type); ?>"<?php selected($registration_override, $registration_type); ?>><?php echo esc_html($registration_type); ?> (set by club)</option>
                                            <?php endforeach; ?>
                                        </select>
                                        <noscript><input type="submit" class="button button-small" value="Save"></noscript>
                                    </form>
                                    <?php if ($registration_override !== ''): ?>
                                        <?php $override_by = !empty($trial->registration_override_by) ? get_userdata($trial->registration_override_by) : false; ?>
                                        <br><small style="color: #996800;">Set by <?php echo esc_html($override_by ? $override_by->display_name : 'an admin'); ?><?php echo !empty($trial->registration_override_at) ? ', ' . esc_html(mysql2date('j M Y', $trial->registration_override_at)) : ''; ?></small>
                                    <?php endif; ?>
                                </td>
                                <?php if ($fee_cover_on): ?>
                                    <?php
                                    // 1.88.0 review: how many offers of this application are out (sent or accepted), from the offers
                                    // this page already read, so Cover playing fee can ask first without a query per row.
                                    $cover_open = 0;
                                    foreach (isset($chip_offer_index[$trial->id]) ? $chip_offer_index[$trial->id] : array() as $cover_offer) {
                                        if (in_array($cover_offer->state, array(TeamOversight_Offers::SENT, TeamOversight_Offers::ACCEPTED), true)) {
                                            $cover_open++;
                                        }
                                    }
                                    ?>
                                    <td><?php echo TeamOversight_Fee_Cover::render_application_cell($trial, $chip_offers_on ? $cover_open : null); ?></td>
                                <?php endif; ?>
                                <td>
                                    <span class="status-<?php echo esc_attr($trial->application_status); ?>">
                                        <?php echo esc_html(ucwords(str_replace('_', ' ', $trial->application_status))); ?>
                                    </span>
                                </td>
                                <td>
                                    <?php if (!empty($trial->order_id)): ?>
                                        <a href="<?php echo esc_url(admin_url('post.php?post=' . intval($trial->order_id) . '&action=edit')); ?>">Order #<?php echo intval($trial->order_id); ?></a>
                                    <?php elseif ($trial->application_status === 'awaiting_payment'): ?>
                                        <span style="color: #996800;">Unpaid</span>
                                    <?php elseif ($trial->application_status === 'expired'): ?>
                                        <span style="color: #a00;">Never paid</span>
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if ($trial->application_status === 'awaiting_payment' || $trial->application_status === 'expired'): ?>
                                        <form method="post" style="display: inline;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="mark_trial_paid">
                                            <input type="submit" class="button" value="Mark as Paid" onclick="return confirm('Mark this application as paid (payment received outside the site)? It will move to the review queue.')">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                        <form method="post" class="waive-fee-form" style="display: inline-block; margin: 4px 0;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="waive_trial_fee">
                                            <input type="text" name="waive_reason" placeholder="Reason, e.g. played last season" required maxlength="120" style="width: 190px; font-size: 12px;">
                                            <input type="submit" class="button" value="Waive fee">
                                            <br><span class="description" style="font-size: 11px;">Visible to admins only</span>
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                        <form method="post" style="display: inline;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="reject_trial">
                                            <input type="submit" class="button" value="Reject" onclick="return confirm('Are you sure?')">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                    <?php elseif ($trial->application_status === 'pending'): ?>
                                        <form method="post" style="display: inline;">
                                            <select name="assigned_team" required style="max-width: 150px; font-size: 12px;">
                                                <option value="">Select Team</option>
                                                <?php 
                                                $database = new TeamOversight_Database();
                                                $teams = $database->get_teams($season);
                                                foreach ($teams as $code => $name): 
                                                ?>
                                                    <option value="<?php echo esc_attr($code); ?>" title="<?php echo esc_attr($name); ?>"><?php echo esc_html($code); ?></option>
                                                <?php endforeach; ?>
                                            </select>
                                            <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                                                <?php $accept_cutoff = TeamOversight_Fees::latest_start_date($season); ?>
                                                <input type="date" name="start_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" min="<?php echo esc_attr(TeamOversight_Fee_Timeline::typo_guard($season)); ?>"<?php echo $accept_cutoff !== null ? ' max="' . esc_attr($accept_cutoff) . '"' : ''; ?> required title="<?php echo esc_attr('Start date. ' . TeamOversight_Fee_Timeline::cutoff_note($season)); ?>" style="font-size: 12px;">
                                            <?php endif; ?>
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="accept_trial">
                                            <input type="submit" class="button button-primary" value="Accept">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                        
                                        <form method="post" style="display: inline;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="reject_trial">
                                            <input type="submit" class="button" value="Reject" onclick="return confirm('Are you sure?')">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                    <?php elseif ($trial->application_status === 'accepted'): ?>
                                        <span><?php echo esc_html($trial->assigned_team); ?></span>
                                        <form method="post" style="display: inline; margin-left: 10px;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="undo_trial">
                                            <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                                                <input type="submit" class="button" value="Undo Assignment" onclick="return confirm('<?php echo esc_js('Undo takes the player off every team on this application as if they were never on them: those places are removed and charged nothing, and the application goes back to pending. If they played, use Stopped playing on their Fee timeline (Member Lookup) instead. Undo this assignment?'); ?>')">
                                            <?php else: ?>
                                            <input type="submit" class="button" value="Undo Assignment" onclick="return confirm('Are you sure you want to undo this assignment?')">
                                            <?php endif; ?>
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                    <?php elseif ($trial->application_status === 'rejected'): ?>
                                        <span>Rejected</span>
                                        <form method="post" style="display: inline; margin-left: 10px;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="undo_trial">
                                            <input type="submit" class="button" value="Undo Rejection" onclick="return confirm('Are you sure you want to undo this rejection?')">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                    <?php else: ?>
                                        <?php echo esc_html($trial->assigned_team ?: 'N/A'); ?>
                                    <?php endif; ?>
                                    <?php if (!empty($form_data)): ?>
                                        <button type="button" class="button button-small" onclick="toggleTrialDetails(<?php echo $trial->id; ?>)">Details</button>
                                    <?php endif; ?>
                                    <?php if ($trial->application_status !== 'accepted'): ?>
                                        <form method="post" style="display: inline;">
                                            <input type="hidden" name="trial_id" value="<?php echo $trial->id; ?>">
                                            <input type="hidden" name="action" value="delete_trial">
                                            <input type="submit" class="button button-small" style="color: #a00;" value="Delete" onclick="return confirm('Permanently delete this application, including its coach verdicts and notes? The player will be able to submit a new one. This cannot be undone.')">
                                            <?php wp_nonce_field('process_trial', 'trial_nonce'); ?>
                                        </form>
                                    <?php endif; ?>
                                </td>
                            </tr>
                            <?php if (!empty($form_data)): ?>
                                <tr class="trial-details-row" id="trial-details-<?php echo $trial->id; ?>" data-sort-child style="display: none;">
                                    <td colspan="<?php echo $fee_cover_on ? 11 : 10; ?>" style="background: #f8f9fa; padding: 15px 25px;">
                                        <table class="trial-details-table">
                                            <?php foreach ($form_data as $question => $answer): ?>
                                                <?php if ($answer !== '' && $answer !== null): ?>
                                                    <tr>
                                                        <th style="text-align: left; padding: 3px 25px 3px 0; white-space: nowrap; vertical-align: top; color: #555;"><?php echo esc_html($question); ?></th>
                                                        <td style="padding: 3px 0;"><?php echo nl2br(esc_html(is_array($answer) ? implode(', ', $answer) : $answer)); ?></td>
                                                    </tr>
                                                <?php endif; ?>
                                            <?php endforeach; ?>
                                        </table>
                                    </td>
                                </tr>
                            <?php endif; ?>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p>No trial applications found for this season.</p>
            <?php endif; ?>
            
            <style>
            .bulk-actions {
                background: linear-gradient(135deg, #f0f8ff 0%, #e6f3ff 100%);
                border-left: 4px solid #007cba;
            }
            .bulk-actions button:disabled {
                opacity: 0.6;
                cursor: not-allowed;
            }
            .trial-checkbox {
                transform: scale(1.2);
                margin: 0;
            }
            #select-all-trials {
                transform: scale(1.2);
                margin: 0;
            }
            .status-pending {
                color: #856404;
                background-color: #fff3cd;
                border: 1px solid #ffeaa7;
                padding: 2px 8px;
                border-radius: 3px;
                font-size: 11px;
                font-weight: bold;
            }
            .status-accepted {
                color: #155724;
                background-color: #d4edda;
                border: 1px solid #c3e6cb;
                padding: 2px 8px;
                border-radius: 3px;
                font-size: 11px;
                font-weight: bold;
            }
            .status-awaiting_payment {
                color: #1864ab;
                background-color: #e7f5ff;
                border: 1px solid #74c0fc;
                padding: 2px 8px;
                border-radius: 3px;
                font-size: 11px;
                font-weight: bold;
            }
            .status-expired {
                color: #666;
                background-color: #eee;
                border: 1px solid #ccc;
                padding: 2px 8px;
                border-radius: 3px;
                font-size: 11px;
                font-weight: bold;
            }
            .status-rejected {
                color: #721c24;
                background-color: #f8d7da;
                border: 1px solid #f5c6cb;
                padding: 2px 8px;
                border-radius: 3px;
                font-size: 11px;
                font-weight: bold;
            }
            #selected-count {
                font-weight: bold;
                padding: 5px 10px;
                background: rgba(0, 124, 186, 0.1);
                border-radius: 3px;
            }
            </style>
            
            <script>
            // Trial applications filtering
            function toggleTrialDetails(trialId) {
                const row = document.getElementById('trial-details-' + trialId);
                if (row) {
                    row.style.display = row.style.display === 'none' ? '' : 'none';
                }
            }

            function filterTrials() {
                const search = document.getElementById('search-trials').value.toLowerCase();
                const statusFilter = document.getElementById('filter-status').value;
                const transferFilter = document.getElementById('filter-transfer').value;
                
                const rows = document.querySelectorAll('#trials-table tbody tr');
                let visiblePendingCount = 0;
                
                rows.forEach(row => {
                    // Detail rows collapse whenever filters change.
                    if (row.classList.contains('trial-details-row')) {
                        row.style.display = 'none';
                        return;
                    }

                    const text = row.textContent.toLowerCase();
                    const status = row.dataset.status;
                    const transfer = row.dataset.transfer;

                    const matchesSearch = search === '' || text.includes(search);
                    const matchesStatus = statusFilter === '' || status === statusFilter;
                    const matchesTransfer = transferFilter === '' || transfer === transferFilter;

                    const visible = matchesSearch && matchesStatus && matchesTransfer;
                    row.style.display = visible ? '' : 'none';
                    
                    if (visible && status === 'pending') {
                        visiblePendingCount++;
                    }
                });
                
                // Update select all checkbox and bulk actions based on filtered results
                updateSelectAllState();
                updateBulkActionButtons();
            }
            
            // Bulk operations functionality
            function updateSelectedCount() {
                const selectedCheckboxes = document.querySelectorAll('.trial-checkbox:checked');
                const count = selectedCheckboxes.length;
                document.getElementById('selected-count').textContent = count + ' selected';
                updateBulkActionButtons();
            }
            
            function updateBulkActionButtons() {
                const selectedCheckboxes = document.querySelectorAll('.trial-checkbox:checked');
                const hasSelection = selectedCheckboxes.length > 0;
                
                document.getElementById('bulk-accept-btn').disabled = !hasSelection;
                document.getElementById('bulk-reject-btn').disabled = !hasSelection;
            }
            
            function updateSelectAllState() {
                const visibleCheckboxes = Array.from(document.querySelectorAll('.trial-checkbox')).filter(cb => {
                    return cb.closest('tr').style.display !== 'none';
                });
                const checkedCheckboxes = visibleCheckboxes.filter(cb => cb.checked);
                const selectAllCheckbox = document.getElementById('select-all-trials');
                
                if (visibleCheckboxes.length === 0) {
                    selectAllCheckbox.indeterminate = false;
                    selectAllCheckbox.checked = false;
                } else if (checkedCheckboxes.length === visibleCheckboxes.length) {
                    selectAllCheckbox.indeterminate = false;
                    selectAllCheckbox.checked = true;
                } else if (checkedCheckboxes.length > 0) {
                    selectAllCheckbox.indeterminate = true;
                    selectAllCheckbox.checked = false;
                } else {
                    selectAllCheckbox.indeterminate = false;
                    selectAllCheckbox.checked = false;
                }
            }
            
            // Select all functionality
            document.getElementById('select-all-trials').addEventListener('change', function() {
                const visibleCheckboxes = Array.from(document.querySelectorAll('.trial-checkbox')).filter(cb => {
                    return cb.closest('tr').style.display !== 'none';
                });
                
                visibleCheckboxes.forEach(checkbox => {
                    checkbox.checked = this.checked;
                });
                
                updateSelectedCount();
            });
            
            // Individual checkbox change
            document.addEventListener('change', function(e) {
                if (e.target.classList.contains('trial-checkbox')) {
                    updateSelectedCount();
                    updateSelectAllState();
                }
            });
            
            // Bulk accept functionality
            document.getElementById('bulk-accept-btn').addEventListener('click', function() {
                const selectedCheckboxes = document.querySelectorAll('.trial-checkbox:checked');
                const teamSelect = document.getElementById('bulk-team-select');
                
                if (selectedCheckboxes.length === 0) {
                    alert('Please select at least one trial application.');
                    return;
                }
                
                if (!teamSelect.value) {
                    alert('Please select a team for the assignments.');
                    teamSelect.focus();
                    return;
                }
                
                if (!confirm(`Accept ${selectedCheckboxes.length} trial application(s) and assign to ${teamSelect.options[teamSelect.selectedIndex].text}?`)) {
                    return;
                }
                
                performBulkAction('bulk_accept', selectedCheckboxes, teamSelect.value);
            });
            
            // Bulk reject functionality
            document.getElementById('bulk-reject-btn').addEventListener('click', function() {
                const selectedCheckboxes = document.querySelectorAll('.trial-checkbox:checked');
                
                if (selectedCheckboxes.length === 0) {
                    alert('Please select at least one trial application.');
                    return;
                }
                
                if (!confirm(`Reject ${selectedCheckboxes.length} trial application(s)?`)) {
                    return;
                }
                
                performBulkAction('bulk_reject', selectedCheckboxes);
            });
            
            // Perform bulk action via AJAX
            function performBulkAction(action, checkboxes, team = null) {
                const trialIds = Array.from(checkboxes).map(cb => cb.value);
                const button = action === 'bulk_accept' ? document.getElementById('bulk-accept-btn') : document.getElementById('bulk-reject-btn');
                
                // Disable buttons and show loading
                button.disabled = true;
                button.textContent = button.textContent.replace('Selected', 'Processing...');
                
                const formData = new FormData();
                formData.append('action', action + '_trials');
                formData.append('trial_ids', JSON.stringify(trialIds));
                if (team) {
                    formData.append('assigned_team', team);
                }
                // 2027+: the start date for everyone accepted (checked on the
                // server before anything is written).
                const bulkStart = document.getElementById('bulk-start-date');
                if (bulkStart && action === 'bulk_accept') {
                    formData.append('start_date', bulkStart.value);
                }
                formData.append('bulk_trial_nonce', '<?php echo wp_create_nonce('bulk_trial_action'); ?>');
                
                fetch(ajaxurl, {
                    method: 'POST',
                    body: formData
                })
                .then(response => response.json())
                .then(data => {
                    if (data.success) {
                        alert(data.data.message);
                        location.reload(); // Refresh the page to show updated status
                    } else {
                        alert('Error: ' + (data.data || 'Unknown error occurred'));
                    }
                })
                .catch(error => {
                    alert('Error: ' + error.message);
                })
                .finally(() => {
                    // Reset button states
                    button.disabled = false;
                    button.textContent = button.textContent.replace('Processing...', 'Selected');
                });
            }
            
            // Keyboard shortcuts
            document.addEventListener('keydown', function(e) {
                if (e.ctrlKey && e.key === 'a' && e.target.closest('#trials-table')) {
                    e.preventDefault();
                    document.getElementById('select-all-trials').click();
                }
            });
            
            // Event listeners for filtering
            document.getElementById('search-trials').addEventListener('input', filterTrials);
            document.getElementById('filter-status').addEventListener('change', filterTrials);
            document.getElementById('filter-transfer').addEventListener('change', filterTrials);
            
            // Initialize bulk action buttons state
            updateBulkActionButtons();
            </script>
        </div>
        <?php
    }
    
    private function render_invoices_table() {
        global $wpdb;
        
        $season = $this->get_current_season();
        
        // One row per invoice: assignments are aggregated into a team list
        // (multi-team players and coach+player dual roles would otherwise
        // duplicate the row per assignment).
        // 1.96.4: the invoice's account is its user_id (its email only when it
        // has none), and a place is the invoice's when it belongs to that
        // account (by email only when either row has no user_id), so a player
        // who changed their account email keeps their name, teams and team filter.
        $invoices = $wpdb->get_results($wpdb->prepare("
            SELECT
                inv.*,
                UNIX_TIMESTAMP(inv.created_date) AS created_ts,
                MAX(u.display_name) AS name,
                GROUP_CONCAT(DISTINCT ta.team ORDER BY ta.team SEPARATOR '|') AS team_codes
            FROM {$wpdb->prefix}team_invoices inv
            LEFT JOIN {$wpdb->users} u ON (inv.user_id = u.ID OR ((inv.user_id IS NULL OR inv.user_id = 0) AND inv.email = u.user_email))
            LEFT JOIN {$wpdb->prefix}team_assignments ta ON inv.season = ta.season AND ta.is_active = 1
                AND ((ta.user_id > 0 AND ta.user_id = COALESCE(NULLIF(inv.user_id, 0), u.ID))
                    OR ((ta.user_id IS NULL OR ta.user_id = 0 OR inv.user_id IS NULL OR inv.user_id = 0) AND ta.email = inv.email))
            WHERE inv.season = %s
            GROUP BY inv.id
            ORDER BY inv.created_date DESC
        ", $season));
        
        $database = new TeamOversight_Database();
        $teams = $database->get_teams($season);

        // 1.77.0: Deposit pending / Held / Forfeited tags from the offers, one query
        // (empty before 2027 and on a site that never made an offer).
        $offer_tags = class_exists('TeamOversight_Offers') ? TeamOversight_Offers::invoice_tags($season) : array('by_user' => array(), 'by_email' => array());
        $offer_tag_html = function ($invoice) use ($offer_tags) {
            $tags = array();
            if (intval($invoice->user_id) > 0 && isset($offer_tags['by_user'][intval($invoice->user_id)])) {
                $tags = $offer_tags['by_user'][intval($invoice->user_id)];
            } elseif (intval($invoice->user_id) <= 0 && isset($offer_tags['by_email'][strtolower((string) $invoice->email)])) {
                $tags = $offer_tags['by_email'][strtolower((string) $invoice->email)];
            }
            $words = array(
                // 1.93.2: named as the coach portal's flow step is (Deposit pending); plain Deposit read as a deposit already paid.
                'deposit' => array('Deposit pending', 'The player has accepted an offer and isn\'t locked in yet. This invoice holds what they pay toward the deposit until they are.'),
                'held' => array('Held', 'An offer that ended with a deposit held for the player or still to be settled. See Held deposits on the Offers page.'),
                'forfeited' => array('Forfeited', 'An offer that ended with the deposit kept by the club (a negative forfeit line in the ledger).'),
            );
            $out = '';
            foreach ($words as $key => $word) {
                if (!empty($tags[$key])) {
                    $out .= ' <small class="offer-tag" style="background:#eef3fb;border:1px solid #c9d6ee;border-radius:3px;padding:0 5px;white-space:nowrap;" title="' . esc_attr($word[1]) . '">' . esc_html($word[0]) . '</small>';
                }
            }
            return $out;
        };
        
        // Payments ledger for this season's invoices, keyed by invoice.
        $payments_by_invoice = array();
        $payment_rows = $wpdb->get_results($wpdb->prepare("
            SELECT p.invoice_id, p.amount, p.source, DATE(p.created_date) AS paid_date
            FROM {$wpdb->prefix}team_invoice_payments p
            JOIN {$wpdb->prefix}team_invoices i ON i.id = p.invoice_id
            WHERE i.season = %s
            ORDER BY p.created_date
        ", $season));
        foreach ($payment_rows as $payment) {
            if (!isset($payments_by_invoice[$payment->invoice_id])) {
                $payments_by_invoice[$payment->invoice_id] = array('count' => 0, 'total' => 0, 'lines' => array());
            }
            $payments_by_invoice[$payment->invoice_id]['count']++;
            $payments_by_invoice[$payment->invoice_id]['total'] += floatval($payment->amount);
            $payments_by_invoice[$payment->invoice_id]['lines'][] = $payment->paid_date . ': $' . number_format($payment->amount, 2) . ' (' . $payment->source . ')';
        }

        $season_dates = TeamOversight_Fees::get_season_dates($season);
        $timeline_season = TeamOversight_Fees::timeline_applies($season);
        $payment_window = $timeline_season ? TeamOversight_Fees::get_payment_window($season) : null;

        // 2027+: every row's places and behind-clock floors in two queries,
        // so the Overdue column (each player's own schedule) and the fee
        // breakdowns cost no query per row for them.
        TeamOversight_Fee_Timeline::preload_for_invoices($invoices);

        // One fees instance with matrix lookups cached: every row works out
        // its fee breakdown.
        $breakdown_fees = new TeamOversight_Fees();
        $breakdown_fees->enable_rate_cache();

        // Fees set with Edit Fee whose owner is on no team this season any
        // more: leaving didn't change the fee (it's manual), so flag them
        // for the treasurer rather than re-pricing. Matched by account or
        // email, so an older email snapshot doesn't hide a current team.
        $manual_off_team = array();
        foreach ($invoices as $invoice) {
            if (intval($invoice->fee_overridden) !== 1) {
                continue;
            }
            $owner_uid = intval($invoice->user_id) > 0 ? intval($invoice->user_id) : TeamOversight_Fees::resolve_user_id($invoice->email);
            $on_team = $wpdb->get_var($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_assignments
                WHERE (user_id = %d OR email = %s) AND season = %s AND is_active = 1 LIMIT 1
            ", $owner_uid, $invoice->email, $invoice->season));
            if (!$on_team) {
                $manual_off_team[$invoice->id] = $invoice->name ? $invoice->name : $invoice->email;
            }
        }

        // Each person's standing (the same rule the coach portal shows):
        // how long they've been behind across all their invoices, and the
        // one-month flag that means they shouldn't train.
        $standing_people = array();
        foreach ($invoices as $invoice) {
            $standing_people[$invoice->id] = array('user_id' => intval($invoice->user_id), 'email' => $invoice->email);
        }
        $standings = TeamOversight_Payments::get_fee_standings($standing_people, $season);
        $flagged_names = array();
        foreach ($invoices as $invoice) {
            if (!empty($standings[$invoice->id]['flagged'])) {
                $flagged_names[] = $invoice->name ? $invoice->name : $invoice->email;
            }
        }
        // Players on a team this season with no invoice for it yet, flagged
        // by an earlier season's fees: the coach portal shows them, but they
        // have no row here.
        $rowless_flagged = array();
        $team_players = $wpdb->get_results($wpdb->prepare("
            SELECT MAX(ta.user_id) AS user_id, MAX(ta.email) AS email, MAX(u.display_name) AS name
            FROM {$wpdb->prefix}team_assignments ta
            LEFT JOIN {$wpdb->users} u ON u.ID = ta.user_id
            WHERE ta.season = %s AND ta.is_active = 1 AND ta.role IN ('playing_member', 'training_only')
            GROUP BY COALESCE(NULLIF(ta.user_id, 0), ta.email)
        ", $season));
        $player_people = array();
        foreach ($team_players as $i => $player) {
            $player_people[$i] = array('user_id' => intval($player->user_id), 'email' => $player->email);
        }
        foreach (TeamOversight_Payments::get_fee_standings($player_people, $season) as $i => $player_standing) {
            if ($player_standing['flagged'] && !$player_standing['has_invoice']) {
                $label = $team_players[$i]->name ? $team_players[$i]->name : $team_players[$i]->email;
                $rowless_flagged[] = $player_standing['other_seasons'] ? $label . ' (' . implode(', ', $player_standing['other_seasons']) . ')' : $label;
            }
        }

        ?>
        <style>
            #invoices-table .fee-info-cell { font-size: 11px; }
            #invoices-table thead th:nth-child(5) { width: 320px; }
            .fee-breakdown { margin-top: 4px; }
            .fee-breakdown summary { cursor: pointer; color: #2271b1; font-size: 12px; }
            .fee-breakdown-flag { color: #b32d2e; font-weight: 600; }
            .fee-breakdown-body { margin-top: 6px; padding: 8px 10px; background: #f6f7f7; border: 1px solid #dcdcde; border-radius: 4px; font-size: 12px; min-width: 300px; }
            .fee-breakdown-body ul { margin: 2px 0 6px 16px; list-style: disc; }
            .fee-breakdown-body li { margin: 0; }
            .fee-breakdown-stretch { margin: 8px 0 2px; }
            .fee-breakdown-stretch:first-child { margin-top: 0; }
            .fee-breakdown-sums { width: 100%; border-collapse: collapse; margin-bottom: 4px; }
            .fee-breakdown-sums td { padding: 2px 0; vertical-align: top; }
            .fee-breakdown-sums td:last-child { text-align: right; white-space: nowrap; padding-left: 10px; }
            .fee-breakdown-total { margin: 6px 0 0; padding-top: 6px; border-top: 1px solid #c3c4c7; }
            .fee-breakdown-warn { margin: 6px 0 0; color: #b32d2e; }
            .fee-manual { color: #8a4b00; font-weight: 600; }
            .fee-manual-off-team { color: #b32d2e; }
            .fee-standing { display: inline-block; margin-top: 3px; padding: 1px 6px; border-radius: 3px; font-size: 11px; font-weight: 600; line-height: 1.6; }
            .fee-standing-flagged { background: #fce8e8; color: #a00; border: 1px solid #e3a1a1; }
            .fee-standing-arrangement { background: #e8f0fb; color: #1d4f91; border: 1px solid #a9c2e6; }
            .fee-standing-note { color: #646970; }
            /* The table has fixed column widths: let long button labels wrap rather than spill out. */
            #invoices-table td:last-child .button { max-width: 100%; height: auto; min-height: 30px; white-space: normal; line-height: 1.3; padding-top: 4px; padding-bottom: 4px; }
        </style>
        <div class="wrap">
            <h1>Payment Management</h1>

            <div class="season-filter">
                <label for="season-select">Season:</label>
                <select id="season-select" onchange="location.href=this.value;">
                    <?php
                    $available_seasons = $this->get_available_seasons('main');
                    foreach ($available_seasons as $available_season): ?>
                        <option value="<?php echo esc_url(admin_url('admin.php?page=team-oversight-invoices&season=' . $available_season)); ?>" <?php selected($season, $available_season); ?>><?php echo esc_html($available_season); ?></option>
                    <?php endforeach; ?>
                </select>
                <?php if ($season_dates && $payment_window): ?>
                    <span class="description" style="margin-left: 15px;"><?php echo esc_html('Fees cover ' . TeamOversight_Fee_Timeline::format_date($season_dates['start']) . ' – ' . TeamOversight_Fee_Timeline::format_date($season_dates['end']) . '; they fall due from each player\'s start (not before ' . TeamOversight_Fee_Timeline::format_date($payment_window['from']) . ') to ' . TeamOversight_Fee_Timeline::format_date($payment_window['to']) . '; a player who stops owes the rest at once.'); ?></span>
                <?php elseif ($season_dates): ?>
                    <span class="description" style="margin-left: 15px;">Season runs <?php echo esc_html($season_dates['start']); ?> &ndash; <?php echo esc_html($season_dates['end']); ?>; fees fall due linearly between these dates.</span>
                <?php else: ?>
                    <span class="description" style="margin-left: 15px; color: #996800;">No season dates set — nothing shows as overdue and pro-rata is off. Set them in <a href="<?php echo esc_url(admin_url('admin.php?page=team-oversight-fees&season=' . $season)); ?>">Configuration</a>.</span>
                <?php endif; ?>
            </div>

            <details class="import-export-section" style="margin: 15px 0; padding: 10px 15px; background: #fff; border: 1px solid #ccd0d4;">
                <summary style="cursor: pointer; font-weight: 600;">
                    Payment settings — member payment product
                    <?php $payment_product_id = intval(get_option(TeamOversight_Payments::PAYMENT_PRODUCT_OPTION)); ?>
                    <?php if ($payment_product_id): ?>
                        <span style="color: #1a7a2e;">(active: #<?php echo $payment_product_id; ?> <?php echo esc_html(get_the_title($payment_product_id)); ?>)</span>
                    <?php else: ?>
                        <span style="color: #996800;">(not set — members cannot pay online)</span>
                    <?php endif; ?>
                </summary>
                <p class="description">The product used when members pay fees via the [member_fees] page. Its price is overridden with whatever amount the member chooses, so create a dedicated product (e.g. "Membership Fee Payment") with price 0 and select it here. Paid orders reduce the member's outstanding balance automatically.</p>
                <form method="post">
                    <select name="payment_product" style="max-width: 400px;">
                        <option value="0">Disabled — no online fee payment</option>
                        <?php
                        $products = get_posts(array('post_type' => 'product', 'post_status' => 'publish', 'numberposts' => 500, 'orderby' => 'title', 'order' => 'ASC'));
                        foreach ($products as $product_post): ?>
                            <option value="<?php echo $product_post->ID; ?>" <?php selected($payment_product_id, $product_post->ID); ?>><?php echo esc_html($product_post->post_title); ?> (#<?php echo $product_post->ID; ?>)</option>
                        <?php endforeach; ?>
                    </select>
                    <input type="submit" class="button button-primary" value="Save">
                    <input type="hidden" name="action" value="save_payment_settings">
                    <?php wp_nonce_field('save_payment_settings', 'payment_settings_nonce'); ?>
                </form>
                <p class="description" style="margin-top: 10px;">Overdue reminder emails (templates, schedule, preview, send) live in <a href="<?php echo admin_url('admin.php?page=team-oversight-emails'); ?>">VVL Oversight → Emails</a>.</p>
            </details>

            <?php if (!empty($manual_off_team)): ?>
                <div class="notice notice-warning inline">
                    <p><strong><?php echo count($manual_off_team); ?> fee(s) set by hand for people on no <?php echo esc_html($season); ?> team any more:</strong> <?php echo esc_html(implode(', ', $manual_off_team)); ?>.
                    Their fee was set with Edit Fee, so leaving their teams didn't change it. If they shouldn't owe it, use <em>Use calculated fee</em> on their row (it re-prices from their fee history: $0 if they left before the season started, otherwise what accrued while they were on a team), or Edit Fee to set the amount.</p>
                </div>
            <?php endif; ?>

            <?php if (!empty($flagged_names) || !empty($rowless_flagged)): ?>
                <div class="notice notice-error inline">
                    <?php if (!empty($flagged_names)): ?>
                        <p><strong><?php echo count($flagged_names); ?> <?php echo count($flagged_names) === 1 ? 'person is' : 'people are'; ?> a month or more behind on fees</strong> (all their seasons counted), so they shouldn't train; the coach portal tells the coaches of any team they're on as a player: <?php echo esc_html(implode(', ', $flagged_names)); ?>.</p>
                    <?php endif; ?>
                    <?php if (!empty($rowless_flagged)): ?>
                        <p><strong>Also flagged, on a <?php echo esc_html($season); ?> team with no <?php echo esc_html($season); ?> fee</strong>, for another season's fees: <?php echo esc_html(implode(', ', $rowless_flagged)); ?>. Their row is on that season's page.</p>
                    <?php endif; ?>
                    <p>If one has a payment plan agreed with the club, use <em>Arrangement</em> (or <em>Extend arrangement</em>) on any of their rows: it covers everything they still owe, every season, and their coaches then see <em>payment arrangement</em> instead.</p>
                </div>
            <?php endif; ?>

            <?php if (!empty($invoices)): ?>
                <div class="invoices-filters" style="margin: 20px 0; padding: 15px; background: #f9f9f9; border: 1px solid #ddd;">
                    <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                        <div>
                            <label for="search-invoices">Search:</label>
                            <input type="text" id="search-invoices" placeholder="Search name, email, invoice number..." style="width: 200px;">
                        </div>
                        <div>
                            <label for="filter-team">Team:</label>
                            <select id="filter-team">
                                <option value="">All Teams</option>
                                <?php foreach ($teams as $code => $name): ?>
                                    <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($code); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="filter-status">Payment Status:</label>
                            <select id="filter-status">
                                <option value="">All Statuses</option>
                                <option value="paid">Paid</option>
                                <option value="partial">Partial</option>
                                <option value="outstanding">Outstanding</option>
                            </select>
                        </div>
                        <div>
                            <label for="filter-standing">Schedule:</label>
                            <select id="filter-standing">
                                <option value="">Everyone</option>
                                <option value="behind">Behind (any)</option>
                                <option value="flagged">A month or more behind</option>
                                <option value="arrangement">Payment arrangement</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <table class="wp-list-table widefat fixed striped" id="invoices-table">
                    <thead>
                        <tr>
                            <th>ID</th>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Team</th>
                            <th>Fee Info</th>
                            <th>Season Fee</th>
                            <th>Paid</th>
                            <th>Outstanding</th>
                            <th>Overdue</th>
                            <th>Payments</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($invoices as $invoice): 
                            $payment_status = 'outstanding';
                            if ($invoice->outstanding_amount <= 0) {
                                $payment_status = 'paid';
                            } elseif ($invoice->outstanding_amount < $invoice->invoice_amount) {
                                $payment_status = 'partial';
                            }
                            
                            // Get user meta for fee calculation transparency
                            // (1.96.4: the invoice's account, by email only for a row with no user_id).
                            $user = intval($invoice->user_id) > 0 ? get_userdata(intval($invoice->user_id)) : get_user_by('email', $invoice->email);
                            $fee_info = 'N/A';
                            if ($user) {
                                $birth_date = get_user_meta($user->ID, 'birth_date', true);
                                $institution1 = get_user_meta($user->ID, 'institution1', true);
                                $degree1_type = get_user_meta($user->ID, 'degree1type', true);
                                $degree1_enddate = get_user_meta($user->ID, 'degree1enddate', true);
                                
                                // From 2027 the class follows VV's U19 cutoff for
                                // the season and judges alumni at the person's
                                // first fee record, so show those, not age today.
                                $season_rules = intval($invoice->season) >= TeamOversight_Fees::SEASON_CLASS_RULES_FROM;
                                $age = 'N/A';
                                $age_text = '';
                                $dob = str_replace('/', '-', trim((string) $birth_date));
                                if ($season_rules && preg_match('/^\d{4}-\d{2}-\d{2}$/', $dob)) {
                                    $age_text = ($dob >= TeamOversight_Database::get_dob_cutoff('u19', $invoice->season) ? 'U19' : 'not U19') . ' in ' . $invoice->season;
                                } elseif ($birth_date) {
                                    $today = new DateTime();
                                    $birthdate_obj = new DateTime($birth_date);
                                    $age = $today->diff($birthdate_obj)->y;
                                }
                                if ($age_text === '') {
                                    $age_text = "Age: {$age}";
                                }
                                
                                $institution_short = '';
                                if ($season_rules) {
                                    // 1.81.2: the institution the fee class follows
                                    // (TeamOversight_Profile_Rules, as
                                    // determine_fee_class()) and where it came from.
                                    $inst = TeamOversight_Profile_Rules::fee_institution_source(array(
                                        'MUSEligibilityCategory' => get_user_meta($user->ID, 'MUSEligibilityCategory', true),
                                        'institution1' => $institution1,
                                        'degree1enddate' => $degree1_enddate,
                                        'profile_confirmed_year' => get_user_meta($user->ID, 'profile_confirmed_year', true),
                                    ), $invoice->season);
                                    $inst_names = array('Melbourne University' => 'Melb Uni', 'Other University' => 'Other Uni');
                                    $inst_name = isset($inst_names[$inst['institution']]) ? $inst_names[$inst['institution']] : '';
                                    if ($inst['source'] === 'category') {
                                        $institution_short = ($inst_name !== '' ? $inst_name : 'Not student') . ' (category)';
                                    } elseif ($inst['source'] === 'institution1') {
                                        $institution_short = $inst_name . ' (old institution)';
                                    } elseif ($inst['meaning'] !== '') {
                                        // A student category that isn't confirmed for
                                        // the season and no old institution to fall back on.
                                        $institution_short = 'Category not confirmed';
                                    } elseif (is_scalar($institution1) && trim((string) $institution1) !== '') {
                                        // No (or an unknown) category, and an old
                                        // institution that isn't a university (Other).
                                        $institution_short = 'Not student (old institution)';
                                    }
                                } elseif ($institution1 === 'Melbourne University') {
                                    $institution_short = 'Melb Uni';
                                } elseif ($institution1 === 'Other University') {
                                    $institution_short = 'Other Uni';
                                } elseif ($institution1 === 'Other') {
                                    $institution_short = 'Other';
                                }
                                
                                $degree_short = '';
                                if ($degree1_type === 'Undergraduate') {
                                    $degree_short = 'UG';
                                } elseif ($degree1_type === 'Postgraduate') {
                                    $degree_short = 'PG';
                                } elseif ($degree1_type === 'Staff') {
                                    $degree_short = 'Staff';
                                }
                                
                                $status = 'Current';
                                $as_at = $season_rules ? strtotime(TeamOversight_Fees::fee_class_reference_time($invoice->email, $invoice->season)) : time();
                                if ($degree1_enddate && strtotime($degree1_enddate) < $as_at) {
                                    $status = 'Alumni';
                                }
                                
                                // The person's own class; juniors pay the JPL or
                                // YSL row (JPL/YSL before 2027) on junior-league
                                // teams (see breakdown).
                                $calculated_fee_class = $breakdown_fees->determine_person_fee_class($invoice->email, $invoice->season);

                                $fee_info = "{$age_text} | {$institution_short} | {$degree_short} | {$status} → {$calculated_fee_class}";
                            }
                            $fee_manual = intval($invoice->fee_overridden) === 1;
                            $breakdown = $breakdown_fees->fee_breakdown($invoice->email, $invoice->season);
                            $breakdown_html = $breakdown_fees->render_fee_breakdown($breakdown, $invoice->invoice_amount, $invoice->season, $fee_manual);
                            // 1.88.0: the club covers this person's playing fee (index lookups only: no query per row).
                            if (!empty($breakdown['fee_cover']['reason'])) {
                                $fee_info .= ' · fee covered (' . $breakdown['fee_cover']['reason'] . ')';
                            }
                            $manual_title = '';
                            if ($fee_manual) {
                                $setter = intval($invoice->fee_overridden_by) > 0 ? get_userdata(intval($invoice->fee_overridden_by)) : false;
                                $manual_title = 'Set by hand with Edit Fee'
                                    . ($setter ? ' by ' . $setter->display_name : '')
                                    . ($invoice->fee_overridden_at ? ' on ' . date('j M Y', strtotime($invoice->fee_overridden_at)) : '')
                                    . '. Team changes, Finalise and fee releases leave it as it is; Use calculated fee re-prices it.';
                            }
                        ?>
                            <?php
                            $standing = isset($standings[$invoice->id]) ? $standings[$invoice->id] : null;
                            // An arrangement is the person's: its badge and the filter
                            // show on every season's row. Extend (keeping the terms)
                            // appears where this row's fee is owing but not covered,
                            // because it was never included or was raised since; End,
                            // which ends it everywhere, wherever they have one.
                            $held = $standing ? $standing['arrangement_held'] : null;
                            if (intval($invoice->payment_arrangement) === 1) {
                                $held = array('note' => (string) $invoice->payment_arrangement_note, 'at' => (string) $invoice->payment_arrangement_at, 'by' => intval($invoice->payment_arrangement_by));
                            }
                            $row_covered = intval($invoice->payment_arrangement) === 1
                                && ((string) $invoice->fee_raised_at === '' || (string) $invoice->fee_raised_at <= (string) $invoice->payment_arrangement_at);
                            $arrangement_title = '';
                            if ($held) {
                                $agreed_by = $held['by'] > 0 ? get_userdata($held['by']) : false;
                                $arrangement_title = 'Payment arrangement'
                                    . ($agreed_by ? ' recorded by ' . $agreed_by->display_name : '')
                                    . ($held['at'] !== '' ? ' on ' . date('j M Y', strtotime($held['at'])) : '')
                                    . ($held['note'] !== '' ? ': ' . $held['note'] : '')
                                    . '. It covers what they owed when it was recorded, every season: still behind here, but never flagged as not to train.'
                                    . (!$row_covered && floatval($invoice->outstanding_amount) > 0 ? ' This fee isn\'t covered (added or raised since): Extend arrangement adds it.' : '');
                            }
                            ?>
                            <tr data-invoice-id="<?php echo $invoice->id; ?>" data-team="<?php echo esc_attr($invoice->team_codes ?: ''); ?>" data-status="<?php echo $payment_status; ?>"
                                data-behind="<?php echo $standing && $standing['overdue'] >= 1 ? '1' : '0'; ?>" data-flagged="<?php echo $standing && $standing['flagged'] ? '1' : '0'; ?>" data-arrangement="<?php echo $held ? '1' : '0'; ?>"
                                data-arrangement-note="<?php echo esc_attr($held ? $held['note'] : ''); ?>">
                                <td><?php echo $invoice->id; ?></td>
                                <?php
                                // 2027+: the name opens the person's Fee timeline
                                // (their account, else the one the email resolves
                                // to; no account, no link).
                                $timeline_uid = 0;
                                if (TeamOversight_Fees::timeline_applies($invoice->season)) {
                                    $timeline_uid = intval($invoice->user_id) > 0 ? intval($invoice->user_id) : intval(TeamOversight_Fees::resolve_user_id($invoice->email));
                                }
                                ?>
                                <?php if ($timeline_uid > 0): ?>
                                    <td><a class="fee-timeline-link" href="<?php echo esc_url(TeamOversight_Member_Lookup::profile_url($timeline_uid, '', $invoice->season)); ?>" title="Open their <?php echo esc_attr($invoice->season); ?> fee timeline"><?php echo esc_html($invoice->name !== null && $invoice->name !== '' ? $invoice->name : 'user #' . $timeline_uid); ?></a><?php echo $offer_tag_html($invoice); ?><?php echo class_exists('TeamOversight_Fee_Cover') ? TeamOversight_Fee_Cover::tag_html($timeline_uid, $invoice->season) : ''; ?></td>
                                <?php else: ?>
                                    <td><?php echo esc_html($invoice->name); ?><?php echo $offer_tag_html($invoice); ?></td>
                                <?php endif; ?>
                                <td><?php echo esc_html($invoice->email); ?></td>
                                <td><?php echo esc_html($invoice->team_codes ? str_replace('|', ', ', $invoice->team_codes) : 'N/A'); ?></td>
                                <td class="fee-info-cell"><span title="<?php echo esc_attr($fee_info); ?>"><?php echo esc_html($fee_info); ?></span><?php echo $breakdown_html; ?></td>
                                <td class="editable-invoice-amount" data-field="invoice_amount" data-value="<?php echo esc_attr($invoice->invoice_amount); ?>">
                                    <span class="display-value">$<?php echo number_format($invoice->invoice_amount, 2); ?></span>
                                    <input type="number" class="edit-value" value="<?php echo $invoice->invoice_amount; ?>" step="0.01" min="0" style="display: none; width: 80px;">
                                    <?php if ($fee_manual): ?>
                                        <br><small class="fee-manual" title="<?php echo esc_attr($manual_title); ?>">Manual fee &middot; calculated $<?php echo number_format($breakdown['total'], 2); ?></small>
                                        <?php if (isset($manual_off_team[$invoice->id])): ?>
                                            <br><small class="fee-manual-off-team">&#9888; On no team now &mdash; fee kept</small>
                                        <?php endif; ?>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    $<?php echo number_format(isset($payments_by_invoice[$invoice->id]) ? $payments_by_invoice[$invoice->id]['total'] : 0, 2); ?>
                                    <?php if (floatval($invoice->invoice_amount) >= 0.01): ?>
                                        <br><small class="fee-standing-note"><?php echo intval(floor(max(0, min(1, (floatval($invoice->invoice_amount) - floatval($invoice->outstanding_amount)) / floatval($invoice->invoice_amount))) * 100)); ?>% of the fee</small>
                                    <?php endif; ?>
                                </td>
                                <td class="outstanding-cell">
                                    $<?php echo number_format($invoice->outstanding_amount, 2); ?>
                                    <?php
                                    // Paid more than the (possibly reduced) fee? Surface the credit.
                                    $ledger_paid = isset($payments_by_invoice[$invoice->id]) ? $payments_by_invoice[$invoice->id]['total'] : 0;
                                    $credit = round($ledger_paid - floatval($invoice->invoice_amount), 2);
                                    if ($credit >= 0.01 && floatval($invoice->outstanding_amount) <= 0):
                                    ?>
                                        <br><small style="color: #1a7a2e;" title="They have paid more than the current fee — reduce a future fee or refund via Record Payment with a negative amount.">in credit $<?php echo number_format($credit, 2); ?></small>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php $overdue = TeamOversight_Payments::invoice_overdue($invoice); ?>
                                    <?php if ($overdue > 0): ?>
                                        <span style="color: #a00; font-weight: 600;">$<?php echo number_format($overdue, 2); ?></span>
                                    <?php else: ?>
                                        &mdash;
                                    <?php endif; ?>
                                    <?php if ($standing && $standing['overdue'] >= 1):
                                        // Behind is the person's, across all their seasons; say
                                        // so when it's only another season's fees that are late.
                                        $behind_text = TeamOversight_Payments::describe_behind($standing['days_behind']);
                                        if ($standing['other_seasons'] && $overdue <= 0) {
                                            $behind_text = implode(', ', $standing['other_seasons']) . ' fees ' . $behind_text;
                                        } elseif ($standing['other_seasons']) {
                                            $behind_text .= ' (incl. ' . implode(', ', $standing['other_seasons']) . ' fees)';
                                        }
                                        ?>
                                        <br><small class="fee-standing-note" title="<?php echo esc_attr($timeline_season
                                            ? 'Across all their seasons: from the date their payments last covered on their own schedule to today, never counting from before the day their fee, or the change that put more due, was recorded.'
                                            : 'Across all their seasons: from the date their payments last covered to today.'); ?>"><?php echo esc_html($behind_text); ?></small>
                                    <?php endif; ?>
                                    <?php if ($standing && $standing['flagged']): ?>
                                        <br><span class="fee-standing fee-standing-flagged" title="<?php echo intval(TeamOversight_Payments::STANDING_FLAG_DAYS); ?> days or more behind (not counting fees an arrangement covers). Coaches of a team they're on as a player see that they shouldn't train.">No training</span>
                                    <?php endif; ?>
                                    <?php if ($held): ?>
                                        <br><span class="fee-standing fee-standing-arrangement" title="<?php echo esc_attr($arrangement_title); ?>">Arrangement</span>
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <?php if (!empty($payments_by_invoice[$invoice->id])): ?>
                                        <span title="<?php echo esc_attr(implode("\n", $payments_by_invoice[$invoice->id]['lines'])); ?>" style="cursor: help; text-decoration: underline dotted;"><?php echo intval($payments_by_invoice[$invoice->id]['count']); ?></span>
                                    <?php else: ?>
                                        0
                                    <?php endif; ?>
                                </td>
                                <td>
                                    <button type="button" class="button edit-invoice" onclick="editInvoice(this)">Edit Fee</button>
                                    <button type="button" class="button record-payment" onclick="recordPayment(this)">Record Payment</button>
                                    <?php
                                    // label, mode (record / end), title
                                    $arrangement_buttons = array();
                                    if (!$held) {
                                        $arrangement_buttons[] = array('Arrangement', 'record', 'Record a payment plan agreed with the club. It covers everything they still owe, every season: they still show as behind here, but their coaches see payment arrangement instead of no training');
                                    } else {
                                        if (!$row_covered && floatval($invoice->outstanding_amount) > 0) {
                                            $arrangement_buttons[] = array('Extend arrangement', 'record', 'Record the arrangement again, keeping its terms, so it also covers this fee (added or raised since) and everything else they still owe');
                                        }
                                        $arrangement_buttons[] = array('End arrangement', 'end', 'End the payment arrangement, on every season it covers');
                                    }
                                    foreach ($arrangement_buttons as $arrangement_button): ?>
                                        <button type="button" class="button payment-arrangement" data-mode="<?php echo esc_attr($arrangement_button[1]); ?>" onclick="setPaymentArrangement(this)" title="<?php echo esc_attr($arrangement_button[2]); ?>"><?php echo esc_html($arrangement_button[0]); ?></button>
                                    <?php endforeach; ?>
                                    <?php if ($fee_manual): ?>
                                        <button type="button" class="button use-calculated-fee" onclick="useCalculatedFee(this)" data-calculated="<?php echo esc_attr('$' . number_format($breakdown['total'], 2)); ?>">Use calculated fee</button>
                                    <?php endif; ?>
                                    <button type="button" class="button button-primary save-invoice" onclick="saveInvoice(this)" style="display: none;">Save</button>
                                    <button type="button" class="button cancel-edit-invoice" onclick="cancelEditInvoice(this)" style="display: none;">Cancel</button>
                                    <button type="button" class="button button-link-delete delete-invoice" onclick="deleteInvoice(this)" style="display: none; color: #a00;">Delete</button>
                                </td>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p>No invoices found for this season.</p>
            <?php endif; ?>
            
            <script>
            // Invoice filtering
            function filterInvoices() {
                const search = document.getElementById('search-invoices').value.toLowerCase();
                const teamFilter = document.getElementById('filter-team').value;
                const statusFilter = document.getElementById('filter-status').value;
                const standingFilter = document.getElementById('filter-standing').value;

                // Top-level rows only: the fee breakdown nests a table of its own.
                const rows = document.querySelectorAll('#invoices-table > tbody > tr');
                rows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    const teams = (row.dataset.team || '').split('|');
                    const status = row.dataset.status;

                    const matchesSearch = search === '' || text.includes(search);
                    const matchesTeam = teamFilter === '' || teams.includes(teamFilter);
                    const matchesStatus = statusFilter === '' || status === statusFilter;
                    const matchesStanding = standingFilter === '' || row.dataset[standingFilter] === '1';

                    row.style.display = matchesSearch && matchesTeam && matchesStatus && matchesStanding ? '' : 'none';
                });
            }

            document.getElementById('search-invoices').addEventListener('input', filterInvoices);
            document.getElementById('filter-team').addEventListener('change', filterInvoices);
            document.getElementById('filter-status').addEventListener('change', filterInvoices);
            document.getElementById('filter-standing').addEventListener('change', filterInvoices);

            // A payment plan agreed with the club: the row still shows as
            // behind, but the coach portal stops saying they shouldn't train.
            function setPaymentArrangement(button) {
                const row = button.closest('tr');
                const nameCell = row.children[1].cloneNode(true); nameCell.querySelectorAll('.offer-tag').forEach(function (tag) { tag.remove(); }); const name = nameCell.textContent.trim();
                const ending = button.dataset.mode === 'end';
                let note = '';
                if (ending) {
                    if (!confirm('End the payment arrangement for ' + name + '? If they are more than a month behind, their coaches will see that they shouldn\'t train.')) {
                        return;
                    }
                } else {
                    note = prompt('Payment arrangement for ' + name + '. Note the terms (admins only, e.g. $50 a fortnight until June):', row.dataset.arrangementNote || '');
                    if (note === null) {
                        return;
                    }
                }

                const data = {
                    action: 'set_payment_arrangement',
                    invoice_id: row.dataset.invoiceId,
                    arrangement: ending ? 0 : 1,
                    note: note,
                    nonce: '<?php echo wp_create_nonce('set_payment_arrangement'); ?>'
                };

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        location.reload();
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }
            
            // Invoice inline editing — the FEE only. Paid comes from the
            // payments ledger and outstanding is always fee minus paid, so
            // use Record Payment to move money, never a direct edit.
            function editInvoice(button) {
                const row = button.closest('tr');
                row.querySelectorAll('.display-value').forEach(span => span.style.display = 'none');
                row.querySelectorAll('.edit-value').forEach(input => input.style.display = 'inline-block');
                row.querySelector('.edit-invoice').style.display = 'none';
                row.querySelector('.record-payment').style.display = 'none';
                row.querySelectorAll('.payment-arrangement').forEach(b => b.style.display = 'none');
                if (row.querySelector('.use-calculated-fee')) {
                    row.querySelector('.use-calculated-fee').style.display = 'none';
                }
                row.querySelector('.save-invoice').style.display = 'inline-block';
                row.querySelector('.cancel-edit-invoice').style.display = 'inline-block';
                row.querySelector('.delete-invoice').style.display = 'inline-block';
            }

            function cancelEditInvoice(button) {
                const row = button.closest('tr');
                row.querySelectorAll('.display-value').forEach(span => span.style.display = 'inline-block');
                row.querySelectorAll('.edit-value').forEach(input => input.style.display = 'none');
                row.querySelector('.edit-invoice').style.display = 'inline-block';
                row.querySelector('.record-payment').style.display = 'inline-block';
                row.querySelectorAll('.payment-arrangement').forEach(b => b.style.display = 'inline-block');
                if (row.querySelector('.use-calculated-fee')) {
                    row.querySelector('.use-calculated-fee').style.display = 'inline-block';
                }
                row.querySelector('.save-invoice').style.display = 'none';
                row.querySelector('.cancel-edit-invoice').style.display = 'none';
                row.querySelector('.delete-invoice').style.display = 'none';
            }

            function saveInvoice(button) {
                const row = button.closest('tr');
                const invoiceId = row.dataset.invoiceId;
                const data = {
                    action: 'update_invoice',
                    invoice_id: invoiceId,
                    invoice_amount: row.querySelector('.editable-invoice-amount .edit-value').value,
                    nonce: '<?php echo wp_create_nonce('update_invoice'); ?>'
                };

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        if (response.data && response.data.warning) {
                            alert(response.data.warning);
                        }
                        location.reload();
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }

            // A fee set with Edit Fee is kept by every re-price; this puts it
            // back to automatic and re-prices it now (payments untouched).
            function useCalculatedFee(button) {
                const row = button.closest('tr');
                if (!confirm('Set this fee back to the calculated amount (' + button.dataset.calculated + ')? From now on team changes and fee releases re-price it again. Payments stay as they are.')) {
                    return;
                }
                const data = {
                    action: 'use_calculated_fee',
                    invoice_id: row.dataset.invoiceId,
                    nonce: '<?php echo wp_create_nonce('use_calculated_fee'); ?>'
                };

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        alert(response.data);
                        location.reload();
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }

            function recordPayment(button) {
                const row = button.closest('tr');
                const nameCell = row.children[1].cloneNode(true); nameCell.querySelectorAll('.offer-tag').forEach(function (tag) { tag.remove(); }); const name = nameCell.textContent.trim();
                const amount = prompt('Record a payment for ' + name + ' (amount in dollars; use a negative amount for a refund/correction):');
                if (amount === null || amount.trim() === '' || isNaN(parseFloat(amount))) {
                    return;
                }
                const note = prompt('Note for the ledger (e.g. cash at training, bank transfer 24/7):') || '';

                const data = {
                    action: 'record_invoice_payment',
                    invoice_id: row.dataset.invoiceId,
                    amount: parseFloat(amount),
                    note: note,
                    nonce: '<?php echo wp_create_nonce('record_invoice_payment'); ?>'
                };

                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        if (typeof response.data === 'string' && response.data !== 'Payment recorded') {
                            alert(response.data);
                        }
                        location.reload();
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }
            
            function deleteInvoice(button) {
                if (!confirm('Are you sure you want to delete this invoice? This action cannot be undone.')) {
                    return;
                }
                
                const row = button.closest('tr');
                const invoiceId = row.dataset.invoiceId;
                
                const data = {
                    action: 'delete_invoice',
                    invoice_id: invoiceId,
                    nonce: '<?php echo wp_create_nonce('delete_invoice'); ?>'
                };
                
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        row.remove();
                        alert('Invoice deleted successfully');
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }
            </script>
        </div>
        <?php
    }
    
    private function render_assignments_table() {
        global $wpdb;
        
        $season = $this->get_current_season();

        // 1.96.4: a place is matched to its account by user_id, by email only
        // for a legacy row with none, so a place written before the player
        // changed their account email is still listed.
        $assignments = $wpdb->get_results($wpdb->prepare("
            SELECT 
                ta.*,
                u.display_name as name
            FROM {$wpdb->prefix}team_assignments ta
            JOIN {$wpdb->users} u ON (ta.user_id = u.ID OR ((ta.user_id IS NULL OR ta.user_id = 0) AND ta.email = u.user_email))
            WHERE ta.season = %s
            ORDER BY ta.is_active DESC, ta.team, ta.role, u.display_name
        ", $season));
        
        ?>
        <div class="wrap">
            <h1>Team Assignments</h1>
            
            <div class="season-filter">
                <label for="season-select">Season:</label>
                <select id="season-select" onchange="location.href=this.value;">
                    <?php 
                    $available_seasons = $this->get_available_seasons('main');
                    foreach ($available_seasons as $available_season): ?>
                        <option value="<?php echo esc_url(admin_url('admin.php?page=team-oversight-assignments&season=' . $available_season)); ?>" <?php selected($season, $available_season); ?>><?php echo esc_html($available_season); ?></option>
                    <?php endforeach; ?>
                </select>
            </div>
            
            <div class="add-assignment-form">
                <h3>Add New Assignment</h3>
                <form method="post">
                    <table class="form-table-compact">
                        <tr>
                            <th><label for="user_name">User Name</label></th>
                            <td>
                                <input type="text" name="user_name" id="user_name" placeholder="Search by name..." autocomplete="off">
                                <div id="name-suggestions" style="display: none; position: absolute; background: white; border: 1px solid #ccc; max-height: 200px; overflow-y: auto; z-index: 1000; width: 300px;"></div>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="user_email">User Email</label></th>
                            <td>
                                <input type="email" name="user_email" id="user_email" required autocomplete="off" placeholder="Search by email...">
                                <div id="email-suggestions" style="display: none; position: absolute; background: white; border: 1px solid #ccc; max-height: 200px; overflow-y: auto; z-index: 1000; width: 300px;"></div>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="team">Team</label></th>
                            <td>
                                <select name="team" required>
                                    <option value="">Select Team</option>
                                    <?php 
                                    $database = new TeamOversight_Database();
                                    $teams = $database->get_teams($season);
                                    foreach ($teams as $code => $name): 
                                    ?>
                                        <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($code); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="role">Role</label></th>
                            <td>
                                <select name="role" required>
                                    <option value="">Select Role</option>
                                    <?php 
                                    $roles = $database->get_roles();
                                    foreach ($roles as $key => $role_name): 
                                    ?>
                                        <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($role_name); ?></option>
                                    <?php endforeach; ?>
                                </select>
                            </td>
                        </tr>
                        <tr>
                            <th><label for="start_date">Start Date</label></th>
                            <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                                <?php $add_cutoff = TeamOversight_Fees::latest_start_date($season); ?>
                                <td>
                                    <input type="date" name="start_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" min="<?php echo esc_attr(TeamOversight_Fee_Timeline::typo_guard($season)); ?>"<?php echo $add_cutoff !== null ? ' max="' . esc_attr($add_cutoff) . '"' : ''; ?> required>
                                    <p class="description"><?php echo esc_html(TeamOversight_Fee_Timeline::cutoff_note($season)); ?> The fee is charged from this date; it may be in the past.</p>
                                </td>
                            <?php else: ?>
                            <td><input type="date" name="start_date" value="<?php echo esc_attr(current_time('Y-m-d')); ?>" required></td>
                            <?php endif; ?>
                        </tr>
                    </table>
                    
                    <p>
                        <input type="submit" class="button button-primary" value="Add Assignment">
                        <input type="hidden" name="action" value="add_assignment">
                        <input type="hidden" name="season" value="<?php echo esc_attr($season); ?>">
                        <?php wp_nonce_field('add_assignment', 'assignment_nonce'); ?>
                    </p>
                </form>
            </div>
            
            <?php if (TeamOversight_Fees::timeline_applies($season)): ?>
                <div class="notice notice-info inline" style="margin: 15px 0;"><p>From <?php echo intval(TeamOversight_Fees::FEE_TIMELINE_FROM); ?>, each team place's start and stop dates set the fee, so <?php echo esc_html($season); ?> places are read-only here: change dates, stop a place, change a role or team, or remove a place added by mistake on the person's <strong>Fee timeline</strong> (Member Lookup), where every change is recorded and re-priced.</p></div>
            <?php endif; ?>
            <?php if (!empty($assignments)): ?>
                <div class="assignments-filters" style="margin: 20px 0; padding: 15px; background: #f9f9f9; border: 1px solid #ddd;">
                    <div style="display: flex; gap: 15px; align-items: center; flex-wrap: wrap;">
                        <div>
                            <label for="search-assignments">Search:</label>
                            <input type="text" id="search-assignments" placeholder="Search name, email, team..." style="width: 200px;">
                        </div>
                        <div>
                            <label for="filter-team">Team:</label>
                            <select id="filter-team">
                                <option value="">All Teams</option>
                                <?php foreach ($teams as $code => $name): ?>
                                    <option value="<?php echo esc_attr($code); ?>"><?php echo esc_html($code); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="filter-role">Role:</label>
                            <select id="filter-role">
                                <option value="">All Roles</option>
                                <?php foreach ($roles as $key => $role_name): ?>
                                    <option value="<?php echo esc_attr($key); ?>"><?php echo esc_html($role_name); ?></option>
                                <?php endforeach; ?>
                            </select>
                        </div>
                        <div>
                            <label for="filter-status">Status:</label>
                            <select id="filter-status">
                                <option value="">All Statuses</option>
                                <option value="active">Active</option>
                                <option value="inactive">Inactive</option>
                            </select>
                        </div>
                    </div>
                </div>
                
                <table class="wp-list-table widefat fixed striped" id="assignments-table">
                    <thead>
                        <tr>
                            <th>Name</th>
                            <th>Email</th>
                            <th>Team</th>
                            <th>Role</th>
                            <th>Start Date</th>
                            <th>End Date</th>
                            <th>Status</th>
                            <th>Actions</th>
                        </tr>
                    </thead>
                    <tbody>
                        <?php foreach ($assignments as $assignment): ?>
                            <tr data-assignment-id="<?php echo $assignment->id; ?>" data-team="<?php echo esc_attr($assignment->team); ?>" data-role="<?php echo esc_attr($assignment->role); ?>" data-status="<?php echo esc_attr($assignment->registration_status); ?>" <?php echo !$assignment->is_active ? 'style="opacity: 0.6; background-color: #f9f9f9;"' : ''; ?>>
                                <td><?php echo esc_html($assignment->name); ?></td>
                                <td><?php echo esc_html($assignment->email); ?></td>
                                <?php if (TeamOversight_Fees::timeline_applies($assignment->season)): ?>
                                    <?php
                                    // 2027+: read-only here; dates, roles and
                                    // removals go through the person's Fee timeline.
                                    $timeline_uid = intval($assignment->user_id) > 0 ? intval($assignment->user_id) : TeamOversight_Fees::resolve_user_id($assignment->email);
                                    $timeline_status = ($assignment->registration_status === 'active' ? '🟢 ' : '🔴 ') . ucfirst($assignment->registration_status);
                                    if ($assignment->end_date && $assignment->end_date > current_time('Y-m-d')) {
                                        $timeline_status .= ' (stops ' . $assignment->end_date . ')';
                                    } elseif ($assignment->end_date) {
                                        $timeline_status .= ' (stopped ' . $assignment->end_date . ', first day off)';
                                    }
                                    ?>
                                    <td><?php echo esc_html($assignment->team); ?></td>
                                    <td><?php echo esc_html(str_replace('_', ' ', ucwords($assignment->role, '_'))); ?></td>
                                    <td><?php echo esc_html($assignment->start_date ? $assignment->start_date : 'not recorded'); ?></td>
                                    <td><?php echo esc_html($assignment->end_date ? $assignment->end_date . ' (first day off)' : ''); ?></td>
                                    <td><?php echo esc_html($timeline_status); ?></td>
                                    <td>
                                        <?php if ($timeline_uid > 0): ?>
                                            <a class="button fee-timeline-link" href="<?php echo esc_url(TeamOversight_Member_Lookup::profile_url($timeline_uid, '', $assignment->season)); ?>">Fee timeline</a>
                                        <?php else: ?>
                                            <span class="description">No account</span>
                                        <?php endif; ?>
                                    </td>
                                <?php else: ?>
                                <td class="editable-team" data-field="team" data-value="<?php echo esc_attr($assignment->team); ?>">
                                    <span class="display-value"><?php echo esc_html($assignment->team); ?></span>
                                    <select class="edit-value" style="display: none;">
                                        <?php foreach ($teams as $code => $name): ?>
                                            <option value="<?php echo esc_attr($code); ?>" <?php selected($assignment->team, $code); ?>><?php echo esc_html($code); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td class="editable-role" data-field="role" data-value="<?php echo esc_attr($assignment->role); ?>">
                                    <span class="display-value"><?php echo esc_html(str_replace('_', ' ', ucwords($assignment->role, '_'))); ?></span>
                                    <select class="edit-value" style="display: none;">
                                        <?php foreach ($roles as $key => $role_name): ?>
                                            <option value="<?php echo esc_attr($key); ?>" <?php selected($assignment->role, $key); ?>><?php echo esc_html($role_name); ?></option>
                                        <?php endforeach; ?>
                                    </select>
                                </td>
                                <td class="editable-date" data-field="start_date" data-value="<?php echo esc_attr($assignment->start_date); ?>">
                                    <span class="display-value"><?php echo esc_html($assignment->start_date); ?></span>
                                    <input type="date" class="edit-value" value="<?php echo esc_attr($assignment->start_date); ?>" style="display: none;">
                                </td>
                                <?php if (current_user_can('manage_options')): ?>
                                    <td class="editable-end-date" data-field="end_date" data-value="<?php echo esc_attr($assignment->end_date); ?>">
                                        <span class="display-value"><?php echo esc_html($assignment->end_date ?: ''); ?></span>
                                        <input type="date" class="edit-value" value="<?php echo esc_attr($assignment->end_date); ?>" style="display: none;">
                                    </td>
                                <?php else: ?>
                                    <td><?php echo esc_html($assignment->end_date ?: ''); ?></td>
                                <?php endif; ?>
                                <td class="editable-status" data-field="registration_status" data-value="<?php echo esc_attr($assignment->registration_status); ?>">
                                    <span class="display-value">
                                        <?php 
                                        $status_display = ucfirst($assignment->registration_status);
                                        $status_icon = $assignment->registration_status === 'active' ? '🟢' : '🔴';
                                        $end_date_indicator = '';
                                        if ($assignment->end_date && $assignment->end_date < current_time('Y-m-d')) {
                                            $end_date_indicator = ' (End: ' . $assignment->end_date . ')';
                                        }
                                        echo $status_icon . ' ' . $status_display . $end_date_indicator;
                                        ?>
                                    </span>
                                    <select class="edit-value" style="display: none;">
                                        <option value="active" <?php selected($assignment->registration_status, 'active'); ?>>Active</option>
                                        <option value="inactive" <?php selected($assignment->registration_status, 'inactive'); ?>>Inactive</option>
                                    </select>
                                </td>
                                <td>
                                    <button type="button" class="button edit-assignment" onclick="editAssignment(this)">Edit</button>
                                    <button type="button" class="button button-primary save-assignment" onclick="saveAssignment(this)" style="display: none;">Save</button>
                                    <button type="button" class="button cancel-edit" onclick="cancelEdit(this)" style="display: none;">Cancel</button>
                                    <button type="button" class="button button-link-delete delete-assignment" onclick="deleteAssignment(this)" style="display: none; color: #a00;">Delete</button>
                                </td>
                                <?php endif; ?>
                            </tr>
                        <?php endforeach; ?>
                    </tbody>
                </table>
            <?php else: ?>
                <p>No team assignments found for this season.</p>
            <?php endif; ?>
            
            <script>
            // Name search functionality
            document.getElementById('user_name').addEventListener('input', function() {
                const query = this.value;
                if (query.length < 2) {
                    document.getElementById('name-suggestions').style.display = 'none';
                    return;
                }
                
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=search_users&query=' + encodeURIComponent(query) + '&search_type=name&nonce=' + '<?php echo wp_create_nonce('search_users'); ?>'
                })
                .then(response => response.json())
                .then(data => {
                    const suggestions = document.getElementById('name-suggestions');
                    if (data.success && data.data.length > 0) {
                        renderUserSuggestions(suggestions, data.data, 'name');
                        suggestions.style.display = 'block';
                    } else {
                        suggestions.style.display = 'none';
                    }
                });
            });

            // Email search functionality
            document.getElementById('user_email').addEventListener('input', function() {
                const query = this.value;
                if (query.length < 2) {
                    document.getElementById('email-suggestions').style.display = 'none';
                    return;
                }
                
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: 'action=search_users&query=' + encodeURIComponent(query) + '&search_type=email&nonce=' + '<?php echo wp_create_nonce('search_users'); ?>'
                })
                .then(response => response.json())
                .then(data => {
                    const suggestions = document.getElementById('email-suggestions');
                    if (data.success && data.data.length > 0) {
                        renderUserSuggestions(suggestions, data.data, 'email');
                        suggestions.style.display = 'block';
                    } else {
                        suggestions.style.display = 'none';
                    }
                });
            });
            
            // Suggestions are built as elements, never as an HTML string:
            // display names are member-controlled, so markup in one must not
            // run, and an apostrophe (O'Brien) must not break the click.
            // Names are stored entity-encoded (&amp;), so decode them as text
            // (a textarea parses its content as text, never as tags).
            function decodeEntities(text) {
                const area = document.createElement('textarea');
                area.innerHTML = String(text);
                return area.value;
            }

            function renderUserSuggestions(suggestions, users, source) {
                suggestions.textContent = '';
                users.forEach(user => {
                    const name = decodeEntities(user.name);
                    const email = String(user.email);
                    const row = document.createElement('div');
                    row.className = 'user-suggestion';
                    row.style.cssText = 'padding: 8px; cursor: pointer; border-bottom: 1px solid #eee;';
                    const nameEl = document.createElement('strong');
                    nameEl.textContent = name;
                    const emailEl = document.createElement('small');
                    emailEl.textContent = email;
                    row.appendChild(nameEl);
                    row.appendChild(document.createElement('br'));
                    row.appendChild(emailEl);
                    row.addEventListener('click', () => selectUser(email, name, source));
                    suggestions.appendChild(row);
                });
            }

            function selectUser(email, name, source) {
                document.getElementById('user_email').value = email;
                document.getElementById('user_name').value = name;
                document.getElementById('email-suggestions').style.display = 'none';
                document.getElementById('name-suggestions').style.display = 'none';
            }
            
            // Hide suggestions when clicking outside
            document.addEventListener('click', function(e) {
                if (!e.target.closest('#user_email') && !e.target.closest('#email-suggestions')) {
                    document.getElementById('email-suggestions').style.display = 'none';
                }
                if (!e.target.closest('#user_name') && !e.target.closest('#name-suggestions')) {
                    document.getElementById('name-suggestions').style.display = 'none';
                }
            });
            
            // Table filtering
            function filterTable() {
                const search = document.getElementById('search-assignments').value.toLowerCase();
                const teamFilter = document.getElementById('filter-team').value;
                const roleFilter = document.getElementById('filter-role').value;
                const statusFilter = document.getElementById('filter-status').value;
                
                const rows = document.querySelectorAll('#assignments-table tbody tr');
                rows.forEach(row => {
                    const text = row.textContent.toLowerCase();
                    const team = row.dataset.team;
                    const role = row.dataset.role;
                    const status = row.dataset.status;
                    
                    const matchesSearch = search === '' || text.includes(search);
                    const matchesTeam = teamFilter === '' || team === teamFilter;
                    const matchesRole = roleFilter === '' || role === roleFilter;
                    const matchesStatus = statusFilter === '' || status === statusFilter;
                    
                    row.style.display = matchesSearch && matchesTeam && matchesRole && matchesStatus ? '' : 'none';
                });
            }
            
            // The filters only exist when the season has assignments.
            if (document.getElementById('search-assignments')) {
                document.getElementById('search-assignments').addEventListener('input', filterTable);
                document.getElementById('filter-team').addEventListener('change', filterTable);
                document.getElementById('filter-role').addEventListener('change', filterTable);
                document.getElementById('filter-status').addEventListener('change', filterTable);
            }
            
            // Inline editing
            function editAssignment(button) {
                const row = button.closest('tr');
                row.querySelectorAll('.display-value').forEach(span => span.style.display = 'none');
                row.querySelectorAll('.edit-value').forEach(input => input.style.display = 'inline-block');
                row.querySelector('.edit-assignment').style.display = 'none';
                row.querySelector('.save-assignment').style.display = 'inline-block';
                row.querySelector('.cancel-edit').style.display = 'inline-block';
                row.querySelector('.delete-assignment').style.display = 'inline-block';
            }
            
            function cancelEdit(button) {
                const row = button.closest('tr');
                row.querySelectorAll('.display-value').forEach(span => span.style.display = 'inline-block');
                row.querySelectorAll('.edit-value').forEach(input => input.style.display = 'none');
                row.querySelector('.edit-assignment').style.display = 'inline-block';
                row.querySelector('.save-assignment').style.display = 'none';
                row.querySelector('.cancel-edit').style.display = 'none';
                row.querySelector('.delete-assignment').style.display = 'none';
            }
            
            function saveAssignment(button) {
                const row = button.closest('tr');
                const assignmentId = row.dataset.assignmentId;
                const data = {
                    action: 'update_assignment',
                    assignment_id: assignmentId,
                    team: row.querySelector('.editable-team .edit-value').value,
                    role: row.querySelector('.editable-role .edit-value').value,
                    start_date: row.querySelector('.editable-date .edit-value').value,
                    registration_status: row.querySelector('.editable-status .edit-value').value,
                    nonce: '<?php echo wp_create_nonce('update_assignment'); ?>'
                };
                
                // Add end_date if the field exists (admin only)
                const endDateField = row.querySelector('.editable-end-date .edit-value');
                if (endDateField) {
                    data.end_date = endDateField.value;
                }
                
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        // Update display values
                        row.querySelector('.editable-team .display-value').textContent = data.team;
                        row.querySelector('.editable-role .display-value').textContent = row.querySelector('.editable-role .edit-value option:checked').textContent;
                        row.querySelector('.editable-date .display-value').textContent = data.start_date;
                        row.querySelector('.editable-status .display-value').textContent = row.querySelector('.editable-status .edit-value option:checked').textContent;
                        
                        // Update data attributes
                        row.dataset.team = data.team;
                        row.dataset.role = data.role;
                        row.dataset.status = data.registration_status;
                        
                        cancelEdit(button);
                        alert('Assignment updated successfully');
                        
                        // Refresh page to show updated status indicators
                        location.reload();
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }
            
            function deleteAssignment(button) {
                if (!confirm('Are you sure you want to delete this assignment? This action cannot be undone.')) {
                    return;
                }
                
                const row = button.closest('tr');
                const assignmentId = row.dataset.assignmentId;
                
                const data = {
                    action: 'delete_assignment',
                    assignment_id: assignmentId,
                    nonce: '<?php echo wp_create_nonce('delete_assignment'); ?>'
                };
                
                fetch(ajaxurl, {
                    method: 'POST',
                    headers: {'Content-Type': 'application/x-www-form-urlencoded'},
                    body: Object.keys(data).map(key => key + '=' + encodeURIComponent(data[key])).join('&')
                })
                .then(response => response.json())
                .then(response => {
                    if (response.success) {
                        row.remove();
                        alert('Assignment deleted successfully');
                    } else {
                        alert('Error: ' + response.data);
                    }
                });
            }
            </script>
        </div>
        <?php
    }
    
    /**
     * 1.77.0 (design 7.5): the guards on Accept, bulk accept, Reject and
     * Delete. An application with a live offer is handled on the Offers page,
     * so these paths refuse it rather than place, reject or delete a player
     * out from under an offer (and its deposit). Returns the offending offers
     * as "TEAM (state: what ends it on the Offers page)" text (1.79.1,
     * offer_ending(); live_offers_html() is the same with links), or '' when there is nothing to guard: a season
     * before 2027, an application with no live offer, or (for $team) none
     * for that team. $team = a team code limits the check to that team; a
     * locked-in offer is skipped when $skip_locked_in (Accept: the player is
     * already placed on that team). Accept and bulk accept pass no team, so
     * a live offer for ANY team refuses them, as it refuses Reject and
     * Delete (spec: admin Accept refuses a player with a live offer). Costs
     * one indexed query, and none for a site that never made an offer.
     */
    private static function live_offers_text($application_id, $team = null, $skip_locked_in = false) {
        $parts = array();
        foreach (self::guarded_offers($application_id, $team, $skip_locked_in) as $offer) {
            list(, $what) = self::offer_ending($offer);
            $parts[] = $offer->team . ' (' . str_replace('_', ' ', $offer->state) . ': ' . $what . ' on the Offers page)';
        }
        return implode(', ', $parts);
    }

    /** The live offers live_offers_text() reports on (the same filters), as offer rows. */
    private static function guarded_offers($application_id, $team = null, $skip_locked_in = false) {
        if (!class_exists('TeamOversight_Offers') || intval($application_id) <= 0) {
            return array();
        }
        $out = array();
        foreach (TeamOversight_Offers::live_for_application($application_id) as $offer) {
            if ($team !== null && (string) $offer->team !== (string) $team) {
                continue;
            }
            if ($skip_locked_in && $offer->state === TeamOversight_Offers::LOCKED_IN) {
                continue;
            }
            $out[] = $offer;
        }
        return $out;
    }

    /**
     * Where a live offer is ended, by its state (1.79.1): array(Offers tab,
     * what to press there). A request awaiting approval can't be withdrawn
     * (it is Declined on To approve); a sent or accepted offer is withdrawn
     * on Waiting on players; a locked-in one is ended on Locked in.
     */
    private static function offer_ending($offer) {
        switch ($offer->state) {
            case TeamOversight_Offers::AWAITING:
                return array('approve', 'decline the request on the To approve tab');
            case TeamOversight_Offers::LOCKED_IN:
                return array('locked', 'use Withdraw (club) or Player pulled out on the Locked in tab');
            default:
                return array('out', 'withdraw it on the Waiting on players tab');
        }
    }

    /**
     * The guard notices' HTML (1.79.1): one line per live offer with the
     * button that ends it and a link to that tab of the Offers page, in the
     * offer's own season. Empty when nothing is guarded.
     */
    private static function live_offers_html($application_id, $team = null, $skip_locked_in = false) {
        $lines = array();
        foreach (self::guarded_offers($application_id, $team, $skip_locked_in) as $offer) {
            list($tab, $what) = self::offer_ending($offer);
            $label = esc_html($offer->team . ' (' . str_replace('_', ' ', $offer->state) . ')');
            $link = class_exists('TeamOversight_Offers_Admin')
                ? '<a href="' . esc_url(TeamOversight_Offers_Admin::page_url(array('tab' => $tab, 'season' => (string) $offer->season))) . '">' . esc_html(ucfirst($what)) . '</a>'
                : esc_html(ucfirst($what));
            $lines[] = $label . ': ' . $link . '.';
        }
        return implode(' ', $lines);
    }

    /** The Offers page link the guard messages point to (the tab with live offers, in the season given). */
    private static function offers_page_link($label = 'Offers page', $season = '') {
        if (class_exists('TeamOversight_Offers_Admin')) {
            $args = array('tab' => 'out');
            if (preg_match('/^\d{4}$/D', (string) $season)) {
                $args['season'] = (string) $season;
            }
            return '<a href="' . esc_url(TeamOversight_Offers_Admin::page_url($args)) . '">' . esc_html($label) . '</a>';
        }
        return esc_html($label);
    }

    /**
     * 1.88.0: the notice after Cover playing fee, Save reason or Clear on
     * Trial Applications: what was set or refused, then each consequence
     * (re-quoted offers with old and new figures and that nothing was
     * emailed, a locked-in offer left as it is, the fee worked out again or
     * waiting for the release, an Edit Fee kept). Escaped HTML.
     */
    public static function fee_cover_notice($result) {
        if (!is_array($result)) {
            return '';
        }
        $kind = empty($result['ok']) ? 'error' : (!empty($result['changed']) ? 'success' : 'info');
        $html = '<div class="notice notice-' . $kind . '"><p>' . esc_html($result['message']) . '</p>';
        $sync = isset($result['sync']) && is_array($result['sync']) ? $result['sync'] : array();
        if (!empty($sync['details'])) {
            $html .= '<ul style="list-style: disc; margin-left: 20px;">';
            foreach ($sync['details'] as $line) {
                $html .= '<li>' . esc_html($line) . '</li>';
            }
            $html .= '</ul>';
        }
        if (!empty($sync['requoted'])) {
            $html .= '<p>' . esc_html('Nobody was emailed. Use Email the new offer on Offers, Waiting on players, to send the player their changed offer.') . '</p>';
        }
        return $html . '</div>';
    }

    private function process_trial_action() {
        if (!isset($_POST['trial_nonce']) || !wp_verify_nonce($_POST['trial_nonce'], 'process_trial')) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        global $wpdb;
        $trial_id = intval($_POST['trial_id']);
        $action = sanitize_text_field($_POST['action']);

        if ($action === 'set_fee_cover' || $action === 'clear_fee_cover') {
            // 1.88.0: the club covers (or stops covering) this player's playing fee for the season. The rules, the
            // dry run of their open offers, the log, the note and what follows (re-quotes, the fee worked out again)
            // are TeamOversight_Fee_Cover's; this only reports what changed.
            if (!class_exists('TeamOversight_Fee_Cover')) {
                return;
            }
            $result = $action === 'set_fee_cover'
                ? TeamOversight_Fee_Cover::set_mark($trial_id, isset($_POST['fee_cover_reason']) ? wp_unslash($_POST['fee_cover_reason']) : '', get_current_user_id())
                : TeamOversight_Fee_Cover::clear_mark($trial_id, get_current_user_id());
            echo self::fee_cover_notice($result);
            return;
        }

        if ($action === 'set_trial_registration') {
            // The club's call on one application's registration type (blank
            // = back to the type worked out from the answers). The answers
            // themselves are never changed; a player's later edit keeps it.
            $value = isset($_POST['registration_override']) ? sanitize_text_field(wp_unslash($_POST['registration_override'])) : '';
            if ($value !== '' && !in_array($value, TeamOversight_Trials::registration_types(), true)) {
                echo '<div class="notice notice-error"><p>That isn\'t a registration type.</p></div>';
                return;
            }
            $trial = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d", $trial_id));
            if (!$trial) {
                echo '<div class="notice notice-error"><p>Application not found.</p></div>';
                return;
            }
            $wpdb->update(
                $wpdb->prefix . 'trial_applications',
                array(
                    'registration_override' => $value !== '' ? $value : null,
                    'registration_override_by' => $value !== '' ? get_current_user_id() : null,
                    'registration_override_at' => $value !== '' ? current_time('mysql') : null,
                ),
                array('id' => $trial_id),
                array('%s', '%d', '%s'),
                array('%d')
            );
            $who = esc_html($trial->name) . ' (#' . intval($trial->trial_number) . ')';
            if ($value === '') {
                $auto = TeamOversight_Trials::worked_out_registration_type($trial);
                echo '<div class="notice notice-success"><p>' . $who . ' is back to the registration type worked out from their application: <strong>' . esc_html($auto !== '' ? $auto : 'none') . '</strong>.</p></div>';
            } else {
                echo '<div class="notice notice-success"><p>' . $who . ' set to <strong>' . esc_html($value) . '</strong>. Coaches see it straight away.</p></div>';
            }
            return;
        }

        if ($action === 'accept_trial') {
            $assigned_team = sanitize_text_field($_POST['assigned_team']);

            if (empty($assigned_team)) {
                echo '<div class="notice notice-error"><p>Please select a team.</p></div>';
                return;
            }

            $trial = $wpdb->get_row($wpdb->prepare("
                SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d
            ", $trial_id));

            if ($trial && $trial->application_status === 'pending' && TeamOversight_Fees::timeline_applies($trial->season)) {
                // 1.77.0: a player with a live offer (for any team, not yet
                // locked in) is placed by the offer flow (lock-in), not by
                // hand, as Reject and Delete refuse them too. With no offer
                // this is the administrator's override, as before.
                $live_offer = self::live_offers_html($trial_id, null, true);
                if ($live_offer !== '') {
                    echo '<div class="notice notice-error"><p><strong>Not accepted.</strong> This player has a live offer, managed on the ' . self::offers_page_link('Offers page', $trial->season) . '. They are placed on that team when they lock in; end the offer first only if you really want to place them by hand. ' . $live_offer . '</p></div>';
                    return;
                }
                // 2027+ (fee timeline): placed from the chosen start date
                // through add_stretches() (refused after the late-join
                // cutoff before anything is written); the application is
                // marked accepted only once they hold the place.
                $start = isset($_POST['start_date']) ? sanitize_text_field(wp_unslash($_POST['start_date'])) : current_time('Y-m-d');
                $placed = TeamOversight_Fee_Timeline::add_stretches(
                    array('user_id' => intval($trial->user_id), 'email' => $trial->email),
                    $trial->season,
                    array(array('team' => $assigned_team, 'role' => 'playing_member')),
                    $start,
                    'accept'
                );
                if (!$placed['ok']) {
                    echo '<div class="notice notice-error"><p><strong>Not accepted.</strong> ' . esc_html($placed['error']) . '</p></div>';
                    return;
                }
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array(
                        'application_status' => 'accepted',
                        'assigned_team' => $assigned_team
                    ),
                    array('id' => $trial_id),
                    array('%s', '%s'),
                    array('%d')
                );
                if ($placed['added']) {
                    $fee_note = '';
                    if ($placed['not_priced']) {
                        $fee_note = ' No fee could be worked out (no fee matrix amount for their fee class and role) — fill in the fee matrix on Configuration.';
                    } elseif (!$placed['released']) {
                        $fee_note = ' ' . $trial->season . ' fees are released on ' . TeamOversight_Fee_Timeline::format_date(TeamOversight_Fees::get_fee_release_date($trial->season)) . ', so they\'ll be invoiced then.';
                    } elseif ($placed['manual_kept']) {
                        $fee_note = ' Their fee was set with Edit Fee, so it was kept as it is.';
                    }
                    echo '<div class="notice notice-success"><p>Trial application accepted and player assigned to ' . esc_html($assigned_team) . ' from ' . esc_html(TeamOversight_Fee_Timeline::format_date($start)) . '.' . esc_html($fee_note) . '</p></div>';
                } else {
                    echo '<div class="notice notice-success"><p>Trial application accepted. They already hold a place on ' . esc_html($assigned_team) . ', so nothing was added and their fee is unchanged.</p></div>';
                }
            } elseif ($trial && $trial->application_status === 'pending') {
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array(
                        'application_status' => 'accepted',
                        'assigned_team' => $assigned_team
                    ),
                    array('id' => $trial_id),
                    array('%s', '%s'),
                    array('%d')
                );
                
                $wpdb->insert(
                    $wpdb->prefix . 'team_assignments',
                    array(
                        'user_id' => intval($trial->user_id),
                        'email' => $trial->email,
                        'season' => $trial->season,
                        'team' => $assigned_team,
                        'role' => 'playing_member',
                        'registration_status' => 'active',
                        'start_date' => current_time('Y-m-d'),
                        'is_active' => 1
                    ),
                    array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d')
                );
                
                $fees = new TeamOversight_Fees();
                $fees->generate_invoice($trial->email, $trial->season);
                
                echo '<div class="notice notice-success"><p>Trial application accepted and player assigned to team.</p></div>';
            }
            
        } elseif ($action === 'reject_trial') {
            // 1.77.0: rejecting an application ends every team's chance, so
            // an offer still live behind it is withdrawn first (its deposit
            // and the player's email depend on that being a deliberate act).
            $live_offer = self::live_offers_html($trial_id);
            if ($live_offer !== '') {
                echo '<div class="notice notice-error"><p><strong>Not rejected.</strong> This player has a live offer. End it first on the Offers page, then reject the application. ' . $live_offer . '</p></div>';
                return;
            }
            $wpdb->update(
                $wpdb->prefix . 'trial_applications',
                array('application_status' => 'rejected'),
                array('id' => $trial_id),
                array('%s'),
                array('%d')
            );
            
            echo '<div class="notice notice-success"><p>Trial application rejected.</p></div>';

        } elseif ($action === 'mark_trial_paid') {
            // Manual override for payments made outside the site (cash, EFT).
            $marked = $wpdb->query($wpdb->prepare("
                UPDATE {$wpdb->prefix}trial_applications
                SET application_status = 'pending'
                WHERE id = %d AND application_status IN ('awaiting_payment', 'expired')
            ", $trial_id));
            // Only when it actually changed, so a double-click can't email twice.
            if ($marked) {
                TeamOversight_Trial_Emails::send_for_id('paid', $trial_id);
            }

            echo '<div class="notice notice-success"><p>Application marked as paid and moved to the review queue.</p></div>';

        } elseif ($action === 'waive_trial_fee') {
            // The club decides this applicant shouldn't pay (e.g. they played
            // last season but ticked the wrong history option). Recorded with
            // who, why and when; the "Waived by club" prefix makes it stick
            // through any later edit by the player (see the submission
            // handler), and it is never recorded as a payment.
            $reason = isset($_POST['waive_reason']) ? sanitize_text_field(wp_unslash($_POST['waive_reason'])) : '';
            if ($reason === '') {
                echo '<div class="notice notice-error"><p>Please give a reason for waiving the fee.</p></div>';
                return;
            }

            $trial = $wpdb->get_row($wpdb->prepare("
                SELECT * FROM {$wpdb->prefix}trial_applications
                WHERE id = %d AND application_status IN ('awaiting_payment', 'expired')
            ", $trial_id));
            if (!$trial) {
                echo '<div class="notice notice-warning"><p>That application no longer owes a trial fee — nothing to waive.</p></div>';
                return;
            }

            $form_data = $trial->form_data ? json_decode($trial->form_data, true) : array();
            $form_data = is_array($form_data) ? $form_data : array();
            $admin = wp_get_current_user();
            $form_data['Trial Fee'] = TeamOversight_Trials::CLUB_WAIVER_PREFIX . $reason . ' (' . $admin->display_name . ', ' . wp_date('j M Y') . ')';

            // Conditional on the status still being unpaid, so a payment
            // landing at the same moment wins and a double-click is a no-op.
            $waived = $wpdb->query($wpdb->prepare("
                UPDATE {$wpdb->prefix}trial_applications
                SET application_status = 'pending', form_data = %s, updated_date = NOW()
                WHERE id = %d AND application_status IN ('awaiting_payment', 'expired')
            ", wp_json_encode($form_data), $trial_id));

            if ($waived) {
                TeamOversight_Log::add('trial_fee_waived', 'Trial fee waived for ' . $trial->name . ' (trial #' . intval($trial->trial_number) . '): ' . $reason, array('user_id' => intval($trial->user_id)));
                // Confirm the application to the player — they were last
                // told it needed paying. (Not the "payment received" email.)
                TeamOversight_Trial_Emails::send_for_id('submitted', $trial_id);
                echo '<div class="notice notice-success"><p>Trial fee waived for ' . esc_html($trial->name) . ' (#' . intval($trial->trial_number) . ') — they\'re in the review queue and coaches no longer see Payment pending.</p></div>';
            }

        } elseif ($action === 'undo_trial') {
            // Get trial info
            $trial = $wpdb->get_row($wpdb->prepare("
                SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d
            ", $trial_id));
            
            if ($trial && $trial->application_status === 'accepted') {
                // Remove only the PLAYING assignments the acceptance created
                // — never staff roles (a playing coach keeps coaching) —
                // matched by account or email, the same path as deleting an
                // assignment on Team Assignments: each team's Selected /
                // Training Only verdicts drop to Tentative, so the next
                // Finalise doesn't silently put the player back.
                // assigned_team may be a multi-team list like "SL2M, JPLM (T/O)".
                $undo_teams = array_filter(array_map(function ($team_code) {
                    return trim(str_replace('(T/O)', '', $team_code));
                }, explode(',', (string) $trial->assigned_team)));
                $trial_uid = intval($trial->user_id);
                $undo_refused = array();

                if (TeamOversight_Fees::timeline_applies($trial->season)) {
                    // 2027+ (fee timeline): each playing place on those teams
                    // is a Remove (added by mistake) — never on the team, no
                    // charge — through the timeline, which records it,
                    // syncs the verdicts, re-prices under the account email
                    // and deletes the invoice only when it is a clean slate.
                    list($invoice, $still_on_team, $invoice_removed, $accrued, $no_dates, $invoice_manual, $undo_refused) = $this->undo_timeline_places($trial, $undo_teams);
                } else {
                foreach ($undo_teams as $undo_team) {
                    $undo_ids = $wpdb->get_col($wpdb->prepare("
                        SELECT id FROM {$wpdb->prefix}team_assignments
                        WHERE season = %s AND team = %s
                            AND role IN ('playing_member', 'training_only')
                            AND (email = %s OR (user_id > 0 AND user_id = %d))
                    ", $trial->season, $undo_team, $trial->email, $trial_uid));
                    foreach ($undo_ids as $undo_id) {
                        $wpdb->delete($wpdb->prefix . 'team_assignments', array('id' => intval($undo_id)), array('%d'));
                    }
                    $this->sync_trial_after_assignment_removal($trial->email, $trial->season, $undo_team, $trial_uid);
                }

                // The season invoice is never deleted blindly: payments on it
                // are real money, and a staff role they still hold is still
                // charged. Fees-engine identity is the account's current
                // email when there is one (rows match by its user_id too).
                $fee_email = $trial->email;
                $fee_account = $trial_uid > 0 ? get_userdata($trial_uid) : false;
                if ($fee_account && $fee_account->user_email) {
                    $fee_email = $fee_account->user_email;
                }
                $fee_uid = TeamOversight_Fees::resolve_user_id($fee_email);
                $invoice = $wpdb->get_row($wpdb->prepare("
                    SELECT id, invoice_amount FROM {$wpdb->prefix}team_invoices
                    WHERE (user_id = %d OR email = %s) AND season = %s
                ", $fee_uid, $fee_email, $trial->season));

                // Checkpoint the fee history and re-price, payments kept: a
                // staff role still held is charged from today; leaving before
                // the season starts drops the fee to $0 (paid = credit);
                // mid-season it freezes at what accrued.
                $fees = new TeamOversight_Fees();
                $fees->recalculate_after_assignment_change($fee_email, $trial->season);

                // Then the invoice goes only if it's a clean slate: on no
                // team, nothing paid, not a manual fee (one set with Edit Fee
                // is never changed or removed; Payment Management flags it
                // while they're on no team), and nothing accrued. The rule
                // lives in TeamOversight_Fees::delete_invoice_if_empty().
                $still_on_team = false;
                $invoice_removed = false;
                $accrued = 0.0;
                $no_dates = false;
                $invoice_manual = false;
                if ($invoice) {
                    $guard = $fees->delete_invoice_if_empty($fee_email, $trial->season, $invoice->id, array(
                        'amount' => $invoice->invoice_amount,
                        'reason' => 'trial assignment undone, nothing paid',
                        'user_id' => $trial_uid,
                    ));
                    $still_on_team = $guard['still_on_team'];
                    $invoice_removed = $guard['removed'];
                    $accrued = $guard['accrued'];
                    $no_dates = $guard['no_dates'];
                    $invoice_manual = $guard['manual'];
                }
                }

                if (!empty($undo_refused)) {
                    // A place changed under us (or couldn't be removed): the
                    // application stays accepted for what is left, so nothing
                    // claims they are off a team they still hold.
                    echo '<div class="notice notice-error"><p><strong>Undo did not finish.</strong> ' . esc_html(implode(' ', $undo_refused)) . ' Reload the page and check their Fee timeline (Member Lookup) before trying again.</p></div>';
                    return;
                }

                $fee_message = '';
                if ($invoice_removed) {
                    $fee_message = ' Their unpaid ' . $trial->season . ' fee of $' . number_format($invoice->invoice_amount, 2) . ' was removed.';
                } elseif ($invoice) {
                    $fee_now = $wpdb->get_var($wpdb->prepare("
                        SELECT invoice_amount FROM {$wpdb->prefix}team_invoices WHERE id = %d
                    ", $invoice->id));
                    if ($fee_now !== null) {
                        $paid = TeamOversight_Payments::get_ledger_paid($invoice->id);
                        $credit = round($paid - floatval($fee_now), 2);
                        $fee_message = abs(floatval($fee_now) - floatval($invoice->invoice_amount)) >= 0.005
                            ? ' Their ' . $trial->season . ' fee was re-priced from $' . number_format($invoice->invoice_amount, 2) . ' to $' . number_format($fee_now, 2)
                            : ' Their ' . $trial->season . ' fee stays at $' . number_format($fee_now, 2);
                        if ($accrued >= 0.005) {
                            $fee_message .= ' (what accrued while they were on a team)';
                        }
                        $fee_message .= $paid >= 0.01 ? ', with the $' . number_format($paid, 2) . ' already paid kept on it' . ($credit >= 0.01 ? ' ($' . number_format($credit, 2) . ' is credit)' : '') . '.' : '.';
                        if ($no_dates && floatval($fee_now) >= 0.005) {
                            $fee_message .= ' The ' . $trial->season . ' season has no dates, so the fee can\'t be pro-rated and stays at the full amount — use Edit Fee if they shouldn\'t owe it.';
                        }
                        if ($invoice_manual) {
                            $fee_message .= ' It was set by hand with Edit Fee, so it was kept as it is'
                                . ($still_on_team ? '.' : ' although they are on no ' . $trial->season . ' team now (Payment Management flags it): use Use calculated fee there, or Edit Fee, if they shouldn\'t owe it.');
                        }
                    }
                }

                // Reset trial to pending
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array(
                        'application_status' => 'pending',
                        'assigned_team' => null
                    ),
                    array('id' => $trial_id),
                    array('%s', '%s'),
                    array('%d')
                );
                
                echo '<div class="notice notice-success"><p>Trial assignment undone successfully. Player returned to pending status' . (!empty($undo_teams) ? '; any Selected / Training Only verdicts for ' . esc_html(implode(', ', $undo_teams)) . ' are now Tentative' : '') . '.' . esc_html($fee_message) . '</p></div>';
            } elseif ($trial && $trial->application_status === 'rejected') {
                // Reset rejected trial to pending
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array('application_status' => 'pending'),
                    array('id' => $trial_id),
                    array('%s'),
                    array('%d')
                );
                
                echo '<div class="notice notice-success"><p>Trial rejection undone successfully. Player returned to pending status.</p></div>';
            }
        } elseif ($action === 'delete_trial') {
            $trial = $wpdb->get_row($wpdb->prepare("
                SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d
            ", $trial_id));

            if (!$trial) {
                echo '<div class="notice notice-error"><p>Application not found.</p></div>';
                return;
            }

            // Accepted applications hold real assignments/invoices — undo
            // the assignment first so those are cleaned up properly.
            if ($trial->application_status === 'accepted') {
                echo '<div class="notice notice-error"><p>This application has been accepted — use <strong>Undo Assignment</strong> first, then delete.</p></div>';
                return;
            }

            // 1.88.0: the mark of the club's fee cover lives on the application; deleting it would silently end the
            // cover without re-pricing anything, so it is cleared first (which re-quotes and re-prices).
            if (isset($trial->fee_cover_reason) && $trial->fee_cover_reason !== null && trim((string) $trial->fee_cover_reason) !== '') {
                echo '<div class="notice notice-error"><p><strong>Not deleted.</strong> This application carries the club\'s fee cover (' . esc_html($trial->fee_cover_reason) . '). Clear it first, so the player\'s fee is worked out again.</p></div>';
                return;
            }

            // 1.77.0: an application with a live offer is not deleted (the
            // offer, its deposit and its emails all point at it). Offers
            // that are finished are kept, never deleted: they are the only
            // permanent record of a forfeit, a credit and who approved what,
            // so they are detached from the application and keep their own
            // name, email, season and team.
            $live_offer = self::live_offers_html($trial_id);
            if ($live_offer !== '') {
                echo '<div class="notice notice-error"><p><strong>Not deleted.</strong> This application has a live offer. End it first on the Offers page, then delete the application. ' . $live_offer . '</p></div>';
                return;
            }
            if (class_exists('TeamOversight_Offers')) {
                $detached = TeamOversight_Offers::detach_application($trial_id);
                if (empty($detached['ok'])) {
                    echo '<div class="notice notice-error"><p><strong>Not deleted.</strong> An offer for this application went live while you were deleting it. Reload the page and try again.</p></div>';
                    return;
                }
            }

            // Its trial number is never handed out again (a printed trial
            // book may still show it), even if this was the newest one.
            TeamOversight_Trials::retire_trial_number($trial->season, intval($trial->trial_number));

            $wpdb->delete($wpdb->prefix . 'team_trial_selections', array('application_id' => $trial_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'team_trial_notes', array('application_id' => $trial_id), array('%d'));
            $wpdb->delete($wpdb->prefix . 'trial_applications', array('id' => $trial_id), array('%d'));

            echo '<div class="notice notice-success"><p>Application deleted (' . esc_html($trial->name) . ', ' . esc_html($trial->season) . ') along with its verdicts and notes. The player can submit a fresh application.</p></div>';
        }
    }
    
    /**
     * Undo Assignment for a fee-timeline season (2027+): every playing
     * place the person holds on the application's teams (active or
     * stopped, by account or email) is a Remove (added by mistake) through
     * TeamOversight_Fee_Timeline::remove_mistake() (source undo): recorded
     * in the change table, charged nothing, re-priced under the account
     * email, the class history restarted when no place is left, and the
     * invoice deleted only when delete_invoice_if_empty() allows. Staff
     * places are never touched. A team with nothing refused still drops
     * its verdict to Tentative (as before 2027, even with no place left).
     * Returns array(invoice before (id, invoice_amount) or null,
     * still_on_team (any season place left), invoice_removed, accrued,
     * no_dates, manual, refused (messages)) for Undo's notice.
     */
    private function undo_timeline_places($trial, $undo_teams) {
        global $wpdb;
        $trial_uid = intval($trial->user_id);
        $fee_email = $trial->email;
        $fee_account = $trial_uid > 0 ? get_userdata($trial_uid) : false;
        if ($fee_account && $fee_account->user_email) {
            $fee_email = $fee_account->user_email;
        }
        // Worked out before anything is removed (an email with no account
        // resolves through its rows).
        $fee_uid = TeamOversight_Fees::resolve_user_id($fee_email);
        $invoice = $wpdb->get_row($wpdb->prepare("
            SELECT id, invoice_amount FROM {$wpdb->prefix}team_invoices
            WHERE (user_id = %d OR email = %s) AND season = %s
        ", $fee_uid, $fee_email, $trial->season));

        $refused = array();
        foreach ($undo_teams as $undo_team) {
            $undo_ids = $wpdb->get_col($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_assignments
                WHERE season = %s AND team = %s
                    AND role IN ('playing_member', 'training_only')
                    AND (email = %s OR email = %s OR (user_id > 0 AND user_id = %d))
                ORDER BY id
            ", $trial->season, $undo_team, $trial->email, $fee_email, $trial_uid));
            $team_refused = false;
            foreach ($undo_ids as $undo_id) {
                $removed = TeamOversight_Fee_Timeline::remove_mistake(intval($undo_id), null, 'undo', array('reason' => 'trial assignment undone, nothing paid'));
                if (empty($removed['ok'])) {
                    $refused[] = $undo_team . ': ' . $removed['error'];
                    $team_refused = true;
                }
            }
            if (!$team_refused) {
                self::sync_trial_after_assignment_removal($trial->email, $trial->season, $undo_team, $trial_uid);
            }
        }

        $still_on_team = (bool) $wpdb->get_var($wpdb->prepare("
            SELECT id FROM {$wpdb->prefix}team_assignments
            WHERE (user_id = %d OR email = %s) AND season = %s LIMIT 1
        ", $fee_uid, $fee_email, $trial->season));
        $invoice_removed = false;
        $accrued = 0.0;
        $no_dates = false;
        $manual = false;
        if ($invoice) {
            $exists = $wpdb->get_var($wpdb->prepare("SELECT id FROM {$wpdb->prefix}team_invoices WHERE id = %d", $invoice->id));
            $invoice_removed = !$exists;
            if ($exists) {
                $manual = TeamOversight_Fees::fee_is_manual($invoice->id);
                if (!$still_on_team && !$manual && TeamOversight_Fees::fees_released($trial->season)) {
                    $season_dates = TeamOversight_Fees::get_season_dates($trial->season);
                    $no_dates = !$season_dates || strtotime($season_dates['end']) <= strtotime($season_dates['start']);
                    if (!$no_dates) {
                        $fees = new TeamOversight_Fees();
                        $breakdown = $fees->fee_breakdown($fee_email, $trial->season);
                        $accrued = floatval($breakdown['total']);
                    }
                }
            }
        }
        return array($invoice, $still_on_team, $invoice_removed, $accrued, $no_dates, $manual, $refused);
    }

    public function ajax_bulk_accept_trials() {
        // Security check
        if (!wp_verify_nonce($_POST['bulk_trial_nonce'], 'bulk_trial_action')) {
            wp_send_json_error('Security check failed.');
            return;
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.');
            return;
        }
        
        global $wpdb;
        
        $trial_ids = json_decode(stripslashes($_POST['trial_ids']), true);
        $assigned_team = sanitize_text_field($_POST['assigned_team']);
        
        if (empty($trial_ids) || !is_array($trial_ids)) {
            wp_send_json_error('No trial applications selected.');
            return;
        }
        
        if (empty($assigned_team)) {
            wp_send_json_error('Please select a team.');
            return;
        }

        // 2027+ (fee timeline): one start date for the batch, checked for
        // every timeline season in it BEFORE the transaction starts, so a
        // date after the late-join cutoff writes nothing at all.
        $start_date = isset($_POST['start_date']) ? sanitize_text_field(wp_unslash($_POST['start_date'])) : '';
        $batch_ids = array_values(array_filter(array_map('intval', $trial_ids)));
        $batch_seasons = $batch_ids ? $wpdb->get_col("SELECT DISTINCT season FROM {$wpdb->prefix}trial_applications WHERE id IN (" . implode(',', $batch_ids) . ")") : array();
        foreach ($batch_seasons as $batch_season) {
            if (TeamOversight_Fees::timeline_applies($batch_season)) {
                if ($start_date === '') {
                    $start_date = current_time('Y-m-d');
                }
                $invalid = TeamOversight_Fee_Timeline::validate_start($batch_season, $start_date);
                if ($invalid !== null) {
                    wp_send_json_error('Nothing was accepted. ' . $invalid);
                    return;
                }
            }
        }

        $success_count = 0;
        $error_count = 0;
        $errors = array();

        // Start transaction
        $wpdb->query('START TRANSACTION');

        try {
            foreach ($trial_ids as $trial_id) {
                $trial_id = intval($trial_id);

                // Get trial info
                $trial = $wpdb->get_row($wpdb->prepare("
                    SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d
                ", $trial_id));

                if (!$trial) {
                    $errors[] = "Trial ID $trial_id not found.";
                    $error_count++;
                    continue;
                }

                if ($trial->application_status !== 'pending') {
                    $errors[] = "Trial for {$trial->name} is not pending.";
                    $error_count++;
                    continue;
                }

                // 1.77.0: a player with a live offer (for any team, not yet
                // locked in) is placed by the offer flow, not by a bulk
                // accept (the whole batch is then rolled back, like any
                // other refusal).
                if (TeamOversight_Fees::timeline_applies($trial->season)) {
                    $live_offer = self::live_offers_text($trial_id, null, true);
                    if ($live_offer !== '') {
                        $errors[] = "{$trial->name} has a live offer for $live_offer.";
                        $error_count++;
                        continue;
                    }
                }

                // Update trial status
                $update_result = $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array(
                        'application_status' => 'accepted',
                        'assigned_team' => $assigned_team
                    ),
                    array('id' => $trial_id),
                    array('%s', '%s'),
                    array('%d')
                );

                if ($update_result === false) {
                    $errors[] = "Failed to update trial for {$trial->name}.";
                    $error_count++;
                    continue;
                }

                if (TeamOversight_Fees::timeline_applies($trial->season)) {
                    // 2027+: placed through the fee timeline, inside this
                    // transaction. Already on the team counts as success;
                    // before the release no invoice is expected.
                    $placed = TeamOversight_Fee_Timeline::add_stretches(
                        array('user_id' => intval($trial->user_id), 'email' => $trial->email),
                        $trial->season,
                        array(array('team' => $assigned_team, 'role' => 'playing_member')),
                        $start_date,
                        'bulk_accept'
                    );
                    if (!$placed['ok']) {
                        $errors[] = "Could not place {$trial->name}: " . $placed['error'];
                        $error_count++;
                        continue;
                    }
                    if ($placed['not_priced']) {
                        $errors[] = "Failed to generate invoice for {$trial->name}.";
                        $error_count++;
                        continue;
                    }
                    $success_count++;
                    continue;
                }

                // Create team assignment
                $assignment_result = $wpdb->insert(
                    $wpdb->prefix . 'team_assignments',
                    array(
                        'user_id' => intval($trial->user_id),
                        'email' => $trial->email,
                        'season' => $trial->season,
                        'team' => $assigned_team,
                        'role' => 'playing_member',
                        'registration_status' => 'active',
                        'start_date' => current_time('Y-m-d'),
                        'is_active' => 1
                    ),
                    array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d')
                );
                
                if ($assignment_result === false) {
                    $errors[] = "Failed to create assignment for {$trial->name}.";
                    $error_count++;
                    continue;
                }
                
                // Generate invoice
                $fees = new TeamOversight_Fees();
                $invoice_result = $fees->generate_invoice($trial->email, $trial->season);

                // Before the season's fee release date no invoice is
                // expected — that's not a failure.
                if (!$invoice_result && TeamOversight_Fees::fees_released($trial->season)) {
                    $errors[] = "Failed to generate invoice for {$trial->name}.";
                    $error_count++;
                    continue;
                }
                
                $success_count++;
            }
            
            if ($error_count === 0) {
                $wpdb->query('COMMIT');
                $message = "Successfully accepted $success_count trial application(s) and assigned to team.";
                wp_send_json_success(array('message' => $message));
            } else {
                $wpdb->query('ROLLBACK');
                $error_summary = "Processed $success_count successfully, $error_count failed. Errors: " . implode(' ', $errors);
                wp_send_json_error($error_summary);
            }
            
        } catch (Exception $e) {
            $wpdb->query('ROLLBACK');
            wp_send_json_error('Database error: ' . $e->getMessage());
        }
    }
    
    public function ajax_bulk_reject_trials() {
        // Security check
        if (!wp_verify_nonce($_POST['bulk_trial_nonce'], 'bulk_trial_action')) {
            wp_send_json_error('Security check failed.');
            return;
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions.');
            return;
        }
        
        global $wpdb;
        
        $trial_ids = json_decode(stripslashes($_POST['trial_ids']), true);
        
        if (empty($trial_ids) || !is_array($trial_ids)) {
            wp_send_json_error('No trial applications selected.');
            return;
        }
        
        $success_count = 0;
        $error_count = 0;
        $errors = array();
        
        // Start transaction
        $wpdb->query('START TRANSACTION');
        
        try {
            foreach ($trial_ids as $trial_id) {
                $trial_id = intval($trial_id);
                
                // Get trial info
                $trial = $wpdb->get_row($wpdb->prepare("
                    SELECT * FROM {$wpdb->prefix}trial_applications WHERE id = %d
                ", $trial_id));
                
                if (!$trial) {
                    $errors[] = "Trial ID $trial_id not found.";
                    $error_count++;
                    continue;
                }
                
                if ($trial->application_status !== 'pending') {
                    $errors[] = "Trial for {$trial->name} is not pending.";
                    $error_count++;
                    continue;
                }

                // 1.77.0: an application with a live offer is not rejected
                // until the offer is withdrawn (the batch is rolled back).
                $live_offer = self::live_offers_text($trial_id);
                if ($live_offer !== '') {
                    $errors[] = "{$trial->name} has a live offer for $live_offer, so it was not rejected.";
                    $error_count++;
                    continue;
                }

                // Update trial status
                $update_result = $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array('application_status' => 'rejected'),
                    array('id' => $trial_id),
                    array('%s'),
                    array('%d')
                );
                
                if ($update_result === false) {
                    $errors[] = "Failed to reject trial for {$trial->name}.";
                    $error_count++;
                    continue;
                }
                
                $success_count++;
            }
            
            if ($error_count === 0) {
                $wpdb->query('COMMIT');
                $message = "Successfully rejected $success_count trial application(s).";
                wp_send_json_success(array('message' => $message));
            } else {
                $wpdb->query('ROLLBACK');
                $error_summary = "Processed $success_count successfully, $error_count failed. Errors: " . implode(' ', $errors);
                wp_send_json_error($error_summary);
            }
            
        } catch (Exception $e) {
            $wpdb->query('ROLLBACK');
            wp_send_json_error('Database error: ' . $e->getMessage());
        }
    }
    
    private function save_team_assignment() {
        if (!isset($_POST['assignment_nonce']) || !wp_verify_nonce($_POST['assignment_nonce'], $_POST['action'])) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }

        if (!current_user_can('manage_options')) {
            echo '<div class="notice notice-error"><p>Insufficient permissions.</p></div>';
            return;
        }

        global $wpdb;

        if ($_POST['action'] === 'add_assignment') {
            $user_email = sanitize_email($_POST['user_email']);
            $team = sanitize_text_field($_POST['team']);
            $role = sanitize_text_field($_POST['role']);
            $season = sanitize_text_field($_POST['season']);
            $start_date = sanitize_text_field($_POST['start_date']);

            // Every season: only a real date (what a date input sends).
            if (TeamOversight_Fee_Timeline::parse_date($start_date) === null) {
                echo '<div class="notice notice-error"><p>Please pick a valid start date.</p></div>';
                return;
            }

            if (!is_email($user_email)) {
                echo '<div class="notice notice-error"><p>Invalid email address.</p></div>';
                return;
            }

            $user = get_user_by('email', $user_email);
            if (!$user) {
                echo '<div class="notice notice-error"><p>User not found. Please ensure the user has an account first.</p></div>';
                return;
            }

            if (TeamOversight_Fees::timeline_applies($season)) {
                // 2027+ (fee timeline): the late-join cutoff, a duplicate
                // check by account OR email (an open place, or one covering
                // the start, in the same place on that team), then
                // add_stretches(), which records and re-prices.
                $placed = TeamOversight_Fee_Timeline::add_stretches(
                    array('user_id' => intval($user->ID), 'email' => $user_email),
                    $season,
                    array(array('team' => $team, 'role' => $role)),
                    $start_date,
                    'add_assignment'
                );
                if (!$placed['added'] && !empty($placed['skipped'])) {
                    $held = $placed['skipped'][0];
                    echo '<div class="notice notice-error"><p>This assignment already exists: they already hold ' . esc_html($held['team']) . ' as ' . esc_html(strtolower(TeamOversight_Fees::role_label($held['existing_role']))) . ' on that date. Change it on their Fee timeline (Member Lookup).</p></div>';
                    return;
                }
                if (!$placed['added']) {
                    echo '<div class="notice notice-error"><p>' . esc_html($placed['error']) . '</p></div>';
                    return;
                }
                $from = TeamOversight_Fee_Timeline::format_date($start_date);
                if ($placed['invoiced']) {
                    echo '<div class="notice notice-success"><p>Team assignment added from ' . esc_html($from) . ' and invoice generated.</p></div>';
                } elseif ($placed['repriced']) {
                    echo '<div class="notice notice-success"><p>Team assignment added from ' . esc_html($from) . ' and their invoice re-priced.</p></div>';
                } elseif ($placed['manual_kept']) {
                    echo '<div class="notice notice-success"><p>Team assignment added from ' . esc_html($from) . '. Their fee was set with Edit Fee, so it was kept as it is (the calculated amount is logged).</p></div>';
                } elseif (!$placed['released']) {
                    echo '<div class="notice notice-success"><p>Team assignment added from ' . esc_html($from) . '. ' . esc_html($season) . ' fees are released on ' . esc_html(TeamOversight_Fee_Timeline::format_date(TeamOversight_Fees::get_fee_release_date($season))) . ', so they\'ll be invoiced then.</p></div>';
                } else {
                    echo '<div class="notice notice-warning"><p>Team assignment added from ' . esc_html($from) . ' but invoice could not be generated. Please check fee matrix configuration.</p></div>';
                }
                return;
            }

            $existing = $wpdb->get_var($wpdb->prepare("
                SELECT id FROM {$wpdb->prefix}team_assignments 
                WHERE email = %s AND team = %s AND role = %s AND season = %s AND is_active = 1
            ", $user_email, $team, $role, $season));
            
            if ($existing) {
                echo '<div class="notice notice-error"><p>This assignment already exists.</p></div>';
                return;
            }
            
            $result = $wpdb->insert(
                $wpdb->prefix . 'team_assignments',
                array(
                    'user_id' => $user->ID,
                    'email' => $user_email,
                    'season' => $season,
                    'team' => $team,
                    'role' => $role,
                    'registration_status' => 'active',
                    'start_date' => $start_date,
                    'is_active' => 1
                ),
                array('%d', '%s', '%s', '%s', '%s', '%s', '%s', '%d')
            );
            
            if ($result) {
                $fees = new TeamOversight_Fees();
                $invoice_result = $fees->generate_invoice($user_email, $season);
                
                if ($invoice_result) {
                    echo '<div class="notice notice-success"><p>Team assignment added successfully and invoice generated.</p></div>';
                } elseif (!TeamOversight_Fees::fees_released($season)) {
                    echo '<div class="notice notice-success"><p>Team assignment added. ' . esc_html($season) . ' fees are released on ' . esc_html(date('j M Y', strtotime(TeamOversight_Fees::get_fee_release_date($season)))) . ', so they\'ll be invoiced then.</p></div>';
                } else {
                    echo '<div class="notice notice-warning"><p>Team assignment added successfully but invoice could not be generated. Please check fee matrix configuration.</p></div>';
                }
            } else {
                echo '<div class="notice notice-error"><p>Failed to add team assignment.</p></div>';
            }
        }
    }
    
    public function ajax_search_users() {
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'search_users')) {
            wp_send_json_error('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $query = sanitize_text_field($_POST['query']);
        $search_type = sanitize_text_field($_POST['search_type'] ?? 'both');
        
        if (strlen($query) < 2) {
            wp_send_json_error('Query too short');
        }
        
        global $wpdb;
        
        // Build search conditions based on search type
        $search_condition = '';
        if ($search_type === 'name') {
            $search_condition = 'u.display_name LIKE %s';
            $params = ['%' . $query . '%'];
        } elseif ($search_type === 'email') {
            $search_condition = 'u.user_email LIKE %s';
            $params = ['%' . $query . '%'];
        } else {
            $search_condition = '(u.user_email LIKE %s OR u.display_name LIKE %s)';
            $params = ['%' . $query . '%', '%' . $query . '%'];
        }
        
        $users = $wpdb->get_results($wpdb->prepare("
            SELECT u.user_email as email, u.display_name as name
            FROM {$wpdb->users} u
            WHERE {$search_condition}
            AND EXISTS (SELECT 1 FROM {$wpdb->usermeta} um WHERE um.user_id = u.ID AND um.meta_key = 'account_status' AND um.meta_value = 'approved')
            ORDER BY u.display_name
            LIMIT 6
        ", ...$params));
        
        wp_send_json_success($users);
    }
    
    public function ajax_update_assignment() {
        if (!wp_verify_nonce($_POST['nonce'], 'update_assignment')) {
            wp_send_json_error('Security check failed');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }
        
        global $wpdb;

        $assignment_id = intval($_POST['assignment_id']);

        // 2027+ places are changed only on the person's Fee timeline, which
        // records every change and re-prices from the real dates.
        $row_season = $wpdb->get_var($wpdb->prepare("SELECT season FROM {$wpdb->prefix}team_assignments WHERE id = %d", $assignment_id));
        if ($row_season !== null && TeamOversight_Fees::timeline_applies($row_season)) {
            wp_send_json_error($row_season . ' dates are changed on the person\'s Fee timeline (Member Lookup), not here.');
            return;
        }

        $team = sanitize_text_field($_POST['team']);
        $role = sanitize_text_field($_POST['role']);
        $start_date = sanitize_text_field($_POST['start_date']);
        $registration_status = sanitize_text_field($_POST['registration_status']);
        $end_date = sanitize_text_field($_POST['end_date'] ?? '');
        
        // Prepare update data
        $update_data = array(
            'team' => $team,
            'role' => $role,
            'start_date' => $start_date,
            'registration_status' => $registration_status
        );
        $update_format = array('%s', '%s', '%s', '%s');
        
        // Handle end_date and status logic
        if (current_user_can('manage_options') && isset($_POST['end_date'])) {
            if (!empty($end_date)) {
                $update_data['end_date'] = $end_date;
                $update_format[] = '%s';
                
                // Auto-set status to inactive if end date is in the past
                if ($end_date < current_time('Y-m-d')) {
                    $update_data['registration_status'] = 'inactive';
                    $update_data['is_active'] = 0;
                    $update_format[] = '%d';
                } else {
                    $update_data['is_active'] = $registration_status === 'active' ? 1 : 0;
                    $update_format[] = '%d';
                }
            } else {
                // Clear end_date if empty string provided
                $update_data['end_date'] = null;
                $update_format[] = '%s';
                $update_data['is_active'] = $registration_status === 'active' ? 1 : 0;
                $update_format[] = '%d';
            }
        } else {
            // Regular status update - set end_date if changing to inactive
            if ($registration_status === 'inactive') {
                // Get current assignment to check if end_date is already set
                $current_assignment = $wpdb->get_row($wpdb->prepare(
                    "SELECT end_date FROM {$wpdb->prefix}team_assignments WHERE id = %d",
                    $assignment_id
                ));
                
                if (!$current_assignment->end_date) {
                    $update_data['end_date'] = current_time('Y-m-d');
                    $update_format[] = '%s';
                }
            }
            $update_data['is_active'] = $registration_status === 'active' ? 1 : 0;
            $update_format[] = '%d';
        }
        
        $before = $wpdb->get_row($wpdb->prepare("
            SELECT email, season, team, role, user_id, is_active FROM {$wpdb->prefix}team_assignments WHERE id = %d
        ", $assignment_id));

        $result = $wpdb->update(
            $wpdb->prefix . 'team_assignments',
            $update_data,
            array('id' => $assignment_id),
            $update_format,
            array('%d')
        );

        if ($result !== false) {
            // Role/status changes affect the fee: checkpoint the fee-role
            // history and recalculate the invoice (payments preserved).
            if ($before) {
                // An active playing row that no longer counts for its team —
                // set Inactive or end-dated, moved to another team, or turned
                // into a staff role — is a removal from that team: sync the
                // trial verdicts as deleting does, or the
                // next Finalise puts the player back on the old team.
                $playing_roles = array('playing_member', 'training_only');
                if (in_array($before->role, $playing_roles, true) && intval($before->is_active) === 1
                    && (empty($update_data['is_active']) || $team !== $before->team || !in_array($role, $playing_roles, true))) {
                    $this->sync_trial_after_assignment_removal($before->email, $before->season, $before->team, intval($before->user_id));
                }
                $fees = new TeamOversight_Fees();
                $fees->recalculate_after_assignment_change($before->email, $before->season);
            }
            wp_send_json_success('Assignment updated successfully');
        } else {
            wp_send_json_error('Failed to update assignment');
        }
    }
    
    public function ajax_delete_assignment() {
        if (!wp_verify_nonce($_POST['nonce'], 'delete_assignment')) {
            wp_send_json_error('Security check failed');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }
        
        global $wpdb;

        $assignment_id = intval($_POST['assignment_id']);

        // Capture the row first so trial applications can be synced after.
        $assignment = $wpdb->get_row($wpdb->prepare("
            SELECT * FROM {$wpdb->prefix}team_assignments WHERE id = %d
        ", $assignment_id));

        // 2027+ places are removed only on the person's Fee timeline
        // (Remove (added by mistake), or Stopped playing on), never deleted here.
        if ($assignment && TeamOversight_Fees::timeline_applies($assignment->season)) {
            wp_send_json_error($assignment->season . ' dates are changed on the person\'s Fee timeline (Member Lookup), not here.');
            return;
        }

        // Re-price the person, not the deleted row's email snapshot: their
        // account's current email (worked out while the row still exists),
        // so every remaining row of theirs counts under (user_id OR email).
        // Under an older email their other teams can be missed, and someone
        // still on a team would be under-priced.
        $fee_email = '';
        if ($assignment) {
            $fee_email = $assignment->email;
            $fee_uid = intval($assignment->user_id) > 0 ? intval($assignment->user_id) : TeamOversight_Fees::resolve_user_id($assignment->email);
            $fee_account = $fee_uid > 0 ? get_userdata($fee_uid) : false;
            if ($fee_account && $fee_account->user_email) {
                $fee_email = $fee_account->user_email;
            }
        }

        $result = $wpdb->delete(
            $wpdb->prefix . 'team_assignments',
            array('id' => $assignment_id),
            array('%d')
        );

        if ($result !== false) {
            if ($assignment && in_array($assignment->role, array('playing_member', 'training_only'), true)) {
                $this->sync_trial_after_assignment_removal($assignment->email, $assignment->season, $assignment->team, intval($assignment->user_id));
            }
            if ($assignment) {
                $fees = new TeamOversight_Fees();
                $fees->recalculate_after_assignment_change($fee_email, $assignment->season);
            }
            wp_send_json_success('Assignment deleted successfully');
        } else {
            wp_send_json_error('Failed to delete assignment');
        }
    }

    /**
     * Keep trial applications in step when a playing assignment is removed:
     * drop the team from the accepted list (back to pending if none remain)
     * and downgrade the coach verdict for that team to Tentative — the
     * player stays visible on the coach's board as flagged, but the next
     * finalisation run won't silently recreate the assignment (it only
     * processes Selected / Training Only verdicts). Public static (1.70.0)
     * so the fee timeline can call it too; $this-> calls still work.
     */
    public static function sync_trial_after_assignment_removal($email, $season, $team, $user_id = 0) {
        global $wpdb;

        // 1.76.0: a locked-in offer for this team ends as "left" when its place
        // goes (a no-op for a season before 2027, for a player with no such
        // offer, and for a removal the offers class is making itself). It never
        // throws: it must not stop the verdict and application sync below.
        if (class_exists('TeamOversight_Offers')) {
            try {
                TeamOversight_Offers::on_place_left(intval($user_id), (string) $email, (string) $season, (string) $team);
            } catch (\Throwable $e) {
                error_log('Team Oversight: the offers hook for a removed place failed (' . get_class($e) . ')');
            }
        }

        // Match the person's application by user_id or email, whatever its
        // status — verdicts can exist without finalisation ever running.
        $applications = $wpdb->get_results($wpdb->prepare("
            SELECT * FROM {$wpdb->prefix}trial_applications
            WHERE season = %s AND (email = %s OR (user_id > 0 AND user_id = %d))
        ", $season, $email, intval($user_id)));

        foreach ($applications as $application) {
            // Downgrade any Selected / Training Only verdict for this team
            // to Tentative: the coach still sees the player flagged, but
            // finalisation won't silently recreate the assignment.
            // A changed verdict clears the player's acceptance of the offer.
            $wpdb->query($wpdb->prepare("
                UPDATE {$wpdb->prefix}team_trial_selections
                SET status = 'tentative', offer_accepted = 0, offer_accepted_at = NULL, offer_accepted_by = NULL, updated_date = %s
                WHERE application_id = %d AND team = %s AND status IN ('selected', 'training_only')
            ", current_time('mysql'), $application->id, $team));

            if ($application->application_status !== 'accepted') {
                continue;
            }

            // assigned_team tokens look like "SL2M" or "JPLM (T/O)".
            $tokens = array_filter(array_map('trim', explode(',', (string) $application->assigned_team)));
            $remaining = array();
            $removed = false;
            foreach ($tokens as $token) {
                if (trim(str_replace('(T/O)', '', $token)) === $team) {
                    $removed = true;
                } else {
                    $remaining[] = $token;
                }
            }

            if (!$removed) {
                continue;
            }

            if (empty($remaining)) {
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array('application_status' => 'pending', 'assigned_team' => null),
                    array('id' => $application->id),
                    array('%s', '%s'),
                    array('%d')
                );
            } else {
                $wpdb->update(
                    $wpdb->prefix . 'trial_applications',
                    array('assigned_team' => implode(', ', $remaining)),
                    array('id' => $application->id),
                    array('%s'),
                    array('%d')
                );
            }
        }
    }
    
    public function ajax_update_invoice() {
        if (!wp_verify_nonce($_POST['nonce'], 'update_invoice')) {
            wp_send_json_error('Security check failed');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }
        
        global $wpdb;

        $invoice_id = intval($_POST['invoice_id']);
        $invoice_amount = floatval($_POST['invoice_amount']);

        $exists = $wpdb->get_var($wpdb->prepare("
            SELECT id FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", $invoice_id));
        if (!$exists) {
            wp_send_json_error('Invoice not found');
        }

        // Only the FEE is editable. Paid is the payments ledger and
        // outstanding is always fee minus paid — money moves only through
        // Record Payment, never through an edit. A fee set here is manual
        // (fee_overridden, with when and by whom): no automatic re-price
        // changes it until Use calculated fee. Saving again keeps it manual
        // and restarts the logging of calculated amounts.
        $before = $wpdb->get_row($wpdb->prepare("
            SELECT invoice_amount, season, user_id, fee_overridden FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", $invoice_id));
        // A rise restarts the fee standing's clock from today; a lower fee
        // or a re-save doesn't.
        list($rise_fields, $rise_formats) = $before
            ? TeamOversight_Fees::fee_rise_fields($before->invoice_amount, $invoice_amount)
            : array(array(), array());
        $result = $wpdb->update(
            $wpdb->prefix . 'team_invoices',
            array_merge(array(
                'invoice_amount' => $invoice_amount,
                'fee_overridden' => 1,
                'fee_overridden_at' => current_time('mysql'),
                'fee_overridden_by' => get_current_user_id(),
                'fee_calculated_logged' => null,
            ), $rise_fields),
            array('id' => $invoice_id),
            array_merge(array('%f', '%d', '%s', '%d', '%f'), $rise_formats),
            array('%d')
        );
        $outstanding = TeamOversight_Payments::recompute_invoice($invoice_id);

        if ($before && floatval($before->invoice_amount) !== $invoice_amount) {
            TeamOversight_Log::add(
                'fee_edit',
                $before->season . ' season fee changed from $' . number_format($before->invoice_amount, 2) . ' to $' . number_format($invoice_amount, 2) . ' (set by hand: re-pricing keeps it)',
                array('user_id' => intval($before->user_id), 'amount' => $invoice_amount)
            );
        } elseif ($before && intval($before->fee_overridden) !== 1) {
            TeamOversight_Log::add(
                'fee_edit',
                $before->season . ' season fee of $' . number_format($invoice_amount, 2) . ' set by hand (re-pricing keeps it)',
                array('user_id' => intval($before->user_id), 'amount' => $invoice_amount)
            );
        }

        // 1.77.0: a fee set by hand is never capped, so say so when it is above
        // the maximum a player was quoted in an offer (they may ask for their
        // deposit back), or when the invoice is the holding invoice for an
        // accepted offer (lock-in will not re-price a manual fee).
        $warning = '';
        if ($result !== false && class_exists('TeamOversight_Offers')) {
            $inv = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}team_invoices WHERE id = %d", $invoice_id));
            if ($inv) {
                $ceiling = TeamOversight_Offers::cap_ceiling_for_invoice($inv);
                if ($ceiling && $invoice_amount > floatval($ceiling['amount']) + 0.004) {
                    $warning .= 'This is above the maximum quoted in the offer ($' . number_format($ceiling['amount'], 2) . '): the player may ask for their deposit back. A fee set by hand is not capped. ';
                }
                $stage = TeamOversight_Offers::deposit_stage($inv);
                if (is_array($stage) && isset($stage['stage']) && $stage['stage'] === 'deposit_due') {
                    $warning .= 'This invoice is holding a deposit for an accepted offer. When the player locks in, a fee set by hand is kept as it is: it is not re-priced.';
                }
            }
        }

        if ($result !== false) {
            wp_send_json_success(array('outstanding' => $outstanding, 'warning' => trim($warning)));
        } else {
            wp_send_json_error('Failed to update invoice');
        }
    }

    /**
     * Payment Management "Use calculated fee": a fee set with Edit Fee goes
     * back to automatic and is re-priced through the normal path (logged;
     * payments untouched, outstanding = fee - paid).
     */
    public function ajax_use_calculated_fee() {
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'use_calculated_fee')) {
            wp_send_json_error('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $invoice_id = isset($_POST['invoice_id']) ? intval($_POST['invoice_id']) : 0;
        $fees = new TeamOversight_Fees();
        $result = $invoice_id > 0 ? $fees->use_calculated_fee($invoice_id) : null;
        if ($result === null) {
            wp_send_json_error('Invoice not found — it may have been deleted. Reload the page.');
        }

        $money = function ($n) { return '$' . number_format($n, 2); };
        if (abs($result['after'] - $result['before']) >= 0.005) {
            $message = 'The fee is automatic again: re-priced from ' . $money($result['before']) . ' to ' . $money($result['after']) . '.';
        } elseif (!$result['released']) {
            $message = 'The fee is automatic again. Fees for this season aren\'t released yet, so it stays at ' . $money($result['after']) . ' until a release re-prices it (the release date arriving, or Release fees now; saving a date that has passed does not re-price fees already out).';
        } else {
            $message = 'The fee is automatic again and stays at ' . $money($result['after']) . ' (it matches the calculation, or no fee could be worked out from their teams and the fee matrix).';
        }
        wp_send_json_success($message);
    }

    public function ajax_set_payment_arrangement() {
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'set_payment_arrangement')) {
            wp_send_json_error('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $invoice_id = isset($_POST['invoice_id']) ? intval($_POST['invoice_id']) : 0;
        $on = isset($_POST['arrangement']) && $_POST['arrangement'] === '1';
        $note = isset($_POST['note']) ? sanitize_text_field(wp_unslash($_POST['note'])) : '';
        if ($invoice_id <= 0 || !TeamOversight_Payments::set_payment_arrangement($invoice_id, $on, $note)) {
            wp_send_json_error('Invoice not found — it may have been deleted. Reload the page.');
        }
        wp_send_json_success();
    }

    public function ajax_record_invoice_payment() {
        if (!isset($_POST['nonce']) || !wp_verify_nonce($_POST['nonce'], 'record_invoice_payment')) {
            wp_send_json_error('Security check failed');
        }

        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }

        $invoice_id = intval($_POST['invoice_id']);
        $amount = round(floatval($_POST['amount']), 2);
        $note = sanitize_text_field(isset($_POST['note']) ? wp_unslash($_POST['note']) : '');

        if (abs($amount) < 0.01) {
            wp_send_json_error('Amount must not be zero');
        }

        // record_payment() returns false for a missing invoice and for a
        // save that failed; say which, so a failed save isn't mistaken for
        // a deleted invoice (or retried as if nothing could have happened).
        global $wpdb;
        $exists = $invoice_id > 0 ? $wpdb->get_var($wpdb->prepare("
            SELECT id FROM {$wpdb->prefix}team_invoices WHERE id = %d
        ", $invoice_id)) : null;
        if (!$exists) {
            wp_send_json_error('Invoice not found — it may have been deleted. Reload the page.');
        }

        // 1.77.0: a refund that takes a locked-in player below their deposit
        // target leaves them locked in (nothing un-locks by itself); say so,
        // so the treasurer withdraws the offer if the place is going.
        $warning = '';
        if ($amount < 0 && class_exists('TeamOversight_Offers')) {
            $inv = $wpdb->get_row($wpdb->prepare("SELECT * FROM {$wpdb->prefix}team_invoices WHERE id = %d", $invoice_id));
            $stake = $inv ? TeamOversight_Offers::locked_in_stake($inv) : array('target_cents' => 0, 'ledger_cents' => 0);
            if ($stake['target_cents'] > 0 && $stake['ledger_cents'] + TeamOversight_Offers::to_cents($amount) < $stake['target_cents']) {
                $warning = ' Warning: this leaves the player below their deposit target, but they stay locked in. Withdraw the offer on the Offers page if the place is going.';
            }
        }

        $note = trim('Recorded by ' . wp_get_current_user()->display_name . ($note !== '' ? ' — ' . $note : ''));
        if (TeamOversight_Payments::record_payment($invoice_id, $amount, 'manual', $note)) {
            wp_send_json_success('Payment recorded' . $warning);
        } else {
            wp_send_json_error('The payment could not be saved, so nothing was recorded. Reload the page to check the invoice, then try again.');
        }
    }
    
    public function ajax_delete_invoice() {
        if (!wp_verify_nonce($_POST['nonce'], 'delete_invoice')) {
            wp_send_json_error('Security check failed');
        }
        
        if (!current_user_can('manage_options')) {
            wp_send_json_error('Insufficient permissions');
        }
        
        global $wpdb;

        $invoice_id = intval($_POST['invoice_id']);

        // The ledger is the source of truth: deleting an invoice that has
        // recorded payments would orphan real money. Zero the fee instead.
        $payment_count = intval($wpdb->get_var($wpdb->prepare("
            SELECT COUNT(*) FROM {$wpdb->prefix}team_invoice_payments WHERE invoice_id = %d
        ", $invoice_id)));
        if ($payment_count > 0) {
            wp_send_json_error('This invoice has ' . $payment_count . ' recorded payment(s) — deleting it would orphan that money. Set the fee to $0 instead (Edit Fee), or remove the payments first.');
        }

        $result = $wpdb->delete(
            $wpdb->prefix . 'team_invoices',
            array('id' => $invoice_id),
            array('%d')
        );

        if ($result !== false) {
            wp_send_json_success('Invoice deleted successfully');
        } else {
            wp_send_json_error('Failed to delete invoice');
        }
    }
    
}