<?php

/**
 * @file classes/ReviewerFollowUpDeadline.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpDeadline
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief New deadline from the manual reminder modal (1.0.1.1). Proposes a
 *        date, checks it, and writes only the two date columns of the
 *        review assignment, guarded so that an answer the reviewer gave
 *        while the modal was open is never overwritten.
 *
 * Which deadline: a reviewer who has not answered yet gets a new response
 * deadline, and the review deadline moves by the same number of days; a
 * reviewer who accepted gets a new review deadline only.
 */

import('classes.log.SubmissionEventLogEntry'); // SUBMISSION_LOG_REVIEW_SET_DUE_DATE
import('lib.pkp.classes.log.SubmissionLog');

use Illuminate\Database\Capsule\Manager as Capsule;

class ReviewerFollowUpDeadline
{
    /** Largest accepted extension setting, in days. */
    const MAX_DAYS = 90;

    /** @var ReviewerFollowUpPlugin */
    protected $plugin;

    /**
     * @param $plugin ReviewerFollowUpPlugin
     */
    public function __construct($plugin)
    {
        $this->plugin = $plugin;
    }

    /**
     * The deadline the modal edits: response (not answered yet) or review (accepted).
     * @param $reviewAssignment ReviewAssignment
     * @return string response|review
     */
    public static function getField($reviewAssignment)
    {
        return $reviewAssignment->getDateConfirmed() ? 'review' : 'response';
    }

    /**
     * @param $reviewAssignment ReviewAssignment
     * @return string|null Y-m-d
     */
    public static function getCurrentDate($reviewAssignment)
    {
        $date = self::getField($reviewAssignment) === 'review' ? $reviewAssignment->getDateDue() : $reviewAssignment->getDateResponseDue();
        return $date ? substr($date, 0, 10) : null;
    }

    /**
     * What the modal proposes. An overdue deadline: today + N days, selected.
     * A deadline still ahead: current + N days, offered but not selected,
     * so nothing changes unless the editor asks for it. N = 0: no proposal.
     * @param $reviewAssignment ReviewAssignment
     * @param $days int Setting "extra days proposed when reminding"
     * @param $today string|null Y-m-d, for tests
     * @return array ['field', 'current', 'overdue', 'proposed', 'extend']
     */
    public static function propose($reviewAssignment, $days, $today = null)
    {
        $today = $today ?: date('Y-m-d');
        $current = self::getCurrentDate($reviewAssignment);
        $overdue = $current !== null && $current < $today;
        $days = max(0, (int) $days);
        if ($days === 0) {
            $proposed = $current && !$overdue ? $current : $today;
        } else {
            $proposed = self::shift($overdue || !$current ? $today : $current, $days);
        }
        return [
            'field' => self::getField($reviewAssignment),
            'current' => $current,
            'overdue' => $overdue,
            'proposed' => $proposed,
            'extend' => $overdue && $days > 0,
        ];
    }

    /**
     * New pair of dates for a new value of the edited deadline. Response
     * deadline moved: the review deadline moves by the same number of days
     * and never ends before the response deadline.
     * @param $reviewAssignment ReviewAssignment
     * @param $newDate string Y-m-d
     * @return array ['responseDue' => Y-m-d H:i:s, 'reviewDue' => Y-m-d H:i:s]
     */
    public static function computeDates($reviewAssignment, $newDate)
    {
        $oldResponse = $reviewAssignment->getDateResponseDue();
        $oldReview = $reviewAssignment->getDateDue();
        if (self::getField($reviewAssignment) === 'review') {
            return [
                'responseDue' => $oldResponse,
                'reviewDue' => $newDate . ' 00:00:00',
            ];
        }
        $reviewDue = $oldReview ? substr($oldReview, 0, 10) : $newDate;
        if ($oldResponse) {
            $delta = self::daysBetween(substr($oldResponse, 0, 10), $newDate);
            $reviewDue = self::shift($reviewDue, $delta);
        }
        if ($reviewDue < $newDate) {
            $reviewDue = $newDate;
        }
        return [
            'responseDue' => $newDate . ' 00:00:00',
            'reviewDue' => $reviewDue . ' 00:00:00',
        ];
    }

    /**
     * Server-side check of a posted date.
     * @param $value string
     * @return string|null Error locale key, or null when valid
     */
    public static function validateDate($value)
    {
        $value = trim((string) $value);
        $date = DateTime::createFromFormat('!Y-m-d', $value);
        if (!$date || $date->format('Y-m-d') !== $value) {
            return 'plugins.generic.reviewerFollowUp.modal.error.dateInvalid';
        }
        if ($value < date('Y-m-d')) {
            return 'plugins.generic.reviewerFollowUp.modal.error.datePast';
        }
        return null;
    }

