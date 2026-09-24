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
 * @brief Per-journal settings: automatic rules, template per rule and
 *        safety settings, plus a read-only status panel (last run, core
 *        reminder conflict, dry-run preview, latest attempts).
 */

import('lib.pkp.classes.form.Form');

class ReviewerFollowUpSettingsForm extends Form
{
    /** Inclusive range for every day value (guide 3.4). */
    const DAYS_MIN = 0;
    const DAYS_MAX = 365;
    const MAX_PER_RUN_MIN = 1;
    const MAX_PER_RUN_MAX = 500;
    const COOLDOWN_MIN = 0;
    const COOLDOWN_MAX = 720;

    /** Core templates offered next to ours, per reviewer state. */
    const CORE_INVITE_TEMPLATES = ['REVIEW_REQUEST_REMIND_AUTO'];
    const CORE_REVIEW_TEMPLATES = ['REVIEW_REMIND', 'REVIEW_REMIND_AUTO'];

    /** Rules that target reviewers who have not answered the invitation yet. */
    const INVITE_RULES = ['invite_1', 'invite_2', 'response_due_before'];

    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /** @var int */
    protected $contextId;

    /** @var array|null rule_key => [template key => label], built lazily */
    protected $templateOptions = null;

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
        $this->addRangeCheck('maxPerRun', self::MAX_PER_RUN_MIN, self::MAX_PER_RUN_MAX);
        $this->addRangeCheck('cooldownHours', self::COOLDOWN_MIN, self::COOLDOWN_MAX);

        // The second reminder of a pair must come after the first one.
        $this->addCheck(new FormValidatorCustom($this, 'inviteDays2', FORM_VALIDATOR_OPTIONAL_VALUE, $prefix . 'inviteOrder', function ($value) {
            return $this->isLaterThan($value, $this->getData('inviteDays1'));
        }));
        $this->addCheck(new FormValidatorCustom($this, 'acceptDays2', FORM_VALIDATOR_OPTIONAL_VALUE, $prefix . 'acceptOrder', function ($value) {
            return $this->isLaterThan($value, $this->getData('acceptDays1'));
        }));

        // Attached to testMode, not testEmail: a REQUIRED validator on
        // testEmail would make OJS mark the field required in the browser
        // even with test mode off, and an OPTIONAL one skips empty values.
        // An unchecked testMode is not posted, so the check only runs when on.
        $this->addCheck(new FormValidatorCustom($this, 'testMode', FORM_VALIDATOR_OPTIONAL_VALUE, $prefix . 'testEmail', function ($value) {
            return !$value || filter_var(trim((string) $this->getData('testEmail')), FILTER_VALIDATE_EMAIL) !== false;
        }));

