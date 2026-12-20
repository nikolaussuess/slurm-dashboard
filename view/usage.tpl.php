<?php
namespace view\actions;

use TemplateLoader;

// Number of nodes shown in the unusable-nodes list before the rest collapses behind "Show more".
const UNUSABLE_NODES_VISIBLE = 5;

// Node states that rule out new jobs regardless of free resources, mapped to the displayed reason.
// If a node has several of these states, the first entry wins.
const UNUSABLE_NODE_STATES = [
    'DOWN'             => 'Node DOWN',
    'FAIL'             => 'Node FAIL',
    'NOT_RESPONDING'   => 'Node NOT_RESPONDING',
    'DRAIN'            => 'DRAIN',
    'DRAINED'          => 'DRAIN',
    'DRAINING'         => 'DRAIN',
    'MAINT'            => 'MAINT',
    'MAINTENANCE'      => 'MAINT', // Spelling used by slurmrestd, scontrol prints MAINT
    'REBOOT_REQUESTED' => 'REBOOT_REQUESTED',
    'FUTURE'           => 'FUTURE',
    'PLANNED'          => 'PLANNED',
    // Debatable: a RESERVED node is still usable for jobs inside the reservation.
    'RESERVED'         => 'RESERVED',
];

/**
 * Renders the full cluster-usage section including all nodes.
 * Fetches running-job summaries once and distributes them per node.
 * @param \client\Client $dao Client to query the data.
 * @param string $nonce JS nonce that allows to execute JavaScript
 * @param bool $show_users_requested whether the cluster usage view should show individual user's usage or not
 * @return string The usage data as HTML string.
 */
function get_all_nodes_usage(\client\Client $dao, string $nonce = '', bool $show_users_requested = FALSE): string {
    $feature = config('feature_resources_per_user');
    $can_show_users = ($feature === 'all') || ($feature === 'privileged' && \auth\current_user_is_privileged());

    $show_plow_overview = (config('feature_p_low_in_cluster_overview') === TRUE);

    // Fetch jobs when the per-user view is active OR the p_low overview feature needs it
    $need_jobs    = ($can_show_users && $show_users_requested) || $show_plow_overview;
    $running_jobs = [];
    if ($need_jobs) {
        try {
            $running_jobs = $dao->get_running_jobs_summary();
        } catch (\exceptions\RequestFailedException $e) {
            // Degrade gracefully: show the error but keep the node overview visible.
            // Per-user breakdowns and p_low overview will be empty.
            addError($e->get_html_message());
        }
    }

    $cluster_totals = [
        'cpus' => 0, 'cpus_alloc' => 0,
        'mem_total' => 0, 'mem_alloc' => 0,
        'gpus_total' => 0, 'gpus_used' => 0,
        'cpus_unusable' => 0, 'mem_unusable' => 0, 'gpus_unusable' => 0,
        'cpus_plow' => 0, 'mem_plow' => 0, 'gpus_plow' => 0,
    ];
    $cluster_user_breakdown = [];
    $node_infos = [];
    $unusable_nodes = [];

    foreach ($dao->getNodeList() as $node) {
        $node_data    = $dao->get_node_info($node);
        $user_bkd = $running_jobs ? _build_node_user_breakdown($running_jobs, $node) : [];

        $cpu_total = (int)$node_data['cpus'];
        $cpu_alloc = (int)$node_data['alloc_cpus'];
        $mem_total = (int)$node_data['mem_total'];
        $mem_alloc = (int)$node_data['mem_alloc'];
        $gpu_total = \utils\count_gpus($node_data['gres']);
        $gpu_used  = \utils\count_gpus($node_data['gres_used']);

        $cluster_totals['cpus']      += $cpu_total;
        $cluster_totals['mem_total'] += $mem_total;
        $cluster_totals['gpus_total']+= $gpu_total;

        // Derive per-node job totals from the user breakdown (job API).
        // Use the maximum of node-API and job-API values: in some SLURM configurations
        // alloc_cpus/alloc_memory from the node endpoint may lag or return 0 while
        // the jobs endpoint already reports running allocations.
        $job_node_cpus = 0;
        $job_node_mem  = 0;
        $job_node_gpus = 0;
        foreach ($user_bkd as $res) {
            $job_node_cpus += ($res['cpus'] ?? 0) + ($res['cpus_pl'] ?? 0);
            $job_node_mem  += ($res['mem']  ?? 0) + ($res['mem_pl']  ?? 0);
            $job_node_gpus += ($res['gpus'] ?? 0) + ($res['gpus_pl'] ?? 0);
        }
        $cpu_alloc_eff = max($cpu_alloc, $job_node_cpus);
        $mem_alloc_eff = max($mem_alloc, $job_node_mem);
        $gpu_used_eff  = max($gpu_used,  $job_node_gpus);

        $cluster_totals['cpus_alloc'] += $cpu_alloc_eff;
        $cluster_totals['mem_alloc']  += $mem_alloc_eff;
        $cluster_totals['gpus_used']  += $gpu_used_eff;

        // A node is blocked when its state rules out new jobs or its free resources are below the minimums.
        $cpus_unusable = max(0, $cpu_total - $cpu_alloc_eff);
        $mem_unusable  = max(0, $mem_total - $mem_alloc_eff);
        $gpus_unusable = max(0, $gpu_total - $gpu_used_eff);
        $unusable_reasons = _get_unusable_reasons(
            $node_data['state'] ?? [],
            $cpu_total, $cpus_unusable,
            $mem_total, $mem_unusable,
            $gpu_total, $gpus_unusable
        );

        if (!empty($unusable_reasons)) {
            $cluster_totals['cpus_unusable'] += $cpus_unusable;
            $cluster_totals['mem_unusable']  += $mem_unusable;
            $cluster_totals['gpus_unusable'] += $gpus_unusable;

            // Nodes that are completely allocated have nothing unusable left to report.
            if ($cpus_unusable > 0 || $mem_unusable > 0 || $gpus_unusable > 0) {
                $unusable_nodes[] = [
                    'name' => $node, 'reasons' => $unusable_reasons,
                    'cpus' => $cpus_unusable, 'mem' => $mem_unusable, 'gpus' => $gpus_unusable,
                ];
            }
        }

        // p_low cluster totals (always when jobs data is available, for the overview bar)
        foreach ($user_bkd as $res) {
            $cluster_totals['cpus_plow'] += ($res['cpus_pl'] ?? 0);
            $cluster_totals['mem_plow']  += ($res['mem_pl']  ?? 0);
            $cluster_totals['gpus_plow'] += ($res['gpus_pl'] ?? 0);
        }

        // Per-user breakdown only when the user explicitly requested it
        if ($show_users_requested) {
            foreach ($user_bkd as $user => $res) {
                if ( ! isset($cluster_user_breakdown[$user]) ){
                    $cluster_user_breakdown[$user] = ['cpus' => 0, 'mem' => 0, 'gpus' => 0,
                                                      'cpus_pl' => 0, 'mem_pl' => 0, 'gpus_pl' => 0];
                }
                foreach (['cpus', 'mem', 'gpus', 'cpus_pl', 'mem_pl', 'gpus_pl'] as $k) {
                    $cluster_user_breakdown[$user][$k] += (int)($res[$k] ?? 0);
                }
            }
        }

        // Only expose per-user data in the node card when requested
        $node_infos[] = [$node_data, $show_users_requested ? $user_bkd : []];
    }
    ksort($cluster_user_breakdown);

    $contents = _render_stat_tiles($cluster_totals, count($node_infos), count($unusable_nodes));
    $contents .= _render_cluster_summary(
        $cluster_totals,
        $cluster_user_breakdown,
        $can_show_users && $show_users_requested,
        $nonce,
        $can_show_users,
        $show_plow_overview,
        $unusable_nodes,
        array_column(array_column($node_infos, 0), 'node_name')
    );

    // Node-level toggle — must navigate to the exact same URLs as the cluster summary checkbox
    if ($can_show_users) {
        $node_toggle = $show_users_requested
            ? '<a href="?action=usage" class="btn btn-sm btn-outline-secondary">Hide users</a>'
            : '<a href="?action=usage&show_users=1" class="btn btn-sm btn-outline-secondary">Show users</a>';
    } else {
        $node_toggle = '';
    }

    foreach ($node_infos as [$node_data, $user_bkd])
        $contents .= get_usage($node_data, $user_bkd, $node_toggle);

    return $contents;
}

