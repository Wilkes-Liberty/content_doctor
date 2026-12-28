<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Plugin\ContentDoctorRule;

use Drupal\content_doctor\Attribute\ContentDoctorRule;
use Drupal\content_doctor\Plugin\RuleInterface;
use Drupal\Core\Plugin\PluginBase;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Flags empty anchors with a destination and no obvious label.
 */
#[ContentDoctorRule(
  id: 'empty_link',
  label: new TranslatableMarkup('Empty link'),
  advice: new TranslatableMarkup('Give the link a descriptive name or remove it if it serves no purpose.'),
)]
final class EmptyLink extends PluginBase implements RuleInterface {

  /**
   * {@inheritdoc}
   */
  public function matches(\DOMDocument $document): bool {
    foreach ($document->getElementsByTagName('a') as $link) {
      // Child elements can have their own accessible names.
      if ($link->hasAttribute('href') && !$link->childElementCount
        && trim($link->textContent) === '' && trim($link->getAttribute('title')) === ''
        && trim($link->getAttribute('aria-label')) === '' && trim($link->getAttribute('aria-labelledby')) === '') {
        return TRUE;
      }
    }
    return FALSE;
  }

}
