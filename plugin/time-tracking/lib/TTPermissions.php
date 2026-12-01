<?php
/**
 * Role permissions, shown under Admin Panel > Agents > Roles.
 */
class TTPermissions {

    const LOG         = 'timetracking.log';
    const EDIT_OTHERS = 'timetracking.edit_others';
    const VIEW_RATES  = 'timetracking.view_rates';
    const EXPORT      = 'timetracking.export';

    static function register() {
        RolePermission::register('Time Tracking', array(
            self::LOG => array(
                'title' => 'Log time',
                'desc'  => 'Ability to log, edit and delete their own time entries',
            ),
            self::EDIT_OTHERS => array(
                'title' => "Edit others' time",
                'desc'  => 'Ability to edit and delete time entries logged by other agents',
            ),
            self::VIEW_RATES => array(
                'title' => 'View rates and amounts',
                'desc'  => 'Ability to see hourly rates and billable amounts (otherwise minutes only)',
            ),
            self::EXPORT => array(
                'title' => 'Run billing exports',
                'desc'  => 'Ability to run reports, export billable time and undo billed batches',
            ),
        ));
    }

    /** @param Staff $staff */
    static function can($staff, $perm) {
        if (!$staff)
            return false;
        if ($staff->isAdmin())
            return true;
        $role = $staff->getRole();
        return $role && $role->hasPerm($perm);
    }
}
