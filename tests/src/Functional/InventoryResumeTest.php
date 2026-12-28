<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Composer\InstalledVersions;
use Drupal\content_doctor\Inspector;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Interrupts a real Drush inventory and resumes from the last completed batch.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class InventoryResumeTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Creates more than two inventory batches and resumes after a stop.
   */
  public function testInterruptedDrushScanResumesWithoutFieldText(): void {
    $this->drupalCreateContentType(['type' => 'article']);
    $secret = 'private_marker_' . bin2hex(random_bytes(6));
    $revisions = [];
    for ($index = 0; $index < 120; $index++) {
      $node = $this->drupalCreateNode([
        'type' => 'article',
        'title' => 'Inventory ' . $index,
        'status' => 1,
        'body' => ['value' => '<script>' . $secret . '</script>'],
      ]);
      $revisions[] = $node->getRevisionId();
    }
    $inspector = $this->container->get(Inspector::class);
    $full = iterator_to_array($inspector->inventory(['node']), FALSE);
    $this->assertCount(120, $full);
    $this->assertStringNotContainsString($secret, json_encode($full, JSON_THROW_ON_ERROR));
    $root = $this->root;
    if (!InstalledVersions::isInstalled('drush/drush')) {
      $this->markTestSkipped('Drush is not installed in this lab.');
    }
    $drush = InstalledVersions::getInstallPath('drush/drush') . '/drush.php';
    $this->assertFileExists($drush);
    $uri = getenv('SIMPLETEST_BASE_URL') ?: 'http://127.0.0.1:8888';
    $env = getenv() ?: [];
    $env['HTTP_USER_AGENT'] = drupal_generate_test_ua($this->databasePrefix);
    // Verify history filters and progress on the actual command streams.
    $history = $this->runScan($drush, $root, $uri, $env, [
      '--type=node',
      '--history',
      '--code=script',
      '--severity=high',
      '--after=' . $revisions[0],
      '--through=' . $revisions[2],
    ], FALSE);
    $this->assertSame(0, $history['status'], $history['stderr']);
    $this->assertStringNotContainsString($secret, $history['stdout']);
    $this->assertStringNotContainsString($secret, $history['stderr']);
    $this->assertStringContainsString('--through=' . $revisions[2], $history['stderr']);
    $this->assertStringContainsString("--history --code='script' --severity=high", $history['stderr']);
    $this->assertSame(2, substr_count($history['stdout'], '"codes"'));

    $first = $this->runScan($drush, $root, $uri, $env, ['--type=node'], TRUE);
    $this->assertNotSame('', $first['stderr']);
    $this->assertMatchesRegularExpression('/Resume with --type=node --after=(\d+) --through=(\d+)/', $first['stderr']);
    preg_match_all('/Resume with --type=node --after=(\d+) --through=(\d+)/', $first['stderr'], $matches, PREG_SET_ORDER);
    $this->assertNotEmpty($matches);
    $last = end($matches);
    $after = $last[1];
    $through = $last[2];
    $this->assertStringNotContainsString($secret, $first['stdout']);
    $this->assertStringNotContainsString($secret, $first['stderr']);
    $resume = $this->runScan($drush, $root, $uri, $env, [
      '--type=node',
      '--after=' . $after,
      '--through=' . $through,
    ], FALSE);
    $this->assertSame(0, $resume['status']);
    $this->assertStringNotContainsString($secret, $resume['stdout']);
    $combined = array_filter(explode("\n", trim($first['stdout'] . "\n" . $resume['stdout'])));
    $decoded = array_map(static fn(string $line): array => json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR), $combined);
    $this->assertGreaterThanOrEqual(120, count($decoded));
    $this->assertCount(120, array_unique(array_column($decoded, 'id')));
    foreach ($decoded as $row) {
      $this->assertContains('script', $row['codes']);
      $this->assertArrayHasKey('sha256', $row);
    }
  }

  /**
   * Runs content-doctor:scan, optionally stopping after the first batch.
   *
   * @param string $drush
   *   Path to the Drush executable.
   * @param string $root
   *   Drupal root directory.
   * @param string $uri
   *   Site URI passed to Drush.
   * @param array $env
   *   Environment variables for the subprocess.
   * @param list<string> $flags
   *   Command flags after the scan command.
   * @param bool $interrupt
   *   TRUE to send SIGINT after the first resume message.
   */
  private function runScan(string $drush, string $root, string $uri, array $env, array $flags, bool $interrupt): array {
    // The Drush proxy uses the first PHP on PATH, which can differ from
    // the interpreter running this site's tests on a multi-version host.
    $command = array_merge([
      PHP_BINARY,
      $drush,
      '--root=' . $root,
      '--uri=' . $uri,
      '--yes',
      'content-doctor:scan',
    ], $flags);
    $process = new Process($command, $root, $env, NULL, 120);
    $process->start();
    if (!$interrupt) {
      $process->wait();
      return [
        'status' => $process->getExitCode(),
        'stdout' => $process->getOutput(),
        'stderr' => $process->getErrorOutput(),
      ];
    }
    $deadline = microtime(TRUE) + 60;
    while ($process->isRunning() && microtime(TRUE) < $deadline) {
      if (str_contains($process->getErrorOutput(), 'Resume with --type=node --after=')) {
        $process->stop(1, SIGINT);
        break;
      }
      usleep(50000);
    }
    if ($process->isRunning()) {
      $process->stop(1, SIGTERM);
    }
    $process->wait();
    return [
      'status' => $process->getExitCode(),
      'stdout' => $process->getOutput(),
      'stderr' => $process->getErrorOutput(),
    ];
  }

}
