<?php

namespace client;
require_once __DIR__ . '/AbstractClient.inc.php';
require_once __DIR__ . '/../exceptions/UnsupportedOperationException.inc.php';

use exceptions\UnsupportedOperationException;

class V0040Client extends AbstractClient {

    const api_version = 'v0.0.40';

    /** @inheritDoc */
    protected function get_nodes(array $job_arr) : string {
        if(isset($job_arr['job_resources']) && isset($job_arr['job_resources']['nodes']))
            return $job_arr['job_resources']['nodes'];
        else
            return "?";
    }

    /** @inheritDoc */
    function get_fairshare(?string $user_name) : array {

        $parameters = '';
        if(!empty($user_name)){
            $parameters .= '?users='.$user_name;
        }
        $response = RequestFactory::newRequest()
            ->request_plain("shares{$parameters}", 'slurm', static::api_version);

        // There is a bug in the v0.0.40 endpoint!
        // Data might look like
        //         "usage_normalized": {
        //          "set": true,
        //          "infinite": false,
        //          "number": 0.0
        //        },
        //        "usage": 0,
        //        "fairshare": {
        //          "factor": 0.62068965517241381,
        //          "level": Infinity
        //        },
        //        "type": [
        //          "USER"
        //        ]
        //      }
        // but Infinity (without quotes) is no correct JSON and json_decode() does not accept it.
        // So we replace it by a string ...
        $body = str_replace('"level": Infinity', '"level": "Infinity"', $response);

        // Decode the JSON response
        $json = json_decode($body, true);

        if (json_last_error() !== JSON_ERROR_NONE) {
            throw new \exceptions\RequestFailedException(
                "Server response could not be interpreted.",
                json_last_error_msg(),
                NULL,
                json_last_error()
            );
        }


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
                // Difference to v0.0.43!
                'fairshare_level'  => $json_shares['fairshare']['level'] ?? '',
                // Difference to v0.0.43!
                'fairshare_factor' => $json_shares['fairshare']['factor'] ?? '',
                'effective_usage'  => $json_shares['effective_usage'] ?? '',
                'shares'           => $this->_get_number_if_defined($json_shares['shares'], ''),
                'usage_normalized' => $this->_get_number_if_defined($json_shares['usage_normalized'], ''),
                // tres was skipped here

            );
            $shares[] = $share;
        }

        return $shares;
    }

    /** @inheritDoc */
    function supports_reservation_management() : bool {
        // v0.0.40 only offers GET /reservations and GET /reservation/{reservation_name}.
        return FALSE;
    }

    /** @inheritDoc */
    function create_reservation(array $reservation) : bool {
        throw new UnsupportedOperationException(
            "Creating reservations is not supported by the REST API version " . static::api_version . ".",
            "create_reservation() called for " . static::api_version
        );
    }

    /** @inheritDoc */
    function update_reservation(string $name, array $changes) : bool {
        throw new UnsupportedOperationException(
            "Modifying reservations is not supported by the REST API version " . static::api_version . ".",
            "update_reservation() called for " . static::api_version
        );
    }

    /** @inheritDoc */
    function delete_reservation(string $name) : bool {
        throw new UnsupportedOperationException(
            "Deleting reservations is not supported by the REST API version " . static::api_version . ".",
            "delete_reservation() called for " . static::api_version
        );
    }
}
