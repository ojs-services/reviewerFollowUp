{**
 * plugins/generic/reviewerFollowUp/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * Reviewer Follow-Up settings form.
 *}
<script>
	$(function() {ldelim}
		$('#reviewerFollowUpSettingsForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="reviewerFollowUpSettingsForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT op="manage" category="generic" plugin=$pluginName verb="settings" save=true}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="reviewerFollowUpSettingsFormNotification"}

	<p>{translate key="plugins.generic.reviewerFollowUp.settings.intro"}</p>

	{* 1. Automatic reminders *}
	{fbvFormArea id="reviewerFollowUpAuto" title="plugins.generic.reviewerFollowUp.settings.auto.title"}
		{fbvFormSection list=true description="plugins.generic.reviewerFollowUp.settings.auto.description"}
			{fbvElement type="checkbox" id="autoEnabled" checked=$autoEnabled label="plugins.generic.reviewerFollowUp.settings.autoEnabled"}
		{/fbvFormSection}
		{if $autoEnabledAt}
			<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.autoEnabledAt" date=$autoEnabledAt|date_format:$datetimeFormatShort}</p>
		{/if}

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.invite" description="plugins.generic.reviewerFollowUp.settings.daysHelp"}
			{fbvElement type="text" id="inviteDays1" value=$inviteDays1 label="plugins.generic.reviewerFollowUp.settings.inviteDays1" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="inviteDays2" value=$inviteDays2 label="plugins.generic.reviewerFollowUp.settings.inviteDays2" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="responseDueBeforeDays" value=$responseDueBeforeDays label="plugins.generic.reviewerFollowUp.settings.responseDueBeforeDays" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.accept" description="plugins.generic.reviewerFollowUp.settings.daysHelp"}
			{fbvElement type="text" id="acceptDays1" value=$acceptDays1 label="plugins.generic.reviewerFollowUp.settings.acceptDays1" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="acceptDays2" value=$acceptDays2 label="plugins.generic.reviewerFollowUp.settings.acceptDays2" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.due" description="plugins.generic.reviewerFollowUp.settings.daysHelp"}
			{fbvElement type="text" id="dueBeforeDays" value=$dueBeforeDays label="plugins.generic.reviewerFollowUp.settings.dueBeforeDays" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}
	{/fbvFormArea}

	{* 2. Template per rule *}
	{fbvFormArea id="reviewerFollowUpTemplates" title="plugins.generic.reviewerFollowUp.settings.templates.title"}
		{fbvFormSection description="plugins.generic.reviewerFollowUp.settings.templates.description"}
			{foreach from=$ruleLabels key=ruleKey item=ruleLabel}
				{fbvElement type="select" id="ruleTemplates-$ruleKey" name="ruleTemplates[$ruleKey]" from=$templateOptions[$ruleKey] selected=$ruleTemplates[$ruleKey] translate=false label=$ruleLabel subLabelTranslate=false size=$fbvStyles.size.LARGE}
			{/foreach}
		{/fbvFormSection}
	{/fbvFormArea}

	{* 3. Safety *}
	{fbvFormArea id="reviewerFollowUpSafety" title="plugins.generic.reviewerFollowUp.settings.safety.title"}
		{fbvFormSection}
			{fbvElement type="text" id="maxPerRun" value=$maxPerRun label="plugins.generic.reviewerFollowUp.settings.maxPerRun" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="cooldownHours" value=$cooldownHours label="plugins.generic.reviewerFollowUp.settings.cooldownHours" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}
		{fbvFormSection list=true}
			{fbvElement type="checkbox" id="onlyNewAssignments" checked=$onlyNewAssignments label="plugins.generic.reviewerFollowUp.settings.onlyNewAssignments"}
			{fbvElement type="checkbox" id="testMode" checked=$testMode label="plugins.generic.reviewerFollowUp.settings.testMode"}
		{/fbvFormSection}
		{fbvFormSection description="plugins.generic.reviewerFollowUp.settings.testEmail.description"}
			{fbvElement type="email" id="testEmail" value=$testEmail label="plugins.generic.reviewerFollowUp.settings.testEmail" size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}
	{/fbvFormArea}

	{* 4. Status panel and dry-run preview: filled in once the rule engine exists *}
	{fbvFormArea id="reviewerFollowUpStatus" title="plugins.generic.reviewerFollowUp.settings.status.title"}
		<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.status.placeholder"}</p>
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
