<?php

namespace auth {

    require_once __DIR__ . "/auth.inc.php";
    require_once __DIR__ . "/../exceptions/AuthenticationError.php";
    require_once __DIR__ . "/../exceptions/ConfigurationError.inc.php";
    require_once __DIR__ . "/../cache/CacheWrapper.inc.php";

    use exceptions\AuthenticationError;
    use exceptions\ConfigurationError;

    /**
     * Authentication via LDAP.
     */
    class LDAP implements AuthenticationMethod {
        public const METHOD_NAME = 'ldap';

        private mixed $ldapConn;

        public static function is_supported(): bool {
            // LDAP functions must be available
            if (!function_exists("ldap_connect") || !function_exists("ldap_bind")) {
                return FALSE;
            }

            if (config('LDAP_URI') == TO_BE_REPLACED ||
                config('LDAP_BASE') == TO_BE_REPLACED ||
                config('LDAP_ADMIN_USER') == TO_BE_REPLACED ||
                config('LDAP_ADMIN_PASSWORD') == TO_BE_REPLACED) {
                return FALSE;
            }

            return TRUE;
        }

        /**
         * Starts TLS on an unencrypted LDAP connection. Fails closed: without TLS, the admin bind password
         * and the user's password would be sent in cleartext.
         * @param \LDAP\Connection $ldap_conn Connection as returned by ldap_connect()
         * @throws AuthenticationError If StartTLS fails
         */
        private static function start_tls(\LDAP\Connection $ldap_conn): void {
            // An ldaps:// connection is already encrypted, StartTLS would fail on it
            if (str_starts_with(strtolower(config('LDAP_URI')), 'ldaps://'))
                return;

            // @ prevents the global error handler from turning the warning into a generic ErrorException
            if (!@ldap_start_tls($ldap_conn)) {
                throw new AuthenticationError(
                    "LDAP ERROR: Could not establish an encrypted connection to the LDAP server.",
                    'ldap_start_tls() failed: ' . ldap_error($ldap_conn)
                );
            }
        }

        /**
         * Combines a search filter with the configured LDAP_USER_FILTER (AND), so that only users matching
         * it are found.
         * @param string $filter Search filter, e.g. "(uid=johndoe)"
         * @throws ConfigurationError If LDAP_USER_FILTER is not a parenthesized filter with balanced parentheses
         * @return string The combined filter, or $filter unchanged if LDAP_USER_FILTER is empty
         */
        private static function with_user_filter(string $filter): string {
            $user_filter = trim(config('LDAP_USER_FILTER'));
            if ($user_filter === '')
                return $filter;

            // Literal parentheses in values are escaped as \28 and \29, so every ( and ) is structural.
            $depth = 0;
            $balanced = str_starts_with($user_filter, '(') && str_ends_with($user_filter, ')');
            foreach (str_split($user_filter) as $char) {
                if ($char === '(')
                    $depth++;
                elseif ($char === ')')
                    $depth--;
                if ($depth < 0)
                    $balanced = FALSE;
            }
            if (!$balanced || $depth !== 0) {
                throw new ConfigurationError(
                    "Invalid LDAP user filter.",
                    "LDAP_USER_FILTER must be enclosed in parentheses and have balanced parentheses, got: " . $user_filter,
                    "Wrong configuration: <kbd>LDAP_USER_FILTER</kbd> is invalid."
                );
            }
            return "(&$user_filter$filter)";
        }

