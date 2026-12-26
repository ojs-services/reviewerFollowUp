{**
 * plugins/generic/reviewerFollowUp/templates/invitationHistory.tpl
 *
 * Copyright (c) 2026 OJS Services
 * Distributed under the GNU GPL v3. For full terms see the file LICENSE.
 *
 * "Invited to this submission before": box above the reviewer list and a
 * mark on the matching list items (by user id). A notice only: nothing is
 * locked or hidden.
 *}
<div class="rfuHistory" role="note">
	<div class="rfuHistory__title">{translate key="plugins.generic.reviewerFollowUp.history.title"}</div>
	<ul class="rfuHistory__list">
		{foreach from=$rfuHistoryEntries item=entry}
			<li><strong>{$entry.name|escape}</strong> · <span class="rfuHistory__status rfuHistory__status--{$entry.status|escape}">{$entry.label|escape}</span> · {$entry.detail|escape}</li>
		{/foreach}
	</ul>
	<div class="rfuHistory__note">{translate key="plugins.generic.reviewerFollowUp.history.note"}</div>
</div>
<style>
	.rfuHistory {ldelim} border-left: 4px solid #d00a6c; background: #fff7fb; padding: 0.75rem 1rem; margin: 0 0 1rem; font-size: 0.875rem; line-height: 1.5; {rdelim}
	.rfuHistory__title {ldelim} font-weight: 700; margin-bottom: 0.25rem; {rdelim}
	.rfuHistory__list {ldelim} margin: 0; padding-left: 1.25rem; {rdelim}
	.rfuHistory__note {ldelim} color: rgba(0,0,0,0.6); margin-top: 0.25rem; {rdelim}
	.rfuHistory__status--removed, .rfuHistory__status--cancelled {ldelim} color: #b3005f; font-weight: 600; {rdelim}
	.rfuPrevMark {ldelim} display: inline-block; margin-top: 0.25rem; padding: 0 0.5rem; border-radius: 1rem; background: #fde7f2; color: #8a004a; font-size: 0.75rem; font-weight: 600; line-height: 1.5rem; {rdelim}
</style>
<script>
	(function() {ldelim}
		var marks = {$rfuHistoryMarks|@json_encode};
		var label = {$rfuHistoryMarkLabel|@json_encode};
		// Mark each list item by the user id of the item it shows (Vue
		// instance of the item), never by the visible name. Re-run on every
		// change of the list: search, "load more", re-render.
		function apply(root) {ldelim}
			var items = root.querySelectorAll('.listPanel__item--reviewer');
			for (var i = 0; i < items.length; i++) {ldelim}
				var el = items[i];
				var vm = el.__vue__;
				var id = vm && vm.item ? String(vm.item.id) : null;
				var mark = el.querySelector('.rfuPrevMark');
				if (mark && mark.getAttribute('data-user') !== id) {ldelim}
					mark.parentNode.removeChild(mark);
					mark = null;
				{rdelim}
				if (!mark && id && marks[id]) {ldelim}
					var target = el.querySelector('.listPanel__itemIdentity') || el;
					mark = document.createElement('div');
					mark.className = 'rfuPrevMark';
					mark.setAttribute('data-user', id);
					mark.textContent = label + ': ' + marks[id].join(' · ');
					target.appendChild(mark);
				{rdelim}
			{rdelim}
		{rdelim}
		function start() {ldelim}
			var root = document.getElementById('advancedReviewerSearch');
			if (!root) {ldelim} return setTimeout(start, 100); {rdelim}
			var busy = false;
			var observer = new MutationObserver(function() {ldelim}
				if (busy) {ldelim} return; {rdelim}
				busy = true;
				setTimeout(function() {ldelim} apply(root); busy = false; {rdelim}, 0);
			{rdelim});
			observer.observe(root, {ldelim}childList: true, subtree: true{rdelim});
			apply(root);
		{rdelim}
		start();
	{rdelim})();
</script>
