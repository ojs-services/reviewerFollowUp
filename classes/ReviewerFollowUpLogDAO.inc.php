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
 * @brief Append-only access to reviewer_followup_log (guide I-6: no UPDATE,
 *        no DELETE). Sprint 1 ships the insert path and the "table is
 *        missing" handling (D-20); readers are added with the features
 *        that need them.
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
