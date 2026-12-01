{**
 * plugins/generic/recommendBySimilarity/templates/articleFooter.tpl
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * A template to be included via Templates::Article::Footer::PageFooter hook.
 *
 * The element ids are the ones the original plugin used, so themes that style
 * this section keep working. The submissions arrive as a plain array now --
 * they are read from the cache table, not from a collector.
 *}
{if $articlesBySimilarity->submissions}
	<section id="articlesBySimilarityList">
		<h2 class="label" id="articlesBySimilarity">
			{translate key="plugins.generic.recommendBySimilarity.heading"}
		</h2>
		<ul>
			{foreach from=$articlesBySimilarity->submissions item=submission}
				{assign var=publication value=$submission->getCurrentPublication()}
				{assign var=issue value=$articlesBySimilarity->issues->get($publication->getData('issueId'))}

				<li>
					{foreach from=$publication->getData('authors') item=author}
						{$author->getFullName()|escape},
					{/foreach}
					<a href="{url router=PKP\core\PKPApplication::ROUTE_PAGE journal=$currentContext->getPath() page="article" op="view" path=$submission->getBestId() urlLocaleForPage=""}">
						{$publication->getLocalizedFullTitle(null, 'html')|strip_unsafe_html}
					</a>
					{if $issue},
					<a href="{url router=PKP\core\PKPApplication::ROUTE_PAGE journal=$currentContext->getPath() page="issue" op="view" path=$issue->getBestIssueId() urlLocaleForPage=""}">
						{$currentContext->getLocalizedName()|escape}: {$issue->getIssueIdentification()|escape}
					</a>
					{/if}
				</li>
			{/foreach}
		</ul>
		{* The other pages of the list come in place (js/recommendBySimilarity.js): buttons, no addresses. *}
		<p id="articlesBySimilarityPages">
			<span class="cmp_pagination" aria-label="{translate|escape key="common.pagination.label"}">
				{if $articlesBySimilarity->previousPage}
					<a class="prev" role="button" tabindex="0" data-rbs-page="{$articlesBySimilarity->previousPage|escape}">{translate key="help.previous"}</a>
				{/if}
				<span class="current">{translate key="common.pagination" start=$articlesBySimilarity->start end=$articlesBySimilarity->end total=$articlesBySimilarity->total}</span>
				{if $articlesBySimilarity->nextPage}
					<a class="next" role="button" tabindex="0" data-rbs-page="{$articlesBySimilarity->nextPage|escape}">{translate key="help.next"}</a>
				{/if}
			</span>
		</p>
		<p id="articlesBySimilaritySearch">
			{capture assign="articlesBySimilaritySearchLink"}{strip}
				<a href="{url page="search" op="search" query=$articlesBySimilarity->query}" rel="nofollow">
					{translate key="plugins.generic.recommendBySimilarity.advancedSearch"}
				</a>
			{/strip}{/capture}
			{translate key="plugins.generic.recommendBySimilarity.advancedSearchIntro" advancedSearchLink=$articlesBySimilaritySearchLink}
		</p>
	</section>
{/if}
