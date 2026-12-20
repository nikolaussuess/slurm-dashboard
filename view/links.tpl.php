<?php

namespace view\actions;

/** Number of nodes per row shown in tables (e.g. of jobs); the detail pages list all of them. */
const NODES_SHOWN_IN_TABLES = 5;

/**
 * Links a name to a detail page.
 * @param string $action Action of the detail page, e.g. "nodes".
 * @param string $param Name of the URL parameter that holds the name, e.g. "node_name".
 * @param string $name Name to link.
 * @return string Escaped HTML.
 */
function _link_to(string $action, string $param, string $name) : string {
    return '<a href="?action=' . $action . '&amp;' . $param . '=' . htmlspecialchars(urlencode($name), ENT_QUOTES, 'UTF-8') . '">'
        . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '</a>';
}

/**
 * Links the nodes of a nodelist to their detail pages.
 * @param string $nodelist Nodelist string from Slurm, e.g. node[01-03].
 * @param array $node_names Names of the existing nodes; other names (e.g. removed nodes) are not linked.
 * @param ?int $max Maximum number of nodes shown; NULL shows all.
 * @param string $more_url Link target of the "… (n in total)" text if nodes are cut off because of $max.
 * @return string Escaped HTML; the escaped nodelist if it cannot be expanded (e.g. '?').
 */
function link_nodelist(string $nodelist, array $node_names, ?int $max = NULL, string $more_url = '') : string {
    $nodes = \utils\expand_nodelist($nodelist);
    if (empty($nodes))
        return htmlspecialchars($nodelist, ENT_QUOTES, 'UTF-8');
    $html = implode(', ', array_map(
        fn($n) => in_array($n, $node_names, TRUE) ? _link_to('nodes', 'node_name', $n) : htmlspecialchars($n, ENT_QUOTES, 'UTF-8'),
        $max === NULL ? $nodes : array_slice($nodes, 0, $max)));
    if ($max !== NULL && count($nodes) > $max)
        $html .= ', <a href="' . htmlspecialchars($more_url, ENT_QUOTES, 'UTF-8') . '" title="' . htmlspecialchars($nodelist, ENT_QUOTES, 'UTF-8') . '">… ('
            . count($nodes) . ' in total)</a>';
    return $html;
}

/**
 * Links the partitions of a comma-separated partition list to their detail pages.
 * @param string $partitions Comma-separated partition names.
 * @param array $partition_names Names of the existing partitions; other names are not linked.
 * @return string Escaped HTML.
 */
function link_partitions(string $partitions, array $partition_names) : string {
    return implode(', ', array_map(
        fn($p) => in_array($p, $partition_names, TRUE) ? _link_to('partitions', 'partition_name', $p) : htmlspecialchars($p, ENT_QUOTES, 'UTF-8'),
        array_filter(explode(',', $partitions), fn($p) => $p !== '')));
}

/**
 * Links an account to its detail page.
 * @param string $account Account name.
 * @return string Escaped HTML; the plain text for an empty name.
 */
function link_account(string $account) : string {
    return $account !== '' ? _link_to('accounts', 'account_name', $account) : '';
}

/**
 * Checks whether the current user may view the detail page of a user (privileged users and the user themselves).
 * @param string $user User name.
 * @return bool TRUE if the current user may view the page.
 */
function may_view_user(string $user) : bool {
    return \auth\current_user_is_privileged() || $user === ($_SESSION['USER'] ?? NULL);
}

/**
 * Links a user to their detail page. The link is disabled if the current user may not view the page.
 * @param string $user User name.
 * @param ?string $label Text of the link; NULL shows the user name.
 * @return string Escaped HTML; the escaped label for an empty user name.
 */
function link_user(string $user, ?string $label = NULL) : string {
    $label_e = htmlspecialchars($label ?? $user, ENT_QUOTES, 'UTF-8');
    if ($user === '')
        return $label_e;
    if ( ! may_view_user($user))
        return '<a class="link-disabled" role="link" aria-disabled="true" title="Only admins can view the details of other users.">' . $label_e . '</a>';
    return '<a href="?action=users&amp;user_name=' . htmlspecialchars(urlencode($user), ENT_QUOTES, 'UTF-8') . '">' . $label_e . '</a>';
}
