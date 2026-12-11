<?php
/**
 * Plugin Name: MURVC Club Manager
 * Description: MURVC club management: membership tiers and reporting (Club Membership), VVL trials, selections, assignments, fees and readiness (VVL Oversight), casual program attendance (Club Programs), coach profiles (Coaches), the club's policies and AGM papers (Club documents), and the Keep it up volleyball game with its members' leaderboard.
 * Version: 2.3.2
 * Author: MURVC
 * Requires at least: 5.0
 * Requires PHP: 7.4
 * Text Domain: team-oversight
 */

if (!defined('ABSPATH')) {
    exit;
}

define('TEAM_OVERSIGHT_VERSION', '2.3.2');
define('TEAM_OVERSIGHT_PLUGIN_DIR', plugin_dir_path(__FILE__));
define('TEAM_OVERSIGHT_PLUGIN_URL', plugin_dir_url(__FILE__));

// Activation hook
register_activation_hook(__FILE__, 'team_oversight_activate');

function team_oversight_activate() {
    team_oversight_create_tables();
    flush_rewrite_rules();
    // 1.97.0: a mailout left sending when the plugin was switched off gets its five-minute sender back
    // (team_oversight_create_tables() has loaded the class).
    if (class_exists('TeamOversight_Mailouts')) {
        TeamOversight_Mailouts::heal_schedule(true);
        TeamOversight_Mailouts::ensure_secret();
    }
    // 2.1.0: the club calendar's signing key, made once and never replaced.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-calendar.php';
    if (class_exists('TeamOversight_Calendar') && method_exists('TeamOversight_Calendar', 'ensure_secret')) {
        TeamOversight_Calendar::ensure_secret();
    }
}

// Deactivation hook
register_deactivation_hook(__FILE__, 'team_oversight_deactivate');

function team_oversight_deactivate() {
    wp_clear_scheduled_hook('team_oversight_membership_sync');
    wp_clear_scheduled_hook('team_oversight_overdue_reminders');
    wp_clear_scheduled_hook('murvc_dup_rescan');
    // 1.76.0: the offers feature's daily job and its email queue event.
    wp_clear_scheduled_hook('murvc_offers_daily');
    wp_clear_scheduled_hook('murvc_offers_email_queue');
    // 1.80.3: the delayed trial payment emails (one event per application, so clear them by hook).
    // Their markers stay (1.80.5), so once the plugin is back the daily check sends any still unpaid.
    if (function_exists('wp_unschedule_hook')) {
        wp_unschedule_hook('murvc_trial_payment_nudge');
    }
    // 1.97.0: Club mailouts' five-minute sender. A mailout still sending waits; once the plugin is back,
    // activation and the first request after it (TeamOversight_Mailouts::heal_schedule()) schedule it again.
    wp_clear_scheduled_hook('murvc_mailout_tick');
    // 2.1.0: the Club Programs emails' five-minute tick. Rows still queued wait; once the plugin is back the tick
    // is scheduled again on init, and each row is judged again at send time.
    wp_clear_scheduled_hook('murvc_program_mail_tick');
}

