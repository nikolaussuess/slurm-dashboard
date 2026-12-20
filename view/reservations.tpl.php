<?php

namespace view\actions;

use DateTime;
use Exception;
use InvalidArgumentException;
use TemplateLoader;

/**
 * Reservation flags that can be set in the form to add a reservation, grouped by topic, with a short description.
 */
const RESERVATION_FORM_FLAG_GROUPS = [
    'Maintenance' => [
        'MAINT'                  => 'Accounted separately and shown to all users as scheduled maintenance',
    ],
    'Creation' => [
        'IGNORE_JOBS'            => 'Ignore jobs running on the nodes when creating the reservation',
        'OVERLAP'                => 'Allow the reservation to overlap with other reservations',
    ],
    'Job access' => [
        'MAGNETIC'               => 'Jobs of permitted users use the reservation without requesting it explicitly',
        'FLEX'                   => 'Jobs may use resources inside and outside of the reservation',
        'ANY_NODES'              => 'Jobs not using the reservation may use the reserved nodes',
        'NO_HOLD_JOBS_AFTER_END' => 'Do not hold pending jobs of the reservation when it ends',
    ],
    'Nodes' => [
        'REPLACE'                => 'Replace nodes that are allocated to jobs with idle nodes',
    ],
    'Lifetime' => [
        'TIME_FLOAT'             => 'The start time is relative to the current time',
        'PURGE_COMP'             => 'Delete the reservation when its last job has completed',
    ],
];

/**
 * Mutually exclusive flags to repeat a reservation, with a label for the form.
 */
const RESERVATION_REPEAT_FLAGS = [
    'HOURLY'  => 'Hourly',
    'DAILY'   => 'Daily',
    'WEEKDAY' => 'Weekdays (Mon&ndash;Fri)',
    'WEEKEND' => 'Weekends (Sat, Sun)',
    'WEEKLY'  => 'Weekly',
];

/**
 * Checks whether the current user may add or modify reservations via the dashboard.
 * @param \client\Client $dao Client used to check whether the REST API version supports it
 * @return ?string NULL if the current user may manage reservations, otherwise the reason why not
 */
function get_manage_reservations_disabled_reason(\client\Client $dao) : ?string {
    // Privileged users that are no Slurm admins would be rejected by slurmctld anyway.
    if( ! \auth\current_user_is_admin() )
        return "Only Slurm administrators can add, modify or delete reservations.";
    if( ! \client\utils\jwt\JwtAuthentication::is_supported() )
        return "Managing reservations requires JWT authentication, which is not enabled in the configuration.";
    if( ! $dao->supports_reservation_management() )
        return "Managing reservations requires the REST API version v0.0.43 or newer.";
    return NULL;
}

/**
 * Formats the duration between two Unix timestamps in the Slurm format D-HH:MM.
 * @param ?int $start_ts Start of the reservation
 * @param ?int $end_ts End of the reservation
 * @return string Duration as D-HH:MM, or '?' if one of the timestamps is unknown
 */
function format_reservation_duration(?int $start_ts, ?int $end_ts) : string {
    if( $start_ts === NULL || $end_ts === NULL || $end_ts < $start_ts )
        return '?';
    $minutes = intdiv($end_ts - $start_ts, 60);
    return sprintf('%d-%02d:%02d', intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60);
}

/**
 * Formats the end of a reservation compactly without seconds.
 * The date is omitted if the reservation ends on the day it starts.
 * @param ?int $start_ts Start of the reservation
 * @param ?int $end_ts End of the reservation
 * @return string The end, e.g. "18:00" or "2027-02-02 18:00"; '?' if unknown
 */
function format_reservation_end(?int $start_ts, ?int $end_ts) : string {
    if( $end_ts === NULL )
        return '?';
    $same_day = $start_ts !== NULL && date('Y-m-d', $start_ts) === date('Y-m-d', $end_ts);
    return date($same_day ? 'H:i' : 'Y-m-d H:i', $end_ts);
}

/**
 * Renders the flags of a reservation as badges. MAINT comes first and is highlighted.
 * @param array $flags Flags as returned by Client::get_reservations()
 * @return string Rendered HTML; empty if there are no flags
 */
function format_reservation_flags(array $flags) : string {
    usort($flags, fn($a, $b) => ($b === 'MAINT') <=> ($a === 'MAINT'));
    $html = '';
    foreach( $flags as $flag ) {
        $html .= '<span class="badge ' . ($flag === 'MAINT' ? 'badge-maint' : 'bg-secondary-subtle text-body') . ' me-1">'
               . htmlspecialchars($flag, ENT_QUOTES, 'UTF-8') . '</span> ';
    }
    return $html;
}

/**
 * Formats a comma-separated list, shortened to its first entries. The full list is shown as tooltip.
 * @param string $csv Comma-separated list, e.g. of users
 * @param ?\Closure $render Renders an entry as escaped HTML, e.g. link_user(); NULL escapes it.
 *                         A leading "-" (excluded entry) is kept in front of the rendered entry.
 * @param int $max Number of entries that are shown
 * @return string Rendered HTML, e.g. "alice, bob, carol +4"
 */
function format_reservation_short_list(string $csv, ?\Closure $render = NULL, int $max = 3) : string {
    $items = explode(',', $csv);
    $shown = format_reservation_list(implode(',', array_slice($items, 0, $max)), $render);
    if( count($items) <= $max )
        return $shown;
    return '<span title="' . htmlspecialchars(implode(', ', $items), ENT_QUOTES, 'UTF-8') . '">' . $shown
         . ' <span class="badge rounded-pill bg-secondary-subtle text-body">+' . (count($items) - $max) . '</span></span>';
}

