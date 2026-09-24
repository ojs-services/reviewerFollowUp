<?php

/**
 * @file classes/ReviewerFollowUpGridFeature.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpGridFeature
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Adds the "Send Reminder" row action to the editorial reviewer grid
 *        (ReviewerGridHandler only; registered on
 *        reviewergridhandler::initfeatures). Core grid classes are not
 *        overridden. The component handler repeats every check server-side.
 */

import('lib.pkp.classes.controllers.grid.feature.GridFeature');
import('lib.pkp.classes.linkAction.LinkAction');
import('lib.pkp.classes.linkAction.request.AjaxModal');

class ReviewerFollowUpGridFeature extends GridFeature
{
    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /**
     * @param $plugin ReviewerFollowUpPlugin
     */
    public function __construct($plugin)
    {
        parent::__construct('reviewerFollowUp');
        $this->plugin = $plugin;
    }

    /**
     * @copydoc GridFeature::getInitializedRowInstance()
     */
    public function getInitializedRowInstance($args)
    {
        $grid = $args['grid'];
        $row = $args['row'];
        $reviewAssignment = $row->getData();
        if (!is_a($reviewAssignment, 'ReviewAssignment')) {
            return;
        }
        if ($reviewAssignment->getDeclined() || $reviewAssignment->getCancelled() || $reviewAssignment->getDateCompleted()) {
            return;
        }
        if (self::isCurrentUserAssignedAuthor($grid)) {
            return;
        }
        $submission = $grid->getAuthorizedContextObject(ASSOC_TYPE_SUBMISSION);
        $this->plugin->import('classes.ReviewerFollowUpReminderService');
        if (!$submission || !ReviewerFollowUpReminderService::isActive($reviewAssignment, $submission)) {
            return;
        }

        $request = Application::get()->getRequest();
        $url = $request->getDispatcher()->url(
            $request,
            ROUTE_COMPONENT,
            null,
            ReviewerFollowUpPlugin::HANDLER_COMPONENT,
            'editReminder',
            null,
            [
                'submissionId' => $submission->getId(),
                'stageId' => $reviewAssignment->getStageId(),
                'reviewAssignmentId' => $reviewAssignment->getId(),
            ]
        );
        $row->addAction(new LinkAction(
            'reviewerFollowUp',
            new AjaxModal($url, __('plugins.generic.reviewerFollowUp.modal.title'), 'modal_email'),
            __('plugins.generic.reviewerFollowUp.action.sendReminder'),
            'notify'
        ));
    }

    /**
     * Core's author check (PKPReviewerGridHandler::authorize): the current
     * user holds the author role on any stage of this submission. Such users
     * never get reminder operations, whatever else they are assigned as.
     * @param $handler PKPHandler
     * @return boolean
     */
    public static function isCurrentUserAssignedAuthor($handler)
    {
        $userAssignedRoles = (array) $handler->getAuthorizedContextObject(ASSOC_TYPE_ACCESSIBLE_WORKFLOW_STAGES);
        foreach ($userAssignedRoles as $roles) {
            if (in_array(ROLE_ID_AUTHOR, (array) $roles)) {
                return true;
            }
        }
        return false;
    }
}
