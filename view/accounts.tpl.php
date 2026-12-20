<?php

namespace view\actions;

use TemplateLoader;

/**
 * Renders the accounts overview table.
 * @param array $accounts Array of raw slurmdb account objects.
 * @param array $account_parents Map of account name => parent account name, as returned by
 *                               Client::get_account_parents(). Used to show the account hierarchy.
 * @return string Rendered HTML.
 */
function get_accounts_list(array $accounts, array $account_parents): string {
    $contents = '';
    if (\auth\current_user_is_admin())
        $contents .= '<a href="?action=accounts&do=add" class="btn btn-success btn-sm mb-2">Add new account</a>';

    $contents .= <<<EOF
<div class="table-responsive tableFixHead">
    <table class="table" id="accounts-table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Description</th>
                <th>Organization</th>
                <th>Actions</th>
            </tr>
        </thead>
        <tbody>
EOF;

    $accounts_by_name = array_column($accounts, NULL, 'name');
    foreach (sort_accounts_hierarchically(array_keys($accounts_by_name), $account_parents) as [$account, $guides]) {
        $account_arr = $accounts_by_name[$account];
        $deleted  = in_array('DELETED', $account_arr['flags'] ?? [], TRUE);
        $name_e   = htmlspecialchars($account_arr['name'], ENT_QUOTES, 'UTF-8');
        $desc_e   = htmlspecialchars($account_arr['description'] ?? '', ENT_QUOTES, 'UTF-8');
        $org_e    = htmlspecialchars($account_arr['organization'] ?? '', ENT_QUOTES, 'UTF-8');

        if ($deleted)
            $contents .= '<tr class="deleted-user" title="Account was deleted.">';
        else
            $contents .= '<tr>';

        $contents .= get_account_tree_cell($guides,
            '<a href="?action=accounts&account_name=' . $name_e . '">' . $name_e . '</a>'
            . ($deleted ? ' <em>(deleted)</em>' : ''));
        $contents .= '<td>' . $desc_e . '</td>';
        $contents .= '<td>' . $org_e . '</td>';
        $contents .= '<td>';
        if (\auth\current_user_is_admin() && !$deleted)
            $contents .= '<a href="?action=accounts&do=edit&account_name=' . $name_e . '" class="btn btn-sm btn-primary">Edit</a>';
        $contents .= '</td>';
        $contents .= '</tr>';
    }

    $contents .= <<<EOF
        </tbody>
    </table>
</div>
EOF;

    return $contents;
}

/**
 * Renders the detail view for a single account.
 * @param string $account_name Account name.
 * @param array $account_arr Account as returned by Client::get_account().
 * @param ?array $root_assoc Account-level association as returned by Client::get_account_root_association(), or NULL if unavailable.
 * @param string[] $account_users Sorted list of usernames with an association under this account.
 * @return string Rendered HTML.
 */
