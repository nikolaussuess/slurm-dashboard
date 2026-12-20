<?php

namespace view\actions;

/**
 * Determines whether the current user may hold or release a job.
 * Only pending jobs can be held. Jobs held by an administrator can only be released by an administrator.
 * @param array $job Job array as returned by Client::get_jobs() or Client::get_job()
 * @return ?string 'hold' or 'release', or NULL if neither is possible (e.g. job not pending or
 *                 state reason unknown, as for jobs from slurmdb)
 */
function get_job_hold_action(array $job) : ?string {
    if (!in_array('PENDING', (array)$job['job_state']) || !isset($job['state_reason'])) {
        return NULL;
    }
    return match ($job['state_reason']) {
        'JobHeldUser'  => 'release',
        'JobHeldAdmin' => \auth\current_user_is_admin() ? 'release' : NULL,
        default        => 'hold',
    };
}

/**
 * Renders the Cancel/Edit/Hold/Release dropdown menu for a job action button group.
 * @param int $job_id Job ID used in action URLs
 * @param bool $disabled Whether the buttons should be rendered as disabled
 * @param string $tooltip Tooltip shown on disabled buttons; ignored when $disabled is FALSE
 * @param ?string $hold_action 'hold' or 'release' to add the respective entry (see get_job_hold_action());
 *                             ignored when $disabled is TRUE
 * @return string Rendered HTML for the dropdown menu
 */
function render_job_action_dropdown(int $job_id, bool $disabled, string $tooltip = '', ?string $hold_action = NULL) : string {
    if (!$disabled) {
        $hold_item = match ($hold_action) {
            'hold'    => '<li><a class="dropdown-item" href="?action=hold-job&job_id=' . $job_id . '">Hold job</a></li>',
            'release' => '<li><a class="dropdown-item" href="?action=release-job&job_id=' . $job_id . '">Release job</a></li>',
            default   => '',
        };
        return '<ul class="dropdown-menu">'
             . '<li><a class="dropdown-item text-danger" href="?action=cancel-job&job_id=' . $job_id . '">Cancel job</a></li>'
             . '<li><a class="dropdown-item" href="?action=edit-job&job_id=' . $job_id . '">Edit job</a></li>'
             . $hold_item
             . '</ul>';
    }
    return '<ul class="dropdown-menu"><li>'
         . '<span class="dropdown-item" data-bs-toggle="tooltip" data-bs-placement="right" title="' . $tooltip . '">'
         . '<a class="dropdown-item disabled" href="?action=cancel-job&job_id=' . $job_id . '" aria-disabled="true">Cancel job</a></span>'
         . '<span class="dropdown-item" data-bs-toggle="tooltip" data-bs-placement="right" title="' . $tooltip . '">'
         . '<a class="dropdown-item disabled" href="?action=edit-job&job_id=' . $job_id . '" aria-disabled="true">Edit job</a></span>'
         . '</li></ul>';
}
