<?php

namespace view\actions;

use TemplateLoader;

/**
 * Renders the accounts overview table.
 * @param array $accounts Array of raw slurmdb account objects.
 * @return string Rendered HTML.
 */
function get_accounts_list(array $accounts): string {
    $contents = '';
    if (\auth\current_user_is_admin())
        $contents .= '<a href="?action=accounts&do=add"><button type="button" class="btn btn-success mb-3">Add new account</button></a>';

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

    foreach ($accounts as $account_arr) {
        $deleted  = in_array('DELETED', $account_arr['flags'] ?? [], TRUE);
        $name_e   = htmlspecialchars($account_arr['name'], ENT_QUOTES, 'UTF-8');
        $desc_e   = htmlspecialchars($account_arr['description'] ?? '', ENT_QUOTES, 'UTF-8');
        $org_e    = htmlspecialchars($account_arr['organization'] ?? '', ENT_QUOTES, 'UTF-8');

        if ($deleted)
            $contents .= '<tr class="deleted-user" title="Account was deleted.">';
        else
            $contents .= '<tr>';

        $contents .= '<td><a href="?action=accounts&account_name=' . $name_e . '">' . $name_e . '</a>'
            . ($deleted ? ' <em>(deleted)</em>' : '') . '</td>';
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
 * @param array $account_arr Raw slurmdb account object.
 * @param array|null $root_assoc Account-level association (user=""), or NULL if unavailable.
 * @return string Rendered HTML.
 */
function get_account_view(string $account_name, array $account_arr, ?array $root_assoc): string {
    $name_e = htmlspecialchars($account_name, ENT_QUOTES, 'UTF-8');

    $contents  = '<a href="?action=accounts"><button type="button" class="btn btn-secondary">Back to accounts</button></a>';
    if (\auth\current_user_is_admin())
        $contents .= ' <a href="?action=accounts&do=edit&account_name=' . $name_e . '">'
            . '<button type="button" class="btn btn-primary">Edit account</button></a>';

    $deleted = in_array('DELETED', $account_arr['flags'] ?? [], TRUE);
    $status  = $deleted
        ? '<span style="color: red">&#10007;</span> deleted'
        : '<span style="color: darkgreen">&#9989;</span> active';

    // $root_assoc may be NULL if the API did not return an account-level association.
    $assoc    = $root_assoc ?? [];
    $desc_e   = htmlspecialchars($account_arr['description'] ?? '', ENT_QUOTES, 'UTF-8');
    $org_e    = htmlspecialchars($account_arr['organization'] ?? '', ENT_QUOTES, 'UTF-8');
    $parent_e = htmlspecialchars($assoc['parent_account'] ?? '', ENT_QUOTES, 'UTF-8');
    $shares   = isset($assoc['shares']) ? (int)$assoc['shares'] : NULL;
    $def_qos  = htmlspecialchars($assoc['default_qos'] ?? '', ENT_QUOTES, 'UTF-8');

    $contents .= '<table class="table table-bordered mt-3" style="max-width: 600px">';
    $contents .= '<tr><th>Name</th><td><code>' . $name_e . '</code></td></tr>';
    $contents .= '<tr><th>Status</th><td>' . $status . '</td></tr>';
    $contents .= '<tr><th>Description</th><td>' . ($desc_e !== '' ? $desc_e : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Organization</th><td>' . ($org_e !== '' ? $org_e : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Parent Account</th><td>' . ($parent_e !== '' ? $parent_e : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Fairshare (Shares)</th><td>' . ($shares !== NULL ? $shares : '<i>–</i>') . '</td></tr>';
    $contents .= '<tr><th>Default QOS</th><td>' . ($def_qos !== '' ? $def_qos : '<i>–</i>') . '</td></tr>';

    // Coordinators
    $coordinators = $account_arr['coordinators'] ?? [];
    if (!empty($coordinators)) {
        $coord_names = array_map(
            fn($c) => htmlspecialchars($c['name'] ?? $c['user'] ?? '', ENT_QUOTES, 'UTF-8'),
            $coordinators
        );
        $contents .= '<tr><th>Coordinators</th><td>' . implode(', ', $coord_names) . '</td></tr>';
    } else {
        $contents .= '<tr><th>Coordinators</th><td><i>–</i></td></tr>';
    }

    $contents .= '</table>';

    return $contents;
}

/**
 * Renders the add-account or edit-account form.
 * @param bool $is_edit TRUE for edit mode, FALSE for add mode.
 * @param array|null $account_arr Current account object from slurmdb (edit mode only).
 * @param array|null $root_assoc Current account-level association (edit mode only).
 * @param array $all_accounts All existing account names (for parent select).
 * @param array $all_users All existing Slurm usernames (for coordinators multiselect).
 * @param array $all_qos All existing QOS names (for default_qos select).
 * @return string Rendered HTML form.
 */
function get_account_form(bool $is_edit, ?array $account_arr, ?array $root_assoc, array $all_accounts, array $all_users, array $all_qos): string {
    $current_desc        = '';
    $current_org         = '';
    $current_parent      = '';
    $current_shares      = '';
    $current_default_qos = '';
    $current_coordinators = [];

    if ($is_edit && $account_arr !== NULL) {
        // $root_assoc may be NULL if the API did not return an account-level association.
        $assoc               = $root_assoc ?? [];
        $current_desc        = $account_arr['description'] ?? '';
        $current_org         = $account_arr['organization'] ?? '';
        $current_parent      = $assoc['parent_account'] ?? '';
        $current_shares      = isset($assoc['shares']) ? (int)$assoc['shares'] : '';
        $current_default_qos = $assoc['default_qos'] ?? '';
        foreach ($account_arr['coordinators'] ?? [] as $c)
            $current_coordinators[] = $c['name'] ?? $c['user'] ?? '';
    }

    // Parent account <select>: first option is "— none / keep current —".
    $parent_options = '<option value=""' . ($current_parent === '' ? ' selected' : '') . '>&mdash; (none) &mdash;</option>';
    foreach ($all_accounts as $acc) {
        if ($is_edit && $account_arr !== NULL && $acc === $account_arr['name'])
            continue; // Cannot be its own parent.
        $acc_e    = htmlspecialchars($acc, ENT_QUOTES, 'UTF-8');
        $selected = ($acc === $current_parent) ? ' selected' : '';
        $parent_options .= "<option value=\"{$acc_e}\"{$selected}>{$acc_e}</option>";
    }

    // Default QOS <select>: first option is "— none / keep current —".
    $qos_options = '<option value=""' . ($current_default_qos === '' ? ' selected' : '') . '>&mdash; (none) &mdash;</option>';
    foreach ($all_qos as $qos) {
        $qos_e    = htmlspecialchars($qos, ENT_QUOTES, 'UTF-8');
        $selected = ($qos === $current_default_qos) ? ' selected' : '';
        $qos_options .= "<option value=\"{$qos_e}\"{$selected}>{$qos_e}</option>";
    }

    // Coordinators <option> list for multiselect.
    $coord_options = '';
    foreach ($all_users as $user) {
        $user_e   = htmlspecialchars($user, ENT_QUOTES, 'UTF-8');
        $selected = in_array($user, $current_coordinators, TRUE) ? ' selected' : '';
        $coord_options .= "<option value=\"{$user_e}\"{$selected}>{$user_e}</option>";
    }

    if ($is_edit && $account_arr !== NULL) {
        $account_name_e = htmlspecialchars($account_arr['name'], ENT_QUOTES, 'UTF-8');
        $form_title     = 'Edit account ' . $account_name_e;
        $name_field     = '<p class="form-control-plaintext mb-0"><code>' . $account_name_e . '</code></p>'
            . '<input type="hidden" name="account_name" value="' . $account_name_e . '">';
        $form_action    = '?action=accounts&do=edit&account_name=' . $account_name_e;
        $submit_label   = 'Save Changes';
        $cancel_url     = '?action=accounts&account_name=' . $account_name_e;
    } else {
        $form_title   = 'Add new account';
        $name_field   = '<input type="text" class="form-control" id="account_name" name="account_name"'
            . ' placeholder="e.g. physics" required pattern="[a-z_][a-z0-9_-]{0,254}">';
        $form_action  = '?action=accounts&do=add';
        $submit_label = 'Add Account';
        $cancel_url   = '?action=accounts';
    }

    $tpl = new TemplateLoader('edit_account_form.html');
    $tpl->setParam('FORM_TITLE',              $form_title);
    $tpl->setParam('FORM_ACTION',             $form_action);
    $tpl->setParam('NAME_FIELD',              $name_field);
    $tpl->setParam('DESCRIPTION',             htmlspecialchars($current_desc, ENT_QUOTES, 'UTF-8'));
    $tpl->setParam('ORGANIZATION',            htmlspecialchars($current_org,  ENT_QUOTES, 'UTF-8'));
    $tpl->setParam('PARENT_ACCOUNT_OPTIONS',  $parent_options);
    $tpl->setParam('SHARES',                  (string)$current_shares);
    $tpl->setParam('DEFAULT_QOS_OPTIONS',     $qos_options);
    $tpl->setParam('COORDINATORS_OPTIONS',    $coord_options);
    $tpl->setParam('CSRF_TOKEN',              \auth\get_csrf_token());
    $tpl->setParam('SUBMIT_LABEL',            $submit_label);
    $tpl->setParam('CANCEL_URL',              $cancel_url);
    return $tpl->build();
}