/**
 * Determines why a node counts as unusable.
 * A node in one of the UNUSABLE_NODE_STATES is unusable regardless of its free resources. Otherwise a node is
 * unusable when it falls below a configured minimum. Minimums are capped at the node's total size, so that a
 * small idle node is not flagged permanently. This also skips the checks for resources the node does not have.
 *
 * @param array $state Slurm state flags of the node
 * @param int $cpus_total Number of CPUs on the node
 * @param int $cpus_free Number of unallocated CPUs
 * @param int $mem_total Memory of the node in MiB
 * @param int $mem_free Unallocated memory in MiB
 * @param int $gpus_total Number of GPUs on the node
 * @param int $gpus_free Number of unallocated GPUs
 * @return array Human-readable reasons, empty if the node is usable
 */
function _get_unusable_reasons(array $state, int $cpus_total, int $cpus_free, int $mem_total, int $mem_free, int $gpus_total, int $gpus_free): array {
    foreach (UNUSABLE_NODE_STATES as $unusable_state => $reason) {
        if (in_array($unusable_state, $state, TRUE))
            return [$reason];
    }

    $reasons = [];
    if ($cpus_free < min(config('unusable_min_free_cpus'), $cpus_total))
        $reasons[] = $cpus_free === 0 ? 'CPUs full' : 'only ' . _format_count($cpus_free, 'CPU') . ' free';
    if ($mem_free < min(config('unusable_min_free_mem_gib') * 1024, $mem_total))
        $reasons[] = $mem_free === 0 ? 'Memory full' : 'only ' . number_format($mem_free, 0, '.', ',') . ' MiB memory free';
    if ($gpus_free < min(config('unusable_min_free_gpus'), $gpus_total))
        $reasons[] = $gpus_free === 0 ? 'GPUs full' : 'only ' . _format_count($gpus_free, 'GPU') . ' free';

    return $reasons;
}

/**
 * Formats a count with its noun in singular or plural.
 *
 * @param int $count The count
 * @param string $noun Singular form of the noun
 * @return string The formatted count, e.g. "2 CPUs"
 */
function _format_count(int $count, string $noun): string {
    return number_format($count, 0, '.', ',') . ' ' . $noun . ($count === 1 ? '' : 's');
}

/**
 * Formats the time since a node was booted, e.g. " (up for 3 days and 4 hours)".
 * Below one day, hours and minutes are shown instead.
 * @param string $boot_time Boot time as Y-m-d H:i:s, as returned by Client::get_node_info().
 * @return string The uptime in brackets with a leading space; '' if the boot time is not a valid date or in the future.
 */
function _format_uptime(string $boot_time): string {
    $boot = strtotime($boot_time);
    if ($boot === FALSE || $boot > time())
        return '';

    $minutes = intdiv(time() - $boot, 60);
    return ' (up for ' . ($minutes >= 1440
        ? _format_count(intdiv($minutes, 1440), 'day') . ' and ' . _format_count(intdiv($minutes % 1440, 60), 'hour')
        : _format_count(intdiv($minutes, 60), 'hour') . ' and ' . _format_count($minutes % 60, 'minute')) . ')';
}

/**
 * Groups running-job summaries by user for a single node. p_low resources tracked separately via _pl suffix.
 * @param array $running_jobs Array of running jobs, as returned by \\Client\\get_running_jobs_summary
 * @param string $node Node name.
 * @return array Associative array keyed by username, each entry containing aggregated CPU/RAM/GPU values
 */
function _build_node_user_breakdown(array $running_jobs, string $node): array {
    $breakdown = [];
    foreach ($running_jobs as $job) {
        if ( ! \utils\node_is_in_nodelist($node, $job['nodes_str']) )
            continue;

        $user = $job['user_name'];
        if (!isset($breakdown[$user])) {
            $breakdown[$user] = ['cpus' => 0, 'mem' => 0, 'gpus' => 0,
                                 'cpus_pl' => 0, 'mem_pl' => 0, 'gpus_pl' => 0,
                                 'jobs' => [], 'jobs_pl' => []];
        }
        $job_entry = ['cpus' => $job['cpus_per_node'], 'mem' => $job['mem_per_node'], 'gpus' => $job['gpus_per_node']];
        if ( ($job['partition'] ?? '') === 'p_low' ) {
            $breakdown[$user]['cpus_pl'] += $job['cpus_per_node'];
            $breakdown[$user]['mem_pl']  += $job['mem_per_node'];
            $breakdown[$user]['gpus_pl'] += $job['gpus_per_node'];
            $breakdown[$user]['jobs_pl'][] = $job_entry;
        } else {
            $breakdown[$user]['cpus'] += $job['cpus_per_node'];
            $breakdown[$user]['mem']  += $job['mem_per_node'];
            $breakdown[$user]['gpus'] += $job['gpus_per_node'];
            $breakdown[$user]['jobs'][] = $job_entry;
        }
    }
    ksort($breakdown);
    return $breakdown;
}

/**
 * Renders the row of key figures above the cluster summary.
 * Resources that the cluster does not have (e.g. GPUs) are left out.
 *
 * @param array $totals Cluster totals, see _render_cluster_summary()
 * @param int $node_count Number of nodes in the cluster
 * @param int $unusable_node_count Number of nodes with unusable resources
 * @return string The tiles as HTML string.
 */
