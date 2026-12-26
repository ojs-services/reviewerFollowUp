<?php

/**
 * @file ReviewerFollowUpPlugin.inc.php
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * @class ReviewerFollowUpPlugin
 * @ingroup plugins_generic_reviewerFollowUp
 *
 * @brief Reviewer Invitation & Review Follow-Up: manual and rule-based reminders for reviewers
 *        who have not responded to, or not completed, a review request.
 *
 *   - install path: Laravel migration + email templates via Installer::postInstall
 *   - self-heal in register()/setEnabled() for file-copy installs and
 *     upgrades without the installer (guarded by the schemaStamp setting,
 *     which the DAOs clear when a table turns out to be missing)
 *   - "Send Reminder" row action on the editorial reviewer grid
 *     (reviewergridhandler::initfeatures) and its component handler
 *   - automatic rules run by acron once a day and, as a fallback, by
 *     backend page traffic at most once an hour (shared site-level lock)
 *   - per-journal settings form with status, preview and recent sends
 */

import('lib.pkp.classes.plugins.GenericPlugin');

class ReviewerFollowUpPlugin extends GenericPlugin
{
    /** Email template keys owned by this plugin (permanent identifiers). */
    const EMAIL_TEMPLATE_KEYS = [
        'REVIEWER_FOLLOWUP_INVITE',
        'REVIEWER_FOLLOWUP_REVIEW',
        'REVIEWER_FOLLOWUP_DUE_SOON',
        'REVIEWER_FOLLOWUP_RESPONSE_DUE',
    ];

    /** Automatic rule keys (permanent identifiers) mapped to their day setting. */
    const AUTO_RULES = [
        'invite_1' => 'inviteDays1',
        'invite_2' => 'inviteDays2',
        'accept_1' => 'acceptDays1',
        'accept_2' => 'acceptDays2',
        'due_before' => 'dueBeforeDays',
        'response_due_before' => 'responseDueBeforeDays',
    ];

    /** Send cap of a traffic run that cannot finish the response first. */
    const TRAFFIC_SEND_LIMIT = 5;

    /** Component path of the manual reminder handler. */
    const HANDLER_COMPONENT = 'plugins.generic.reviewerFollowUp.controllers.ReviewerFollowUpHandler';

    /** Site-wide (context 0) setting holding the version the schema/templates were verified for. */
    const SETTING_SCHEMA_STAMP = 'schemaStamp';

    /** @var string|null Release read from version.xml, cached per request. */
    private static $_packageVersion = null;

    /**
     * English fallback for this plugin's own texts (OJS 3.3 shows ##key##
     * for a missing key): the English file goes FIRST. OJS searches the
     * registered files from the last one back, so the language's own file
     * wins and anything it lacks comes from English.
     * @copydoc Plugin::getLocaleFilename()
     */
    public function getLocaleFilename($locale)
    {
        $files = (array) parent::getLocaleFilename($locale);
        $english = $this->getPluginPath() . '/locale/en_US/locale.po';
        if ($locale !== 'en_US' && file_exists($english)) {
            array_unshift($files, $english);
        }
        return $files;
    }