/**
 * Formats a comma-separated list.
 * @param string $csv Comma-separated list, e.g. of users
 * @param ?\Closure $render Renders an entry as escaped HTML, e.g. link_user(); NULL escapes it.
 *                         A leading "-" (excluded entry) is kept in front of the rendered entry.
 * @return string Rendered HTML, e.g. "alice, bob"; a dash for an empty list
 */
function format_reservation_list(string $csv, ?\Closure $render = NULL) : string {
    if( $csv === '' )
        return '<span class="text-muted">&ndash;</span>';
    $render ??= fn(string $item) => htmlspecialchars($item, ENT_QUOTES, 'UTF-8');
    return implode(', ', array_map(
        fn(string $item) => str_starts_with($item, '-') ? '-' . $render(substr($item, 1)) : $render($item),
        explode(',', $csv)));
}

/**
 * Renders a button that is either a link or disabled with the reason as tooltip.
 * @param string $label Button label
 * @param string $href Link target if the button is enabled
 * @param string $classes Bootstrap button classes
 * @param ?string $disabled_reason NULL to enable the button, otherwise the reason why it is disabled
 * @return string Rendered HTML
 */
function get_reservation_button(string $label, string $href, string $classes, ?string $disabled_reason) : string {
    if( $disabled_reason === NULL )
        return '<a href="' . $href . '" class="btn ' . $classes . '">' . $label . '</a>';
    // The wrapper shows the reason, since disabled buttons do not receive mouse events.
    return '<span class="d-inline-block" tabindex="0" title="' . htmlspecialchars($disabled_reason, ENT_QUOTES, 'UTF-8') . '">'
         . '<a class="btn ' . $classes . ' disabled" role="button" aria-disabled="true">' . $label . '</a></span>';
}

/**
 * Finds a reservation by its name.
 * @param array $reservations Reservations as returned by Client::get_reservations()
 * @param string $name Name of the reservation
 * @return ?array The reservation, or NULL if there is none with this name
 */
function find_reservation(array $reservations, string $name) : ?array {
    foreach( $reservations as $res ) {
        if( $res['name'] === $name )
            return $res;
    }
    return NULL;
}

/**
 * Renders the state of a reservation, derived from its time window, as a badge.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @return string Rendered HTML
 */
function get_reservation_state_badge(array $reservation) : string {
    if( reservation_is_planned($reservation) )
        return '<span class="badge text-bg-warning">PLANNED</span>';
    if( get_reservation_is_over($reservation) )
        return '<span class="badge text-bg-secondary">ENDED</span>';
    return '<span class="badge text-bg-success">ACTIVE</span>';
}

/**
 * Checks whether a reservation has already ended.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @return bool TRUE if the end is known and in the past
 */
function get_reservation_is_over(array $reservation) : bool {
    return $reservation['end_ts'] !== NULL && $reservation['end_ts'] < time();
}

/**
 * Renders the Edit/Delete dropdown menu for a reservation action button group.
 * @param string $name Name of the reservation used in action URLs
 * @param ?string $disabled_reason NULL to enable the actions, otherwise the reason why they are disabled (shown as tooltip)
 * @return string Rendered HTML for the dropdown menu
 */
function render_reservation_action_dropdown(string $name, ?string $disabled_reason) : string {
    $name_url = urlencode($name);
    $items = [
        ['Edit time', "?action=edit-reservation&amp;name=$name_url", ''],
        ['Delete reservation', "?action=delete-reservation&amp;name=$name_url", ' text-danger'],
    ];

    $html = '<ul class="dropdown-menu dropdown-menu-end">';
    foreach( $items as [$label, $href, $class] ) {
        if( $disabled_reason === NULL )
            $html .= '<li><a class="dropdown-item' . $class . '" href="' . $href . '">' . $label . '</a></li>';
        else
            $html .= '<li><span class="dropdown-item" data-bs-toggle="tooltip" data-bs-placement="left" title="' . htmlspecialchars($disabled_reason, ENT_QUOTES, 'UTF-8') . '">'
                   . '<a class="dropdown-item disabled p-0" href="' . $href . '" aria-disabled="true">' . $label . '</a></span></li>';
    }
    return $html . '</ul>';
}

/**
 * Validates the reservation name given in $_GET['name'] and looks the reservation up.
 * Sets the HTTP status code and reports errors via addError() if the name is invalid or unknown.
 * @param \client\Client $dao Client to query the reservations
 * @return ?array The reservation as returned by Client::get_reservations(), or NULL if the name is invalid or unknown
 * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
 */
function get_requested_reservation(\client\Client $dao) : ?array {
    $name = $_GET['name'] ?? NULL;
    if( !is_string($name) || preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $name) !== 1 ) {
        http_response_code(400);
        addError("No valid reservation name given.");
        return NULL;
    }
    $reservation = find_reservation($dao->get_reservations(), $name);
    if( $reservation === NULL ) {
        // The list is cached for a few seconds, so a reservation that was just created elsewhere may be missing.
        \cache\CacheWrapper::getInstance()->delete("slurm/" . $dao::api_version . "/reservations");
        $reservation = find_reservation($dao->get_reservations(), $name);
    }
    if( $reservation === NULL ) {
        http_response_code(404);
        addError("Reservation <kbd>" . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . "</kbd> does not exist.");
    }
    return $reservation;
}

