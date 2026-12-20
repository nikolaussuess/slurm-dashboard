<?php

namespace client;

require_once __DIR__ . '/../exceptions/RequestFailedException.inc.php';
require_once __DIR__ . '/../client/SlurmErrorCode.inc.php';

use exceptions\RequestFailedException;
use function utils\log_errors_and_warnings_in_slurmrestd_response;

/**
 * Abstract implementation of common functions of versions
 * - v0.0.40
 * - v0.0.43
 *
 * @note This class might be renamed in the future, e.g. to Common_V0040_V0043_AbstractClient.
 */
abstract class AbstractClient implements Client {

    abstract protected function get_nodes(array $job_arr) : string;

    // There is too much difference and a bug in v0.0.40 for /shares
    // so that a general implementation does not really make sense ...
    abstract function get_fairshare(?string $user_name) : array;

    /** @inheritDoc */
    function is_available() : bool {
        return RequestFactory::socket_exists();
    }

    /** @inheritDoc */
    function getNodeList(): array {
        $json = RequestFactory::newRequest()->request_json("nodes", "slurm", static::api_version, 300);
        log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurm/nodes: ');
        if ( ! array_key_exists('nodes', $json) || empty($json['nodes']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve node list.',
                TRUE,
                "Response of GET /nodes does not contain a 'nodes' key or array is empty."
            );
        }
        return array_column($json['nodes'], 'name');
    }