function _render_stat_tiles(array $totals, int $node_count, int $unusable_node_count): string {
    $tiles = [['Nodes', number_format($node_count, 0, '.', ','), $unusable_node_count . ' with unusable resources']];

    $resources = [
        ['CPUs', $totals['cpus_alloc'], $totals['cpus'], $totals['cpus_unusable'], 1, ''],
        ['Memory', $totals['mem_alloc'], $totals['mem_total'], $totals['mem_unusable'], 1024, ' GiB'],
        ['GPUs', $totals['gpus_used'], $totals['gpus_total'], $totals['gpus_unusable'], 1, ''],
    ];
    foreach ($resources as [$label, $used, $total, $unusable, $divisor, $unit]) {
        if ($total <= 0)
            continue;

        // Amounts that round down to zero (e.g. a few MiB of memory) are shown as "< 1".
        $unusable_text = number_format($unusable / $divisor, 0, '.', ',');
        if ($unusable_text === '0')
            $unusable_text = '&lt; 1';

        // Available means neither allocated nor unusable, so it can be smaller than the free share.
        $tiles[] = [
            $label,
            number_format(min(100.0, $used / $total * 100), 0) . ' %'
                . ' <span class="stat-value-secondary">/ '
                . number_format(max(0.0, ($total - $used - $unusable) / $total * 100), 0) . ' % available</span>',
            number_format($used / $divisor, 0, '.', ',') . ' / ' . number_format($total / $divisor, 0, '.', ',') . $unit . ' in use'
                . ($unusable > 0 ? ', ' . $unusable_text . $unit . ' not available' : ''),
        ];
    }

    $html = '<div class="stat-tiles">';
    foreach ($tiles as [$label, $value, $note]) {
        $html .= '<div class="stat-tile"><div class="stat-label">' . $label . '</div>'
               . '<div class="stat-value">' . $value . '</div>'
               . '<div class="stat-note">' . $note . '</div></div>';
    }
    return $html . '</div>' . "\n";
}

/**
 * Renders the cluster-wide resource summary card.
 * Shows stacked progress bars for CPUs, Memory, and GPUs across all nodes.
 * Striped yellow segments mark free resources on nodes that are unavailable or below the minimum free resources.
 *
 * @param array $totals          Keys: cpus, cpus_alloc, mem_total, mem_alloc,
 *                                     gpus_total, gpus_used, cpus_unusable, mem_unusable, gpus_unusable
 * @param array $user_breakdown  [username => ['cpus','mem','gpus','cpus_pl','mem_pl','gpus_pl']]
 * @param bool  $show_users      Whether per-user breakdown is currently active (GET param set)
 * @param string $nonce          CSP nonce for the inline script
 * @param bool  $can_show_users  Whether the current user is allowed to see the per-user breakdown
 * @param bool  $show_plow       Whether p_low usage is shown in the overview bars
 * @param array $unusable_nodes  Nodes with unusable resources, see _render_unusable_nodes_row()
 * @param array $node_names      Names of all nodes, each linked to its detail page
 * @return string The summary card as HTML string.
 */
function _render_cluster_summary(array $totals, array $user_breakdown, bool $show_users, string $nonce = '', bool $can_show_users = FALSE, bool $show_plow = FALSE, array $unusable_nodes = [], array $node_names = []): string {
    $has_gpu  = $totals['gpus_total'] > 0;
    $has_plow = $show_users && (
        array_sum(array_column($user_breakdown, 'cpus_pl')) +
        array_sum(array_column($user_breakdown, 'mem_pl'))  +
        array_sum(array_column($user_breakdown, 'gpus_pl')) > 0
    );

    $html  = '<div class="card mb-3" id="cluster-summary-card">' . "\n";
    $html .= '<div class="card-header d-flex justify-content-between align-items-center">'
           . '<strong>Cluster-wide resource summary</strong>';
    if ($can_show_users) {
        $html .= '<div class="form-check form-switch mb-0">'
               . '<input class="form-check-input" type="checkbox" id="clusterShowUsers"' . ($show_users ? ' checked' : '') . '>'
               . '<label class="form-check-label" for="clusterShowUsers">Show users</label>'
               . '</div>';
    }
    $html .= '</div>' . "\n";

    $html .= '<div class="card-body py-2">' . "\n";
    $html .= '<table class="table table-borderless mb-0">' . "\n";

    $rows = [
        ['label' => 'CPUs',   'used' => $totals['cpus_alloc'], 'total' => $totals['cpus'],
         'unusable' => $totals['cpus_unusable'], 'plow' => $show_plow ? $totals['cpus_plow'] : 0,
         'key' => 'cpus', 'key_pl' => 'cpus_pl', 'suffix' => ' CPUs'],
        ['label' => 'Memory', 'used' => $totals['mem_alloc'],  'total' => $totals['mem_total'],
         'unusable' => $totals['mem_unusable'],  'plow' => $show_plow ? $totals['mem_plow']  : 0,
         'key' => 'mem',  'key_pl' => 'mem_pl',  'suffix' => ' MiB'],
        ['label' => 'GPUs',   'used' => $totals['gpus_used'],  'total' => $totals['gpus_total'],
         'unusable' => $totals['gpus_unusable'], 'plow' => $show_plow ? $totals['gpus_plow'] : 0,
         'key' => 'gpus', 'key_pl' => 'gpus_pl', 'suffix' => ' GPUs'],
    ];
    foreach ($rows as $row) {
        if ((int)$row['total'] <= 0)
            continue;

        $html .= _render_cluster_bar_row_html($row, $user_breakdown, $show_users);
    }

    if ($show_users && !empty($user_breakdown))
        $html .= _render_cluster_legend_row($user_breakdown, $totals['mem_total'] > 0, $has_gpu, $has_plow);

    if (!$show_users && $show_plow && ($totals['cpus_plow'] > 0 || $totals['mem_plow'] > 0 || $totals['gpus_plow'] > 0)) {
        $html .= '<tr><td></td><td><small class="text-muted">'
               . '<span class="legend-swatch legend-swatch-plow"></span>'
               . ' Striped: <span class="monospaced">p_low</span> partition jobs'
               . '</small></td></tr>' . "\n";
    }
    if ($totals['cpus_unusable'] > 0 || $totals['mem_unusable'] > 0 || $totals['gpus_unusable'] > 0) {
        $minimums = [];
        if (config('unusable_min_free_cpus') > 0)
            $minimums[] = _format_count(config('unusable_min_free_cpus'), 'CPU');
        if (config('unusable_min_free_mem_gib') > 0)
            $minimums[] = config('unusable_min_free_mem_gib') . ' GiB RAM';
        if ($has_gpu && config('unusable_min_free_gpus') > 0)
            $minimums[] = _format_count(config('unusable_min_free_gpus'), 'GPU');

        $html .= '<tr><td></td><td><small class="text-muted">'
               . '<span class="legend-swatch legend-swatch-unusable"></span>'
               . ' Unusable: node unavailable'
               . ($minimums ? ' or fewer than ' . implode(' or ', $minimums) . ' available' : '')
               . '</small></td></tr>' . "\n";
        $html .= _render_unusable_nodes_row($unusable_nodes);
    }

    if (!empty($node_names)) {
        $html .= '<tr><td class="summary-label"><a href="?action=nodes">Nodes</a>:</td><td>'
               . implode(', ', array_map(
                   fn($n) => '<a href="?action=nodes&node_name=' . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . '" class="monospaced">'
                       . htmlspecialchars($n, ENT_QUOTES, 'UTF-8') . '</a>',
                   $node_names))
               . '</td></tr>' . "\n";
    }

    $html .= '</table>' . "\n";
    $html .= '</div>' . "\n";
    $html .= '</div>' . "\n";

    if ($can_show_users) {
        $nonce_attr = $nonce !== '' ? ' nonce="' . htmlspecialchars($nonce, ENT_QUOTES, 'UTF-8') . '"' : '';
        $html .= '<script' . $nonce_attr . '>'
               . 'document.getElementById("clusterShowUsers").addEventListener("change",function(){'
               . 'window.location.href="?action=usage&show_users="+(this.checked?"1":"0");'
               . '});'
               . '</script>' . "\n";
    }

    return $html;
}

