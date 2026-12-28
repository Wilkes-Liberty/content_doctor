<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Plugin;

/**
 * Detects a single issue in one locally parsed field property.
 */
interface RuleInterface {

  /**
   * Inspects the document without mutation, rendering or network requests.
   */
  public function matches(\DOMDocument $document): bool;

}
