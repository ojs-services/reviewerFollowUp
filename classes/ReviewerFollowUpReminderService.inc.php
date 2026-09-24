<?php

/**
 * @file classes/ReviewerFollowUpReminderService.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpReminderService
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Builds and sends one reminder, for the manual modal and for the
 *        automatic rules alike. Mirrors the email preparation of core
 *        ReviewReminder (access key, review URL, signature, sender) but
 *        checks the send result, skips disabled reviewers, logs every
 *        attempt and never writes to review_assignments (guide D-5).
 */

import('lib.pkp.classes.mail.SubmissionMailTemplate');
import('lib.pkp.classes.log.SubmissionEmailLogEntry');
import('classes.submission.Submission'); // STATUS_QUEUED outside web requests

class ReviewerFollowUpReminderService
{
    /** Log reason of sends made in test mode; excluded from cooldown and "last reminder". */
    const REASON_TEST_MODE = 'test_mode';

    /** Fallback locale when the journal's primary locale has no template data (D-4). */
    const FALLBACK_LOCALE = 'en_US';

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
     * Template for a manual reminder, by reviewer state (guide 3.1).
     * @param $reviewAssignment ReviewAssignment
     * @return string
     */
    public static function getDefaultTemplateKey($reviewAssignment)
    {
        return $reviewAssignment->getDateConfirmed() ? 'REVIEWER_FOLLOWUP_REVIEW' : 'REVIEWER_FOLLOWUP_INVITE';
    }

    /**
     * Assignment is still waiting on the reviewer and belongs to the current
     * review round of a queued submission in the review stage (guide 9.4).
     * @param $reviewAssignment ReviewAssignment
     * @param $submission Submission
     * @return boolean
     */
    public static function isActive($reviewAssignment, $submission)
    {
        if ($reviewAssignment->getDeclined() || $reviewAssignment->getCancelled() || $reviewAssignment->getDateCompleted()) {
            return false;
        }
        if ((int) $submission->getStatus() !== STATUS_QUEUED
            || (int) $submission->getStageId() !== WORKFLOW_STAGE_ID_EXTERNAL_REVIEW
            || (int) $reviewAssignment->getStageId() !== WORKFLOW_STAGE_ID_EXTERNAL_REVIEW) {
            return false;
        }
        $reviewRoundDao = DAORegistry::getDAO('ReviewRoundDAO'); /* @var $reviewRoundDao ReviewRoundDAO */
        $lastRound = $reviewRoundDao->getLastReviewRoundBySubmissionId($submission->getId(), WORKFLOW_STAGE_ID_EXTERNAL_REVIEW);
        return $lastRound && (int) $lastRound->getId() === (int) $reviewAssignment->getReviewRoundId();
    }

    /**
     * First locale in which the template has a body: the preferred locale
     * (manual sends: the editor's interface language, as in core's own
     * email forms), then the journal's primary locale (automatic sends, as
     * core's cron task), then en_US. MailTemplate itself has no fallback
     * and would send an empty body.
     * @param $context Context
     * @param $templateKey string
     * @param $preferredLocale string|null
     * @return string|null
     */
    public function resolveLocale($context, $templateKey, $preferredLocale = null)
    {
        $template = Services::get('emailTemplate')->getByKey($context->getId(), $templateKey);
        if (!$template) {
            return null;
        }
        $candidates = array_filter([$preferredLocale, $context->getPrimaryLocale(), self::FALLBACK_LOCALE]);
        foreach (array_unique($candidates) as $locale) {
            if (trim((string) $template->getData('body', $locale)) !== '') {
                return $locale;
            }
        }
        return null;
    }

    /**
     * Prepare a reminder: subject and body in the resolved locale with all
     * variables filled in.
     * @param $context Context
     * @param $submission Submission
     * @param $reviewAssignment ReviewAssignment
     * @param $templateKey string
     * @param $withAccessKey boolean False in test mode: no access key is created
     * @param $preferredLocale string|null See resolveLocale()
     * @return array|null ['subject', 'body', 'locale', 'params'] or null without template data
     */
    public function prepare($context, $submission, $reviewAssignment, $templateKey, $withAccessKey = true, $preferredLocale = null)
    {
        $locale = $this->resolveLocale($context, $templateKey, $preferredLocale);
        if ($locale === null) {
            return null;
        }
        $mail = new SubmissionMailTemplate($submission, $templateKey, $locale, $context, false);
        $params = $this->buildParams($context, $submission, $reviewAssignment, $withAccessKey);
        $mail->setSubject($mail->getSubject());
        $mail->setBody($mail->getBody());
        $mail->assignParams($params);
        $mail->replaceParams();
        return [
            'subject' => $mail->getSubject(),
            'body' => $mail->getBody(),
            'locale' => $locale,
            'params' => $params,
        ];
    }

