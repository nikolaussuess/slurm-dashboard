<?php

// Enables PHP warnings
// Do NOT enable (i.e., set the DEBUG environment variable to 'yes') in productive setups!
if( getenv('DEBUG') === 'yes' ) {
    error_reporting(E_ALL);
    ini_set('display_startup_errors', 1);
    ini_set('display_errors', '1');
    ini_set('log_errors', '1');
}
else {
    ini_set('display_startup_errors', '0');
    ini_set('display_errors', '0');
}

session_start();
date_default_timezone_set('Europe/Vienna');
// Nonce for CSP to allow secure inline JS.
$csp_nonce = base64_encode(random_bytes(16));
header('Content-Type: text/html; charset=utf-8');
header('X-Frame-Options: SAMEORIGIN');
header('X-Content-Type-Options: nosniff');
header('X-XSS-Protection: 1; mode=block');
header("Content-Security-Policy: default-src 'self'; script-src 'self' 'nonce-$csp_nonce'; style-src 'self' 'unsafe-inline'; img-src 'self' data:; font-src 'self'; connect-src 'self'; frame-ancestors 'self';");
if (!empty($_SERVER['HTTPS']) && $_SERVER['HTTPS'] !== 'off') {
    header('Strict-Transport-Security: max-age=31536000; includeSubDomains; preload');
}

require_once __DIR__ . '/../TemplateLoader.inc.php';
require_once __DIR__ . '/../globals.inc.php';
require_once __DIR__ . '/../cache/CacheWrapper.inc.php';
require_once __DIR__ . '/../client/Client.inc.php';
require_once __DIR__ . '/../client/utils/DependencyResolver.inc.php';
require_once __DIR__ . '/../auth/auth.inc.php';
require_once __DIR__ . '/../utils.inc.php';

require_once __DIR__ . '/../view/links.tpl.php';
require_once __DIR__ . '/../view/job_actions_dropdown.tpl.php';
require_once __DIR__ . '/../view/login.tpl.php';
require_once __DIR__ . '/../view/maintenances.tpl.php';
require_once __DIR__ . '/../view/usage.tpl.php';
require_once __DIR__ . '/../view/job.tpl.php';
require_once __DIR__ . '/../view/slurm-queue.tpl.php';
require_once __DIR__ . '/../view/job_history.tpl.php';
require_once __DIR__ . '/../view/users.tpl.php';
require_once __DIR__ . '/../view/partitions.tpl.php';
require_once __DIR__ . '/../view/accounts.tpl.php';
require_once __DIR__ . '/../view/reservations.tpl.php';
require_once __DIR__ . '/../exceptions/ValidationException.inc.php';

$dao = \client\ClientFactory::newClient();
$title = "Clusterinfo " . config('CLUSTER_NAME');
$contents = "";

if( isset($_GET['action']) && $_GET['action'] == "logout"){
    // Clear all session variables (USER, csrf_token, etc.)
    session_unset();
    // Regenerate session ID and delete the old session data server-side.
    // This keeps the session active but empty, so a new CSRF token can be
    // generated immediately for the login form without a second session_start().
    session_regenerate_id(true);
}

// Check if the socket exists and add a warning otherwise
if( ! $dao->is_available() ){
    throw new \exceptions\RequestFailedException(
        "Cannot create socket.",
        '$dao->is_available() failed',
        "Cannot create socket. Is <kbd>slurmrestd</kbd> running? Please report this issue to " . config('ADMIN_EMAIL')
    );
}

