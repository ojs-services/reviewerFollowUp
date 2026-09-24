<?php

/**
 * @file classes/ReviewerFollowUpRuleEngine.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpRuleEngine
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Turns the journal's rule settings into a plan: which review
 *        assignment gets which rule now. The same plan drives the real run
 *        and the dry-run preview, so the preview shows exactly what a run
 *        would send.
 *
 * Plan actions:
 *   send        rule is due and nothing prevents it
 *   superseded  another rule of the same assignment is due with a later
 *               trigger date; handled (claimed) without sending (D-12)
 *   expired     trigger date is more than CATCH_UP_DAYS in the past;
 *               handled without sending (catch-up window)
 *   cooldown    a reminder went out within cooldownHours (plugin log or
 *               core date_reminded, read only); retried on a later run
 */

import('classes.submission.Submission'); // STATUS_QUEUED outside web requests (acron, CLI)

class ReviewerFollowUpRuleEngine
{
    /** Trigger dates older than this many days are not sent (guide 3.2). */
    const CATCH_UP_DAYS = 3;

    /** Tie-break when two rules trigger on the same day: later in the list wins. */
    const PRIORITY = ['invite_1', 'invite_2', 'response_due_before', 'accept_1', 'accept_2', 'due_before'];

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
     * @param $context Context
     * @param $today string|null Y-m-d, for tests; defaults to today
     * @return array of plan entries:
     *   ['reviewId', 'submissionId', 'reviewerId', 'reviewerName', 'ruleKey', 'templateKey', 'triggerDate', 'action']
     */
    public function plan($context, $today = null)
    {
        $today = $today ?: date('Y-m-d');
        $contextId = $context->getId();
        $days = [];
        foreach (ReviewerFollowUpPlugin::AUTO_RULES as $ruleKey => $settingName) {
            $days[$ruleKey] = (int) $this->plugin->getFollowUpSetting($contextId, $settingName);
        }
        if (!array_filter($days)) {
            return [];
        }
        $ruleTemplates = array_merge(
            ReviewerFollowUpPlugin::getDefaultRuleTemplates(),
            (array) $this->plugin->getFollowUpSetting($contextId, 'ruleTemplates')
        );
        $cooldownHours = (int) $this->plugin->getFollowUpSetting($contextId, 'cooldownHours');

        $rows = $this->getActiveAssignments($contextId);
        if (empty($rows)) {
            return [];
        }
        $reviewIds = array_map(function ($row) { return (int) $row->review_id; }, $rows);
        $logDao = DAORegistry::getDAO('ReviewerFollowUpLogDAO'); /* @var $logDao ReviewerFollowUpLogDAO */
        $claims = $logDao->getClaims($reviewIds);
        if ($this->plugin->getFollowUpSetting($contextId, 'testMode')) {
            // Test sends are not claimed; skip what already went to the test address today.
            foreach ($logDao->getTestSendsToday($reviewIds) as $reviewId => $rules) {
                $claims[$reviewId] = (isset($claims[$reviewId]) ? $claims[$reviewId] : []) + $rules;
            }
        }
        $lastSent = $logDao->getLastSentDates($reviewIds);

        $plan = [];
        foreach ($rows as $row) {
            $reviewId = (int) $row->review_id;
            $due = [];
            foreach ($this->triggers($row, $days, $today) as $ruleKey => $triggerDate) {
                if ($triggerDate > $today || isset($claims[$reviewId][$ruleKey])) {
                    continue;
                }
                $due[$ruleKey] = $triggerDate;
            }
            if (empty($due)) {
                continue;
            }

            // Latest trigger date wins; ties go to the later rule in PRIORITY.
            uksort($due, function ($a, $b) use ($due) {
                if ($due[$a] !== $due[$b]) {
                    return strcmp($due[$b], $due[$a]);
                }
                return array_search($b, self::PRIORITY) - array_search($a, self::PRIORITY);
            });
            $winner = key($due);

            $base = [
                'reviewId' => $reviewId,
                'submissionId' => (int) $row->submission_id,
                'reviewerId' => (int) $row->reviewer_id,
                'reviewerName' => trim($row->reviewer_username),
            ];
            foreach ($due as $ruleKey => $triggerDate) {
                if ($ruleKey !== $winner) {
                    $action = 'superseded';
                } elseif (self::daysBetween($triggerDate, $today) > self::CATCH_UP_DAYS) {
                    $action = 'expired';
                } elseif ($this->inCooldown($row, isset($lastSent[$reviewId]) ? $lastSent[$reviewId] : null, $cooldownHours)) {
                    $action = 'cooldown';
                } else {
                    $action = 'send';
                }
                $plan[] = $base + [
                    'ruleKey' => $ruleKey,
                    'templateKey' => $ruleTemplates[$ruleKey],
                    'triggerDate' => $triggerDate,
                    'action' => $action,
                ];
            }
        }
        return $plan;
    }

