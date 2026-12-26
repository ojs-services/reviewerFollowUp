<?php

/**
 * @file classes/ReviewerFollowUpLogDAO.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpLogDAO
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Access to reviewer_followup_log (append-only, guide I-6: no UPDATE,
 *        no DELETE), to the reviewer_followup_sent claim ledger (a claim of a
 *        "before the deadline" rule is reopened when the deadline moves) and
 *        to reviewer_followup_removed (reviewers removed before answering).
 *        Every query goes through guard(): a missing table clears the
 *        schema stamp and surfaces a readable error (D-20).
 */

import('lib.pkp.classes.db.DAO');

use Illuminate\Database\Capsule\Manager as Capsule;

/**
 * Thrown when a plugin table is missing. The message is user-facing; the
 * schema stamp has already been cleared, so the next request heals.
 */
class ReviewerFollowUpSchemaException extends Exception
{
}

class ReviewerFollowUpLogDAO extends DAO
{
    const TABLE = 'reviewer_followup_log';
    const SENT_TABLE = 'reviewer_followup_sent';
    const REMOVED_TABLE = 'reviewer_followup_removed';

    /** SQLSTATE codes for "table does not exist" (MySQL/MariaDB, PostgreSQL). */
    const MISSING_TABLE_STATES = ['42S02', '42P01'];

    /**
     * Append one log row.
     * @param $row array Column => value; date_created defaults to now.
     * @return int The new log_id.
     * @throws ReviewerFollowUpSchemaException When the table is missing.
     */
    public function insertLog($row)
    {
        if (!isset($row['date_created'])) {
            $row['date_created'] = Core::getCurrentDate();
        }
        return (int) $this->guard(function () use ($row) {
            return Capsule::table(self::TABLE)->insertGetId($row, 'log_id');
        });
    }

    /**
     * Latest successful reminder for a review assignment, any rule.
     * @param $reviewId int
     * @return string|null Datetime
     */
    public function getLastSentDate($reviewId)
    {
        return $this->guard(function () use ($reviewId) {
            return Capsule::table(self::TABLE)
                ->where('review_id', (int) $reviewId)
                ->where('status', 'sent')
                ->max('date_created');
        });
    }

    /**
     * Most recent log rows of a journal, newest first, with reviewer names.
     * @param $contextId int
     * @param $limit int
     * @return array of stdClass
     */
    public function getRecent($contextId, $limit = 20)
    {
        return $this->guard(function () use ($contextId, $limit) {
            return Capsule::table(self::TABLE . ' as l')
                ->leftJoin('users as u', 'u.user_id', '=', 'l.reviewer_id')
                ->where('l.context_id', (int) $contextId)
                ->orderBy('l.log_id', 'desc')
                ->limit((int) $limit)
                ->get(['l.*', 'u.username as reviewer_username'])
                ->all();
        });
    }

    /**
     * Claim (review_id, rule_key) for an automatic rule before sending
     * (guide I-5). The unique key makes a second claim fail, so a rule is
     * handled at most once even when two runs overlap.
     * @param $reviewId int
     * @param $ruleKey string
     * @return int|null sent_id, or null when already claimed.
     */
    public function claim($reviewId, $ruleKey)
    {
        return $this->guard(function () use ($reviewId, $ruleKey) {
            try {
                return (int) Capsule::table(ReviewerFollowUpLogDAO::SENT_TABLE)->insertGetId([
                    'review_id' => (int) $reviewId,
                    'rule_key' => $ruleKey,
                    'date_created' => Core::getCurrentDate(),
                ], 'sent_id');
            } catch (Illuminate\Database\QueryException $e) {
                // 23000 / 23505: integrity constraint (duplicate) = already handled.
                if (in_array((string) $e->getCode(), ['23000', '23505'], true)) {
                    return null;
                }
                throw $e;
            }
        });
    }

    /**
     * Link a claim to the log row describing what happened.
     * @param $sentId int
     * @param $logId int
     */
    public function attachLog($sentId, $logId)
    {
        $this->guard(function () use ($sentId, $logId) {
            Capsule::table(self::SENT_TABLE)->where('sent_id', (int) $sentId)->update(['log_id' => (int) $logId]);
        });
    }

    /**
     * Rule keys already claimed for these review assignments.
     * @param $reviewIds array
     * @return array review_id => [rule_key => true]
     */
    public function getClaims($reviewIds)
    {
        if (empty($reviewIds)) {
            return [];
        }
        return $this->guard(function () use ($reviewIds) {
            $claims = [];
            $rows = Capsule::table(self::SENT_TABLE)->whereIn('review_id', array_map('intval', $reviewIds))->get(['review_id', 'rule_key']);
            foreach ($rows as $row) {
                $claims[(int) $row->review_id][$row->rule_key] = true;
            }
            return $claims;
        });
    }

