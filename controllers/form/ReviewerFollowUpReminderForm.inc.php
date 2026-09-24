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
 *        editable subject and body.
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
        $this->templateKey = ReviewerFollowUpReminderService::getDefaultTemplateKey($reviewAssignment);
        parent::__construct($plugin->getTemplateResource('reminderForm.tpl'));

        $this->addCheck(new FormValidator($this, 'subject', 'required', 'plugins.generic.reviewerFollowUp.modal.error.subject'));
        $this->addCheck(new FormValidator($this, 'body', 'required', 'plugins.generic.reviewerFollowUp.modal.error.body'));
        $this->addCheck(new FormValidatorPost($this));
        $this->addCheck(new FormValidatorCSRF($this));
    }

    /**
     * @copydoc Form::initData()
     */
    public function initData()
    {
        $service = new ReviewerFollowUpReminderService($this->plugin);
        // Same language rule as core's own email forms: the editor's interface language.
        $prepared = $service->prepare($this->context, $this->submission, $this->reviewAssignment, $this->templateKey, true, AppLocale::getLocale());
        $this->_data = [
            'subject' => $prepared ? $prepared['subject'] : '',
            'body' => $prepared ? $prepared['body'] : '',
            'locale' => $prepared ? $prepared['locale'] : null,
        ];
    }

    /**
     * @copydoc Form::readInputData()
     */
    public function readInputData()
    {
        $this->readUserVars(['subject', 'body']);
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
        $result = $service->send($this->context, $this->submission, $this->reviewAssignment, $this->templateKey, 'manual', 'manual', [
            'subject' => $this->getData('subject'),
            'body' => $this->getData('body'),
            'sentBy' => $request->getUser()->getId(),
            'locale' => AppLocale::getLocale(),
        ]);
        parent::execute(...$functionArgs);
        return $result;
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
