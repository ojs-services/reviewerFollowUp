<?php

/**
 * @file classes/ReviewerFollowUpRunner.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpRunner
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief One automatic run over every journal that has the plugin and
 *        automatic reminders enabled. Acron and the traffic fallback share
 *        one site-level lock (runLockUntil) taken with a conditional SQL
 *        UPDATE, never through the cached settings DAO (guide 9.2, D-16).
 *        A crashed run's lock expires after LOCK_MINUTES.
 */

class ReviewerFollowUpRunner
{
    const LOCK_MINUTES = 15;
    const TRAFFIC_INTERVAL_MINUTES = 60;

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
     * @param $source string acron, traffic or cron
     * @param $sendLimit int|null Extra cap on sends per journal for this run
     *   (traffic runs without fastcgi_finish_request); null = maxPerRun only
     * @return array|null Counts per journal, or null when another run holds the lock
     *   or (traffic) the last run is too recent.
     */
    public function run($source, $sendLimit = null)
    {
        if ($source === 'traffic' && !$this->isTrafficRunDue()) {
            return null;
        }
        if (!$this->acquireLock()) {
            return null;
        }
        $results = [];
        try {
            $contextDao = Application::getContextDAO();
            $contexts = $contextDao->getAll(true);
            while ($context = $contexts->next()) {
                $contextId = $context->getId();
                if (!$this->plugin->getSetting($contextId, 'enabled') || !$this->plugin->getFollowUpSetting($contextId, 'autoEnabled')) {
                    continue;
                }
                $counts = $this->runContext($context, $source, $sendLimit);
                $results[$contextId] = $counts;
                $this->plugin->updateSetting($contextId, 'lastRunAt', Core::getCurrentDate(), 'string');
                $this->plugin->updateSetting($contextId, 'lastRunSource', $source, 'string');
                $this->plugin->updateSetting($contextId, 'lastRunCounts', $counts, 'object');
            }
        } finally {
            $this->writeSiteSetting('lastRunAt', Core::getCurrentDate());
            $this->writeSiteSetting('lastRunSource', $source);
            $this->releaseLock();
        }
        return $results;
    }

    /**
     * @param $context Context
     * @param $source string
     * @param $sendLimit int|null See run()
     * @return array ['sent' => n, 'failed' => n, 'skipped' => n, 'deferred' => n]
     */
    public function runContext($context, $source, $sendLimit = null)
    {
        $this->plugin->import('classes.ReviewerFollowUpRuleEngine');
        $this->plugin->import('classes.ReviewerFollowUpReminderService');
        $engine = new ReviewerFollowUpRuleEngine($this->plugin);
        $service = new ReviewerFollowUpReminderService($this->plugin);
        $logDao = DAORegistry::getDAO('ReviewerFollowUpLogDAO'); /* @var $logDao ReviewerFollowUpLogDAO */
        $reviewAssignmentDao = DAORegistry::getDAO('ReviewAssignmentDAO'); /* @var $reviewAssignmentDao ReviewAssignmentDAO */

        $contextId = $context->getId();
        $maxPerRun = max(1, (int) $this->plugin->getFollowUpSetting($contextId, 'maxPerRun'));
        if ($sendLimit !== null) {
            $maxPerRun = min($maxPerRun, max(1, (int) $sendLimit));
        }
        $testEmail = $this->plugin->getFollowUpSetting($contextId, 'testMode')
            ? (string) $this->plugin->getFollowUpSetting($contextId, 'testEmail')
            : '';

        $counts = ['sent' => 0, 'failed' => 0, 'skipped' => 0, 'deferred' => 0];
        $attempts = 0;
        foreach ($engine->plan($context) as $entry) {
            if ($entry['action'] === 'cooldown') {
                $counts['deferred']++;
                continue;
            }
            if ($entry['action'] === 'send' && $attempts >= $maxPerRun) {
                // Left for the next run.
                $counts['deferred']++;
                continue;
            }
            if ($testEmail !== '' && $entry['action'] !== 'send') {
                // Test mode consumes no real state: superseded/expired rules
                // are neither claimed nor logged.
                $counts['skipped']++;
                continue;
            }
            // Test mode never claims (guide I-5 is about real reminders);
            // repeats within the day are prevented by the test_mode log rows.
            $sentId = $testEmail !== '' ? 0 : $logDao->claim($entry['reviewId'], $entry['ruleKey']);
            if ($sentId === null) {
                continue; // Another run handled it first.
            }
            $reviewAssignment = $reviewAssignmentDao->getById($entry['reviewId']);
            $submission = Services::get('submission')->get($entry['submissionId']);
            if ($entry['action'] !== 'send') {
                $logId = $logDao->insertLog([
                    'context_id' => $contextId,
                    'submission_id' => $entry['submissionId'],
                    'review_id' => $entry['reviewId'],
                    'reviewer_id' => $entry['reviewerId'],
                    'rule_key' => $entry['ruleKey'],
                    'template_key' => $entry['templateKey'],
                    'trigger_source' => $source,
                    'status' => 'skipped',
                    'reason' => $entry['action'] === 'expired' ? 'window_expired' : 'superseded',
                ]);
                $logDao->attachLog($sentId, $logId);
                $counts['skipped']++;
                continue;
            }
            $attempts++;
            try {
                $result = $service->send($context, $submission, $reviewAssignment, $entry['templateKey'], $entry['ruleKey'], $source, [
                    'testEmail' => $testEmail,
                ]);
            } catch (ReviewerFollowUpSchemaException $e) {
                throw $e;
            } catch (Throwable $e) {
                // One broken candidate must not stop the run; it stays claimed
                // and is logged as failed (no automatic retry).
                error_log('[reviewerFollowUp] send failed for review ' . $entry['reviewId'] . ': ' . $e->getMessage());
                $result = ['status' => 'failed', 'logId' => $logDao->insertLog([
                    'context_id' => $contextId,
                    'submission_id' => $entry['submissionId'],
                    'review_id' => $entry['reviewId'],
                    'reviewer_id' => $entry['reviewerId'],
                    'rule_key' => $entry['ruleKey'],
                    'template_key' => $entry['templateKey'],
                    'trigger_source' => $source,
                    'status' => 'failed',
                    'reason' => substr('exception: ' . $e->getMessage(), 0, 255),
                ])];
            }
            if ($sentId) {
                $logDao->attachLog($sentId, $result['logId']);
            }
            $counts[$result['status']]++;
        }
        return $counts;
    }

