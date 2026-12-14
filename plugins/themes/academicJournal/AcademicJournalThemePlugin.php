<?php

/**
 * @file plugins/themes/academicJournal/AcademicJournalThemePlugin.php
 *
 * Distributed under the GNU GPL v3.
 *
 * @class AcademicJournalThemePlugin
 *
 * @brief Classic academic theme for scholarly journals. A child theme of the
 *  OJS default theme: it reuses the parent's templates and scripts and adds
 *  its own typography, colour scheme, header/footer and journal homepage.
 */

namespace APP\plugins\themes\academicJournal;

use APP\core\Application;
use APP\facades\Repo;
use APP\submission\Submission;
use PKP\core\PKPSessionGuard;
use PKP\plugins\Hook;
use PKP\plugins\ThemePlugin;

class AcademicJournalThemePlugin extends ThemePlugin
{
    public const DEFAULT_PRIMARY = '#14213D';
    public const DEFAULT_ACCENT = '#8C1C2C';
    public const DEFAULT_HIGHLIGHT = '#B08D57';

    /**
     * @copydoc ThemePlugin::isActive()
     *
     * Command-line tools have no router; the core implementation would fail.
     */
    public function isActive()
    {
        if (PKPSessionGuard::isSessionDisable() || !Application::get()->getRequest()->getRouter()) {
            return false;
        }
        return parent::isActive();
    }

    /**
     * @copydoc ThemePlugin::getContextSpecificPluginSettingsFile()
     */
    public function getContextSpecificPluginSettingsFile()
    {
        return $this->getPluginPath() . '/settings.xml';
    }

    /**
     * @copydoc ThemePlugin::init()
     */
    public function init()
    {
        $this->setParent('defaultthemeplugin');

        $this->addOption('primaryColour', 'FieldColor', [
            'label' => __('plugins.themes.academicJournal.option.primaryColour.label'),
            'description' => __('plugins.themes.academicJournal.option.primaryColour.description'),
            'default' => self::DEFAULT_PRIMARY,
        ]);

        $this->addOption('accentColour', 'FieldColor', [
            'label' => __('plugins.themes.academicJournal.option.accentColour.label'),
            'description' => __('plugins.themes.academicJournal.option.accentColour.description'),
            'default' => self::DEFAULT_ACCENT,
        ]);

        $this->addOption('highlightColour', 'FieldColor', [
            'label' => __('plugins.themes.academicJournal.option.highlightColour.label'),
            'description' => __('plugins.themes.academicJournal.option.highlightColour.description'),
            'default' => self::DEFAULT_HIGHLIGHT,
        ]);

        $this->addOption('headingFont', 'FieldOptions', [
            'type' => 'radio',
            'label' => __('plugins.themes.academicJournal.option.headingFont.label'),
            'options' => [
                ['value' => 'serif', 'label' => __('plugins.themes.academicJournal.option.headingFont.serif')],
                ['value' => 'sans', 'label' => __('plugins.themes.academicJournal.option.headingFont.sans')],
            ],
            'default' => 'serif',
        ]);

        $this->addOption('logoPlacement', 'FieldOptions', [
            'type' => 'radio',
            'label' => __('plugins.themes.academicJournal.option.logoPlacement.label'),
            'description' => __('plugins.themes.academicJournal.option.logoPlacement.description'),
            'options' => [
                ['value' => 'beside', 'label' => __('plugins.themes.academicJournal.option.logoPlacement.beside')],
                ['value' => 'replace', 'label' => __('plugins.themes.academicJournal.option.logoPlacement.replace')],
            ],
            'default' => 'beside',
        ]);

        $this->addOption('ctaLabel', 'FieldText', [
            'label' => __('plugins.themes.academicJournal.option.ctaLabel.label'),
            'description' => __('plugins.themes.academicJournal.option.ctaLabel.description'),
            'isMultilingual' => true,
            'default' => '',
        ]);

        $this->addOption('ctaUrl', 'FieldText', [
            'label' => __('plugins.themes.academicJournal.option.ctaUrl.label'),
            'isMultilingual' => true,
            'default' => '',
        ]);

        $this->addOption('showHero', 'FieldOptions', [
            'label' => __('plugins.themes.academicJournal.option.showHero.label'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.academicJournal.option.showHero.option'),
                ],
            ],
            'default' => true,
        ]);