/**
 * Collects what is needed to check which reservations the logged-in user may use.
 * @param \client\Client $dao Client to query the accounts of the user
 * @return array Array with the keys
 *     'user' (string, name of the logged-in user),
 *     'accounts' (array, account => this account and its ancestors, see Client::get_user_account_lineages()) and
 *     'groups' (?array, names of the Unix groups of the user, or NULL if they cannot be determined).
 */
function get_reservation_viewer(\client\Client $dao) : array {
    $user = $_SESSION['USER'];
    try {
        $accounts = $dao->get_user_account_lineages($user);
    } catch (\exceptions\RequestFailedException $e) {
        // Without accounts, reservations restricted to accounts are just not highlighted.
        log_msg("Could not retrieve the accounts of '$user' to highlight usable reservations: " . $e->getMessage());
        $accounts = [];
    }

    // Groups are only known if the web server resolves the users like the cluster does (e.g. via LDAP).
    $groups = NULL;
    if( function_exists('posix_getpwnam') && ($pw = posix_getpwnam($user)) !== FALSE ) {
        $primary = posix_getgrgid($pw['gid']);
        $groups = $primary !== FALSE ? [$primary['name']] : [];
    }
    return array('user' => $user, 'accounts' => $accounts, 'groups' => $groups);
}

/**
 * Checks whether a user is in a group, either as primary group or as member.
 * @param string $group Name of the Unix group
 * @param array $viewer Viewer as returned by get_reservation_viewer(), with known groups
 * @return bool TRUE if the user is in the group
 */
function viewer_is_in_group(string $group, array $viewer) : bool {
    if( in_array($group, $viewer['groups'], TRUE) )
        return TRUE;
    $gr = posix_getgrnam($group);
    return $gr !== FALSE && in_array($viewer['user'], $gr['members'], TRUE);
}

/**
 * Determines whether the logged-in user may run jobs in a reservation, with the same rules as slurmctld
 * (tested with Slurm 25.05):
 * - Users (or Groups, Slurm does not allow both): the user must be listed (or be a member of a listed group).
 *   A list starting with "-" lists the excluded users instead.
 * - Accounts: one of the user's accounts or one of its ancestors must be listed. A list starting with "-"
 *   lists the excluded accounts instead.
 * - If both are given, both conditions must be met.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @param array $viewer Viewer as returned by get_reservation_viewer()
 * @return ?array NULL if the user cannot use the reservation (or it cannot be determined); otherwise the
 *                accounts the user can use it with, or an empty array if it is not restricted to accounts
 */
function get_reservation_usable_accounts(array $reservation, array $viewer) : ?array {
    $parse = function (string $csv) : array {
        $items = array_values(array_filter(array_map('trim', explode(',', $csv)), fn($item) => $item !== ''));
        $negated = !empty($items) && str_starts_with($items[0], '-');
        return [$negated, array_map(fn($item) => ltrim($item, '-'), $items)];
    };

    if( $reservation['users'] !== '' ) {
        [$negated, $users] = $parse($reservation['users']);
        if( in_array($viewer['user'], $users, TRUE) === $negated )
            return NULL;
    }
    elseif( $reservation['groups'] !== '' ) {
        if( $viewer['groups'] === NULL )
            return NULL;
        [, $groups] = $parse($reservation['groups']);
        if( empty(array_filter($groups, fn($group) => viewer_is_in_group($group, $viewer))) )
            return NULL;
    }

    if( $reservation['accounts'] === '' )
        return [];
    [$negated, $accounts] = $parse($reservation['accounts']);
    $usable = array_keys(array_filter(
        $viewer['accounts'],
        fn($lineage) => empty(array_intersect($lineage, $accounts)) === $negated
    ));
    sort($usable);
    return empty($usable) ? NULL : $usable;
}

/**
 * Renders the badge that marks a reservation the logged-in user can use.
 * @return string Rendered HTML
 */
function get_reservation_usable_badge() : string {
    return '<span class="badge badge-usable" title="You are allowed to run jobs in this reservation.">&#10003; You can use</span>';
}

/**
 * Renders the detail view of a reservation with buttons to modify and delete it.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @param ?string $manage_disabled_reason NULL if the current user may manage reservations, otherwise the reason why not
 * @param array $viewer The logged-in user as returned by get_reservation_viewer(), to show whether they can use it
 * @param array $node_names Names of the existing nodes, to link them; [] shows the names as text
 * @param array $partition_names Names of the existing partitions, to link them; [] shows the names as text
 * @return string Rendered HTML
 */
