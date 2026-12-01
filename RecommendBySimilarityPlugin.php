<?php

/**
 * @file plugins/generic/recommendBySimilarity/RecommendBySimilarityPlugin.php
 *
 * Copyright (c) 2014-2025 Simon Fraser University
 * Copyright (c) 2003-2025 John Willinsky
 * Copyright (c) 2026 OJSBR (https://ojsbr.com)
 * Distributed under the GNU GPL v3. For full terms see the file docs/COPYING.
 *
 * @class RecommendBySimilarityPlugin
 *
 * @brief Plugin to recommend similar articles.
 *
 * Same feature as the original plugin, computed somewhere else. The article
 * page reads a list that is already written down; a scheduled task keeps that
 * list current, a slice per run. See classes/SimilarityFinder.php for why the
 * original search costs twenty seconds and this one costs a hundredth of that.
 */

namespace APP\plugins\generic\recommendBySimilarity;

use APP\core\Application;
use APP\facades\Repo;
use APP\plugins\generic\recommendBySimilarity\classes\migration\install\SchemaMigration;
use APP\plugins\generic\recommendBySimilarity\classes\RecommendationStore;
use APP\plugins\generic\recommendBySimilarity\classes\SimilarityFinder;
use APP\plugins\generic\recommendBySimilarity\classes\tasks\RefreshRecommendations;
use APP\submission\Submission;
use APP\template\TemplateManager;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use PKP\core\JSONMessage;
use PKP\facades\Locale;
use PKP\linkAction\LinkAction;
use PKP\linkAction\request\AjaxModal;
use PKP\notification\NotificationManager;
use PKP\plugins\GenericPlugin;
use PKP\plugins\Hook;
use PKP\plugins\interfaces\HasTaskScheduler;
use PKP\scheduledTask\PKPScheduler;

class RecommendBySimilarityPlugin extends GenericPlugin implements HasTaskScheduler
{
    public const DEFAULTS = [
        'recommendationCount' => 10,
        'maxRecommendations' => 50,
        'batchSize' => 250,
        'queueLimit' => 0,
        'maxAgeDays' => 30,
        'computeOnDemand' => 0,
        'htmlCacheHours' => 168,
        'cacheStamp' => 1,
    ];

    /** The page that gives the script one page of the list: {journal}/recommendbysimilarity/page?submissionId=&page= */
    public const PAGE_HANDLER = 'recommendbysimilarity';

    /**
     * The last part of the key of a cached section. It changes only when a copy kept by an older
     * version would be wrong: the copies of 2.0.0.5 are still good (the script turns their links to
     * ?articlesBySimilarityPage=N into the page in place). An update that throws every copy of every
     * article away at once makes each article opened by a robot build its list again, in every
     * journal at the same hour.
     */
    public const HTML_KEY = '2.0.0.5';

    /**
     * @copydoc Plugin::register()
     *
     * @param null|mixed $mainContextId
     */
    public function register($category, $path, $mainContextId = null): bool
    {
        if (!parent::register($category, $path, $mainContextId)) {
            return false;
        }

        if (!Application::isUnderMaintenance() && $this->getEnabled($mainContextId)) {
            Hook::add('Templates::Article::Footer::PageFooter', $this->callbackTemplateArticlePageFooter(...));
            Hook::add('ArticleHandler::view', $this->addScript(...));
            Hook::add('LoadHandler', $this->pageOfList(...));

            // A published or withdrawn article changes what its own keywords
            // find. What it changes for *other* articles is picked up by the
            // rolling refresh: there is no cheap way to name them, and unlike
            // shared authorship, one new article rarely reorders anybody's top
            // ten.
            Hook::add('Publication::publish', $this->invalidateFromPublication(...));
            Hook::add('Publication::unpublish', $this->invalidateFromPublication(...));
            Hook::add('Publication::delete', $this->invalidateFromPublication(...));
        }

        return true;
    }

    /**
     * @copydoc Plugin::getInstallMigration()
     */
    public function getInstallMigration(): SchemaMigration
    {
        return new SchemaMigration();
    }

