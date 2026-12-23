<?php

namespace Drupal\content_doctor\Drush\Commands;

use Drupal\content_doctor\Inspector;
use Drush\Attributes as CLI;
use Drush\Commands\AutowireTrait;
use Drush\Commands\DrushCommands;

/**
 * Provides a read-only inventory for trusted operators.
 */
final class ContentDoctorCommands extends DrushCommands {

  use AutowireTrait;

  /**
   * Constructs the command.
   */
  public function __construct(private readonly Inspector $inspector) {
    parent::__construct();
  }

  /**
   * Print one JSON record per affected field value without exposing content.
   */
  #[CLI\Command(name: 'content-doctor:scan')]
  #[CLI\Option(name: 'history', description: 'Include all revisions, including unpublished drafts.')]
  public function scan(array $options = ['history' => FALSE]): void {
    $types = ['node', 'block_content', 'paragraph', 'media'];
    foreach ($this->inspector->inventory($types, (bool) $options['history']) as $row) {
      $this->output()->writeln(json_encode($row, JSON_THROW_ON_ERROR));
    }
  }

}
