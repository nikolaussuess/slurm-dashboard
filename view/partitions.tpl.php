<?php

namespace view\actions;

/**
 * Summarizes node states, e.g. "2 idle, 1 mixed+drain".
 * @param array $node_states Node states as in Client::get_partition()['node_states'].
 * @return string Escaped HTML; "no nodes" if the list is empty.
 */
function _partition_node_state_summary(array $node_states): string {
    if (empty($node_states))
        return '<i>no nodes</i>';

    $counts = array_count_values(array_map(
        fn($n) => strtolower(implode('+', $n['state'])),
        $node_states
    ));
    ksort($counts);
    $parts = [];
    foreach ($counts as $state => $count)
        $parts[] = $count . ' ' . htmlspecialchars($state, ENT_QUOTES, 'UTF-8');
    return implode(', ', $parts);
}

/**
 * Links a node name to its detail page.
 * @param string $node_name Name of the node.
 * @return string Escaped HTML.
 */
function _partition_node_link(string $node_name): string {
    $name_e = htmlspecialchars($node_name, ENT_QUOTES, 'UTF-8');
    return '<a href="?action=nodes&node_name=' . $name_e . '" class="monospaced">' . $name_e . '</a>';
}

/**
 * Formats a list of names, or a fallback text if the list is empty.
 * @param string[] $names Names to show.
 * @param string $empty_text Text shown if $names is empty (e.g. "all").
 * @param ?\Closure $render Renders a name as escaped HTML, e.g. link_account(); NULL escapes it.
 * @return string Escaped HTML.
 */
function _partition_name_list(array $names, string $empty_text, ?\Closure $render = NULL): string {
    $render ??= fn($n) => htmlspecialchars($n, ENT_QUOTES, 'UTF-8');
    return empty($names)
        ? '<i>' . htmlspecialchars($empty_text, ENT_QUOTES, 'UTF-8') . '</i>'
        : '<code>' . implode('</code>, <code>', array_map($render, $names)) . '</code>';
}

/**
 * Renders items as a bulleted list for a table cell.
 * @param string[] $items_html Items as escaped HTML.
 * @return string Escaped HTML.
 */
function _partition_bullet_list(array $items_html): string {
    return '<ul>' . implode('', array_map(fn($i) => '<li>' . $i . '</li>', $items_html)) . '</ul>';
}

/**
 * Renders a label cell with an info tooltip, like the job detail page.
 * @param string $label Label text (plain text).
 * @param string $tooltip Explanation shown in the tooltip (plain text).
 * @return string Rendered HTML of the label cell.
 */
function _detail_label_cell(string $label, string $tooltip): string {
    return '<td>' . htmlspecialchars($label, ENT_QUOTES, 'UTF-8')
        . ' <button type="button" class="btn p-0" data-bs-toggle="tooltip" data-bs-trigger="click focus" data-bs-placement="top"'
        . ' title="' . htmlspecialchars($tooltip, ENT_QUOTES, 'UTF-8') . '"><i title="Click here for more information">&#9432;</i></button></td>';
}

/**
 * Renders a foldable section of label/value rows, like the job detail page.
 * @param string $title Section title (plain text).
 * @param array $rows Rows as array(label, tooltip, value HTML).
 * @return string Rendered HTML.
 */
function _detail_section(string $title, array $rows): string {
    $contents = '<details class="card job-section mb-3" open>'
        . '<summary class="card-header">' . htmlspecialchars($title, ENT_QUOTES, 'UTF-8') . '</summary>'
        . '<div class="table-responsive"><table class="table job-table"><colgroup><col class="job-label"><col></colgroup>';
    foreach ($rows as [$label, $tooltip, $value])
        $contents .= '<tr>' . _detail_label_cell($label, $tooltip) . '<td>' . $value . '</td></tr>';
    return $contents . '</table></div></details>';
}

/**
 * Renders the list of all partitions.
 * @param array $partitions Partitions as returned by Client::get_partitions().
 * @param string $order_by "tier" (lowest tier first, then by name) or "name"; other values fall back to "tier".
 * @param string $nonce CSP nonce for inline scripts.
 * @return string Rendered HTML.
 */