    /**
     * Trigger date (Y-m-d) of every enabled rule that applies to this row.
     * Calendar days only; the time of day is ignored (Q-14).
     * @return array rule_key => Y-m-d
     */
    protected function triggers($row, $days, $today)
    {
        $triggers = [];
        $shift = function ($date, $n) {
            return date('Y-m-d', strtotime(substr($date, 0, 10) . ' ' . ($n >= 0 ? '+' : '') . $n . ' days'));
        };
        if (empty($row->date_confirmed)) {
            foreach (['invite_1', 'invite_2'] as $ruleKey) {
                if ($days[$ruleKey] > 0 && $row->date_notified) {
                    $triggers[$ruleKey] = $shift($row->date_notified, $days[$ruleKey]);
                }
            }
            // "Before" rules only while the deadline is still ahead (or today).
            if ($days['response_due_before'] > 0 && $row->date_response_due && substr($row->date_response_due, 0, 10) >= $today) {
                $triggers['response_due_before'] = $shift($row->date_response_due, -$days['response_due_before']);
            }
        } else {
            foreach (['accept_1', 'accept_2'] as $ruleKey) {
                if ($days[$ruleKey] > 0) {
                    $triggers[$ruleKey] = $shift($row->date_confirmed, $days[$ruleKey]);
                }
            }
            if ($days['due_before'] > 0 && $row->date_due && substr($row->date_due, 0, 10) >= $today) {
                $triggers['due_before'] = $shift($row->date_due, -$days['due_before']);
            }
        }
        return $triggers;
    }

    /**
     * Cooldown uses the plugin log and core's date_reminded (read only,
     * D-17), so a reminder sent from core's own link also counts.
     * @return boolean
     */
    protected function inCooldown($row, $lastPluginSend, $cooldownHours)
    {
        if ($cooldownHours <= 0) {
            return false;
        }
        $last = max((string) $lastPluginSend, (string) $row->date_reminded);
        return $last !== '' && strtotime($last) > time() - $cooldownHours * 3600;
    }

    /**
     * Active assignments of the journal: queued
     * submission in the review stage, current round, not declined,
     * cancelled or completed, reviewer account enabled. Honors
     * onlyNewAssignments (guide I-4).
     * @param $contextId int
     * @return array of stdClass
     */
    protected function getActiveAssignments($contextId)
    {
        $params = [(int) $contextId];
        $sql = 'SELECT r.review_id, r.submission_id, r.reviewer_id, r.date_notified, r.date_confirmed,
                    r.date_due, r.date_response_due, r.date_reminded, r.date_assigned, u.username AS reviewer_username
                FROM review_assignments r
                JOIN submissions s ON s.submission_id = r.submission_id
                JOIN review_rounds rr ON rr.review_round_id = r.review_round_id
                JOIN users u ON u.user_id = r.reviewer_id
                WHERE s.context_id = ?
                    AND s.status = ' . STATUS_QUEUED . '
                    AND s.stage_id = ' . WORKFLOW_STAGE_ID_EXTERNAL_REVIEW . '
                    AND r.stage_id = ' . WORKFLOW_STAGE_ID_EXTERNAL_REVIEW . '
                    AND rr.round = (SELECT MAX(rr2.round) FROM review_rounds rr2 WHERE rr2.submission_id = r.submission_id AND rr2.stage_id = ' . WORKFLOW_STAGE_ID_EXTERNAL_REVIEW . ')
                    AND r.date_notified IS NOT NULL AND r.date_completed IS NULL
                    AND r.declined = 0 AND r.cancelled = 0
                    AND u.disabled = 0';
        if ($this->plugin->getFollowUpSetting($contextId, 'onlyNewAssignments')) {
            $enabledAt = $this->plugin->getFollowUpSetting($contextId, 'autoEnabledAt');
            if (!$enabledAt) {
                return [];
            }
            $sql .= ' AND r.date_assigned >= ?';
            $params[] = $enabledAt;
        }
        $sql .= ' ORDER BY r.review_id';
        return Illuminate\Database\Capsule\Manager::select($sql, $params);
    }

    /**
     * @return int Whole days from $from to $to.
     */
    protected static function daysBetween($from, $to)
    {
        return (int) (new DateTime($from))->diff(new DateTime($to))->format('%r%a');
    }
}