    /**
     * @copydoc Plugin::register()
     */
    public function register($category, $path, $mainContextId = null)
    {
        $success = parent::register($category, $path, $mainContextId);
        if (!$success) {
            return false;
        }

        // Registered regardless of the enabled state (usageStats pattern):
        // acron rebuilds its crontab from a site-level request, where this
        // plugin may look disabled. The callback itself decides.
        HookRegistry::register('AcronPlugin::parseCronTab', [$this, 'callbackParseCronTab']);

        $this->import('classes.ReviewerFollowUpLogDAO');
        DAORegistry::registerDAO('ReviewerFollowUpLogDAO', new ReviewerFollowUpLogDAO());

        // Account merges are site-wide and may run where this plugin looks
        // disabled; the removed-reviewer trace must follow the account anyway.
        $this->import('classes.ReviewerFollowUpInvitationHistory');
        $history = new ReviewerFollowUpInvitationHistory($this);
        HookRegistry::register('UserAction::mergeUsers', [$history, 'callbackMergeUsers']);

        if ($this->getEnabled($mainContextId)) {
            $this->selfHeal();
            // Editorial reviewer grid only; the author dashboard grid
            // (AuthorReviewerGridHandler) has its own hook name and is left alone.
            HookRegistry::register('reviewergridhandler::initfeatures', [$this, 'callbackInitGridFeatures']);
            HookRegistry::register('LoadComponentHandler', [$this, 'callbackLoadComponentHandler']);
            HookRegistry::register('TemplateManager::setupBackendPage', [$this, 'callbackBackendPage']);
            // "Invited to this submission before" (1.0.1.1).
            HookRegistry::register('EditorAction::clearReview', [$history, 'callbackClearReview']);
            HookRegistry::register('advancedsearchreviewerform::display', [$history, 'callbackReviewerFormDisplay']);
        }

        return true;
    }

    /**
     * @param $hookName string
     * @param $args array [$grid, $request, $args, &$features]
     * @return boolean
     */
    public function callbackInitGridFeatures($hookName, $args)
    {
        $this->import('classes.ReviewerFollowUpGridFeature');
        $features =& $args[3];
        $features[] = new ReviewerFollowUpGridFeature($this);
        return false;
    }

    /**
     * @param $hookName string
     * @param $args array [&$component, &$op]
     * @return boolean
     */
    public function callbackLoadComponentHandler($hookName, $args)
    {
        if ($args[0] !== self::HANDLER_COMPONENT) {
            return false;
        }
        $this->import('controllers.ReviewerFollowUpHandler');
        ReviewerFollowUpHandler::setPlugin($this);
        return true;
    }

    /**
     * Traffic fallback: a logged-in backend page request schedules a run
     * after the response when the last run is more than an hour old. The
     * runner re-checks the interval and takes the shared lock.
     * @param $hookName string
     * @param $args array
     * @return boolean
     */
    public function callbackBackendPage($hookName, $args)
    {
        static $scheduled = false;
        $request = Application::get()->getRequest();
        if ($scheduled || !is_a($request->getRouter(), 'PKPPageRouter') || !$request->getUser()) {
            return false;
        }
        $autoEnabledSomewhere = Illuminate\Database\Capsule\Manager::table('plugin_settings')
            ->where('plugin_name', $this->getSettingsName())
            ->where('setting_name', 'autoEnabled')
            ->where('setting_value', '1')
            ->exists();
        if (!$autoEnabledSomewhere || !$this->getRunner()->isTrafficRunDue()) {
            return false;
        }
        $scheduled = true;
        // Shutdown functions may run with another working directory (Apache);
        // plugin imports are relative to the OJS root, so remember it.
        register_shutdown_function([$this, 'runFromTraffic'], getcwd());
        return false;
    }

