<?php

use Kirby\Cms\App;
use Kirby\Cms\Blueprint;
use Kirby\Cms\Find;
use Kirby\Cms\Page;
use Kirby\Exception\InvalidArgumentException;
use Kirby\Exception\PermissionException;
use Kirbydesk\Contentwizard\BlockBuilder;
use Kirbydesk\Contentwizard\BlockCatalog;
use Kirbydesk\Contentwizard\Generator;
use Kirbydesk\Contentwizard\Pexels;
use Kirbydesk\Contentwizard\Settings;
use Kirbydesk\Contentwizard\ThemeContrast;

@include_once __DIR__ . '/vendor/autoload.php';
// PSR-4 fallback for local (unlinked) install
spl_autoload_register(function (string $class): void {
    $prefix = 'Kirbydesk\\Contentwizard\\';
    if (!str_starts_with($class, $prefix)) return;
    $path = __DIR__ . '/src/' . str_replace('\\', '/', substr($class, strlen($prefix))) . '.php';
    if (is_file($path)) require $path;
});

/**
 * Page models the generator can fill: pages whose blueprint has
 * pagewizard's `blocks` field.
 */
function _contentwizard_supports($model): bool
{
    return $model instanceof Page && $model->blueprint()->field('blocks') !== null;
}

/**
 * API key: plugin option (config.php) first, then the project's .env
 * (managed in the Project Wizard), then the process environment.
 */
function _contentwizard_key(string $option, string $env): ?string
{
    $key = App::instance()->option('kirbydesk.kirby-contentwizard.' . $option)
        ?: (class_exists('pwSecrets') ? pwSecrets::get($env) : '')
        ?: getenv($env);
    return is_string($key) && $key !== '' ? $key : null;
}

/**
 * Form for the Project Wizard's "AI" tab: Kirby field definitions plus
 * the stored values. The Project Wizard renders it with <k-form>.
 */
function _contentwizard_settings_form(): array
{
    $settings = (new Settings())->all();

    $blocks = [];
    foreach (pwConfig::projectConfig('blocks') as $type) {
        try {
            $name = Blueprint::find('blocks/' . $type)['name'] ?? $type;
        } catch (Throwable) {
            continue;
        }
        $blocks[] = ['value' => $type, 'text' => t($name, $type)];
    }

    $themes = array_map(fn ($theme) => ['value' => $theme, 'text' => t('pw.option.' . $theme, $theme)], ThemeContrast::THEMES);

    $fields = [
        'headlineContent' => ['type' => 'headline', 'label' => t('contentwizard.settings.content', 'Content')],
        'project' => [
            'type'    => 'textarea',
            'label'   => t('contentwizard.settings.project', 'Project and voice'),
            'help'    => t('contentwizard.settings.project.help', 'What the website is about, who it addresses and how it speaks. Sent along with every generated page.'),
            'buttons' => false,
            'size'    => 'small',
        ],
        'rules' => [
            'type'    => 'textarea',
            'label'   => t('contentwizard.settings.rules', 'Writing rules'),
            'help'    => t('contentwizard.settings.rules.help', 'One rule per line, e.g. “Explain technical terms briefly.”'),
            'buttons' => false,
            'size'    => 'small',
        ],
        'blocks' => [
            'type'    => 'checkboxes',
            'label'   => t('contentwizard.settings.blocks', 'Blocks for the AI'),
            'help'    => t('contentwizard.settings.blocks.help', 'Blocks that need links or files the AI cannot provide are left out automatically.'),
            'options' => $blocks,
            'columns' => 3,
        ],

        'headlineThemes' => ['type' => 'headline', 'label' => t('contentwizard.settings.themes', 'Sections')],
        'themeA' => [
            'type'    => 'select',
            'label'   => t('contentwizard.settings.themeA', 'Theme of the sections'),
            'options' => $themes,
            'empty'   => false,
            'width'   => '1/2',
        ],
        'themeB' => [
            'type'    => 'select',
            'label'   => t('contentwizard.settings.themeB', 'Alternating with'),
            'help'    => t('contentwizard.settings.themeB.help', 'Leave empty to keep all sections on one theme.'),
            'options' => $themes,
            'width'   => '1/2',
        ],

        'headlineBackground' => ['type' => 'headline', 'label' => t('contentwizard.settings.background', 'Background video / photo (hero)')],
        'backgroundHeight' => [
            'type'    => 'toggles',
            'label'   => t('contentwizard.settings.backgroundHeight', 'Height'),
            'options' => array_map(fn ($v) => ['value' => $v, 'text' => t('pw.option.' . $v, $v)], ['auto', 'small', 'medium', 'large', 'fullscreen']),
        ],
        'backgroundOverlay' => [
            'type'    => 'toggles',
            'label'   => t('contentwizard.settings.backgroundOverlay', 'Overlay'),
            'options' => array_map(fn ($v) => ['value' => $v, 'text' => t('pw.option.' . $v, $v)], ['none', 'solid', 'gradient']),
            'width'   => '1/2',
        ],
        'backgroundOverlayIntensity' => [
            'type'  => 'range',
            'label' => t('contentwizard.settings.backgroundOverlayIntensity', 'Overlay intensity'),
            'min'   => 0,
            'max'   => 100,
            'step'  => 5,
            'after' => '%',
            'width' => '1/2',
        ],
        'backgroundTheme' => [
            'type'    => 'select',
            'label'   => t('contentwizard.settings.backgroundTheme', 'Theme on the background'),
            'help'    => t('contentwizard.settings.backgroundTheme.help', 'Automatic: the theme whose text reads best on the video or photo (its measured brightness, darkened by the overlay).'),
            'options' => array_merge([['value' => 'auto', 'text' => t('contentwizard.settings.auto', 'Automatic (best contrast)')]], $themes),
            'empty'   => false,
        ],
    ];

    $value = $settings;
    $value['blocks'] = array_values(array_diff(array_column($blocks, 'value'), $settings['exclude']));
    unset($value['exclude']);

    return ['fields' => $fields, 'value' => $value];
}

