<?php

if (!defined('ABSPATH')) {
    exit;
}

/**
 * Club Programs in the club calendar (2.1.0, spec 2.3).
 *
 * upcoming() is the ONE reader of an account's paid sessions of a program in
 * a date range: the calendar's programs source and the Club Programs
 * emails' {sessions} block both use it. It reads only, never writes, and its
 * order load is bounded: TeamOversight_Program_Booking::account_lines() with
 * a product list reads only those products' lines, from orders created
 * since 2 days before the earliest of them (never every order since the
 * program's first dated product).
 *
 * The source: register_hooks() adds 'programs' to murvc_calendar_sources;
 * source() turns each row into an event (id program-VARIATIONID, the
 * program's name, the session's venue, the notes and the Book page).
 */
class TeamOversight_Program_Calendar {

    const SOURCE_KEY = 'programs';

    private static $registered = false;

    /** The programs source on murvc_calendar_sources, once per request. */
    public static function register_hooks() {
        if (self::$registered) {
            return;
        }
        self::$registered = true;
        add_filter('murvc_calendar_sources', array(__CLASS__, 'add_source'));
    }

    /** murvc_calendar_sources: key => callable($user_id, $from, $to). */
    public static function add_source($sources) {
        if (!is_array($sources)) {
            $sources = array();
        }
        $sources[self::SOURCE_KEY] = array(__CLASS__, 'source');
        return $sources;
    }

    /** A real Y-m-d. */
    private static function valid_date($ymd) {
        return is_string($ymd) && preg_match('/^(\d{4})-(\d{2})-(\d{2})$/D', $ymd, $m) === 1 && checkdate(intval($m[2]), intval($m[3]), intval($m[1]));
    }

    /** Whether a product's children hold a session (not in the Bin) on or after $from. */
    private static function has_session_from(array $children, $from) {
        foreach ($children as $row) {
            if ($row['date'] !== '' && $row['date'] >= $from && $row['status'] !== 'trash') {
                return true;
            }
        }
        return false;
    }

    /**
     * The account's paid sessions of one program from $from to $to (local
     * Y-m-d, both included). It reads the lines of the program's dated
     * current and prepared products and of any earlier dated product with a
     * session on or after $from (account_lines() with that list), keeps the
     * paid ones, and looks each up in TeamOversight_Program_Sessions::children()
     * (read once per product) by variation. It drops a line with no session
     * row, a session in the Bin, a cancelled session and a date outside the
     * range; a closed session stays (it still runs). One row per variation,
     * qty added up when two lines hold it: variation_id, product_id, date,
     * start (the slot, HH:MM), end (session_end()), venue (session_venue())
     * and qty, in date and time order.
     */
    public static function upcoming($key, $user_id, $from, $to) {
        $key = (string) $key;
        $uid = intval($user_id);
        $from = (string) $from;
        $to = (string) $to;
        if ($key === '' || $uid <= 0 || !self::valid_date($from) || !self::valid_date($to) || $to < $from) {
            return array();
        }
        if (!class_exists('TeamOversight_Programs') || !class_exists('TeamOversight_Program_Sessions')
            || !class_exists('TeamOversight_Program_Booking') || !method_exists('TeamOversight_Program_Booking', 'account_lines')) {
            return array();
        }
        // product id => its children() (null until a line needs them).
        $children = array();
        $pids = array();
        foreach (TeamOversight_Programs::program_products($key) as $product) {
            $pid = intval($product['product_id']);
            if ($pid <= 0 || $product['kind'] !== 'dated' || array_key_exists($pid, $children)) {
                continue;
            }
            if ($product['role'] === 'past') {
                $kids = TeamOversight_Program_Sessions::children($pid);
                if (!self::has_session_from($kids, $from)) {
                    continue;
                }
                $children[$pid] = $kids;
            } else {
                $children[$pid] = null;
            }
            $pids[] = $pid;
        }
        if (empty($pids)) {
            return array();
        }
        $rows = array();
        foreach (TeamOversight_Program_Booking::account_lines($key, $uid, $pids) as $line) {
            if (!is_array($line) || !isset($line['state'], $line['product_id'], $line['variation_id']) || $line['state'] !== 'paid') {
                continue;
            }
            $pid = intval($line['product_id']);
            $vid = intval($line['variation_id']);
            $qty = isset($line['qty']) ? intval($line['qty']) : 0;
            if ($vid <= 0 || $qty < 1 || !array_key_exists($pid, $children)) {
                continue;
            }
            if ($children[$pid] === null) {
                $children[$pid] = TeamOversight_Program_Sessions::children($pid);
            }
            if (!isset($children[$pid][$vid])) {
                continue;
            }
            $row = $children[$pid][$vid];
            if ($row['date'] === '' || $row['status'] === 'trash' || $row['state'] === 'cancelled' || $row['date'] < $from || $row['date'] > $to) {
                continue;
            }
            if (isset($rows[$vid])) {
                $rows[$vid]['qty'] += $qty;
                continue;
            }
            $slot = (string) $row['slot'];
            $rows[$vid] = array(
                'variation_id' => $vid,
                'product_id' => $pid,
                'date' => $row['date'],
                'start' => preg_match('/^([01]\d|2[0-3]):[0-5]\d$/D', $slot) === 1 ? $slot : '',
                'end' => TeamOversight_Program_Sessions::session_end($row),
                'venue' => TeamOversight_Program_Sessions::session_venue($row, $key),
                'qty' => $qty,
            );
        }
        $rows = array_values($rows);
        usort($rows, function ($a, $b) {
            $by = strcmp($a['date'], $b['date']);
            if ($by !== 0) {
                return $by;
            }
            $by = strcmp($a['start'], $b['start']);
            return $by !== 0 ? $by : ($a['variation_id'] - $b['variation_id']);
        });
        return $rows;
    }

