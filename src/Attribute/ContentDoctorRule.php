<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Attribute;

use Drupal\Component\Plugin\Attribute\Plugin;
use Drupal\Core\StringTranslation\TranslatableMarkup;

/**
 * Defines a local diagnostic rule and editorial advice.
 */
#[\Attribute(\Attribute::TARGET_CLASS)]
final class ContentDoctorRule extends Plugin {

  /**
   * Constructs a rule definition.
   */
  public function __construct(
    string $id,
    public readonly TranslatableMarkup $label,
    public readonly TranslatableMarkup $advice,
  ) {
    parent::__construct($id);
  }

}
