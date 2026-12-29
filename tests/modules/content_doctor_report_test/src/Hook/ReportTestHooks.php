<?php

declare(strict_types=1);

namespace Drupal\content_doctor_report_test\Hook;

use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\State\StateInterface;

/**
 * Supplies offline visualization fixtures for conversion tests.
 */
final class ReportTestHooks {

  /**
   * Constructs the test hook implementations.
   */
  public function __construct(
    private readonly StateInterface $state,
  ) {}

  /**
   * Implements hook_visualizations_info().
   */
  #[Hook('visualizations_info')]
  public function visualizationsInfo(): array {
    return [
      'summary_report' => [
        'block' => 'system_powered_by_block',
        'items' => $this->state->get('content_doctor_report_test.items', []),
      ],
    ];
  }

}
