<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Drush\Commands;

use Drupal\content_doctor\Guidance;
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
  public function __construct(
    private readonly Inspector $inspector,
    private readonly Guidance $guidance,
  ) {
    parent::__construct();
  }

  /**
   * Print one JSON record per affected field value without exposing content.
   *
   * Progress goes to standard error so that standard output stays valid JSON.
   */
  #[CLI\Command(name: 'content-doctor:scan')]
  #[CLI\Option(name: 'history', description: 'Include all revisions, including unpublished drafts.')]
  #[CLI\Option(name: 'type', description: 'Scan only node, block_content, paragraph or media.')]
  #[CLI\Option(name: 'code', description: 'Print only records with this finding code, such as script.')]
  #[CLI\Option(name: 'severity', description: 'Limit review priority to high, medium or low.')]
  #[CLI\Option(name: 'through', description: 'Stop at the inclusive ID from an earlier progress message. Requires --type.')]
  #[CLI\Option(name: 'after', description: 'Resume after the last ID reported for this type. Requires --type. Use the same --history choice.')]
  #[CLI\Usage(name: 'content-doctor:scan --type=node --after=1200', description: 'Resume a node inventory after ID 1200.')]
  public function scan(
    array $options = [
      'history' => FALSE,
      'type' => self::REQ,
      'code' => self::REQ,
      'after' => self::REQ,
      'through' => self::REQ,
      'severity' => self::REQ,
    ],
  ): void {
    $types = ['node', 'block_content', 'paragraph', 'media'];
    $type = $options['type'];
    if ($type !== NULL && !in_array($type, $types, TRUE)) {
      throw new \InvalidArgumentException('Choose node, block_content, paragraph or media for --type.');
    }
    $code = $options['code'];
    $labels = $this->guidance->labels();
    if ($code !== NULL && !isset($labels[$code])) {
      throw new \InvalidArgumentException('Unknown finding code. Use one of: ' . implode(', ', array_keys($labels)) . '.');
    }
    $severity = $options['severity'] ?? NULL;
    if ($severity !== NULL && !in_array($severity, ['high', 'medium', 'low'], TRUE)) {
      throw new \InvalidArgumentException('Choose high, medium or low for --severity.');
    }
    $through = $options['through'] ?? NULL;
    $after = $options['after'];
    if (($after !== NULL || $through !== NULL) && ($type === NULL
      || ($after !== NULL && !ctype_digit((string) $after))
      || ($through !== NULL && (!ctype_digit((string) $through) || (int) $through < (int) $after)))) {
      throw new \InvalidArgumentException('Use --type with the numeric --after and --through limits in order.');
    }
    $checked = 0;
    $flags = $options['history'] ? ' --history' : '';
    $flags .= $code === NULL ? '' : ' --code=' . escapeshellarg($code);
    $flags .= $severity === NULL ? '' : ' --severity=' . $severity;
    $progress = function (string $type, int $last, int $count, int $end) use (&$checked, $flags): void {
      $checked += $count;
      $this->stderr()->writeln(sprintf('Checked %d. Resume with --type=%s --after=%d --through=%d%s', $checked, $type, $last, $end, $flags));
    };
    $end = $through === NULL ? NULL : (int) $through;
    foreach ($this->inspector->inventory($type === NULL ? $types : [$type], (bool) $options['history'], (int) $after, $progress, $end) as $row) {
      if ($this->inspector->matches($row['codes'], (string) $code, (string) $severity)) {
        $this->output()->writeln(json_encode($row, JSON_THROW_ON_ERROR));
      }
    }
  }

}
