<?php

namespace view\actions;

use Exception;
use TemplateLoader;

/**
 * Renders the filter form and the user list table. The filter is read from the GET parameters
 * filter_name, filter_account[] and show_deleted and applied server-side.
 * @param array $users Unfiltered user array as returned by Client::get_users() (with deleted users)
 * @param array $active_users User array as returned by Client::get_users(FALSE): active users with their
 *                            active associations only. The account filter only considers these associations.
 * @param string $nonce CSP nonce for the inline script that applies the deleted-users switch immediately
 * @return string Rendered HTML
 */
function get_users(array $users, array $active_users, string $nonce) : string {
    // Non-string values (e.g. ?filter_name[]=x) are ignored
    $filter_name     = is_string($_GET['filter_name'] ?? NULL) ? trim($_GET['filter_name']) : '';
    $filter_accounts = array_values(array_filter((array)($_GET['filter_account'] ?? []), 'is_string'));
    $show_deleted    = ($_GET['show_deleted'] ?? '') === '1';

    // With with_deleted, slurmrestd also returns soft-deleted associations without marking them as
    // deleted. So the account filter and the marking of deleted associations rely on the list without
    // deleted users and associations: account names per user (for the filter) and association IDs.
    $active_accounts  = [];
    $active_assoc_ids = [];
    foreach ($active_users as $user) {
        $active_accounts[$user['name']] = array_column($user['associations'] ?? [], 'account');
        foreach ($user['associations'] ?? [] as $assoc)
            $active_assoc_ids[(int)$assoc['id']] = TRUE;
    }

    // Offer every active account, independent of the current filter
    $all_accounts = array_unique(array_merge(...array_values($active_accounts)));
    sort($all_accounts);

    $account_options = '';
    foreach ($all_accounts as $account) {
        $account_e = htmlspecialchars($account, ENT_QUOTES, 'UTF-8');
        $account_options .= '<option value="' . $account_e . '"'
            . (in_array($account, $filter_accounts, TRUE) ? ' selected' : '') . '>' . $account_e . '</option>';
    }
    $filter_name_e    = htmlspecialchars($filter_name, ENT_QUOTES, 'UTF-8');
    $deleted_checked  = $show_deleted ? ' checked' : '';
    $total_count      = count($users);

    $users = \utils\filter_users($users, $active_accounts, $filter_name, $filter_accounts, $show_deleted);
    $shown_count = count($users);

    $contents = '';
    if (\auth\current_user_is_admin())
        $contents .= '<a href="?action=users&do=add" class="btn btn-success btn-sm mb-2">Add new user</a>';

    $contents .= <<<EOF
<form method="get" action="" class="mb-3 user-filter-form">
  <input type="hidden" name="action" value="users">
  <fieldset class="border rounded p-3">
    <legend class="w-auto">Filter users:</legend>
    <div class="row g-3 align-items-end">
        <div class="col-md-4">
            <label for="filter_name" class="form-label">User name contains:</label>
            <input type="text" class="form-control" id="filter_name" name="filter_name" value="$filter_name_e" autocomplete="off">
        </div>
        <div class="col-md-5">
            <label for="filter_account" class="form-label">Account (any of):
                <button type="button" class="btn p-0 border-0 lh-1 align-baseline" data-bs-toggle="tooltip" data-bs-trigger="click focus" data-bs-placement="top"
                        title="Only active associations are considered, so deleted users never match an account filter.">
                    <i title="Click here for more information">&#9432;</i>
                </button>
            </label>
            <select class="form-control multiselect-search" name="filter_account[]" id="filter_account" multiple>
                $account_options
            </select>
        </div>
        <div class="col-md-3">
            <div class="form-check form-switch mb-2">
                <input class="form-check-input" type="checkbox" role="switch" id="show_deleted" name="show_deleted" value="1"$deleted_checked>
                <label class="form-check-label" for="show_deleted">Show deleted users</label>
            </div>
        </div>
    </div>
    <div class="d-flex gap-2 mt-3">
        <button type="submit" class="btn btn-primary btn-sm">Filter</button>
        <a href="?action=users" class="btn btn-outline-secondary btn-sm">Reset</a>
    </div>
  </fieldset>
</form>
<script nonce="$nonce">
(function () {
    const showDeleted   = document.getElementById("show_deleted");
    const accountSelect = document.getElementById("filter_account");
    const switchWrapper = showDeleted.closest(".form-check");

    // Deleted users never match an account filter, so the switch has no effect while an account is selected.
    // The title is set on the wrapper, because disabled inputs do not show tooltips.
    function updateShowDeleted() {
        const hasAccount = accountSelect.selectedOptions.length > 0;
        showDeleted.disabled = hasAccount;
        switchWrapper.title = hasAccount
            ? "Has no effect while an account is selected (deleted users never match an account filter)."
            : "";
    }
    updateShowDeleted();
    accountSelect.addEventListener("change", updateShowDeleted);

    // Apply the switch immediately instead of waiting for the filter button
    showDeleted.addEventListener("change", function () {
        this.form.submit();
    });

    // A disabled input is not submitted. Keep the switch's state, so that it applies again
    // as soon as no account is selected anymore.
    showDeleted.form.addEventListener("formdata", function (e) {
        if (showDeleted.disabled && showDeleted.checked)
            e.formData.set("show_deleted", "1");
    });
})();
</script>
<div>Showing <span class="fw-bold">$shown_count of $total_count users</span>.</div>
EOF;

    $contents .= <<<EOF
<div class="table-responsive tableFixHead">
    <table class="table" id="usertable-table">
        <thead>
            <tr>
                <th>Name</th>
                <th>Accounts</th>
                <th>Privileges</th>
                <th>Full name</th>
                <th>Department</th>
            </tr>
        </thead>
        <tbody>
EOF;

    $ldap_client = NULL;
    if(\auth\LDAP::is_supported()){
        try {
            $ldap_client = new \auth\LDAP();
        } catch (Exception $e){
            addError(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }

    foreach($users as $user_arr) {

        $deleted = FALSE;
        if( isset($user_arr['flags']) && is_array($user_arr['flags']))
            $deleted = in_array("DELETED", $user_arr['flags']);

        $name_e = htmlspecialchars($user_arr['name'], ENT_QUOTES, 'UTF-8');
        if( $deleted ){
            $contents .= '<tr class="deleted-user" title="User was already deleted.">';
            $contents .=    '<td><a href="?action=users&user_name=' . $name_e . '">' . $name_e . '</a> <span class="badge badge-deleted">DELETED</span></td>';
        }
        else {
            $contents .= "<tr>";
            $contents .=    '<td><a href="?action=users&user_name=' . $name_e . '">' . $name_e . '</a></td>';
        }
        $contents .=    "<td><ul>";
        foreach($user_arr['associations'] ?? [] as $assoc){
            $account_e = htmlspecialchars($assoc['account'], ENT_QUOTES, 'UTF-8');
            // The list contains soft-deleted associations without a marker (see above), so an association
            // is deleted if it is missing in the active list. All associations of a deleted user are deleted.
            if(!isset($active_assoc_ids[(int)$assoc['id']]))
                $contents .= '<li class="text-secondary" title="Deleted association"><span class="text-danger">X</span> ' . $account_e . '</li>';
            // The default account is stored per cluster, but only the one of slurmrestd's local cluster
            // (= CLUSTER_NAME) is returned. So only mark it on that cluster (same as in get_user()).
            elseif(is_array($user_arr['default']) && $assoc['account'] == $user_arr['default']['account']
                   && ($assoc['cluster'] ?? '') === config('CLUSTER_NAME'))
                $contents .= '<li><b title="Default account">' . $account_e . '</b> (default)</li>';
            else
                $contents .= '<li>' . $account_e . '</li>';
        }
        $contents .=           "</ul></td>";
        if( implode(", ", $user_arr['administrator_level'] ?? []) == 'None' && in_array($user_arr['name'], config('PRIV_USERS')))
            $contents .=    "<td title='Web administrators have extended permissions in the dashboard but not in SLURM itself.'>Web admin</td>";
        elseif( implode(", ", $user_arr['administrator_level'] ?? []) == 'Administrator')
            $contents .=    '<td title="Admin on the whole SLURM cluster.">Slurm admin</td>';
        elseif( implode(", ", $user_arr['administrator_level'] ?? []) == 'None')
            $contents .=    '<td title="Normal user">-</td>';
        else
            $contents .=    "<td>" . htmlspecialchars(implode(", ", $user_arr['administrator_level'] ?? []), ENT_QUOTES, 'UTF-8') . "</td>";

        // LDAP
        if( ! \auth\LDAP::is_supported() || $user_arr['name'] == "root" || $ldap_client === NULL ){
            $contents .= '<td colspan="4"><i>No LDAP server available</i></td>';
        }
        else {
            $ldap_data = $ldap_client->get_data_for_user($user_arr['name']);
            if($ldap_data["count"] == 0){
                $contents .= '<td colspan="4"><i>No LDAP data available</i></td>';
            }
            else {
                for($i = 0; $i < $ldap_data["count"]; $i++){
                    $contents .=    "<td>" . htmlspecialchars($ldap_data[$i]["displayname"][0] ?? '', ENT_QUOTES, 'UTF-8') . "</td>";
                    $contents .=    "<td>" . htmlspecialchars($ldap_data[$i]["department"][0] ?? '', ENT_QUOTES, 'UTF-8');
                    if(isset($ldap_data[$i]["departmentnumber"]) && isset($ldap_data[$i]["departmentnumber"][0])){
                        $contents .= " (" . htmlspecialchars($ldap_data[$i]["departmentnumber"][0], ENT_QUOTES, 'UTF-8') . ")";
                    }
                    $contents .= "</td>";

                    break;
                }
            }
        }
        $contents .= '</tr>';
    }

    if(isset($ldap_client))
        unset($ldap_client);

    $contents .= <<<EOF
        </tbody>
    </table>
</div>
EOF;

    return $contents;
}

/**
 * Orders accounts depth-first along the account hierarchy, siblings alphabetically.
 * @param array $accounts Account names to order.
 * @param array $parents Map of account name => parent account name.
 * @return array List of [account name, guides] pairs, see add_account_subtree() for guides. Accounts
 *               whose parent is unknown or not in $accounts are treated as top-level accounts.
 */
function sort_accounts_hierarchically(array $accounts, array $parents): array {
    $is_listed = array_fill_keys($accounts, TRUE);
    $children  = [];
    $roots     = [];
    foreach ($accounts as $account) {
        $parent = $parents[$account] ?? '';
        if ($parent !== '' && $parent !== $account && isset($is_listed[$parent]))
            $children[$parent][] = $account;
        else
            $roots[] = $account;
    }

    sort($roots, SORT_STRING);
    $result = [];
    foreach ($roots as $root)
        add_account_subtree($root, [], $children, $result);

    // Accounts in a parent cycle are never reached from a root: append them flat
    $reached = array_column($result, 0);
    foreach ($accounts as $account) {
        if (!in_array($account, $reached, TRUE))
            $result[] = [$account, []];
    }
    return $result;
}

/**
 * Appends an account and, recursively, its children (alphabetically) to the result list.
 * @param string $account Account name.
 * @param bool[] $guides One entry per hierarchy level below the top level (so its length is the
 *                      depth of the account): TRUE if the ancestor on that level (the last entry:
 *                      the account itself) has further siblings below it, i.e. the tree line continues.
 * @param array $children Map of account name => list of child account names.
 * @param array $result List of [account name, guides] pairs to append to (by reference).
 */
function add_account_subtree(string $account, array $guides, array $children, array &$result): void {
    $result[] = [$account, $guides];
    $kids = $children[$account] ?? [];
    sort($kids, SORT_STRING);
    foreach ($kids as $i => $child)
        add_account_subtree($child, [...$guides, $i < count($kids) - 1], $children, $result);
}

/**
 * Renders a table cell with tree lines for an account in the account hierarchy.
 * @param bool[] $guides Tree line flags of the account, as returned by sort_accounts_hierarchically().
 * @param string $content HTML content of the cell (already escaped).
 * @return string Rendered <td> element.
 */
function get_account_tree_cell(array $guides, string $content): string {
    $depth = count($guides);
    $lines = '';
    foreach ($guides as $level => $continues) {
        $left = "calc(var(--tree-pad) + {$level} * var(--tree-indent))";
        // Vertical line to the siblings below (on the last level, it turns the branch into a "├")
        if ($continues)
            $lines .= '<span class="tree-line" style="left: ' . $left . '"></span>';
        if ($level === $depth - 1)
            $lines .= '<span class="tree-branch" style="left: ' . $left . '"></span>';
    }
    return '<td class="account-tree" style="padding-left: calc(var(--tree-pad) + ' . $depth . ' * var(--tree-indent))">'
        . $lines . $content . '</td>';
}

/**
 * Renders the add-user or edit-user form.
 * @param bool $is_edit TRUE for edit mode, FALSE for add mode.
 * @param array|null $user_arr Current user data from slurmdb (only required in edit mode).
 * @param array $all_accounts All available account names.
 * @param array $account_parents Map of account name => parent account name, as returned by
 *                               Client::get_account_parents(). Used to show the account hierarchy.
 * @return string Rendered HTML form.
 */
function get_user_form(bool $is_edit, ?array $user_arr, array $all_accounts, array $account_parents): string {
    $current_default_acc = '';
    $current_admin_level = 'None';
    $current_accounts    = [];

    if ($is_edit && $user_arr !== NULL) {
        $current_default_acc = $user_arr['default']['account'] ?? '';
        // administrator_level is an array; take the first entry (Slurm only sets one).
        $current_admin_level = $user_arr['administrator_level'][0] ?? 'None';
        foreach ($user_arr['associations'] as $assoc)
            $current_accounts[] = $assoc['account'];
    }

    // Build per-account table rows.
    $table = '<div class="table-responsive">'
        . '<table class="table table-sm table-bordered align-middle">'
        . '<thead class="table-light"><tr>'
        . '<th style="width:1%">Default</th>'
        . '<th>Account</th>'
        . '</tr></thead><tbody>';

    foreach (sort_accounts_hierarchically($all_accounts, $account_parents) as [$account, $guides]) {
        $account_e  = htmlspecialchars($account, ENT_QUOTES, 'UTF-8');
        // The default account is always treated as enabled (radio implies assignment).
        $enabled    = in_array($account, $current_accounts, TRUE) || ($account === $current_default_acc);
        $is_default = ($account === $current_default_acc);

        $radio    = '<input type="radio" class="form-check-input" name="default_account"'
            . ' value="' . $account_e . '"' . ($is_default ? ' checked' : '') . ' required>';
        $checkbox = '<input type="checkbox" class="form-check-input"'
            . ' name="account_enabled[' . $account_e . ']" value="1"' . ($enabled ? ' checked' : '') . '>';

        $table .= '<tr>'
            . '<td class="text-center">' . $radio . '</td>'
            . get_account_tree_cell($guides, '<label class="form-check-label">' . $checkbox . ' ' . $account_e . '</label>')
            . '</tr>';
    }

    $table .= '</tbody></table></div>';

    // Administrator level options (fixed set defined by Slurm).
    $admin_level_options = '';
    foreach (['None', 'Operator', 'Administrator'] as $level) {
        $level_e  = htmlspecialchars($level, ENT_QUOTES, 'UTF-8');
        $selected = ($level === $current_admin_level) ? ' selected' : '';
        $admin_level_options .= "<option value=\"{$level_e}\"{$selected}>{$level_e}</option>\n";
    }

    if ($is_edit && $user_arr !== NULL) {
        $username_e     = htmlspecialchars($user_arr['name'], ENT_QUOTES, 'UTF-8');
        // Username is shown as plain text; the hidden field carries it to the POST handler.
        $username_field = '<p class="form-control-plaintext mb-0">' . $username_e . '</p>'
            . '<input type="hidden" name="username" value="' . $username_e . '">';
        $form_action    = "?action=users&do=edit&user_name=" . $username_e;
        $submit_label   = "Save Changes";
        $cancel_url     = "?action=users&user_name=" . $username_e;
    } else {
        // The username pattern mirrors \utils\is_valid_username() for early client-side feedback.
        $username_field = '<input type="text" class="form-control" id="username" name="username"'
            . ' placeholder="e.g. johndoe" required pattern="[a-z_][a-z0-9_\\-]{0,31}"';
        // With LDAP, user-autocomplete.js suggests LDAP users. The field stays free text, so that
        // users who are not in LDAP (e.g. local users) can still be added.
        if (\auth\LDAP::is_supported()) {
            $username_field .= ' autocomplete="off" data-suggest-url="?action=users&amp;do=suggest">'
                . '<div class="form-text">Suggestions come from LDAP. Users that are not in LDAP can be entered manually.</div>';
        } else {
            $username_field .= '>';
        }
        $form_action    = "?action=users&do=add";
        $submit_label   = "Add User";
        $cancel_url     = "?action=users";
    }

    $tpl = new TemplateLoader("edit_user_form.html");
    $tpl->setParam("FORM_ACTION",         $form_action);
    $tpl->setParam("USERNAME_FIELD",      $username_field);
    $tpl->setParam("ACCOUNTS_TABLE",      $table);
    $tpl->setParam("ADMIN_LEVEL_OPTIONS", $admin_level_options);
    $tpl->setParam("CSRF_TOKEN",          \auth\get_csrf_token());
    $tpl->setParam("SUBMIT_LABEL",        $submit_label);
    $tpl->setParam("CANCEL_URL",          $cancel_url);
    return $tpl->build();
}


/**
 * Renders the detail view for a single user.
 * @param string $user_name Username
 * @param array $user_arr User data as returned by Client::get_user()
 * @param array $shares Fairshare data as returned by Client::get_fairshare()
 * @return string Rendered HTML
 */
function get_user(string $user_name, array $user_arr, array $shares) : string {
    $user_name_e = htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8');

    // Check if user was deleted
    $deleted = FALSE;
    if( isset($user_arr['flags']) && is_array($user_arr['flags']))
        $deleted = in_array("DELETED", $user_arr['flags']);

    // Only privileged users may list all users, so disable the link for everyone else
    if (\auth\current_user_is_privileged()) {
        $contents = '<a href="?action=users" class="btn btn-outline-secondary btn-sm mb-2">Back to the user table</a>';
    } else {
        $contents = '<a class="btn btn-outline-secondary btn-sm mb-2 disabled" role="button" aria-disabled="true">Back to the user table</a>';
    }
    if (\auth\current_user_is_admin()) {
        // A deleted user cannot be edited (rejected server-side, see action 'users', do=edit)
        if ($deleted)
            $contents .= ' <a class="btn btn-primary btn-sm mb-2 disabled" role="button" aria-disabled="true" title="User is deleted">Edit user</a>';
        else
            $contents .= ' <a href="?action=users&do=edit&user_name=' . $user_name_e . '" class="btn btn-primary btn-sm mb-2">Edit user</a>';
        // Delete stays enabled for deleted users: delete_user() cleans up remaining active associations
        $contents .= ' <a href="?action=users&do=delete&user_name=' . $user_name_e . '" class="btn btn-danger btn-sm mb-2">Delete user</a>';
    }

    if($deleted)
        $status = '<span class="text-danger">X</span> deleted';
    else
        $status = '<span class="text-success">&#9989;</span> active';

    // Associations
    $accounts = '';
    foreach($user_arr['associations'] as $assoc){
        $assoc_deleted = in_array('DELETED', $assoc['flags'] ?? [], TRUE);
        $account_e     = htmlspecialchars($assoc['account'], ENT_QUOTES, 'UTF-8');
        $cluster_e     = htmlspecialchars($assoc['cluster'], ENT_QUOTES, 'UTF-8');
        // The default account is stored per cluster, but GET /user/{name} returns only ONE default:
        // the one of slurmrestd's local cluster (= CLUSTER_NAME). Only mark it on that cluster,
        // otherwise an association with the same account name on another cluster is marked as well.
        $is_default    = is_array($user_arr['default']) && $assoc['account'] == $user_arr['default']['account']
                         && ($assoc['cluster'] ?? '') === config('CLUSTER_NAME');

        if ($assoc_deleted) {
            $accounts .= '<li style="color: gray" title="Deleted association">'
                . $account_e . ', cluster ' . $cluster_e . ' (ID ' . (int)$assoc['id'] . ')</li>';
        } elseif ($is_default) {
            $accounts .= '<li><b title="Default account">' . $account_e . '</b> (default), cluster '
                . $cluster_e . ' (ID ' . (int)$assoc['id'] . ')</li>';
        } else {
            $accounts .= '<li>' . $account_e . ', cluster ' . $cluster_e . ' (ID ' . (int)$assoc['id'] . ')</li>';
        }
    }

    // Admin privileges
    if( implode(", ", $user_arr['administrator_level'] ?? []) == 'None' && in_array($user_arr['name'], config('PRIV_USERS')))
        $admin_privs =    "<span title='Web administrators have extended permissions in the dashboard but not in SLURM itself.'>&#x1F3E2; Web admin</span>";
    elseif( implode(", ", $user_arr['administrator_level'] ?? []) == 'Administrator')
        $admin_privs =    '<span title="Admin on the whole SLURM cluster.">&#128273; Slurm admin</span>';
    elseif( implode(", ", $user_arr['administrator_level'] ?? []) == 'None')
        $admin_privs =    '<span title="Normal user">-</span>';
    else
        $admin_privs =    htmlspecialchars(implode(", ", $user_arr['administrator_level'] ?? []), ENT_QUOTES, 'UTF-8');

    // retrieve LDAP data
    $ldap_client = NULL;
    if(\auth\LDAP::is_supported()){
        try {
            $ldap_client = new \auth\LDAP();
        } catch (Exception $e){
            addError(htmlspecialchars($e->getMessage(), ENT_QUOTES, 'UTF-8'));
        }
    }

    // LDAP
    $full_name = '';
    $department = '';
    $mail = '';
    $telephone = '';
    if (\auth\LDAP::is_supported() && $user_arr['name'] != "root" && $ldap_client !== NULL) {
        $ldap_data = $ldap_client->get_data_for_user($user_arr['name']);
        if($ldap_data["count"] === 1){
            $full_name = htmlspecialchars($ldap_data[0]["displayname"][0] ?? '', ENT_QUOTES, 'UTF-8');
            $department .= htmlspecialchars($ldap_data[0]["department"][0] ?? '', ENT_QUOTES, 'UTF-8');
            if(isset($ldap_data[0]["departmentnumber"]) && isset($ldap_data[0]["departmentnumber"][0])){
                $department .= ' (' . htmlspecialchars($ldap_data[0]["departmentnumber"][0], ENT_QUOTES, 'UTF-8') . ')';
            }
            $raw_mail = $ldap_data[0]["mail"][0] ?? '';
            if(filter_var($raw_mail, FILTER_VALIDATE_EMAIL)){
                $mail = '<a href="mailto:' . htmlspecialchars($raw_mail, ENT_QUOTES, 'UTF-8') . '">' . htmlspecialchars($raw_mail, ENT_QUOTES, 'UTF-8') . '</a>';
            } else {
                $mail = htmlspecialchars($raw_mail, ENT_QUOTES, 'UTF-8');
            }
            $telephone = htmlspecialchars($ldap_data[0]["telephonenumber"][0] ?? '', ENT_QUOTES, 'UTF-8');
        }
    }

    $fairshare_table = '';
    foreach($shares as $share){
        $parent_e = htmlspecialchars($share['parent'], ENT_QUOTES, 'UTF-8');
        $fairshare_table .=<<<EOF
<tr>
    <td colspan="2">
        <b class="intent-left-level1">Account <span class="monospaced">{$parent_e}</span></b>
    </td>
</tr>
<tr>
    <td>
        <span class="intent-left-level2">Raw shares</span>
        <button type="button"
                class="btn p-0"
                data-bs-toggle="tooltip"
                data-bs-trigger="click focus"
                data-bs-placement="top"
                title="shares_raw (Raw Shares) represents the assigned fairshare weight of an association (user, account, or account hierarchy node). It defines how much of the cluster's resources an association is entitled to relative to others, independent of current or past usage.">
            <i title="Click here for more information">&#9432;</i>
        </button>
    </td>
    <td>{$share['shares']}</td>
</tr>
<tr>
    <td>
        <span class="intent-left-level2">Normalized shares</span>
        <button type="button"
               class="btn p-0"
               data-bs-toggle="tooltip"
               data-bs-trigger="click focus"
               data-bs-placement="top"
               title="Normalized share value; i.e., shares_raw divided by the sum of all (relevant) sibling accounts.">
            <i title="Click here for more information">&#9432;</i>
        </button>
    </td>
    <td>{$share['shares_normalized']}</td>
</tr>
<tr>
    <td>
        <span class="intent-left-level2">Raw usage</span>
        <button type="button"
                class="btn p-0"
                data-bs-toggle="tooltip"
                data-bs-trigger="click focus"
                data-bs-placement="top"
                title="Raw Usage is the total amount of compute resource usage that has been charged to a user or account in the SLURM accounting system. It is measured in TRES-seconds (e.g., CPU-seconds or GPU seconds, depending on the configuration).">
            <i title="Click here for more information">&#9432;</i>
        </button>
    </td>
    <td>{$share['usage']}</td>
</tr>
<tr>
    <td>
        <span class="intent-left-level2">Effective usage</span>
        <button type="button"
                class="btn p-0"
                data-bs-toggle="tooltip"
                data-bs-trigger="click focus"
                data-bs-placement="top"
                title="Effective Usage is a usage value that augments raw usage by including usage from sibling associations in the hierarchy. It represents how much of the cluster’s capacity effectively appears to have been used by an account or user, after accounting for both their own usage and the usage of their siblings relative to their shares.">
            <i title="Click here for more information">&#9432;</i>
        </button>
    </td>
    <td>{$share['effective_usage']}</td>
</tr>
<tr>
    <td>
        <span class="intent-left-level2">Fairshare factor</span>
        <button type="button"
                class="btn p-0"
                data-bs-toggle="tooltip"
                data-bs-trigger="click focus"
                data-bs-placement="top"
                data-bs-html="true"
                title="The Fairshare factor is a floating-point number between 0.0 and 1.0 that SLURM computes to reflect how much of its fair share of cluster resources an account, user, or association has used relative to its entitlement (shares). It might be used by the priority/multifactor scheduling plugin to influence job priorities (depending on the configuration).<ul><li>Closer to 1.0 → Under-served (you have used less than your share) → higher priority</li><li>Closer to 0.0 → Over-served (you have used more than your share) → lower priority</li></ul>">
            <i title="Click here for more information">&#9432;</i>
        </button>
    </td>
    <td>{$share['fairshare_factor']}</td>
</tr>
EOF;
    }
    if(count($shares) == 0){
        $fairshare_table .= <<<EOF
<tr>
    <td colspan="2" class="text-center"><i>Currently no data available.</i></td>
</tr>
EOF;

    }

    $templateBuilder = new TemplateLoader("userinfo.html");
    $templateBuilder->setParam("USERNAME", $user_name_e);
    $templateBuilder->setParam("FULLNAME", $full_name);
    $templateBuilder->setParam("DEPARTMENT", $department);
    $templateBuilder->setParam("MAIL", $mail);
    $templateBuilder->setParam("TELEPHONE", $telephone);

    $templateBuilder->setParam("STATUS", $status);
    $templateBuilder->setParam("ACCOUNTS", $accounts);
    $templateBuilder->setParam("DEFAULT_ACCOUNT", htmlspecialchars(is_array($user_arr['default']) ? $user_arr['default']['account'] : '', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("DEFAULT_QOS", htmlspecialchars($user_arr['default']['qos'] ?? 'N/A', ENT_QUOTES, 'UTF-8'));
    $templateBuilder->setParam("PRIVILEGES", $admin_privs);

    $templateBuilder->setParam("FAIRSHARE", $fairshare_table);

    $contents .= $templateBuilder->build();

    return $contents;
}

/**
 * Renders the delete-user confirmation form.
 * @param string $user_name Name of the user to delete.
 * @return string Rendered HTML.
 */
function get_delete_user_confirm(string $user_name): string {
    $name_e = htmlspecialchars($user_name, ENT_QUOTES, 'UTF-8');
    $cancel = '?action=users&user_name=' . $name_e;
    return '<div class="alert alert-danger" role="alert">'
        . '<strong>Delete user <code>' . $name_e . '</code>?</strong><br>'
        . 'This will remove the user and all their associations from slurmdb. '
        . 'If the user has jobs, slurmdb only marks the user as deleted to keep the job history.'
        . '</div>'
        . '<form method="post" action="?action=users&do=delete&user_name=' . $name_e . '">'
        . '<input type="hidden" name="csrf_token" value="' . \auth\get_csrf_token() . '">'
        . '<button type="submit" class="btn btn-danger">Yes, really delete</button>'
        . ' <a href="' . $cancel . '" class="btn btn-secondary">Cancel</a>'
        . '</form>';
}