    /**
     * Shutdown function for the traffic fallback.
     * @param $workingDir string OJS root at request time
     */
    public function runFromTraffic($workingDir)
    {
        // Without fastcgi_finish_request the browser waits for this run, so
        // keep it short; acron and CLI runs keep the full per-run cap.
        $sendLimit = self::TRAFFIC_SEND_LIMIT;
        if (function_exists('fastcgi_finish_request')) {
            fastcgi_finish_request();
            $sendLimit = null;
        }
        chdir($workingDir);
        try {
            $this->getRunner()->run('traffic', $sendLimit);
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] traffic run failed: ' . $e->getMessage());
        }
    }

    /**
     * @return ReviewerFollowUpRunner
     */
    public function getRunner()
    {
        $this->import('classes.ReviewerFollowUpRunner');
        return new ReviewerFollowUpRunner($this);
    }

    /**
     * Name under which plugin_settings rows are stored.
     * @return string
     */
    public function getSettingsName()
    {
        return strtolower_codesafe($this->getName());
    }

    /**
     * Read a site-level (context 0) setting straight from the database,
     * bypassing the plugin settings file cache (stamp, lock, last run).
     * @param $name string
     * @return string|null
     */
    public function readSiteSetting($name)
    {
        $row = Illuminate\Database\Capsule\Manager::table('plugin_settings')
            ->where('plugin_name', $this->getSettingsName())
            ->where('context_id', CONTEXT_SITE)
            ->where('setting_name', $name)
            ->first(['setting_value']);
        return $row ? $row->setting_value : null;
    }

    /**
     * Enabling does not run the OJS installer in 3.3, so heal right away
     * instead of waiting for the next request.
     * @copydoc LazyLoadPlugin::setEnabled()
     */
    public function setEnabled($enabled)
    {
        parent::setEnabled($enabled);
        if ($enabled) {
            $this->selfHeal();
        }
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.generic.reviewerFollowUp.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.generic.reviewerFollowUp.description');
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    public function getInstallMigration()
    {
        $this->import('classes.migration.ReviewerFollowUpMigration');
        return new ReviewerFollowUpMigration();
    }

    /**
     * @copydoc Plugin::getInstallEmailTemplatesFile()
     */
    public function getInstallEmailTemplatesFile()
    {
        return $this->getPluginPath() . '/emailTemplates.xml';
    }

    /**
     * @copydoc Plugin::getContextSpecificPluginSettingsFile()
     */
    public function getContextSpecificPluginSettingsFile()
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    /**
     * Default per-journal settings. Must match settings.xml.
     * @return array
     */
    public static function getDefaultSettings()
    {
        return [
            'autoEnabled' => false,
            'autoEnabledAt' => null,
            'inviteDays1' => 0,
            'inviteDays2' => 0,
            'acceptDays1' => 0,
            'acceptDays2' => 0,
            'dueBeforeDays' => 0,
            'responseDueBeforeDays' => 0,
            'cooldownHours' => 24,
            'onlyNewAssignments' => true,
            'extendDays' => 7,
        ];
    }

    /**
     * Template of every automatic rule. Fixed: each rule uses the plugin's
     * own template (editable under Settings > Workflow > Emails).
     * @return array rule_key => email template key
     */
    public static function getDefaultRuleTemplates()
    {
        return [
            'invite_1' => 'REVIEWER_FOLLOWUP_INVITE',
            'invite_2' => 'REVIEWER_FOLLOWUP_INVITE',
            'accept_1' => 'REVIEWER_FOLLOWUP_REVIEW',
            'accept_2' => 'REVIEWER_FOLLOWUP_REVIEW',
            'due_before' => 'REVIEWER_FOLLOWUP_DUE_SOON',
            'response_due_before' => 'REVIEWER_FOLLOWUP_RESPONSE_DUE',
        ];
    }

    /**
     * Read a per-journal setting, falling back to the plugin default.
     * @param $contextId int
     * @param $name string
     * @return mixed
     */
    public function getFollowUpSetting($contextId, $name)
    {
        $value = $this->getSetting($contextId, $name);
        if ($value !== null) {
            return $value;
        }
        $defaults = self::getDefaultSettings();
        return array_key_exists($name, $defaults) ? $defaults[$name] : null;
    }

    /**
     * Acron crontab hook: add our task file when the plugin is enabled in
     * any journal. The crontab is rebuilt from requests of any context, so
     * getEnabled() of the current one is not enough.
     * @param $hookName string
     * @param $args array [&$taskFilesPath]
     * @return boolean
     */
    public function callbackParseCronTab($hookName, $args)
    {
        $taskFilesPath =& $args[0];
        $file = $this->getPluginPath() . '/scheduledTasks.xml';
        if (in_array($file, $taskFilesPath)) {
            return false;
        }
        $enabledSomewhere = Illuminate\Database\Capsule\Manager::table('plugin_settings')
            ->where('plugin_name', $this->getSettingsName())
            ->where('setting_name', 'enabled')
            ->where('setting_value', '1')
            ->exists();
        if ($enabledSomewhere || !Config::getVar('general', 'installed')) {
            $taskFilesPath[] = $file;
        }
        return false;
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $actionArgs)
    {
        $actions = parent::getActions($request, $actionArgs);
        if (!$this->getEnabled()) {
            return $actions;
        }
        $router = $request->getRouter();
        import('lib.pkp.classes.linkAction.request.AjaxModal');
        array_unshift($actions, new LinkAction(
            'settings',
            new AjaxModal(
                $router->url($request, null, null, 'manage', null, [
                    'verb' => 'settings',
                    'plugin' => $this->getName(),
                    'category' => 'generic',
                ]),
                $this->getDisplayName()
            ),
            __('manager.plugins.settings'),
            null
        ));
        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request)
    {
        if ($request->getUserVar('verb') !== 'settings') {
            return parent::manage($args, $request);
        }

        $context = $request->getContext();
        if (!$context) {
            return new JSONMessage(false);
        }

        AppLocale::requireComponents(LOCALE_COMPONENT_APP_COMMON, LOCALE_COMPONENT_PKP_MANAGER);
        $this->import('ReviewerFollowUpSettingsForm');
        $form = new ReviewerFollowUpSettingsForm($this, $context->getId());

        if ($request->getUserVar('save')) {
            $form->readInputData();
            if ($form->validate()) {
                $form->execute();
                $notificationManager = new NotificationManager();
                $notificationManager->createTrivialNotification($request->getUser()->getId(), NOTIFICATION_TYPE_SUCCESS, [
                    'contents' => __('common.changesSaved'),
                ]);
                return new JSONMessage(true);
            }
        } else {
            $form->initData();
        }
        return new JSONMessage(true, $form->fetch($request));
    }

    /**
     * Make sure the plugin tables, its email templates, their locale data
     * and the plugin's `versions` row exist. OJS 3.3 only installs these
     * through Installer::postInstall (upload install, or upgrade with
     * upgrade.xml), so file-copy installs and some upgrade paths would
     * otherwise run without them.
     *
     * Cheap when nothing changed: if the site-level schemaStamp (one indexed
     * query, bypassing the settings cache) equals the packaged release,
     * nothing is checked at all. The stamp is only written after every step
     * succeeded, so a failed heal is retried next request.
     *
     * @return boolean True when the schema is (now) in place.
     */
    public function selfHeal()
    {
        if (defined('RUNNING_UPGRADE') || !Config::getVar('general', 'installed')) {
            return false;
        }
        $version = $this->getPackageVersion();
        if ($version === null) {
            return false;
        }
        if ($this->readSchemaStamp() === $version) {
            return true;
        }

        $ok = true;
        try {
            // Idempotent: hasTable/hasColumn guards inside.
            $this->getInstallMigration()->up();
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] migration failed: ' . $e->getMessage());
            $ok = false;
        }

        try {
            $ok = $this->installMissingEmailTemplates() && $ok;
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] email template install failed: ' . $e->getMessage());
            $ok = false;
        }

        try {
            $this->installMissingVersionRow();
        } catch (Throwable $e) {
            error_log('[reviewerFollowUp] version row install failed: ' . $e->getMessage());
            $ok = false;
        }

        if ($ok) {
            $this->updateSetting(CONTEXT_SITE, self::SETTING_SCHEMA_STAMP, $version, 'string');
        }
        return $ok;
    }

    /**
     * Force the next enabled request to run the self-heal (guide D-20).
     * Called by the plugin DAOs when a table turns out to be missing.
     */
    public static function invalidateSchemaStamp()
    {
        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO'); /* @var $pluginSettingsDao PluginSettingsDAO */
        $pluginSettingsDao->deleteSetting(CONTEXT_SITE, strtolower_codesafe(__CLASS__), self::SETTING_SCHEMA_STAMP);
    }

    /**
     * A file-copy install has no row in `versions`, so a later "Upgrade"
     * from the plugin grid would refuse to run (guide D-18). Write it with
     * the same core calls as PluginHelper::installPlugin(); never touch an
     * existing row.
     */
    protected function installMissingVersionRow()
    {
        $versionDao = DAORegistry::getDAO('VersionDAO'); /* @var $versionDao VersionDAO */
        if ($versionDao->getCurrentVersion('plugins.' . $this->getCategory(), basename($this->getPluginPath()), true)) {
            return;
        }
        import('lib.pkp.classes.site.VersionCheck');
        $versionInfo = VersionCheck::parseVersionXML($this->getPluginPath() . '/version.xml');
        $versionDao->insertVersion($versionInfo['version'], true);
    }

    /**
     * Read the stamp straight from the database. getSetting() goes through
     * the plugin settings file cache, which keeps serving the old value
     * after the row changed outside this plugin (manual cleanup, restores).
     * @return string|null
     */
    protected function readSchemaStamp()
    {
        return $this->readSiteSetting(self::SETTING_SCHEMA_STAMP);
    }

    /**
     * Install any of our default email templates that are missing, and
     * (re)write their default locale data for every installed site locale
     * we ship emails.po for. Runs only when the version changed (stamp), so
     * updated default texts reach existing installs; OJS's own installer
     * skips existing keys. Journal customizations are stored separately
     * (email_templates / email_templates_settings) and are never touched.
     * @return boolean True if every template is installed afterwards.
     */
    protected function installMissingEmailTemplates()
    {
        $emailTemplateDao = DAORegistry::getDAO('EmailTemplateDAO'); /* @var $emailTemplateDao EmailTemplateDAO */
        $templatesFile = $this->getInstallEmailTemplatesFile();
        $locales = $this->registerEmailLocaleFiles();

        foreach (self::EMAIL_TEMPLATE_KEYS as $emailKey) {
            if (!$emailTemplateDao->defaultTemplateIsInstalled($emailKey)) {
                // Inserts the default row and the locale data in one go.
                $emailTemplateDao->installEmailTemplates($templatesFile, $locales, false, $emailKey, true);
                continue;
            }
            if (!empty($locales)) {
                // Only locales whose emails.po is registered: this DAO
                // method deletes the default row before it inserts.
                $emailTemplateDao->installEmailTemplateLocaleData($templatesFile, $locales, false, $emailKey);
            }
        }

        foreach (self::EMAIL_TEMPLATE_KEYS as $emailKey) {
            if (!$emailTemplateDao->defaultTemplateIsInstalled($emailKey)) {
                return false;
            }
        }
        return true;
    }

    /**
     * Register this plugin's emails.po for every installed site locale that
     * has one, mirroring Plugin::installEmailTemplates().
     * @return array Locales with registered email data.
     */
    protected function registerEmailLocaleFiles()
    {
        $site = Application::get()->getRequest()->getSite();
        $installedLocales = $site ? $site->getInstalledLocales() : [];
        $locales = [];
        foreach ($installedLocales as $locale) {
            $emailFile = $this->getPluginPath() . '/locale/' . $locale . '/emails.po';
            if (!file_exists($emailFile)) {
                continue;
            }
            AppLocale::registerLocaleFile($locale, $emailFile);
            $locales[] = $locale;
        }
        return $locales;
    }

    /**
     * The release declared in version.xml.
     * @return string|null
     */
    public function getPackageVersion()
    {
        if (self::$_packageVersion === null) {
            $xml = @file_get_contents($this->getPluginPath() . '/version.xml');
            if ($xml !== false && preg_match('#<release>\s*([0-9.]+)\s*</release>#', $xml, $matches)) {
                self::$_packageVersion = $matches[1];
            }
        }
        return self::$_packageVersion;
    }
}
