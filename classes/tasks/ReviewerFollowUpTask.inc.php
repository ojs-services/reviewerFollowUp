<?php

/**
 * @file classes/tasks/ReviewerFollowUpTask.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpTask
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Scheduled task (acron, or tools/runScheduledTasks.php with the
 *        plugin's scheduledTasks.xml). Runs the automatic rules once.
 */

import('lib.pkp.classes.scheduledTask.ScheduledTask');

class ReviewerFollowUpTask extends ScheduledTask
{
    /**
     * @copydoc ScheduledTask::getName()
     */
    public function getName()
    {
        return __('plugins.generic.reviewerFollowUp.task.name');
    }

    /**
     * @copydoc ScheduledTask::executeActions()
     */
    protected function executeActions()
    {
        $plugin = PluginRegistry::getPlugin('generic', 'reviewerfollowupplugin');
        if (!$plugin) {
            PluginRegistry::loadCategory('generic');
            $plugin = PluginRegistry::getPlugin('generic', 'reviewerfollowupplugin');
        }
        if (!$plugin) {
            $this->addExecutionLogEntry('Reviewer Invitation & Review Follow-Up plugin is not loaded.', SCHEDULED_TASK_MESSAGE_TYPE_WARNING);
            return true;
        }
        $source = defined('SESSION_DISABLE_INIT') && php_sapi_name() === 'cli' ? 'cron' : 'acron';
        $results = $plugin->getRunner()->run($source);
        if ($results === null) {
            $this->addExecutionLogEntry('Another run holds the lock; skipped.', SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
            return true;
        }
        foreach ($results as $contextId => $counts) {
            $this->addExecutionLogEntry('Context ' . $contextId . ': ' . json_encode($counts), SCHEDULED_TASK_MESSAGE_TYPE_NOTICE);
        }
        return true;
    }
}
