<?php
namespace view\maintenances;

use DateTime;
use DateTimeZone;

/**
 * Reservation flags that repeat a reservation.
 */
const REPETITION_FLAGS = ['HOURLY', 'DAILY', 'WEEKDAY', 'WEEKEND', 'WEEKLY'];

/**
 * Maximum number of dates that are listed per maintenance in the banner.
 */
const MAX_LISTED_OCCURRENCES = 10;

/**
 * Returns the repetition flag of a reservation.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @return ?string One of REPETITION_FLAGS, or NULL if the reservation is not repeated
 */
function get_repetition(array $reservation) : ?string {
    foreach( REPETITION_FLAGS as $flag ) {
        if( in_array($flag, $reservation['flags'], TRUE) )
            return $flag;
    }
    return NULL;
}

/**
 * Computes the start of the following occurrence of a repeated reservation in the same way as
 * slurmctld does when a repeated reservation has ended (_advance_resv_time() in src/slurmctld/reservation.c).
 * @param int $start_ts Start of the current occurrence
 * @param string $repetition One of REPETITION_FLAGS
 * @return int Start of the following occurrence
 */
function get_next_occurrence_start(int $start_ts, string $repetition) : int {
    if( $repetition === 'HOURLY' )
        return $start_ts + 3600;

    $weekday = (int)date('w', $start_ts); // 0 = Sunday, 6 = Saturday
    $days = match($repetition) {
        'DAILY'   => 1,
        'WEEKDAY' => $weekday === 5 ? 3 : ($weekday === 6 ? 2 : 1),   // Friday and Saturday continue on Monday
        'WEEKEND' => $weekday === 6 ? 1 : ($weekday === 0 ? 6 : 6 - $weekday),
        'WEEKLY'  => 7,
    };
    // Days are added to the local date, so the time of day stays the same when daylight saving time changes.
    return (new DateTime('@' . $start_ts))
        ->setTimezone(new DateTimeZone(date_default_timezone_get()))
        ->modify("+$days days")
        ->getTimestamp();
}

/**
 * Lists the occurrences of a reservation that overlap with a time window.
 * Slurm only stores the current (or next) occurrence of a repeated reservation, the following ones are computed.
 * @param array $reservation Reservation as returned by Client::get_reservations()
 * @param int $from Start of the time window, usually now
 * @param int $until End of the time window
 * @return array List of [start, end] pairs as Unix timestamps; empty if the start or end of the reservation is unknown
 */
function get_occurrences(array $reservation, int $from, int $until) : array {
    if( $reservation['start_ts'] === NULL || $reservation['end_ts'] === NULL )
        return [];

    $duration = $reservation['end_ts'] - $reservation['start_ts'];
    $repetition = get_repetition($reservation);
    $occurrences = [];
    // The limit only guards against endless loops; HOURLY results in about 744 occurrences per month.
    for( $start = $reservation['start_ts'], $i = 0; $start < $until && $i < 2000; $i++ ) {
        if( $start + $duration > $from )
            $occurrences[] = [$start, $start + $duration];
        if( $repetition === NULL )
            break;
        $start = get_next_occurrence_start($start, $repetition);
    }
    return $occurrences;
}

/**
 * Formats a duration in words, e.g. "2 hours 30 minutes".
 * @param int $seconds Duration in seconds
 * @return string Duration in days, hours and minutes; "0 minutes" for durations below one minute
 */
function format_duration_words(int $seconds) : string {
    $minutes = intdiv($seconds, 60);
    $parts = [];
    foreach( ['day' => 1440, 'hour' => 60, 'minute' => 1] as $unit => $unit_minutes ) {
        $count = intdiv($minutes, $unit_minutes);
        $minutes %= $unit_minutes;
        if( $count > 0 )
            $parts[] = $count . ' ' . $unit . ($count === 1 ? '' : 's');
    }
    return empty($parts) ? '0 minutes' : implode(' ', $parts);
}

/**
 * Describes when a repeated reservation takes place, e.g. "every Sunday from 18:00 to 19:00".
 * @param array $reservation Reservation as returned by Client::get_reservations(), with known start and end
 * @param string $repetition One of REPETITION_FLAGS
 * @return string Description of the pattern
 */
function format_repetition_pattern(array $reservation, string $repetition) : string {
    $start = $reservation['start_ts'];
    $end = $reservation['end_ts'];

    if( $repetition === 'HOURLY' )
        return 'every hour at :' . date('i', $start) . ' for ' . format_duration_words($end - $start);

    if( $end - $start >= 86400 )
        $time = 'from ' . date('H:i', $start) . ' for ' . format_duration_words($end - $start);
    elseif( date('Y-m-d', $start) !== date('Y-m-d', $end) )
        $time = 'from ' . date('H:i', $start) . ' to ' . date('H:i', $end) . ' (next day)';
    else
        $time = 'from ' . date('H:i', $start) . ' to ' . date('H:i', $end);

    return match($repetition) {
        'DAILY'   => 'every day',
        'WEEKDAY' => 'every weekday (Monday to Friday)',
        'WEEKEND' => 'every Saturday and Sunday',
        'WEEKLY'  => 'every ' . date('l', $start),
    } . ' ' . $time;
}

/**
 * Formats one occurrence of a maintenance, e.g. "Sunday, 2026-12-20, 18:00 – 19:00".
 * @param int $start Start of the occurrence
 * @param int $end End of the occurrence
 * @param int $now Current time, to mark an occurrence in progress
 * @param bool $short_weekday Whether to abbreviate the weekday ("Sun" instead of "Sunday"), e.g. in badges
 * @return string Rendered HTML
 */