    /**
     * Latest successful send per review assignment.
     * @param $reviewIds array
     * @return array review_id => datetime
     */
    public function getLastSentDates($reviewIds)
    {
        if (empty($reviewIds)) {
            return [];
        }
        return $this->guard(function () use ($reviewIds) {
            return Capsule::table(self::TABLE)
                ->whereIn('review_id', array_map('intval', $reviewIds))
                ->where('status', 'sent')
                ->selectRaw('review_id, MAX(date_created) AS last_sent')
                ->groupBy('review_id')
                ->pluck('last_sent', 'review_id')
                ->all();
        });
    }

    /**
     * Reopen claims of the given rules, so a "N days before the deadline"
     * reminder can go out once more for a moved deadline. Other rules keep
     * their claims (invite_* and accept_* count from the invitation and
     * acceptance dates, which do not move).
     * @param $reviewId int
     * @param $ruleKeys array
     * @return int Number of claims reopened
     */
    public function reopenClaims($reviewId, $ruleKeys)
    {
        if (empty($ruleKeys)) {
            return 0;
        }
        return (int) $this->guard(function () use ($reviewId, $ruleKeys) {
            return Capsule::table(self::SENT_TABLE)
                ->where('review_id', (int) $reviewId)
                ->whereIn('rule_key', array_values($ruleKeys))
                ->delete();
        });
    }

    /**
     * Remember a reviewer removed before answering. Ids and dates only.
     * @param $row array Column => value
     * @return int
     */
    public function insertRemoved($row)
    {
        return (int) $this->guard(function () use ($row) {
            return Capsule::table(self::REMOVED_TABLE)->insertGetId($row, 'removed_id');
        });
    }

    /**
     * Merged accounts (UserAction::mergeUsers): the trace follows the
     * reviewer to the account that remains.
     * @param $oldUserId int
     * @param $newUserId int
     */
    public function mergeUsers($oldUserId, $newUserId)
    {
        $this->guard(function () use ($oldUserId, $newUserId) {
            Capsule::table(self::REMOVED_TABLE)->where('reviewer_id', (int) $oldUserId)->update(['reviewer_id' => (int) $newUserId]);
            Capsule::table(self::REMOVED_TABLE)->where('removed_by', (int) $oldUserId)->update(['removed_by' => (int) $newUserId]);
        });
    }

    /**
     * Every earlier invitation of this submission, all rounds and stages,
     * in one query: what review_assignments still holds (declined,
     * cancelled after accepting, completed; read, never copied) plus the
     * reviewers removed before answering whose assignment is really gone.
     * Open assignments are left out: the reviewer list already shows them.
     * @param $submissionId int
     * @return array of stdClass: reviewer_id, status, round, event_date
     */
    public function getInvitationHistory($submissionId)
    {
        $sql = "SELECT r.reviewer_id,
                    CASE WHEN r.declined = 1 THEN 'declined'
                         WHEN r.cancelled = 1 THEN 'cancelled'
                         ELSE 'completed' END AS status,
                    r.round,
                    CASE WHEN r.declined = 1 THEN COALESCE(r.date_confirmed, r.last_modified)
                         WHEN r.cancelled = 1 THEN r.last_modified
                         ELSE r.date_completed END AS event_date
                FROM review_assignments r
                WHERE r.submission_id = ?
                    AND (r.declined = 1 OR r.cancelled = 1 OR r.date_completed IS NOT NULL)
                UNION ALL
                SELECT d.reviewer_id, 'removed' AS status, d.round, d.date_removed AS event_date
                FROM " . self::REMOVED_TABLE . " d
                WHERE d.submission_id = ?
                    AND NOT EXISTS (SELECT 1 FROM review_assignments r2 WHERE r2.review_id = d.review_id)
                ORDER BY event_date DESC";
        return $this->guard(function () use ($sql, $submissionId) {
            return Capsule::select($sql, [(int) $submissionId, (int) $submissionId]);
        });
    }

    /**
     * Run a query; if it fails because a plugin table is missing, clear the
     * schema stamp (so the next request runs the self-heal, guide D-20) and
     * rethrow as a readable error. Nothing checks hasTable() per request.
     * @param $query callable
     * @return mixed
     * @throws ReviewerFollowUpSchemaException
     */
    protected function guard($query)
    {
        try {
            return $query();
        } catch (Throwable $e) {
            if (!self::isMissingTable($e)) {
                throw $e;
            }
            ReviewerFollowUpPlugin::invalidateSchemaStamp();
            error_log('[reviewerFollowUp] missing table, schema stamp cleared: ' . $e->getMessage());
            throw new ReviewerFollowUpSchemaException(__('plugins.generic.reviewerFollowUp.error.schemaMissing'), 0, $e);
        }
    }

    /**
     * @param $e Throwable
     * @return boolean
     */
    public static function isMissingTable($e)
    {
        for (; $e; $e = $e->getPrevious()) {
            if (in_array((string) $e->getCode(), self::MISSING_TABLE_STATES, true)) {
                return true;
            }
        }
        return false;
    }
}
