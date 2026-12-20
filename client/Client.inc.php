<?php

namespace client;

require_once __DIR__ . '/Request.inc.php';
use Error;
use exceptions\ConfigurationError;

interface Client{
    /**
     * Checks whether the client is available.
     * In case of a local unix socket, e.g., it checks whether the socket file exists.
     * @return bool true if the client is available, false otherwise.
     */
    function is_available() : bool;

    /**
     * Get the compute-node names.
     * @return array Array of strings with the compute node names.
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function getNodeList(): array;

    /**
     * Query the jobs.
     * @param array|null $filter Filter settings.
     * @return array Array of jobs following our format specification:
     * <pre>
     * $job = array(
     *       'job_id'     : int
     *       'job_name'   : string
     *       'partition'  : string
     *       'job_state'  : array of strings
     *       'state_reason' : ?string
     *       'state_description' : ?string
     *       'user_name'  : string
     *       'user_id'    : int or numeric string
     *       'nodes'      : string
     *       'node_count' : int or numeric string
     *       'time_limit' : string
     *       'time_start' : string
     *    );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_jobs(?array $filter = NULL) : array;

    /**
     * Query the jobs from slurmdb.
     * @param array|null $filter Filter settings.
     * @return array Array of jobs following our format specification:
     * <pre>
     * $job = array(
     *       'job_id'     : int
     *       'job_name'   : string
     *       'partition'  : string
     *       'account'    : string
     *       'job_state'  : array of strings
     *       'user_name'  : string
     *       'nodes'      : string
     *       'time_limit' : string
     *       'time_start' : string
     *       'time_elapsed' : string
     *    );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmdbd is down or the response is malformed.
     */
    function get_jobs_from_slurmdb(?array $filter = NULL) : array;

    /**
     * Query the account list as a list of strings.
     * @return array List of strings with the account names.
     * @note Silently ignores request fails and errors.
     */
    function get_account_list(): array;

    /**
     * Query the partition list as a list of strings.
     * @return array List of strings with the partition names.
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_partition_list(): array;

    /**
     * Returns the list of Users as an array of strings with the usernames.
     * @return array List of Users as an array of strings with the usernames.
     * @throws \exceptions\RequestFailedException If slurmdbd is down or the response is malformed.
     */
    function get_users_list(): array;