function get_reservation_details(array $reservation, ?string $manage_disabled_reason, array $viewer, array $node_names, array $partition_names) : string {
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $list = format_reservation_list(...);
    $name_url = urlencode($reservation['name']);

    $rows = [
        'State'      => get_reservation_state_badge($reservation),
        'Start'      => $e($reservation['start_time']),
        'End'        => $e($reservation['end_time']),
        'Duration'   => '<span class="monospaced">' . format_reservation_duration($reservation['start_ts'], $reservation['end_ts']) . '</span>',
        'Nodes'      => '<span class="monospaced">' . link_nodelist($reservation['node_list'], $node_names) . '</span>',
        'Node count' => $reservation['node_count'] ?? '<span class="text-muted">&ndash;</span>',
        'Core count' => $reservation['core_count'] ?? '<span class="text-muted">&ndash;</span>',
        'Partition'  => format_reservation_list($reservation['partition'], fn(string $p) => link_partitions($p, $partition_names)),
        'Users'      => format_reservation_list($reservation['users'], link_user(...)),
        'Accounts'   => format_reservation_list($reservation['accounts'], link_account(...)),
        'Groups'     => $list($reservation['groups']),
        'Features'   => $list($reservation['features']),
        'Licenses'   => $list($reservation['licenses']),
        'TRES'       => $list($reservation['tres']),
        'Flags'      => empty($reservation['flags']) ? '<span class="text-muted">&ndash;</span>' : format_reservation_flags($reservation['flags']),
    ];

    $contents = '<div class="d-flex flex-wrap gap-2 mb-2">'
        . '<a href="?action=reservations" class="btn btn-outline-secondary btn-sm">Back to the reservations</a>'
        . '<span class="ms-auto d-flex gap-2">'
        . get_reservation_button('Edit time', "?action=edit-reservation&amp;name=$name_url", 'btn-outline-primary btn-sm', $manage_disabled_reason)
        . get_reservation_button('Delete reservation', "?action=delete-reservation&amp;name=$name_url", 'btn-outline-danger btn-sm', $manage_disabled_reason)
        . '</span></div>';

    $usable_accounts = get_reservation_is_over($reservation) ? NULL : get_reservation_usable_accounts($reservation, $viewer);
    if( $usable_accounts !== NULL ) {
        $account_option = empty($usable_accounts) ? '' : ' --account=&quot;' . $e($usable_accounts[0]) . '&quot;';
        $contents .= '<div class="alert alert-success" role="status">'
            . '<strong>&#10003; You can use this reservation.</strong> Submit your job with '
            . '<code>sbatch --reservation=&quot;' . $e($reservation['name']) . '&quot;' . $account_option . ' job.sh</code>'
            . ' (also works with <code>srun</code> and <code>salloc</code>).'
            . (empty($usable_accounts) ? ''
                : ' The reservation is restricted to accounts. You can use it with your account'
                  . (count($usable_accounts) === 1 ? ' ' : 's ')
                  . implode(', ', array_map(fn($account) => '<kbd>' . $e($account) . '</kbd>', $usable_accounts)) . ', only.')
            . '</div>';
    }

    $is_maint = in_array('MAINT', $reservation['flags'], TRUE);
    $contents .= '<div class="card mb-3' . ($is_maint ? ' border-maint' : '') . '">'
        . '<div class="card-header fw-semibold">Reservation <span class="monospaced">' . $e($reservation['name']) . '</span>'
        . ($is_maint ? ' <span class="badge badge-maint">&#128295; Maintenance</span>' : '') . '</div>'
        . '<table class="table job-table mb-0"><tbody>';
    foreach( $rows as $label => $value ) {
        $contents .= '<tr><td class="job-label fw-semibold">' . $label . '</td><td>' . $value . '</td></tr>';
    }
    return $contents . '</tbody></table></div>';
}

/**
 * Renders a collapsed explanation of advanced reservations for all users.
 * @return string Rendered HTML
 */
function get_reservations_info() : string {
    return <<<'EOF'
<div class="alert maint-banner info-banner p-0" role="region" aria-label="About advanced reservations">
    <button type="button" class="maint-banner-toggle collapsed" data-bs-toggle="collapse" data-bs-target="#reservation-info" aria-expanded="false" aria-controls="reservation-info">
        <span class="maint-banner-icon" aria-hidden="true">&#8505;&#65039;</span>
        <span class="fw-semibold">What are advanced reservations?</span>
        <span class="maint-banner-chevron ms-auto" aria-hidden="true"></span>
    </button>
    <div class="collapse" id="reservation-info"><div class="maint-banner-body pt-3">
        <p>An advanced reservation sets aside resources of the cluster (whole nodes or a number of nodes/cores) for a fixed time window, so that only the users and accounts listed in the reservation can run jobs on them. Slurm does not start other jobs on reserved nodes if they would still be running when the reservation begins.</p>
        <p>To run a job inside a reservation you are allowed to use, submit it with <code>--reservation="&lt;name&gt;"</code>, e.g. <code>sbatch --reservation="&lt;name&gt;" job.sh</code> (also works with <code>srun</code> and <code>salloc</code>). Jobs without this option do not use the reservation.</p>
        <p>Reservations can repeat (e.g. daily or weekly). Reservations with the flag <strong>MAINT</strong> are maintenance windows: the affected nodes are unavailable for regular jobs during this time. A job is only started before a maintenance if its time limit ends before the maintenance begins, so a shorter time limit (<code>--time</code>) can help your job to start earlier.</p>
        <p>More information: <a href="https://slurm.schedmd.com/reservations.html" target="_blank" rel="noopener">https://slurm.schedmd.com/reservations.html</a></p>
    </div></div>
</div>
EOF;
}

/**
 * Renders the reservation table with buttons to add and modify reservations.
 * @param array $reservations Reservations as returned by Client::get_reservations()
 * @param ?string $manage_disabled_reason NULL if the current user may manage reservations, otherwise the reason why not
 * @param array $viewer The logged-in user as returned by get_reservation_viewer(), to mark reservations they can use
 * @param array $node_names Names of the existing nodes, to link them; [] shows the names as text
 * @param array $partition_names Names of the existing partitions, to link them; [] shows the names as text
 * @return string Rendered HTML
 */