function get_partitions_list(array $partitions, string $order_by, string $nonce): string {
    if (empty($partitions))
        return '<p class="text-muted">There are no partitions.</p>';

    if ($order_by !== 'name')
        $order_by = 'tier';
    usort($partitions, fn($a, $b) => ($order_by === 'tier' ? $a['priority_tier'] <=> $b['priority_tier'] : 0)
        ?: strnatcasecmp($a['name'], $b['name']));

    $contents = <<<EOF
<div class="d-flex align-items-center gap-2 justify-content-end mb-2">
    <b>Order by:</b>
    <select id="orderBySelect" class="form-select form-select-sm w-auto">
        <option value="tier">Tier</option>
        <option value="name">Partition</option>
    </select>
</div>
<script nonce="$nonce">
    const orderBySelect = document.getElementById("orderBySelect");
    orderBySelect.value = "$order_by";
    orderBySelect.addEventListener("change", function () {
        window.location.href = "?action=partitions&orderby=" + this.value;
    });
</script>
<div class="table-responsive tableFixHead">
    <table class="table" id="partitiontable-table">
        <thead>
            <tr>
                <th class="text-end">Tier</th>
                <th>Partition</th>
                <th>State</th>
                <th>Nodes</th>
                <th>CPUs</th>
                <th>Node states</th>
                <th>Allowed accounts</th>
                <th>Max. time</th>
                <th></th>
            </tr>
        </thead>
        <tbody>
EOF;
    // Long node lists are cut; the detail page lists all nodes
    $max_nodes_shown = 10;
    foreach ($partitions as $partition) {
        $name_e = htmlspecialchars($partition['name'], ENT_QUOTES, 'UTF-8');
        $contents .= '<tr>'
            . '<td class="text-end">' . $partition['priority_tier'] . '</td>'
            . '<td><a href="?action=partitions&partition_name=' . $name_e . '">' . $name_e . '</a></td>'
            . '<td>' . htmlspecialchars(implode(', ', $partition['state']), ENT_QUOTES, 'UTF-8') . '</td>'
            . '<td class="breakable">' . (empty($partition['node_states']) ? '<i>none</i>'
                : _partition_bullet_list(array_merge(
                    array_map(fn($n) => _partition_node_link($n['name']), array_slice($partition['node_states'], 0, $max_nodes_shown)),
                    count($partition['node_states']) > $max_nodes_shown
                        ? ['<a href="?action=partitions&partition_name=' . $name_e . '">… (' . count($partition['node_states']) . ' in total)</a>'] : []
                )))
            . '</td>'
            . '<td>' . $partition['cpus'] . '</td>'
            . '<td>' . _partition_node_state_summary($partition['node_states']) . '</td>'
            . '<td>' . (empty($partition['allowed_accounts']) ? '<i>all</i>'
                : _partition_bullet_list(array_map(fn($a) => '<code>' . link_account($a) . '</code>', $partition['allowed_accounts']))) . '</td>'
            . '<td>' . ($partition['max_time'] !== NULL ? _partition_minutes($partition['max_time']) : '<i>unlimited</i>') . '</td>'
            . '<td><a href="?action=partitions&partition_name=' . $name_e . '" class="btn btn-sm btn-outline-primary">Details</a></td>'
            . '</tr>';
    }
    return $contents . '</tbody></table></div>';
}

/**
 * Formats minutes as D-HH:MM:SS, like Slurm shows time limits.
 * @param int $minutes Duration in minutes.
 * @return string Formatted duration.
 */
function _partition_minutes(int $minutes): string {
    return sprintf('%d-%02d:%02d:00', intdiv($minutes, 1440), intdiv($minutes % 1440, 60), $minutes % 60);
}

/**
 * Renders the detail view of a partition.
 * @param array $partition Partition as returned by Client::get_partition().
 * @return string Rendered HTML.
 */