    /**
     * Returns more detailed information about a specific job.
     * @param int|string $id ID of the job to query for.
     * @return ?array NULL if the job was not found, an associative array otherwise:
     * <pre>
     * array(
     * 'job_id'     => $json_job['job_id'],    // Int
     * 'job_name'   => $json_job['name'],      // String
     * 'job_state'  => $json_job['job_state'], // Array of strings
     * 'state_reason' => $json_job['state_reason'] ?? NULL,
     * 'state_description' => $json_job['state_description'] ?? NULL,
     * 'user_name'  => $json_job['user_name'],
     * 'user_id'    => $json_job['user_id'],
     * 'group_name' => $json_job['group_name'],
     * 'group_id'   => $json_job['group_id'],
     * 'account'    => $json_job['account'],
     * 'partition'  => $json_job['partition'],
     * 'priority'   => $json_job['priority']['set'] ? $json_job['priority']['number'] : NULL,
     * 'submit_line'=> $json_job['command'] ?? NULL,
     * 'working_directory' => $json_job['current_working_directory'] ?? NULL,
     * 'comment'    => $json_job['comment'],
     * 'exit_code'  => $this->_read_exit_code($json_job),
     * 'scheduled_nodes' => $json_job['scheduled_nodes'] ?? NULL,
     * 'required_nodes' => $json_job['required_nodes'] ?? NULL,
     * 'excluded_nodes' => $json_job['excluded_nodes'] ?? NULL,
     * 'nodes'      => $this->get_nodes($json_job),
     * 'qos'        => $json_job['qos'],
     * 'container'  => $json_job['container'],
     * 'container_id' => $json_job['container_id'] ?? NULL,
     * 'allocating_node' => $json_job['allocating_node'] ?? NULL,
     * 'flags'      => $json_job['flags'] ?? array(),
     * 'cores_per_socket' => $json_job['cores_per_socket']['set'] ? $json_job['cores_per_socket']['number'] : NULL,
     * 'cpus_per_task' => $json_job['cpus_per_task']['set'] ? $json_job['cpus_per_task']['number'] : NULL,
     * 'deadline'   => $json_job['deadline']['set'] ? $json_job['deadline']['number'] : NULL, // FIXME
     * 'dependency' => $json_job['dependency'] ?? NULL,
     * 'features'   => $json_job['features'] ?? NULL,
     * 'gres'       => $json_job['gres_detail'] ?? NULL,
     * 'cpus'       => $json_job['cpus']['set'] ? $json_job['cpus']['number'] : NULL,
     * 'node_count' => $json_job['node_count']['set'] ? $json_job['node_count']['number'] : NULL,
     * 'tasks'      => $json_job['tasks']['set'] ? $json_job['tasks']['number'] : NULL,
     * 'memory_per_cpu' => $json_job['memory_per_cpu']['set'] ? $json_job['memory_per_cpu']['number'] : NULL,
     * 'memory_per_node' => $json_job['memory_per_node']['set'] ? $json_job['memory_per_node']['number'] : NULL,
     * 'requeue'    => $json_job['requeue'],
     * 'restart_cnt'=> $json_job['restart_cnt'] ?? NULL,
     * 'standard_output' => $json_job['standard_output'] ?? NULL,
     * 'standard_error' => $json_job['standard_error'] ?? NULL,
     * 'submit_time'=> $this->_get_date_from_unix_if_defined($json_job, 'submit_time'),
     * 'time_start' => $this->_get_date_from_unix_if_defined($json_job, 'start_time'),
     * 'time_limit' => $this->_get_timelimit_if_defined($json_job, 'time_limit')
     * );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_job(int|string $id) : ?array;

    /**
     * Returns more detailed information about a specific job from slurmdb.
     * @param int|string $id ID of the job to query for.
     * @return ?array NULL if the job was not found, an associative array otherwise:
     * <pre>
     * array(
     * 'job_id'     => $json_job['job_id'],    // Int
     * 'job_name'   => $json_job['name'],      // String
     * 'job_state'  => $json_job['state']['current'], // Array of strings
     * 'user_name'  => $json_job['user'],
     * 'group_name' => $json_job['group'],
     * 'account'    => $json_job['account'],
     * 'partition'  => $json_job['partition'],
     * 'priority'   => $this->_get_number_if_defined($json_job['priority']),
     * 'submit_line'=> $json_job['submit_line'] ?? NULL,
     * 'working_directory' => $json_job['current_working_directory'] ?? NULL,
     * 'comment'    => $json_job['comment'],
     * 'exit_code'  => $this->_read_exit_code($json_job),
     * 'nodes'      => $json_job['nodes'],
     * 'qos'        => $json_job['qos'],
     * 'container'  => $json_job['container'],
     * 'flags'      => $json_job['flags'] ?? array(),
     * 'gres'       => $json_job['jobs'][0]['used_gres'] ?? NULL,
     * 'tres'       => $json_job['tres'],
     * 'time_submit'=> $this->_get_date_from_unix($json_job['time'], 'submission'),
     * 'time_limit' => $this->_get_timelimit_if_defined($json_job['time'], 'limit'),
     * 'time_elapsed' => $this->_get_elapsed_time($json_job['time']),
     * 'time_start' => $this->_get_date_from_unix($json_job['time'], 'start'),
     * 'time_end'   => $this->_get_date_from_unix($json_job['time'], 'end'),
     * 'time_eligible' => $this->_get_date_from_unix($json_job['time'], 'eligible'),
     * );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmdbd is down or the response is malformed.
     */
    function get_job_from_slurmdb(int|string $id) : ?array;

    /**
     * Queries information about user $user_name from slurmdb.
     * @param string $user_name The user to search for.
     * @param bool $with_deleted Whether deleted users should be queried, too (default FALSE).
     * @return array Infos about the user.
     * @unstable
     */
    function get_user(string $user_name, bool $with_deleted = FALSE) : array;

    /**
     * Lists the accounts of a user on the cluster CLUSTER_NAME together with their ancestor accounts.
     * Used to check whether the user may use a reservation that is restricted to accounts, since Slurm
     * also admits jobs whose account is a sub-account of a listed account.
     * @param string $user_name Name of the user
     * @return array Map of account name => list of this account and all its ancestors (including root);
     *               empty if the user has no associations on this cluster.
     * @throws \exceptions\RequestFailedException If the request fails.
     */
    function get_user_account_lineages(string $user_name) : array;

    /**
     * Get a list of all slurm users from slurmdb.
     * @return array of slurm users.
     * @throws \exceptions\RequestFailedException If slurmdbd is down or the response is malformed.
     * @unstable
     */
    function get_users() : array;