function get_account_view(string $account_name, array $account_arr, ?array $root_assoc, array $account_users = []): string {
    $name_e = htmlspecialchars($account_name, ENT_QUOTES, 'UTF-8');

    $contents  = '<a href="?action=accounts" class="btn btn-outline-secondary btn-sm mb-2">Back to accounts</a>';
    if (\auth\current_user_is_admin())
        $contents .= ' <a href="?action=accounts&do=edit&account_name=' . $name_e . '" class="btn btn-primary btn-sm mb-2">Edit account</a>'
            . ' <a href="?action=accounts&do=delete&account_name=' . $name_e . '" class="btn btn-danger btn-sm mb-2">Delete account</a>';

    $deleted = in_array('DELETED', $account_arr['flags'] ?? [], TRUE);
    $status  = $deleted
        ? '<span style="color: red">&#10007;</span> deleted'
        : '<span style="color: darkgreen">&#9989;</span> active';

    $desc_e   = htmlspecialchars($account_arr['description'] ?? '', ENT_QUOTES, 'UTF-8');
    $org_e    = htmlspecialchars($account_arr['organization'] ?? '', ENT_QUOTES, 'UTF-8');
    $parent_e = link_account($root_assoc['parent_account'] ?? '');

    $contents .= '<table class="table table-bordered mt-3" style="max-width: 600px">';
    $contents .= '<tr><th>Name</th><td><code>' . $name_e . '</code></td></tr>';
    $contents .= '<tr><th>Status</th><td>' . $status . '</td></tr>';
    $contents .= '<tr><th>Description</th><td>' . ($desc_e !== '' ? $desc_e : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Organization</th><td>' . ($org_e !== '' ? $org_e : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Parent Account</th><td>' . ($parent_e !== '' ? $parent_e : '<i>–</i>') . '</td></tr>';
    if (($root_assoc['lineage'] ?? '') !== '')
        $contents .= '<tr><th>Lineage</th><td><code>' . htmlspecialchars($root_assoc['lineage'], ENT_QUOTES, 'UTF-8') . '</code></td></tr>';
    if (($root_assoc['comment'] ?? '') !== '')
        $contents .= '<tr><th>Comment</th><td>' . htmlspecialchars($root_assoc['comment'], ENT_QUOTES, 'UTF-8') . '</td></tr>';
    $contents .= '<tr><th>Fairshare</th><td>' . (isset($root_assoc['shares']) ? (int)$root_assoc['shares'] : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Priority</th><td>' . (isset($root_assoc['priority']) ? (int)$root_assoc['priority'] : '<i>–</i>') . '</td></tr>';
    $qos_e = htmlspecialchars(implode(', ', $root_assoc['qos'] ?? []), ENT_QUOTES, 'UTF-8');
    $contents .= '<tr><th>QOS</th><td>' . ($qos_e !== '' ? $qos_e : '<i>–</i>') . '</td></tr>';
    $default_qos_e = htmlspecialchars($root_assoc['default_qos'] ?? '', ENT_QUOTES, 'UTF-8');
    $contents .= '<tr><th>Default QOS</th><td>' . ($default_qos_e !== '' ? $default_qos_e : '<i>–</i>') . '</td></tr>';

    // Coordinators
    $coordinators = $account_arr['coordinators'] ?? [];
    if (!empty($coordinators)) {
        $contents .= '<tr><th>Coordinators</th><td>' . implode(', ', array_map(link_user(...), $coordinators)) . '</td></tr>';
    } else {
        $contents .= '<tr><th>Coordinators</th><td><i>–</i></td></tr>';
    }

    $contents .= '</table>';

    // Limits: only the ones that are set. Grp* apply to the whole account, Max* are inherited by its users.
    $limits = array_filter($root_assoc['limits'] ?? [], fn($v) => $v !== NULL);
    // Foldable cards like the sections of the job detail page: limits open, users closed
    $contents .= '<details class="card job-section mt-4 mb-3" style="max-width: 600px" open><summary class="card-header">Limits</summary>';
    if (empty($limits)) {
        $contents .= '<div class="card-body"><p class="text-muted mb-0">No limits are set for this account.</p></div>';
    } else {
        $contents .= '<table class="table">';
        foreach (array(
            'Account total (Grp*)' => array(
                'grp_jobs' => 'GrpJobs', 'grp_submit_jobs' => 'GrpSubmitJobs', 'grp_jobs_accrue' => 'GrpJobsAccrue',
                'grp_wall' => 'GrpWall', 'grp_tres' => 'GrpTRES', 'grp_tres_mins' => 'GrpTRESMins',
                'grp_tres_run_mins' => 'GrpTRESRunMins',
            ),
            'Default per user / job (Max*)' => array(
                'max_jobs' => 'MaxJobs', 'max_submit_jobs' => 'MaxSubmitJobs', 'max_jobs_accrue' => 'MaxJobsAccrue',
                'max_wall' => 'MaxWall', 'max_tres_per_job' => 'MaxTRES', 'max_tres_per_node' => 'MaxTRESPerNode',
                'max_tres_mins_per_job' => 'MaxTRESMins',
            ),
        ) as $group_label => $fields) {
            $rows = '';
            foreach ($fields as $key => $label) {
                if (!isset($limits[$key]))
                    continue;
                // Wall limits are given in minutes
                $rows .= '<tr><th>' . $label . '</th><td><code>' . htmlspecialchars(
                    str_ends_with($key, '_wall')
                        ? sprintf('%d-%02d:%02d:00', intdiv($limits[$key], 1440), intdiv($limits[$key] % 1440, 60), $limits[$key] % 60)
                        : (string)$limits[$key],
                    ENT_QUOTES, 'UTF-8') . '</code></td></tr>';
            }
            if ($rows !== '')
                $contents .= '<tr><th colspan="2" class="table-secondary">' . $group_label . '</th></tr>' . $rows;
        }
        $contents .= '</table>';
    }
    $contents .= '</details>';

    $contents .= '<details class="card job-section mb-3" style="max-width: 600px"><summary class="card-header">Users (' . count($account_users) . ')</summary>'
        . '<div class="card-body">';
    if (empty($account_users)) {
        $contents .= '<p class="text-muted mb-0">No users are associated with this account.</p>';
    } else {
        $contents .= '<ul class="mb-0">';
        foreach ($account_users as $user) {
            $contents .= '<li>' . link_user($user) . '</li>';
        }
        $contents .= '</ul>';
    }

    return $contents . '</div></details>';
}

/**
 * Renders the delete-account confirmation form.
 * @param string $account_name Name of the account to delete.
 * @return string Rendered HTML.
 */
function get_delete_account_confirm(string $account_name): string {
    $name_e = htmlspecialchars($account_name, ENT_QUOTES, 'UTF-8');
    $cancel = '?action=accounts&account_name=' . $name_e;
    return '<div class="alert alert-danger" role="alert">'
        . '<strong>Delete account <code>' . $name_e . '</code>?</strong><br>'
        . 'This will permanently remove the account and all its associations from slurmdb.'
        . '</div>'
        . '<form method="post" action="?action=accounts&do=delete&account_name=' . $name_e . '">'
        . '<input type="hidden" name="csrf_token" value="' . \auth\get_csrf_token() . '">'
        . '<button type="submit" class="btn btn-danger">Yes, really delete</button>'
        . ' <a href="' . $cancel . '" class="btn btn-secondary">Cancel</a>'
        . '</form>';
}

/**
 * Renders the add-account or edit-account form.
 * @param bool $is_edit TRUE for edit mode, FALSE for add mode.
 * @param ?array $account_arr Account as returned by Client::get_account() (edit mode only).
 * @param ?array $root_assoc Account-level association as returned by Client::get_account_root_association() (edit mode only).
 * @param array $all_accounts All existing account names (for parent select).
 * @param array $all_qos All existing QOS names (for default_qos select).
 * @return string Rendered HTML form.
 */
function get_account_form(bool $is_edit, ?array $account_arr, ?array $root_assoc, array $all_accounts, array $all_qos): string {
    $current_desc = '';
    $current_org  = '';

    if ($is_edit && $account_arr !== NULL) {
        $current_desc = $account_arr['description'] ?? '';
        $current_org  = $account_arr['organization'] ?? '';
    }

    // Association fields (parent, shares, default QOS) are only shown for new accounts.
    // The Slurm REST API v0.0.43 does not support modifying these fields for existing accounts.
    if (!$is_edit) {
        $parent_options = '<option value="">&mdash; (none) &mdash;</option>';
        foreach ($all_accounts as $acc) {
            $acc_e          = htmlspecialchars($acc, ENT_QUOTES, 'UTF-8');
            $parent_options .= "<option value=\"{$acc_e}\">{$acc_e}</option>";
        }
        $qos_options = '<option value="">&mdash; (none) &mdash;</option>';
        foreach ($all_qos as $qos) {
            $qos_e       = htmlspecialchars($qos, ENT_QUOTES, 'UTF-8');
            $qos_options .= "<option value=\"{$qos_e}\">{$qos_e}</option>";
        }
        $assoc_fields = '    <div class="mb-3">'
            . '<label for="parent_account" class="form-label">Parent Account</label>'
            . '<select class="form-control" id="parent_account" name="parent_account">' . $parent_options . '</select>'
            . '<div class="form-text">Account that this account is a child of in the hierarchy.</div>'
            . '</div>' . "\n"
            . '    <div class="mb-3">'
            . '<label for="shares" class="form-label">Fairshare (Shares)</label>'
            . '<input type="number" class="form-control" id="shares" name="shares" value="" min="0" style="max-width: 200px">'
            . '<div class="form-text">Relative fairshare weight of this account.</div>'
            . '</div>' . "\n"
            . '    <div class="mb-3">'
            . '<label for="default_qos" class="form-label">Default QOS</label>'
            . '<select class="form-control" id="default_qos" name="default_qos">' . $qos_options . '</select>'
            . '</div>';
    } else {
        $assoc_fields = '';
    }

    if ($is_edit && $account_arr !== NULL) {
        $account_name_e = htmlspecialchars($account_arr['name'], ENT_QUOTES, 'UTF-8');
        $name_field     = '<p class="form-control-plaintext mb-0"><code>' . $account_name_e . '</code></p>'
            . '<input type="hidden" name="account_name" value="' . $account_name_e . '">';
        $form_action    = '?action=accounts&do=edit&account_name=' . $account_name_e;
        $submit_label   = 'Save Changes';
        $cancel_url     = '?action=accounts&account_name=' . $account_name_e;
    } else {
        $name_field   = '<input type="text" class="form-control" id="account_name" name="account_name"'
            . ' placeholder="e.g. physics" required pattern="[a-z_][a-z0-9_\\-]{0,254}">';
        $form_action  = '?action=accounts&do=add';
        $submit_label = 'Add Account';
        $cancel_url   = '?action=accounts';
    }

    $tpl = new TemplateLoader('edit_account_form.html');
    $tpl->setParam('FORM_ACTION',             $form_action);
    $tpl->setParam('NAME_FIELD',              $name_field);
    $tpl->setParam('DESCRIPTION',             htmlspecialchars($current_desc, ENT_QUOTES, 'UTF-8'));
    $tpl->setParam('ORGANIZATION',            htmlspecialchars($current_org,  ENT_QUOTES, 'UTF-8'));
    $tpl->setParam('ASSOC_FIELDS',            $assoc_fields);
    $tpl->setParam('CSRF_TOKEN',              \auth\get_csrf_token());
    $tpl->setParam('SUBMIT_LABEL',            $submit_label);
    $tpl->setParam('CANCEL_URL',              $cancel_url);
    return $tpl->build();
}