function get_partition_view(array $partition): string {
    // Values that are not set for the partition fall back to the global value in slurm.conf,
    // which slurmrestd does not provide.
    $cluster_default = '<i>– (cluster default)</i>';
    $mem = fn(?int $mib): string => $mib === NULL ? $cluster_default
        : ($mib % 1024 === 0 ? ($mib / 1024) . 'G' : $mib . 'M');

    $contents = '<a href="?action=partitions" class="btn btn-outline-secondary btn-sm mb-2">Back to partitions</a>';

    $contents .= _detail_section('General', array(
        ['Partition', 'Name of the partition.', '<code>' . htmlspecialchars($partition['name'], ENT_QUOTES, 'UTF-8') . '</code>'],
        ['State', 'UP: jobs are accepted and started. DOWN: jobs are accepted, but not started. DRAIN: no new jobs are accepted. INACTIVE: no jobs are accepted or started.',
            htmlspecialchars(implode(', ', $partition['state']), ENT_QUOTES, 'UTF-8')],
        ['Nodes', 'Nodes of the partition, as configured in slurm.conf.', $partition['nodes'] !== ''
            ? '<span class="monospaced">' . link_nodelist($partition['nodes'], array_column($partition['node_states'], 'name'), NODES_SHOWN_IN_TABLES, '#partitionnodes-table')
              . '</span> (' . $partition['node_count'] . ')'
            : '<i>none</i>'],
        ['CPUs', 'Total number of CPUs of all nodes in the partition.', $partition['cpus']],
        ['TRES', 'Trackable resources of all nodes in the partition.',
            $partition['tres'] !== '' ? '<span class="monospaced">' . htmlspecialchars($partition['tres'], ENT_QUOTES, 'UTF-8') . '</span>' : '<i>–</i>'],
    ));

    $contents .= _detail_section('Access', array(
        ['Allowed accounts', 'Only jobs of these accounts may run in the partition.', _partition_name_list($partition['allowed_accounts'], 'all', link_account(...))],
        ['Denied accounts', 'Jobs of these accounts may not run in the partition.', _partition_name_list($partition['denied_accounts'], 'none', link_account(...))],
        ['Allowed groups', 'Only users of these Unix groups may submit jobs to the partition.', _partition_name_list($partition['allowed_groups'], 'all')],
        ['Allowed QOS', 'Only jobs with one of these QOS may run in the partition.', _partition_name_list($partition['allowed_qos'], 'all')],
        ['Denied QOS', 'Jobs with one of these QOS may not run in the partition.', _partition_name_list($partition['denied_qos'], 'none')],
        ['Partition QOS', 'QOS whose limits apply to all jobs in the partition.', _partition_name_list($partition['qos'] !== NULL ? [$partition['qos']] : [], 'none')],
    ));

    $contents .= _detail_section('Scheduling', array(
        ['Priority tier', 'Jobs in partitions with a higher tier are scheduled first and may preempt jobs of partitions with a lower tier.', $partition['priority_tier']],
        ['Priority job factor', 'Partition factor of the job priority (multifactor priority plugin).', $partition['priority_job_factor']],
        ['OverSubscribe', 'Whether jobs share resources. NO: no sharing, YES:n / FORCE:n: up to n jobs per resource, EXCLUSIVE: whole nodes per job.',
            '<span class="monospaced">' . htmlspecialchars($partition['oversubscribe'], ENT_QUOTES, 'UTF-8') . '</span>'],
        ['Alternate', 'Partition that is used if this partition is not available.', $partition['alternate'] !== NULL
            ? '<a href="?action=partitions&partition_name=' . htmlspecialchars($partition['alternate'], ENT_QUOTES, 'UTF-8') . '">'
              . htmlspecialchars($partition['alternate'], ENT_QUOTES, 'UTF-8') . '</a>'
            : '<i>none</i>'],
    ));

    $contents .= _detail_section('Limits and defaults', array(
        ['Default time', 'Time limit of jobs that do not request one (--time).',
            $partition['default_time'] !== NULL ? _partition_minutes($partition['default_time']) : $cluster_default],
        ['Max. time', 'Maximum time limit of a job.',
            $partition['max_time'] !== NULL ? _partition_minutes($partition['max_time']) : '<i>unlimited</i>'],
        ['Over time limit', 'How long a job may run beyond its time limit before it is cancelled.',
            $partition['over_time_limit'] !== NULL ? $partition['over_time_limit'] . ' min' : $cluster_default],
        ['Grace time', 'Time a preempted job gets before it is cancelled or requeued.', $partition['grace_time'] . ' s'],
        ['Min. nodes per job', 'Minimum number of nodes a job must request.', $partition['min_nodes']],
        ['Max. nodes per job', 'Maximum number of nodes a job may request.', $partition['max_nodes'] ?? '<i>unlimited</i>'],
        ['Max. CPUs per node', 'Maximum number of CPUs that jobs of this partition may use on one node.', $partition['max_cpus_per_node'] ?? '<i>unlimited</i>'],
        ['Default memory per CPU', 'Memory per CPU of jobs that do not request memory (--mem, --mem-per-cpu).', $mem($partition['default_mem_per_cpu'])],
        ['Default memory per node', 'Memory per node of jobs that do not request memory (--mem, --mem-per-cpu).', $mem($partition['default_mem_per_node'])],
        ['Max. memory per CPU', 'Maximum memory a job may request per CPU.', $mem($partition['max_mem_per_cpu'])],
        ['Max. memory per node', 'Maximum memory a job may request per node.', $mem($partition['max_mem_per_node'])],
    ));

    // Nodes: summary and a list in the style of the job table
    $contents .= '<details class="card job-section mb-3" open><summary class="card-header">Nodes</summary>'
        . '<div class="card-body"><p class="mb-2">' . _partition_node_state_summary($partition['node_states']) . '</p>';
    if (!empty($partition['node_states'])) {
        $contents .= '<div class="table-responsive tableFixHead"><table class="table" id="partitionnodes-table">'
            . '<thead><tr><th>Node</th><th>State</th><th>Reason</th><th></th></tr></thead><tbody>';
        foreach ($partition['node_states'] as $node) {
            $node_e = htmlspecialchars($node['name'], ENT_QUOTES, 'UTF-8');
            $contents .= '<tr>'
                . '<td>' . _partition_node_link($node['name']) . '</td>'
                . '<td>' . htmlspecialchars(implode(', ', $node['state']), ENT_QUOTES, 'UTF-8') . '</td>'
                . '<td class="breakable">' . ($node['reason'] !== NULL ? htmlspecialchars($node['reason'], ENT_QUOTES, 'UTF-8') : '<i>–</i>') . '</td>'
                . '<td><a href="?action=nodes&node_name=' . $node_e . '" class="btn btn-sm btn-outline-primary">Details</a></td>'
                . '</tr>';
        }
        $contents .= '</tbody></table></div>';
    }
    return $contents . '</div></details>';
}
