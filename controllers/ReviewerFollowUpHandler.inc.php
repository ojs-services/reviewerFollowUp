<?php

/**
 * @file controllers/ReviewerFollowUpHandler.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpHandler
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Manual reminder modal. Authorization is the core reviewer grid
 *        chain (PKPReviewerGridHandler::__construct/authorize) for its
 *        editReminder/sendReminder operations, plus server-side checks the
 *        core operations do not make: the assignment must be active (guide
 *        9.4) and the reviewer account enabled.
 */

import('classes.handler.Handler');
import('lib.pkp.classes.core.JSONMessage');

class ReviewerFollowUpHandler extends Handler
{
    /** @var ReviewerFollowUpPlugin */
    protected static $plugin;

    /**
     * @param $plugin ReviewerFollowUpPlugin
     */
    public static function setPlugin($plugin)
    {
        self::$plugin = $plugin;
    }

    /**
     * Same roles as the core reviewer grid's reminder operations.
     */
    public function __construct()
    {
        parent::__construct();
        $this->addRoleAssignment(
            [ROLE_ID_MANAGER, ROLE_ID_SUB_EDITOR, ROLE_ID_ASSISTANT],
            ['editReminder', 'sendReminder']
        );
    }

    /**
     * @copydoc PKPHandler::authorize()
     */
    public function authorize($request, &$args, $roleAssignments)
    {
        $stageId = $request->getUserVar('stageId'); // Validated by WorkflowStageAccessPolicy.

        import('lib.pkp.classes.security.authorization.WorkflowStageAccessPolicy');
        $workflowStageAccessPolicy = new WorkflowStageAccessPolicy($request, $args, $roleAssignments, 'submissionId', $stageId, WORKFLOW_TYPE_EDITORIAL);

        import('lib.pkp.classes.security.authorization.internal.ReviewAssignmentRequiredPolicy');
        $workflowStageAccessPolicy->addPolicy(new ReviewAssignmentRequiredPolicy($request, $args, 'reviewAssignmentId', ['editReminder', 'sendReminder']));
        $this->addPolicy($workflowStageAccessPolicy);

        $success = parent::authorize($request, $args, $roleAssignments);

        // Authors never get reminder operations, even when also assigned as editor (core rule).
        self::$plugin->import('classes.ReviewerFollowUpGridFeature');
        if ($success && ReviewerFollowUpGridFeature::isCurrentUserAssignedAuthor($this)) {
            return false;
        }
        return $success;
    }

    /**
     * Show the reminder form.
     * @param $args array
     * @param $request PKPRequest
     * @return JSONMessage
     */
    public function editReminder($args, $request)
    {
        $form = $this->getForm();
        if (is_a($form, 'JSONMessage')) {
            return $form;
        }
        try {
            $form->initData();
            return new JSONMessage(true, $form->fetch($request));
        } catch (ReviewerFollowUpSchemaException $e) {
            return new JSONMessage(false, $e->getMessage());
        }
    }

    /**
     * Send the reminder.
     * @param $args array
     * @param $request PKPRequest
     * @return JSONMessage
     */
    public function sendReminder($args, $request)
    {
        $form = $this->getForm();
        if (is_a($form, 'JSONMessage')) {
            return $form;
        }
        $form->readInputData();
        if (!$form->validate()) {
            return new JSONMessage(true, $form->fetch($request));
        }
        try {
            $result = $form->execute();
        } catch (ReviewerFollowUpSchemaException $e) {
            return new JSONMessage(false, $e->getMessage());
        }

        // Message: the send result, and whether the deadline moved. A moved
        // deadline stays moved when the email did not go out (date first).
        $key = $result['status'];
        if (!empty($result['extended'])) {
            $key = $result['status'] === 'sent' ? 'sentExtended' : 'extendedNotSent';
        }
        $notificationManager = new NotificationManager();
        $notificationManager->createTrivialNotification(
            $request->getUser()->getId(),
            $result['status'] === 'sent' ? NOTIFICATION_TYPE_SUCCESS : NOTIFICATION_TYPE_ERROR,
            ['contents' => __('plugins.generic.reviewerFollowUp.notification.' . $key)]
        );
        $reviewAssignment = $this->getAuthorizedContextObject(ASSOC_TYPE_REVIEW_ASSIGNMENT);
        return DAO::getDataChangedEvent($reviewAssignment->getId());
    }

    /**
     * Build the form, or a JSON error when the assignment is no longer
     * active (the grid hides the button, but the URL can still be called).
     * @return ReviewerFollowUpReminderForm|JSONMessage
     */
    protected function getForm()
    {
        $context = Application::get()->getRequest()->getContext();
        $submission = $this->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);
        $reviewAssignment = $this->getAuthorizedContextObject(ASSOC_TYPE_REVIEW_ASSIGNMENT);

        self::$plugin->import('classes.ReviewerFollowUpReminderService');
        if (!ReviewerFollowUpReminderService::isActive($reviewAssignment, $submission)) {
            return new JSONMessage(false, __('plugins.generic.reviewerFollowUp.error.notActive'));
        }
        self::$plugin->import('controllers.form.ReviewerFollowUpReminderForm');
        return new ReviewerFollowUpReminderForm(self::$plugin, $context, $submission, $reviewAssignment);
    }
}