    /**
     * @copydoc \PKP\plugins\interfaces\HasTaskScheduler::registerSchedules()
     */
    public function registerSchedules(PKPScheduler $scheduler): void
    {
        if (!$this->enabledContextIds()) {
            return;
        }

        $scheduler
            ->addSchedule(new RefreshRecommendations([]))
            ->everyFifteenMinutes()
            ->name(RefreshRecommendations::class)
            ->withoutOverlapping();
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName(): string
    {
        return __('plugins.generic.recommendBySimilarity.displayName');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription(): string
    {
        return __('plugins.generic.recommendBySimilarity.description');
    }

    /**
     * A setting of this plugin, or its default.
     *
     */
    public function getPluginSetting(string $name)
    {
        $value = $this->getSetting($this->settingsContextId(), $name);

        return $value === null || $value === '' ? self::DEFAULTS[$name] : $value;
    }

    public function settingsContextId(): ?int
    {
        return $this->isSitePlugin() ? Application::SITE_CONTEXT_ID : $this->getCurrentContextId();
    }

    /**
     * The journals this plugin is enabled for.
     *
     * The scheduled task runs with no journal in the request, so getEnabled()
     * has nothing to answer about; the settings are the only thing that is
     * true regardless of who is asking.
     *
     * @return int[]
     */
    public function enabledContextIds(): array
    {
        $enabled = DB::table('plugin_settings')
            ->where('plugin_name', $this->getName())
            ->where('setting_name', 'enabled')
            ->whereIn('setting_value', ['1', 'true'])
            ->pluck('context_id');

        if ($enabled->contains(null)) {
            // getAll() hands back a DAOResultFactory, which has toArray() but no map().
            return array_map(fn ($context) => (int) $context->getId(), Application::getContextDAO()->getAll(true)->toArray());
        }

        return $enabled->map(fn ($id) => (int) $id)->all();
    }

    /**
     * @copydoc Plugin::getActions()
     */
    public function getActions($request, $verb): array
    {
        $actions = parent::getActions($request, $verb);

        // A site administrator reaches this grid with no journal in the
        // request, and the plugin is enabled per journal; asking getEnabled()
        // there answers "no" and the Settings link disappears for exactly the
        // person most likely to want it.
        $contextId = $this->getCurrentContextId();
        $enabled = $contextId ? $this->getEnabled($contextId) : (bool) $this->enabledContextIds();
        if (!$enabled) {
            return $actions;
        }

        $url = $request->getRouter()->url($request, null, null, 'manage', null, [
            'verb' => 'settings',
            'plugin' => $this->getName(),
            'category' => 'generic',
        ]);
        array_unshift($actions, new LinkAction('settings', new AjaxModal($url, $this->getDisplayName()), __('manager.plugins.settings')));

        return $actions;
    }

    /**
     * @copydoc Plugin::manage()
     */
    public function manage($args, $request): JSONMessage
    {
        if ($request->getUserVar('verb') !== 'settings') {
            return parent::manage($args, $request);
        }

        $form = new RecommendBySimilaritySettingsForm($this);
        if (!$request->getUserVar('save')) {
            $form->initData();
            return new JSONMessage(true, $form->fetch($request));
        }

        $form->readInputData();
        if (!$form->validate()) {
            return new JSONMessage(true, $form->fetch($request));
        }

        $form->execute();
        (new NotificationManager())->createTrivialNotification($request->getUser()->getId());

        return new JSONMessage(true);
    }

    /**
     * Add content to the article footer.
     */
    public function callbackTemplateArticlePageFooter($hookName, $params): bool
    {
        $smarty = & $params[1];
        $output = & $params[2];

        $submission = $smarty->getTemplateVars('article');
        if (!$submission instanceof Submission) {
            return Hook::CONTINUE;
        }

        $submissionId = $submission->getId();
        $store = new RecommendationStore();
        $state = $store->stateOf($submissionId);

        if (!$state || $state->computed_at === null) {
            if (!$this->getPluginSetting('computeOnDemand')) {
                return Hook::CONTINUE;
            }
            $store->enqueueOne($submissionId, $submission->getData('contextId'));
            $store->refresh(
                [$submissionId],
                (int) $submission->getData('contextId'),
                new SimilarityFinder(),
                (int) $this->getPluginSetting('maxRecommendations')
            );
            $state = $store->stateOf($submissionId);
        }

        // The article page has the first page of the list; the script asks for the others
        // (pageOfList). An old address with articlesBySimilarityPage gets the article: robots
        // walked those one by one, each a whole article page.
        $output .= $this->section($store, $state, $submissionId, 1);

        return Hook::CONTINUE;
    }

    /**
     * Queues the changed submission for the next run.
     */
    public function invalidateFromPublication(string $hookName, array $args): bool
    {
        $publication = $args[0];
        if ($submissionId = (int) $publication->getData('submissionId')) {
            (new RecommendationStore())->invalidate([$submissionId]);
        }

        return Hook::CONTINUE;
    }

    /**
     * The script that goes through the pages of the list in place, on the page of an article, and the
     * address it asks them from: [&$request, &$issue, &$article, $publication].
     */
    public function addScript(string $hookName, array $args): bool
    {
        $request = Application::get()->getRequest();
        $article = $args[2] ?? null;
        $context = $request->getContext();
        if (!$article instanceof Submission || !$context) {
            return Hook::CONTINUE;
        }
        $templateManager = TemplateManager::getManager($request);
        $url = $request->getDispatcher()->url(
            $request,
            Application::ROUTE_PAGE,
            newContext: $context->getPath(),
            handler: self::PAGE_HANDLER,
            op: 'page',
            params: ['submissionId' => $article->getId()],
            urlLocaleForPage: Locale::getLocale()
        );
        $templateManager->addJavaScript(
            'recommendBySimilarityUrl',
            'window.recommendBySimilarityUrl = ' . json_encode($url, JSON_UNESCAPED_SLASHES | JSON_HEX_TAG) . ';',
            ['inline' => true, 'contexts' => 'frontend']
        );
        $templateManager->addJavaScript(
            'recommendBySimilarity',
            // The version of the plugin in the address: a browser does not keep the script of an older one.
            $request->getBaseUrl() . '/' . $this->getPluginPath() . '/js/recommendBySimilarity.js?rbs=' . rawurlencode((string) $this->getCurrentVersion()?->getVersionString()),
            ['contexts' => 'frontend']
        );
        return Hook::CONTINUE;
    }

    /**
     * One page of the list, for the script: the section as on the article page, nothing else.
     * Only a published article of this journal, only a page the list has.
     */
    public function pageOfList(string $hookName, array $args): bool
    {
        if (($args[0] ?? '') !== self::PAGE_HANDLER) {
            return Hook::CONTINUE;
        }
        $request = Application::get()->getRequest();
        $context = $request->getContext();
        $submissionId = (int) $request->getUserVar('submissionId');
        $page = (int) $request->getUserVar('page');
        $submission = $context && $submissionId > 0 ? Repo::submission()->get($submissionId, $context->getId()) : null;
        $store = new RecommendationStore();
        $state = $submission ? $store->stateOf($submissionId) : null;
        $perPage = max(1, (int) $this->getPluginSetting('recommendationCount'));
        $html = '';
        if (
            $submission && $submission->getData('status') === Submission::STATUS_PUBLISHED
            && $state && $state->computed_at !== null
            && $page >= 1 && ($page - 1) * $perPage < $store->total($submissionId)
        ) {
            $html = $this->section($store, $state, $submissionId, $page);
        }
        if ($html === '') {
            http_response_code(404);
            header('Cache-Control: no-store');
            exit;
        }
        header('Content-Type: text/html; charset=utf-8');
        header('Cache-Control: public, max-age=600');
        echo $html;
        exit;
    }

    /** The section of one page of the list, kept in the cache (the key of 2.0.0.5, see HTML_KEY). */
    private function section(RecommendationStore $store, object $state, int $submissionId, int $page): string
    {
        $key = implode(':', [
            'recommendBySimilarity', 'html', $submissionId, $state->version,
            $this->getPluginSetting('cacheStamp'), Locale::getLocale(), $page, self::HTML_KEY,
        ]);
        return Cache::remember(
            $key,
            now()->addHours((int) $this->getPluginSetting('htmlCacheHours')),
            fn () => $this->render($store, $state, $submissionId, $page)
        );
    }

    /**
     * The section as the reader sees it, built from the stored list: one page of it, with the
     * pagination of the theme, whose links stay on the article (#articlesBySimilarityPage=N).
     */
    private function render(RecommendationStore $store, object $state, int $submissionId, int $page): string
    {
        $perPage = max(1, (int) $this->getPluginSetting('recommendationCount'));
        $offset = ($page - 1) * $perPage;

        $recommendedIds = $store->read($submissionId, $offset, $perPage);
        if (!$recommendedIds) {
            return '';
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();

        // The collector refuses to run without a context, and its result is a
        // lazy collection: walking it twice would run the query again.
        $byId = [];
        foreach (
            Repo::submission()->getCollector()
                ->filterByContextIds([$context->getId()])
                ->filterBySubmissionIds($recommendedIds)
                ->getMany() as $recommended
        ) {
            $byId[$recommended->getId()] = $recommended;
        }

        $ordered = [];
        foreach ($recommendedIds as $recommendedId) {
            if (isset($byId[$recommendedId])) {
                $ordered[] = $byId[$recommendedId];
            }
        }
        if (!$ordered) {
            return '';
        }

        $issues = Repo::issue()->getCollector()
            ->filterByContextIds([$context->getId()])
            ->filterByIssueIds(array_values(array_unique(array_filter(array_map(
                fn (Submission $submission) => $submission->getCurrentPublication()?->getData('issueId'),
                $ordered
            )))))
            ->getMany();

        $total = $store->total($submissionId);
        $templateManager = TemplateManager::getManager($request);
        $templateManager->assign('articlesBySimilarity', (object) [
            'submissions' => $ordered,
            'issues' => $issues,
            'query' => SimilarityFinder::linkQuery((new SimilarityFinder())->terms((string) ($state->search_phrase ?? '')), __('search.operator.or')),
            'start' => $offset + 1,
            'end' => $offset + count($ordered),
            'total' => $total,
            'previousUrl' => $page > 1 ? '#articlesBySimilarityPage=' . ($page - 1) : null,
            'nextUrl' => $offset + $perPage < $total ? '#articlesBySimilarityPage=' . ($page + 1) : null,
        ]);

        return $templateManager->fetch($this->getTemplateResource('articleFooter.tpl'));
    }
}
