<?php

namespace client;
require_once __DIR__ . '/AbstractClient.inc.php';

use function utils\log_errors_and_warnings_in_slurmrestd_response;

class V0043Client extends AbstractClient {

    const api_version = 'v0.0.43';

    /** @inheritDoc */
    protected function get_nodes(array $job_arr) : string {
        // TODO: Eventually also read the other values in that new array ...
        if(isset($job_arr['job_resources']) && isset($job_arr['job_resources']['nodes']['list']))
            return $job_arr['job_resources']['nodes']['list'];
        else
            return "?";
    }

    /** @inheritDoc */
    function supports_reservation_management() : bool {
        return TRUE;
    }

    /** @inheritDoc */
    function create_reservation(array $reservation) : bool {
        if( empty($reservation['name']) )
            throw new \exceptions\ValidationException("A reservation name is required.");
        if( !isset($reservation['start_time']) || !is_int($reservation['start_time']) )
            throw new \exceptions\ValidationException("Start time is required.");
        if( empty($reservation['end_time']) && empty($reservation['duration']) )
            throw new \exceptions\ValidationException("Either an end time or a duration is required.");
        if( empty($reservation['node_list']) && empty($reservation['node_count']) )
            throw new \exceptions\ValidationException("Either a node list or a node count is required.");
        if( empty($reservation['users']) && empty($reservation['accounts']) )
            throw new \exceptions\ValidationException("At least one user or account is required.");

        // POST /reservation modifies an existing reservation with the same name instead of failing.
        \cache\CacheWrapper::getInstance()->delete("slurm/" . static::api_version . "/reservations");
        if( in_array($reservation['name'], array_column($this->get_reservations(), 'name'), TRUE) ){
            addError("A reservation named <kbd>" . htmlspecialchars($reservation['name'], ENT_QUOTES, 'UTF-8') . "</kbd> already exists.");
            return FALSE;
        }

        $data = array(
            'name'       => $reservation['name'],
            'start_time' => array('set' => TRUE, 'infinite' => FALSE, 'number' => $reservation['start_time']),
            'flags'      => array_values($reservation['flags'] ?? array()),
        );
        if( !empty($reservation['end_time']) )
            $data['end_time'] = array('set' => TRUE, 'infinite' => FALSE, 'number' => (int)$reservation['end_time']);
        if( !empty($reservation['duration']) )
            $data['duration'] = $this->_reservation_duration($reservation['duration']);
        if( !empty($reservation['node_list']) )
            $data['node_list'] = array($reservation['node_list']);
        if( !empty($reservation['node_count']) )
            $data['node_count'] = array('set' => TRUE, 'infinite' => FALSE, 'number' => (int)$reservation['node_count']);
        if( !empty($reservation['partition']) )
            $data['partition'] = $reservation['partition'];
        if( !empty($reservation['users']) )
            $data['users'] = array_values($reservation['users']);
        if( !empty($reservation['accounts']) )
            $data['accounts'] = array_values($reservation['accounts']);
        if( !empty($reservation['comment']) )
            $data['comment'] = $reservation['comment'];

        $json = RequestFactory::newRequest()
            ->request_post_json("reservation", 'slurm', static::api_version, $data);

        log_errors_and_warnings_in_slurmrestd_response($json, "POST /reservation: errors: ");
        \utils\show_errors($json, TRUE, TRUE);

        return empty($json['errors']);
    }

