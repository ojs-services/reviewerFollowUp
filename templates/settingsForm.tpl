{**
 * plugins/generic/reviewerFollowUp/templates/settingsForm.tpl
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * Reviewer Invitation & Review Follow-Up settings form.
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
		<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.daysHelp"}</p>

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.invite"}
			{fbvElement type="text" id="inviteDays1" value=$inviteDays1 label="plugins.generic.reviewerFollowUp.settings.inviteDays1" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="inviteDays2" value=$inviteDays2 label="plugins.generic.reviewerFollowUp.settings.inviteDays2" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="responseDueBeforeDays" value=$responseDueBeforeDays label="plugins.generic.reviewerFollowUp.settings.responseDueBeforeDays" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.accept"}
			{fbvElement type="text" id="acceptDays1" value=$acceptDays1 label="plugins.generic.reviewerFollowUp.settings.acceptDays1" size=$fbvStyles.size.SMALL inline=true}
			{fbvElement type="text" id="acceptDays2" value=$acceptDays2 label="plugins.generic.reviewerFollowUp.settings.acceptDays2" size=$fbvStyles.size.SMALL inline=true}
		{/fbvFormSection}

		{fbvFormSection title="plugins.generic.reviewerFollowUp.settings.group.due"}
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
		<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.testMode.note"}</p>
		{fbvFormSection description="plugins.generic.reviewerFollowUp.settings.testEmail.description"}
			{fbvElement type="email" id="testEmail" value=$testEmail label="plugins.generic.reviewerFollowUp.settings.testEmail" size=$fbvStyles.size.MEDIUM}
		{/fbvFormSection}
	{/fbvFormArea}

	{* 4. Read-only status: last run, core conflict, dry-run preview, latest sends *}
	{fbvFormArea id="reviewerFollowUpStatus" title="plugins.generic.reviewerFollowUp.settings.status.title"}
		{if $statusError}
			<div class="pkp_notification"><div class="notifyError">{$statusError|escape}</div></div>
		{/if}
		{if $coreReminderConflict}
			<div class="pkp_notification"><div class="notifyWarning">{translate key="plugins.generic.reviewerFollowUp.settings.coreConflict"}</div></div>
		{/if}
		<p>
			{if $lastRunAt}
				{translate key="plugins.generic.reviewerFollowUp.settings.lastRun" date=$lastRunAt|date_format:$datetimeFormatShort source=$lastRunSource|escape}
				{if $lastRunCounts}
					{translate key="plugins.generic.reviewerFollowUp.settings.lastRunCounts" sent=$lastRunCounts.sent failed=$lastRunCounts.failed skipped=$lastRunCounts.skipped deferred=$lastRunCounts.deferred}
				{/if}
			{else}
				{translate key="plugins.generic.reviewerFollowUp.settings.lastRun.never"}
			{/if}
		</p>

		<h4>{translate key="plugins.generic.reviewerFollowUp.settings.preview.title"}</h4>
		<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.preview.description"}</p>
		{if $previewRows}
			<table class="pkpTable" id="reviewerFollowUpPreview" style="width:100%">
				<thead><tr>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.reviewer"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.submission"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.rule"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.template"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.trigger"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.action"}</th>
				</tr></thead>
				<tbody>
				{foreach from=$previewRows item=previewRow}
					<tr data-review-id="{$previewRow.reviewId|escape}" data-rule="{$previewRow.ruleKey|escape}" data-action="{$previewRow.action|escape}">
						<td>{$previewRow.reviewerName|escape}</td>
						<td>{$previewRow.submissionId|escape}</td>
						<td>{translate key="plugins.generic.reviewerFollowUp.rule.`$previewRow.ruleKey`"}</td>
						<td><code>{$previewRow.templateKey|escape}</code></td>
						<td>{$previewRow.triggerDate|escape}</td>
						<td>{translate key="plugins.generic.reviewerFollowUp.settings.action.`$previewRow.action`"}</td>
					</tr>
				{/foreach}
				</tbody>
			</table>
		{else}
			<p>{translate key="plugins.generic.reviewerFollowUp.settings.preview.empty"}</p>
		{/if}

		<h4>{translate key="plugins.generic.reviewerFollowUp.settings.recent.title"}</h4>
		<p class="description">{translate key="plugins.generic.reviewerFollowUp.settings.recent.description"}</p>
		{if $recentRows}
			<table class="pkpTable" id="reviewerFollowUpRecent" style="width:100%">
				<thead><tr>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.date"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.reviewer"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.submission"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.rule"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.source"}</th>
					<th>{translate key="plugins.generic.reviewerFollowUp.settings.col.status"}</th>
				</tr></thead>
				<tbody>
				{foreach from=$recentRows item=logRow}
					<tr data-log-id="{$logRow->log_id|escape}">
						<td>{$logRow->date_created|date_format:$datetimeFormatShort}</td>
						<td>{$logRow->reviewer_username|escape}</td>
						<td>{$logRow->submission_id|escape}</td>
						<td>{translate key="plugins.generic.reviewerFollowUp.rule.`$logRow->rule_key`"}</td>
						<td>{$logRow->trigger_source|escape}</td>
						<td>{translate key="plugins.generic.reviewerFollowUp.status.`$logRow->status`"}{if $logRow->reason} ({$logRow->reason|escape}){/if}</td>
					</tr>
				{/foreach}
				</tbody>
			</table>
		{else}
			<p>{translate key="plugins.generic.reviewerFollowUp.settings.recent.empty"}</p>
		{/if}
	{/fbvFormArea}

	{fbvFormButtons submitText="common.save"}
</form>