    /** @inheritDoc */
    function get_jobs(?array $filter = NULL): array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.39/jobs
        $json = RequestFactory::newRequest()->request_json("jobs", 'slurm', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurm/jobs: ');
        if ( ! array_key_exists('jobs', $json)) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve job list.',
                TRUE,
                "Response of GET /jobs does not contain a 'jobs'. "
            );
        }
        // When slurmctld is down, slurmrestd returns jobs:[] with errors rather than omitting
        // the key entirely. An empty list without errors is a valid state (no jobs running).
        if ( empty($json['jobs']) && ! empty($json['errors']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve job list.',
                FALSE,
                "Response of GET /jobs returned empty jobs with errors."
            );
        }

        // Exclude partition p_low if parameter exclude_p_low=1
        if($filter != NULL){
            if(isset($filter['exclude_p_low']) && $filter['exclude_p_low'] == 1){
                $jobs_array = $this->_feature_exclude_p_low($json['jobs']);
                $json['jobs'] = $jobs_array;
            }
        }

        $jobs = [];
        foreach ($json['jobs'] as $json_job){

            $job = array(
                'job_id'     => $json_job['job_id'],    // Int
                'job_name'   => $json_job['name'],      // String
                'partition'  => $json_job['partition'],
                'job_state'  => $json_job['job_state'], // Array of strings
                'state_reason' => $json_job['state_reason'] ?? NULL,
                'state_description' => $json_job['state_description'] ?? NULL,
                'user_name'  => $json_job['user_name'],
                'user_id'    => $json_job['user_id'],
                'nodes'      => $this->get_nodes($json_job),
                'node_count' => $json_job['node_count']['set'] ? $json_job['node_count']['number'] : NULL,
                'time_limit' => $this->_get_timelimit_if_defined($json_job, 'time_limit'),
                'time_start' => $this->_get_date_from_unix_if_defined($json_job, 'start_time'),
                'priority'   => $this->_get_number_if_defined($json_job['priority'], ''),
            );
            $jobs[] = $job;
        }

        // Order by some parameter
        if($filter != NULL){
            if(isset($filter['orderby']) && in_array($filter['orderby'], array('job_id', 'user_name', 'priority', 'time_start'))){
                $jobs = $this->_slurm_queue_order_by($jobs, $filter['orderby']);
            }
        }

        return $jobs;
    }

    /** @inheritDoc */
    function get_jobs_from_slurmdb(?array $filter = NULL) : array {
        $query_string = '?skip_steps=true';
        if($filter != NULL){
            if(isset($filter['start_time'])){
                $query_string .= '&start_time=uts' . (int)$filter['start_time'];
            }
            if(isset($filter['end_time'])){
                $query_string .= '&end_time=uts' . (int)$filter['end_time'];
            }
            if(isset($filter['users'])){
                // Repeated parameters (users=a&users=b): slurmrestd uses array
                // serialization here despite documenting a "CSV list".
                foreach($filter['users'] as $u){
                    $query_string .= '&users=' . urlencode($u);
                }
            }
            if(isset($filter['account'])){
                foreach($filter['account'] as $a){
                    $query_string .= '&account=' . urlencode($a);
                }
            }
            if(isset($filter['partition'])){
                foreach($filter['partition'] as $p){
                    $query_string .= '&partition=' . urlencode($p);
                }
            }
            if(isset($filter['node'])){
                foreach($filter['node'] as $n){
                    $query_string .= '&node=' . urlencode($n);
                }
            }
            if(isset($filter['job_name'])){
                $query_string .= '&job_name=' . urlencode($filter['job_name']);
            }
            if(isset($filter['constraints'])){
                $query_string .= '&constraints=' . urlencode($filter['constraints']);
            }
            if(isset($filter['state'])){
                /*
                 * Issue 12 specific code
                 * See https://github.com/nikolaussuess/slurm-dashboard/issues/12
                 */
                $broken = ['COMPLETED', 'FAILED', 'TIMEOUT', 'OUT_OF_MEMORY'];
                if(count($filter['state']) === 1 && !in_array($filter['state'][0], $broken, TRUE)){
                    $query_string .= '&state=' . urlencode($filter['state'][0]);
                }
                // ORIGINAL CODE:
                // $query_string .= '&state=' . $filter['state'];
                // END ISSUE 12
            }
        }

        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.40/jobs
        // FALSE: slurmdb/jobs responses can be very large, causing cache store to trigger an OOM fatal error.
        $json = RequestFactory::newRequest()->request_json("jobs" . $query_string, 'slurmdb', static::api_version, FALSE);
        log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurmdb/jobs with query ' . htmlspecialchars($query_string, ENT_QUOTES, 'UTF-8'));
        if ( ! array_key_exists('jobs', $json) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve job list from slurmdbd.',
                TRUE,
                "Response of GET /slurmdb/jobs does not contain a 'jobs' key. "
            );
        }

        /*
         * Issue 12 specific code
         * See https://github.com/nikolaussuess/slurm-dashboard/issues/12
         * RUNNING works on server side; COMPLETED/FAILED/TIMEOUT/OUT_OF_MEMORY do not.
         * Multiple selected states are also always post-filtered here.
         */
        if(isset($filter['state'])){
            $broken = ['COMPLETED', 'FAILED', 'TIMEOUT', 'OUT_OF_MEMORY'];
            if(count($filter['state']) > 1 || in_array($filter['state'][0], $broken, TRUE)){
                $json['jobs'] = $this->_issue12_bugfix_post_request_filtering($json['jobs'], $filter['state']);
            }
        }
        // END Issue 12



        $jobs = [];
        foreach ($json['jobs'] as $json_job){

            $job = array(
                'job_id'     => $json_job['job_id'],    // Int
                'job_name'   => $json_job['name'],      // String
                'job_state'  => $json_job['state']['current'], // Array of strings
                'user_name'  => $json_job['user'],
                'account'    => $json_job['account'],
                'partition'  => $json_job['partition'],
                'time_limit' => $this->_get_timelimit_if_defined($json_job['time'], 'limit', 'infinite'),
                'time_start' => $this->_get_date_from_unix($json_job['time'], 'start'),
                'time_elapsed' => $this->_get_elapsed_time($json_job['time']),
                'nodes'      => $json_job['nodes']
            );
            $jobs[] = $job;
        }

        return array_reverse($jobs); // newest entry first
    }

    /** @inheritDoc */
    function get_account_list(): array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.40/accounts
        $json = RequestFactory::newRequest()->request_json("accounts", 'slurmdb', static::api_version, 900);
        // Accounts are not technically required by Slurm, so we silently ignore this possible error.
        if (!array_key_exists('accounts', $json) || empty($json['accounts'])) {
            log_msg("GET /accounts: 'accounts' key missing or empty (slurmdbd may be down). " . $this->_response_debug_info($json));
            return [];
        }
        else {
            log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurmdb/accounts: ');
        }
        return array_column($json['accounts'], 'name');
    }

    /** @inheritDoc */
    function get_partitions(): array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.43/partitions?flags=ALL
        // flags=ALL: Without it, hidden partitions are only returned to users that may use them. The response
        // is cached for all users, so it would then depend on the user that happened to fill the cache.
        $json = RequestFactory::newRequest()->request_json("partitions?flags=ALL", 'slurm', static::api_version, 60);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurm/partitions: ");
        if ( ! array_key_exists('partitions', $json) || (empty($json['partitions']) && ! empty($json['errors'])) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve partitions.",
                TRUE,
                "Response of GET /slurm/partitions does not contain a 'partitions' key or is empty with errors. "
            );
        }

        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.43/nodes
        $nodes_json = RequestFactory::newRequest()->request_json("nodes", 'slurm', static::api_version, 60);
        log_errors_and_warnings_in_slurmrestd_response($nodes_json, "GET /slurm/nodes: ");
        if ( ! array_key_exists('nodes', $nodes_json) ) {
            $this->_throw_RequestFailedException_on_error(
                $nodes_json,
                "Could not retrieve the node states.",
                TRUE,
                "Response of GET /slurm/nodes does not contain a 'nodes' key. "
            );
        }

        // Number object {set, infinite, number} -> int, NULL if not set or infinite
        $number = fn(?array $n): ?int => ($n['set'] ?? FALSE) && !($n['infinite'] ?? FALSE) ? (int)$n['number'] : NULL;
        // Comma-separated list -> string[], [] if empty
        $list = fn(?string $s): array => $s === NULL || $s === '' ? [] : explode(',', $s);

        $partitions = [];
        foreach ($json['partitions'] as $json_partition) {
            $oversubscribe = $json_partition['maximums']['oversubscribe'] ?? [];
            $partitions[] = array(
                'name'                 => $json_partition['name'],
                'state'                => $json_partition['partition']['state'] ?? [],
                'nodes'                => $json_partition['nodes']['configured'] ?? '',
                'node_count'           => (int)($json_partition['nodes']['total'] ?? 0),
                'cpus'                 => (int)($json_partition['cpus']['total'] ?? 0),
                'tres'                 => $json_partition['tres']['configured'] ?? '',
                'allowed_accounts'     => $list($json_partition['accounts']['allowed'] ?? NULL),
                'denied_accounts'      => $list($json_partition['accounts']['deny'] ?? NULL),
                'allowed_groups'       => $list($json_partition['groups']['allowed'] ?? NULL),
                'allowed_qos'          => $list($json_partition['qos']['allowed'] ?? NULL),
                'denied_qos'           => $list($json_partition['qos']['deny'] ?? NULL),
                'qos'                  => ($json_partition['qos']['assigned'] ?? '') !== '' ? $json_partition['qos']['assigned'] : NULL,
                'alternate'            => ($json_partition['alternate'] ?? '') !== '' ? $json_partition['alternate'] : NULL,
                'default_time'         => $number($json_partition['defaults']['time'] ?? NULL),
                'max_time'             => $number($json_partition['maximums']['time'] ?? NULL),
                'over_time_limit'      => $number($json_partition['maximums']['over_time_limit'] ?? NULL),
                'grace_time'           => (int)($json_partition['grace_time'] ?? 0),
                'min_nodes'            => (int)($json_partition['minimums']['nodes'] ?? 0),
                'max_nodes'            => $number($json_partition['maximums']['nodes'] ?? NULL),
                'max_cpus_per_node'    => $number($json_partition['maximums']['cpus_per_node'] ?? NULL),
                // 'memory_per_cpu' is an internal encoding of both values, so the partition_* fields are used.
                // 0 means not set (scontrol: UNLIMITED), i.e. the global value from slurm.conf applies.
                'default_mem_per_cpu'  => $number($json_partition['defaults']['partition_memory_per_cpu'] ?? NULL) ?: NULL,
                'default_mem_per_node' => $number($json_partition['defaults']['partition_memory_per_node'] ?? NULL) ?: NULL,
                'max_mem_per_cpu'      => $number($json_partition['maximums']['partition_memory_per_cpu'] ?? NULL) ?: NULL,
                'max_mem_per_node'     => $number($json_partition['maximums']['partition_memory_per_node'] ?? NULL) ?: NULL,
                // Same notation as scontrol. Verified for v0.0.40 and v0.0.43: FORCE sets the flag 'force',
                // EXCLUSIVE sets jobs to 0, NO sets jobs to 1.
                'oversubscribe'        => in_array('force', $oversubscribe['flags'] ?? [], TRUE)
                    ? 'FORCE:' . (int)($oversubscribe['jobs'] ?? 0)
                    : match ((int)($oversubscribe['jobs'] ?? 1)) {
                        0       => 'EXCLUSIVE',
                        1       => 'NO',
                        default => 'YES:' . (int)$oversubscribe['jobs'],
                    },
                'priority_tier'        => (int)($json_partition['priority']['tier'] ?? 0),
                'priority_job_factor'  => (int)($json_partition['priority']['job_factor'] ?? 0),
                'node_states'          => array_values(array_map(
                    fn($n) => array(
                        'name'   => $n['name'],
                        'state'  => $n['state'] ?? [],
                        'reason' => ($n['reason'] ?? '') !== '' ? $n['reason'] : NULL,
                    ),
                    array_filter($nodes_json['nodes'], fn($n) => in_array($json_partition['name'], $n['partitions'] ?? [], TRUE))
                )),
            );
        }
        return $partitions;
    }

    /** @inheritDoc */
    function get_partition(string $partition_name): ?array {
        foreach ($this->get_partitions() as $partition) {
            if ($partition['name'] === $partition_name)
                return $partition;
        }
        return NULL;
    }

    /** @inheritDoc */
    function get_accounts(): array {
        $json = RequestFactory::newRequest()->request_json("accounts", 'slurmdb', static::api_version, 3600);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/accounts: ");

        if( ! array_key_exists("accounts", $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve account list.",
                TRUE,
                "Response of GET /accounts does not contain a 'accounts' key. "
            );
        }

        $accounts = [];
        foreach ($json['accounts'] ?? [] as $json_account) {
            $accounts[] = array(
                'name'         => $json_account['name'],
                'description'  => $json_account['description'] ?? '',
                'organization' => $json_account['organization'] ?? '',
                'coordinators' => array_map(fn($c) => $c['name'] ?? $c['user'] ?? '', $json_account['coordinators'] ?? []),
                'flags'        => $json_account['flags'] ?? [],
            );
        }
        return $accounts;
    }

    /** @inheritDoc */
    function get_account(string $account_name): ?array {
        $json = RequestFactory::newRequest()->request_json("account/{$account_name}", 'slurmdb', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/account/{$account_name}: ");

        if( ! array_key_exists('accounts', $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve account $account_name from slurmdbd: ",
                TRUE,
                "Response of GET /slurmdb/account/{$account_name} does not contain a 'accounts' key."
            );
        }

        $json_account = $json['accounts'][0] ?? NULL;
        if ($json_account === NULL)
            return NULL;

        return array(
            'name'         => $json_account['name'],
            'description'  => $json_account['description'] ?? '',
            'organization' => $json_account['organization'] ?? '',
            'coordinators' => array_map(fn($c) => $c['name'] ?? $c['user'] ?? '', $json_account['coordinators'] ?? []),
            'flags'        => $json_account['flags'] ?? [],
        );
    }

    /** @inheritDoc */
    function get_account_users(string $account_name): array {
        $json  = RequestFactory::newRequest()->request_json(
            "associations?account=" . urlencode($account_name), 'slurmdb', static::api_version
        );
        $users = [];
        foreach ($json['associations'] ?? [] as $assoc) {
            $user = $assoc['user'] ?? '';
            if ($user !== '')
                $users[] = $user;
        }
        sort($users);
        return array_unique($users);
    }

    /** @inheritDoc */
    function get_account_root_association(string $account_name): ?array {
        // No "&user=" filter: slurmrestd treats an empty user filter as "any user" and then omits the
        // account-level association (user=""). So the account-level association is picked in PHP.
        $endpoint = "associations?account=" . urlencode($account_name) . "&cluster=" . urlencode(config('CLUSTER_NAME'));
        $json = RequestFactory::newRequest()->request_json($endpoint, 'slurmdb', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/{$endpoint}: ");

        if( ! array_key_exists('associations', $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve the association of account $account_name from slurmdbd: ",
                TRUE,
                "Response of GET /slurmdb/{$endpoint} does not contain a 'associations' key."
            );
        }

        $json_assoc = NULL;
        foreach ($json['associations'] as $assoc) {
            if (($assoc['user'] ?? '') === '' && ($assoc['partition'] ?? '') === '') {
                $json_assoc = $assoc;
                break;
            }
        }
        if ($json_assoc === NULL)
            return NULL;

        // Number object {set, infinite, number} -> int, NULL if not set or infinite
        $number = fn(?array $n): ?int => ($n['set'] ?? FALSE) && !($n['infinite'] ?? FALSE) ? (int)$n['number'] : NULL;
        // TRES list -> "cpu=8,mem=64G,gres/gpu=2" as shown by sacctmgr, NULL if empty. Memory is given in MiB.
        $tres = fn(?array $list): ?string => empty($list) ? NULL : implode(',', array_map(
            fn($t) => $t['type'] . ($t['name'] !== '' ? '/' . $t['name'] : '') . '='
                . ($t['type'] === 'mem' && $t['count'] % 1024 === 0 ? ($t['count'] / 1024) . 'G' : $t['count'] . ($t['type'] === 'mem' ? 'M' : '')),
            $list
        ));
        // The API names do not match the sacctmgr names: max.jobs.per.* are the Grp* limits (whole account),
        // max.jobs.* the Max* limits (per user/job). Verified with sacctmgr for v0.0.40 and v0.0.43.
        $max = $json_assoc['max'] ?? [];

        return array(
            'parent_account' => ($json_assoc['parent_account'] ?? '') !== '' ? $json_assoc['parent_account'] : NULL,
            'lineage'        => $json_assoc['lineage'] ?? '',
            'comment'        => $json_assoc['comment'] ?? '',
            'flags'          => $json_assoc['flags'] ?? [],
            'shares'         => isset($json_assoc['shares_raw']) ? (int)$json_assoc['shares_raw'] : NULL,
            'priority'       => $number($json_assoc['priority'] ?? NULL),
            'qos'            => $json_assoc['qos'] ?? [],
            'default_qos'    => ($json_assoc['default']['qos'] ?? '') !== '' ? $json_assoc['default']['qos'] : NULL,
            'limits'         => array(
                'grp_jobs'              => $number($max['jobs']['per']['count'] ?? NULL),
                'grp_submit_jobs'       => $number($max['jobs']['per']['submitted'] ?? NULL),
                'grp_jobs_accrue'       => $number($max['jobs']['per']['accruing'] ?? NULL),
                'grp_wall'              => $number($max['per']['account']['wall_clock'] ?? NULL),
                'grp_tres'              => $tres($max['tres']['total'] ?? NULL),
                'grp_tres_mins'         => $tres($max['tres']['group']['minutes'] ?? NULL),
                'grp_tres_run_mins'     => $tres($max['tres']['group']['active'] ?? NULL),
                'max_jobs'              => $number($max['jobs']['active'] ?? NULL),
                'max_submit_jobs'       => $number($max['jobs']['total'] ?? NULL),
                'max_jobs_accrue'       => $number($max['jobs']['accruing'] ?? NULL),
                'max_wall'              => $number($max['jobs']['per']['wall_clock'] ?? NULL),
                'max_tres_per_job'      => $tres($max['tres']['per']['job'] ?? NULL),
                'max_tres_per_node'     => $tres($max['tres']['per']['node'] ?? NULL),
                'max_tres_mins_per_job' => $tres($max['tres']['minutes']['per']['job'] ?? NULL),
            ),
        );
    }

    /** @inheritDoc */
    function get_account_parents(): array {
        // Returns all associations of the cluster (incl. user associations); only the account-level
        // ones (empty user, no partition) carry the hierarchy.
        $json = RequestFactory::newRequest()->request_json(
            "associations?cluster=" . urlencode(config('CLUSTER_NAME')), 'slurmdb', static::api_version, 900
        );
        log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurmdb/associations: ');

        $parents = [];
        foreach ($json['associations'] ?? [] as $assoc) {
            if (($assoc['user'] ?? '') === '' && ($assoc['partition'] ?? '') === '' && isset($assoc['account']))
                $parents[$assoc['account']] = $assoc['parent_account'] ?? '';
        }
        return $parents;
    }

    /** @inheritDoc */
    function save_account(string $name, string $description, string $organization, array $coordinators, ?string $parent_account, ?int $shares, ?string $default_qos, bool $is_new = FALSE): bool {
        $cluster = config('CLUSTER_NAME');

        if ($is_new) {
            // POST /accounts_association/ creates the account object and its root association in one call.
            // Field names in assoc_rec_set differ from v0.0.43_assoc: parent/fairshare/defaultqos (not parent_account/shares_raw/default.qos).
            $clusters_json  = RequestFactory::newRequest()->request_json("clusters", 'slurmdb', static::api_version, 3600);
            $known_clusters = array_column($clusters_json['clusters'] ?? [], 'name');
            if (!empty($known_clusters) && !in_array($cluster, $known_clusters, TRUE)) {
                throw new \exceptions\ConfigurationError(
                    "CLUSTER_NAME '$cluster' does not match any Slurm cluster.",
                    "Known clusters: " . implode(', ', $known_clusters),
                    "Configuration error: <kbd>CLUSTER_NAME</kbd> must match the internal Slurm cluster name exactly. "
                    . "Known clusters: <kbd>" . htmlspecialchars(implode('</kbd>, <kbd>', $known_clusters), ENT_QUOTES, 'UTF-8') . "</kbd>"
                );
            }

            $assoc_condition = ['accounts' => [$name], 'clusters' => [$cluster]];

            // Only include 'association' when there is at least one field to set.
            // json_encode([]) produces a JSON array "[]", not an object "{}"; omitting is safer.
            $assoc_rec = [];
            if ($parent_account !== NULL)
                $assoc_rec['parent']     = $parent_account;
            if ($shares !== NULL)
                $assoc_rec['fairshare']  = $shares;
            if ($default_qos !== NULL)
                $assoc_rec['defaultqos'] = $default_qos;
            if (!empty($assoc_rec))
                $assoc_condition['association'] = $assoc_rec;

            $body = [
                'association_condition' => $assoc_condition,
                'account' => [
                    'description'  => $description,
                    'organization' => $organization,
                ],
            ];
            $json = RequestFactory::newRequest()->request_post_json("accounts_association", 'slurmdb', static::api_version, $body);
            \utils\show_errors($json);
            return empty($json['errors']);
        }

        // Edit path: POST /accounts/ with {"accounts": [...]} — the only format that reliably
        // updates existing accounts. The documented association_condition+account format causes
        // "Unable to resolve path" on this slurmrestd version.
        // Fairshare, defaultqos, and parent_account cannot be changed for existing accounts via REST API.
        $json = RequestFactory::newRequest()->request_post_json("accounts", 'slurmdb', static::api_version, [
            'accounts' => [['name' => $name, 'description' => $description, 'organization' => $organization]],
        ]);
        \utils\show_errors($json);
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function get_partition_list(): array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.43/partitions?flags=ALL
        // flags=ALL: Without it, hidden partitions are only returned to users that may use them. The response
        // is cached for all users, so it would then depend on the user that happened to fill the cache.
        $json = RequestFactory::newRequest()->request_json("partitions?flags=ALL", 'slurm', static::api_version, 900);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurm/partitions: ");
        if ( ! array_key_exists('partitions', $json) || empty($json['partitions']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve partition list.',
                TRUE,
                "Response of GET /slurm/partitions does not contain a 'partitions' key or is empty. "
            );
        }
        return array_column($json['partitions'], 'name');
    }

    /** @inheritDoc */
    function get_users_list(): array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.40/users
        $json = RequestFactory::newRequest()->request_json("users", 'slurmdb', static::api_version, 120);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/users: ");
        if (!array_key_exists('users', $json) || empty($json['users'])) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                'Could not retrieve user list.',
                TRUE,
                "Response of GET /slurmdb/users does not contain a 'users' key or is empty. "
            );
        }
        return array_column($json['users'], 'name');
    }

    /** @inheritDoc */
    function get_qos_list(): array {
        $json = RequestFactory::newRequest()->request_json("qos", 'slurmdb', static::api_version, 3600);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/qos: ");

        if( ! array_key_exists("qos", $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve qos list.",
                TRUE,
                "Response of GET /qos does not contain a 'qos' key. "
            );
        }

        return array_column($json['qos'], 'name');
    }

    /** @inheritDoc */
    function save_user(string $username, string $default_account, array $new_associations = [], array $old_accounts = [], ?string $admin_level = NULL): bool {
        $cluster = config('CLUSTER_NAME');

        // Safety net: this method uses POST /users/ + POST /associations/. On a soft-deleted user
        // this corrupts the slurmdb entry (user stays deleted=1, associations become active again),
        // see create_user(). The edit page already blocks deleted users; this check
        // also protects other callers. Deleted users must be re-added via create_user().
        $check = RequestFactory::newRequest()->request_json(
            "user/" . urlencode($username) . "?with_deleted",
            'slurmdb', static::api_version, FALSE
        );
        if (in_array('DELETED', $check['users'][0]['flags'] ?? [], TRUE)) {
            addError("User " . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . " is deleted and cannot be edited. "
                . "Re-add the user via the <a href=\"?action=users&amp;do=add\">\"Add user\" form</a> instead.");
            return FALSE;
        }

        // Validate that CLUSTER_NAME matches an actual Slurm cluster name.
        // config('CLUSTER_NAME') is used both as display name and as the slurmdb cluster identifier;
        // they must be identical. Response is cached (TTL=3600s) so this adds no per-request overhead.
        $clusters_json  = RequestFactory::newRequest()->request_json("clusters", 'slurmdb', static::api_version, 3600);
        $known_clusters = array_column($clusters_json['clusters'] ?? [], 'name');
        if (!empty($known_clusters) && !in_array($cluster, $known_clusters, TRUE)) {
            throw new \exceptions\ConfigurationError(
                "CLUSTER_NAME '$cluster' does not match any Slurm cluster.",
                "Known clusters: " . implode(', ', $known_clusters),
                "Configuration error: <kbd>CLUSTER_NAME</kbd> must match the internal Slurm cluster name exactly. "
                . "Known clusters: <kbd>" . htmlspecialchars(implode('</kbd>, <kbd>', $known_clusters), ENT_QUOTES, 'UTF-8') . "</kbd>"
            );
        }

        // Slurm refuses to remove an association that still has active (e.g. pending or running) jobs,
        // but only in the last step below, after the other changes have already been saved. So check
        // this before any write: the user is either saved completely or not at all.
        $removed_accounts = array_diff($old_accounts, array_column($new_associations, 'account'));
        if (!empty($removed_accounts)) {
            // No cache: this must reflect the current queue
            $jobs_json = RequestFactory::newRequest()->request_json("jobs", 'slurm', static::api_version, FALSE);
            log_errors_and_warnings_in_slurmrestd_response($jobs_json, 'GET /slurm/jobs: ');
            if (!array_key_exists('jobs', $jobs_json) || (empty($jobs_json['jobs']) && !empty($jobs_json['errors']))) {
                $this->_throw_RequestFailedException_on_error(
                    $jobs_json,
                    'Could not check the active jobs of user ' . $username . '.',
                    TRUE,
                    "Response of GET /slurm/jobs does not contain a 'jobs' key or is empty with errors."
                );
            }

            $active_jobs = [];
            foreach ($jobs_json['jobs'] as $json_job) {
                // A job in one of these states is finished; every other job in the queue is active.
                if ($json_job['user_name'] === $username
                    && in_array($json_job['account'], $removed_accounts, TRUE)
                    && empty(array_intersect((array)$json_job['job_state'],
                        ['BOOT_FAIL', 'CANCELLED', 'COMPLETED', 'DEADLINE', 'FAILED', 'NODE_FAIL', 'OUT_OF_MEMORY', 'PREEMPTED', 'TIMEOUT'])))
                    $active_jobs[$json_job['account']][] = $json_job['job_id'];
            }

            if (!empty($active_jobs)) {
                foreach ($active_jobs as $account => $job_ids) {
                    addError("Account " . htmlspecialchars($account, ENT_QUOTES, 'UTF-8') . " cannot be removed from user "
                        . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . ", because the user has active jobs in it: "
                        . implode(', ', array_map('intval', $job_ids)) . ". Cancel them or wait until they have finished.");
                }
                addError("Nothing was changed.");
                return FALSE;
            }
        }

        $success = TRUE;

        // How the default account is set (all steps are restricted to $cluster):
        //
        // The default account is stored per cluster (is_def on the user's association). We set it ONLY
        // via is_default in POST /associations/, which only affects the given cluster.
        // POST /users/ with default.account is NOT used: it changes the default on EVERY cluster where
        // the user has that account (like `sacctmgr modify user set defaultaccount=` without
        // `where cluster=`), which is not what an edit on this cluster's dashboard should do.
        //
        // Pitfall: if is_default is set on an association that is CREATED in the same request,
        // slurmdb is correct, but slurmctld keeps DefAccount=(null) for the user until it reloads its
        // user list (e.g. when any other user is added). Until then, jobs without --account are
        // rejected ("Invalid account or account/partition combination specified").
        // Setting is_default on an association that ALREADY EXISTS is picked up by slurmctld.
        // Hence two steps: 1) create new associations without default, 2) set is_default.
        // QOS and limits are not managed by the dashboard: new associations get Slurm's defaults,
        // existing associations keep theirs (see step 2). Manage them via sacctmgr.
        if (!empty($new_associations)) {
            // Which associations exist already? Ask slurmdb directly (no cache) instead of relying on
            // $old_accounts, which comes from a (possibly cached) GET in the caller.
            // GET /associations only returns ACTIVE associations.
            $existing_json = RequestFactory::newRequest()->request_json(
                "associations?user=" . urlencode($username) . "&cluster=" . urlencode($cluster),
                'slurmdb', static::api_version, FALSE
            );
            $existing_accounts = [];
            foreach ($existing_json['associations'] ?? [] as $assoc) {
                if (($assoc['user'] ?? '') === $username && ($assoc['partition'] ?? '') === '')
                    $existing_accounts[] = $assoc['account'] ?? '';
            }

            // Step 1: create the missing associations, WITHOUT setting the default.
            $to_create = array_values(array_filter(
                $new_associations, fn($assoc) => !in_array($assoc['account'], $existing_accounts, TRUE)
            ));
            if (!empty($to_create)) {
                $assoc_list = array_map(fn($assoc) => [
                    'account'    => $assoc['account'],
                    'cluster'    => $cluster,
                    'user'       => $username,
                    'is_default' => FALSE,
                ], $to_create);
                $json = RequestFactory::newRequest()->request_post_json("associations", 'slurmdb', static::api_version, ['associations' => $assoc_list]);
                \utils\show_errors($json);
                if (!empty($json['errors']))
                    return FALSE; // Step 2 would create them together with is_default (see pitfall above).
            }

            // Step 2: all associations exist now; mark the default one (and unmark the others).
            //
            // IMPORTANT: never POST a MINIMAL association object (account/cluster/user/is_default) for an
            // EXISTING association: slurmrestd then clears all TRES-based limits of that association
            // (GrpTRES, GrpTRESMins, GrpTRESRunMins, MaxTRES, MaxTRESPerNode, MaxTRESMins), while other
            // limits, QOS and fairshare stay. Instead, read the full association objects (fresh, no cache)
            // and send them back with only is_default changed, and only for associations whose
            // is_default actually changes. A full round-trip keeps all limits.
            $current_json = RequestFactory::newRequest()->request_json(
                "associations?user=" . urlencode($username) . "&cluster=" . urlencode($cluster),
                'slurmdb', static::api_version, FALSE
            );
            $changed = [];
            foreach ($current_json['associations'] ?? [] as $assoc) {
                if (($assoc['user'] ?? '') !== $username || ($assoc['partition'] ?? '') !== '')
                    continue;
                $want_default = ($assoc['account'] ?? '') === $default_account;
                if ((bool)($assoc['is_default'] ?? FALSE) === $want_default)
                    continue;
                $assoc['is_default'] = $want_default;
                $changed[] = $assoc;
            }
            if (!empty($changed)) {
                $json = RequestFactory::newRequest()->request_post_json("associations", 'slurmdb', static::api_version, ['associations' => $changed]);
                \utils\show_errors($json);
                if (!empty($json['errors']))
                    return FALSE; // do not remove associations (possibly the old default) if the default was not moved
            }
        }

        // POST /slurmdb/{ver}/users — only for user properties that are not per cluster (admin level).
        // Deliberately WITHOUT default.account, see above.
        if ($admin_level !== NULL) {
            $user = [
                'name'                => $username,
                'administrator_level' => [$admin_level], // slurmdb expects an array here
            ];
            $json = RequestFactory::newRequest()->request_post_json("users", 'slurmdb', static::api_version, ['users' => [$user]]);
            \utils\show_errors($json);
            if (!empty($json['errors']))
                $success = FALSE;
        }

        // Remove associations no longer in the new set.
        // Each association must be deleted individually; slurmdb has no bulk-replace endpoint.
        foreach ($removed_accounts as $account) {
            // DELETE /slurmdb/{ver}/associations?user=...&account=...&cluster=...
            $endpoint = "associations?user=" . urlencode($username)
                . "&account=" . urlencode($account)
                . "&cluster=" . urlencode($cluster);
            $json = RequestFactory::newRequest()->request_delete($endpoint, 'slurmdb', static::api_version);
            \utils\show_errors($json);
            if (!empty($json['errors']))
                $success = FALSE;
        }

        return $success;
    }

    /** @inheritDoc */
    function get_job(int|string $id) : ?array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.40/job/id
        $json = RequestFactory::newRequest()->request_json("job/".$id, 'slurm', static::api_version);
        if ( ! array_key_exists('jobs', $json) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve job $id.",
                TRUE,
                "Response of GET /job/$id does not contain a 'jobs' key."
            );
        }

        // slurmrestd returns jobs:[] with errors when slurmctld is down, but also when the job
        // is simply not in the queue (ESLURM_INVALID_JOB_ID). _throw_RequestFailedException_on_error
        // returns silently for ESLURM_INVALID_JOB_ID, so the foreach falls through and returns NULL.
        if ( empty($json['jobs']) && ! empty($json['errors']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve job $id.",
                FALSE,
                "Response of GET /job/$id returned empty jobs with errors."
            );
        }

        foreach ($json['jobs'] as $json_job){

            return array(
                'job_id'     => $json_job['job_id'],    // Int
                'job_name'   => $json_job['name'],      // String
                'job_state'  => $json_job['job_state'], // Array of strings
                'state_reason' => $json_job['state_reason'] ?? NULL,
                'state_description' => $json_job['state_description'] ?? NULL,
                'user_name'  => $json_job['user_name'],
                'user_id'    => $json_job['user_id'],
                'group_name' => $json_job['group_name'],
                'group_id'   => $json_job['group_id'],
                'account'    => $json_job['account'],
                'partition'  => $json_job['partition'],
                'priority'   => $json_job['priority']['set'] ? $json_job['priority']['number'] : NULL,
                'submit_line'=> $json_job['command'] ?? NULL,
                'working_directory' => $json_job['current_working_directory'] ?? NULL,
                'comment'    => $json_job['comment'],
                'exit_code'  => $this->_read_exit_code($json_job),
                'scheduled_nodes' => $json_job['scheduled_nodes'] ?? NULL,
                'required_nodes' => $json_job['required_nodes'] ?? NULL,
                'excluded_nodes' => $json_job['excluded_nodes'] ?? NULL,
                'nodes'      => $this->get_nodes($json_job),
                'qos'        => $json_job['qos'],
                'nice'       => $json_job['nice'] ?? NULL,
                'container'  => $json_job['container'],
                'container_id' => $json_job['container_id'] ?? NULL,
                'allocating_node' => $json_job['allocating_node'] ?? NULL,
                'flags'      => $json_job['flags'] ?? array(),
                'cores_per_socket' => $json_job['cores_per_socket']['set'] ? $json_job['cores_per_socket']['number'] : NULL,
                'cpus_per_task' => $json_job['cpus_per_task']['set'] ? $json_job['cpus_per_task']['number'] : NULL,
                'deadline'   => $this->_get_date_from_unix_if_defined( $json_job , 'deadline', NULL) ,
                'dependency' => $json_job['dependency'] ?? NULL,
                'features'   => $json_job['features'] ?? NULL,
                'gres'       => $json_job['gres_detail'] ?? NULL,
                'cpus'       => $json_job['cpus']['set'] ? $json_job['cpus']['number'] : NULL,
                'node_count' => $json_job['node_count']['set'] ? $json_job['node_count']['number'] : NULL,
                'tasks'      => $json_job['tasks']['set'] ? $json_job['tasks']['number'] : NULL,
                'memory_per_cpu' => $json_job['memory_per_cpu']['set'] ? $json_job['memory_per_cpu']['number'] : NULL,
                'memory_per_node' => $json_job['memory_per_node']['set'] ? $json_job['memory_per_node']['number'] : NULL,
                'requeue'    => $json_job['requeue'],
                'restart_cnt'=> $json_job['restart_cnt'] ?? NULL,
                'standard_output' => $json_job['standard_output'] ?? NULL,
                'standard_error' => $json_job['standard_error'] ?? NULL,
                'submit_time'=> $this->_get_date_from_unix_if_defined($json_job, 'submit_time'),
                'time_start' => $this->_get_date_from_unix_if_defined($json_job, 'start_time'),
                'time_limit' => $this->_get_timelimit_if_defined($json_job, 'time_limit')
            );
        }
        return NULL;
    }

    /** @inheritDoc */
    function get_job_from_slurmdb(int|string $id) : ?array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.39/job/id
        $json = RequestFactory::newRequest()->request_json("job/".$id, 'slurmdb', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/job/$id: ");
        if ( ! array_key_exists('jobs', $json) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve job $id from slurmdbd: ",
                TRUE,
                "Response of GET /job/$id does not contain a 'jobs' key."
            );
        }

        foreach ($json['jobs'] as $json_job){

            return array(
                'job_id'     => $json_job['job_id'],    // Int
                'job_name'   => $json_job['name'],      // String
                'job_state'  => $json_job['state']['current'], // Array of strings
                'user_name'  => $json_job['user'],
                'group_name' => $json_job['group'],
                'account'    => $json_job['account'],
                'partition'  => $json_job['partition'],
                'priority'   => $this->_get_number_if_defined($json_job['priority']),
                'submit_line'=> $json_job['submit_line'] ?? NULL,
                'working_directory' => $json_job['current_working_directory'] ?? NULL,
                'comment'    => $json_job['comment'],
                'exit_code'  => $this->_read_exit_code($json_job),
                'nodes'      => $json_job['nodes'],
                'qos'        => $json_job['qos'],
                'container'  => $json_job['container'],
                'flags'      => $json_job['flags'] ?? array(),

                'gres'       => $json_job['used_gres'] ?? NULL,
                'tres'       => $json_job['tres'],

                'time_submit'=> $this->_get_date_from_unix($json_job['time'], 'submission'),
                'time_limit' => $this->_get_timelimit_if_defined($json_job['time'], 'limit'),
                'time_elapsed' => $this->_get_elapsed_time($json_job['time']),
                'time_start' => $this->_get_date_from_unix($json_job['time'], 'start'),
                'time_end'   => $this->_get_date_from_unix($json_job['time'], 'end'),
                'time_eligible' => $this->_get_date_from_unix($json_job['time'], 'eligible'),
            );
        }
        return NULL;
    }

    /** @inheritDoc */
    function get_user(string $user_name, bool $with_deleted = FALSE) : ?array {
        $parameters = '?with_assocs';
        if($with_deleted)
            $parameters .= '&with_deleted';

        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.40/user/username?with_assocs
        $json = RequestFactory::newRequest()->request_json("user/{$user_name}{$parameters}", 'slurmdb', static::api_version);

        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/user/{$user_name}{$parameters}: ");
        if ( ! array_key_exists('users', $json) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve user $user_name from slurmdbd: ",
                TRUE,
                "Response of GET /slurmdb/user/{$user_name}{$parameters} does not contain a 'users' key."
            );
        }

        $json_user = $json['users'][0] ?? NULL;
        if ($json_user === NULL)
            return NULL;

        return array(
            'name'                => $json_user['name'],
            // Slurm sets only one administrator level, although it is returned as an array
            'administrator_level' => $json_user['administrator_level'][0] ?? 'None',
            'default_account'     => ($json_user['default']['account'] ?? '') !== '' ? $json_user['default']['account'] : NULL,
            'default_qos'         => ($json_user['default']['qos'] ?? '') !== '' ? $json_user['default']['qos'] : NULL,
            'flags'               => $json_user['flags'] ?? [],
            'associations'        => array_map(fn($a) => array(
                'id'      => (int)$a['id'],
                'account' => $a['account'],
                'cluster' => $a['cluster'] ?? '',
                'flags'   => $a['flags'] ?? [],
            ), $json_user['associations'] ?? []),
        );
    }

    /** @inheritDoc */
    function get_user_account_lineages(string $user_name) : array {
        $endpoint = "associations?user=" . urlencode($user_name) . "&cluster=" . urlencode(config('CLUSTER_NAME'));
        $json = RequestFactory::newRequest()->request_json($endpoint, 'slurmdb', static::api_version, 300);

        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/$endpoint: ");
        if ( ! array_key_exists('associations', $json) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve the associations of user $user_name from slurmdbd: ",
                TRUE,
                "Response of GET /slurmdb/$endpoint does not contain an 'associations' key."
            );
        }

        $lineages = [];
        foreach ($json['associations'] as $assoc) {
            $account = $assoc['account'] ?? '';
            if ($account === '' || ($assoc['user'] ?? '') !== $user_name)
                continue;
            // The lineage looks like "/science/testaccount/0-testpc/": the account path from below root
            // down to the account, followed by the user entry. root is the ancestor of every account.
            $path = array_filter(explode('/', $assoc['lineage'] ?? ''), fn($part) => $part !== '' && !str_starts_with($part, '0-'));
            $lineages[$account] = array_values(array_unique(['root', ...$path, $account]));
        }
        return $lineages;
    }

    /** @inheritDoc */
    function get_users(bool $with_deleted = TRUE) : array {
        $parameters = '?with_assocs';
        if($with_deleted)
            $parameters .= '&with_deleted';

        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurmdb/v0.0.40/users?with_assocs&with_deleted
        $json = RequestFactory::newRequest()->request_json("users{$parameters}", 'slurmdb', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurmdb/users{$parameters}: ");
        if ( ! array_key_exists('users', $json) || empty($json['users']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve user list.",
                TRUE,
                "Response of GET /slurmdb/users{$parameters} does not contain a 'users' key."
            );
        }

        $users = [];
        foreach ($json['users'] as $json_user) {
            $users[] = array(
                'name'                => $json_user['name'],
                // Slurm sets only one administrator level, although it is returned as an array
                'administrator_level' => $json_user['administrator_level'][0] ?? 'None',
                'default_account'     => ($json_user['default']['account'] ?? '') !== '' ? $json_user['default']['account'] : NULL,
                'default_qos'         => ($json_user['default']['qos'] ?? '') !== '' ? $json_user['default']['qos'] : NULL,
                'flags'               => $json_user['flags'] ?? [],
                'associations'        => array_map(fn($a) => array(
                    'id'      => (int)$a['id'],
                    'account' => $a['account'],
                    'cluster' => $a['cluster'] ?? '',
                    'flags'   => $a['flags'] ?? [],
                ), $json_user['associations'] ?? []),
            );
        }
        return $users;
    }


    /** @inheritDoc */
    function get_node_info(string $nodename) : array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.39/node/nodename
        $json = RequestFactory::newRequest()->request_json("node/{$nodename}", 'slurm', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurm/node/{nodename}: ");

        if( ! array_key_exists("nodes", $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve node information.",
                TRUE,
                "Response of GET /node/$nodename does not contain a 'nodes' key. "
            );
        }
        elseif( empty($json['nodes']) ){
            throw new RequestFailedException(
                "Node '$nodename' not found in slurmctld response.",
                "Response of GET /node/$nodename contains an empty 'nodes' array."
            );
        }
        return array(
            'node_name'  => $nodename,
            'alloc_cpus' => $json["nodes"][0]["alloc_cpus"],
            'cpus'       => $json["nodes"][0]["cpus"],
            'mem_total'  => $json["nodes"][0]["real_memory"],
            'mem_free'   => $json["nodes"][0]["free_mem"]['number'],
            'mem_alloc'  => $json["nodes"][0]["alloc_memory"],
            'gres'       => $json["nodes"][0]["gres"],
            'gres_used'  => $json["nodes"][0]["gres_used"],
            'state'      => $json["nodes"][0]["state"],
            'architecture' => $json["nodes"][0]["architecture"],
            'boards' => $json["nodes"][0]["boards"],
            'features' => $json["nodes"][0]["features"],
            'active_features' => $json["nodes"][0]["active_features"],
            'address' => $json["nodes"][0]["address"],
            'hostname' => $json["nodes"][0]["hostname"],
            'operating_system' => $json["nodes"][0]["operating_system"],
            'owner' => $json["nodes"][0]["owner"],
            'tres' => $json["nodes"][0]["tres"],
            'tres_used' => $json["nodes"][0]["tres_used"],
            'boot_time' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "boot_time"),
            'last_busy' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "last_busy"),
            'partitions' => $this->_issue33_bugfix_get_partition_list_for_node($nodename, $json["nodes"][0]["partitions"] ?? array()),
            'reservation' => $json["nodes"][0]["reservation"] ??'',
            'slurm_version' => $json["nodes"][0]["version"] ?? '',
            'reason' => ($json["nodes"][0]["reason"] ?? '') !== '' ? $json["nodes"][0]["reason"] : NULL,
            'reason_set_by_user' => ($json["nodes"][0]["reason_set_by_user"] ?? '') !== '' ? $json["nodes"][0]["reason_set_by_user"] : NULL,
            'reason_changed_at' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "reason_changed_at", NULL),
            'resume_after' => $this->_get_date_from_unix_if_defined($json["nodes"][0], "resume_after", NULL),
            // slurmrestd reports the load multiplied by 100
            'cpu_load' => isset($json["nodes"][0]["cpu_load"]) ? $json["nodes"][0]["cpu_load"] / 100 : NULL,
            'weight' => (int)$json["nodes"][0]["weight"],
        );
    }

    /**
     * Fetches the raw reservations array from slurmrestd.
     * @return array Raw slurmrestd response
     */
    private function _get_reservations_raw() : array {
        # curl --unix-socket /run/slurmrestd/slurmrestd.socket http://slurm/slurm/v0.0.40/reservations
        $json = RequestFactory::newRequest()->request_json("reservations", 'slurm', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurm/reservations: ");
        return $json;
    }

    /** @inheritDoc */
    function get_maintenances() : array {
        // We silently ignore an error here and just log.
        try {
            return array_values(array_filter(
                $this->get_reservations(),
                fn($res) => in_array('MAINT', $res['flags'], TRUE)
            ));
        } catch (RequestFailedException $e) {
            log_msg("GET /reservations: could not retrieve maintenances: " . $e->getMessage());
            return array();
        }
    }

    /** @inheritDoc */
    function get_reservations() : array {
        $json = $this->_get_reservations_raw();
        if( ! array_key_exists('reservations', $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve reservation list.",
                TRUE,
                "Response of GET /reservations does not contain a 'reservations' key. "
            );
        }
        // slurmrestd returns an empty list with errors if slurmctld is down.
        if( empty($json['reservations']) ){
            $this->_throw_RequestFailedException_on_error($json, "Could not retrieve reservation list.");
        }

        $reservations = [];
        foreach($json['reservations'] as $res){
            $reservations[] = array(
                'name'       => $res['name'] ?? '',
                'node_list'  => $res['node_list'] ?? '',
                'node_count' => $this->_get_int_or_number_object($res['node_count'] ?? NULL),
                'core_count' => $this->_get_int_or_number_object($res['core_count'] ?? NULL),
                'partition'  => $res['partition'] ?? '',
                'users'      => $res['users'] ?? '',
                'accounts'   => $res['accounts'] ?? '',
                'groups'     => $res['groups'] ?? '',
                'flags'      => $res['flags'] ?? array(),
                'features'   => $res['features'] ?? '',
                'licenses'   => $res['licenses'] ?? '',
                'tres'       => $res['tres'] ?? '',
                'start_time' => $this->_get_date_from_unix_if_defined($res, 'start_time', '?'),
                'end_time'   => $this->_get_date_from_unix_if_defined($res, 'end_time', '?'),
                'start_ts'   => !empty($res['start_time']['set']) ? (int)$res['start_time']['number'] : NULL,
                'end_ts'     => !empty($res['end_time']['set']) ? (int)$res['end_time']['number'] : NULL,
            );
        }

        usort($reservations, fn($a, $b) => ($a['start_ts'] ?? 0) <=> ($b['start_ts'] ?? 0));
        return $reservations;
    }

    /** @inheritDoc */
    function create_user(string $username, string $default_account, array $new_associations, ?string $admin_level): bool {
        $cluster      = config('CLUSTER_NAME');
        $new_accounts = array_column($new_associations, 'account');

        // Background:
        // If a user ever ran a job, DELETE /user/{name} only SOFT-deletes the user and its
        // associations (deleted=1), because job records still reference the association ids.
        // Without jobs the rows are removed completely and none of the following matters.
        //
        // A soft-deleted user can be re-added cleanly with POST /users_association/: slurmdbd runs
        // "INSERT ... ON DUPLICATE KEY UPDATE deleted=0" for the user and for every association.
        // This is the same code path that `sacctmgr add user` uses.
        //
        // But slurmdbd only commits if at least ONE association is actually added or reactivated.
        // Otherwise it reports "Request didn't affect anything" (rc 1900, HTTP 304), and slurmrestd
        // rolls back the whole request, including the un-delete of the user.
        // That is exactly what happens with a "corrupt" user (user_table.deleted=1 but associations
        // still active), as created by POST /users/ + POST /associations/ on a soft-deleted user.
        // In that state the user can never be re-added with the same accounts. sacctmgr fails too,
        // because it refuses beforehand ("Nothing added").
        //
        // Repair: soft-delete the user's still active associations on this cluster first. Then
        // POST /users_association/ has to reactivate them, so the request counts as a change and the
        // un-delete of the user is committed as well.
        //
        // The associations must be removed in ONE request (DELETE /associations?user=X&cluster=C):
        // slurmdbd refuses to remove a user's DEFAULT association ("You can not remove the default
        // account of a user", rc 7009) unless the same request removes ALL active associations of that
        // user on the cluster. Deleting them one by one fails as soon as the default one is not the
        // last one, and leaves a half-repaired state behind.

        if ($username === '')
            return FALSE; // Never send DELETE /associations without a user filter.

        // Is the user known to slurmdb as soft-deleted? Without with_deleted, a deleted user is not
        // returned at all. No caching here: this must reflect the current DB state.
        $existing_json = RequestFactory::newRequest()->request_json(
            "user/" . urlencode($username) . "?with_assocs&with_deleted",
            'slurmdb', static::api_version, FALSE
        );
        log_errors_and_warnings_in_slurmrestd_response($existing_json, "GET /slurmdb/user/{$username}?with_assocs&with_deleted: ");
        $existing_user = $existing_json['users'][0] ?? NULL;
        $is_deleted    = $existing_user !== NULL && in_array('DELETED', $existing_user['flags'] ?? [], TRUE);

        // GET /associations returns only ACTIVE associations (with_deleted is not supported there in
        // v0.0.43). For a cleanly soft-deleted user this list is empty. For a corrupt user it contains
        // the associations that were reactivated without the user.
        $existing = RequestFactory::newRequest()->request_json(
            "associations?user=" . urlencode($username) . "&cluster=" . urlencode($cluster),
            'slurmdb', static::api_version, FALSE
        );
        $active_assocs = array_filter($existing['associations'] ?? [], fn($a) => ($a['account'] ?? '') !== '');

        // Defensive: the user filter must have been applied. If anything else comes back, stop here
        // instead of deleting associations that do not belong to this user.
        foreach ($active_assocs as $assoc) {
            if (($assoc['user'] ?? '') !== $username) {
                addError("Unexpected association in response for user "
                    . htmlspecialchars($username, ENT_QUOTES, 'UTF-8') . ". Aborting.");
                return FALSE;
            }
        }

        if ($is_deleted && !empty($active_assocs)) {
            // Deleted (corrupt) user: remove ALL its active associations on this cluster in one request,
            // also those in the new set, so that the re-add below is guaranteed to change something.
            log_msg("create_user: user '$username' is DELETED but has active associations on cluster '$cluster' ("
                . implode(', ', array_column($active_assocs, 'account'))
                . "). Removing them to repair the slurmdb entry before re-adding.",
                LOG_WARNING, LOG_MODE_PHP | LOG_MODE_SYSLOG);
            $endpoint = "associations?user=" . urlencode($username) . "&cluster=" . urlencode($cluster);
            $json = RequestFactory::newRequest()->request_delete($endpoint, 'slurmdb', static::api_version);
            \utils\show_errors($json);
            if (!empty($json['errors']))
                return FALSE;
        }
        elseif (!$is_deleted) {
            // Active user: POST /users_association/ is add-only, so remove the associations that are
            // not in the new set. (Not reached from the dashboard, which only calls create_user() for
            // new or deleted users. Removing the user's default association this way fails with
            // rc 7009, see above; use save_user() to change the accounts of an active user.)
            foreach ($active_assocs as $assoc) {
                $account = $assoc['account'];
                if (in_array($account, $new_accounts, TRUE))
                    continue;
                $endpoint = "associations?user=" . urlencode($username)
                    . "&account=" . urlencode($account)
                    . "&cluster=" . urlencode($cluster);
                $json = RequestFactory::newRequest()->request_delete($endpoint, 'slurmdb', static::api_version);
                \utils\show_errors($json);
                if (!empty($json['errors']))
                    return FALSE;
            }
        }

        // Note: corrupt associations of a deleted user on OTHER clusters are left untouched. They do
        // not block the re-add, since the associations on this cluster are (re)activated below.

        $body = [
            'association_condition' => [
                'accounts' => $new_accounts,
                'clusters' => [$cluster],
                'users'    => [$username],
            ],
            'user' => [
                'defaultaccount' => $default_account,
            ],
        ];
        if ($admin_level !== NULL && $admin_level !== 'None')
            $body['user']['adminlevel'] = [$admin_level];

        // Never use POST /users/ (+ POST /associations/) for a soft-deleted user: slurmrestd looks up
        // the user WITH deleted entries, finds it and therefore runs a MODIFY instead of an ADD. The
        // modify only touches rows with deleted=0, so it silently does nothing (errors: []), while
        // POST /associations/ reactivates the associations. Result: the corrupt state described above.
        $json = RequestFactory::newRequest()->request_post_json("users_association", 'slurmdb', static::api_version, $body);
        \utils\show_errors($json);
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function delete_account(string $account_name): bool {
        $json = RequestFactory::newRequest()->request_delete("account/{$account_name}", 'slurmdb', static::api_version);
        \utils\show_errors($json);
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function delete_user(string $user_name): bool {
        if ($user_name === '')
            return FALSE; // Never send DELETE /associations without a user filter (see below).

        // A "corrupt" user (user_table.deleted=1 but associations still active, see create_user())
        // cannot be deleted with DELETE /user/{name}: slurmdbd only removes users with deleted=0,
        // so nothing happens and slurmrestd answers HTTP 304. Instead, remove the remaining active
        // associations. This leaves a cleanly soft-deleted user that can be re-added later.
        $check = RequestFactory::newRequest()->request_json(
            "user/" . urlencode($user_name) . "?with_deleted",
            'slurmdb', static::api_version, FALSE
        );
        if (in_array('DELETED', $check['users'][0]['flags'] ?? [], TRUE)) {
            // All clusters (no cluster filter): deleting a user affects every cluster. GET /associations
            // only returns ACTIVE associations.
            $existing = RequestFactory::newRequest()->request_json(
                "associations?user=" . urlencode($user_name), 'slurmdb', static::api_version, FALSE
            );
            $active = array_filter($existing['associations'] ?? [], fn($a) => ($a['account'] ?? '') !== '');
            if (empty($active)) {
                addError("User " . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') . " is already deleted.");
                return FALSE;
            }
            foreach ($active as $assoc) {
                if (($assoc['user'] ?? '') !== $user_name) { // Defensive: the user filter must have been applied.
                    addError("Unexpected association in response for user "
                        . htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8') . ". Aborting.");
                    return FALSE;
                }
            }
            log_msg("delete_user: user '$user_name' is DELETED but has active associations. Removing them.",
                LOG_WARNING, LOG_MODE_PHP | LOG_MODE_SYSLOG);
            // One request for all associations: slurmdbd refuses to remove a default association
            // unless all active associations of the user (per cluster) are removed together (rc 7009).
            $json = RequestFactory::newRequest()->request_delete(
                "associations?user=" . urlencode($user_name), 'slurmdb', static::api_version
            );
            \utils\show_errors($json);
            return empty($json['errors']);
        }

        $json = RequestFactory::newRequest()->request_delete("user/" . urlencode($user_name), 'slurmdb', static::api_version);
        \utils\show_errors($json);
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function cancel_job(string|int $job_id) : bool {
        $json = RequestFactory::newRequest()->request_delete("job/" . $job_id, 'slurm', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "DELETE /job/$job_id: errors: ");
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function set_job_hold(string|int $job_id, bool $hold) : bool {
        // slurmctld sets the priority to 0 on hold and recalculates it on release.
        $json = RequestFactory::newRequest()
            ->request_post_json("job/" . $job_id, 'slurm', static::api_version, array('hold' => $hold));
        log_errors_and_warnings_in_slurmrestd_response($json, "POST /job/$job_id (hold=" . ($hold ? 'true' : 'false') . "): errors: ");
        \utils\show_errors($json, TRUE, TRUE);
        return empty($json['errors']);
    }

    /** @inheritDoc */
    function update_job(array $job_data) : bool{
        if(isset($job_data['time_limit']) && (
            !isset($job_data['time_limit']['infinite']) && !isset($job_data['time_limit']['set']) ||
            isset($job_data['time_limit']['infinite']) && !(intval($job_data['time_limit']['infinite']) == 1 || intval($job_data['time_limit']['infinite']) == 0) ||
            isset($job_data['time_limit']['set']) && intval($job_data['time_limit']['number']) <= 0
        )){
            throw new \exceptions\ValidationException("Wrong format for time_limit.");
        }
        if(isset($job_data['nice']) && filter_var($job_data['nice'], FILTER_VALIDATE_INT) === false){
            throw new \exceptions\ValidationException("Wrong format for nice_value.");
        }
        if(!isset($job_data['comment'])){
            throw new \exceptions\ValidationException("Comment was not set.");
        }

        $json = RequestFactory::newRequest()
            ->request_post_json("job/" . $job_data['job_id'], 'slurm', static::api_version, $job_data);

        log_errors_and_warnings_in_slurmrestd_response($json, "POST /job/{$job_data['job_id']}: errors: ");
        \utils\show_errors($json, TRUE, TRUE);

        return empty($json['errors']);
    }

    /** @inheritDoc */
    function set_node_state(string $nodename, string $new_state) : bool {
        if( !in_array($nodename, $this->getNodeList()) ){
            throw new RequestFailedException(
                "Node name unknown: " . $nodename,
                "nodename=$nodename, new_state=$new_state"
            );
        }

        $data = array(
            'state'=>$new_state
        );

        $json = RequestFactory::newRequest()
            ->request_post_json("node/" . $nodename, 'slurm', static::api_version, $data);

        log_errors_and_warnings_in_slurmrestd_response($json, "POST /node/$nodename: errors: ");
        \utils\show_errors($json, TRUE, TRUE);

        return empty($json['errors']);
    }

    /** @inheritDoc */
    function get_running_jobs_summary(): array {
        $json = RequestFactory::newRequest()->request_json("jobs", 'slurm', static::api_version);
        log_errors_and_warnings_in_slurmrestd_response($json, "GET /slurm/jobs: ");

        if( ! array_key_exists("jobs", $json) ){
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve job list.",
                TRUE,
                "Response of GET /jobs does not contain a 'jobs' key. "
            );
        }
        // When slurmctld is down, slurmrestd returns jobs:[] with errors rather than omitting
        // the key entirely. An empty list without errors is a valid state (no jobs running).
        if ( empty($json['jobs']) && ! empty($json['errors']) ) {
            $this->_throw_RequestFailedException_on_error(
                $json,
                "Could not retrieve job list.",
                FALSE,
                "Response of GET /jobs returned empty jobs with errors."
            );
        }

        $result = [];
        foreach ($json['jobs'] as $json_job) {
            if ( !in_array('RUNNING', $json_job['job_state']) )
                continue;

            $nodes_str = $this->get_nodes($json_job);
            if ($nodes_str === '?')
                continue;

            $cpus_total = isset($json_job['cpus']['set']) && $json_job['cpus']['set']
                ? (int)$json_job['cpus']['number'] : 0;
            $node_count = isset($json_job['node_count']['set']) && $json_job['node_count']['set']
                ? max(1, (int)$json_job['node_count']['number']) : 1;
            $cpus_per_node = $node_count > 0 ? (int)round($cpus_total / $node_count) : $cpus_total;

            if (isset($json_job['memory_per_node']['set']) && $json_job['memory_per_node']['set']) {
                $mem_per_node = (int)$json_job['memory_per_node']['number'];
            }
            elseif (isset($json_job['memory_per_cpu']['set']) && $json_job['memory_per_cpu']['set']) {
                $mem_per_node = (int)$json_job['memory_per_cpu']['number'] * max(1, $cpus_per_node);
            }
            else {
                $mem_per_node = 0;
            }

            $gpus_per_node = 0;
            // gres_detail is an array with one entry per allocated node; take the first.
            // Handles both "gpu:2(IDX:0,1)" and "gpu:V100:2(IDX:0,1)" formats.
            if (isset($json_job['gres_detail']) && is_array($json_job['gres_detail']) && !empty($json_job['gres_detail'])) {
                $gres_str = $json_job['gres_detail'][0];
                if (is_string($gres_str) && preg_match('/gpu.*?:(\d+)(?:\(|,|$)/i', $gres_str, $matches)) {
                    $gpus_per_node = (int)$matches[1];
                }
            }
            // Fallback: parse total from tres_alloc_str ("...gres/gpu=2...") and split evenly across nodes.
            if ($gpus_per_node === 0 && isset($json_job['tres_alloc_str']) && is_string($json_job['tres_alloc_str'])) {
                if (preg_match('/gres\/gpu=(\d+)/', $json_job['tres_alloc_str'], $matches)) {
                    $gpus_total = (int)$matches[1];
                    $gpus_per_node = $node_count > 0 ? (int)round($gpus_total / $node_count) : $gpus_total;
                }
            }

            $result[] = [
                'user_name'     => $json_job['user_name'],
                'partition'     => $json_job['partition'] ?? '',
                'nodes_str'     => $nodes_str,
                'cpus_per_node' => $cpus_per_node,
                'mem_per_node'  => $mem_per_node,
                'gpus_per_node' => $gpus_per_node,
            ];
        }
        return $result;
    }


    /**
     * Extracts a human-readable debug string from a slurmrestd response for use in log messages.
     * @param array $json Decoded slurmrestd response
     * @return string JSON-encoded errors/warnings if present, otherwise a list of top-level keys
     */
    protected function _response_debug_info(array $json): string {
        $parts = [];
        if (!empty($json['errors']))
            $parts[] = "errors: " . json_encode($json['errors']);
        if (!empty($json['warnings']))
            $parts[] = "warnings: " . json_encode($json['warnings']);
        return empty($parts) ? "Has keys: " . implode(',', array_keys($json)) : implode('; ', $parts);
    }

    /**
     * Returns the numeric value from a slurmrestd (optional) number object if the 'set' flag is TRUE.
     * @param array $arr Slurmrestd number object with 'set' and 'number' keys
     * @param string $default Value to return if 'set' is FALSE
     * @return string The number as a string, or $default
     */
    protected function _get_number_if_defined(array $arr, string $default = 'undefined') : string {
        if($arr['set'])
            return (string)$arr['number'];
        else
            return $default;
    }

    /**
     * Reads a count that slurmrestd reports either as a plain integer or as a number object.
     * @param mixed $value Plain integer or slurmrestd number object with 'set' and 'number' keys
     * @return ?int The count, or NULL if absent or not set
     */
    protected function _get_int_or_number_object(mixed $value) : ?int {
        if(is_array($value))
            return !empty($value['set']) ? (int)$value['number'] : NULL;
        return is_numeric($value) ? (int)$value : NULL;
    }

    /**
     * Reads a Unix timestamp from a job array and formats it as a date string.
     * @param array $job_arr Job array
     * @param string $param Array key of the Unix timestamp
     * @return string Date in Y-m-d H:i:s, or "?" if the key is absent or zero
     */
    protected function _get_date_from_unix(array $job_arr, string $param): string {
        if(! isset($job_arr[$param]) || $job_arr[$param] == 0){
            return "?";
        }

        return date('Y-m-d H:i:s', $job_arr[$param]);
    }

    /**
     * Reads a slurmrestd (optional) timestamp object and formats it as a date string.
     * @param array $job_arr Job array
     * @param string $param Array key of the timestamp object (with 'set' and 'number' keys)
     * @param string|null $default Value to return if absent, not set, or zero
     * @return string|null Date in Y-m-d H:i:s, or $default
     * @note Only returns NULL if $default was set to NULL.
     */
    protected function _get_date_from_unix_if_defined(array $job_arr, string $param, ?string $default = 'undefined') : ?string {
        if(! isset($job_arr[$param])){
            return $default;
        }

        if($job_arr[$param]['set']){
            if($job_arr[$param]['number'] == 0){
                // When a dependency can never be satisfied, a depending job may never be started.
                // In this case, 0 is reported as start_time (which is 1970/1/1).
                // However, 0 is also returned if start_time cannot yet be determined.
                //
                // This is a fix for \utils\get_date_from_unix_if_defined to handle this,
                // i.e. it prints "undefined" (or $default) instead of 1970/1/1.
                return $default;
            }
            else {
                return date('Y-m-d H:i:s', $job_arr[$param]['number']);
            }
        }
        else {
            return $default;
        }
    }

    /**
     * Elapsed time is in seconds. Display it accordingly.
     * @param array $job_arr Job array as from JSON
     * @param string $param Array index (e.g. elapsed)
     * @return string The time in D-HH:MM:SS, or "?" if not set or zero
     */
    protected function _get_elapsed_time(array $job_arr, string $param = 'elapsed'): string {
        if(! isset($job_arr[$param]) || $job_arr[$param] == 0 ){
            return "?";
        }

        $totalSeconds = $job_arr[$param]; // Assuming $job_arr[$param] is in seconds
        $days = floor($totalSeconds / 86400); // 86400 seconds in a day
        $hours = floor(($totalSeconds % 86400) / 3600); // 3600 seconds in an hour
        $remainingMinutes = floor(($totalSeconds % 3600) / 60); // Remaining minutes
        $remainingSeconds = $totalSeconds % 60; // Remaining seconds

        return sprintf('%d-%02d:%02d:%02d', $days, $hours, $remainingMinutes, $remainingSeconds);
    }

    /**
     * Time limit is in minutes, so the input is minutes.
     * @param array $job_arr Job array as from JSON
     * @param string $param Array index (e.g. time_limit)
     * @param string $default What to return if the value is not set.
     * @return string The time limit in D-HH:MM:SS, "infinite" if unlimited, "?" if the key is absent, or $default
     */
    protected function _get_timelimit_if_defined(array $job_arr, string $param, string $default = 'undefined'): string {
        if(! isset($job_arr[$param])){
            return "?";
        }

        if(isset($job_arr[$param]['infinite']) && $job_arr[$param]['infinite'] == 1){
            return "infinite";
        }
        elseif(isset($job_arr[$param]['set']) && $job_arr[$param]['set']){
            $days = floor($job_arr[$param]['number'] / 1440); // 1440 minutes in a day
            $hours = floor(($job_arr[$param]['number'] % 1440) / 60); // 60 minutes in an hour
            $remainingMinutes = $job_arr[$param]['number'] % 60; // Remaining minutes
            return sprintf('%d-%02d:%02d:00', $days, $hours, $remainingMinutes);
        }
        else {
            return $default;
        }
    }

    /**
     * Exclude partition p_low in /slurm/jobs queue.
     * @param array $jobs Job array
     * @return array Job array without jobs in partition p_low
     */
    protected function _feature_exclude_p_low(array $jobs): array {
        return array_filter($jobs, function ($v, $k) {
            if( $v['partition'] != 'p_low' ){
                return TRUE;
            }
            return FALSE;
        }, ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Reads and formats the exit code of a job, including signal info if present.
     * @param array $job_arr Job array
     * @return string Exit code as a string (e.g. "0", "1 with Signal SIGTERM (15)"), or "?" if absent
     */
    protected function _read_exit_code(array $job_arr): string {

        if(! isset($job_arr['exit_code'])){
            return "?";
        }

        if(isset($job_arr['exit_code']['return_code'])){
            if(isset($job_arr['exit_code']['signal']) && isset($job_arr['exit_code']['signal']['name']) && isset($job_arr['exit_code']['signal']['id']['set']) && $job_arr['exit_code']['signal']['id']['set'])
                return $this->_get_number_if_defined($job_arr['exit_code']['return_code']) . " with Signal " . $job_arr['exit_code']['signal']['name'] . ' (' . $job_arr['exit_code']['signal']['id']['number'] . ')';
            else
                return $this->_get_number_if_defined($job_arr['exit_code']['return_code']);
        }
        else {
            return $this->_get_number_if_defined($job_arr['exit_code']);
        }
    }

    /**
     * [ISSUE 12]
     * This is a bugfix for the slurmrestd upstream bug https://support.schedmd.com/show_bug.cgi?id=21853
     * Filtering for completed jobs does not work in slurmdb. Thus, we do not filter for them at the
     * request, but we filter the response.
     * See https://github.com/nikolaussuess/slurm-dashboard/issues/12
     * @param array $jobs Raw job array from slurmdb response.
     * @param array $states List of state strings; a job matches if it has any of them.
     * @return array Filtered job array (re-indexed).
     */
    protected function _issue12_bugfix_post_request_filtering(array $jobs, array $states): array {
        return array_values(array_filter($jobs, function($job) use ($states) {
            foreach($job['state']['current'] as $s){
                if(in_array($s, $states, TRUE)) return TRUE;
            }
            return FALSE;
        }));
    }

    /**
     * [ISSUE 33]
     * This is a bugfix for the slurmrestd upstream bug https://support.schedmd.com/show_bug.cgi?id=18678
     * The list of partitions a node is part of is wrong for the /slurm/{version}/node/{nodename} endpoint,
     * but it is correct for /slurm/{version}/nodes. This function thus calls /slurm/{version}/nodes and
     * just extracts the partition list for a certain node.
     * It is quite inefficient to do it like this on the client (calling two endpoints to receive essentially
     * the same information), but I hope that this bug will be fixed server-side and we can just remove
     * this code again. And usually the call should be cached anyway ...
     * Errors are only logged and not thrown, so that the node info can still be shown if only the
     * partition list is unavailable.
     * See https://github.com/nikolaussuess/slurm-dashboard/issues/33
     * @param string $node_name Name of the node
     * @param array $fallback Partition list to use if the node is not contained in the /nodes response,
     *                        e.g. the (possibly wrong) list from /node/{nodename}.
     * @return array Partition names of the node; $fallback if the node is not found in the /nodes response;
     *               array('?') if GET /nodes fails or its response is malformed.
     */
    protected function _issue33_bugfix_get_partition_list_for_node(string $node_name, array $fallback) : array {
        try {
            $json = RequestFactory::newRequest()->request_json("nodes", "slurm", static::api_version, 300);
        }
        catch (RequestFailedException $e) {
            log_msg("GET /nodes: could not retrieve partition list for node '$node_name': " . $e->getMessage());
            return array('?');
        }
        log_errors_and_warnings_in_slurmrestd_response($json, 'GET /slurm/nodes: ');
        if ( ! array_key_exists('nodes', $json) || empty($json['nodes']) ) {
            log_msg("GET /nodes: 'nodes' key missing or empty, partition list for node '$node_name' unknown. " . $this->_response_debug_info($json));
            return array('?');
        }

        foreach($json['nodes'] as $node){
            if(($node['name'] ?? NULL) === $node_name)
                return $node['partitions'] ?? array();
        }

        return $fallback;
    }

    /**
     * Sorts a job array by the given field.
     * @param array $jobs Job array as returned by get_jobs()
     * @param string $orderby Field to sort by; one of job_id, user_name, priority, time_start
     * @return array Sorted job array (priority DESC, all others ASC)
     */
    protected function _slurm_queue_order_by(array $jobs, string $orderby) : array {
        if( !in_array($orderby, array('job_id', 'user_name', 'priority', 'time_start')))
            return $jobs;

        // 'job_id'     ASC,
        // 'user_name'  ASC,
        // 'priority'   DESC,
        // 'time_start' ASC
        if($orderby == 'priority') {
            // DESC
            usort($jobs, function ($a, $b) use ($orderby) {
                return $b[$orderby] <=> $a[$orderby];
            });
        }
        else {
            // ASC
            usort($jobs, function ($a, $b) use ($orderby) {
                return $a[$orderby] <=> $b[$orderby];
            });
        }

        return $jobs;
    }

    private function _throw_RequestFailedException_on_error(array $response, string $prefix_text = '', bool $throw_anyway = FALSE, string $debug_text = '') : void {

        if( ! empty($response['errors']) ) {
            $error_numbers = array_column($response['errors'], 'error_number');

            // ESLURM_INVALID_JOB_ID is not a daemon failure — the job simply isn't in the queue.
            // Callers that pass throw_anyway=FALSE rely on this silent return to distinguish
            // "not found" from "slurmctld down" without an additional check at the call site.
            if ( in_array(SlurmErrorCode::ESLURM_INVALID_JOB_ID->value, $error_numbers, TRUE) ) {
                return;
            }

            // Append a human-readable daemon context based on known error codes.
            $what      = '';
            $what_html = '';
            if ( in_array(SlurmErrorCode::SLURM_ERROR->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_CONNECTION_ERROR->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_SEND_ERROR->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_RECEIVE_ERROR->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_SHUTDOWN_ERROR->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_BACKOFF->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::SLURMCTLD_COMMUNICATIONS_HARD_DROP->value, $error_numbers, TRUE) ) {
                $what      .= ' slurmctld is not responding.';
                $what_html .= ' <kbd>slurmctld</kbd> is not responding.';
            }
            if ( in_array(SlurmErrorCode::ESLURM_DB_CONNECTION->value, $error_numbers, TRUE) ||
                 in_array(SlurmErrorCode::ESLURM_DB_CONNECTION_INVALID->value, $error_numbers, TRUE) ) {
                $what      .= ' Cannot connect to slurmdbd.';
                $what_html .= ' Cannot connect to <kbd>slurmdbd</kbd>.';
            }

            // Append the raw Slurm error string (static text from slurm_errno.h, not user input).
            $error_message  = (string)($response['errors'][0]['error'] ?? '');
            $suffix_plain   = $error_message ? ' ' . $error_message : '';
            $suffix_html    = $error_message ? ' ' . htmlspecialchars($error_message, ENT_QUOTES, 'UTF-8') : '';
            $message_detail = $this->_response_debug_info($response);
        }
        elseif ( ! $throw_anyway ) {
            // No errors in response and caller does not require an unconditional throw — nothing to do.
            return;
        }
        else {
            // No errors in response but caller requires a throw (e.g. expected key missing entirely).
            $what           = '';
            $what_html      = '';
            $suffix_plain   = '';
            $suffix_html    = '';
            $message_detail = $this->_response_debug_info($response);
        }

        throw new RequestFailedException(
            $prefix_text . $what . $suffix_plain,
            $debug_text . $message_detail,
            $prefix_text . $what_html . $suffix_html
        );
    }

}
