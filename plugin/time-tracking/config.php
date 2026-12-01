<?php
require_once INCLUDE_DIR . 'class.plugin.php';

class TimeTrackingConfig extends PluginConfig {

    function getOptions() {
        return array(
            'section_defaults' => new SectionBreakField(array(
                'label' => 'Billing defaults',
                'hint'  => 'Used for organizations that have no settings of their own.',
            )),
            'default_increment' => new TextboxField(array(
                'label'   => 'Billing increment (minutes)',
                'hint'    => 'Billable time is rounded up to this many minutes. 0 or 1 = no rounding.',
                'default' => 15,
                'configuration' => array('size' => 5, 'length' => 4, 'validator' => 'number'),
            )),
            'default_minimum' => new TextboxField(array(
                'label'   => 'Minimum charge per entry (minutes)',
                'default' => 0,
                'configuration' => array('size' => 5, 'length' => 4, 'validator' => 'number'),
            )),
            'low_balance_hours' => new TextboxField(array(
                'label'   => 'Low prepaid balance warning (hours)',
                'default' => 2,
                'configuration' => array('size' => 5, 'length' => 6, 'validator' => 'number'),
            )),
            'section_uninstall' => new SectionBreakField(array(
                'label' => 'Uninstall',
            )),
            'drop_on_uninstall' => new BooleanField(array(
                'label'   => 'Delete all time data when uninstalled',
                'default' => false,
                'configuration' => array(
                    'desc' => 'Leave unchecked to keep time entries, rates and billing history if the plugin is removed. '
                        . 'When checked, the data is deleted only if the plugin is enabled at the moment you delete it; '
                        . 'a disabled plugin is removed with its data kept.',
                ),
            )),
        );
    }
}