/**
 * Renders the table row listing every node with unusable resources and why they are unusable.
 * Nodes beyond UNUSABLE_NODES_VISIBLE are hidden behind a "Show more" toggle.
 *
 * @param array $unusable_nodes List of nodes, each with the keys name, reasons, cpus, mem, gpus
 * @return string The &lt;tr&gt; as HTML string.
 */
function _render_unusable_nodes_row(array $unusable_nodes): string {
    $items = [];
    foreach ($unusable_nodes as $node) {
        $details = [];
        if ($node['gpus'] > 0)
            $details[] = _format_count($node['gpus'], 'unusable GPU');
        if ($node['cpus'] > 0)
            $details[] = _format_count($node['cpus'], 'unusable CPU');
        if ($node['mem'] > 0)
            $details[] = number_format($node['mem'], 0, '.', ',') . ' MiB unusable memory';

        $name_e = htmlspecialchars($node['name'], ENT_QUOTES, 'UTF-8');
        $items[] = '<li><a href="?action=nodes&node_name=' . $name_e . '" class="monospaced">' . $name_e . '</a>: '
                 . implode(', ', $details) . ' (' . implode(', ', $node['reasons']) . ')</li>';
    }

    $html = '<tr><td></td><td><small class="text-muted">Nodes with unusable resources:'
          . '<ul class="mb-0">' . implode('', array_slice($items, 0, UNUSABLE_NODES_VISIBLE)) . '</ul>';

    if (count($items) > UNUSABLE_NODES_VISIBLE) {
        // Bootstrap keeps the .collapsed class of the button in sync; style.css swaps the label based on it.
        $html .= '<ul class="mb-0 collapse" id="unusableNodesMore">'
               . implode('', array_slice($items, UNUSABLE_NODES_VISIBLE)) . '</ul>'
               . '<button class="btn btn-link btn-sm p-0 unusable-nodes-toggle collapsed" type="button" data-bs-toggle="collapse"'
               . ' data-bs-target="#unusableNodesMore" aria-expanded="false" aria-controls="unusableNodesMore">'
               . '<span class="label-more">Show more</span>'
               . '<span class="label-less">Show less</span>'
               . '</button>';
    }

    return $html . '</small></td></tr>' . "\n";
}

/**
 * Renders one &lt;tr&gt; for the cluster summary table: label + stacked progress bar + text summary.
 */
function _render_cluster_bar_row_html(array $res_def, array $user_breakdown, bool $show_users): string {
    $label    = $res_def['label'];
    $used     = (int)$res_def['used'];
    $total    = (int)$res_def['total'];
    $unusable = (int)$res_def['unusable'];
    $key      = $res_def['key'];
    $key_pl   = $res_def['key_pl'];
    $suffix   = $res_def['suffix'];

    $pct_used     = min(100.0, round($used / $total * 100, 1));
    $unusable_cap = max(0, min($total - $used, $unusable));
    $pct_unusable = round($unusable_cap / $total * 100, 1);

    $html  = '<tr><td class="summary-label">'
           . htmlspecialchars($label, ENT_QUOTES, 'UTF-8') . ':</td>';
    $html .= '<td class="summary-bar">';
    $html .= '<div class="progress progress-tall">';

    if ($show_users && !empty($user_breakdown)) {
        foreach ($user_breakdown as $user => $res) {
            foreach (['' => $key, '_pl' => $key_pl] as $type_sfx => $k) {
                $val = (int)($res[$k] ?? 0);
                if ($val <= 0)
                    continue;

                $pct    = min(100.0, round($val / $total * 100, 1));
                $user_e = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
                $is_pl  = ($type_sfx === '_pl');
                $tip    = $user_e . ($is_pl ? ' (p_low)' : '') . ': '
                        . number_format($val, 0, '.', ',') . $suffix . ' (' . $pct . '%)';
                if ($is_pl) {
                    $seg_cls = 'progress-bar progress-segment plow-stripes';
                    $seg_sty = 'width:' . $pct . '%';
                    $seg_txt = $pct >= 10 ? $user_e : '';
                } else {
                    $color   = _user_color($user);
                    $seg_cls = 'progress-bar progress-segment';
                    $seg_sty = 'width:' . $pct . '%;background-color:' . $color['hex']
                             . ';color:' . $color['text'];
                    $seg_txt = $pct >= 8 ? $user_e : '';
                }
                $html .= '<div class="' . $seg_cls . '" role="progressbar" style="' . $seg_sty . '"'
                       . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
                       . ' title="' . htmlspecialchars($tip, ENT_QUOTES, 'UTF-8') . '">'
                       . $seg_txt . '</div>';
            }
        }
    } else {
        $plow   = max(0, min((int)($res_def['plow'] ?? 0), $used));
        $normal = $used - $plow;

        if ($normal > 0) {
            $pct_normal = round($normal / $total * 100, 1);
            $tip_n = 'In use: ' . number_format($normal, 0, '.', ',') . $suffix . ' (' . $pct_normal . '%)';
            $html .= '<div class="progress-bar bg-primary" role="progressbar"'
                   . ' style="width:' . $pct_normal . '%"'
                   . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
                   . ' title="' . htmlspecialchars($tip_n, ENT_QUOTES, 'UTF-8') . '">'
                   . $pct_normal . '%</div>';
        }
        if ($plow > 0) {
            $pct_plow = round($plow / $total * 100, 1);
            $tip_p = 'p_low jobs: ' . number_format($plow, 0, '.', ',') . $suffix . ' (' . $pct_plow . '%)';
            $html .= '<div class="progress-bar progress-bar-plow" role="progressbar"'
                   . ' style="width:' . $pct_plow . '%"'
                   . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
                   . ' title="' . htmlspecialchars($tip_p, ENT_QUOTES, 'UTF-8') . '">'
                   . $pct_plow . '%</div>';
        }
    }

    if ($pct_unusable > 0) {
        $tip_u = 'Unusable (node unavailable or below the minimum free resources): '
               . number_format($unusable_cap, 0, '.', ',') . $suffix . ' (' . $pct_unusable . '%)';
        $html .= '<div class="progress-bar progress-bar-striped bg-warning text-dark" role="progressbar"'
               . ' style="width:' . $pct_unusable . '%"'
               . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
               . ' title="' . htmlspecialchars($tip_u, ENT_QUOTES, 'UTF-8') . '"></div>';
    }

    $html .= '</div>'; // .progress
    $html .= '<small class="text-muted">'
           . number_format($used, 0, '.', ',') . ' / ' . number_format($total, 0, '.', ',')
           . $suffix . ' in use (' . $pct_used . '%)';
    if ($pct_unusable > 0) {
        $html .= ' &mdash; <span class="text-unusable">'
               . number_format($unusable_cap, 0, '.', ',') . $suffix . ' unusable</span>';
    }
    $html .= '</small>';
    $html .= '</td></tr>' . "\n";

    return $html;
}