        /**
         * @param string $username Username to be checked
         * @param string $password Password
         * @throws AuthenticationError in case of an (internal) LDAP error
         * @throws ConfigurationError If LDAP_USER_FILTER is invalid
         * @return bool TRUE if authentication was successful, FALSE otherwise
         */
        public static function login(string $username, string $password): bool {
            $ldapConn = ldap_connect(config('LDAP_URI'));
            if (!$ldapConn) {
                throw new AuthenticationError(
                    "LDAP ERROR: Could not connect to LDAP server.",
                    '$ldapConn is NULL'
                );
            }

            // Prevent LDAP injection
            if( \auth\validate_username($username) !== TRUE ){
                addError("Invalid username.");
                return FALSE;
            }

            ldap_set_option($ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($ldapConn, LDAP_OPT_REFERRALS, 0);
            self::start_tls($ldapConn);


            $ldap_dn = 'cn=' . config('LDAP_ADMIN_USER') . ',' . config('LDAP_BASE');
            $ldap_password = config('LDAP_ADMIN_PASSWORD');

            $login_ok = FALSE;

            // Bind to the LDAP server
            if (@ldap_bind($ldapConn, $ldap_dn, $ldap_password)) {
                // Search for the user
                $escaped_username = ldap_escape($username, '', LDAP_ESCAPE_FILTER);
                $filter = self::with_user_filter("(uid=$escaped_username)");
                $result = ldap_search($ldapConn, config('LDAP_BASE'), $filter);
                $entries = ldap_get_entries($ldapConn, $result);

                if ($entries['count'] > 0) {
                    // User found, try to bind with user's credentials
                    $user_dn = $entries[0]['dn'];
                    if (@ldap_bind($ldapConn, $user_dn, $password)) {
                        addSuccess('Authentication successful!');
                        $login_ok = TRUE;
                    } else {
                        addError('LDAP: Invalid credentials.');
                        $login_ok = FALSE;
                    }
                } else {
                    addError('User not found. Do you have a cs Account?');
                    $login_ok = FALSE;
                }
            } else {
                ldap_unbind($ldapConn);
                throw new AuthenticationError('LDAP ERROR: Failed to bind as admin.');
            }

            ldap_unbind($ldapConn);
            return $login_ok;
        }

        /**
         * @throws AuthenticationError If LDAP is not supported or the connection cannot be established
         */
        function __construct() {

            if(! self::is_supported() ){
                throw new AuthenticationError("LDAP not supported on this server!");
            }

            $this->ldapConn = ldap_connect(config('LDAP_URI'));
            if (!$this->ldapConn) {
                throw new AuthenticationError(
                    "Could not connect to LDAP server.",
                    '$this->ldapConn is NULL',
                    NULL,
                    403
                );
            }

            ldap_set_option($this->ldapConn, LDAP_OPT_PROTOCOL_VERSION, 3);
            ldap_set_option($this->ldapConn, LDAP_OPT_REFERRALS, 0);
            self::start_tls($this->ldapConn);


            $ldap_dn = 'cn=' . config('LDAP_ADMIN_USER') . ',' . config('LDAP_BASE');
            $ldap_password = config('LDAP_ADMIN_PASSWORD');

            // Bind to the LDAP server
            if (! @ldap_bind($this->ldapConn, $ldap_dn, $ldap_password)) {
                throw new AuthenticationError(
                    'LDAP ERROR: Failed to bind as admin.',
                    'ldap_bind() as admin user failed',
                    NULL,
                    403
                );
            }
        }

        function get_data_for_user(string $uid): array {

            // Prevent LDAP injection
            if( \auth\validate_username($uid) !== TRUE ){
                addError("Invalid username.");
                return array();
            }

            $escaped_uid = ldap_escape($uid, '', LDAP_ESCAPE_FILTER);
            $filter = self::with_user_filter("(uid=$escaped_uid)");
            $attributes = ["uid", "displayName", "department", "departmentNumber", "mail", "telephoneNumber"];

            $cache = \cache\CacheWrapper::getInstance();
            $cache_key = "ldap" . '/' . $filter;
            if ($cache->exists($cache_key))
                return $cache->get($cache_key);

            $result = ldap_search($this->ldapConn, config('LDAP_BASE'), $filter, $attributes, 0, 1);
            if ($result === FALSE) {
                addError("Error in ldap_search");
                return array();
            }
            $entries = ldap_get_entries($this->ldapConn, $result);

            $cache->set($cache_key, $entries, 600);

            return $entries;
        }

        /**
         * Searches users whose uid starts with $query or whose display name contains it, e.g. for
         * username suggestions.
         * @param string $query Search text; LDAP special characters are escaped.
         * @param array $exclude Uids to leave out of the result, e.g. existing Slurm users.
         * @param int $limit Maximum number of users to return.
         * @return array List of ['uid' => ..., 'name' => display name or ''], sorted by uid.
         *               Uids that are not valid Unix usernames are left out.
         * @throws AuthenticationError If the LDAP search fails
         * @throws ConfigurationError If LDAP_USER_FILTER is invalid
         */
        function search_usernames(string $query, array $exclude, int $limit): array {
            $escaped_query = ldap_escape($query, '', LDAP_ESCAPE_FILTER);
            $filter = self::with_user_filter("(|(uid=$escaped_query*)(displayName=*$escaped_query*))");

            // Ask for more entries than needed, as excluded users are only dropped afterwards.
            // @ suppresses the "Partial search results returned: Sizelimit exceeded" warning.
            $result = @ldap_search($this->ldapConn, config('LDAP_BASE'), $filter, ["uid", "displayName"],
                0, $limit + count($exclude));
            if ($result === FALSE) {
                throw new AuthenticationError(
                    "LDAP ERROR: Could not search users.",
                    'ldap_search() failed: ' . ldap_error($this->ldapConn)
                );
            }

            $users = array();
            $entries = ldap_get_entries($this->ldapConn, $result);
            for ($i = 0; $i < $entries['count']; $i++) {
                $uid = $entries[$i]['uid'][0] ?? '';
                if (\auth\validate_username($uid) && !in_array($uid, $exclude, TRUE))
                    $users[$uid] = ['uid' => $uid, 'name' => $entries[$i]['displayname'][0] ?? ''];
            }

            ksort($users);
            return array_slice(array_values($users), 0, $limit);
        }

        function __destruct(){
            ldap_unbind($this->ldapConn);
        }
    }

}
