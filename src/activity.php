<?php
/*
 * The audit log, as each kind of user sees it (src/activity_page.php shows it):
 *   everyone       what they did themselves, and sign-in tries on their account
 *   client admin   what everyone in the office did, and what the MSP and the portal did with the office's faxes
 *   global admin   everything
 */

/** Setup and troubleshooting by the MSP. Not about anyone's faxes, so it isn't shown to clients. */
const ACTIVITY_MSP_ONLY = [
    'client_created', 'client_updated', 'client_archived', 'client_unarchived', 'fax_debug_download', 'fax_debug_recheck', 'faxes_converted',
    'nextcloud_changed', 'nextcloud_off', 'nextcloud_on', 'number_added', 'number_fax_enabled', 'number_machine_found', 'number_removed', 'number_updated',
    'settings_changed', 'status_page_off', 'status_page_on',
];

/** Names that say more than the action's own. The rest are the action with spaces. */
const ACTIVITY_NAMES = [
    'audit_downloaded' => 'Activity downloaded',
    'fax_confirmation' => 'Confirmation opened',
    'fax_copied' => 'Fax copied to Nextcloud',
    'fax_handled' => 'Handling a fax',
    'fax_handled_undone' => 'Not handling a fax any more',
    'fax_opened_to_print' => 'Fax opened to print',
    'fax_viewed' => 'Fax opened',
    'impersonation_ended' => 'Stopped using the portal as someone',
    'impersonation_started' => 'Used the portal as someone',
    'invite_link_made' => 'Invite link made',
    'link_called' => 'They called about a link',
    'link_downloaded' => 'Fax downloaded by link',
    'link_locked' => 'Link locked',
    'link_made' => 'Secure link made',
    'link_not_me' => 'Link reached the wrong person',
    'link_off' => 'Link turned off',
    'link_opened' => 'Fax opened by link',
    'link_password_shown' => 'Link password shown',
    'link_wrong_password' => 'Wrong password on a link',
    'missed_fax_alert' => 'Told about a fax that didn\'t come through',
    'passkeys_removed_by_admin' => 'Passkeys removed by an admin',
    'password_set_by_admin' => 'Password set by an admin',
    'retention_purge' => 'Old documents removed',
    'sign_in' => 'Signed in',
    'sign_in_failed' => 'Sign-in failed',
    'sign_out' => 'Signed out',
    'two_step_new_codes' => 'New recovery codes',
    'two_step_off' => 'Two-step sign-in turned off',
    'two_step_on' => 'Two-step sign-in turned on',
    'two_step_reset' => 'Two-step sign-in reset by an admin',
    'user_disabled' => 'User turned off',
    'user_enabled' => 'User turned on',
];

function activityName(string $action): string
{
    return ACTIVITY_NAMES[$action] ?? ucfirst(str_replace('_', ' ', $action));
}

/** The part of the log this user may see: [SQL, parameters]. Needs audit_log as l and the person in it as u. */
function activityScope(array $user): array
{
    if (isAdmin($user)) {
        return ['1 = 1', []];
    }
    if (isClientAdmin($user)) {
        return [
            '(l.log_client_id = ? OR (l.log_client_id IS NULL AND u.user_client_id = ?)) AND l.log_action NOT IN (' . placeholders(ACTIVITY_MSP_ONLY) . ')',
            array_merge([$user['user_client_id'], $user['user_client_id']], ACTIVITY_MSP_ONLY),
        ];
    }
    return ['l.log_user_id = ?', [$user['user_id']]];
}

/** Who did it, for whoever's looking: [name, a line under it or null] */
function activityWho(array $row, array $viewer): array
{
    $name = $row['user_name'] ?? $row['log_user_name'] ?? ($row['log_user_id'] ? 'Deleted user #' . $row['log_user_id'] : 'The portal');
    if ($row['log_user_id'] && $row['user_name'] === null && $row['log_user_name'] !== null) {
        $name .= ' (deleted)';
    }
    $company = isAdmin($viewer) ? '' : ' at ' . config('company_name');
    if ($row['user_role'] === 'admin' && $company !== '') {
        $name .= $company;
    }
    return [$name, $row['log_admin_user_id'] ? 'really ' . ($row['admin_name'] ?? 'a deleted admin') . $company : null];
}

/** What it says about it. Clients never read a carrier's name here either. */
function activityDetails(array $row, array $viewer): string
{
    $text = (string) ($row['log_details'] ?? '');
    return isAdmin($viewer) ? $text : carrierless($text);
}

/**
 * A sign-in that didn't work, under the account it was tried on. Nothing typed is kept: people type passwords into the
 * email box. $user is null when there's no such account, which only global admins see.
 */
function auditFailedSignIn(?array $user, string $what): void
{
    $fails = $user ? (int) val(
        'SELECT COUNT(*) FROM login_attempts WHERE attempt_email = ? AND attempt_success = 0 AND attempt_at > NOW() - INTERVAL 15 MINUTE',
        [mb_strtolower($user['user_email'])]
    ) : 0;
    audit(
        'sign_in_failed',
        $what . ($fails >= 5 ? '. That was the 5th failure, so the account is locked for 15 minutes' : ''),
        null,
        $user && $user['user_client_id'] ? (int) $user['user_client_id'] : null,
        $user ? (int) $user['user_id'] : 0
    );
}