/**
 * Builds the badge HTML for all users in a breakdown (regular or p_low jobs).
 * Returns a concatenated string of <span class="badge"> elements.
 */
function _build_user_badges(array $user_breakdown, bool $is_plow, bool $has_mem, bool $has_gpu): string {
    $sfx  = $is_plow ? '_pl' : '';
    $html = '';
    foreach ($user_breakdown as $user => $res) {
        if (($res['cpus'.$sfx] ?? 0) <= 0 && ($res['mem'.$sfx] ?? 0) <= 0 && ($res['gpus'.$sfx] ?? 0) <= 0)
            continue;
        $user_e = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
        $det    = [];
        if (($res['cpus'.$sfx] ?? 0) > 0)
            $det[] = number_format($res['cpus'.$sfx], 0, '.', ',') . ' CPUs';
        if (($res['mem'.$sfx]  ?? 0) > 0 && $has_mem)
            $det[] = number_format($res['mem'.$sfx],  0, '.', ',') . ' MiB';
        if (($res['gpus'.$sfx] ?? 0) > 0 && $has_gpu)
            $det[] = number_format($res['gpus'.$sfx], 0, '.', ',') . ' GPUs';
        $det_str = empty($det) ? '' : ': ' . htmlspecialchars(implode(', ', $det), ENT_QUOTES, 'UTF-8');
        // Users that may not view the page of the user get the name without a link
        $href = may_view_user($user) ? ' href="?action=users&amp;user_name=' . $user_e . '"' : '';
        if ($is_plow) {
            $html .= '<span class="badge plow-stripes">'
                   . '<a' . $href . ' class="text-reset text-decoration-none">'
                   . $user_e . '</a>' . $det_str . '</span>';
        } else {
            $color = _user_color($user);
            $html .= '<span class="badge" style="background-color:' . $color['hex'] . ';color:' . $color['text'] . '">'
                   . '<a' . $href . ' class="text-decoration-none" style="color:' . $color['text'] . '">'
                   . $user_e . '</a>' . $det_str . '</span>';
        }
    }
    return $html;
}

/**
 * Renders badge legend rows (regular + p_low) for the cluster summary.
 */
function _render_cluster_legend_row(array $user_breakdown, bool $has_mem, bool $has_gpu, bool $has_plow): string {
    $html = '<tr><td class="summary-label">Users:</td>'
          . '<td><div class="d-flex flex-wrap gap-1">'
          . _build_user_badges($user_breakdown, FALSE, $has_mem, $has_gpu)
          . '</div></td></tr>' . "\n";
    if ($has_plow) {
        $html .= '<tr><td class="summary-label"><span class="monospaced">p_low</span>:</td>'
               . '<td><div class="d-flex flex-wrap gap-1">'
               . _build_user_badges($user_breakdown, TRUE, $has_mem, $has_gpu)
               . '</div></td></tr>' . "\n";
    }
    return $html;
}

/**
 * Converts HSL (h: 0–359, s/l: 0–1) to [R, G, B] each 0–255.
 * Used to give users an individual color (based on their hash(username)).
 */
function _hsl_to_rgb(int $h, float $s, float $l): array {
    $c = (1 - abs(2 * $l - 1)) * $s;
    $x = $c * (1 - abs(fmod($h / 60.0, 2) - 1));
    $m = $l - $c / 2;
    if( $h < 60 )
        [$r, $g, $b] = [$c, $x, 0];
    elseif( $h < 120 )
        [$r, $g, $b] = [$x, $c, 0];
    elseif( $h < 180 )
        [$r, $g, $b] = [0,  $c, $x];
    elseif( $h < 240 )
        [$r, $g, $b] = [0,  $x, $c];
    elseif( $h < 300 )
        [$r, $g, $b] = [$x, 0,  $c];
    else
        [$r, $g, $b] = [$c, 0,  $x];
    return [(int)round(($r+$m)*255), (int)round(($g+$m)*255), (int)round(($b+$m)*255)];
}

/**
 * Returns a stable {hex background, CSS text color} for a username.
 * Hue is derived from the md5 hash; saturation/lightness are fixed for vibrant,
 * readable colors. Text color is chosen via WCAG relative-luminance threshold.
 */
function _user_color(string $user): array {
    $hue = hexdec(substr(md5($user), 0, 4)) % 360;
    [$r, $g, $b] = _hsl_to_rgb($hue, 0.65, 0.45);
    $hex = sprintf('#%02x%02x%02x', $r, $g, $b);
    $luminance = 0.2126 * ($r / 255) + 0.7152 * ($g / 255) + 0.0722 * ($b / 255);
    return ['hex' => $hex, 'text' => ($luminance > 0.22 ? '#222' : '#fff')];
}

/**
 * Renders the per-user resource breakdown as table rows with stacked progress bars.
 * p_low partition jobs are shown as gray striped segments and listed separately.
 * Returns an empty string when no jobs are running on the node.
 */