    /**
     * Write the new deadline. Only the date columns, and only while the
     * assignment is still open in the state the modal was built for (not
     * answered / accepted), so an answer that arrived meanwhile wins.
     * Then reopen the matching "before the deadline" claim and log it.
     * @param $context Context
     * @param $submission Submission
     * @param $reviewAssignment ReviewAssignment As read for this request
     * @param $newDate string Y-m-d
     * @param $userId int
     * @return array|null ['old' => [...], 'new' => [...]] or null when the assignment changed meanwhile
     */
    public function apply($context, $submission, $reviewAssignment, $newDate, $userId)
    {
        $field = self::getField($reviewAssignment);
        $new = self::computeDates($reviewAssignment, $newDate);
        $old = [
            'responseDue' => $reviewAssignment->getDateResponseDue(),
            'reviewDue' => $reviewAssignment->getDateDue(),
        ];

        $query = Capsule::table('review_assignments')
            ->where('review_id', (int) $reviewAssignment->getId())
            ->whereNull('date_completed')
            ->where('declined', 0)
            ->where('cancelled', 0);
        if ($field === 'review') {
            $query->whereNotNull('date_confirmed');
        } else {
            $query->whereNull('date_confirmed');
        }
        $updated = $query->update([
            'date_response_due' => $new['responseDue'],
            'date_due' => $new['reviewDue'],
            'last_modified' => Core::getCurrentDate(),
        ]);
        if (!$updated) {
            return null;
        }

        $reopen = [];
        if ((string) $old['responseDue'] !== (string) $new['responseDue']) {
            $reopen[] = 'response_due_before';
        }
        if ((string) $old['reviewDue'] !== (string) $new['reviewDue']) {
            $reopen[] = 'due_before';
        }
        DAORegistry::getDAO('ReviewerFollowUpLogDAO')->reopenClaims($reviewAssignment->getId(), $reopen);

        // Logged with core's own message key, the one core's Edit window
        // uses, so the entry still reads correctly when this plugin is
        // disabled or removed. A response-deadline change also moves the
        // review deadline, so the message (review deadline set to X) is
        // true in both cases. The old and new dates are kept as extra
        // parameters; the message does not show them.
        $reviewer = DAORegistry::getDAO('UserDAO')->getById($reviewAssignment->getReviewerId());
        $day = function ($date) {
            return $date ? substr($date, 0, 10) : '';
        };
        SubmissionLog::logEvent(
            Application::get()->getRequest(),
            $submission,
            SUBMISSION_LOG_REVIEW_SET_DUE_DATE,
            'log.review.reviewDueDateSet',
            [
                'reviewAssignmentId' => $reviewAssignment->getId(),
                'reviewerName' => $reviewer ? $reviewer->getFullName() : '',
                'dueDate' => $this->formatter()->formatDate($context, $new['reviewDue']),
                'submissionId' => $submission->getId(),
                'stageId' => $reviewAssignment->getStageId(),
                'round' => $reviewAssignment->getRound(),
                'changedField' => $field,
                'oldResponseDue' => $day($old['responseDue']),
                'newResponseDue' => $day($new['responseDue']),
                'oldReviewDue' => $day($old['reviewDue']),
                'newReviewDue' => $day($new['reviewDue']),
            ]
        );
        return ['old' => $old, 'new' => $new];
    }

    /**
     * Old-to-new pairs of the date strings as they appear in the email
     * text, only for dates that changed.
     * @param $extended array apply() result ['old' => [...], 'new' => [...]]
     * @param $format callable date -> text, as the email shows it
     * @return array [old text => new text]
     */
    public static function replacementPairs($extended, $format)
    {
        $pairs = [];
        foreach (['responseDue', 'reviewDue'] as $key) {
            $from = $format($extended['old'][$key]);
            $to = $format($extended['new'][$key]);
            if ($from !== $to && $from !== '_____') {
                $pairs[$from] = $to;
            }
        }
        return $pairs;
    }

    /**
     * Replace all pairs in one pass, so a new date that equals another old
     * date is not replaced a second time (new response date = old review
     * date).
     * @param $text string
     * @param $pairs array
     * @return string
     */
    public static function replaceDates($text, $pairs)
    {
        return $pairs ? strtr((string) $text, $pairs) : (string) $text;
    }

    /**
     * @return ReviewerFollowUpReminderService
     */
    protected function formatter()
    {
        $this->plugin->import('classes.ReviewerFollowUpReminderService');
        return new ReviewerFollowUpReminderService($this->plugin);
    }

    /**
     * @param $date string Y-m-d
     * @param $days int
     * @return string Y-m-d
     */
    public static function shift($date, $days)
    {
        return date('Y-m-d', strtotime($date . ' ' . ($days >= 0 ? '+' : '') . (int) $days . ' days'));
    }

    /**
     * @return int Whole days from $from to $to (Y-m-d).
     */
    public static function daysBetween($from, $to)
    {
        return (int) (new DateTime($from))->diff(new DateTime($to))->format('%r%a');
    }
}