function get_reservations(array $reservations, ?string $manage_disabled_reason, array $viewer, array $node_names, array $partition_names) : string {
    $count = count($reservations);
    $contents = get_reservations_info()
        . '<div class="card mb-3" id="reservation-card">'
        . '<div class="card-header d-flex flex-wrap justify-content-between align-items-center gap-2">'
        . '<span class="fw-semibold">' . $count . ($count === 1 ? ' reservation' : ' reservations') . '</span>'
        . get_reservation_button('+ Add reservation', '?action=add-reservation', 'btn-primary btn-sm', $manage_disabled_reason)
        . '</div>';

    if( $count === 0 ) {
        return $contents . '<div class="card-body text-muted">There are currently no reservations.</div></div>';
    }

    $contents .= <<<EOF
<div class="table-responsive tableFixHead">
    <table class="table align-middle mb-0" id="reservation-table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Start</th>
                <th>Nodes</th>
                <th>Users</th>
                <th rowspan="2">Flags</th>
                <th rowspan="2"><span class="visually-hidden">Actions</span></th>
            </tr>
            <tr>
                <th>State</th>
                <th>End (duration)</th>
                <th>Partition</th>
                <th>Accounts</th>
            </tr>
        </thead>
        <tbody>
EOF;

    $e = fn(?string $s) => htmlspecialchars($s ?? '', ENT_QUOTES, 'UTF-8');
    $none = '<span class="text-muted">&ndash;</span>';
    foreach($reservations as $res) {
        $name_url = urlencode($res['name']);
        $is_maint = in_array('MAINT', $res['flags'], TRUE);

        $partition = implode(' &middot; ', array_map(fn($part) => '<span class="text-nowrap">' . $part . '</span>', array_filter([
            $res['partition'] !== '' ? link_partitions($res['partition'], $partition_names) : NULL,
            $res['node_count'] !== NULL ? $res['node_count'] . ($res['node_count'] === 1 ? ' node' : ' nodes') : NULL,
            $res['core_count'] !== NULL ? $res['core_count'] . ' cores' : NULL,
        ])));

        $accounts = $res['accounts'] !== '' ? format_reservation_short_list($res['accounts'], link_account(...)) : $none;
        if( $res['groups'] !== '' )
            $accounts .= ' <small class="text-muted">Groups:</small> ' . format_reservation_short_list($res['groups']);

        // Maintenance reservations make the nodes unavailable for all users, so they are highlighted.
        // Reservations the user can use get a green edge (next to the orange one of maintenances).
        $usable = !get_reservation_is_over($res) && get_reservation_usable_accounts($res, $viewer) !== NULL;
        $tr_classes = trim(($is_maint ? 'reservation-maint ' : '') . ($usable ? 'reservation-usable' : ''));
        $tr = '<tr' . ($tr_classes !== '' ? ' class="' . $tr_classes . '"' : '')
            . ($is_maint ? ' title="Maintenance: the nodes are unavailable for regular jobs during this reservation."' : '') . '>';

        // First row
        $contents .= $tr;
        $contents .= '<td><a class="fw-semibold" href="?action=reservation&amp;name=' . $name_url . '">' . $e($res['name']) . '</a></td>';
        $contents .= '<td class="text-nowrap">' . ($res['start_ts'] !== NULL ? date('Y-m-d H:i', $res['start_ts']) : '?') . '</td>';
        $contents .= '<td class="monospaced">' . link_nodelist($res['node_list'], $node_names, NODES_SHOWN_IN_TABLES, '?action=reservation&name=' . $name_url) . '</td>';
        $contents .= '<td>' . ($res['users'] !== '' ? format_reservation_short_list($res['users'], link_user(...)) : $none) . '</td>';
        $contents .= '<td rowspan="2" class="reservation-flags">' . format_reservation_flags($res['flags']) . '</td>';
        $contents .= '<td rowspan="2" class="text-end"><div class="btn-group">'
            . '<a href="?action=reservation&amp;name=' . $name_url . '" class="btn btn-sm btn-outline-primary">Details</a>'
            . '<button type="button" class="btn btn-sm btn-outline-secondary dropdown-toggle dropdown-toggle-split"'
            . ' data-bs-toggle="dropdown" aria-expanded="false"><span class="visually-hidden">Toggle Dropdown</span></button>'
            . render_reservation_action_dropdown($res['name'], $manage_disabled_reason)
            . '</div></td>';
        $contents .= '</tr>';

        // Second row
        $contents .= $tr;
        $contents .= '<td><div class="d-flex flex-wrap gap-1">' . get_reservation_state_badge($res)
            . ($is_maint ? '<span class="badge badge-maint">&#128295; Maintenance</span>' : '')
            . ($usable ? get_reservation_usable_badge() : '') . '</div></td>';
        $contents .= '<td><span class="text-nowrap">' . format_reservation_end($res['start_ts'], $res['end_ts']) . '</span>'
            . ' <small class="text-muted monospaced text-nowrap">(' . format_reservation_duration($res['start_ts'], $res['end_ts']) . ')</small></td>';
        $contents .= '<td><small>' . ($partition !== '' ? $partition : $none) . '</small></td>';
        $contents .= '<td>' . $accounts . '</td>';
        $contents .= '</tr>';
    }

    $contents .= <<<EOF
        </tbody>
    </table>
</div>
</div>
EOF;

    return $contents;
}

/**
 * Reads a trimmed string from $_POST.
 * @param string $key Name of the form field
 * @return string The trimmed value, or '' if absent or not a string
 */
