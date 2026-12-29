<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Command;

use Drupal\content_doctor\Guidance;
use Drupal\content_doctor\Inspector;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

/**
 * Prints one JSON record per affected field value without exposing content.
 */
#[AsCommand(
  name: 'content-doctor:scan',
  description: 'Print one JSON record per affected field value without exposing content.',
)]
final class ScanCommand extends Command {

  /**
   * Constructs the inventory command.
   */
  public function __construct(
    private readonly Inspector $inspector,
    private readonly Guidance $guidance,
  ) {
    parent::__construct();
  }

  /**
   * {@inheritdoc}
   */
  protected function configure(): void {
    $this
      ->addOption('history', NULL, InputOption::VALUE_NONE, 'Include all revisions, including unpublished drafts.')
      ->addOption('type', NULL, InputOption::VALUE_REQUIRED, 'Scan only node, block_content, paragraph or media.')
      ->addOption('code', NULL, InputOption::VALUE_REQUIRED, 'Print only records with this finding code, such as script.')
      ->addOption('severity', NULL, InputOption::VALUE_REQUIRED, 'Limit review priority to high, medium or low.')
      ->addOption('through', NULL, InputOption::VALUE_REQUIRED, 'Stop at the inclusive ID from an earlier progress message. Requires --type.')
      ->addOption('after', NULL, InputOption::VALUE_REQUIRED, 'Resume after the last ID reported for this type. Requires --type. Use the same --history choice.');
  }

  /**
   * {@inheritdoc}
   */
  protected function execute(InputInterface $input, OutputInterface $output): int {
    $types = ['node', 'block_content', 'paragraph', 'media'];
    $type = $input->getOption('type');
    if ($type !== NULL && !in_array($type, $types, TRUE)) {
      throw new \InvalidArgumentException('Choose node, block_content, paragraph or media for --type.');
    }
    $code = $input->getOption('code');
    $labels = $this->guidance->labels();
    if ($code !== NULL && !isset($labels[$code])) {
      throw new \InvalidArgumentException('Unknown finding code. Use one of: ' . implode(', ', array_keys($labels)) . '.');
    }
    $severity = $input->getOption('severity');
    if ($severity !== NULL && !in_array($severity, ['high', 'medium', 'low'], TRUE)) {
      throw new \InvalidArgumentException('Choose high, medium or low for --severity.');
    }
    $through = $input->getOption('through');
    $after = $input->getOption('after');
    if (($after !== NULL || $through !== NULL) && ($type === NULL
      || ($after !== NULL && !ctype_digit((string) $after))
      || ($through !== NULL && (!ctype_digit((string) $through) || (int) $through < (int) $after)))) {
      throw new \InvalidArgumentException('Use --type with the numeric --after and --through limits in order.');
    }
    $checked = 0;
    $flags = $input->getOption('history') ? ' --history' : '';
    $flags .= $code === NULL ? '' : ' --code=' . escapeshellarg($code);
    $flags .= $severity === NULL ? '' : ' --severity=' . $severity;
    $err = $output instanceof ConsoleOutputInterface
      ? $output->getErrorOutput()
      : $output;
    $progress = function (string $type, int $last, int $count, int $end) use (&$checked, $flags, $err): void {
      $checked += $count;
      $err->writeln(sprintf('Checked %d. Resume with --type=%s --after=%d --through=%d%s', $checked, $type, $last, $end, $flags));
    };
    $end = $through === NULL ? NULL : (int) $through;
    foreach ($this->inspector->inventory($type === NULL ? $types : [$type], (bool) $input->getOption('history'), (int) $after, $progress, $end) as $row) {
      if ($this->inspector->matches($row['codes'], (string) $code, (string) $severity)) {
        $output->writeln(json_encode($row, JSON_THROW_ON_ERROR));
      }
    }
    return Command::SUCCESS;
  }

}