function team_oversight_create_tables() {
    global $wpdb;
    
    $charset_collate = $wpdb->get_charset_collate();
    
    $tables = array(
        'team_accreditations' => "
            CREATE TABLE {$wpdb->prefix}team_accreditations (
                id int(11) NOT NULL AUTO_INCREMENT,
                email varchar(255) NOT NULL,
                vvid varchar(50) DEFAULT NULL,
                accreditation_list text DEFAULT NULL,
                payment_status varchar(100) DEFAULT NULL,
                payment_date date DEFAULT NULL,
                user_id bigint(20) unsigned DEFAULT NULL,
                PRIMARY KEY (id),
                KEY email (email),
                KEY user_id (user_id)
            ) $charset_collate;
        ",
        'team_invoices' => "
            CREATE TABLE {$wpdb->prefix}team_invoices (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned DEFAULT NULL,
                email varchar(255) NOT NULL,
                name varchar(255) NOT NULL,
                season varchar(10) NOT NULL,
                invoice_amount decimal(10,2) NOT NULL,
                outstanding_amount decimal(10,2) NOT NULL,
                invoice_reference varchar(100) NOT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                fee_overridden tinyint(1) NOT NULL DEFAULT 0,
                fee_overridden_at datetime DEFAULT NULL,
                fee_overridden_by bigint(20) unsigned DEFAULT NULL,
                fee_calculated_logged decimal(10,2) DEFAULT NULL,
                PRIMARY KEY (id),
                KEY email (email),
                KEY season (season),
                KEY invoice_reference (invoice_reference)
            ) $charset_collate;
        ",
        'team_assignments' => "
            CREATE TABLE {$wpdb->prefix}team_assignments (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned DEFAULT NULL,
                email varchar(255) NOT NULL,
                season varchar(10) NOT NULL,
                team varchar(50) NOT NULL,
                role varchar(50) NOT NULL,
                registration_status varchar(20) DEFAULT 'active',
                start_date date DEFAULT NULL,
                end_date date DEFAULT NULL,
                is_active tinyint(1) DEFAULT 1,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY email (email),
                KEY season (season),
                KEY team (team),
                KEY is_active (is_active)
            ) $charset_collate;
        ",
        'fee_matrix' => "
            CREATE TABLE {$wpdb->prefix}fee_matrix (
                id int(11) NOT NULL AUTO_INCREMENT,
                version varchar(50) NOT NULL,
                fee_class varchar(100) NOT NULL,
                team_role varchar(50) NOT NULL,
                fee_amount decimal(10,2) NOT NULL,
                is_active tinyint(1) DEFAULT 0,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY version (version),
                KEY fee_class (fee_class),
                KEY team_role (team_role),
                KEY is_active (is_active)
            ) $charset_collate;
        ",
        'fee_matrix_versions' => "
            CREATE TABLE {$wpdb->prefix}fee_matrix_versions (
                id int(11) NOT NULL AUTO_INCREMENT,
                version varchar(50) NOT NULL UNIQUE,
                version_name varchar(100) NOT NULL,
                description text DEFAULT NULL,
                is_active tinyint(1) DEFAULT 0,
                created_by varchar(100) DEFAULT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY is_active (is_active)
            ) $charset_collate;
        ",
        'team_memberships' => "
            CREATE TABLE {$wpdb->prefix}team_memberships (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned NOT NULL,
                tier varchar(30) NOT NULL,
                start_date date NOT NULL,
                end_date date NOT NULL,
                source varchar(20) NOT NULL DEFAULT 'manual',
                order_id bigint(20) unsigned DEFAULT NULL,
                order_item_id bigint(20) unsigned DEFAULT NULL,
                product_id bigint(20) unsigned DEFAULT NULL,
                granted_by bigint(20) unsigned DEFAULT NULL,
                note varchar(255) DEFAULT '',
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                follow_start date DEFAULT NULL,
                follow_end date DEFAULT NULL,
                PRIMARY KEY (id),
                KEY user_id (user_id),
                KEY tier (tier),
                KEY end_date (end_date),
                KEY order_item_id (order_item_id)
            ) $charset_collate;
        ",
        'team_fee_segments' => "
            CREATE TABLE {$wpdb->prefix}team_fee_segments (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id bigint(20) unsigned DEFAULT NULL,
                email varchar(255) NOT NULL,
                season varchar(10) NOT NULL,
                fee_role varchar(50) NOT NULL,
                buckets text DEFAULT NULL,
                start_date date NOT NULL,
                end_date date DEFAULT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY email (email),
                KEY season (season)
            ) $charset_collate;
        ",
        'team_invoice_payments' => "
            CREATE TABLE {$wpdb->prefix}team_invoice_payments (
                id int(11) NOT NULL AUTO_INCREMENT,
                invoice_id int(11) NOT NULL,
                user_id bigint(20) unsigned DEFAULT NULL,
                order_id bigint(20) unsigned DEFAULT NULL,
                order_item_id bigint(20) unsigned DEFAULT NULL,
                amount decimal(10,2) NOT NULL,
                source varchar(20) NOT NULL DEFAULT 'online',
                note varchar(255) DEFAULT '',
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                PRIMARY KEY (id),
                KEY invoice_id (invoice_id),
                KEY user_id (user_id),
                KEY order_item_id (order_item_id)
            ) $charset_collate;
        ",
        'team_trial_selections' => "
            CREATE TABLE {$wpdb->prefix}team_trial_selections (
                id int(11) NOT NULL AUTO_INCREMENT,
                application_id int(11) NOT NULL,
                season varchar(10) NOT NULL,
                team varchar(50) NOT NULL,
                status varchar(20) NOT NULL DEFAULT 'tentative',
                created_by bigint(20) unsigned DEFAULT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                updated_date datetime DEFAULT NULL,
                PRIMARY KEY (id),
                UNIQUE KEY app_team (application_id, team),
                KEY season (season),
                KEY team (team)
            ) $charset_collate;
        ",
        'team_trial_notes' => "
            CREATE TABLE {$wpdb->prefix}team_trial_notes (
                id int(11) NOT NULL AUTO_INCREMENT,
                application_id int(11) NOT NULL,
                author_id bigint(20) unsigned NOT NULL,
                note text NOT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                updated_date datetime DEFAULT NULL,
                PRIMARY KEY (id),
                KEY application_id (application_id)
            ) $charset_collate;
        ",
        'trial_applications' => "
            CREATE TABLE {$wpdb->prefix}trial_applications (
                id int(11) NOT NULL AUTO_INCREMENT,
                user_id int(11) NOT NULL,
                email varchar(255) NOT NULL,
                name varchar(255) NOT NULL,
                season varchar(10) NOT NULL,
                trial_number int(11) DEFAULT NULL,
                interested_teams text NOT NULL,
                preferred_positions text NOT NULL,
                is_transfer_player tinyint(1) DEFAULT 0,
                form_data longtext DEFAULT NULL,
                application_status varchar(20) DEFAULT 'pending',
                assigned_team varchar(255) DEFAULT NULL,
                order_id bigint(20) unsigned DEFAULT NULL,
                created_date datetime DEFAULT CURRENT_TIMESTAMP,
                updated_date datetime DEFAULT NULL,
                PRIMARY KEY (id),
                KEY user_id (user_id),
                KEY email (email),
                KEY season (season),
                KEY application_status (application_status)
            ) $charset_collate;
        "
    );
    
    // 1.70.0: the fee timeline's change history. One definition, shared
    // with migrate_database() and create_tables(); activation runs before
    // the classes are loaded, so load the one that holds it.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-database.php';
    $tables['team_assignment_changes'] = TeamOversight_Database::assignment_changes_table_sql();
    // 1.75.0: confirmed players' team positions.
    $tables['team_positions'] = TeamOversight_Database::team_positions_table_sql();
    // 1.84.0: per-line ticks for dated Club Programs sessions (written from 1.85.0).
    $tables['team_program_line_ticks'] = TeamOversight_Database::program_line_ticks_table_sql();
    // 1.76.0: offers and deposits (offers, the email outbox, the
    // not-selected hold, and the fee matrix upper limits).
    foreach (TeamOversight_Database::offer_tables_sql() as $short => $sql) {
        $tables[$short] = $sql;
    }
    // 1.71.0: the account-merge journal and the 'not the same person' decisions.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-account-merge.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-duplicates.php';
    $tables['team_account_merges'] = TeamOversight_Account_Merge::table_sql();
    $tables['team_duplicate_decisions'] = TeamOversight_Duplicates::decisions_table_sql();
    // 1.81.0: coach profiles, their team ticks and their history.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-coaches.php';
    foreach (TeamOversight_Coaches::tables_sql() as $short => $sql) {
        $tables[$short] = $sql;
    }
    // 1.82.0: on a 1.81.x site activated again, add program_details right after program_roles first (behind
    // its SHOW COLUMNS check): dbDelta()'s own ADD COLUMN below would put it at the end of the table.
    TeamOversight_Coaches::add_details_column();
    // 1.90.0: Club documents (documents, their versions and their history).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-club-documents.php';
    foreach (TeamOversight_Club_Documents::tables_sql() as $short => $sql) {
        $tables[$short] = $sql;
    }
    // 1.97.0: Club mailouts (one row per mailout, and its recipients).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-mailouts.php';
    foreach (TeamOversight_Mailouts::tables_sql() as $short => $sql) {
        $tables[$short] = $sql;
    }
    // 1.98.0: Keep it up (one row per improvement on a player's best this month).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-keep-it-up.php';
    foreach (TeamOversight_Keep_It_Up::tables_sql() as $short => $sql) {
        $tables[$short] = $sql;
    }
    // 2.0.0: the email change journal (one row per change of an account's email and what followed it).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-email-change.php';
    $tables['team_email_changes'] = TeamOversight_Email_Change::table_sql();
    // 2.1.0: the Club Programs emails outbox (one row per email to one account).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-emails.php';
    if (class_exists('TeamOversight_Program_Emails') && method_exists('TeamOversight_Program_Emails', 'table_sql')) {
        $tables['team_program_emails'] = TeamOversight_Program_Emails::table_sql();
    }
    // 2.2.0: the Club Programs member changes journal (one row per member change or cancel of a booked session).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-changes.php';
    if (class_exists('TeamOversight_Program_Changes') && method_exists('TeamOversight_Program_Changes', 'table_sql')) {
        $tables['team_program_changes'] = TeamOversight_Program_Changes::table_sql();
    }

    require_once(ABSPATH . 'wp-admin/includes/upgrade.php');

    foreach ($tables as $table_name => $sql) {
        dbDelta($sql);
    }
}