function _reservation_post_string(string $key) : string {
    return is_string($_POST[$key] ?? NULL) ? trim($_POST[$key]) : '';
}

/**
 * Validates the end of a reservation, given either as end time or as duration.
 * Validation errors are reported via addError().
 * @param string $mode 'end_time' or 'duration', i.e. the field that should be used
 * @param string $end_time Raw value of the end time field (datetime-local)
 * @param string $duration Raw value of the duration field (D-HH:MM or infinite)
 * @param ?int $start_ts Start of the reservation to check the end time against, or NULL to skip the check
 * @return ?array Array with the keys 'end_time' (?int) and 'duration' (?array, slurmrestd number object in minutes),
 *                exactly one of them set; NULL if the input is invalid.
 */
function evaluate_reservation_end(string $mode, string $end_time, string $duration, ?int $start_ts) : ?array {
    if( $mode === 'duration' ) {
        try {
            return array('end_time' => NULL, 'duration' => \utils\slurmTimeLimitFromString($duration));
        } catch (InvalidArgumentException $e) {
            addError("Invalid duration. Use the format <kbd>D-HH:MM</kbd> or <kbd>infinite</kbd>.");
            return NULL;
        }
    }

    if( $end_time === '' ) {
        addError("End time is required.");
        return NULL;
    }
    try {
        $end_ts = (new DateTime($end_time))->getTimestamp();
    } catch (Exception $e) {
        addError("End time is invalid.");
        return NULL;
    }
    if( $start_ts !== NULL && $end_ts <= $start_ts ) {
        addError("The end time must be after the start time.");
        return NULL;
    }
    return array('end_time' => $end_ts, 'duration' => NULL);
}

/**
 * Reads and validates the submitted form to add a reservation (reads $_POST).
 * Validation errors are reported via addError().
 * @return array Array with the keys
 *     'values' (raw form values for repopulating the form) and
 *     'reservation' (data for Client::create_reservation(), or NULL if the form is invalid).
 */
function get_reservation_form_evaluation() : array {
    $array_post = fn(string $key) => array_values(array_filter(
        array_map('trim', is_array($_POST[$key] ?? NULL) ? array_filter($_POST[$key], 'is_string') : []),
        fn($v) => $v !== ''
    ));

    $values = array(
        'name'       => _reservation_post_string('name'),
        'start_time' => _reservation_post_string('start_time'),
        'end_mode'   => _reservation_post_string('end_mode') === 'duration' ? 'duration' : 'end_time',
        'end_time'   => _reservation_post_string('end_time'),
        'duration'   => _reservation_post_string('duration'),
        'node_list'  => _reservation_post_string('node_list'),
        'node_count' => _reservation_post_string('node_count'),
        'partition'  => _reservation_post_string('partition'),
        'users'      => $array_post('users'),
        'accounts'   => $array_post('accounts'),
        'flags'      => array_values(array_intersect($array_post('flags'), array_keys(array_merge(...array_values(RESERVATION_FORM_FLAG_GROUPS))))),
        'repeat'     => array_key_exists(_reservation_post_string('repeat'), RESERVATION_REPEAT_FLAGS) ? _reservation_post_string('repeat') : '',
        'comment'    => _reservation_post_string('comment'),
    );

    $valid = TRUE;
    $reservation = array(
        'name'       => $values['name'],
        'start_time' => NULL,
        'node_list'  => $values['node_list'],
        'node_count' => NULL,
        'partition'  => $values['partition'],
        'users'      => $values['users'],
        'accounts'   => $values['accounts'],
        'flags'      => $values['repeat'] === '' ? $values['flags'] : [...$values['flags'], $values['repeat']],
        'comment'    => $values['comment'],
    );

    if( $values['name'] === '' ) {
        addError("A reservation name is required.");
        $valid = FALSE;
    }
    elseif( preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $values['name']) !== 1 ) {
        addError("Invalid reservation name. Allowed are letters, digits, <kbd>_</kbd>, <kbd>.</kbd> and <kbd>-</kbd>.");
        $valid = FALSE;
    }

    if( $values['start_time'] === '' ) {
        addError("Start time is required.");
        $valid = FALSE;
    }
    else {
        try {
            $reservation['start_time'] = (new DateTime($values['start_time']))->getTimestamp();
        } catch (Exception $e) {
            addError("Start time is invalid.");
            $valid = FALSE;
        }
    }

    $end = evaluate_reservation_end($values['end_mode'], $values['end_time'], $values['duration'], $reservation['start_time']);
    if( $end === NULL )
        $valid = FALSE;
    else
        $reservation += $end;

    if( $values['node_list'] !== '' && preg_match('/^[A-Za-z0-9_.,\[\]-]+$/', $values['node_list']) !== 1 ) {
        addError("Invalid node list. Use e.g. <kbd>node[01-04],gpu01</kbd> or <kbd>ALL</kbd>.");
        $valid = FALSE;
    }
    if( $values['node_count'] !== '' ) {
        if( !ctype_digit($values['node_count']) || (int)$values['node_count'] < 1 ) {
            addError("The node count must be a positive integer.");
            $valid = FALSE;
        }
        else {
            $reservation['node_count'] = (int)$values['node_count'];
        }
    }
    if( $values['node_list'] === '' && $values['node_count'] === '' ) {
        addError("Please specify a node list or a node count.");
        $valid = FALSE;
    }

    if( empty($values['users']) && empty($values['accounts']) ) {
        addError("Please select at least one user or account.");
        $valid = FALSE;
    }

    return array(
        'values'      => $values,
        'reservation' => $valid ? $reservation : NULL,
    );
}