    /**
     * Send one reminder and log the attempt.
     * @param $context Context
     * @param $submission Submission
     * @param $reviewAssignment ReviewAssignment
     * @param $templateKey string
     * @param $ruleKey string manual, invite_1, ...
     * @param $triggerSource string manual, acron, traffic, cron
     * @param $options array subject/body (manual edits), sentBy (user id), testEmail,
     *   locale (preferred template locale; manual sends pass the interface language)
     * @return array ['status' => sent|failed|skipped, 'reason' => ?string, 'logId' => int]
     * @throws ReviewerFollowUpSchemaException
     */
    public function send($context, $submission, $reviewAssignment, $templateKey, $ruleKey, $triggerSource, $options = [])
    {
        $userDao = DAORegistry::getDAO('UserDAO'); /* @var $userDao UserDAO */
        $reviewer = $userDao->getById($reviewAssignment->getReviewerId());
        $log = [
            'context_id' => $context->getId(),
            'submission_id' => $submission->getId(),
            'review_id' => $reviewAssignment->getId(),
            'reviewer_id' => $reviewAssignment->getReviewerId(),
            'rule_key' => $ruleKey,
            'template_key' => $templateKey,
            'sent_by' => isset($options['sentBy']) ? (int) $options['sentBy'] : null,
            'trigger_source' => $triggerSource,
        ];

        $skip = null;
        if (!$reviewer) {
            $skip = 'reviewer_missing';
        } elseif ($reviewer->getDisabled()) {
            $skip = 'reviewer_disabled';
        } elseif (!filter_var($reviewer->getEmail(), FILTER_VALIDATE_EMAIL)) {
            $skip = 'invalid_email';
        }
        $testMode = !empty($options['testEmail']);
        // A test address must never receive a working one-click key for a real reviewer.
        $preferredLocale = isset($options['locale']) ? $options['locale'] : null;
        $prepared = $skip ? null : $this->prepare($context, $submission, $reviewAssignment, $templateKey, !$testMode, $preferredLocale);
        if (!$skip && !$prepared) {
            $skip = 'no_template_data';
        }
        if ($skip) {
            return $this->finish($log, 'skipped', $skip);
        }

        $mail = new SubmissionMailTemplate($submission, $templateKey, $prepared['locale'], $context, false);
        if (!$mail->isEnabled()) {
            return $this->finish($log + ['locale' => $prepared['locale']], 'skipped', 'template_disabled');
        }

        $subject = isset($options['subject']) ? (string) $options['subject'] : $prepared['subject'];
        $body = isset($options['body']) ? (string) $options['body'] : $prepared['body'];
        $recipient = $reviewer->getEmail();
        $recipientName = $reviewer->getFullName();
        if ($testMode) {
            $subject = '[TEST → ' . $recipient . '] ' . $subject;
            $recipient = $options['testEmail'];
            $recipientName = '';
        }

        // Unlike core ReviewReminder, no setReplyTo(null): in 3.3 that stores a
        // reply-to entry with a null address (PHP 8 deprecations in PHPMailer).
        $mail->setFrom($context->getData('contactEmail'), $context->getData('contactName'));
        $mail->addRecipient($recipient, $recipientName);
        $mail->setSubject($subject);
        $mail->setBody(PKPString::stripUnsafeHtml($body));
        // One call: MailTemplate::assignParams() replaces, it does not merge.
        $mail->assignParams($prepared['params']);
        $mail->setEventType(SUBMISSION_EMAIL_REVIEW_REMIND);

        $log['locale'] = $prepared['locale'];
        $log['recipient_email'] = $recipient;
        // Pass the request only for manual sends (sender = current user in
        // the email log). Automatic sends go without it, like core's cron
        // task: SubmissionMailTemplate::log() calls $request->getUser(),
        // which would start a session on the command line.
        $sent = $mail->send($triggerSource === 'manual' ? Application::get()->getRequest() : null);
        // "sent" means the OJS mail layer accepted the message, nothing more (guide I-10).
        // Test-mode rows are marked so they never count as real reminders.
        if ($sent) {
            return $this->finish($log, 'sent', $testMode ? self::REASON_TEST_MODE : null);
        }
        return $this->finish($log, 'failed', 'mail_layer_rejected');
    }

