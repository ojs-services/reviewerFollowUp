<?php

/**
 * @file classes/ReviewerFollowUpInvitationHistory.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpInvitationHistory
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief "Invited to this submission before" (1.0.1.1). A notice, never a
 *        block: every reviewer stays selectable exactly as in core.
 *
 *  - Remembers reviewers removed before answering (core deletes their
 *    assignment): EditorAction::clearReview, ids and dates only.
 *  - In the reviewer selection form of a submission, shows a short box
 *    above the list (server-rendered) and a mark next to the matching
 *    reviewers in the list. The mark is matched by user id, read from the
 *    list item itself, so it stays on the right person after a search or
 *    "load more" and with two reviewers of the same name.
 *
 * Who sees it: only users who can open that form, and never anyone assigned
 * as author of the submission. Core refuses the form to authors
 * (PKPReviewerGridHandler::_getAuthorDeniedOps), but not to a journal
 * manager or admin who is also the author (tested on 3.3.0-22), so the
 * author check is made here as well. No API endpoint is added.
 */

class ReviewerFollowUpInvitationHistory
{
    /** Core operations that render the reviewer selection form. */
    const FORM_OPS = ['showReviewerForm', 'reloadReviewerForm'];

    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /** @var string|null HTML waiting for the output filter */
    protected $pendingHtml = null;

    /**
     * @param $plugin ReviewerFollowUpPlugin
     */
    public function __construct($plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * EditorAction::clearReview. Runs before core deletes (not answered)
     * or cancels (accepted) the assignment. Only the "not answered" case
     * loses its record, so only that one is written. Returns false: core
     * goes on as usual. If core then stops, the row stays harmless, since
     * the history only counts rows whose assignment is really gone.
     * @param $hookName string
     * @param $args array [&$submission, $reviewAssignment]
     * @return boolean
     */
    public function callbackClearReview($hookName, $args)
    {
        $submission = $args[0];
        $reviewAssignment = $args[1];
        if (!$reviewAssignment || $reviewAssignment->getDateConfirmed()) {
            return false;
        }
        try {
            $user = Application::get()->getRequest()->getUser();
            DAORegistry::getDAO('ReviewerFollowUpLogDAO')->insertRemoved([
                'context_id' => (int) $submission->getContextId(),
                'submission_id' => (int) $submission->getId(),
                'review_id' => (int) $reviewAssignment->getId(),
                'reviewer_id' => (int) $reviewAssignment->getReviewerId(),
                'review_round_id' => $reviewAssignment->getReviewRoundId() ? (int) $reviewAssignment->getReviewRoundId() : null,
                'round' => $reviewAssignment->getRound() ? (int) $reviewAssignment->getRound() : null,
                'stage_id' => $reviewAssignment->getStageId() ? (int) $reviewAssignment->getStageId() : null,
                'date_notified' => $reviewAssignment->getDateNotified() ?: null,
                'date_removed' => Core::getCurrentDate(),
                'removed_by' => $user ? (int) $user->getId() : null,
            ]);
        } catch (Throwable $e) {
            // Never stop the editor's removal because of the trace.
            error_log('[reviewerFollowUp] could not record removed reviewer: ' . $e->getMessage());
        }
        return false;
    }

    /**
     * UserAction::mergeUsers: the trace follows the remaining account.
     * @param $hookName string
     * @param $args array [&$oldUserId, &$newUserId]
     * @return boolean
     */
    public function callbackMergeUsers($hookName, $args)
    {
        try {
            DAORegistry::getDAO('ReviewerFollowUpLogDAO')->mergeUsers($args[0], $args[1]);
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] could not merge removed-reviewer trace: ' . $e->getMessage());
        }
        return false;
    }