/**
 * Sets the template parameters of the end time/duration switch shared by both reservation forms.
 * @param TemplateLoader $builder Template to set the parameters in
 * @param string $mode 'end_time' or 'duration', i.e. the selected field
 * @param string $end_time Value of the end time field
 * @param string $duration Value of the duration field
 * @return TemplateLoader The same template
 */
function set_reservation_end_params(TemplateLoader $builder, string $mode, string $end_time, string $duration) : TemplateLoader {
    return $builder
        ->setParam("END_MODE_END_TIME", $mode === 'duration' ? '' : ' checked')
        ->setParam("END_MODE_DURATION", $mode === 'duration' ? ' checked' : '')
        ->setParam("END_TIME", htmlspecialchars($end_time, ENT_QUOTES, 'UTF-8'))
        ->setParam("DURATION", htmlspecialchars($duration, ENT_QUOTES, 'UTF-8'));
}

/**
 * Renders the form to add a new reservation.
 * @param array $values Form values to prefill, as in get_reservation_form_evaluation()['values']; empty for a new form
 * @param array $users Usernames as returned by Client::get_users_list()
 * @param array $accounts Account names as returned by Client::get_account_list()
 * @param array $partitions Partition names as returned by Client::get_partition_list()
 * @return string Rendered HTML
 */
function get_reservation_form(array $values, array $users, array $accounts, array $partitions) : string {
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    $build_options = function (array $options, array $selected) use ($e) : string {
        $selected = array_flip($selected);
        $html = '';
        foreach( $options as $option ) {
            $html .= '<option value="' . $e($option) . '"' . (isset($selected[$option]) ? ' selected' : '') . '>' . $e($option) . '</option>';
        }
        return $html;
    };

    $partition_options = '<option value="">(default partition)</option>';
    foreach( $partitions as $partition ) {
        $partition_options .= '<option value="' . $e($partition) . '"' . (($values['partition'] ?? '') === $partition ? ' selected' : '') . '>' . $e($partition) . '</option>';
    }

    $flag_groups = '';
    foreach( RESERVATION_FORM_FLAG_GROUPS as $group => $flags ) {
        $flag_groups .= '<div class="col-md-6 col-xl-4"><h3 class="h6 text-muted text-uppercase small mb-2">' . $group . '</h3>';
        foreach( $flags as $flag => $description ) {
            $id = 'flag_' . strtolower($flag);
            $flag_groups .= '<div class="form-check form-switch mb-2">'
                . '<input class="form-check-input" type="checkbox" role="switch" name="flags[]" value="' . $flag . '" id="' . $id . '"'
                . (in_array($flag, $values['flags'] ?? [], TRUE) ? ' checked' : '') . '>'
                . '<label class="form-check-label" for="' . $id . '"><span class="monospaced">' . $flag . '</span>'
                . '<br><small class="text-muted">' . $e($description) . '</small></label>'
                . '</div>';
        }
        $flag_groups .= '</div>';
    }

    // Repetition: the flags exclude each other, so they are offered as radio buttons.
    $repeat_options = '';
    foreach( ['' => 'No repetition'] + RESERVATION_REPEAT_FLAGS as $flag => $label ) {
        $id = 'repeat_' . ($flag === '' ? 'none' : strtolower($flag));
        $repeat_options .= '<input type="radio" class="btn-check" name="repeat" value="' . $flag . '" id="' . $id . '"'
            . (($values['repeat'] ?? '') === $flag ? ' checked' : '') . '>'
            . '<label class="btn btn-outline-secondary btn-sm" for="' . $id . '">' . $label . '</label>';
    }


    // Default: tomorrow, 08:00 to 18:00
    return set_reservation_end_params(
        (new TemplateLoader("add_reservation_form.html"))
            ->setParam("CSRF_TOKEN", \auth\get_csrf_token())
            ->setParam("NAME", $e($values['name'] ?? ''))
            ->setParam("START_TIME", $e($values['start_time'] ?? date('Y-m-d\T08:00', strtotime('tomorrow'))))
            ->setParam("NODE_LIST", $e($values['node_list'] ?? ''))
            ->setParam("NODE_COUNT", $e($values['node_count'] ?? ''))
            ->setParam("PARTITION_SELECTS", $partition_options)
            ->setParam("USER_SELECTS", $build_options(array_diff($users, ['root']), $values['users'] ?? []))
            ->setParam("ACCOUNT_SELECTS", $build_options($accounts, $values['accounts'] ?? []))
            ->setParam("FLAG_GROUPS", $flag_groups)
            ->setParam("REPEAT_OPTIONS", $repeat_options)
            ->setParam("COMMENT", $e($values['comment'] ?? '')),
        $values['end_mode'] ?? 'end_time',
        $values['end_time'] ?? date('Y-m-d\T18:00', strtotime('tomorrow')),
        $values['duration'] ?? ''
    )->build();
}

/**
 * Checks whether a reservation has not started yet, so that its start time can still be changed.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @return bool TRUE if the start time is known and in the future, FALSE otherwise
 */
function reservation_is_planned(array $reservation) : bool {
    return $reservation['start_ts'] !== NULL && $reservation['start_ts'] > time();
}