    /**
     * @return array
     */
    protected function finish($log, $status, $reason)
    {
        $log['status'] = $status;
        $log['reason'] = $reason;
        $logId = DAORegistry::getDAO('ReviewerFollowUpLogDAO')->insertLog($log);
        return ['status' => $status, 'reason' => $reason, 'logId' => $logId];
    }

    /**
     * Template variables. Same sources as core ReviewReminder, plus
     * {$daysRemaining}.
     * @param $withAccessKey boolean Create a one-click access key when the journal uses them
     * @return array
     */
    protected function buildParams($context, $submission, $reviewAssignment, $withAccessKey = true)
    {
        $application = Application::get();
        $request = $application->getRequest();
        $dispatcher = $application->getDispatcher();
        $reviewer = DAORegistry::getDAO('UserDAO')->getById($reviewAssignment->getReviewerId());

        $reviewUrlArgs = ['submissionId' => $reviewAssignment->getSubmissionId()];
        if ($withAccessKey && $context->getData('reviewerAccessKeysEnabled')) {
            import('lib.pkp.classes.security.AccessKeyManager');
            $accessKeyManager = new AccessKeyManager();
            // Key lifetime is the typical review period plus four weeks, as in core.
            $keyLifetime = ((int) $context->getData('numWeeksPerReview') + 4) * 7;
            $accessKey = $accessKeyManager->createKey($context->getId(), $reviewer->getId(), $reviewAssignment->getId(), $keyLifetime);
            $reviewUrlArgs = array_merge($reviewUrlArgs, ['reviewId' => $reviewAssignment->getId(), 'key' => $accessKey]);
        }

        $deadline = $reviewAssignment->getDateConfirmed() ? $reviewAssignment->getDateDue() : $reviewAssignment->getDateResponseDue();

        AppLocale::requireComponents(LOCALE_COMPONENT_PKP_REVIEWER, LOCALE_COMPONENT_PKP_COMMON);
        return [
            'reviewerName' => htmlspecialchars($reviewer->getFullName()),
            'reviewerUserName' => htmlspecialchars($reviewer->getUsername()),
            'reviewDueDate' => $this->formatDate($context, $reviewAssignment->getDateDue()),
            'responseDueDate' => $this->formatDate($context, $reviewAssignment->getDateResponseDue()),
            'daysRemaining' => self::daysUntil($deadline),
            'editorialContactSignature' => htmlspecialchars($context->getData('contactName') . "\n" . $context->getLocalizedName()),
            'passwordResetUrl' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'login', 'resetPassword', $reviewer->getUsername(), ['confirm' => Validation::generatePasswordResetHash($reviewer->getId())]),
            'submissionReviewUrl' => $dispatcher->url($request, ROUTE_PAGE, $context->getPath(), 'reviewer', 'submission', null, $reviewUrlArgs),
            'messageToReviewer' => __('reviewer.step1.requestBoilerplate'),
            'abstractTermIfEnabled' => htmlspecialchars($submission->getLocalizedAbstract() == '' ? '' : __('common.abstract')),
        ];
    }

    /**
     * Whole calendar days from today until a date, never negative (Q-14).
     * @param $date string|null
     * @return int
     */
    public static function daysUntil($date)
    {
        if (!$date) {
            return 0;
        }
        $today = new DateTime(date('Y-m-d'));
        $target = new DateTime(substr($date, 0, 10));
        return max(0, (int) $today->diff($target)->format('%r%a'));
    }

    /**
     * @return string
     */
    protected function formatDate($context, $date)
    {
        $time = $date ? strtotime($date) : false;
        if ($time === false) {
            return '_____';
        }
        $format = $context->getLocalizedDateFormatShort();
        if (function_exists('PHP81_BC\strftime')) {
            return \PHP81_BC\strftime($format, $time);
        }
        return date('Y-m-d', $time);
    }
}