function _render_user_breakdown(array $user_breakdown, int $cpu_total, int $mem_total, int $gpu_total): string {
    if (empty($user_breakdown))
        return '';

    // Check totals across both regular and p_low resources
    $has_mem  = $mem_total > 0 && (
        array_sum(array_column($user_breakdown, 'mem')) +
        array_sum(array_column($user_breakdown, 'mem_pl')) > 0
    );
    $has_gpu  = $gpu_total > 0 && (
        array_sum(array_column($user_breakdown, 'gpus')) +
        array_sum(array_column($user_breakdown, 'gpus_pl')) > 0
    );
    $has_plow = (
        array_sum(array_column($user_breakdown, 'cpus_pl')) +
        array_sum(array_column($user_breakdown, 'mem_pl')) +
        array_sum(array_column($user_breakdown, 'gpus_pl')) > 0
    );

    $html = '<tr><td colspan="2"><strong>Current resource usage per user</strong></td></tr>';

    // One stacked-bar row per resource type
    $resources = [
        ['key' => 'cpus', 'key_pl' => 'cpus_pl', 'total' => $cpu_total, 'show' => $cpu_total > 0,
         'label' => 'CPUs by user:', 'suffix' => ' CPUs',
         'tooltip' => 'CPUs currently allocated to running jobs on this node, broken down per user. Each colored segment represents one individual job.'],
        ['key' => 'mem',  'key_pl' => 'mem_pl',  'total' => $mem_total, 'show' => $has_mem,
         'label' => 'Memory by user:', 'suffix' => ' MiB',
         'tooltip' => 'RAM currently allocated to running jobs on this node, broken down per user. Each colored segment represents one individual job.'],
        ['key' => 'gpus', 'key_pl' => 'gpus_pl', 'total' => $gpu_total, 'show' => $has_gpu,
         'label' => 'GPUs by user:', 'suffix' => ' GPUs',
         'tooltip' => 'GPUs currently allocated to running jobs on this node, broken down per user. Each colored segment represents one individual job.'],
    ];

    foreach ($resources as $res_def) {
        if (!$res_def['show'])
            continue;
        $total = $res_def['total'];
        $label_btn = '<button type="button" class="btn p-0 text-start info-btn" data-bs-toggle="tooltip" data-bs-trigger="click focus" data-bs-placement="top"'
                   . ' title="' . htmlspecialchars($res_def['tooltip'], ENT_QUOTES, 'UTF-8') . '">'
                   . '<i class="info-icon" title="Click here for more information">&#9432;</i>' . $res_def['label']
                   . '</button>';
        $html .= '<tr><td>' . $label_btn . '</td><td>';
        $html .= '<div class="progress progress-tall">';

        // Regular (colored) segments — one per individual job, with a white divider between jobs
        foreach ($user_breakdown as $user => $res) {
            $color  = _user_color($user);
            $user_e = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
            foreach ($res['jobs'] as $job) {
                $val = $job[$res_def['key']] ?? 0;

                if ($val <= 0)
                    continue;

                $pct   = min(100.0, round($val / $total * 100, 1));
                $val_f = number_format($val, 0, '.', ',');
                $tooltip = $user_e . ': ' . $val_f . $res_def['suffix'] . ' (' . $pct . '%)';
                $html .= '<div class="progress-bar progress-segment" role="progressbar"'
                       . ' style="width:' . $pct . '%;background-color:' . $color['hex'] . ';color:' . $color['text'] . '"'
                       . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
                       . ' title="' . htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') . '">'
                       . ($pct >= 12 ? $user_e : '') . '</div>';
            }
        }

        // p_low (gray striped) segments — one per individual job
        foreach ($user_breakdown as $user => $res) {
            $user_e = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
            foreach ($res['jobs_pl'] as $job) {
                $val = $job[$res_def['key']] ?? 0;

                if ($val <= 0)
                    continue;

                $pct   = min(100.0, round($val / $total * 100, 1));
                $val_f = number_format($val, 0, '.', ',');
                $tooltip = $user_e . ' (p_low): ' . $val_f . $res_def['suffix'] . ' (' . $pct . '%)';
                $html .= '<div class="progress-bar progress-segment plow-stripes" role="progressbar"'
                       . ' style="width:' . $pct . '%"'
                       . ' data-bs-toggle="tooltip" data-bs-trigger="hover focus"'
                       . ' title="' . htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') . '">'
                       . ($pct >= 12 ? $user_e : '') . '</div>';
            }
        }

        $html .= '</div></td></tr>';
    }

    // Legend rows
    $html .= '<tr><td>'
           . '<button type="button" class="btn p-0 text-start info-btn" data-bs-toggle="tooltip" data-bs-trigger="click focus" data-bs-placement="top"'
           . ' title="Users with running jobs on this node and their total resource usage (sum of all their jobs).">'
           . '<i class="info-icon" title="Click here for more information">&#9432;</i>Normal jobs:'
           . '</button>'
           . '</td>'
           . '<td><div class="d-flex flex-wrap gap-1">'
           . _build_user_badges($user_breakdown, FALSE, $has_mem, $has_gpu)
           . '</div></td></tr>';
    if ($has_plow) {
        $html .= '<tr><td>'
               . '<button type="button" class="btn p-0 text-start info-btn" data-bs-toggle="tooltip" data-bs-trigger="click focus" data-bs-placement="top"'
               . ' title="Users with running jobs in the low-priority partition (p_low) on this node.">'
               . '<i class="info-icon" title="Click here for more information">&#9432;</i><span class="monospaced">p_low</span> jobs:'
               . '</button>'
               . '</td>'
               . '<td><div class="d-flex flex-wrap gap-1">'
               . _build_user_badges($user_breakdown, TRUE, $has_mem, $has_gpu)
               . '</div></td></tr>';
    }

    return $html;
}

/**
 * Renders the card of a node.
 * @param array $data Node data as returned by Client::get_node_info().
 * @param array $user_breakdown Resources per user on this node, see _build_node_user_breakdown(); [] to hide them.
 * @param string $show_users_toggle HTML of the button that shows/hides the users; '' for none.
 * @param bool $detail_page Whether the card is shown on the node detail page: there, it only shows the usage, without
 *                          the "Show/Hide more" button; the other details are shown in sections by get_node_page().
 * @return string Rendered HTML.
 */