    /**
     * Get information about a compute-node.
     * @param string $nodename Name of the node to query the information about.
     * @return array Associative array of the node infos, of the form:
     * <pre>
     * array(
     * 'node_name'  => $nodename,
     * 'alloc_cpus' => $json["nodes"][0]["alloc_cpus"],
     * 'cpus'       => $json["nodes"][0]["cpus"],
     * 'mem_total'  => $json["nodes"][0]["real_memory"],
     * 'mem_free'   => $json["nodes"][0]["free_mem"]['number'],
     * 'mem_alloc'  => $json["nodes"][0]["alloc_memory"],
     * 'gres'       => $json["nodes"][0]["gres"],
     * 'gres_used'  => $json["nodes"][0]["gres_used"],
     * 'state'      => $json["nodes"][0]["state"],
     * 'architecture' => $json["nodes"][0]["architecture"],
     * 'boards' => $json["nodes"][0]["boards"],
     * 'features' => $json["nodes"][0]["features"],
     * 'active_features' => $json["nodes"][0]["active_features"],
     * 'address' => $json["nodes"][0]["address"],
     * 'hostname' => $json["nodes"][0]["hostname"],
     * 'operating_system' => $json["nodes"][0]["operating_system"],
     * 'owner' => $json["nodes"][0]["owner"],
     * 'tres' => $json["nodes"][0]["tres"],
     * 'tres_used' => $json["nodes"][0]["tres_used"],
     * 'boot_time' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "boot_time"),
     * 'last_busy' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "last_busy"),
     * 'partitions' => (list of partition names, taken from GET /nodes, see [ISSUE 33]; array('?') if unavailable),
     * 'reservation' => $json["nodes"][0]["reservation"] ??'',
     * 'slurm_version' => $json["nodes"][0]["version"] ?? '',
     *  );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmctld is down, the node is unknown, or the response is malformed.
     */
    function get_node_info(string $nodename) : array;

    /**
     * List of maintenance reservations, i.e. reservations with the flag MAINT.
     * @return array Maintenance reservations in the format of get_reservations(); empty if the request fails.
     * @note Silently ignores request fails and errors (they are only logged), since the banner is shown on every page.
     * @unstable
     */
    function get_maintenances() : array;

    /**
     * List of all advanced reservations, ordered by start time.
     * @return array Array of reservations of the form:
     * <pre>
     * array(
     *     'name'       => string,
     *     'node_list'  => string,
     *     'node_count' => ?int,
     *     'core_count' => ?int,
     *     'partition'  => string,
     *     'users'      => string (comma-separated),
     *     'accounts'   => string (comma-separated),
     *     'groups'     => string (comma-separated),
     *     'flags'      => array of strings,
     *     'features'   => string,
     *     'licenses'   => string,
     *     'tres'       => string,
     *     'start_time' => string (Y-m-d H:i:s or '?'),
     *     'end_time'   => string (Y-m-d H:i:s or '?'),
     *     'start_ts'   => ?int (Unix timestamp),
     *     'end_ts'     => ?int (Unix timestamp),
     * );
     * </pre>
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_reservations() : array;

    /**
     * Checks whether the REST API version of this client can create, modify and delete reservations.
     * @return bool TRUE if create_reservation(), update_reservation() and delete_reservation() are supported, FALSE otherwise.
     */
    function supports_reservation_management() : bool;

    /**
     * Create a new advanced reservation.
     * @param array $reservation Reservation data of the form:
     * <pre>
     * array(
     *     'name'       => string (must not exist yet, since slurmrestd would modify the existing reservation),
     *     'start_time' => int (Unix timestamp),
     *     'end_time'   => ?int (Unix timestamp; either end_time or duration is required),
     *     'duration'   => ?array (slurmrestd number object in minutes, see \utils\slurmTimeLimitFromString()),
     *     'node_list'  => ?string (either node_list or node_count is required),
     *     'node_count' => ?int,
     *     'partition'  => ?string,
     *     'users'      => array of strings (users or accounts must not be empty),
     *     'accounts'   => array of strings,
     *     'flags'      => array of strings,
     *     'comment'    => ?string,
     * );
     * </pre>
     * @return bool TRUE if the reservation was created, FALSE otherwise.
     * @throws \exceptions\ValidationException If the reservation data is invalid.
     * @throws \exceptions\UnsupportedOperationException If the API version does not support it (see supports_reservation_management()).
     * @throws \exceptions\RequestFailedException If the request fails.
     */
    function create_reservation(array $reservation) : bool;

