<?php

/**
 * @file classes/migration/ReviewerFollowUpMigration.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpMigration
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Plugin tables. Fully idempotent: OJS 3.3 re-runs up() on every
 *        Installer run (any plugin install/upgrade loads all plugins) and
 *        the plugin's self-heal calls it too. Every table and column is
 *        guarded, so later versions only append column definitions here;
 *        existing columns are never renamed (guide I-11). Columns added
 *        after 1.0.0.0 must be nullable or have a default, because they
 *        are added to tables that may already hold rows.
 *
 * down() is a deliberate no-op: the log is append-only and survives
 * uninstall (guide I-6).
 */

use Illuminate\Database\Capsule\Manager as Capsule;
use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;

class ReviewerFollowUpMigration extends Migration
{
    /**
     * Append-only send log. One row per attempt: sent, failed or skipped.
     * @return array column name => callable(Blueprint)
     */
    protected function getLogColumns()
    {
        return [
            'log_id' => function (Blueprint $table) { $table->bigIncrements('log_id'); },
            'context_id' => function (Blueprint $table) { $table->bigInteger('context_id'); },
            'submission_id' => function (Blueprint $table) { $table->bigInteger('submission_id'); },
            'review_id' => function (Blueprint $table) { $table->bigInteger('review_id'); },
            'reviewer_id' => function (Blueprint $table) { $table->bigInteger('reviewer_id'); },
            'rule_key' => function (Blueprint $table) { $table->string('rule_key', 32); },
            'template_key' => function (Blueprint $table) { $table->string('template_key', 64)->nullable(); },
            'locale' => function (Blueprint $table) { $table->string('locale', 14)->nullable(); },
            'recipient_email' => function (Blueprint $table) { $table->string('recipient_email', 255)->nullable(); },
            'sent_by' => function (Blueprint $table) { $table->bigInteger('sent_by')->nullable(); },
            'trigger_source' => function (Blueprint $table) { $table->string('trigger_source', 16); },
            'status' => function (Blueprint $table) { $table->string('status', 16); },
            'reason' => function (Blueprint $table) { $table->string('reason', 255)->nullable(); },
            'date_created' => function (Blueprint $table) { $table->dateTime('date_created'); },
        ];
    }

    /**
     * Claim ledger for automatic rules: one row per (review_id, rule_key)
     * that has been sent, enforced by a unique key (guide I-5). Manual
     * sends are never written here.
     * @return array column name => callable(Blueprint)
     */
    protected function getSentColumns()
    {
        return [
            'sent_id' => function (Blueprint $table) { $table->bigIncrements('sent_id'); },
            'review_id' => function (Blueprint $table) { $table->bigInteger('review_id'); },
            'rule_key' => function (Blueprint $table) { $table->string('rule_key', 32); },
            'log_id' => function (Blueprint $table) { $table->bigInteger('log_id')->nullable(); },
            'date_created' => function (Blueprint $table) { $table->dateTime('date_created'); },
        ];
    }

    /**
     * Reviewers removed before they answered (1.0.1.1). OJS deletes such a
     * review assignment, so this is the only trace left of the invitation.
     * Ids only: no names or email addresses. Written from the
     * EditorAction::clearReview hook; a row counts only while its review_id
     * is gone from review_assignments (the core removal may still stop
     * after the hook).
     * @return array column name => callable(Blueprint)
     */
    protected function getRemovedColumns()
    {
        return [
            'removed_id' => function (Blueprint $table) { $table->bigIncrements('removed_id'); },
            'context_id' => function (Blueprint $table) { $table->bigInteger('context_id'); },
            'submission_id' => function (Blueprint $table) { $table->bigInteger('submission_id'); },
            'review_id' => function (Blueprint $table) { $table->bigInteger('review_id'); },
            'reviewer_id' => function (Blueprint $table) { $table->bigInteger('reviewer_id'); },
            'review_round_id' => function (Blueprint $table) { $table->bigInteger('review_round_id')->nullable(); },
            'round' => function (Blueprint $table) { $table->smallInteger('round')->nullable(); },
            'stage_id' => function (Blueprint $table) { $table->bigInteger('stage_id')->nullable(); },
            'date_notified' => function (Blueprint $table) { $table->dateTime('date_notified')->nullable(); },
            'date_removed' => function (Blueprint $table) { $table->dateTime('date_removed'); },
            'removed_by' => function (Blueprint $table) { $table->bigInteger('removed_by')->nullable(); },
        ];
    }

    /**
     * Run the migration.
     */
    public function up()
    {
        $this->createOrComplete('reviewer_followup_log', $this->getLogColumns(), function (Blueprint $table) {
            $table->index(['context_id'], 'rfu_log_context_id');
            $table->index(['submission_id'], 'rfu_log_submission_id');
            $table->index(['review_id'], 'rfu_log_review_id');
        });

        $this->createOrComplete('reviewer_followup_sent', $this->getSentColumns(), function (Blueprint $table) {
            $table->unique(['review_id', 'rule_key'], 'rfu_sent_review_rule');
        });

        $this->createOrComplete('reviewer_followup_removed', $this->getRemovedColumns(), function (Blueprint $table) {
            $table->index(['submission_id'], 'rfu_removed_submission_id');
            $table->index(['reviewer_id'], 'rfu_removed_reviewer_id');
        });
    }

    /**
     * Reverse the migration. Intentionally keeps the data (guide I-6).
     */
    public function down()
    {
    }

    /**
     * Create the table with all columns and indexes, or add the columns an
     * older version of the table is missing.
     * @param $tableName string
     * @param $columns array column name => callable(Blueprint)
     * @param $indexes callable(Blueprint) Applied on create only.
     */
    protected function createOrComplete($tableName, $columns, $indexes)
    {
        $schema = Capsule::schema();
        if (!$schema->hasTable($tableName)) {
            $schema->create($tableName, function (Blueprint $table) use ($columns, $indexes) {
                if (Capsule::connection()->getDriverName() === 'mysql') {
                    $table->engine = 'InnoDB';
                }
                foreach ($columns as $addColumn) {
                    $addColumn($table);
                }
                $indexes($table);
            });
            return;
        }

        foreach ($columns as $columnName => $addColumn) {
            if ($schema->hasColumn($tableName, $columnName)) {
                continue;
            }
            $schema->table($tableName, function (Blueprint $table) use ($addColumn) {
                $addColumn($table);
            });
        }
    }
}
