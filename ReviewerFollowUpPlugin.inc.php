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
 * @brief Reviewer Follow-Up: manual and rule-based reminders for reviewers
 *        who have not responded to, or not completed, a review request.
 *
 * Sprint 1 (skeleton) scope:
 *   - install path: Laravel migration + email templates via Installer::postInstall
 *   - self-heal in register()/setEnabled() for file-copy installs and
 *     upgrades without the installer (guarded by the schemaStamp setting,
 *     which the DAOs clear when a table turns out to be missing)
 *   - per-journal settings form
 *   - AcronPlugin::parseCronTab registered unconditionally as a no-op
 *
 * The grid feature, component handler, rule engine and scheduled task are
 * added in later sprints.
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

    /** Site-wide (context 0) setting holding the version the schema/templates were verified for. */
    const SETTING_SCHEMA_STAMP = 'schemaStamp';

    /** @var string|null Release read from version.xml, cached per request. */
    private static $_packageVersion = null;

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

        if ($this->getEnabled($mainContextId)) {
            $this->selfHeal();
        }

        return true;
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
            'ruleTemplates' => self::getDefaultRuleTemplates(),
            'maxPerRun' => 25,
            'cooldownHours' => 24,
            'testMode' => false,
            'testEmail' => '',
            'onlyNewAssignments' => true,
        ];
    }

    /**
     * Default template for every automatic rule.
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
     * Acron crontab hook. The scheduled task is added in Sprint 3; until
     * then this is a deliberate no-op.
     * @param $hookName string
     * @param $args array [&$taskFilesPath]
     * @return boolean
     */
    public function callbackParseCronTab($hookName, $args)
    {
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
        $pluginSettingsDao = DAORegistry::getDAO('PluginSettingsDAO'); /* @var $pluginSettingsDao PluginSettingsDAO */
        $result = $pluginSettingsDao->retrieve(
            'SELECT setting_value FROM plugin_settings WHERE plugin_name = ? AND context_id = ? AND setting_name = ?',
            [strtolower_codesafe($this->getName()), CONTEXT_SITE, self::SETTING_SCHEMA_STAMP]
        );
        $row = $result->current();
        return $row ? $row->setting_value : null;
    }

    /**
     * Install any of our default email templates that are missing, and any
     * locale data missing for an installed site locale we ship emails.po for.
     * Existing default rows and journal customizations are left untouched.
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
            $installedLocales = [];
            $result = $emailTemplateDao->retrieve(
                'SELECT locale FROM email_templates_default_data WHERE email_key = ?',
                [$emailKey]
            );
            foreach ($result as $row) {
                $installedLocales[] = $row->locale;
            }
            $missingLocales = array_values(array_diff($locales, $installedLocales));
            if (!empty($missingLocales)) {
                // Only called for locales whose emails.po is registered:
                // this DAO method deletes before it inserts.
                $emailTemplateDao->installEmailTemplateLocaleData($templatesFile, $missingLocales, false, $emailKey);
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
