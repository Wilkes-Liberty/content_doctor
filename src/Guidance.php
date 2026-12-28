<?php

declare(strict_types=1);

namespace Drupal\content_doctor;

use Drupal\content_doctor\Plugin\RuleManager;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;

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
