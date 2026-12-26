<?php

/**
 * @file ReviewerFollowUpSettingsForm.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpSettingsForm
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Per-journal settings: automatic rules and safety settings, plus a
 *        read-only status panel (last run, core reminder conflict, upcoming
 *        reminders, recently sent reminders). Each rule always uses the
 *        plugin's own template (ReviewerFollowUpPlugin::getDefaultRuleTemplates()).
 */

import('lib.pkp.classes.form.Form');

class ReviewerFollowUpSettingsForm extends Form
{
    /** Inclusive range for every day value (guide 3.4). */
    const DAYS_MIN = 0;
    const DAYS_MAX = 365;
    const COOLDOWN_MIN = 0;
    const COOLDOWN_MAX = 720;

    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /** @var int */
    protected $contextId;

    /**
     * Constructor
     * @param $plugin ReviewerFollowUpPlugin
     * @param $contextId int
     */
    public function __construct($plugin, $contextId)
    {
        $this->plugin = $plugin;
        $this->contextId = (int) $contextId;
        parent::__construct($plugin->getTemplateResource('settingsForm.tpl'));

        $prefix = 'plugins.generic.reviewerFollowUp.settings.error.';

        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $settingName) {
            $this->addRangeCheck($settingName, self::DAYS_MIN, self::DAYS_MAX);
        }
        $this->addRangeCheck('cooldownHours', self::COOLDOWN_MIN, self::COOLDOWN_MAX);
        $this->addRangeCheck('extendDays', 0, 90);

        // The second reminder of a pair must come after the first one.
        $this->addCheck(new FormValidatorCustom($this, 'inviteDays2', FORM_VALIDATOR_OPTIONAL_VALUE, $prefix . 'inviteOrder', function ($value) {
            return $this->isLaterThan($value, $this->getData('inviteDays1'));
        }));
        $this->addCheck(new FormValidatorCustom($this, 'acceptDays2', FORM_VALIDATOR_OPTIONAL_VALUE, $prefix . 'acceptOrder', function ($value) {
            return $this->isLaterThan($value, $this->getData('acceptDays1'));
        }));

        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    /**
     * Require an integer within [$min, $max].
     * @param $field string
     * @param $min int
     * @param $max int
     */
    protected function addRangeCheck($field, $min, $max)
    {
        $this->addCheck(new FormValidatorCustom(
            $this,
            $field,
            FORM_VALIDATOR_REQUIRED_VALUE,
            'plugins.generic.reviewerFollowUp.settings.error.range',
            function ($value) use ($min, $max) {
                $value = trim((string) $value);
                if (!preg_match('/^\d+$/', $value)) {
                    return false;
                }
                return (int) $value >= $min && (int) $value <= $max;
            },
            [],
            false,
            ['min' => $min, 'max' => $max]
        ));
    }

    /**
     * A second reminder is valid when it is off (0) or later than the first.
     * A first value of 0 means the first reminder is off, so any second
     * value is later.
     * @param $second mixed
     * @param $first mixed
     * @return boolean
     */
    protected function isLaterThan($second, $first)
    {
        $second = (int) $second;
        return $second === 0 || $second > (int) $first;
    }

    /**
     * @copydoc Form::initData()
     */
    public function initData()
    {
        $data = [];
        foreach ($this->getSettingNames() as $name) {
            $data[$name] = $this->plugin->getFollowUpSetting($this->contextId, $name);
        }
        $this->_data = $data;
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars($this->getSettingNames());
        // Unchecked checkboxes are not posted at all.
        foreach (['autoEnabled', 'onlyNewAssignments'] as $name) {
            $this->setData($name, (bool) $this->getData($name));
        }
    }

    /**
     * Settings edited by this form.
     * @return array
     */
    protected function getSettingNames()
    {
        return array_merge(
            ['autoEnabled'],
            array_values(ReviewerFollowUpPlugin::AUTO_RULES),
            ['cooldownHours', 'onlyNewAssignments', 'extendDays']
        );
    }

    /**
     * @copydoc Form::fetch()
     */
    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = TemplateManager::getManager($request);
        $autoEnabledAt = $this->plugin->getFollowUpSetting($this->contextId, 'autoEnabledAt');
        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            'autoEnabledAt' => $autoEnabledAt ?: null,
        ]);
        $templateMgr->assign($this->getStatusData());
        return parent::fetch($request, $template, $display);
    }

    /**
     * Read-only status panel: last run, core reminder conflict, upcoming
     * reminders (dry run) and the latest attempts.
     * @return array
     */
    protected function getStatusData()
    {
        $context = Services::get('context')->get($this->contextId);
        $counts = $this->plugin->getSetting($this->contextId, 'lastRunCounts');
        $data = [
            // Date, source and counts all come from this journal's own last
            // automatic run, so they always belong together. (The site-level
            // run time is only used internally to space out traffic runs.)
            'lastRunAt' => $this->plugin->getSetting($this->contextId, 'lastRunAt') ?: null,
            'lastRunSource' => $this->plugin->getSetting($this->contextId, 'lastRunSource') ?: null,
            'lastRunCounts' => is_array($counts) ? $counts : null,
            'autoActive' => (bool) $this->plugin->getFollowUpSetting($this->contextId, 'autoEnabled'),
            'coreReminderConflict' => (int) $context->getData('numDaysBeforeInviteReminder') > 0
                || (int) $context->getData('numDaysBeforeSubmitReminder') > 0,
            'previewRows' => [],
            'recentRows' => [],
            'statusError' => null,
        ];
        try {
            $this->plugin->import('classes.ReviewerFollowUpRuleEngine');
            $engine = new ReviewerFollowUpRuleEngine($this->plugin);
            $data['previewRows'] = $engine->plan($context);
            $data['recentRows'] = DAORegistry::getDAO('ReviewerFollowUpLogDAO')->getRecent($this->contextId, 20);
        } catch (ReviewerFollowUpSchemaException $e) {
            $data['statusError'] = $e->getMessage();
        }
        return $data;
    }

    /**
     * @copydoc Form::execute()
     */
    public function execute(...$functionArgs)
    {
        $plugin = $this->plugin;
        $contextId = $this->contextId;

        // Record the moment automatic reminders are switched on; rules only
        // apply to assignments created after it (guide I-4). Re-enabling
        // moves the moment forward, so it can never cause a backlog burst.
        $wasEnabled = (bool) $plugin->getFollowUpSetting($contextId, 'autoEnabled');
        $isEnabled = (bool) $this->getData('autoEnabled');
        if ($isEnabled && !$wasEnabled) {
            $plugin->updateSetting($contextId, 'autoEnabledAt', Core::getCurrentDate(), 'string');
        }

        $plugin->updateSetting($contextId, 'autoEnabled', $isEnabled, 'bool');
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $settingName) {
            $plugin->updateSetting($contextId, $settingName, (int) $this->getData($settingName), 'int');
        }
        $plugin->updateSetting($contextId, 'cooldownHours', (int) $this->getData('cooldownHours'), 'int');
        $plugin->updateSetting($contextId, 'onlyNewAssignments', (bool) $this->getData('onlyNewAssignments'), 'bool');
        $plugin->updateSetting($contextId, 'extendDays', (int) $this->getData('extendDays'), 'int');

        parent::execute(...$functionArgs);
    }
}