    /**
     * Change the time window of an existing reservation, e.g. to extend it. All other settings stay unchanged.
     * @param string $name Name of the reservation.
     * @param array $changes At most one of the keys
     *     'end_time' (int, Unix timestamp) or
     *     'duration' (slurmrestd number object in minutes, see \utils\slurmTimeLimitFromString()),
     *     and optionally 'start_time' (int, Unix timestamp; only possible before the reservation starts).
     *     If only the start time is given, Slurm keeps the duration and moves the end.
     * @return bool TRUE if the reservation was updated, FALSE otherwise (e.g. if it does not exist).
     * @throws \exceptions\ValidationException If the changes are invalid.
     * @throws \exceptions\UnsupportedOperationException If the API version does not support it (see supports_reservation_management()).
     * @throws \exceptions\RequestFailedException If the request fails.
     */
    function update_reservation(string $name, array $changes) : bool;

    /**
     * Delete a reservation.
     * @param string $name Name of the reservation.
     * @return bool TRUE if the reservation was deleted, FALSE otherwise (errors are shown via addError()).
     * @throws \exceptions\UnsupportedOperationException If the API version does not support it (see supports_reservation_management()).
     * @throws \exceptions\RequestFailedException If the request fails.
     */
    function delete_reservation(string $name) : bool;

    /**
     * Get fairshare information, optionally filtered to a specific user.
     * @param string|null $user_name Username to filter for, or NULL for all users.
     * @return array Array of fairshare entries.
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_fairshare(?string $user_name) : array;

    /**
     * Cancel a job.
     * @param string|int $job_id ID of the job to cancel.
     * @return bool TRUE if cancellation succeeded, FALSE otherwise.
     */
    function cancel_job(string|int $job_id) : bool;

    /**
     * Update job properties (e.g. time limit, nice value, comment).
     * @param array $job_data Job data array including job_id and fields to update.
     * @return bool TRUE if the update succeeded, FALSE otherwise.
     * @throws \exceptions\ValidationException If the provided job data is invalid.
     */
    function update_job(array $job_data) : bool;

    /**
     * Set the state of a compute node.
     * @param string $nodename Name of the node.
     * @param string $new_state New state to set.
     * @return bool TRUE if the state change succeeded, FALSE otherwise.
     * @throws \exceptions\RequestFailedException If the node is unknown or slurmctld is down.
     */
    function set_node_state(string $nodename, string $new_state) : bool;

    /**
     * Returns a summary of all currently running jobs.
     * Used to build the per-node, per-user resource breakdown on the cluster usage page.
     * @return array Array of running jobs, each with keys:
     *   user_name (string), nodes_str (string), cpus_per_node (int),
     *   mem_per_node (int, MiB), gpus_per_node (int)
     * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
     */
    function get_running_jobs_summary(): array;
}

class ClientFactory {
    public static function newClient($version = NULL) : Client {
        if( $version === NULL )
            $version = config('REST_API_VERSION');

        if( dashboard_is_unconfigured() ){
            // We catch this here, because otherwise people accessing the dashboard via the IP
            // address might result in a lot of "UNAUTHORIZED" log messages if the environment
            // variables are only set for specific virtual hosts.
            throw new ConfigurationError(
                "Dashboard not configured (at this address).",
                "Some required environment variables are missing.",
                "Dashboard not configured (at this server address). UNAUTHORIZED ACCESS",
                403
            );
        }

        if( $version == 'auto' ){
            $response = RequestFactory::newRequest()->request_json2("openapi/v3", 0);
            if(! isset($response['info']['x-slurm']['data_parsers']) ){
                throw new ConfigurationError(
                    "Could not autodetect supported SLURM REST API versions",
                    '$response["info"]["x-slurm"]["data_parsers"] is not set',
                    "Could not autodetect supported SLURM REST API versions. This is likely, because your SLURM version does not support it, yet.
                    <ul>
                        <li>If you are an admin, please set the parameter <kbd>REST_API_VERSION</kbd> in config.inc.php.</li>
                        <li>If you are a user and the error persists, please contact " . config('ADMIN_EMAIL') . "</li>
                    </ul>",
                );
            }
            $parsers = array_column($response['info']['x-slurm']['data_parsers'], 'plugin');
            rsort($parsers, SORT_NATURAL | SORT_FLAG_CASE);

        }

        if( ! isset($parsers) )
            $parsers = [$version];

        // Use the first matching version.
        foreach ($parsers as $version){
            $classname = strtoupper(str_replace('.', '', $version)) . "Client";
            if(file_exists(__DIR__ . "/{$classname}.inc.php")){
                log_msg("Detected the following data parsers: " . implode(', ', $parsers) . ", selecting $version" . (config('REST_API_VERSION') === 'auto' ? '' : ' (statically configured)'));
                require_once __DIR__ . "/{$classname}.inc.php";
                $classname = '\\client\\' . $classname;
                return new $classname();
            }
        }
        throw new Error("API version currently unsupported. No client found.");
    }

}