        $this->addCheck(new FormValidatorCustom($this, 'ruleTemplates', FORM_VALIDATOR_REQUIRED_VALUE, $prefix . 'template', function ($value) {
            return $this->isValidRuleTemplates($value);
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
     * @param $value mixed
     * @return boolean
     */
    protected function isValidRuleTemplates($value)
    {
        if (!is_array($value)) {
            return false;
        }
        $options = $this->getTemplateOptions();
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $ruleKey => $settingName) {
            if (!isset($value[$ruleKey]) || !array_key_exists($value[$ruleKey], $options[$ruleKey])) {
                return false;
            }
        }
        return true;
    }

    /**
     * Templates selectable for each rule: ours first, then the matching
     * core templates that are installed.
     * @return array rule_key => [template key => label]
     */
    public function getTemplateOptions()
    {
        if ($this->templateOptions !== null) {
            return $this->templateOptions;
        }

        $inviteKeys = array_merge(['REVIEWER_FOLLOWUP_INVITE', 'REVIEWER_FOLLOWUP_RESPONSE_DUE'], self::CORE_INVITE_TEMPLATES);
        $reviewKeys = array_merge(['REVIEWER_FOLLOWUP_REVIEW', 'REVIEWER_FOLLOWUP_DUE_SOON'], self::CORE_REVIEW_TEMPLATES);

        $this->templateOptions = [];
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $ruleKey => $settingName) {
            $keys = in_array($ruleKey, self::INVITE_RULES) ? $inviteKeys : $reviewKeys;
            $this->templateOptions[$ruleKey] = $this->buildTemplateLabels($keys);
        }
        return $this->templateOptions;
    }

    /**
     * Label each installed template with its key and localized subject.
     * @param $keys array
     * @return array template key => label
     */
    protected function buildTemplateLabels($keys)
    {
        $emailTemplateService = Services::get('emailTemplate');
        $labels = [];
        foreach ($keys as $key) {
            $template = $emailTemplateService->getByKey($this->contextId, $key);
            if (!$template) {
                continue;
            }
            $subject = (string) $template->getLocalizedData('subject');
            $labels[$key] = $subject === ''
                ? $key
                : __('plugins.generic.reviewerFollowUp.settings.templateOption', ['key' => $key, 'subject' => $subject]);
        }
        return $labels;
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
        $data['ruleTemplates'] = array_merge(
            ReviewerFollowUpPlugin::getDefaultRuleTemplates(),
            (array) $data['ruleTemplates']
        );
        $this->_data = $data;
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars($this->getSettingNames());
        // Unchecked checkboxes are not posted at all.
        foreach (['autoEnabled', 'testMode', 'onlyNewAssignments'] as $name) {
            $this->setData($name, (bool) $this->getData($name));
        }
        $this->setData('testEmail', trim((string) $this->getData('testEmail')));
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
            ['ruleTemplates', 'maxPerRun', 'cooldownHours', 'testMode', 'testEmail', 'onlyNewAssignments']
        );
    }

    /**
     * @copydoc Form::fetch()
     */
    public function fetch($request, $template = null, $display = false)
    {
        $templateMgr = TemplateManager::getManager($request);
        $rules = [];
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $ruleKey => $settingName) {
            $rules[$ruleKey] = __('plugins.generic.reviewerFollowUp.rule.' . $ruleKey);
        }
        $autoEnabledAt = $this->plugin->getFollowUpSetting($this->contextId, 'autoEnabledAt');
        $templateMgr->assign([
            'pluginName' => $this->plugin->getName(),
            'ruleLabels' => $rules,
            'templateOptions' => $this->getTemplateOptions(),
            'autoEnabledAt' => $autoEnabledAt ?: null,
        ]);
        $templateMgr->assign($this->getStatusData());
        return parent::fetch($request, $template, $display);
    }

    /**
     * Read-only status panel: last run, core reminder conflict, dry-run
     * preview and the latest sends.
     * @return array
     */
    protected function getStatusData()
    {
        $context = Services::get('context')->get($this->contextId);
        $counts = $this->plugin->getSetting($this->contextId, 'lastRunCounts');
        $data = [
            'lastRunAt' => $this->plugin->readSiteSetting('lastRunAt'),
            'lastRunSource' => $this->plugin->readSiteSetting('lastRunSource'),
            'lastRunCounts' => is_array($counts) ? $counts : null,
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
        $ruleTemplates = [];
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $ruleKey => $settingName) {
            $ruleTemplates[$ruleKey] = (string) $this->getData('ruleTemplates')[$ruleKey];
        }
        $plugin->updateSetting($contextId, 'ruleTemplates', $ruleTemplates, 'object');
        $plugin->updateSetting($contextId, 'maxPerRun', (int) $this->getData('maxPerRun'), 'int');
        $plugin->updateSetting($contextId, 'cooldownHours', (int) $this->getData('cooldownHours'), 'int');
        $plugin->updateSetting($contextId, 'testMode', (bool) $this->getData('testMode'), 'bool');
        $plugin->updateSetting($contextId, 'testEmail', (string) $this->getData('testEmail'), 'string');
        $plugin->updateSetting($contextId, 'onlyNewAssignments', (bool) $this->getData('onlyNewAssignments'), 'bool');

        parent::execute(...$functionArgs);
    }
}