function get_usage(array $data, array $user_breakdown = [], string $show_users_toggle = '', bool $detail_page = FALSE) : string {
    $contents = '';

    $templateBuilder = new TemplateLoader("nodeinfo.html");
    $templateBuilder->setParam("MORE_TOGGLE_CLASS", $detail_page ? ' d-none' : '');
    $templateBuilder->setParam("MORE_CLASS", !$detail_page ? 'collapse' : (empty($user_breakdown) ? 'd-none' : ''));
    $templateBuilder->setParam("DETAIL_ROWS_CLASS", $detail_page ? 'd-none' : '');
    $nodename_e = htmlspecialchars($data['node_name'], ENT_QUOTES, 'UTF-8');
    $templateBuilder->setParam("NODENAME", $nodename_e);

    if (\auth\current_user_is_admin()) {
        $node_state_actions =
            '<li><a class="dropdown-item" href="?action=node-set-state&nodename=' . $nodename_e . '&state=resume">Resume node</a></li>' .
            '<li><a class="dropdown-item" href="?action=node-set-state&nodename=' . $nodename_e . '&state=drain">Drain node</a></li>';
    } else {
        $node_state_actions =
            '<li><a class="dropdown-item disabled" aria-disabled="true" tabindex="-1">Resume node</a></li>' .
            '<li><a class="dropdown-item disabled" aria-disabled="true" tabindex="-1">Drain node</a></li>';
    }
    $templateBuilder->setParam("NODE_STATE_ACTIONS", $node_state_actions);

    $templateBuilder->setParam("CPU_PERCENTAGE", number_format($data["cpus"] > 0 ? $data["alloc_cpus"]/$data["cpus"]*100 : 0, 2));
    $templateBuilder->setParam("CPU_USED", $data["alloc_cpus"]);
    $templateBuilder->setParam("CPU_TOTAL", $data["cpus"]);

    // mem_total is the full memory *that is assigned to Slurm*, not the full memory of the node.
    // mem_free, however, is the sum of free memory.
    // Thus, mem_total-mem_free can be negative if and only if in slurm.conf the node does not have the
    // full RAM memory for RealMemory=. In order to avoid confusions, we set the minimum to 0.
    $templateBuilder->setParam("MEM_PERCENTAGE", number_format($data["mem_total"] > 0 ? max(0, ($data["mem_total"]-$data["mem_free"])/$data["mem_total"]*100) : 0, 2));
    $templateBuilder->setParam("MEM_USED", number_format(max(0,$data["mem_total"] - $data["mem_free"]), 0, '.', ','));
    $templateBuilder->setParam("MEM_TOTAL", number_format($data["mem_total"], 0, '.', ','));
    $templateBuilder->setParam("ALLOC_MEM_PERCENTAGE", number_format($data["mem_total"] > 0 ? $data["mem_alloc"]/$data["mem_total"]*100 : 0, 2));
    $templateBuilder->setParam("ALLOC_MEM", number_format($data["mem_alloc"], 0, '.', ','));

    $gpus = \utils\count_gpus($data["gres"]);
    $gpus_used = \utils\count_gpus($data["gres_used"]);
    $templateBuilder->setParam("GPU_PERCENTAGE", number_format($gpus > 0 ? $gpus_used / $gpus * 100 : 0, 2));
    $templateBuilder->setParam("GPU_USED", $gpus_used);
    $templateBuilder->setParam("GPU_TOTAL", $gpus);

    $templateBuilder->setParam("USER_RESOURCE_BREAKDOWN", _render_user_breakdown(
        $user_breakdown,
        (int)$data['cpus'],
        (int)$data['mem_total'],
        (int)$gpus
    ));

    $templateBuilder->setParam("STATE", implode(", ", $data["state"] ?? []));
    $state_class = "node-state-other";
    if(
        in_array("IDLE", $data["state"]) ||
        in_array("MIX", $data["state"]) ||
        in_array("MIXED", $data["state"]) ||
        in_array("ALLOC", $data["state"]) ||
        in_array("ALLOCATED", $data["state"])
    ){
        $state_class = "node-state-ok";
    }
    elseif (
        in_array("DOWN", $data["state"]) ||
        in_array("DRAIN", $data["state"]) ||
        in_array("DRAINED", $data["state"]) ||
        in_array("DRAINING", $data["state"]) ||
        in_array("FAIL", $data["state"])
    ) {
        $state_class = "node-state-bad";
    }
    $templateBuilder->setParam("STATE_CLASS", $state_class);

    $templateBuilder->setParam("ARCHITECTURE", $data["architecture"] ?? '');

    $feature_str = "";
    foreach ($data["features"] ?? [] as $feature){
        $feature_str .= '<span class="feature">' . htmlspecialchars($feature, ENT_QUOTES, 'UTF-8') . '</span> ';
    }
    $templateBuilder->setParam("FEATURES", $feature_str);

    $feature_str = "";
    foreach ($data["active_features"] ?? [] as $feature){
        $feature_str .= '<span class="feature">' . htmlspecialchars($feature, ENT_QUOTES, 'UTF-8') . '</span> ';
    }
    $templateBuilder->setParam("ACTIVE_FEATURES", $feature_str);

    $templateBuilder->setParam("HOSTNAME", htmlspecialchars($data["hostname"], ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("OPERATING_SYSTEM", htmlspecialchars($data["operating_system"] ?? '', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("TRES", htmlspecialchars($data["tres"] ?? '', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("TRES_USED", htmlspecialchars($data["tres_used"] ?? '', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("PARTITIONS", implode('', array_map(
        fn($p) => '<li><a href="?action=partitions&partition_name=' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '" class="monospaced">'
            . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</a></li>',
        // '?' means that the partitions are unknown (see Client::get_node_info()), so there is nothing to link
        array_filter($data["partitions"], fn($p) => $p !== '?')
    )));
    $templateBuilder->setParam("RESERVATION", htmlspecialchars($data["reservation"] ?? '', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("SHOW_USERS_TOGGLE", $show_users_toggle);

    $contents .= $templateBuilder->build();

    return $contents;
}

/**
 * Renders the table of all nodes, in the style of the job table.
 * @param \client\Client $dao Client to query the data.
 * @return string Rendered HTML.
 * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
 */
function get_nodes_list(\client\Client $dao): string {
    $nodes = array_map(fn($n) => $dao->get_node_info($n), $dao->getNodeList());
    if (empty($nodes))
        return '<p class="text-muted">There are no nodes.</p>';

    $contents = '<div class="table-responsive tableFixHead"><table class="table" id="nodetable-table"><thead><tr>'
        . '<th>Node</th><th>State</th><th>Partitions</th><th>CPUs</th><th>Memory</th><th>GPUs</th><th></th>'
        . '</tr></thead><tbody>';
    foreach ($nodes as $node) {
        $name_e = htmlspecialchars($node['node_name'], ENT_QUOTES, 'UTF-8');
        $contents .= '<tr>'
            . '<td><a href="?action=nodes&node_name=' . $name_e . '" class="monospaced">' . $name_e . '</a></td>'
            . '<td>' . htmlspecialchars(implode(', ', $node['state']), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td>' . implode(', ', array_map(
                fn($p) => '<a href="?action=partitions&partition_name=' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</a>',
                // '?' means that the partitions are unknown (see Client::get_node_info())
                array_filter($node['partitions'], fn($p) => $p !== '?'))) . '</td>'
            . '<td>' . (int)$node['alloc_cpus'] . ' / ' . (int)$node['cpus'] . '</td>'
            . '<td>' . number_format((int)$node['mem_alloc'] / 1024, 1, '.', ',') . ' / ' . number_format((int)$node['mem_total'] / 1024, 1, '.', ',') . ' GiB</td>'
            . '<td><span data-bs-toggle="tooltip" data-bs-html="true" title="' . _node_gres_tooltip($node) . '">'
                . \utils\count_gpus($node['gres_used']) . ' / ' . \utils\count_gpus($node['gres']) . '</span></td>'
            . '<td><a href="?action=nodes&node_name=' . $name_e . '" class="btn btn-sm btn-outline-primary">Details</a></td>'
            . '</tr>';
    }
    return $contents . '</tbody></table></div>';
}

/**
 * Lists the GRES types of a node with their usage, for a tooltip.
 * @param array $node Node as returned by Client::get_node_info().
 * @return string HTML of the tooltip, escaped for a title attribute; one line per GRES type, e.g. "gpu:a100: 1 / 2 used".
 */
function _node_gres_tooltip(array $node): string {
    $used = \utils\parse_gres($node['gres_used']);
    $lines = [];
    foreach (\utils\parse_gres($node['gres']) as $type => $total)
        $lines[] = htmlspecialchars($type, ENT_QUOTES, 'UTF-8') . ': ' . ($used[$type] ?? 0) . ' / ' . $total . ' used';
    return htmlspecialchars(empty($lines) ? 'No GRES configured' : implode('<br>', $lines), ENT_QUOTES, 'UTF-8');
}

/**
 * Renders the detail page of a node: the node card and the running jobs on the node.
 * @param \client\Client $dao Client to query the data.
 * @param string $node_name Name of the node; must be one of Client::getNodeList().
 * @return string Rendered HTML.
 * @throws \exceptions\RequestFailedException If slurmctld is down or the response is malformed.
 */
function get_node_page(\client\Client $dao, string $node_name): string {
    $feature = config('feature_resources_per_user');
    $can_show_users = ($feature === 'all') || ($feature === 'privileged' && \auth\current_user_is_privileged());

    $node = $dao->get_node_info($node_name);
    $contents  = '<a href="?action=nodes" class="btn btn-outline-secondary btn-sm mb-2">Back to nodes</a>';
    $contents .= get_usage(
        $node,
        $can_show_users ? _build_node_user_breakdown($dao->get_running_jobs_summary(), $node_name) : [],
        detail_page: TRUE
    );

    // Empty values are shown as empty cells
    $text = fn(?string $value): string => htmlspecialchars($value ?? '', ENT_QUOTES, 'UTF-8');
    $features = fn(array $list): string => implode(' ', array_map(fn($f) => '<span class="feature">' . htmlspecialchars($f, ENT_QUOTES, 'UTF-8') . '</span>', $list));

    $contents .= _detail_section('State', array(
        ['State', 'Current state flags of the node.', $text(implode(', ', $node['state']))],
        ['Reason', 'Why the node is drained, down or failing, as given by the admin or by Slurm.', $text($node['reason'])],
        ['Reason set by', 'User who set the reason.', $text($node['reason_set_by_user'])],
        ['Reason set at', 'When the reason was set.', $text($node['reason_changed_at'])],
        ['Resume after', 'When the node is resumed automatically.', $text($node['resume_after'])],
        ['Reservation', 'Reservation the node currently belongs to.', $text($node['reservation'])],
        ['Owner', 'User that exclusively owns the node, e.g. with --exclusive=user.', $text($node['owner'])],
    ));
    $contents .= _detail_section('Load', array(
        ['CPU load', 'Load average of the node as reported by the operating system. It may differ from the allocated CPUs, e.g. if jobs use fewer CPUs than requested.',
            $node['cpu_load'] !== NULL ? number_format($node['cpu_load'], 2) . ' on ' . (int)$node['cpus'] . ' CPUs' : '<i>unknown</i>'],
        // The OS may report more free memory than RealMemory in slurm.conf, so it is not shown as a share of it
        ['Free memory', 'Free memory as reported by the operating system. It may differ from the memory allocated to jobs and may even exceed the memory that Slurm uses (RealMemory).',
            number_format((int)$node['mem_free'], 0, '.', ',') . ' MiB'],
        ['Last busy', 'Last time the node had jobs running on it.', $text($node['last_busy'])],
    ));
    $contents .= _detail_section('Configuration', array(
        ['Partitions', 'Partitions this node belongs to. A node can be a member of multiple partitions.', implode(', ', array_map(
            fn($p) => '<a href="?action=partitions&partition_name=' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($p, ENT_QUOTES, 'UTF-8') . '</a>',
            // '?' means that the partitions are unknown (see Client::get_node_info())
            array_filter($node['partitions'], fn($p) => $p !== '?'))) ?: '<i>unknown</i>'],
        ['Features', 'Static features configured for this node in slurm.conf. Can be used in job constraints.', $features($node['features'] ?? [])],
        ['Active features', 'Features that are currently active on the node.', $features($node['active_features'] ?? [])],
        ['TRES', 'Trackable resources of the node.', '<span class="monospaced">' . $text($node['tres']) . '</span>'],
        ['TRES used', 'Trackable resources currently allocated to jobs.', '<span class="monospaced">' . $text($node['tres_used']) . '</span>'],
        ['Weight', 'Scheduling weight: nodes with a lower weight are allocated first.', $node['weight']],
    ));
    $contents .= _detail_section('System', array(
        ['Hostname', 'Hostname of the node.', $text($node['hostname'])],
        ['Address', 'Address under which slurmctld reaches the node.', $text($node['address'])],
        ['Architecture', 'CPU architecture of the node.', $text($node['architecture'])],
        ['Boards', 'Number of baseboards in the node.', (int)$node['boards']],
        ['Operating system', 'Operating system and kernel of the node.', $text($node['operating_system'])],
        ['Boot time', 'When the node was booted.', $text($node['boot_time']) . _format_uptime($node['boot_time'])],
        ['Slurm version', 'Version of slurmd on the node.', $text($node['slurm_version'])],
    ));

    // Jobs that currently run on this node
    $jobs = array_filter(
        $dao->get_jobs(),
        fn($job) => in_array('RUNNING', $job['job_state'], TRUE) && \utils\node_is_in_nodelist($node_name, $job['nodes'])
    );
    $contents .= '<h3>Running jobs</h3>';
    if (empty($jobs)) {
        $contents .= '<p class="text-muted">No jobs are running on this node.</p>';
    } else {
        $contents .= '<div class="table-responsive tableFixHead"><table class="table" id="nodejobs-table"><thead><tr>'
            . '<th>ID</th><th>Name</th><th>Partition</th><th>User</th><th>State</th><th>Start time</th><th>Time limit</th><th>Nodelist</th><th></th>'
            . '</tr></thead><tbody>';
        foreach ($jobs as $job) {
            $partition_e = htmlspecialchars($job['partition'], ENT_QUOTES, 'UTF-8');
            $contents .= '<tr>'
                . '<td>' . (int)$job['job_id'] . '</td>'
                . '<td class="breakable">' . htmlspecialchars($job['job_name'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td><a href="?action=partitions&partition_name=' . $partition_e . '">' . $partition_e . '</a></td>'
                . '<td>' . htmlspecialchars($job['user_name'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . \utils\get_job_state_view($job) . '</td>'
                . '<td>' . htmlspecialchars($job['time_start'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars($job['time_limit'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td>' . htmlspecialchars($job['nodes'], ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td><a href="?action=job&job_id=' . (int)$job['job_id'] . '" class="btn btn-sm btn-outline-primary">Details</a></td>'
                . '</tr>';
        }
        $contents .= '</tbody></table></div>';
    }
    return $contents;
}
