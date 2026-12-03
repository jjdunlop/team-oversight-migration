<?php

if (!defined('ABSPATH')) {
    exit;
}

class TeamOversight_Imports {
    
    /** 2.0.0: whether team_accreditations has its user_id column (null = not checked yet this request). */
    private static $acc_user_id = null;

    public function __construct() {
    }
    
    /**
     * 2.0.0: does team_accreditations carry user_id yet? The column is added by
     * the 2.0.0 migration; until it has run (a page drawn in the request that
     * deploys the update, or a rollback's database), every reader and the
     * import keep to the email, as before. Checked once per request (SHOW
     * COLUMNS); $fresh checks again (tests).
     */
    public static function accreditations_have_user_id($fresh = false) {
        global $wpdb;
        if ($fresh || self::$acc_user_id === null) {
            $found = $wpdb->get_results("SHOW COLUMNS FROM {$wpdb->prefix}team_accreditations LIKE 'user_id'");
            self::$acc_user_id = !empty($found);
        }
        return self::$acc_user_id;
    }

    /**
     * 2.0.0: the account a RevSport row belongs to: the one account whose
     * VVID (`murvc_vvid`) is the row's VV ID, else the account whose email is
     * the row's email. 0 when neither finds exactly one account.
     */
    public static function account_for_accreditation($vvid, $email) {
        global $wpdb;
        $vvid = strtoupper(trim((string) $vvid));
        if ($vvid !== '') {
            $meta_key = class_exists('TeamOversight_Readiness') ? TeamOversight_Readiness::VVID_META : 'murvc_vvid';
            $ids = $wpdb->get_col($wpdb->prepare("
                SELECT DISTINCT user_id FROM {$wpdb->usermeta}
                WHERE meta_key = %s AND meta_value = %s
                LIMIT 2
            ", $meta_key, $vvid));
            if (count($ids) === 1 && get_userdata(intval($ids[0]))) {
                return intval($ids[0]);
            }
        }
        $email = trim((string) $email);
        if ($email !== '') {
            $user = get_user_by('email', $email);
            if ($user) {
                return intval($user->ID);
            }
        }
        return 0;
    }

    /**
     * 2.0.0: the team_accreditations row a RevSport row updates: the
     * account's row (by user_id) when an account was found, else the row with
     * its VV ID, else the row with its email. Once an account is found, a row
     * that carries ANOTHER account's id is never taken by VV ID or email (the
     * house rule: an email, or here a VV ID, matches only a row with no
     * account); with no account found any row may be taken, and keeps the
     * account it has. Newest row first. 0 when none.
     */
    private static function existing_accreditation_id($user_id, $vvid, $email, $has_user_id) {
        global $wpdb;
        $table = $wpdb->prefix . 'team_accreditations';
        $user_id = intval($user_id);
        $scope = '';
        if ($has_user_id && $user_id > 0) {
            $id = intval($wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE user_id = %d ORDER BY id DESC LIMIT 1", $user_id)));
            if ($id > 0) {
                return $id;
            }
            $scope = ' AND (user_id IS NULL OR user_id = 0)';
        }
        $vvid = trim((string) $vvid);
        if ($vvid !== '') {
            $id = intval($wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE vvid = %s{$scope} ORDER BY id DESC LIMIT 1", $vvid)));
            if ($id > 0) {
                return $id;
            }
        }
        return intval($wpdb->get_var($wpdb->prepare("SELECT id FROM {$table} WHERE email = %s{$scope} ORDER BY id DESC LIMIT 1", (string) $email)));
    }

    public function render_import_page() {
        if (isset($_POST['action'])) {
            $this->handle_import_action();
        }
        
        ?>
        <div class="wrap">
            <h1>Import Data</h1>
            
            <div class="import-export-section">
                <h3>Revolutionise Sport Data Import</h3>
                <p>Import accreditation data from RevSport CSV export.</p>
                
                <form method="post" enctype="multipart/form-data">
                    <div class="file-upload-area">
                        <p><strong>Upload RevSport CSV File</strong></p>
                        <input type="file" name="revsport_csv" accept=".csv" required>
                        <p class="description">Expected columns: VA ID, First name, Last name, Date of birth, Gender identity, Mobile phone, Email address, Payment status, Payment date, VA Coach, VA Referee</p>
                        <p class="description"><strong>Enhanced:</strong> Now imports payment status and full accreditation details including expiry dates.</p>
                    </div>
                    
                    <p>
                        <input type="submit" class="button button-primary" value="Import RevSport Data">
                        <input type="hidden" name="action" value="import_revsport">
                        <?php wp_nonce_field('import_revsport', 'import_nonce'); ?>
                    </p>
                </form>
            </div>
        </div>
        <?php
    }
    
    private function handle_import_action() {
        $action = sanitize_key(wp_unslash($_POST['action']));
        $nonce = isset($_POST['import_nonce']) ? sanitize_text_field(wp_unslash($_POST['import_nonce'])) : '';
        if (!current_user_can('manage_options') || !wp_verify_nonce($nonce, $action)) {
            echo '<div class="notice notice-error"><p>Security check failed.</p></div>';
            return;
        }
        
        switch ($action) {
            case 'import_revsport':
                $this->import_revsport_csv();
                break;
        }
    }
    
    private function import_revsport_csv() {
        if (!isset($_FILES['revsport_csv']) || $_FILES['revsport_csv']['error'] !== UPLOAD_ERR_OK) {
            echo '<div class="notice notice-error"><p>Failed to upload file.</p></div>';
            return;
        }
        
        $file_path = $_FILES['revsport_csv']['tmp_name'];
        $handle = fopen($file_path, 'r');
        
        if ($handle === FALSE) {
            echo '<div class="notice notice-error"><p>Failed to read CSV file.</p></div>';
            return;
        }
        
        global $wpdb;
        
        $header = fgetcsv($handle);
        $imported_count = 0;
        $updated_count = 0;
        $matched_count = 0;
        $errors = array();
        // 2.0.0: each row is tied to its account (user_id) when one is found.
        $has_user_id = self::accreditations_have_user_id();
        
        while (($data = fgetcsv($handle)) !== FALSE) {
            if (count($data) < 11) {
                continue;
            }
            
            $vvid = sanitize_text_field($data[0]);
            $first_name = sanitize_text_field($data[1]);
            $last_name = sanitize_text_field($data[2]);
            $email = sanitize_email($data[6]);
            $payment_status = sanitize_text_field($data[7]);
            $payment_date = sanitize_text_field($data[8]);
            $va_coach = sanitize_text_field($data[9]);
            $va_referee = sanitize_text_field($data[10]);
            
            if (empty($email) || !is_email($email)) {
                $errors[] = "Invalid email for {$first_name} {$last_name}";
                continue;
            }
            
            // Build comprehensive accreditation information
            $accreditations = array();
            if (!empty($payment_status)) {
                $accreditations[] = "Payment: " . $payment_status;
            }
            if (!empty($va_coach)) {
                $accreditations[] = "VA Coach: " . $va_coach;
            }
            if (!empty($va_referee)) {
                $accreditations[] = "VA Referee: " . $va_referee;
            }
            
            $accreditation_list = implode(', ', $accreditations);
            
            // Parse payment date for database storage
            $payment_date_formatted = null;
            if (!empty($payment_date)) {
                $parsed_date = strtotime($payment_date);
                if ($parsed_date !== false) {
                    $payment_date_formatted = date('Y-m-d', $parsed_date);
                }
            }
            
            // 2.0.0: the account first (VV ID against `murvc_vvid`, else the
            // email), then its row (by account, else VV ID, else email). The
            // row's email becomes the CSV's: it is Volleyball Victoria's copy,
            // which an account email change leaves alone.
            $user_id = self::account_for_accreditation($vvid, $email);
            if ($user_id > 0) {
                $matched_count++;
            }
            $existing = self::existing_accreditation_id($user_id, $vvid, $email, $has_user_id);

            $fields = array(
                'email' => $email,
                'vvid' => $vvid,
                'accreditation_list' => $accreditation_list,
                'payment_status' => $payment_status,
                'payment_date' => $payment_date_formatted
            );
            $formats = array('%s', '%s', '%s', '%s', '%s');
            if ($has_user_id && $user_id > 0) {
                $fields['user_id'] = $user_id;
                $formats[] = '%d';
            }

            if ($existing > 0) {
                $wpdb->update(
                    $wpdb->prefix . 'team_accreditations',
                    $fields,
                    array('id' => $existing),
                    $formats,
                    array('%d')
                );
                $updated_count++;
            } else {
                $wpdb->insert(
                    $wpdb->prefix . 'team_accreditations',
                    $fields,
                    $formats
                );
                $imported_count++;
            }
        }
        
        fclose($handle);
        
        echo '<div class="notice notice-success"><p>';
        echo esc_html("RevSport import completed: {$imported_count} new records, {$updated_count} updated records. {$matched_count} matched to an account.");
        if (!empty($errors)) {
            echo '<br>' . esc_html('Errors: ' . implode(', ', array_slice($errors, 0, 5)));
            if (count($errors) > 5) {
                echo esc_html(' and ' . (count($errors) - 5) . ' more...');
            }
        }
        echo '</p></div>';
    }
    
}