<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * WP-CLI for the email follow-through (2.0.0, TeamOversight_Email_Change).
 * backfill and sweep print counts only, never an address or a name;
 * history shows a person's addresses (an administrator's terminal). Run
 * with --user=<an admin> so the journal records who ran it.
 *
 *   wp club-manager email backfill [--apply]
 *   wp club-manager email history <user-id> [--limit=<n>] [--format=json]
 *   wp club-manager email sweep [--limit=<n>]
 *   wp club-manager email usernames [--apply]
 *
 * usernames prints counts only too.
 */
class TeamOversight_Email_Change_CLI {

    /**
     * Bring the club's stored email copies in line with each account's
     * current email. Without --apply nothing is written and only counts are
     * printed.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Rewrite the stale copies, join rows with no account to the account
     * whose email they carry, and fill missing seen meta. One journal row
     * per account touched; nobody is emailed.
     */
    public function backfill($args, $assoc) {
        $apply = !empty($assoc['apply']);
        $result = TeamOversight_Email_Change::backfill(!$apply);

        WP_CLI::line($apply ? 'Backfill (applied):' : 'Backfill (dry run, nothing written):');
        WP_CLI::line('  Accounts with something to do: ' . (int) $result['accounts']);
        $tables = array_unique(array_merge(array_keys($result['stale']), array_keys($result['adopt']), array_keys($result['written'])));
        sort($tables);
        $rows = array();
        foreach ($tables as $table) {
            $rows[] = array(
                'table' => $table,
                'stale_copies' => isset($result['stale'][$table]) ? (int) $result['stale'][$table] : 0,
                'no_account_to_join' => isset($result['adopt'][$table]) ? (int) $result['adopt'][$table] : 0,
                'written' => $apply ? (isset($result['written'][$table]) ? (int) $result['written'][$table] : 0) : '-',
            );
        }
        if (!empty($rows)) {
            WP_CLI\Utils\format_items('table', $rows, array('table', 'stale_copies', 'no_account_to_join', 'written'));
        } else {
            WP_CLI::line('  No stale copies and no rows to join.');
        }
        foreach ($result['flags'] as $type => $n) {
            WP_CLI::line('  Flagged, left alone (' . $type . '): ' . (int) $n . ' row(s)');
        }
        if (!empty($result['flagged_only'])) {
            WP_CLI::line('  Accounts with only flags an earlier backfill recorded (not recorded again): ' . (int) $result['flagged_only']);
        }
        WP_CLI::line('  Accounts with no seen meta: ' . (int) $result['no_seen']);
        if ($apply) {
            WP_CLI::line('  Journal rows written: ' . (int) $result['journal_rows']);
            WP_CLI::line('  Seen meta filled: ' . (int) $result['seen_filled']);
            if ((int) $result['busy'] > 0) {
                WP_CLI::warning((int) $result['busy'] . ' account(s) skipped: a merge or email change was running. Run it again.');
            }
            WP_CLI::success('Done.');
        } else {
            WP_CLI::line('Run with --apply to write these changes.');
        }
    }

    /**
     * Show an account's email changes, newest first.
     *
     * ## OPTIONS
     *
     * <user-id>
     * : The account.
     *
     * [--limit=<n>]
     * : How many rows. Default 20.
     *
     * [--format=<format>]
     * : table or json. Default table.
     */
    public function history($args, $assoc) {
        $user_id = isset($args[0]) ? (int) $args[0] : 0;
        if ($user_id <= 0) {
            WP_CLI::error('Give an account number.');
        }
        $limit = isset($assoc['limit']) ? max(1, (int) $assoc['limit']) : 20;
        $rows = array();
        foreach (TeamOversight_Email_Change::history($user_id, $limit) as $row) {
            $how = $row['route_words'] . ($row['backfill'] ? ' (backfill)' : '');
            if (!empty($row['username_only'])) {
                $how .= ' (username only, was ' . $row['old_username'] . ')';
            } elseif (isset($row['username']) && $row['username'] === 'changed') {
                $how .= ' (username changed too)';
            }
            $rows[] = array(
                'id' => $row['id'],
                'when' => $row['created_at'],
                'old' => $row['old_email'],
                'new' => $row['new_email'],
                'case_only' => $row['case_only'] ? 'yes' : '',
                'how' => $how,
                'who' => $row['who'],
                'records' => $row['total'],
                'flags' => count($row['flags']),
                'notice' => $row['notice'],
                'reason' => $row['reason'],
            );
        }
        if (empty($rows)) {
            WP_CLI::line('No email changes recorded for account ' . $user_id . '.');
            return;
        }
        WP_CLI\Utils\format_items(isset($assoc['format']) ? $assoc['format'] : 'table', $rows, array('id', 'when', 'old', 'new', 'case_only', 'how', 'who', 'records', 'flags', 'notice', 'reason'));
    }

    /**
     * Run the daily check once: follow through any account whose email
     * changed without it (no notices; rows with no account under the old
     * address are flagged, not joined). skipped counts accounts another run
     * finished while the check waited.
     *
     * ## OPTIONS
     *
     * [--limit=<n>]
     * : At most this many accounts. Default 50.
     */
    public function sweep($args, $assoc) {
        $limit = isset($assoc['limit']) ? max(1, (int) $assoc['limit']) : 50;
        $result = TeamOversight_Email_Change::sweep($limit);
        foreach ($result as $key => $n) {
            WP_CLI::line(sprintf('  %-10s %d', $key, (int) $n));
        }
        if ((int) $result['busy'] > 0) {
            WP_CLI::warning('A merge or email change was running, so the check stopped early. Run it again.');
        }
        WP_CLI::success('Done.');
    }

    /**
     * Set the username to the account email where the username is an email
     * address other than the account's (left from before 2.0.0, when the
     * username didn't follow). Without --apply nothing is written and only
     * counts are printed.
     *
     * ## OPTIONS
     *
     * [--apply]
     * : Rename them. Each renamed account is signed out everywhere and gets
     * one journal row; nobody is emailed and no club record is touched.
     */
    public function usernames($args, $assoc) {
        $apply = !empty($assoc['apply']);
        $result = TeamOversight_Email_Change::align_usernames(!$apply);

        WP_CLI::line($apply ? 'Usernames (applied):' : 'Usernames (dry run, nothing written):');
        WP_CLI::line('  Usernames that are an email other than the account email: ' . (int) $result['checked']);
        WP_CLI::line(($apply ? '  Changed to the account email: ' : '  Would change to the account email: ') . (int) $result['change']);
        $kept = (array) $result['kept'];
        ksort($kept);
        foreach ($kept as $reason => $n) {
            WP_CLI::line('  Kept (' . $reason . '): ' . (int) $n);
        }
        if ($apply) {
            WP_CLI::line('  Journal rows written: ' . (int) $result['journal_rows']);
            if ((int) $result['failed'] > 0) {
                WP_CLI::warning((int) $result['failed'] . ' account(s) failed: a database error. Run it again.');
            }
            if ((int) $result['busy'] > 0) {
                WP_CLI::warning((int) $result['busy'] . ' account(s) skipped: a merge or email change was running. Run it again.');
            }
            WP_CLI::success('Done.');
        } else {
            WP_CLI::line('Run with --apply to rename them.');
        }
    }
}

WP_CLI::add_command('club-manager email', 'TeamOversight_Email_Change_CLI');