        $this->addOption('heroKicker', 'FieldText', [
            'label' => __('plugins.themes.academicJournal.option.heroKicker.label'),
            'description' => __('plugins.themes.academicJournal.option.heroKicker.description'),
            'isMultilingual' => true,
            'default' => '',
        ]);

        $this->addOption('heroTagline', 'FieldText', [
            'label' => __('plugins.themes.academicJournal.option.heroTagline.label'),
            'description' => __('plugins.themes.academicJournal.option.heroTagline.description'),
            'isMultilingual' => true,
            'default' => '',
        ]);

        $this->addOption('ogDescription', 'FieldTextarea', [
            'label' => __('plugins.themes.academicJournal.option.ogDescription.label'),
            'description' => __('plugins.themes.academicJournal.option.ogDescription.description'),
            'isMultilingual' => true,
            'default' => '',
        ]);

        $this->addOption('showJournalStats', 'FieldOptions', [
            'label' => __('plugins.themes.academicJournal.option.showJournalStats.label'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.academicJournal.option.showJournalStats.option'),
                ],
            ],
            'default' => true,
        ]);

        $this->addOption('galleysByLocale', 'FieldOptions', [
            'label' => __('plugins.themes.academicJournal.option.galleysByLocale.label'),
            'description' => __('plugins.themes.academicJournal.option.galleysByLocale.description'),
            'options' => [
                [
                    'value' => true,
                    'label' => __('plugins.themes.academicJournal.option.galleysByLocale.option'),
                ],
            ],
            'default' => true,
        ]);

        $primary = $this->sanitizeColour($this->getOption('primaryColour'), self::DEFAULT_PRIMARY);
        $accent = $this->sanitizeColour($this->getOption('accentColour'), self::DEFAULT_ACCENT);
        $highlight = $this->sanitizeColour($this->getOption('highlightColour'), self::DEFAULT_HIGHLIGHT);
        $headingFont = $this->getOption('headingFont') === 'sans'
            ? 'Montserrat, "Century Gothic", Inter, sans-serif'
            : '"Source Serif 4", "PT Serif", Georgia, "Times New Roman", serif';

        // Compile our styles together with the parent stylesheet so that the
        // parent's LESS variables and mixins are available.
        $this->modifyStyle('stylesheet', [
            'addLess' => [
                'styles/fonts.less',
                'styles/academic.less',
            ],
            'addLessVariables' => join("\n", [
                '@ac-primary: ' . $primary . ';',
                '@ac-accent: ' . $accent . ';',
                '@ac-highlight: ' . $highlight . ';',
                '@ac-heading: ' . $headingFont . ';',
                '@bg-base: ' . $primary . ';',
                '@primary: ' . $accent . ';',
            ]),
        ]);

        // The parent loads Noto Sans by default; our own fonts are bundled.
        $this->removeStyle('font');

        $this->addScript('academicJournal', 'js/academic.js');

        Hook::add('TemplateManager::display', $this->assignTemplateData(...));
        Hook::add('NavigationMenus::displaySettings', $this->localizeMenuItem(...));
    }

    /**
     * Provide extra template variables used by the overridden templates.
     */
    public function assignTemplateData(string $hookName, array $args): bool
    {
        $templateMgr = $args[0];
        $template = $args[1];

        // Reader-facing pages: the core frontend templates and plugin pages
        // that use the frontend header (Static Pages "plugins-…:content.tpl")
        $template = (string) $template;
        if (!str_starts_with($template, 'frontend/') && !str_contains($template, ':')) {
            return Hook::CONTINUE;
        }

        $request = Application::get()->getRequest();
        $context = $request->getContext();

        // current locale → English → journal primary locale → any
        $localized = function ($value): string {
            if (is_array($value)) {
                $locale = \PKP\facades\Locale::getLocale();
                $context = Application::get()->getRequest()->getContext();
                $value = array_filter($value, fn ($v) => is_string($v) && $v !== '');
                $value = $value[$locale] ?? $value['en'] ?? ($context ? ($value[$context->getPrimaryLocale()] ?? null) : null) ?? (reset($value) ?: '');
            }
            return (string) $value;
        };
        $tagline = $localized($this->getOption('heroTagline'));
        $kicker = $localized($this->getOption('heroKicker'));

        $templateMgr->assign([
            'academicShowHero' => (bool) $this->getOption('showHero'),
            'academicHeroTagline' => $tagline,
            'academicHeroKicker' => $kicker,
            'academicCtaLabel' => $localized($this->getOption('ctaLabel')),
            'academicCtaUrl' => preg_match('#^https?://#i', $ctaUrl = $localized($this->getOption('ctaUrl'))) ? $ctaUrl : '',
            'academicShowStats' => (bool) $this->getOption('showJournalStats'),
            'academicYear' => date('Y'),
            'academicLogoBeside' => $this->getOption('logoPlacement') !== 'replace',
        ]);

        if ($context) {
            $templateMgr->assign('academicLocaleNames', $this->nativeLocaleNames($context));
        }

        if ($context) {
            $templateMgr->addHeader('academicSocialMeta', $this->socialMeta($templateMgr, $template, $context, $localized($this->getOption('ogDescription'))), ['contexts' => 'frontend']);
        }

        if ($this->getOption('galleysByLocale')) {
            $this->filterGalleysByLocale($templateMgr);
        }

        if ($context && $template === 'frontend/pages/indexJournal.tpl' && $this->getOption('showJournalStats')) {
            $templateMgr->assign('academicStats', $this->getJournalStats($context->getId()));
        }

        return Hook::CONTINUE;
    }

    /**
     * Meta description and link-preview tags (Open Graph, Twitter cards) for
     * messengers, e-mail clients and social networks. Articles and issues
     * describe themselves; other pages use the journal's description (theme
     * option "Link preview description", else the journal summary). The
     * preview image is public/journals/<id>/og-image_<locale>.(jpg|png),
     * else og-image_en, else the issue cover.
     */
    protected function socialMeta($templateMgr, string $template, $context, string $description): string
    {
        $request = Application::get()->getRequest();
        $locale = \PKP\facades\Locale::getLocale();
        $plain = fn ($html) => trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags(str_replace('</p>', '</p> ', (string) $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $short = function (string $text, int $max = 260): string {
            if (mb_strlen($text) <= $max) {
                return $text;
            }
            $cut = mb_substr($text, 0, $max);
            $space = mb_strrpos($cut, ' ');
            return preg_replace('/[\s,.;:—-]+$/u', '', mb_substr($cut, 0, $space ?: $max)) . '…';
        };

        $siteName = (string) $context->getLocalizedName();
        $title = $siteName;
        $type = 'website';
        $description = $description !== '' ? $description : $plain($context->getLocalizedData('description'));
        $image = null;
        $extra = [];

        $issue = $templateMgr->getTemplateVars('issue');
        $publication = $templateMgr->getTemplateVars('publication');
        if ($template === 'frontend/pages/article.tpl' && is_object($publication)) {
            $title = (string) $publication->getLocalizedFullTitle(null, 'html');
            $title = $plain($title);
            $abstract = $plain($publication->getLocalizedData('abstract'));
            $description = $abstract !== '' ? $abstract : $description;
            $type = 'article';
            if ($publication->getData('datePublished')) {
                $extra[] = ['property', 'article:published_time', date('Y-m-d', strtotime($publication->getData('datePublished')))];
            }
        } elseif ($template === 'frontend/pages/issue.tpl' && is_object($issue)) {
            $title = $plain($issue->getIssueIdentification()) . ' | ' . $siteName;
            $issueDescription = $plain($issue->getLocalizedDescription());
            $description = $issueDescription !== '' ? $issueDescription : $description;
        }

        // preview image: our branded one, else the issue cover
        $publicFileManager = new \APP\file\PublicFileManager();
        $dir = $publicFileManager->getContextFilesPath($context->getId());
        foreach ([$locale, 'en'] as $l) {
            foreach (['jpg', 'png'] as $ext) {
                if (!$image && is_file(\PKP\core\Core::getBaseDir() . "/{$dir}/og-image_{$l}.{$ext}")) {
                    $image = [$request->getBaseUrl() . "/{$dir}/og-image_{$l}.{$ext}", 1200, 630];
                }
            }
        }
        if ($type === 'article' && is_object($issue) && $issue->getLocalizedCoverImageUrl()) {
            $image = [$issue->getLocalizedCoverImageUrl(), null, null];
        }

        $ogLocale = fn (string $l) => [
            'ru' => 'ru_RU', 'en' => 'en_US', 'es' => 'es_ES', 'fr' => 'fr_FR', 'el' => 'el_GR', 'it' => 'it_IT',
            'pt' => 'pt_PT', 'zh_Hans' => 'zh_CN', 'kk' => 'kk_KZ', 'az' => 'az_AZ', 'uz_Latn' => 'uz_UZ', 'ky' => 'ky_KG',
            'sr_Cyrl' => 'sr_RS', 'mk' => 'mk_MK', 'sq' => 'sq_AL', 'mn' => 'mn_MN', 'hy' => 'hy_AM', 'ka' => 'ka_GE', 'tg' => 'tg_TJ',
        ][$l] ?? str_replace('-', '_', $l);

        // the page's own address in the current language, built like OJS's
        // hreflang links, so the variants of a URL (/nj, /nj/ru, /nj/ru/index)
        // count as one page
        $router = $request->getRouter();
        $url = preg_replace('/\?.*$/', '', $request->getRequestUrl());
        if ($router instanceof \PKP\core\PKPPageRouter) {
            $url = $router->url($request, null, $router->getRequestedPage($request), $router->getRequestedOp($request), $router->getRequestedArgs($request), urlLocaleForPage: $locale);
            $url = preg_replace('#(?:/index)+$#', '', $url);
            // OJS's hreflang links end in "/index"; give them the canonical form
            $alternate = fn (string $l = '') => preg_replace('#(?:/index)+$#', '', $router->url($request, null, $router->getRequestedPage($request), $router->getRequestedOp($request), $router->getRequestedArgs($request), urlLocaleForPage: $l));
            $supported = (array) $context->getSupportedLocales();
            if (count($supported) > 1) {
                foreach ($supported as $l) {
                    $templateMgr->addHeader("language-{$l}", "<link rel='alternate' hreflang='" . \PKP\i18n\LocaleConversion::toBcp47($l) . "' href='" . htmlspecialchars($alternate($l), ENT_QUOTES) . "' />");
                }
                $templateMgr->addHeader('language-xdefault', "<link rel='alternate' hreflang='x-default' href='" . htmlspecialchars($alternate(), ENT_QUOTES) . "' />");
            }
        }
        $description = $short($description);
        $tags = [
            ['name', 'description', $description],
            ['property', 'og:type', $type],
            ['property', 'og:site_name', $siteName],
            ['property', 'og:title', $short($title, 160)],
            ['property', 'og:description', $description],
            ['property', 'og:url', $url],
            ['property', 'og:locale', $ogLocale($locale)],
        ];
        foreach ((array) $context->getSupportedLocales() as $l) {
            if ($l !== $locale) {
                $tags[] = ['property', 'og:locale:alternate', $ogLocale($l)];
            }
        }
        if ($image) {
            $tags[] = ['property', 'og:image', $image[0]];
            if ($image[1]) {
                $tags[] = ['property', 'og:image:width', (string) $image[1]];
                $tags[] = ['property', 'og:image:height', (string) $image[2]];
            }
            $tags[] = ['property', 'og:image:alt', $siteName];
        }
        $tags = array_merge($tags, $extra, [
            ['name', 'twitter:card', $image ? 'summary_large_image' : 'summary'],
            ['name', 'twitter:title', $short($title, 160)],
            ['name', 'twitter:description', $description],
        ]);
        if ($image) {
            $tags[] = ['name', 'twitter:image', $image[0]];
        }
        $e = fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8');
        return '<link rel="canonical" href="' . $e($url) . "\" />\n" . implode("\n", array_map(fn ($t) => "<meta {$t[0]}=\"{$e($t[1])}\" content=\"{$e($t[2])}\" />", $tags));
    }

    /**
     * Show each article's full text only in the reader's language: of the
     * galleys that have a language, keep those in the interface language,
     * else those in the article's own language. Galleys without a language
     * are always kept. Applies to issue tables of contents, the homepage and
     * the article page; the galley URLs themselves stay reachable.
     */
    protected function filterGalleysByLocale($templateMgr): void
    {
        $locale = \PKP\facades\Locale::getLocale();
        $pick = function (iterable $galleys, ?string $articleLocale) use ($locale): array {
            $all = $withLocale = [];
            foreach ($galleys as $galley) {
                $all[] = $galley;
                if ($galley->getData('locale')) {
                    $withLocale[$galley->getData('locale')][] = $galley;
                }
            }
            if (count($withLocale) < 2) {
                return $all;
            }
            $keep = $withLocale[$locale] ?? $withLocale[$articleLocale] ?? $withLocale['en'] ?? reset($withLocale);
            return array_values(array_filter($all, fn ($g) => !$g->getData('locale') || in_array($g, $keep, true)));
        };
        $filterPublication = function ($publication) use ($pick): void {
            if ($publication && !$publication->getData('academicGalleysFiltered')) {
                $publication->setData('galleys', collect($pick($publication->getData('galleys') ?? [], $publication->getData('locale'))));
                $publication->setData('academicGalleysFiltered', true);
            }
        };

        // issue table of contents (issue page, homepage)
        foreach ((array) $templateMgr->getTemplateVars('publishedSubmissions') as $section) {
            foreach ((array) ($section['articles'] ?? []) as $article) {
                if ($article instanceof Submission) {
                    $filterPublication($article->getCurrentPublication());
                }
            }
        }

        // article page
        $publication = $templateMgr->getTemplateVars('publication');
        if (is_object($publication) && is_array($primary = $templateMgr->getTemplateVars('primaryGalleys'))) {
            $templateMgr->assign('primaryGalleys', $pick($primary, $publication->getData('locale')));
            $filterPublication($publication);
        }
    }

    /**
     * OJS builds menu item titles only for the journal's form languages, so
     * in any other interface language the default items (Current, Archives…)
     * fell back to the primary language. Translate them on the fly.
     */
    public function localizeMenuItem(string $hookName, array $args): bool
    {
        $item = $args[0];
        $key = $item->getTitleLocaleKey();
        $locale = \PKP\facades\Locale::getLocale();
        if ($key && $key !== '{$loggedInUsername}' && !$item->getTitle($locale)) {
            $item->setTitle(__($key), $locale);
        }
        return Hook::CONTINUE;
    }

    /**
     * Each interface language named in that language ("Español", "中文"…).
     */
    protected function nativeLocaleNames($context): array
    {
        $names = [];
        foreach ($context->getSupportedLocales() as $localeKey) {
            $metadata = \PKP\facades\Locale::getMetadata($localeKey);
            $name = $metadata ? $metadata->getDisplayName($localeKey) : $localeKey;
            $names[$localeKey] = mb_strtoupper(mb_substr($name, 0, 1)) . mb_substr($name, 1);
        }
        return $names;
    }

    /**
     * Counts shown in the homepage statistics strip.
     */
    protected function getJournalStats(int $contextId): array
    {
        try {
            $articles = Repo::submission()->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByStatus([Submission::STATUS_PUBLISHED])
                ->getCount();
            $issues = Repo::issue()->getCollector()
                ->filterByContextIds([$contextId])
                ->filterByPublished(true)
                ->getCount();
            $authors = \Illuminate\Support\Facades\DB::table('authors as a')
                ->join('publications as p', 'p.publication_id', '=', 'a.publication_id')
                ->join('submissions as s', 's.current_publication_id', '=', 'p.publication_id')
                ->where('s.context_id', $contextId)
                ->where('s.status', Submission::STATUS_PUBLISHED)
                ->distinct()
                ->count('a.email');
        } catch (\Throwable $e) {
            return [];
        }

        return [
            'articles' => $articles,
            'issues' => $issues,
            'authors' => $authors,
        ];
    }

    /**
     * Only accept #RGB / #RRGGBB values so that options can never inject LESS.
     */
    protected function sanitizeColour($value, string $default): string
    {
        return is_string($value) && preg_match('/^#([0-9a-f]{3}|[0-9a-f]{6})$/i', $value) ? $value : $default;
    }

    /**
     * @copydoc Plugin::getDisplayName()
     */
    public function getDisplayName()
    {
        return __('plugins.themes.academicJournal.name');
    }

    /**
     * @copydoc Plugin::getDescription()
     */
    public function getDescription()
    {
        return __('plugins.themes.academicJournal.description');
    }
}
