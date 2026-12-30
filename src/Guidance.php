<?php

declare(strict_types=1);

namespace Drupal\content_doctor;

use Drupal\content_doctor\Plugin\RuleManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;

/**
 * Provides translatable labels, advice and review priorities.
 */
final class Guidance {

  use StringTranslationTrait;

  /**
   * Constructs the guidance catalog.
   */
  public function __construct(
    private readonly RuleManager $rules,
    private readonly ModuleHandlerInterface $modules,
    TranslationInterface $string_translation,
    private readonly ConfigFactoryInterface $config,
    private readonly AccountInterface $account,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Provides translatable labels and advice for the findings table.
   *
   * @return array<string, array{0: \Drupal\Core\StringTranslation\TranslatableMarkup, 1: \Drupal\Core\StringTranslation\TranslatableMarkup}>
   *   Pairs of finding labels and editorial instructions, keyed by code.
   */
  public function labels(): array {
    $rules = [
      'script' => [$this->t('Script'), $this->t('Move the behavior to a reviewed library.')],
      'processing' => [
        $this->t('Processing instruction'),
        $this->t('Review server-side instructions with a developer.'),
      ],
      'event' => [$this->t('Event handler'), $this->t('Move interaction handlers to a library.')],
      'scheme' => [
        $this->t('Active or inline URL'),
        $this->t('Check the destination and replace it with an approved URL.'),
      ],
      'srcdoc' => [$this->t('Inline document'), $this->t('Review the embedded document separately.')],
      'iframe' => [
        $this->t('Embedded frame'),
        $this->t('Check the provider and the accessible alternative.'),
      ],
      'frame_label' => [
        $this->t('Unnamed frame'),
        $this->t('Provide a short descriptive frame title and a usable alternative outside the viewer.'),
      ],
      'remote' => [
        $this->t('Remote resource'),
        $this->t('Check the provider, consent and applicable Content Security Policy directive before loading this resource. Avoid broad allowlists.'),
      ],
      'object' => [$this->t('Embedded object'), $this->t('Use a supported media type or link.')],
      'embed' => [$this->t('Embedded resource'), $this->t('Use a supported media type or link.')],
      'base' => [$this->t('Base URL'), $this->t('Check how this changes relative destinations.')],
      'style' => [$this->t('Styles'), $this->t('Move presentation rules to the theme.')],
      'deprecated' => [
        $this->t('Outdated markup'),
        $this->t('Replace retired tags and attributes with current HTML and theme styles.'),
      ],
      'http' => [$this->t('Insecure URL'), $this->t('Verify that an HTTPS destination is available.')],
      'alternative' => [$this->t('Missing image alternative'), $this->t('Describe the image or mark it as decorative.')],
    ];
    foreach ($this->rules->getDefinitions() as $id => $definition) {
      $rules['rule_' . $id] = [$definition['label'], $definition['advice']];
    }
    $this->modules->alter('content_doctor_guidance', $rules);
    return $rules;
  }

  /**
   * Suggests manual steps using only findings visible in this review.
   */
  public function manual(array $findings, bool $can_edit): array {
    $locations = 0;
    $nested = FALSE;
    $direct_embed = FALSE;
    $frame = FALSE;
    foreach ($findings as $finding) {
      $nested = $nested || !empty($finding['trail']);
      if (array_intersect(['iframe', 'embed', 'object'], $finding['codes'])) {
        $locations++;
        if (empty($finding['trail'])) {
          $direct_embed = TRUE;
          $frame = $frame || in_array('iframe', $finding['codes'], TRUE);
        }
      }
    }
    $steps = [];
    if ($locations > 1) {
      $steps[] = $this->t('Several locations contain embedded content. Review each location separately.');
    }
    if ($locations) {
      $steps[] = $this->t('Check the original viewer with the content owner before replacing it. Compare the data, controls and text alternative.');
    }
    if ($frame && $this->modules->moduleExists('visualizations')) {
      $steps[] = $this->t('Guided conversion needs a single frame that matches exactly one approved item, an empty Visualization field and permission to create a moderated draft. Ask the site builder to check the match if you expected a preview.');
    }
    if ($nested) {
      $steps[] = $this->t('Review shared components with their owners at the source. Changing one can affect several pages.');
    }
    $steps[] = $can_edit
      ? $this->t('Use Edit content to correct the page. After publication, run the review again for this translation.')
      : $this->t('Share the locations and recommendations with the content owner. Review this translation again after publication.');
    $build = [
      '#type' => 'container',
      'steps' => [
        '#theme' => 'item_list',
        '#title' => $this->t('Manual review'),
        '#items' => $steps,
      ],
    ];
    if ($direct_embed && $can_edit) {
      $build['media'] = $this->mediaActions();
    }
    return $build;
  }

  /**
   * Offers a separate Media workflow without assuming what an embed contains.
   */
  private function mediaActions(): array {
    $items = [];
    $options = ['#attributes' => ['target' => '_blank', 'rel' => 'noopener']];
    if ($this->modules->moduleExists('models_3d_library')
      && $this->config->get('media.type.model')->get('source_configuration.source_field') === 'field_model_file') {
      $url = Url::fromRoute('entity.media.add_form', ['media_type' => 'model']);
      if ($url->access($this->account)) {
        $items[] = [
          'guide' => ['#markup' => $this->t('For one file, use a model. Anyone with the file link can download it, even before publication.') . ' '],
          'link' => [
            '#type' => 'link',
            '#title' => $this->t('Create a 3D model (opens in a new tab)'),
            '#url' => $url,
          ] + $options,
        ];
      }
    }
    if ($this->modules->moduleExists('models_3d_scene')
      && $this->account->hasPermission('assemble 3d scenes')
      && $this->config->get('media.type.model_scene')->get('source_configuration.source_field') === 'field_scene_package') {
      $url = Url::fromRoute('entity.media.add_form', ['media_type' => 'model_scene']);
      if ($url->access($this->account)) {
        $items[] = [
          'guide' => ['#markup' => $this->t('For several parts, use a scene. Start with a ZIP or select public OBJ or STL models. Viewers can retrieve hidden parts too.') . ' '],
          'link' => [
            '#type' => 'link',
            '#title' => $this->t('Create a 3D scene (opens in a new tab)'),
            '#url' => $url,
          ] + $options,
        ];
      }
    }
    if (!$items) {
      return [];
    }
    $library = Url::fromRoute('entity.media.collection');
    return [
      '#type' => 'details',
      '#title' => $this->t('Replacing an embedded 3D viewer?'),
      'intro' => ['#markup' => '<p>' . $this->t('Check Media for an existing item first. If you need a new one, use files approved for your audience and add a text alternative.') . '</p>'],
      'library' => [
        '#type' => 'link',
        '#title' => $this->t('Browse Media (opens in a new tab)'),
        '#url' => $library,
        '#access' => $library->access($this->account, TRUE),
      ] + $options,
      'choices' => ['#theme' => 'item_list', '#items' => $items],
      'finish' => ['#markup' => '<p>' . $this->t('Creating Media leaves this page unchanged. Place the published item on the page and test it in a draft before removing the original embed.') . '</p>'],
    ];
  }

  /**
   * Lists review priorities in presentation order.
   *
   * @return array<string, \Drupal\Core\StringTranslation\TranslatableMarkup>
   *   Priority labels keyed by machine name.
   */
  public function priorities(): array {
    return [
      'high' => $this->t('High'),
      'medium' => $this->t('Medium'),
      'low' => $this->t('Low'),
    ];
  }

}