if(!isset($_SESSION['USER'])) {

    if(isset($_GET['action']) && $_GET['action'] == "login"){
        if( !isset($_POST['username']) || !isset($_POST['password']) || !isset($_POST['method']) ){
            addError("Login failed.");
        }
        elseif (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
            http_response_code(403);
            addError("Invalid request (CSRF token mismatch).");
            $safe_username = \auth\validate_username($_POST['username']) ? $_POST['username'] : '(invalid username)';
            log_msg("CSRF token mismatch on action 'login' for '$safe_username' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                LOG_NOTICE, LOG_MODE_PHP|LOG_MODE_SYSLOG);
        }
        else {
            $username = $_POST['username'];
            $password = $_POST['password'];
            $method = $_POST['method'];
            if(auth($username, $password, $method)){
                session_regenerate_id(true);
                $_SESSION['USER'] = $username;
                addSuccess("Login successful!");
                log_msg("Successful login for '$username' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
            else {
                addError("Login failed.");
                $safe_username = preg_replace('/[^\x20-\x7E]/', '?', $username);
                log_msg("Failed login attempt for '$safe_username' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
        }
    }
    // Is set above if the login was successful.
    // Otherwise, the login form is displayed again.
    if( ! isset($_SESSION['USER']) && (!isset($_GET['action']) || $_GET['action'] != "about")) {
        $contents .= \view\login\get_login_form();
    }
}

# About page
if(isset($_GET['action']) && $_GET['action'] == "about"){
    $title = "About the cluster " . config("CLUSTER_NAME");
    $contents .= \view\login\get_about_page();
}

# User is logged in
if( isset($_SESSION['USER']) ){

    $action = $_GET['action'] ?? "usage";
    if( $action == "login") $action = "usage";

    // The maintenance banner is inserted here after the action has run, so that it already
    // reflects reservations that the action has just created, changed or deleted.
    $maintenances_position = strlen($contents);

    switch($action){

        case "usage":
            $title = 'Cluster usage';
            $contents .= \view\actions\get_all_nodes_usage(
                    $dao,
                    $csp_nonce,
                    isset($_GET['show_users']) && $_GET['show_users'] === '1'
            );
            break;

        case 'nodes':
            $node_name = $_GET['node_name'] ?? NULL;
            if ($node_name === NULL) {
                $title = 'Nodes';
                $contents .= \view\actions\get_nodes_list($dao);
                break;
            }
            if ( ! is_string($node_name) || ! in_array($node_name, $dao->getNodeList(), TRUE)) {
                http_response_code(404);
                addError("No such node.");
                break;
            }
            $title = 'Node ' . htmlspecialchars($node_name, ENT_QUOTES, 'UTF-8');
            $contents .= \view\actions\get_node_page($dao, $node_name);
            break;

        case 'partitions':
            $partition_name = $_GET['partition_name'] ?? NULL;
            if ($partition_name === NULL) {
                $title = 'Partitions';
                $contents .= \view\actions\get_partitions_list($dao->get_partitions(), is_string($_GET['orderby'] ?? NULL) ? $_GET['orderby'] : 'tier', $csp_nonce);
                break;
            }
            $partition = is_string($partition_name) ? $dao->get_partition($partition_name) : NULL;
            if ($partition === NULL) {
                http_response_code(404);
                addError("No such partition.");
                break;
            }
            $title = 'Partition ' . htmlspecialchars($partition_name, ENT_QUOTES, 'UTF-8');
            $contents .= \view\actions\get_partition_view($partition);
            break;

        case "job":
            if( ! isset($_GET['job_id']) || !ctype_digit($_GET['job_id'])){
                http_response_code(404);
                addError("No job ID given.");
                $title = '404 Not Found';
                $contents .= "404 Not Found.";
                break;
            }
            $job_id_view = (int)$_GET['job_id'];
            $job_sections = [];

            # SLURM QUEUE information
            // Title will also set <h1>
            $title = 'Job ' . $job_id_view;
            $exception = NULL;
            $in_slurm_queue = FALSE;
            // Used to link nodes and partitions; without them (slurmctld down) the names are shown as text
            try {
                $node_names = $dao->getNodeList();
                $partition_names = $dao->get_partition_list();
            } catch (\exceptions\RequestFailedException $e) {
                $node_names = [];
                $partition_names = [];
            }
            try {
                $query = $dao->get_job($job_id_view);
                if( $query == NULL ){
                    $contents .= "<p>Job " . $job_id_view . " not in active queue anymore.</p>";
                    // Here, it is not a 404 if the job is not found, because a job
                    // is removed vom the queue when it is finished but persists in slurmdb.
                    $in_slurm_queue = FALSE;
                }
                else {
                    $dependency_resolver = new \client\utils\DependencyResolver($dao);
                    $job_sections['Job queue information'] = \view\actions\get_slurm_jobinfo($query, $node_names, $partition_names, $dependency_resolver->renderDependencyListHTML($job_id_view) ?? '');
                    $in_slurm_queue = TRUE;
                }
            } catch (\exceptions\RequestFailedException $e) {
                addError('Job queue information: ' . $e->get_html_message());
                http_response_code(503); // Service unavailable
                $exception = $e;
            }

            # SLURMDB information
            try {
                $query = $dao->get_job_from_slurmdb($job_id_view);
                if($query == NULL){
                    $contents .= "<p>Job " . $job_id_view . " not found in <span class='monospaced'>slurmdb</span>.</p>";
                    // Here, it is a 404 if the job cannot be found.
                    // However, there might have been a delay while writing into slurmdb. So we only consider it to be a
                    // 404 if it was neither in slurmdb nor in slurm queue.
                    if( $exception === NULL && !$in_slurm_queue ) {
                        http_response_code(404);
                        $title = '404 Not Found';
                    }
                }
                else {
                    $job_sections['Slurmdb information'] = \view\actions\get_slurmdb_jobinfo($query, $node_names, $partition_names);
                }
            } catch (\exceptions\RequestFailedException $e) {
                addError('Job history information: ' . $e->get_html_message());
                http_response_code(503); // Service unavailable
                // If both slurmctl and slurmdb are down, rethrow the first exception.
                if( $exception != NULL )
                    throw $exception;
                // Otherwise, at least the queue information worked and the user will see
                // that information along with the error message.
            }

            $contents .= \view\actions\get_job_sections($job_sections);

            break;

        case "jobs":

            $title = 'Slurm queue';

            // Filter
            // Exclude partition p_low if parameter exclude_p_low=1
            $exclude_p_low = isset($_GET['exclude_p_low']) && $_GET['exclude_p_low'] == 1;
            $filter = array();
            if($exclude_p_low)
                $filter['exclude_p_low'] = 1;
            if(isset($_GET['orderby']))
                $filter['orderby'] = $_GET['orderby'];

            $jobs = $dao->get_jobs($filter);

            // Used to link nodes and partitions
            $contents .= \view\actions\get_slurm_queue($jobs, $exclude_p_low, $dao->getNodeList(), $dao->get_partition_list(), $csp_nonce);

            break;

        case 'job_history':

            // Get submitted filter form (reads $_GET and $_POST)
            $filter = \view\actions\get_slurmdb_filter_form_evaluation();

            $contents .= "<h2>Jobs</h2>";
            $title = 'Job history';

            $accounts = $dao->get_account_list();
            try {
                $users = $dao->get_users_list();
            } catch (\exceptions\RequestFailedException $e) {
                $users = [];
                addError($e->get_html_message());
            }
            // Nodes and partitions are used for the filter dropdowns and links; degrade gracefully if slurmctld is down.
            try {
                $nodes = $dao->getNodeList();
            } catch (\exceptions\RequestFailedException $e) {
                $nodes = [];
                addError($e->get_html_message());
            }
            try {
                $partitions = $dao->get_partition_list();
            } catch (\exceptions\RequestFailedException $e) {
                $partitions = [];
                addError($e->get_html_message());
            }

            $contents .= \view\actions\get_slurmdb_filter_form($filter, $accounts, $users, $nodes, $partitions);

            $jobs = $dao->get_jobs_from_slurmdb($filter);

            // slurmdbd does not provide pending reasons, so they are taken from the live queue.
            if( \utils\has_pending_job($jobs) ) {
                try {
                    $jobs = \utils\merge_live_job_reasons($jobs, $dao->get_jobs());
                } catch (\exceptions\RequestFailedException $e) {
                    // The reasons are optional: The history still works if slurmctld is down.
                }
            }

            $contents .= \view\actions\get_filtered_jobs_from_slurmdb($jobs, $nodes, $partitions, $filter);

            break;

        case 'users':
            $title = "List of users";
            $do = $_GET['do'] ?? NULL;

            // Username suggestions from LDAP for the add-user form (JSON, see user-autocomplete.js)
            if ($do === 'suggest') {
                header('Content-Type: application/json; charset=utf-8');
                $query = trim($_GET['q'] ?? '');

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    echo json_encode(['users' => []]);
                    exit;
                }
                // Short queries would match nearly everyone; long ones cannot be usernames or names.
                if ( ! \auth\LDAP::is_supported() || strlen($query) < 2 || strlen($query) > 64) {
                    echo json_encode(['users' => []]);
                    exit;
                }

                try {
                    $suggestions = (new \auth\LDAP())->search_usernames($query, $dao->get_users_list(), 15);
                } catch (\exceptions\AuthenticationError | \exceptions\ConfigurationError | \exceptions\RequestFailedException $e) {
                    // LDAP or slurmrestd unavailable, or invalid LDAP_USER_FILTER: answer with JSON instead of the HTML error page
                    http_response_code(503);
                    log_msg("Username suggestions failed: " . $e->getMessage(), LOG_WARNING, LOG_MODE_PHP);
                    $suggestions = [];
                }
                // Invalid UTF-8 in LDAP data would otherwise make json_encode() return FALSE (empty body)
                echo json_encode(['users' => $suggestions], JSON_INVALID_UTF8_SUBSTITUTE);
                exit;
            }

            // Add user
            if ($do === 'add') {
                $title = "Add new user";

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to add users.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Adding users requires JWT authentication. Please enable it in the configuration.");
                    break;
                }

                // Show the empty add form unless the user has already submitted it (POST).
                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $contents .= \view\actions\get_user_form(FALSE, NULL, $dao->get_account_list(), $dao->get_account_parents());
                    break;
                }

                if ( ! isset($_POST['csrf_token']) || ! \auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    break;
                }

                $new_username = trim($_POST['username'] ?? '');
                if ( ! \utils\is_valid_username($new_username)) {
                    http_response_code(400);
                    addError("Invalid username.");
                    break;
                }

                $default_account = $_POST['default_account'] ?? '';
                $admin_level     = $_POST['admin_level']      ?? 'None';

                if ( ! in_array($admin_level, ['None', 'Operator', 'Administrator'], TRUE)) {
                    http_response_code(400);
                    addError("Invalid administrator level.");
                    break;
                }

                $valid_accounts = $dao->get_account_list();

                if (empty($default_account) || ! in_array($default_account, $valid_accounts, TRUE)) {
                    http_response_code(400);
                    addError("A valid default account is required.");
                    $contents .= \view\actions\get_user_form(FALSE, NULL, $valid_accounts, $dao->get_account_parents());
                    break;
                }

                // Build associations from the authoritative account list — keys from POST are never
                // trusted directly; we iterate server-side accounts and look up submitted values.
                $new_associations = [];
                $account_en_raw   = is_array($_POST['account_enabled'] ?? NULL) ? $_POST['account_enabled'] : [];
                foreach ($valid_accounts as $account) {
                    // The default account is always included — selecting it via radio implies assignment.
                    if (($account_en_raw[$account] ?? '') !== '1' && $account !== $default_account)
                        continue;
                    $new_associations[] = ['account' => $account];
                }

                // Block re-adding an active user; allow re-adding a deleted one via create_user().
                $existing_user = $dao->get_user($new_username, TRUE);
                if ($existing_user !== NULL) {
                    $is_deleted = in_array('DELETED', $existing_user['flags'] ?? [], TRUE);
                    if (!$is_deleted) {
                        http_response_code(409);
                        addError("User " . htmlspecialchars($new_username, ENT_QUOTES, 'UTF-8') . " already exists. Use the edit form to modify an existing user.");
                        break;
                    }
                }

                if ($dao->create_user($new_username, $default_account, $new_associations, $admin_level)) {
                    addSuccess("User " . htmlspecialchars($new_username, ENT_QUOTES, 'UTF-8') . " created successfully.");
                    log_msg("Admin '{$_SESSION['USER']}' created Slurm user '$new_username'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs&with_deleted");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$new_username}?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$new_username}?with_assocs&with_deleted");
                    // Show the new user's profile rather than the full list.
                    // Without with_deleted: GET /user/{name}?with_assocs&with_deleted also returns the
                    // user's SOFT-DELETED associations (e.g. accounts the user had before being deleted),
                    // and in data_parser v0.0.43 they carry no flag that marks them as deleted.
                    $created = $dao->get_user($new_username);
                    if ($created !== NULL)
                        $contents .= \view\actions\get_user($new_username, $created, $dao->get_fairshare($new_username));
                    else
                        $contents .= \view\actions\get_users($dao->get_users(), $dao->get_users(FALSE), $csp_nonce);
                } else {
                    addError("Something went wrong when creating user " . htmlspecialchars($new_username, ENT_QUOTES, 'UTF-8') . ".");
                    // Re-show the form so the admin can correct or retry without losing context.
                    $contents .= \view\actions\get_user_form(FALSE, NULL, $valid_accounts, $dao->get_account_parents());
                }
                break;
            }

            // Delete user
            if ($do === 'delete') {

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to delete users.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Deleting users requires JWT authentication. Please enable it in the configuration.");
                    break;
                }
                if ( ! isset($_GET['user_name']) || ! \utils\is_valid_username($_GET['user_name'])) {
                    http_response_code(400);
                    addError("No valid user name provided.");
                    break;
                }
                $del_username = $_GET['user_name'];

                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $title    = "Delete user " . htmlspecialchars($del_username, ENT_QUOTES, 'UTF-8');
                    $contents .= \view\actions\get_delete_user_confirm($del_username);
                    break;
                }

                if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'delete user' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    break;
                }

                if ($dao->delete_user($del_username)) {
                    addSuccess("User " . htmlspecialchars($del_username, ENT_QUOTES, 'UTF-8') . " deleted.");
                    log_msg("Admin '{$_SESSION['USER']}' deleted Slurm user '$del_username'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs&with_deleted");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$del_username}?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$del_username}?with_assocs&with_deleted");
                    $contents .= \view\actions\get_users($dao->get_users(), $dao->get_users(FALSE), $csp_nonce);
                } else {
                    addError("Something went wrong when deleting user " . htmlspecialchars($del_username, ENT_QUOTES, 'UTF-8') . ".");
                    $contents .= \view\actions\get_delete_user_confirm($del_username);
                }
                break;
            }

            // Edit user
            if ($do === 'edit') {

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to edit users.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Editing users requires JWT authentication. Please enable it in the configuration.");
                    break;
                }

                if ( ! isset($_GET['user_name']) || ! \utils\is_valid_username($_GET['user_name'])) {
                    http_response_code(400);
                    addError("No valid user name provided.");
                    break;
                }
                $edit_username = $_GET['user_name'];

                // Load current user data so the form can be pre-filled and old associations are known.
                $edit_user_arr = $dao->get_user($edit_username, TRUE);
                if ($edit_user_arr === NULL) {
                    http_response_code(404);
                    addError("User " . htmlspecialchars($edit_username, ENT_QUOTES, 'UTF-8') . " not found.");
                    break;
                }

                if (in_array('DELETED', $edit_user_arr['flags'] ?? [], TRUE)) {
                    http_response_code(409);
                    addError("User " . htmlspecialchars($edit_username, ENT_QUOTES, 'UTF-8') . " is deleted. "
                        . "Editing a deleted user via the dashboard corrupts the slurmdb entry. "
                        . "Please re-add the user via the <a href=\"?action=users&amp;do=add\">\"Add user\" form</a> first.");
                    break;
                }

                // with_deleted was only needed to detect the DELETED flag above. For the form and for
                // $old_accounts we need the ACTIVE associations only: with with_deleted, soft-deleted
                // associations are returned too (without any deleted marker in v0.0.43), so they would
                // show up as assigned accounts and save_user() would try to delete them again.
                $edit_user_active = $dao->get_user($edit_username);
                if ($edit_user_active !== NULL)
                    $edit_user_arr = $edit_user_active;

                $title = "Edit user " . htmlspecialchars($edit_username, ENT_QUOTES, 'UTF-8');

                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $contents .= \view\actions\get_user_form(TRUE, $edit_user_arr, $dao->get_account_list(), $dao->get_account_parents());
                    break;
                }

                if ( ! isset($_POST['csrf_token']) || ! \auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    break;
                }

                // Username from the hidden field must match the GET parameter (guards against tampered forms).
                if (trim($_POST['username'] ?? '') !== $edit_username) {
                    http_response_code(400);
                    addError("Username mismatch between form and URL.");
                    break;
                }

                $default_account = $_POST['default_account'] ?? '';
                $admin_level     = $_POST['admin_level']      ?? 'None';

                if ( ! in_array($admin_level, ['None', 'Operator', 'Administrator'], TRUE)) {
                    http_response_code(400);
                    addError("Invalid administrator level.");
                    break;
                }

                $valid_accounts = $dao->get_account_list();

                if (empty($default_account) || ! in_array($default_account, $valid_accounts, TRUE)) {
                    http_response_code(400);
                    addError("A valid default account is required.");
                    $contents .= \view\actions\get_user_form(TRUE, $edit_user_arr, $valid_accounts, $dao->get_account_parents());
                    break;
                }

                // Build associations from the authoritative account list.
                $new_associations = [];
                $account_en_raw   = is_array($_POST['account_enabled'] ?? NULL) ? $_POST['account_enabled'] : [];
                foreach ($valid_accounts as $account) {
                    // The default account is always included — selecting it via radio implies assignment.
                    if (($account_en_raw[$account] ?? '') !== '1' && $account !== $default_account)
                        continue;
                    $new_associations[] = ['account' => $account];
                }

                // Extract current associations for diff computation inside save_user().
                // Only consider associations on the configured cluster — the user may have
                // associations on other clusters that must not be touched.
                $old_accounts = array_column(
                    array_filter(
                        $edit_user_arr['associations'] ?? [],
                        fn($a) => ($a['cluster'] ?? '') === config('CLUSTER_NAME')
                    ),
                    'account'
                );

                if ($dao->save_user($edit_username, $default_account, $new_associations, $old_accounts, $admin_level)) {
                    addSuccess("User " . htmlspecialchars($edit_username, ENT_QUOTES, 'UTF-8') . " updated successfully.");
                    log_msg("Admin '{$_SESSION['USER']}' updated Slurm user '$edit_username'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs&with_deleted");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/users");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$edit_username}?with_assocs");
                    $cache->delete("slurmdb/" . $dao::api_version . "/user/{$edit_username}?with_assocs&with_deleted");
                    // Re-fetch updated user data to show the refreshed profile.
                    // Without with_deleted, so that soft-deleted associations are not shown as active.
                    $contents .= \view\actions\get_user($edit_username, $dao->get_user($edit_username), $dao->get_fairshare($edit_username));
                } else {
                    addError("Something went wrong when updating user " . htmlspecialchars($edit_username, ENT_QUOTES, 'UTF-8') . ".");
                    // Re-show the form with the current (pre-save) data so the admin can retry.
                    $contents .= \view\actions\get_user_form(TRUE, $edit_user_arr, $valid_accounts, $dao->get_account_parents());
                }
                break;
            }

            // View / list
            // Normal users may only view their own profile; admins see everything.

            if( ! isset( $_GET['user_name'] ) || empty($_GET['user_name']) ){
                if( ! \auth\current_user_is_privileged() ){
                    http_response_code(403);
                    $contents .= "403 Forbidden.<br>";
                    $contents .= "Only admins are allowed to list all users.";
                    break;
                }
                $contents .= \view\actions\get_users($dao->get_users(), $dao->get_users(FALSE), $csp_nonce);
            }
            else {
                $user_name = $_GET['user_name'];
                if(!\utils\is_valid_username($user_name)){
                    http_response_code(400);
                    addError("Invalid user name.");
                    break;
                }
                if( ! \auth\current_user_is_privileged() && $user_name !== $_SESSION['USER']){
                    http_response_code(403);
                    $contents .= "403 Forbidden.<br>";
                    $contents .= "Only admins are allowed to list all users or other user's profiles.";
                    break;
                }
                $user_slurm = $dao->get_user($user_name, TRUE);
                if($user_slurm === NULL){
                    http_response_code(404);
                    addError("User " . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') . " does not exist.");
                    break;
                }

                // with_deleted is needed so that deleted users can still be viewed (404 otherwise).
                // For an ACTIVE user, reload without with_deleted: otherwise soft-deleted associations
                // (e.g. accounts from before a delete/re-add) are listed as if they were active.
                if (!in_array('DELETED', $user_slurm['flags'] ?? [], TRUE)) {
                    $user_slurm_active = $dao->get_user($user_name);
                    if ($user_slurm_active !== NULL)
                        $user_slurm = $user_slurm_active;
                }

                try {
                    $shares = $dao->get_fairshare($user_name);
                } catch (\exceptions\RequestFailedException $e) {
                    $shares = [];
                    addError($e->get_html_message());
                }

                $title = 'User info';
                $contents .= \view\actions\get_user($user_name, $user_slurm, $shares);
            }

            break;

        case 'accounts':
            $title = "Accounts";
            $do    = $_GET['do'] ?? NULL;

            // Add account
            if ($do === 'add') {
                $title = "Add new account";

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to add accounts.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Adding accounts requires JWT authentication. Please enable it in the configuration.");
                    break;
                }

                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $contents .= \view\actions\get_account_form(FALSE, NULL, NULL,
                        $dao->get_account_list(), $dao->get_qos_list());
                    break;
                }

                if ( ! isset($_POST['csrf_token']) || ! \auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    break;
                }

                $new_account_name = trim($_POST['account_name'] ?? '');
                if ( ! \utils\is_valid_account_name($new_account_name)) {
                    http_response_code(400);
                    addError("Invalid account name.");
                    $contents .= \view\actions\get_account_form(FALSE, NULL, NULL,
                        $dao->get_account_list(), $dao->get_qos_list());
                    break;
                }

                // Guard against overwriting an active account.
                $existing       = $dao->get_account($new_account_name);
                $already_exists = $existing !== NULL && !in_array('DELETED', $existing['flags'], TRUE);
                if ($already_exists) {
                    http_response_code(409);
                    addError("Account " . htmlspecialchars($new_account_name, ENT_QUOTES, 'UTF-8') . " already exists. Use the edit form to modify it.");
                    $contents .= \view\actions\get_account_form(FALSE, NULL, NULL,
                        $dao->get_account_list(), $dao->get_qos_list());
                    break;
                }

                $description  = trim($_POST['description']  ?? '');
                $organization = trim($_POST['organization'] ?? '');
                $parent       = trim($_POST['parent_account'] ?? '') ?: NULL;
                $shares_raw   = trim($_POST['shares'] ?? '');
                $shares       = ($shares_raw !== '' && ctype_digit($shares_raw)) ? (int)$shares_raw : NULL;
                $default_qos  = trim($_POST['default_qos'] ?? '') ?: NULL;

                $valid_accounts = $dao->get_account_list();
                $valid_qos      = $dao->get_qos_list();

                $validation_failed = FALSE;
                if ($parent !== NULL && !in_array($parent, $valid_accounts, TRUE)) {
                    http_response_code(400);
                    addError("Invalid parent account.");
                    $validation_failed = TRUE;
                }
                if ($default_qos !== NULL && !in_array($default_qos, $valid_qos, TRUE)) {
                    http_response_code(400);
                    addError("Invalid default QOS.");
                    $validation_failed = TRUE;
                }
                if ($validation_failed) {
                    $contents .= \view\actions\get_account_form(FALSE, NULL, NULL,
                        $valid_accounts, $valid_qos);
                    break;
                }

                if ($dao->save_account($new_account_name, $description, $organization, [], $parent, $shares, $default_qos, TRUE)) {
                    addSuccess("Account " . htmlspecialchars($new_account_name, ENT_QUOTES, 'UTF-8') . " created successfully.");
                    log_msg("Admin '{$_SESSION['USER']}' created Slurm account '$new_account_name'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/accounts");
                    $cache->delete("slurmdb/" . $dao::api_version . "/associations?cluster=" . urlencode(config('CLUSTER_NAME')));
                    // The existence check above has cached the (empty) response for the new account.
                    $cache->delete("slurmdb/" . $dao::api_version . "/account/{$new_account_name}");
                    $created = $dao->get_account($new_account_name);
                    if ($created !== NULL)
                        $contents .= \view\actions\get_account_view($new_account_name, $created,
                            $dao->get_account_root_association($new_account_name),
                            $dao->get_account_users($new_account_name));
                    else
                        $contents .= \view\actions\get_accounts_list($dao->get_accounts(), $dao->get_account_parents());
                } else {
                    addError("Something went wrong when creating account " . htmlspecialchars($new_account_name, ENT_QUOTES, 'UTF-8') . ".");
                    $contents .= \view\actions\get_account_form(FALSE, NULL, NULL,
                        $valid_accounts, $valid_qos);
                }
                break;
            }

            // Edit account
            if ($do === 'edit') {

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to edit accounts.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Editing accounts requires JWT authentication. Please enable it in the configuration.");
                    break;
                }

                if ( ! isset($_GET['account_name']) || ! \utils\is_valid_account_name($_GET['account_name'])) {
                    http_response_code(400);
                    addError("No valid account name provided.");
                    break;
                }
                $edit_account_name = $_GET['account_name'];

                $edit_account_arr = $dao->get_account($edit_account_name);
                if ($edit_account_arr === NULL) {
                    http_response_code(404);
                    addError("Account " . htmlspecialchars($edit_account_name, ENT_QUOTES, 'UTF-8') . " not found.");
                    break;
                }
                $edit_root_assoc   = $dao->get_account_root_association($edit_account_name);
                $title             = "Edit account " . htmlspecialchars($edit_account_name, ENT_QUOTES, 'UTF-8');

                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    $contents .= \view\actions\get_account_form(TRUE, $edit_account_arr, $edit_root_assoc,
                        $dao->get_account_list(), $dao->get_qos_list());
                    break;
                }

                if ( ! isset($_POST['csrf_token']) || ! \auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    break;
                }

                if (trim($_POST['account_name'] ?? '') !== $edit_account_name) {
                    http_response_code(400);
                    addError("Account name mismatch between form and URL.");
                    break;
                }

                $description  = trim($_POST['description']  ?? '');
                $organization = trim($_POST['organization'] ?? '');
                $parent       = trim($_POST['parent_account'] ?? '') ?: NULL;
                $shares_raw   = trim($_POST['shares'] ?? '');
                $shares       = ($shares_raw !== '' && ctype_digit($shares_raw)) ? (int)$shares_raw : NULL;
                $default_qos  = trim($_POST['default_qos'] ?? '') ?: NULL;

                $valid_accounts = $dao->get_account_list();
                $valid_qos      = $dao->get_qos_list();

                $validation_failed = FALSE;
                if ($parent !== NULL && (!in_array($parent, $valid_accounts, TRUE) || $parent === $edit_account_name)) {
                    http_response_code(400);
                    addError("Invalid parent account.");
                    $validation_failed = TRUE;
                }
                if ($default_qos !== NULL && !in_array($default_qos, $valid_qos, TRUE)) {
                    http_response_code(400);
                    addError("Invalid default QOS.");
                    $validation_failed = TRUE;
                }
                if ($validation_failed) {
                    $contents .= \view\actions\get_account_form(TRUE, $edit_account_arr, $edit_root_assoc,
                        $valid_accounts, $valid_qos);
                    break;
                }

                if ($dao->save_account($edit_account_name, $description, $organization, [], $parent, $shares, $default_qos)) {
                    addSuccess("Account " . htmlspecialchars($edit_account_name, ENT_QUOTES, 'UTF-8') . " updated successfully.");
                    log_msg("Admin '{$_SESSION['USER']}' updated Slurm account '$edit_account_name'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/accounts");
                    $cache->delete("slurmdb/" . $dao::api_version . "/associations?cluster=" . urlencode(config('CLUSTER_NAME')));
                    $cache->delete("slurmdb/" . $dao::api_version . "/account/{$edit_account_name}");
                    $cache->delete("slurmdb/" . $dao::api_version . "/associations?account=" . urlencode($edit_account_name) . "&cluster=" . urlencode(config('CLUSTER_NAME')));
                    $updated = $dao->get_account($edit_account_name);
                    if ($updated !== NULL)
                        $contents .= \view\actions\get_account_view($edit_account_name, $updated,
                            $dao->get_account_root_association($edit_account_name),
                            $dao->get_account_users($edit_account_name));
                    else
                        $contents .= \view\actions\get_accounts_list($dao->get_accounts(), $dao->get_account_parents());
                } else {
                    addError("Something went wrong when updating account " . htmlspecialchars($edit_account_name, ENT_QUOTES, 'UTF-8') . ".");
                    $contents .= \view\actions\get_account_form(TRUE, $edit_account_arr, $edit_root_assoc,
                        $valid_accounts, $valid_qos);
                }
                break;
            }

            // Delete account
            if ($do === 'delete') {

                if ( ! \auth\current_user_is_admin()) {
                    http_response_code(403);
                    addError("Only administrators are allowed to delete accounts.");
                    break;
                }
                if ( ! \client\utils\jwt\JwtAuthentication::is_supported()) {
                    http_response_code(503);
                    addError("Deleting accounts requires JWT authentication. Please enable it in the configuration.");
                    break;
                }
                if ( ! isset($_GET['account_name']) || ! \utils\is_valid_account_name($_GET['account_name'])) {
                    http_response_code(400);
                    addError("No valid account name provided.");
                    break;
                }
                $del_account_name = $_GET['account_name'];

                if ($_SERVER['REQUEST_METHOD'] !== 'POST') {
                    // GET: show confirmation form
                    $title    = "Delete account " . htmlspecialchars($del_account_name, ENT_QUOTES, 'UTF-8');
                    $contents .= \view\actions\get_delete_account_confirm($del_account_name);
                    break;
                }

                if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'delete account' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    break;
                }

                if ($dao->delete_account($del_account_name)) {
                    addSuccess("Account " . htmlspecialchars($del_account_name, ENT_QUOTES, 'UTF-8') . " deleted.");
                    log_msg("Admin '{$_SESSION['USER']}' deleted Slurm account '$del_account_name'",
                        LOG_INFO, LOG_MODE_PHP | LOG_MODE_SYSLOG);
                    $cache = \cache\CacheWrapper::getInstance();
                    $cache->delete("slurmdb/" . $dao::api_version . "/accounts");
                    $cache->delete("slurmdb/" . $dao::api_version . "/associations?cluster=" . urlencode(config('CLUSTER_NAME')));
                    $cache->delete("slurmdb/" . $dao::api_version . "/account/{$del_account_name}");
                    $cache->delete("slurmdb/" . $dao::api_version . "/associations?account=" . urlencode($del_account_name) . "&cluster=" . urlencode(config('CLUSTER_NAME')));
                    $contents .= \view\actions\get_accounts_list($dao->get_accounts(), $dao->get_account_parents());
                } else {
                    addError("Something went wrong when deleting account " . htmlspecialchars($del_account_name, ENT_QUOTES, 'UTF-8') . ".");
                    $contents .= \view\actions\get_delete_account_confirm($del_account_name);
                }
                break;
            }

            // View / list
            if ( ! isset($_GET['account_name']) || empty($_GET['account_name'])) {
                $contents .= \view\actions\get_accounts_list($dao->get_accounts(), $dao->get_account_parents());
            } else {
                $account_name = $_GET['account_name'];
                if ( ! \utils\is_valid_account_name($account_name)) {
                    http_response_code(400);
                    addError("Invalid account name.");
                    break;
                }
                $account_data = $dao->get_account($account_name);
                if ($account_data === NULL) {
                    http_response_code(404);
                    addError("Account " . htmlspecialchars($account_name, ENT_QUOTES, 'UTF-8') . " not found.");
                    break;
                }
                $title    = 'Account ' . htmlspecialchars($account_name, ENT_QUOTES, 'UTF-8');
                $contents .= \view\actions\get_account_view($account_name, $account_data,
                    $dao->get_account_root_association($account_name),
                    $dao->get_account_users($account_name));
            }
            break;

        case 'cancel-job':
            $title = "Cancel job";

            if( ! \client\utils\jwt\JwtAuthentication::is_supported() ){
                http_response_code(503); // Service unavailable
                addError("Cancelling jobs is currently not supported by the configuration.<br>" .
                           "If you are an administrator: You have to enable JWT authentication in order to use this feature.");
                break;
            }

            // Check if job_id parameter exists.
            if(! isset($_GET['job_id']) || !ctype_digit($_GET['job_id'])){
                http_response_code(400); // Bad request
                addError("No job id provided or job id is not a valid number.");
                break;
            }

            $job_id = (int)$_GET['job_id'];

            // Check for sufficient privileges
            $job_data = $dao->get_job($job_id);

            if($job_data === NULL){
                addError("Job " . $job_id . " not in active queue any more.");
                break;
            }

            if( ! \auth\current_user_is_admin() && $job_data['user_name'] !== $_SESSION['USER'] ){
                http_response_code(403); // Forbidden
                addError(
                    "The job belongs to user " . htmlspecialchars($job_data['user_name'], ENT_QUOTES, 'UTF-8') . " but current user is "
                    . htmlspecialchars($_SESSION['USER'], ENT_QUOTES, 'UTF-8') . ". Since you are not an administrator, you can only delete your own jobs."
                );
                break;
            }

            if(! isset($_GET['do']) || $_GET['do'] !== "cancel") {
                $templateBuilder = new TemplateLoader("modal_job_cancelling.html");
                $templateBuilder->setParam("JOBID", htmlspecialchars($job_id, ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("CSRF_TOKEN", \auth\get_csrf_token());
                $contents .= $templateBuilder->build();
                break;
            }
            else {
                if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'cancel-job' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                    break;
                }
                if( $dao->cancel_job($job_id) ) {
                    addSuccess("Job " . $job_id . " cancelled.");
                    log_msg("User '{$_SESSION['USER']}' cancelled job $job_id",
                        LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                }
                else {
                    addError("Something went wrong when cancelling job " . $job_id);
                }
                $cache = \cache\CacheWrapper::getInstance();
                $cache->delete("slurm/" . $dao::api_version . "/jobs"); // Delete cached entry because we KNOW that it has changed.
                $cache->delete("slurm/" . $dao::api_version . "/job/" . $job_id); // Delete cached entry because we KNOW that it has changed.
                $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), FALSE, $csp_nonce);
            }
            break;

        case 'hold-job':
        case 'release-job':
            $hold = $action === 'hold-job';
            $verb = $hold ? 'Hold' : 'Release';
            $title = "$verb job";

            if( ! \client\utils\jwt\JwtAuthentication::is_supported() ){
                http_response_code(503); // Service unavailable
                addError("Holding and releasing jobs is currently not supported by the configuration.<br>" .
                    "If you are an administrator: You have to enable JWT authentication in order to use this feature.");
                break;
            }

            if(! isset($_GET['job_id']) || !ctype_digit($_GET['job_id'])){
                http_response_code(400); // Bad request
                addError("No job id provided or job id is not a valid number.");
                break;
            }

            $job_id = (int)$_GET['job_id'];
            $job_data = $dao->get_job($job_id);

            if($job_data === NULL){
                http_response_code(404); // Not found
                addError("Job " . $job_id . " not in active queue any more.");
                break;
            }

            if( ! \auth\current_user_is_admin() && $job_data['user_name'] !== $_SESSION['USER'] ){
                http_response_code(403); // Forbidden
                addError(
                    "The job belongs to user " . htmlspecialchars($job_data['user_name'], ENT_QUOTES, 'UTF-8') . " but current user is "
                    . htmlspecialchars($_SESSION['USER'], ENT_QUOTES, 'UTF-8') . ". Since you are not an administrator, you can only hold or release your own jobs."
                );
                break;
            }

            // Only pending jobs can be held, and only held jobs can be released.
            if( \view\actions\get_job_hold_action($job_data) !== strtolower($verb) ){
                http_response_code(409); // Conflict
                if( $hold )
                    addError("Job " . $job_id . " cannot be held: only pending jobs that are not held yet can be held.");
                elseif( ($job_data['state_reason'] ?? NULL) === 'JobHeldAdmin' )
                    addError("Job " . $job_id . " was held by an administrator and can only be released by an administrator.");
                else
                    addError("Job " . $job_id . " cannot be released because it is not held.");
                break;
            }

            if(! isset($_GET['do']) || $_GET['do'] !== "perform") {
                $templateBuilder = new TemplateLoader("modal_job_hold.html");
                $templateBuilder->setParam("ACTION", $action);
                $templateBuilder->setParam("VERB", $verb);
                $templateBuilder->setParam("VERB_LOWER", strtolower($verb));
                $templateBuilder->setParam("JOBID", $job_id);
                $templateBuilder->setParam("JOBNAME", htmlspecialchars($job_data['job_name'], ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("EXPLANATION", $hold
                    ? "A held job stays in the queue but will not be started until it is released."
                    : "The job will be scheduled again according to its priority.");
                $templateBuilder->setParam("CSRF_TOKEN", \auth\get_csrf_token());
                $contents .= $templateBuilder->build();
                break;
            }

            if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                http_response_code(403);
                addError("Invalid request (CSRF token mismatch).");
                log_msg("CSRF token mismatch on action '$action' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                break;
            }
            if( $dao->set_job_hold($job_id, $hold) ) {
                addSuccess("Job " . $job_id . ($hold ? " held." : " released."));
                log_msg("User '{$_SESSION['USER']}' " . ($hold ? "held" : "released") . " job $job_id",
                    LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
            else {
                addError("Something went wrong when " . ($hold ? "holding" : "releasing") . " job " . $job_id);
            }
            $cache = \cache\CacheWrapper::getInstance();
            $cache->delete("slurm/" . $dao::api_version . "/jobs"); // Delete cached entry because we KNOW that it has changed.
            $cache->delete("slurm/" . $dao::api_version . "/job/" . $job_id); // Delete cached entry because we KNOW that it has changed.
            $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), FALSE, $csp_nonce);
            break;

        case 'cancel-my-jobs':
            $title = "Cancel all my jobs";

            if( ! \client\utils\jwt\JwtAuthentication::is_supported() ){
                http_response_code(503); // Service unavailable
                addError("Cancelling jobs is currently not supported by the configuration.<br>" .
                    "If you are an administrator: You have to enable JWT authentication in order to use this feature.");
                break;
            }

            $own_jobs = \view\actions\get_own_active_jobs($dao->get_jobs());

            if(! isset($_GET['do']) || $_GET['do'] !== "cancel") {
                if( empty($own_jobs) ){
                    addError("You do not have any active jobs.");
                    $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), FALSE, $csp_nonce);
                    break;
                }
                $job_rows = '';
                $job_id_inputs = '';
                foreach ($own_jobs as $job) {
                    $job_rows .= '<tr><td>' . (int)$job['job_id'] . '</td>'
                        . '<td>' . \utils\get_job_state_view($job) . '</td>'
                        . '<td class="breakable">' . htmlspecialchars($job['job_name'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
                    $job_id_inputs .= '<input type="hidden" name="job_ids[]" value="' . (int)$job['job_id'] . '">';
                }
                $templateBuilder = new TemplateLoader("modal_cancel_my_jobs.html");
                $templateBuilder->setParam("COUNT", count($own_jobs));
                $templateBuilder->setParam("JOB_ROWS", $job_rows);
                $templateBuilder->setParam("JOB_ID_INPUTS", $job_id_inputs);
                $templateBuilder->setParam("CSRF_TOKEN", \auth\get_csrf_token());
                $contents .= $templateBuilder->build();
                break;
            }

            if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                http_response_code(403);
                addError("Invalid request (CSRF token mismatch).");
                log_msg("CSRF token mismatch on action 'cancel-my-jobs' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                break;
            }
            if( !isset($_POST['job_ids']) || !is_array($_POST['job_ids']) ){
                http_response_code(400); // Bad request
                addError("No job ids provided.");
                break;
            }

            // Only cancel jobs that were confirmed in the dialog AND still belong to the user and are active.
            // Jobs submitted after the dialog was shown are not cancelled.
            $confirmed_ids = array_map('intval', array_filter($_POST['job_ids'], fn($id) => is_string($id) && ctype_digit($id)));
            $cancelled = [];
            $failed = [];
            foreach ($own_jobs as $job) {
                if( !in_array((int)$job['job_id'], $confirmed_ids, TRUE) )
                    continue;
                if( $dao->cancel_job($job['job_id']) )
                    $cancelled[] = $job['job_id'];
                else
                    $failed[] = $job['job_id'];
            }

            if( !empty($cancelled) ){
                addSuccess(count($cancelled) . " jobs cancelled: " . implode(', ', $cancelled));
                log_msg("User '{$_SESSION['USER']}' cancelled all own jobs: " . implode(', ', $cancelled),
                    LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
            if( !empty($failed) )
                addError("Something went wrong when cancelling the jobs " . implode(', ', $failed));
            if( empty($cancelled) && empty($failed) )
                addError("None of the confirmed jobs is active any more.");

            $cache = \cache\CacheWrapper::getInstance();
            $cache->delete("slurm/" . $dao::api_version . "/jobs"); // Delete cached entry because we KNOW that it has changed.
            foreach (array_merge($cancelled, $failed) as $job_id)
                $cache->delete("slurm/" . $dao::api_version . "/job/" . $job_id);
            $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), FALSE, $csp_nonce);
            break;

        case 'edit-job':
            $title = "Edit job";

            if( ! \client\utils\jwt\JwtAuthentication::is_supported() ){
                http_response_code(503); // Service unavailable
                addError("Editing jobs is currently not supported by the configuration.<br>" .
                    "If you are an administrator: You have to enable JWT authentication in order to use this feature.");
                break;
            }

            // Check if job_id parameter exists.
            if(! isset($_GET['job_id']) || !ctype_digit($_GET['job_id'])){
                http_response_code(400); // Bad request
                addError("No job id provided or job id is not a valid number.");
                break;
            }

            $job_id = (int)$_GET['job_id'];

            // Check for sufficient privileges
            $job_data = $dao->get_job($job_id);

            if($job_data === NULL){
                http_response_code(404); // Not found
                // 410 Gone would also be a valid choice, but if someone mistyped the ID in the url and chose
                // a larger ID, that ID will likely exist in the future. Since GONE is a permanent error, and we
                // cannot (easily) check whether the ID ever existed (we could, but that would require a query to
                // slurmdb), we instead just send 404 Not found which is safe.
                addError("Job " . $job_id . " not in active queue any more.");
                break;
            }

            if( ! \auth\current_user_is_admin() && $job_data['user_name'] !== $_SESSION['USER'] ){
                http_response_code(403); // Forbidden
                addError(
                    "The job belongs to user " . htmlspecialchars($job_data['user_name'], ENT_QUOTES, 'UTF-8') . " but current user is "
                    . htmlspecialchars($_SESSION['USER'], ENT_QUOTES, 'UTF-8') . ". Since you are not an administrator, you can only modify your own jobs."
                );
                break;
            }

            if(! isset($_GET['do']) || $_GET['do'] != "edit") {
                $templateBuilder = new TemplateLoader("edit_job_form.html");
                $templateBuilder->setParam("JOBID", htmlspecialchars($job_id, ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("CSRF_TOKEN", \auth\get_csrf_token());
                $templateBuilder->setParam("JOB_NAME", htmlspecialchars($job_data['job_name'], ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("USER_NAME", htmlspecialchars($job_data['user_name'], ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("USER_ID", $job_data['user_id']);
                $templateBuilder->setParam("TIME_LIMIT", preg_replace('/:\d{2}$/', '', $job_data['time_limit']));
                $templateBuilder->setParam("NICE_VALUE", isset($job_data['nice']) ? (int)$job_data['nice'] : '');
                $templateBuilder->setParam("COMMENT", htmlspecialchars($job_data['comment'] ?? '', ENT_QUOTES, 'UTF-8'));
                // Admin-only settings - currently not supported
                $templateBuilder->setParam("PRIORITY", $job_data['priority'] ?? '');
                $templateBuilder->setParam("QOS", $job_data['qos'] ?? '');
                $templateBuilder->setParam("PARTITION", $job_data['partition'] ?? '');
                $contents .= $templateBuilder->build();
                break;
            }
            else {
                if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'edit-job' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                    break;
                }

                $new_job_data = array(
                    'job_id' => $job_id,
                );

                // Skip time limit (do not update) if the form field was empty.
                // Other possible values are:
                // - infinite
                // - a value of the form D-HH:MM
                if(isset($_POST['time_limit']) && !empty($_POST['time_limit'])){
                    if($_POST['time_limit'] == 'infinite'){
                        $new_job_data['time_limit'] = array('infinite'=>1);
                    } else {
                        try {
                            // Convert D-HH:MM to minutes (NOT seconds!)
                            $new_job_data['time_limit'] = \utils\slurmTimeLimitFromString($_POST['time_limit']);
                        } catch (InvalidArgumentException $e){
                            throw new \exceptions\ValidationException(
                                $e->getMessage()
                            );
                        }
                    }
                }

                // Skip updating nice value if field is empty. Note that "0" is a valid value.
                if(isset($_POST['nice_value']) && $_POST['nice_value'] !== ''){
                    $new_job_data['nice'] = $_POST['nice_value'];
                }
                // Always update job comment.
                if(isset($_POST['comment'])){
                    $new_job_data['comment'] = $_POST['comment'];
                }

                // Perform the update and then show the job queue
                if( $dao->update_job($new_job_data) ) {
                    addSuccess("Job " . $job_id . " updated.");
                    log_msg("User '{$_SESSION['USER']}' updated job $job_id",
                        LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                }
                else {
                    addError("Something went wrong when updating job " . $job_id);
                }
                $cache = \cache\CacheWrapper::getInstance();
                $cache->delete("slurm/" . $dao::api_version . "/jobs"); // Delete cached entry because we KNOW that it has changed.
                $cache->delete("slurm/" . $dao::api_version . "/job/" . $job_id); // Delete cached entry because we KNOW that it has changed.
                $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), FALSE, $csp_nonce);
            }
            break;

        case 'node-set-state':

            $title = "Set node state";

            if( ! \client\utils\jwt\JwtAuthentication::is_supported() ){
                http_response_code(503); // Service unavailable
                addError("Setting node states is currently not supported by the configuration.<br>" .
                    "If you are an administrator: You have to enable JWT authentication in order to use this feature.");
                break;
            }

            // Check if job_id parameter exists.
            if(! isset($_GET['nodename']) || ! isset($_GET['state'])){
                http_response_code(400); // Bad request
                addError("No node name or no state provided. Bad request.");
                break;
            }

            if( ! \auth\current_user_is_admin() ){
                http_response_code(403); // Forbidden
                addError(
                    "Only admins are allowed to perform this action!"
                );
                break;
            }

            $nodename = $_GET['nodename'];
            $new_state = $_GET['state'];

            $valid_states = ['resume', 'drain'];
            if (!in_array($new_state, $valid_states, true)) {
                http_response_code(400);
                addError("Invalid node state.");
                break;
            }

            if( ! isset($_GET['do']) || $_GET['do'] !== 'perform' ){
                $templateBuilder = new TemplateLoader("modal_node_new_state.html");
                $templateBuilder->setParam("NODE_NAME", htmlspecialchars($nodename, ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("STATE", htmlspecialchars($new_state, ENT_QUOTES, 'UTF-8'));
                $templateBuilder->setParam("CSRF_TOKEN", \auth\get_csrf_token());
                $contents .= $templateBuilder->build();
                break;
            }

            if (!isset($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                http_response_code(403);
                addError("Invalid request (CSRF token mismatch).");
                log_msg("CSRF token mismatch on action 'node-set-state' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                break;
            }

            // Perform the update and then show cluster utilization
            if( $dao->set_node_state($nodename, $new_state) ) {
                addSuccess("Node " . htmlspecialchars($nodename, ENT_QUOTES, 'UTF-8') . " set to new state " . htmlspecialchars($new_state, ENT_QUOTES, 'UTF-8') . ".");
                log_msg("Admin '{$_SESSION['USER']}' set node '$nodename' to state '$new_state'",
                    LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
            else {
                addError("Something went wrong when updating node " . htmlspecialchars($nodename, ENT_QUOTES, 'UTF-8'));
            }
            \cache\CacheWrapper::getInstance()->delete("slurm/" . $dao::api_version . "/node/" . $nodename); // Delete cached entry because we KNOW that it has changed.

            $title = 'Cluster usage';
            $contents .= \view\actions\get_all_nodes_usage(
                    $dao,
                    $csp_nonce,
                    isset($_GET['show_users']) && $_GET['show_users'] === '1'
            );
            break;

        case 'reservations':
            // Visible to all users; only Slurm administrators can manage reservations.
            $title = 'Reservations';

            $contents .= \view\actions\get_reservations($dao->get_reservations(), \view\actions\get_manage_reservations_disabled_reason($dao), \view\actions\get_reservation_viewer($dao), $dao->getNodeList(), $dao->get_partition_list());
            break;

        case 'reservation':
            $title = 'Reservation';
            $reservation = \view\actions\get_requested_reservation($dao);
            if( $reservation === NULL )
                break;

            $contents .= \view\actions\get_reservation_details($reservation, \view\actions\get_manage_reservations_disabled_reason($dao), \view\actions\get_reservation_viewer($dao), $dao->getNodeList(), $dao->get_partition_list());
            break;

        case 'add-reservation':
            $title = 'Add reservation';

            if( ! \auth\current_user_is_privileged() ){
                http_response_code(403);
                addError("Only admins are allowed to perform this action!");
                break;
            }
            $disabled_reason = \view\actions\get_manage_reservations_disabled_reason($dao);
            if( $disabled_reason !== NULL ){
                http_response_code(\auth\current_user_is_admin() ? 503 : 403);
                addError(htmlspecialchars($disabled_reason, ENT_QUOTES, 'UTF-8'));
                break;
            }

            $form_values = array();
            if( isset($_GET['do']) && $_GET['do'] === 'create' ){
                if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'add-reservation' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                    break;
                }

                $evaluation = \view\actions\get_reservation_form_evaluation();
                $form_values = $evaluation['values'];
                if( $evaluation['reservation'] !== NULL ){
                    if( $dao->create_reservation($evaluation['reservation']) ){
                        addSuccess("Reservation <kbd>" . htmlspecialchars($form_values['name'], ENT_QUOTES, 'UTF-8') . "</kbd> created.");
                        log_msg("Admin '{$_SESSION['USER']}' created reservation '{$form_values['name']}'",
                            LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                        // Delete cached entry because we KNOW that it has changed.
                        \cache\CacheWrapper::getInstance()->delete("slurm/" . $dao::api_version . "/reservations");

                        $title = 'Reservations';
                        $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL, \view\actions\get_reservation_viewer($dao), $dao->getNodeList(), $dao->get_partition_list());
                        break;
                    }
                    addError("Something went wrong when creating the reservation.");
                }
                http_response_code(400);
            }

            // Lists are only used for the form; degrade gracefully if they are unavailable.
            try {
                $users = $dao->get_users_list();
            } catch (\exceptions\RequestFailedException $e) {
                $users = [];
                addError($e->get_html_message());
            }
            try {
                $partitions = $dao->get_partition_list();
            } catch (\exceptions\RequestFailedException $e) {
                $partitions = [];
                addError($e->get_html_message());
            }
            $contents .= \view\actions\get_reservation_form($form_values, $users, $dao->get_account_list(), $partitions);
            break;

        case 'edit-reservation':
            $title = 'Change reservation time';

            if( ! \auth\current_user_is_privileged() ){
                http_response_code(403);
                addError("Only admins are allowed to perform this action!");
                break;
            }
            $disabled_reason = \view\actions\get_manage_reservations_disabled_reason($dao);
            if( $disabled_reason !== NULL ){
                http_response_code(\auth\current_user_is_admin() ? 503 : 403);
                addError(htmlspecialchars($disabled_reason, ENT_QUOTES, 'UTF-8'));
                break;
            }

            $reservation = \view\actions\get_requested_reservation($dao);
            if( $reservation === NULL )
                break;
            $reservation_name = $reservation['name'];

            $form_values = array();
            if( isset($_GET['do']) && $_GET['do'] === 'update' ){
                if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                    http_response_code(403);
                    addError("Invalid request (CSRF token mismatch).");
                    log_msg("CSRF token mismatch on action 'edit-reservation' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                        LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                    break;
                }

                $evaluation = \view\actions\get_edit_reservation_form_evaluation($reservation);
                $form_values = $evaluation['values'];
                if( $evaluation['changes'] !== NULL ){
                    if( $dao->update_reservation($reservation_name, $evaluation['changes']) ){
                        addSuccess("Reservation <kbd>" . htmlspecialchars($reservation_name, ENT_QUOTES, 'UTF-8') . "</kbd> updated.");
                        log_msg("Admin '{$_SESSION['USER']}' changed the time window of reservation '$reservation_name' to " . json_encode($evaluation['changes']),
                            LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                        // Delete cached entry because we KNOW that it has changed.
                        \cache\CacheWrapper::getInstance()->delete("slurm/" . $dao::api_version . "/reservations");

                        $title = 'Reservations';
                        $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL, \view\actions\get_reservation_viewer($dao), $dao->getNodeList(), $dao->get_partition_list());
                        break;
                    }
                    addError("Something went wrong when updating the reservation.");
                }
                http_response_code(400);
            }

            $contents .= \view\actions\get_edit_reservation_form($reservation, $form_values);
            break;

        case 'delete-reservation':
            $title = 'Delete reservation';

            if( ! \auth\current_user_is_privileged() ){
                http_response_code(403);
                addError("Only admins are allowed to perform this action!");
                break;
            }
            $disabled_reason = \view\actions\get_manage_reservations_disabled_reason($dao);
            if( $disabled_reason !== NULL ){
                http_response_code(\auth\current_user_is_admin() ? 503 : 403);
                addError(htmlspecialchars($disabled_reason, ENT_QUOTES, 'UTF-8'));
                break;
            }

            $reservation = \view\actions\get_requested_reservation($dao);
            if( $reservation === NULL )
                break;
            $reservation_name = $reservation['name'];

            if( ! isset($_GET['do']) || $_GET['do'] !== 'delete' ){
                $contents .= \view\actions\get_delete_reservation_modal($reservation);
                break;
            }

            if (!isset($_POST['csrf_token']) || !is_string($_POST['csrf_token']) || !\auth\validate_csrf_token($_POST['csrf_token'])) {
                http_response_code(403);
                addError("Invalid request (CSRF token mismatch).");
                log_msg("CSRF token mismatch on action 'delete-reservation' for '{$_SESSION['USER']}' from " . ($_SERVER['REMOTE_ADDR'] ?? 'unknown'),
                    LOG_WARNING, LOG_MODE_PHP|LOG_MODE_SYSLOG);
                break;
            }

            if( $dao->delete_reservation($reservation_name) ){
                addSuccess("Reservation <kbd>" . htmlspecialchars($reservation_name, ENT_QUOTES, 'UTF-8') . "</kbd> deleted.");
                log_msg("Admin '{$_SESSION['USER']}' deleted reservation '$reservation_name'",
                    LOG_INFO, LOG_MODE_PHP|LOG_MODE_SYSLOG);
            }
            else {
                addError("Something went wrong when deleting the reservation.");
            }
            // Delete cached entry because we KNOW that it has changed.
            \cache\CacheWrapper::getInstance()->delete("slurm/" . $dao::api_version . "/reservations");

            $title = 'Reservations';
            $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL, \view\actions\get_reservation_viewer($dao), $dao->getNodeList(), $dao->get_partition_list());
            break;

        default:
            http_response_code(404);
            $title = '404 Not Found';
            $contents .= "404 Not Found.";
    }

    // Show maintenance dates if there are some
    // Used to link the nodes; without them (slurmctld down) the names are shown as text
    try {
        $maintenance_node_names = $dao->getNodeList();
    } catch (\exceptions\RequestFailedException $e) {
        $maintenance_node_names = [];
    }
    $contents = substr_replace($contents, \view\maintenances\get_maintenances($dao->get_maintenances(), $maintenance_node_names), $maintenances_position, 0);
} // endif user_is_logged_in()
?>

<!DOCTYPE html>
<html lang="en">
<head>
    <title><?php print (!empty($title) ? $title . " | " : ""); ?>Slurm Dashboard</title>

    <link rel="stylesheet" href="/lib/bootstrap/css/bootstrap.min.css" integrity="sha384-QWTKZyjpPEjISv5WaRU9OFeRpok6YctnYmDr5pNlyT2bRjXh0JMhjY6hW+ALEwIH" crossorigin="anonymous">
    <script src="/lib/jquery/jquery-3.7.1.min.js" integrity="sha256-/JqT3SQfawRcv/BIHPThkBvs0OEvtFFmqPF/lYI/Cxo=" crossorigin="anonymous"></script>
    <script src="/lib/popper.js/popper.min.js" integrity="sha384-I7E8VVD/ismYTF4hNIPjVp/Zjvgyol6VFvRkX/vR+Vc4jQkC+hVqc2pM8ODewa9r" crossorigin="anonymous"></script>
    <script src="/lib/bootstrap/js/bootstrap.min.js" integrity="sha384-0pUGZvbkm6XF6gxjEnlmuGrJXVbNuzT9qBBavbLwCsOGabYfZo0T0to5eqruptLy" crossorigin="anonymous"></script>
    <script nonce="<?php echo $csp_nonce; ?>">
        document.addEventListener('DOMContentLoaded', () => {
            const tooltipTriggerList = document.querySelectorAll('[data-bs-toggle="tooltip"]');
            const tooltipList = [...tooltipTriggerList].map(el =>
                new bootstrap.Tooltip(el, { container: 'body' })
            );

            // Reason of pending jobs: delegated, as a queue can contain thousands of rows.
            // Opens on click/tap for touch devices; the native title still works on hover.
            new bootstrap.Tooltip(document.body, { selector: '.job-reason', trigger: 'click', container: 'body' });

            // Close tooltip when there is a click outside
            document.addEventListener('click', function(e) {
                [...tooltipTriggerList, ...document.querySelectorAll('.job-reason')].forEach(function(el) {
                    if (!el.contains(e.target)) {
                        bootstrap.Tooltip.getInstance(el)?.hide();
                    }
                });
            });

        });
    </script>

    <link rel="stylesheet" href="/style.css" crossorigin="anonymous">
    <script src="/theme.js"></script>
    <script src="/multiselect.js"></script>
    <script src="/table-header.js"></script>
    <script src="/user-autocomplete.js"></script>
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="theme-color" content="#2457A6">
</head>
<body>

<?php if(isset($_SESSION['USER'])):
    $nav_items = ['usage' => 'Cluster Usage', 'jobs' => 'Queue', 'job_history' => 'Job history'];
    if( \auth\current_user_is_privileged() )
        $nav_items['users'] = 'Users';
    $nav_items['partitions'] = 'Partitions';
    $nav_items['accounts'] = 'Accounts';
    $nav_items['reservations'] = 'Reservations';

    // Pages without an own menu entry highlight the entry they belong to.
    // $action is not a string for requests like ?action[]=x.
    $current_action = is_string($action ?? NULL) ? $action : '';
    $nav_active = [
        'job' => 'jobs', 'cancel-job' => 'jobs', 'edit-job' => 'jobs', 'hold-job' => 'jobs',
        'release-job' => 'jobs', 'cancel-my-jobs' => 'jobs', 'node-set-state' => 'usage', 'nodes' => 'usage',
        'add-reservation' => 'reservations', 'edit-reservation' => 'reservations',
        'delete-reservation' => 'reservations', 'reservation' => 'reservations'
    ][$current_action] ?? $current_action;
    $user_e = htmlspecialchars($_SESSION['USER'], ENT_QUOTES, 'UTF-8');
?>
    <nav class="navbar navbar-expand-lg sticky-top">
        <div class="container-fluid">
            <a class="navbar-brand" href="?action=usage"><?php print htmlspecialchars(dashboard_brand_name(), ENT_QUOTES, 'UTF-8'); ?></a>
            <button class="navbar-toggler" type="button" data-bs-toggle="collapse" data-bs-target="#navbarNavDropdown" aria-controls="navbarNavDropdown" aria-expanded="false" aria-label="Toggle navigation">
                <span class="navbar-toggler-icon"></span>
            </button>
            <div class="collapse navbar-collapse" id="navbarNavDropdown">
                <ul class="navbar-nav me-auto mb-2 mb-lg-0">
<?php foreach($nav_items as $nav_action => $nav_label): ?>
                    <li class="nav-item">
                        <a class="nav-link<?php print $nav_action === $nav_active ? ' active" aria-current="page' : ''; ?>" href="?action=<?php print $nav_action; ?>"><?php print $nav_label; ?></a>
                    </li>
<?php endforeach; ?>
                </ul>
                <div class="d-flex align-items-center gap-2">
                    <span class="navbar-user">Logged in as <a href="?action=users&user_name=<?php print $user_e; ?>"><?php print $user_e; ?></a></span>
                    <button type="button" class="btn btn-sm btn-outline-secondary" id="themeToggle" title="Switch between light and dark theme" aria-label="Switch between light and dark theme"><svg width="14" height="14" viewBox="0 0 16 16" aria-hidden="true"><circle cx="8" cy="8" r="7" fill="none" stroke="currentColor" stroke-width="2"/><path d="M8 1a7 7 0 0 1 0 14z" fill="currentColor"/></svg></button>
                    <a href="?action=logout" class="btn btn-sm btn-outline-secondary">Logout</a>
                </div>
            </div>
        </div>
    </nav>
<?php endif; ?>

<?php $is_login_page = !isset($_SESSION['USER']) && ($_GET['action'] ?? '') !== 'about'; ?>
<main id="content" class="container-fluid<?php print $is_login_page ? ' login-page' : ''; ?>">
<?php if(!empty($errormsg)): ?>
    <div class="alert alert-danger" role="alert">
        <strong>Error:</strong>
        <ul>
            <?php print $errormsg; ?>
        </ul>
    </div>
<?php endif; ?>
<?php if(!empty($successmsg)): ?>
    <div class="alert alert-success" role="alert">
        <strong>Success:</strong>
        <ul>
            <?php print $successmsg; ?>
        </ul>
    </div>
<?php endif; ?>

<?php if(!$is_login_page): ?>
    <h1><?php print (!empty($title) ? $title : "Slurm Dashboard"); ?></h1>
<?php endif; ?>

    <?php
    print $contents;
    ?>
</main>

    <footer>
        &copy; 2024-2026 by <a href="https://suess.dev/" target="_blank">Nikolaus Süß</a>, University of Vienna<br>
        Source code available on <a href="https://github.com/nikolaussuess/slurm-dashboard" target="_blank">GitHub</a>.
    </footer>

</body>
</html>

