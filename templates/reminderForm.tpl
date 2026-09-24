{**
 * plugins/generic/reviewerFollowUp/templates/reminderForm.tpl
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * Manual reminder modal.
 *}
<script>
	$(function() {ldelim}
		$('#reviewerFollowUpReminderForm').pkpHandler('$.pkp.controllers.form.AjaxFormHandler');
	{rdelim});
</script>

<form class="pkp_form" id="reviewerFollowUpReminderForm" method="post" action="{url router=$smarty.const.ROUTE_COMPONENT component="plugins.generic.reviewerFollowUp.controllers.ReviewerFollowUpHandler" op="sendReminder" submissionId=$submissionId stageId=$stageId reviewAssignmentId=$reviewAssignmentId}">
	{csrf}
	{include file="controllers/notification/inPlaceNotification.tpl" notificationId="reviewerFollowUpReminderFormNotification"}

	{if $reviewerDisabled}
		<div class="pkp_notification"><div class="notifyWarning">{translate key="plugins.generic.reviewerFollowUp.modal.reviewerDisabled"}</div></div>
	{/if}
	{if $recentReminder}
		<div class="pkp_notification"><div class="notifyWarning">{translate key="plugins.generic.reviewerFollowUp.modal.recentWarning"}</div></div>
	{/if}
	{if $noTemplateData}
		<div class="pkp_notification"><div class="notifyError">{translate key="plugins.generic.reviewerFollowUp.modal.noTemplateData" templateKey=$templateKey}</div></div>
	{/if}

	{fbvFormArea id="reviewerFollowUpSummary" title="plugins.generic.reviewerFollowUp.modal.summary"}
		<table class="pkpTable" style="width:100%">
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.recipient"}</th><td>{$reviewerName|escape} &lt;{$reviewerEmail|escape}&gt;</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.dateNotified"}</th><td>{$reviewAssignment->getDateNotified()|date_format:$dateFormatShort|default:"—"}</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.dateResponseDue"}</th><td>{$reviewAssignment->getDateResponseDue()|date_format:$dateFormatShort|default:"—"}</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.dateConfirmed"}</th><td>{$reviewAssignment->getDateConfirmed()|date_format:$dateFormatShort|default:"—"}</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.dateDue"}</th><td>{$reviewAssignment->getDateDue()|date_format:$dateFormatShort|default:"—"}</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.lastReminder"}</th><td>
				{if $lastReminder}
					{$lastReminder.date|date_format:$datetimeFormatShort}
					({translate key="plugins.generic.reviewerFollowUp.modal.lastReminder.`$lastReminder.source`"})
				{else}
					—
				{/if}
			</td></tr>
			<tr><th scope="row" style="text-align:left">{translate key="plugins.generic.reviewerFollowUp.modal.template"}</th><td><code>{$templateKey|escape}</code></td></tr>
		</table>
	{/fbvFormArea}

	{fbvFormArea id="reviewerFollowUpMessage"}
		{fbvFormSection title="plugins.generic.reviewerFollowUp.modal.subject" required=true}
			{fbvElement type="text" id="subject" value=$subject required=true}
		{/fbvFormSection}
		{fbvFormSection title="plugins.generic.reviewerFollowUp.modal.body" required=true}
			{fbvElement type="textarea" id="body" value=$body rich=true required=true}
		{/fbvFormSection}
	{/fbvFormArea}

	<p class="description">{translate key="plugins.generic.reviewerFollowUp.modal.deliveryNote"}</p>

	{fbvFormButtons submitText="plugins.generic.reviewerFollowUp.modal.send" submitDisabled=$reviewerDisabled}
</form>
