<?php

/**
 * @file controllers/form/ReviewerFollowUpReminderForm.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpReminderForm
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Manual reminder: status summary, template picked by reviewer state,
 *        optional new deadline (1.0.1.1), editable subject and body.
 *
 * New deadline: the date is written first, then the email goes out with
 * the dates exactly as stored. Dates the editor did not retype are
 * updated in the text at send time.
 */

import('lib.pkp.classes.form.Form');

class ReviewerFollowUpReminderForm extends Form
{
    /** Hours within which an earlier reminder triggers the warning (does not block). */
    const RECENT_HOURS = 24;

    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /** @var Context */
    protected $context;

    /** @var Submission */
    protected $submission;

    /** @var ReviewAssignment */
    protected $reviewAssignment;

    /** @var string */
    protected $templateKey;

    /**
     * @param $plugin ReviewerFollowUpPlugin
     * @param $context Context
     * @param $submission Submission
     * @param $reviewAssignment ReviewAssignment
     */
    public function __construct($plugin, $context, $submission, $reviewAssignment)
    {
        $this->plugin = $plugin;
        $this->context = $context;
        $this->submission = $submission;
        $this->reviewAssignment = $reviewAssignment;
        $plugin->import('classes.ReviewerFollowUpReminderService');
        $plugin->import('classes.ReviewerFollowUpDeadline');
        $this->templateKey = ReviewerFollowUpReminderService::getDefaultTemplateKey($reviewAssignment);
        parent::__construct($plugin->getTemplateResource('reminderForm.tpl'));

        $this->addCheck(new FormValidator($this, 'subject', 'required', 'plugins.generic.reviewerFollowUp.modal.error.subject'));
        $this->addCheck(new FormValidator($this, 'body', 'required', 'plugins.generic.reviewerFollowUp.modal.error.body'));
        // New deadline, checked on the server: a real date, not in the past.
        $this->addCheck(new FormValidatorCustom($this, 'newDueDate', FORM_VALIDATOR_OPTIONAL_VALUE, 'plugins.generic.reviewerFollowUp.modal.error.dateInvalid', function ($value) {
            return $this->getData('dateAction') !== 'extend' || ReviewerFollowUpDeadline::validateDate($value) !== 'plugins.generic.reviewerFollowUp.modal.error.dateInvalid';
        }));
        $this->addCheck(new FormValidatorCustom($this, 'newDueDate', FORM_VALIDATOR_OPTIONAL_VALUE, 'plugins.generic.reviewerFollowUp.modal.error.datePast', function ($value) {
            return $this->getData('dateAction') !== 'extend' || ReviewerFollowUpDeadline::validateDate($value) !== 'plugins.generic.reviewerFollowUp.modal.error.datePast';
        }));
        $this->addCheck(new FormValidatorCustom($this, 'dateAction', FORM_VALIDATOR_OPTIONAL_VALUE, 'plugins.generic.reviewerFollowUp.modal.error.dateInvalid', function ($value) {
            return $value !== 'extend' || trim((string) $this->getData('newDueDate')) !== '';
        }));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    /**
     * @return int Setting "extra days proposed when reminding"
     */
    protected function getExtendDays()
    {
        return (int) $this->plugin->getFollowUpSetting($this->context->getId(), 'extendDays');
    }

    /**
     * @copydoc Form::initData()
     */
    public function initData()
    {
        $service = new ReviewerFollowUpReminderService($this->plugin);
        // Same language rule as core's own email forms: the editor's interface language.
        $prepared = $service->prepare($this->context, $this->submission, $this->reviewAssignment, $this->templateKey, AppLocale::getLocale());
        $proposal = ReviewerFollowUpDeadline::propose($this->reviewAssignment, $this->getExtendDays());
        $this->_data = [
            'subject' => $prepared ? $prepared['subject'] : '',
            'body' => $prepared ? $prepared['body'] : '',
            'locale' => $prepared ? $prepared['locale'] : null,
            'dateAction' => $proposal['extend'] ? 'extend' : 'keep',
            'newDueDate' => $proposal['proposed'],
            'dateField' => $proposal['field'],
        ];
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars(['subject', 'body', 'dateAction', 'newDueDate', 'dateField']);
        if ($this->getData('dateAction') !== 'extend') {
            $this->setData('dateAction', 'keep');
        }
    }

    /**
     * @copydoc Form::fetch()
     */
    public function fetch($request, $template = null, $display = false)
    {
        $reviewer = DAORegistry::getDAO('UserDAO')->getById($this->reviewAssignment->getReviewerId());
        $lastReminder = $this->getLastReminder();
        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'submissionId' => $this->submission->getId(),
            'stageId' => $this->reviewAssignment->getStageId(),
            'reviewAssignmentId' => $this->reviewAssignment->getId(),
            'reviewerName' => $reviewer ? $reviewer->getFullName() : '',
            'reviewerEmail' => $reviewer ? $reviewer->getEmail() : '',
            'reviewerDisabled' => !$reviewer || $reviewer->getDisabled(),
            'reviewAssignment' => $this->reviewAssignment,
            'templateKey' => $this->templateKey,
            'lastReminder' => $lastReminder,
            'recentReminder' => $lastReminder && strtotime($lastReminder['date']) > time() - self::RECENT_HOURS * 3600,
            'noTemplateData' => $this->getData('subject') === '' && $this->getData('body') === '' && !$request->isPost(),
            'deadline' => ReviewerFollowUpDeadline::propose($this->reviewAssignment, $this->getExtendDays()),
            'dateNotInText' => !$this->textHasCurrentDate(),
            'extendDays' => $this->getExtendDays(),
            'minDate' => date('Y-m-d'),
        ]);
        return parent::fetch($request, $template, $display);
    }

    /**
     * Send and log. Refuses disabled reviewers here as well, since the
     * disabled submit button is only a client-side hint.
     * @return array ReviewerFollowUpReminderService::send() result
     */
    public function execute(...$functionArgs)
    {
        $request = Application::get()->getRequest();
        $service = new ReviewerFollowUpReminderService($this->plugin);
        $subject = (string) $this->getData('subject');
        $body = (string) $this->getData('body');
        $reviewAssignment = $this->reviewAssignment;
        $extended = null;

        // The modal was built for one state (not answered / accepted). If the
        // reviewer answered meanwhile, send nothing: the editor reopens it.
        if ($this->getData('dateField') !== ReviewerFollowUpDeadline::getField($reviewAssignment)) {
            return ['status' => 'changed', 'reason' => 'state_changed', 'extended' => null];
        }

        $newDate = trim((string) $this->getData('newDueDate'));
        if ($this->getData('dateAction') === 'extend' && $newDate !== ReviewerFollowUpDeadline::getCurrentDate($reviewAssignment)) {
            // 1. Date first. Null: the reviewer answered after this request read the assignment.
            $deadline = new ReviewerFollowUpDeadline($this->plugin);
            $extended = $deadline->apply($this->context, $this->submission, $reviewAssignment, $newDate, $request->getUser()->getId());
            if ($extended === null) {
                return ['status' => 'changed', 'reason' => 'state_changed', 'extended' => null];
            }
            // 2. Dates in the editor's text: the old date strings become the new ones.
            $reviewAssignment = DAORegistry::getDAO('ReviewAssignmentDAO')->getById($reviewAssignment->getId());
            $pairs = ReviewerFollowUpDeadline::replacementPairs($extended, function ($date) use ($service) {
                return $service->formatDate($this->context, $date);
            });
            $subject = ReviewerFollowUpDeadline::replaceDates($subject, $pairs);
            $body = ReviewerFollowUpDeadline::replaceDates($body, $pairs);
        }

        // 3. Email, with the stored dates (fresh assignment).
        $result = $service->send($this->context, $this->submission, $reviewAssignment, $this->templateKey, 'manual', 'manual', [
            'subject' => $subject,
            'body' => $body,
            'sentBy' => $request->getUser()->getId(),
            'locale' => AppLocale::getLocale(),
        ]);
        parent::execute(...$functionArgs);
        $result['extended'] = $extended;
        return $result;
    }

    /**
     * Does the email text contain the deadline the window may change? A
     * journal can remove the date from its template; the date can still be
     * extended, but the reviewer would not see the new one.
     * @return boolean
     */
    protected function textHasCurrentDate()
    {
        $current = ReviewerFollowUpDeadline::getCurrentDate($this->reviewAssignment);
        if (!$current) {
            return true;
        }
        $service = new ReviewerFollowUpReminderService($this->plugin);
        $formatted = $service->formatDate($this->context, $current);
        $text = $this->getData('subject') . "\n" . $this->getData('body');
        return $formatted === '_____' || strpos($text, $formatted) !== false;
    }

    /**
     * Latest reminder from the plugin log or from core (date_reminded, read
     * only), with its source.
     * @return array|null ['date', 'source' => plugin|core]
     */
    protected function getLastReminder()
    {
        $pluginDate = DAORegistry::getDAO('ReviewerFollowUpLogDAO')->getLastSentDate($this->reviewAssignment->getId());
        $coreDate = $this->reviewAssignment->getDateReminded();
        if (!$pluginDate && !$coreDate) {
            return null;
        }
        if ((string) $pluginDate >= (string) $coreDate) {
            return ['date' => $pluginDate, 'source' => 'plugin'];
        }
        return ['date' => $coreDate, 'source' => 'core'];
    }
}