/**
 * Reads and validates the submitted form to modify the time window of a reservation (reads $_POST).
 * The start time is only evaluated if the reservation has not started yet, and only sent if it was changed.
 * Validation errors are reported via addError().
 * @param array $reservation The reservation to modify, as returned by Client::get_reservations()
 * @return array Array with the keys
 *     'values' (raw form values for repopulating the form) and
 *     'changes' (data for Client::update_reservation(), or NULL if the form is invalid).
 */
function get_edit_reservation_form_evaluation(array $reservation) : array {
    $values = array(
        'start_time' => _reservation_post_string('start_time'),
        'end_mode'   => _reservation_post_string('end_mode') === 'duration' ? 'duration' : 'end_time',
        'end_time'   => _reservation_post_string('end_time'),
        'duration'   => _reservation_post_string('duration'),
    );

    $start_ts = $reservation['start_ts'];
    $start_changed = FALSE;
    if( reservation_is_planned($reservation) && $values['start_time'] !== '' ) {
        try {
            $new_start_ts = (new DateTime($values['start_time']))->getTimestamp();
        } catch (Exception $e) {
            addError("Start time is invalid.");
            return array('values' => $values, 'changes' => NULL);
        }
        // The form has minute precision, so compare minutes only to detect an unchanged start.
        if( intdiv($new_start_ts, 60) !== intdiv($start_ts, 60) ) {
            if( $new_start_ts <= time() ) {
                addError("The new start time must be in the future.");
                return array('values' => $values, 'changes' => NULL);
            }
            $start_ts = $new_start_ts;
            $start_changed = TRUE;
        }
    }

    $changes = evaluate_reservation_end($values['end_mode'], $values['end_time'], $values['duration'], $start_ts);
    if( $changes !== NULL && $start_changed )
        $changes['start_time'] = $start_ts;

    return array('values' => $values, 'changes' => $changes);
}

/**
 * Renders the form to modify the time window of a reservation.
 * The start time is only editable if the reservation has not started yet.
 * @param array $reservation The reservation to modify, as returned by Client::get_reservations()
 * @param array $values Form values to prefill, as in get_edit_reservation_form_evaluation()['values']; empty for the current values
 * @return string Rendered HTML
 */
function get_edit_reservation_form(array $reservation, array $values) : string {
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');
    $current_duration = format_reservation_duration($reservation['start_ts'], $reservation['end_ts']);

    if( reservation_is_planned($reservation) ) {
        $start_field = '<label for="start_time" class="form-label">Start</label>'
            . '<input type="datetime-local" class="form-control" id="start_time" name="start_time" value="'
            . $e($values['start_time'] ?? date('Y-m-d\TH:i', $reservation['start_ts'])) . '">'
            . '<div class="form-text">Can only be changed until the reservation starts.</div>';
    }
    else {
        $start_field = '<span class="form-label d-block">Start</span>'
            . '<p class="form-control-plaintext mb-0">' . $e($reservation['start_time']) . '</p>'
            . '<div class="form-text">The reservation has already started.</div>';
    }

    return set_reservation_end_params(
        (new TemplateLoader("edit_reservation_form.html"))
            ->setParam("CSRF_TOKEN", \auth\get_csrf_token())
            ->setParam("NAME", $e($reservation['name']))
            ->setParam("NAME_URL", urlencode($reservation['name']))
            ->setParam("START_TIME", $e($reservation['start_time']))
            ->setParam("START_FIELD", $start_field)
            ->setParam("CURRENT_END_TIME", $e($reservation['end_time']))
            ->setParam("CURRENT_DURATION", $current_duration)
            ->setParam("NODE_LIST", $e($reservation['node_list']))
            ->setParam("FLAGS", format_reservation_flags($reservation['flags'])),
        $values['end_mode'] ?? 'end_time',
        $values['end_time'] ?? ($reservation['end_ts'] !== NULL ? date('Y-m-d\TH:i', $reservation['end_ts']) : ''),
        $values['duration'] ?? ($current_duration !== '?' ? $current_duration : '')
    )->build();
}

/**
 * Renders the confirmation dialog to delete a reservation.
 * @param array $reservation The reservation to delete, as returned by Client::get_reservations()
 * @return string Rendered HTML
 */
function get_delete_reservation_modal(array $reservation) : string {
    $e = fn(string $s) => htmlspecialchars($s, ENT_QUOTES, 'UTF-8');

    // Tested with Slurm 25.05: slurmctld refuses to delete a reservation that is used by pending or running jobs.
    $warnings = ['Slurm refuses to delete a reservation that is still used by jobs. Cancel these jobs or move them out of the reservation first.'];
    if( in_array('MAINT', $reservation['flags'], TRUE) )
        $warnings[] = 'This is a maintenance reservation. Deleting it allows regular jobs on the nodes again.';

    return (new TemplateLoader("modal_reservation_delete.html"))
        ->setParam("CSRF_TOKEN", \auth\get_csrf_token())
        ->setParam("NAME", $e($reservation['name']))
        ->setParam("NAME_URL", urlencode($reservation['name']))
        ->setParam("STATE", get_reservation_state_badge($reservation))
        ->setParam("START_TIME", $e($reservation['start_time']))
        ->setParam("END_TIME", $e($reservation['end_time']))
        ->setParam("NODE_LIST", $e($reservation['node_list']))
        ->setParam("FLAGS", format_reservation_flags($reservation['flags']))
        ->setParam("WARNING", empty($warnings) ? '' : '<div class="alert alert-warning mt-3 mb-0">' . implode('<br>', $warnings) . '</div>')
        ->build();
}
