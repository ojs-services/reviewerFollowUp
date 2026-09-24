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
 *        no DELETE) and to the reviewer_followup_sent claim ledger. Every
 *        query goes through guard(): a missing table clears the schema
 *        stamp and surfaces a readable error (D-20).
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
                ->where(self::realSendCondition())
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
                ->where(self::realSendCondition())
                ->selectRaw('review_id, MAX(date_created) AS last_sent')
                ->groupBy('review_id')
                ->pluck('last_sent', 'review_id')
                ->all();
        });
    }

    /**
     * Rules already sent in test mode today, so a test run does not repeat
     * them on every run of the same day. Test sends are never claimed.
     * @param $reviewIds array
     * @return array review_id => [rule_key => true]
     */
    public function getTestSendsToday($reviewIds)
    {
        if (empty($reviewIds)) {
            return [];
        }
        return $this->guard(function () use ($reviewIds) {
            $sent = [];
            $rows = Capsule::table(self::TABLE)
                ->whereIn('review_id', array_map('intval', $reviewIds))
                ->where('status', 'sent')
                ->where('reason', 'test_mode')
                ->where('date_created', '>=', date('Y-m-d') . ' 00:00:00')
                ->get(['review_id', 'rule_key']);
            foreach ($rows as $row) {
                $sent[(int) $row->review_id][$row->rule_key] = true;
            }
            return $sent;
        });
    }

    /**
     * Sends that reached a real reviewer (not test mode).
     * @return Closure
     */
    protected static function realSendCondition()
    {
        return function ($query) {
            $query->whereNull('reason')->orWhere('reason', '<>', 'test_mode');
        };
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
