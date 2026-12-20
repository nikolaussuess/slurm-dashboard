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

require_once __DIR__ . '/../view/job_actions_dropdown.tpl.php';
require_once __DIR__ . '/../view/login.tpl.php';
require_once __DIR__ . '/../view/maintenances.tpl.php';
require_once __DIR__ . '/../view/usage.tpl.php';
require_once __DIR__ . '/../view/job.tpl.php';
require_once __DIR__ . '/../view/slurm-queue.tpl.php';
require_once __DIR__ . '/../view/job_history.tpl.php';
require_once __DIR__ . '/../view/users.tpl.php';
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
                    $job_sections['Job queue information'] = \view\actions\get_slurm_jobinfo($query, $dependency_resolver->renderDependencyListHTML($job_id_view) ?? '');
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
                    $job_sections['Slurmdb information'] = \view\actions\get_slurmdb_jobinfo($query);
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

            $contents .= \view\actions\get_slurm_queue($jobs, $exclude_p_low, $csp_nonce);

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
            // Node list is only used for the filter dropdown; degrade gracefully if slurmctld is down.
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

            $contents .= \view\actions\get_filtered_jobs_from_slurmdb($jobs, $filter);

            break;

        case 'users':
            $title = "List of users";

            // Normal users should currently be allowed to view their own "profile" page, only.
            // Otherwise, they should get a 403.
            // Admins, however, should see any content.

            // Show user table if no specific user was requested
            if( ! isset( $_GET['user_name'] ) || empty($_GET['user_name']) ){
                // Check if user is administrator, otherwise show 403.
                if( ! \auth\current_user_is_privileged() ){
                    http_response_code(403);
                    $contents .= "403 Forbidden.<br>";
                    $contents .= "Only admins are allowed to list all users.";
                    break;
                }
                // User is administrator and therefore allowed to visit this page.

                $users = $dao->get_users();
                $contents .= \view\actions\get_users($users);
            }
            else {
                $user_name = $_GET['user_name'];
                if(!\utils\is_valid_username($user_name)){
                    http_response_code(400);
                    addError("Invalid user name.");
                    break;
                }
                // Check if user is administrator -> show
                // If user requests his own page  ->
                // --> otherwise show 403.
                if( ! \auth\current_user_is_privileged() && $user_name !== $_SESSION['USER']){
                    http_response_code(403);
                    $contents .= "403 Forbidden.<br>";
                    $contents .= "Only admins are allowed to list all users or other user's profiles.";
                    break;
                }
                // User is administrator and therefore allowed to visit this page.
                // OR User requested his own profile.

                $user_slurm = $dao->get_user($user_name, TRUE);
                if(empty($user_slurm['users'])){
                    http_response_code(404); // Not found
                    addError("User " . htmlspecialchars($_GET['user_name'], ENT_QUOTES, 'UTF-8') . " does not exist.");
                    break;
                }
                $user_slurm = $user_slurm['users'][0];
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
                $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), 0, $csp_nonce);
            }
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
                $contents .= \view\actions\get_slurm_queue($dao->get_jobs(), 0, $csp_nonce);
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
            $title = 'Reservations';

            if( ! \auth\current_user_is_privileged() ){
                http_response_code(403);
                $contents .= "403 Forbidden.<br>";
                $contents .= "Only admins are allowed to list reservations.";
                break;
            }

            $contents .= \view\actions\get_reservations($dao->get_reservations(), \view\actions\get_manage_reservations_disabled_reason($dao));
            break;

        case 'reservation':
            $title = 'Reservation';

            if( ! \auth\current_user_is_privileged() ){
                http_response_code(403);
                $contents .= "403 Forbidden.<br>";
                $contents .= "Only admins are allowed to view reservations.";
                break;
            }
            $reservation = \view\actions\get_requested_reservation($dao);
            if( $reservation === NULL )
                break;

            $contents .= \view\actions\get_reservation_details($reservation, \view\actions\get_manage_reservations_disabled_reason($dao));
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
                        $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL);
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
                        $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL);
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
            $contents .= \view\actions\get_reservations($dao->get_reservations(), NULL);
            break;

        default:
            http_response_code(404);
            $title = '404 Not Found';
            $contents .= "404 Not Found.";
    }

    // Show maintenance dates if there are some
    $contents = substr_replace($contents, \view\maintenances\get_maintenances($dao->get_maintenances()), $maintenances_position, 0);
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
    <meta name="viewport" content="width=device-width, initial-scale=1" />
    <meta name="theme-color" content="#2457A6">
</head>
<body>

<?php if(isset($_SESSION['USER'])):
    $nav_items = ['usage' => 'Cluster Usage', 'jobs' => 'Queue', 'job_history' => 'Job history'];
    if( \auth\current_user_is_privileged() ) {
        $nav_items['users'] = 'Users';
        $nav_items['reservations'] = 'Reservations';
    }

    // Pages without an own menu entry highlight the entry they belong to.
    // $action is not a string for requests like ?action[]=x.
    $current_action = is_string($action ?? NULL) ? $action : '';
    $nav_active = [
        'job' => 'jobs', 'cancel-job' => 'jobs', 'edit-job' => 'jobs', 'node-set-state' => 'usage',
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