Kirby::plugin('kirbydesk/kirby-contentwizard', [
    'options' => [
        'anthropic.apiKey' => null,
        'model'            => 'claude-sonnet-5',

        // Optional: Pexels API key for the hero's background video and
        // photos on cards.
        'pexels.apiKey' => null,

        // Everything else — voice, rules, blocks, themes, background —
        // is set per project in the Project Wizard ("AI" tab).

        // Keys the Project Wizard can manage in the project's .env.
        'secrets' => fn () => [
            [
                'env'    => 'ANTHROPIC_API_KEY',
                'option' => 'anthropic.apiKey',
                'label'  => t('contentwizard.secret.anthropic', 'Anthropic API key'),
                'help'   => t('contentwizard.secret.anthropic.help', 'For “Create page with AI”. Create one at console.anthropic.com.'),
                // valid: the list of models answers (no tokens used)
                'check'  => fn (string $key): bool => pwSecrets::httpCheck(
                    'https://api.anthropic.com/v1/models?limit=1',
                    ['x-api-key: ' . $key, 'anthropic-version: 2023-06-01']
                ),
            ],
            [
                'env'    => 'PEXELS_API_KEY',
                'option' => 'pexels.apiKey',
                'label'  => t('contentwizard.secret.pexels', 'Pexels API key'),
                'help'   => t('contentwizard.secret.pexels.help', 'Optional: background videos and card photos. Free at pexels.com/api.'),
                // valid: one curated photo answers
                'check'  => fn (string $key): bool => pwSecrets::httpCheck(
                    'https://api.pexels.com/v1/curated?per_page=1',
                    ['Authorization: ' . $key]
                ),
            ],
        ],
    ],

    'api' => [
        'routes' => [
            [
                'pattern' => 'contentwizard/settings',
                'method'  => 'GET',
                'action'  => fn () => _contentwizard_settings_form(),
            ],
            [
                'pattern' => 'contentwizard/settings',
                'method'  => 'POST',
                'action'  => function () {
                    $kirby = App::instance();
                    if ($kirby->user()?->role()->permissions()->for('site', 'update') !== true) {
                        throw new PermissionException(message: 'Not allowed.');
                    }

                    $input = $kirby->request()->body()->toArray();
                    $all   = array_column(_contentwizard_settings_form()['fields']['blocks']['options'], 'value');
                    $input['exclude'] = array_values(array_diff($all, (array) ($input['blocks'] ?? [])));

                    Settings::write($input);
                    return _contentwizard_settings_form();
                },
            ],
        ],
    ],

    'areas' => [
        'site' => function () {
            return [
                // its own view button (panel.viewButtons: "contentwizard"):
                // pages are written in the default language, translatewizard
                // handles the rest; the button opens the dialog at once
                'buttons' => [
                    'contentwizard' => function ($model = null) {
                        if ($model === null) return null;
                        $kirby   = App::instance();
                        $default = $kirby->defaultLanguage();
                        $current = $kirby->language();
                        if ($default !== null && $current !== null && $current->code() !== $default->code()) return null;
                        if (!_contentwizard_supports($model)) return null;
                        return [
                            'icon'   => 'ai',
                            'title'  => t('contentwizard.action.generate', 'Create page with AI'),
                            'dialog' => 'contentwizard/' . ($model->panel()?->path() ?? ''),
                        ];
                    },
                ],
                'dialogs' => [
                    'contentwizard/(:all)' => [
                        'load' => function (string $path) {
                            $model     = Find::parent($path);
                            $hasBlocks = $model->content()->get('blocks')->toBlocks()->isNotEmpty();

                            $fields = [
                                'brief' => [
                                    'type'     => 'textarea',
                                    'label'    => t('contentwizard.dialog.brief', 'What should the page be about?'),
                                    'help'     => t('contentwizard.dialog.brief.help', 'Topic, audience, sections you want, tone …'),
                                    'buttons'  => false,
                                    'size'     => 'medium',
                                    'required' => true,
                                ],
                            ];

                            if ($hasBlocks) {
                                $fields['mode'] = [
                                    'type'     => 'toggles',
                                    'label'    => t('contentwizard.dialog.mode', 'Existing content'),
                                    'required' => true,
                                    'options'  => [
                                        ['value' => 'append',  'text' => t('contentwizard.dialog.mode.append', 'Add below')],
                                        ['value' => 'replace', 'text' => t('contentwizard.dialog.mode.replace', 'Replace')],
                                    ],
                                ];
                            }

                            return [
                                'component' => 'k-form-dialog',
                                'props'     => [
                                    'fields'       => $fields,
                                    'value'        => ['brief' => '', 'mode' => 'append'],
                                    'size'         => 'large',
                                    // (the icon as the dialog's: an icon in the
                                    // submit button would replace Kirby's spinner
                                    // while the page is written)
                                    'icon'         => 'wand',
                                    'submitButton' => [
                                        'text'  => t('contentwizard.dialog.submit', 'Create'),
                                        'theme' => 'positive',
                                    ],
                                ],
                            ];
                        },
                        'submit' => function (string $path) {
                            $kirby = App::instance();
                            $model = Find::parent($path);

                            if (!_contentwizard_supports($model)) {
                                throw new InvalidArgumentException(message: 'This page has no blocks field.');
                            }
                            if ($model->permissions()->can('update') === false) {
                                throw new PermissionException(message: 'Not allowed.');
                            }

                            $apiKey = _contentwizard_key('anthropic.apiKey', 'ANTHROPIC_API_KEY');
                            if ($apiKey === null) {
                                throw new InvalidArgumentException(message: 'No Anthropic API key configured (kirbydesk.kirby-contentwizard.anthropic.apiKey).');
                            }

                            $request = $kirby->request();
                            $brief   = trim((string) $request->get('brief'));
                            $mode    = $request->get('mode') === 'replace' ? 'replace' : 'append';
                            if ($brief === '') {
                                throw new InvalidArgumentException(message: t('contentwizard.error.brief', 'Please describe the page.'));
                            }

                            // Writing a page takes a while.
                            @set_time_limit(300);

                            $settings  = new Settings();
                            $language  = $kirby->defaultLanguage() ?? $kirby->language();
                            $pexelsKey = _contentwizard_key('pexels.apiKey', 'PEXELS_API_KEY');
                            $pexels    = $pexelsKey !== null ? new Pexels($pexelsKey) : null;
                            $catalog   = new BlockCatalog($model, $settings->exclude(), $pexels !== null);

                            $result = (new Generator($apiKey, (string) $kirby->option('kirbydesk.kirby-contentwizard.model', 'claude-sonnet-5')))
                                ->generate($catalog->blocks(), [
                                    'language' => $language?->name() ?? 'English',
                                    'title'    => $model->title()->value(),
                                    'path'     => $model->parents()->flip()->pluck('title'),
                                    'project'  => $settings->get('project'),
                                    'rules'    => $settings->rules(),
                                ], $brief);

                            $blocks = $generated = (new BlockBuilder($model, $catalog, $pexels, $language?->code(), $settings))
                                ->build($result['blocks']);

                            if ($mode === 'append') {
                                $existing = $model->content()->get('blocks')->toBlocks()->toArray();
                                $blocks   = array_merge(array_values($existing), $blocks);
                            }

                            $update = ['blocks' => $blocks];
                            $meta   = trim((string) ($result['metadescription'] ?? ''));
                            if ($meta !== '' && $model->content()->get('metadescription')->isEmpty()
                                && $model->blueprint()->field('metadescription') !== null) {
                                $update['metadescription'] = $meta;
                            }

                            $model = $model->update($update, $language?->code());

                            // Replacing drops the previous content: remove its
                            // Pexels files unless the new blocks still use them.
                            if ($mode === 'replace') {
                                // Nested blocks are stored as JSON strings, so
                                // references appear escaped — match the bare id.
                                $used = stripslashes(json_encode($model->content($language?->code())->toArray(), JSON_UNESCAPED_SLASHES));
                                foreach ($model->files() as $file) {
                                    if (!str_contains($file->filename(), '-pexels-')) continue;
                                    $id = $file->uuid()?->id();
                                    if (str_contains($used, $file->filename()) || ($id !== null && str_contains($used, $id))) continue;
                                    $file->delete();
                                }
                            }

                            return [
                                'event'   => 'model.update',
                                'message' => tt('contentwizard.result.done', '{count} block(s) created.', [
                                    'count' => count($generated),
                                ]),
                            ];
                        },
                    ],
                ],
            ];
        },
    ],

    'translations' => require_once __DIR__ . '/src/extensions/translations.php',
]);