// Load text domain for translations
add_action('init', 'team_oversight_load_textdomain');

function team_oversight_load_textdomain() {
    load_plugin_textdomain('team-oversight', false, dirname(plugin_basename(__FILE__)) . '/languages');
}

// Load components only when WordPress is fully loaded
add_action('plugins_loaded', 'team_oversight_init');

function team_oversight_init() {
    // Load all classes
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-database.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-log.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-email.php';
    // 2.3.2: order lines named with the year they are for (the checkout hook, the rules, the product's Revenue year field).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-line-year.php';
    // 2.0.5: copies of club emails to a member's extra addresses (send()'s copies, the UM form check, the heads-up,
    // the stop page).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-email-copies.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-account-emails.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-admin.php';
    // 1.81.2: pure profile rules (the MU Sport category's meanings and the 2027+ fee class adapter).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-profile-rules.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-fees.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-fee-timeline.php';
    // 1.88.0: the playing fee covered by the club (a Premier League MVP marked on their trial application; 1.88.1: not life members).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-fee-cover.php';
    // 1.89.0: Where your fees go, the committee's percentages shown on the Player Checklist.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-fee-breakdown.php';
    // 1.95.0: team fee columns, a named set of playing fees the committee gives a team (2027 on; the name is admin-only).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-fee-columns.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-trials.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-trial-emails.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-imports.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-exports.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-memberships.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-members-page.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-member-lookup.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-stats-page.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-programs.php';
    // 1.84.0: each Club Program's booking setup (the reader, its validation and one writer).
    // 1.85.0: its Setup tab and product actions (prepare, discard, switch, switch back).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-setup.php';
    // 1.85.0: Club Programs sessions (the generator, the writers, the guards, the Sessions tab, To refund).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-sessions.php';
    // 1.86.0: the Book page, the range add, the cart rules, the tier discount, the order-pay rule, the refund helper.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-booking.php';
    // 1.99.8: the way back through the yearly profile step (the step's redirect, the save, the register page's login links).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-way-back.php';
    // 2.1.0: the club calendar (one private feed per account, the My calendar page, Club Membership → Calendar), the club
    // venue list, the Club Programs calendar reader and source, and the Club Programs booking emails with their outbox.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-venues.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-calendar.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-calendar.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-emails.php';
    // 2.2.0: members change or cancel their own Club Programs sessions (the journal, the order lock, the committee
    // refund guard, the stale order screen guard, the grant check).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-program-changes.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-committee-access.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-coach-portal.php';
    // 1.91.0: club transfer limits (per team and club-wide), the coach portal's check, exceptions, the Configuration box.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-transfer-limits.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-payments.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-readiness.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-help-page.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-table-sort.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-duplicates.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-account-merge.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-duplicates-page.php';
    // 2.0.0: a member's email follows their account (the follow-through on every change of user_email, the
    // journal, the notices, the daily check, the WooCommerce and REST guards; Member Lookup's Change email uses it).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-email-change.php';
    // 1.76.0: offers, committee approval and deposits (2027 season on).
    // 1.79.0: offers are how selection works from 2027, with no switch; the
    // one-off upgrade (TeamOversight_Offers::maybe_upgrade()) runs on init.
    // 1.78.0: the wording of offers that is not an email body (Early Offer, money policy, offer page, coach portal).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offer-wording.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offers.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offer-emails.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offers-player.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offers-admin.php';
    // 1.78.0: the offers setup checks, the season settings form, the pages panel and the wording editor.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-offers-setup.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-not-selected.php';
    // 1.81.0: Coaches, one profile per coach typed by the committee (the
    // rules, readers and writers; the admin screens). 1.82.0: the
    // [club_coaches] shortcode that draws every public coach list.
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-coaches.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-coaches-admin.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-coaches-public.php';
    // 1.90.0: Club documents (the rules, storage, access and writers; the
    // permanent addresses /documents/<name>/ and the file streaming; the
    // committee's screens; the [club_documents] shortcode).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-club-documents.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-club-documents-route.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-club-documents-admin.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-club-documents-public.php';
    // 1.97.0: Club mailouts (the groups, the paced sender, the club news unsubscribe) and its
    // screens (Club Membership → Mailouts).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-mailouts.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-mailouts-admin.php';
    // 2.0.2: Happy to help (the Helping at the club answers on the sign-up and profile forms, their date stamp,
    // and Club Membership → Happy to help with its CSV).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-volunteers.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-volunteers-admin.php';
    // 1.98.0: Keep it up, the volleyball game and its members' leaderboard (the scores, runs and REST
    // routes; the shortcode and the footer link; Club Membership → Keep it up).
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-keep-it-up.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-keep-it-up-public.php';
    require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-keep-it-up-admin.php';
    if (defined('WP_CLI') && WP_CLI) {
        require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-account-merge-cli.php';
        // 2.0.0: wp club-manager email backfill|history|sweep.
        require_once TEAM_OVERSIGHT_PLUGIN_DIR . 'includes/class-email-change-cli.php';
    }

    // Initialize components. Fees and Database add their hooks once, statically (1.78.0): `new` of either is harmless anywhere.
    TeamOversight_Database::register_hooks();
    // Saved email wording moved to the 1.72 email format, once (a cheap
    // option check after that).
    TeamOversight_Email::maybe_upgrade();
    // Ultimate Member's account emails in the club look (added once).
    TeamOversight_Account_Emails::register_hooks();
    TeamOversight_Fees::register_hooks();
    // Static and guarded: hooks added once.
    TeamOversight_Fee_Timeline::register_hooks();
    // 1.88.0: the fee cover's two account-merge hooks (the kept account's offers and fee follow a merged cover), added once.
    TeamOversight_Fee_Cover::register_hooks();
    // 1.89.0: the Configuration box's admin-post handler (Where your fees go), added once.
    TeamOversight_Fee_Breakdown::register_hooks();
    // 1.95.0: the Team fee columns box's admin-post handler and its cache flush on murvc_offers_cache_flushed, added once.
    TeamOversight_Fee_Columns::register_hooks();
    // 1.91.0: the Club transfer limits box's admin-post handler, added once.
    TeamOversight_Transfer_Limits::register_hooks();
    // VVL Oversight → How it works: the calculator's AJAX hook, added once.
    TeamOversight_Help_Page::register_hooks();
    // 1.94.0: every list table on a Club Manager admin screen sorts by its headings (assets/table-sort.js).
    TeamOversight_Table_Sort::register_hooks();
    // Club Membership → Duplicate accounts: the scan's cache resets, the
    // login block during a merge, and the page's admin-post handlers.
    TeamOversight_Duplicates::register_hooks();
    TeamOversight_Account_Merge::register_hooks();
    TeamOversight_Duplicates_Page::register_hooks();
    // 2.0.0: the email follow-through (profile_update), the seen meta on a new account, the journal's cleanup when an
    // account is deleted, the notices, the daily check on the membership cron, and the WooCommerce and REST guards. Added once.
    TeamOversight_Email_Change::register_hooks();
    // 1.76.0: offers. Each is static and adds its hooks once per request;
    // every hook is added only if its method exists, so a class whose
    // builder has not filled it in yet registers nothing.
    TeamOversight_Offers::register_hooks();
    TeamOversight_Offer_Emails::register_hooks();
    TeamOversight_Offers_Player::register_hooks();
    TeamOversight_Offers_Admin::register_hooks();
    // 1.78.0: the setup checklist's "run the daily check now" button and the email-permission warning.
    TeamOversight_Offers_Setup::register_hooks();
    TeamOversight_Not_Selected::register_hooks();
    // 1.80.3: the delayed "pay your trial fee" email (15 minutes, only if still unpaid).
    TeamOversight_Trial_Emails::register_hooks();
    // 1.81.0: Coaches. Each is static and adds its hooks once per request
    // (1.82.0: the public class adds the shortcode on init).
    TeamOversight_Coaches::register_hooks();
    TeamOversight_Coaches_Admin::register_hooks();
    TeamOversight_Coaches_Public::register_hooks();
    // 1.90.0: Club documents. Each is static and adds its hooks once per request.
    TeamOversight_Club_Documents::register_hooks();
    TeamOversight_Club_Documents_Route::register_hooks();
    TeamOversight_Club_Documents_Admin::register_hooks();
    TeamOversight_Club_Documents_Public::register_hooks();
    // 1.97.0: Club mailouts: the five-minute schedule and its sender, the unsubscribe page, the daily prune;
    // the Mailouts screen and its admin-post handlers; Member Lookup's Club news emails buttons. Each added once.
    TeamOversight_Mailouts::register_hooks();
    TeamOversight_Mailouts_Admin::register_hooks();
    // 2.0.2: Happy to help: the stamp and clean-up on Ultimate Member's sign-up and profile saves; the screen and its CSV. Each added once.
    TeamOversight_Volunteers::register_hooks();
    TeamOversight_Volunteers_Admin::register_hooks();
    // 2.0.5: club email copies: the UM form check and tidy, the heads-up's cron event, the stop page, the email change
    // listener. Added once.
    TeamOversight_Email_Copies::register_hooks();
    TeamOversight_Member_Lookup::register_hooks();
    // 1.98.0: Keep it up: the REST routes and the deleted-account cleanup; the shortcode and the footer
    // link; the Keep it up screen and its admin-post handler. Each added once.
    TeamOversight_Keep_It_Up::register_hooks();
    TeamOversight_Keep_It_Up_Public::register_hooks();
    TeamOversight_Keep_It_Up_Admin::register_hooks();
    new TeamOversight_Trials();
    new TeamOversight_Imports();
    new TeamOversight_Exports();
    new TeamOversight_Memberships();
    new TeamOversight_Stats_Page(); // hooks the daily snapshot onto the membership cron
    new TeamOversight_Coach_Portal();
    new TeamOversight_Programs();
    // 1.85.0: Club Programs setup, sessions and their guards; each adds its hooks once, statically.
    TeamOversight_Programs::register_hooks();
    TeamOversight_Program_Setup::register_hooks();
    TeamOversight_Program_Sessions::register_hooks();
    // 1.86.0: the Book page, the cart and checkout rules, the order-pay rule, the product page forward and the refund helper; it adds its hooks once, statically.
    TeamOversight_Program_Booking::register_hooks();
    // 2.3.2: order lines named with their year at checkout, the Revenue year field, and Club Manager's answers for its fee
    // payment, deposit and trial fee lines (Club Programs adds its own above); static and added once.
    TeamOversight_Line_Year::register_hooks();
    // 1.99.8: a member sent to confirm their profile for the year comes back to the page they asked for; added once.
    TeamOversight_Way_Back::register_hooks();
    // 2.1.0: the venue list's admin-post handler; the calendar's feed, page, settings and cache drops; the Club Programs
    // calendar source; the Club Programs emails' queuing hooks and five-minute tick. Each static and added once; a class
    // missing or without the method registers nothing.
    foreach (array('TeamOversight_Venues', 'TeamOversight_Calendar', 'TeamOversight_Program_Calendar', 'TeamOversight_Program_Emails') as $calendar_class) {
        if (class_exists($calendar_class) && method_exists($calendar_class, 'register_hooks')) {
            call_user_func(array($calendar_class, 'register_hooks'));
        }
    }
    // 2.2.0: member changes: the committee refund guard, the $0.00 refund email filter, the stale order screen guard
    // and the order lock's release at shutdown; static and added once.
    if (class_exists('TeamOversight_Program_Changes')) {
        TeamOversight_Program_Changes::register_hooks();
    }
    new TeamOversight_Payments();
    new TeamOversight_Readiness();
    
    // Initialize admin interface
    if (is_admin()) {
        new TeamOversight_Admin();
    }
}