    /** @inheritDoc */
    function update_reservation(string $name, array $changes) : bool {
        if( isset($changes['end_time']) && isset($changes['duration']) )
            throw new \exceptions\ValidationException("An end time and a duration cannot be changed at the same time.");
        if( !isset($changes['start_time']) && !isset($changes['end_time']) && !isset($changes['duration']) )
            throw new \exceptions\ValidationException("Nothing to change.");
        foreach( ['start_time', 'end_time'] as $key ) {
            if( isset($changes[$key]) && !is_int($changes[$key]) )
                throw new \exceptions\ValidationException("Wrong format for $key.");
        }

        // POST /reservation creates a new reservation if the name does not exist (and fails without a start time).
        \cache\CacheWrapper::getInstance()->delete("slurm/" . static::api_version . "/reservations");
        if( !in_array($name, array_column($this->get_reservations(), 'name'), TRUE) ){
            addError("Reservation <kbd>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</kbd> does not exist.");
            return FALSE;
        }

        // Only send the changed fields: slurmrestd keeps all other settings.
        $data = array('name' => $name);
        if( isset($changes['start_time']) )
            $data['start_time'] = array('set' => TRUE, 'infinite' => FALSE, 'number' => $changes['start_time']);
        if( isset($changes['end_time']) )
            $data['end_time'] = array('set' => TRUE, 'infinite' => FALSE, 'number' => $changes['end_time']);
        if( isset($changes['duration']) )
            $data['duration'] = $this->_reservation_duration($changes['duration']);

        $json = RequestFactory::newRequest()
            ->request_post_json("reservation", 'slurm', static::api_version, $data);

        log_errors_and_warnings_in_slurmrestd_response($json, "POST /reservation ($name): errors: ");
        \utils\show_errors($json, TRUE, TRUE);

        return empty($json['errors']);
    }

    /** @inheritDoc */
    function delete_reservation(string $name) : bool {
        $json = RequestFactory::newRequest()
            ->request_delete("reservation/" . rawurlencode($name), 'slurm', static::api_version);

        log_errors_and_warnings_in_slurmrestd_response($json, "DELETE /reservation/$name: errors: ");
        \utils\show_errors($json, TRUE, TRUE);

        return empty($json['errors']);
    }

    /**
     * Converts a duration into the number object expected by slurmrestd.
     * slurmrestd warns if 'set' and 'infinite' are integers instead of booleans.
     * @param array $duration Number object in minutes, see \utils\slurmTimeLimitFromString()
     * @return array Number object with boolean 'set' and 'infinite' keys
     */
    private function _reservation_duration(array $duration) : array {
        return array(
            'set'      => (bool)$duration['set'],
            'infinite' => (bool)$duration['infinite'],
            'number'   => (int)($duration['number'] ?? 0),
        );
    }

    /** @inheritDoc */
    function get_fairshare(?string $user_name) : array {
        $parameters = '';
        if(!empty($user_name)){
            $parameters .= '?users='.$user_name;
        }
        $json = RequestFactory::newRequest()->request_json("shares{$parameters}", 'slurm', static::api_version);
        if (!array_key_exists('shares', $json) || !isset($json['shares']['shares'])) {
            throw new \exceptions\RequestFailedException(
                "Could not retrieve fairshare data. slurmctld may be down.",
                "Response of GET /shares does not contain a 'shares' key. " . $this->_response_debug_info($json)
            );
        }

        $shares = [];
        foreach ($json['shares']['shares'] as $json_shares){
            // If a user name is given, we are not interested in the whole account hierarchy
            if(
                !empty($user_name) && $user_name !== $json_shares['name'] ||
                !empty($user_name) && !in_array('USER', $json_shares['type'])
            )
                continue;

            $share = array(
                'cluster'          => $json_shares['cluster'],     // String
                'parent'           => $json_shares['parent'],      // String
                'partition'        => $json_shares['partition'],   // String
                'name'             => $json_shares['name'],        // String
                'type'             => $json_shares['type'],        // Array of strings
                'shares_normalized'=> $this->_get_number_if_defined($json_shares['shares_normalized'], ''),
                'usage'            => $json_shares['usage'], // int
                // Different from v0.0.40!
                'fairshare_level'  => $this->_get_number_if_defined($json_shares['fairshare']['level'], ''),
                // Different from v0.0.40!
                'fairshare_factor' => $this->_get_number_if_defined($json_shares['fairshare']['factor'], ''),
                'effective_usage'  => $this->_get_number_if_defined($json_shares['effective_usage'], ''),
                'shares'           => $this->_get_number_if_defined($json_shares['shares'], ''),
                'usage_normalized' => $this->_get_number_if_defined($json_shares['usage_normalized'], ''),
                // tres was skipped here

            );
            $shares[] = $share;
        }

        return $shares;
    }

}