    /**
     * advancedsearchreviewerform::display: build the box for this
     * submission and let an output filter put it above the list.
     * @param $hookName string
     * @param $args array [$form, &$returner]
     * @return boolean
     */
    public function callbackReviewerFormDisplay($hookName, $args)
    {
        $form = $args[0];
        $request = Application::get()->getRequest();
        $router = $request->getRouter();
        if (!$router || !in_array($router->getRequestedOp($request), self::FORM_OPS, true)) {
            return false;
        }
        $user = $request->getUser();
        if (!$user) {
            return false;
        }
        try {
            if ($this->isAuthor((int) $form->getSubmissionId(), (int) $user->getId())) {
                return false;
            }
            $html = $this->renderBox($request, (int) $form->getSubmissionId());
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] invitation history unavailable: ' . $e->getMessage());
            return false;
        }
        if ($html === null) {
            return false;
        }
        $this->pendingHtml = $html;
        TemplateManager::getManager($request)->registerFilter('output', [$this, 'outputFilter']);
        return false;
    }

    /**
     * Assigned as author of this submission, in any stage (one query).
     * @param $submissionId int
     * @param $userId int
     * @return boolean
     */
    public function isAuthor($submissionId, $userId)
    {
        return Illuminate\Database\Capsule\Manager::table('stage_assignments as sa')
            ->join('user_groups as ug', 'ug.user_group_id', '=', 'sa.user_group_id')
            ->where('sa.submission_id', (int) $submissionId)
            ->where('sa.user_id', (int) $userId)
            ->where('ug.role_id', ROLE_ID_AUTHOR)
            ->exists();
    }

    /**
     * Insert the box at the top of the reviewer selection form, once.
     * @param $output string
     * @param $template object
     * @return string
     */
    public function outputFilter($output, $template)
    {
        $anchor = '<div id="searchGridAndButton">';
        if ($this->pendingHtml === null || strpos($output, 'id="advancedReviewerSearch"') === false || ($pos = strpos($output, $anchor)) === false) {
            return $output;
        }
        $html = $this->pendingHtml;
        $this->pendingHtml = null;
        TemplateManager::getManager(Application::get()->getRequest())->unregisterFilter('output', [$this, 'outputFilter']);
        $pos += strlen($anchor);
        return substr($output, 0, $pos) . $html . substr($output, $pos);
    }

    /**
     * The box, or null when nobody was invited before.
     * Queries: one for the history, one for the names (only when there is
     * history), whatever the number of reviewers.
     * @param $request PKPRequest
     * @param $submissionId int
     * @return string|null
     */
    public function renderBox($request, $submissionId)
    {
        $rows = DAORegistry::getDAO('ReviewerFollowUpLogDAO')->getInvitationHistory($submissionId);
        if (empty($rows)) {
            return null;
        }
        $names = $this->getNames(array_unique(array_map(function ($row) { return (int) $row->reviewer_id; }, $rows)));

        $entries = [];
        $marks = [];
        foreach ($rows as $row) {
            $userId = (int) $row->reviewer_id;
            $label = __('plugins.generic.reviewerFollowUp.history.status.' . $row->status);
            $detail = __('plugins.generic.reviewerFollowUp.history.detail', [
                'round' => (int) $row->round,
                'date' => $this->formatDate($row->event_date),
            ]);
            $entries[] = [
                'name' => isset($names[$userId]) ? $names[$userId] : '#' . $userId,
                'status' => $row->status,
                'label' => $label,
                'detail' => $detail,
            ];
            $marks[$userId][] = $label . ' (' . $detail . ')';
        }

        $templateMgr = TemplateManager::getManager($request);
        $templateMgr->assign([
            'rfuHistoryEntries' => $entries,
            'rfuHistoryMarks' => $marks,
            'rfuHistoryMarkLabel' => __('plugins.generic.reviewerFollowUp.history.mark'),
        ]);
        return $templateMgr->fetch($this->plugin->getTemplateResource('invitationHistory.tpl'));
    }

    /**
     * Full names in one query, in the interface language, then the site's
     * primary language, then any.
     * @param $userIds array
     * @return array user id => name
     */
    protected function getNames($userIds)
    {
        if (empty($userIds)) {
            return [];
        }
        $rows = Illuminate\Database\Capsule\Manager::table('user_settings')
            ->whereIn('user_id', array_values($userIds))
            ->whereIn('setting_name', ['givenName', 'familyName'])
            ->get(['user_id', 'setting_name', 'locale', 'setting_value']);
        $order = array_values(array_unique([AppLocale::getLocale(), AppLocale::getPrimaryLocale()]));
        $parts = [];
        foreach ($rows as $row) {
            $rank = array_search($row->locale, $order, true);
            $rank = $rank === false ? 99 : $rank;
            $key = (int) $row->user_id . '|' . $row->setting_name;
            if (trim((string) $row->setting_value) !== '' && (!isset($parts[$key]) || $rank < $parts[$key][0])) {
                $parts[$key] = [$rank, trim($row->setting_value)];
            }
        }
        $names = [];
        foreach ($userIds as $userId) {
            $given = isset($parts[$userId . '|givenName']) ? $parts[$userId . '|givenName'][1] : '';
            $family = isset($parts[$userId . '|familyName']) ? $parts[$userId . '|familyName'][1] : '';
            $names[$userId] = trim($given . ' ' . $family);
        }
        return $names;
    }

    /**
     * @param $date string|null
     * @return string
     */
    protected function formatDate($date)
    {
        if (!$date || ($time = strtotime($date)) === false) {
            return '—';
        }
        $context = Application::get()->getRequest()->getContext();
        $format = $context ? $context->getLocalizedDateFormatShort() : '%Y-%m-%d';
        return function_exists('PHP81_BC\strftime') ? \PHP81_BC\strftime($format, $time) : date('Y-m-d', $time);
    }
}