function format_occurrence(int $start, int $end, int $now, bool $short_weekday = FALSE) : string {
    $date_format = ($short_weekday ? 'D' : 'l') . ', Y-m-d, H:i';
    $same_day = date('Y-m-d', $start) === date('Y-m-d', $end);
    if( $start <= $now )
        return 'in progress until ' . date($same_day && date('Y-m-d', $now) === date('Y-m-d', $end) ? 'H:i' : $date_format, $end);
    return date($date_format, $start) . ' &ndash; ' . date($same_day ? 'H:i' : $date_format, $end);
}

/**
 * Renders one occurrence as a badge; an occurrence in progress is highlighted.
 * @param int $start Start of the occurrence
 * @param int $end End of the occurrence
 * @param int $now Current time
 * @return string Rendered HTML
 */
function render_occurrence_badge(int $start, int $end, int $now) : string {
    return '<span class="badge ' . ($start <= $now ? 'badge-maint' : 'maint-date') . '">' . format_occurrence($start, $end, $now, TRUE) . '</span>';
}

/**
 * Renders the scheduled maintenances banner with all maintenances that take place within the next month.
 * The banner is collapsed and only shows the next maintenance; the details list every maintenance with its
 * pattern (if repeated) and its dates in this period.
 * @param array $maintenances Maintenance reservations as returned by Client::get_maintenances()
 * @param array $node_names Names of the existing nodes, to link them in the details; [] shows the names as text
 * @return string Rendered HTML; empty if there is no maintenance within the next month
 */
function get_maintenances(array $maintenances, array $node_names) : string {
    $now = time();
    $until = (new DateTime('@' . $now))->setTimezone(new DateTimeZone(date_default_timezone_get()))->modify('+1 month')->getTimestamp();

    $items = [];
    foreach( $maintenances as $maintenance ) {
        $occurrences = get_occurrences($maintenance, $now, $until);
        if( empty($occurrences) )
            continue;

        $nodes = $maintenance['node_list'] !== ''
            ? '<span class="monospaced">' . htmlspecialchars($maintenance['node_list'], ENT_QUOTES, 'UTF-8') . '</span>'
            : '(any)';
        $repetition = get_repetition($maintenance);
        [$first_start, $first_end] = $occurrences[0];

        if( $repetition === NULL ) {
            $when = $first_start <= $now
                ? '<span class="badge badge-maint">now</span> until ' . date(date('Y-m-d', $now) === date('Y-m-d', $first_end) ? 'H:i' : 'l, Y-m-d, H:i', $first_end)
                : format_occurrence($first_start, $first_end, $now);
        }
        else {
            $when = ucfirst(format_repetition_pattern($maintenance, $repetition));
        }

        // The summary in the toggle button cannot contain links, so only the details link the nodes
        $html = '<li><strong>' . $when . '</strong>: Node(s) ' . ($maintenance['node_list'] !== ''
            ? '<span class="monospaced">' . \view\actions\link_nodelist($maintenance['node_list'], $node_names, \view\actions\NODES_SHOWN_IN_TABLES,
                  '?action=reservation&name=' . urlencode($maintenance['name'])) . '</span>'
            : $nodes);
        if( $repetition !== NULL ) {
            $html .= '<div class="maint-dates">';
            foreach( array_slice($occurrences, 0, MAX_LISTED_OCCURRENCES) as [$start, $end] ) {
                $html .= render_occurrence_badge($start, $end, $now);
            }
            if( count($occurrences) > MAX_LISTED_OCCURRENCES )
                $html .= '<span class="badge maint-date-more">+ ' . (count($occurrences) - MAX_LISTED_OCCURRENCES) . ' more</span>';
            $html .= '</div>';
        }
        $html .= '</li>';

        $items[] = ['start' => $first_start, 'end' => $first_end, 'nodes' => $nodes, 'html' => $html];
    }

    if( empty($items) )
        return '';

    usort($items, fn($a, $b) => $a['start'] <=> $b['start']);
    $next = $items[0];
    $count = count($items);

    $contents = '<div class="alert maint-banner p-0" role="region" aria-label="Scheduled maintenances">'
        . '<button type="button" class="maint-banner-toggle collapsed" data-bs-toggle="collapse" data-bs-target="#maint-details" aria-expanded="false" aria-controls="maint-details">'
        . '<span class="maint-banner-icon" aria-hidden="true">&#128295;</span>'
        . '<span class="fw-semibold">' . $count . ' scheduled maintenance' . ($count === 1 ? '' : 's') . ' within the next month</span>'
        . '<span class="maint-banner-next">' . ($next['start'] <= $now ? 'Now: ' : 'Next: ') . $next['nodes'] . ' &middot; '
        . format_occurrence($next['start'], $next['end'], $now) . '</span>'
        . '<span class="maint-banner-chevron ms-auto" aria-hidden="true"></span>'
        . '</button>'
        . '<div class="collapse" id="maint-details"><div class="maint-banner-body"><ul class="maint-list">';
    foreach( $items as $item ) {
        $contents .= $item['html'];
    }
    return $contents . '</ul><p class="small text-body-secondary mb-0 mt-3">All jobs that are guaranteed to end before the maintenance window due to the time limit are scheduled normally. Jobs that are not guaranteed to end before the start of the maintenance window can only start after the maintenance window on affected nodes. Tip: You could run shorter jobs for the time being, use breakpoints to interrupt your job for maintenance or use other nodes that are not affected from maintenance.</p>'
        . '</div></div></div>';
}