    /**
     * Traffic runs at most once per TRAFFIC_INTERVAL_MINUTES.
     * @return boolean
     */
    public function isTrafficRunDue()
    {
        $lastRunAt = $this->plugin->readSiteSetting('lastRunAt');
        return !$lastRunAt || strtotime($lastRunAt) < time() - self::TRAFFIC_INTERVAL_MINUTES * 60;
    }

    /**
     * Take the site-level lock. Only the request whose UPDATE changes the
     * row owns the run; an expired lock (crashed run) is taken over.
     * @return boolean
     */
    public function acquireLock()
    {
        if ($this->plugin->readSiteSetting('runLockUntil') === null) {
            // First run ever: create the row, then compete for it like everyone else.
            $this->writeSiteSetting('runLockUntil', '1970-01-01 00:00:00');
        }
        $now = Core::getCurrentDate();
        $until = Core::getCurrentDate(time() + self::LOCK_MINUTES * 60);
        $affected = Illuminate\Database\Capsule\Manager::update(
            'UPDATE plugin_settings SET setting_value = ?
                WHERE plugin_name = ? AND context_id = ? AND setting_name = ? AND setting_value < ?',
            [$until, $this->plugin->getSettingsName(), CONTEXT_SITE, 'runLockUntil', $now]
        );
        return $affected === 1;
    }

    /**
     * Release the lock by moving it just into the past, so a run starting
     * within the same second can take it (the UPDATE compares with "<").
     */
    public function releaseLock()
    {
        $this->writeSiteSetting('runLockUntil', Core::getCurrentDate(time() - 1));
    }

    /**
     * Write a site-level value directly, bypassing the settings cache, and
     * create the row if needed.
     * @param $name string
     * @param $value string
     */
    protected function writeSiteSetting($name, $value)
    {
        $db = Illuminate\Database\Capsule\Manager::connection();
        $key = [$this->plugin->getSettingsName(), CONTEXT_SITE, $name];
        $updated = $db->update(
            'UPDATE plugin_settings SET setting_value = ?, setting_type = ? WHERE plugin_name = ? AND context_id = ? AND setting_name = ?',
            array_merge([$value, 'string'], $key)
        );
        if ($updated === 0 && $this->plugin->readSiteSetting($name) === null) {
            try {
                $db->insert(
                    'INSERT INTO plugin_settings (plugin_name, context_id, setting_name, setting_value, setting_type) VALUES (?, ?, ?, ?, ?)',
                    array_merge($key, [$value, 'string'])
                );
            } catch (Illuminate\Database\QueryException $e) {
                // A concurrent request created it; nothing to do.
            }
        }
    }
}