    /** The program's Book page address when it is published, else ''. */
    public static function book_url($key) {
        if (!class_exists('TeamOversight_Program_Setup')) {
            return '';
        }
        $setup = TeamOversight_Program_Setup::get((string) $key);
        $page = isset($setup['booking_page']) ? intval($setup['booking_page']) : 0;
        if ($page <= 0 || get_post_status($page) !== 'publish') {
            return '';
        }
        $url = get_permalink($page);
        return is_string($url) ? $url : '';
    }

    /** An event's notes: What to bring (one item a line), Good to know, N places, Your bookings. */
    public static function notes($key, $qty, $book_url) {
        $setup = class_exists('TeamOversight_Program_Setup') ? TeamOversight_Program_Setup::get((string) $key) : array();
        $parts = array();
        $bring = isset($setup['bring']) && is_string($setup['bring']) ? str_replace("\r", '', $setup['bring']) : '';
        $items = array_values(array_filter(array_map('trim', explode("\n", $bring)), 'strlen'));
        if (!empty($items)) {
            $parts[] = "What to bring:\n" . implode("\n", $items);
        }
        $good = isset($setup['good_to_know']) && is_string($setup['good_to_know']) ? trim(str_replace("\r", '', $setup['good_to_know'])) : '';
        if ($good !== '') {
            $parts[] = "Good to know:\n" . $good;
        }
        if (intval($qty) > 1) {
            $parts[] = intval($qty) . ' places';
        }
        if ((string) $book_url !== '') {
            $parts[] = 'Your bookings: ' . $book_url;
        }
        return implode("\n\n", $parts);
    }

    /**
     * The programs source: every program's upcoming() rows for the account
     * as calendar events (spec 2.3 item 3). Reads only.
     */
    public static function source($user_id, $from, $to) {
        $events = array();
        if (!class_exists('TeamOversight_Programs')) {
            return $events;
        }
        foreach (TeamOversight_Programs::get_programs() as $key => $program) {
            if (!is_array($program)) {
                continue;
            }
            $key = (string) $key;
            $rows = self::upcoming($key, $user_id, $from, $to);
            if (empty($rows)) {
                continue;
            }
            $name = isset($program['name']) && is_string($program['name']) ? trim($program['name']) : '';
            $book = self::book_url($key);
            foreach ($rows as $row) {
                $events[] = array(
                    'id' => 'program-' . intval($row['variation_id']),
                    'date' => $row['date'],
                    'start' => $row['start'],
                    'end' => $row['end'],
                    'title' => $name !== '' ? $name : $key,
                    'venue' => $row['venue'],
                    'location' => '',
                    'notes' => self::notes($key, $row['qty'], $book),
                    'url' => $book,
                );
            }
        }
        return $events;
    }
}
