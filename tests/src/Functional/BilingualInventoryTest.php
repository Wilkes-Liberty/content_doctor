<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Composer\InstalledVersions;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Process\Process;

/**
 * Compares all paged results against a filtered Drush export.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class BilingualInventoryTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'language', 'content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Reconciles matching nodes and their translations across all 41 pages.
   */
  public function testBilingualReconciliation(): void {
    if (!InstalledVersions::isInstalled('drush/drush')) {
      $this->markTestSkipped('Requires Drush to compare the report with the command output.');
    }
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_copy',
      'entity_type' => 'node',
      'type' => 'text_long',
      'translatable' => TRUE,
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article', 'label' => 'Copy', 'translatable' => TRUE])->save();
    $values = ['status' => 1, 'field_copy' => ['value' => '<script>private_marker</script>']];
    $expected = [];
    for ($i = 0; $i < 1025; ++$i) {
      $node = $this->drupalCreateNode(['type' => 'article', 'langcode' => 'en', 'title' => "English $i"] + $values);
      $node->addTranslation('fr', ['title' => "French $i"] + $values);
      $node->save();
      foreach (['en', 'fr'] as $lang) {
        $expected[] = $node->id() . '/' . $lang;
      }
    }
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $path = 'admin/content/content-doctor';
    $filters = ['rule' => 'script', 'severity' => 'high'];
    $assert = $this->assertSession();
    $seen = [];
    for ($page = 0; $page < 41; ++$page) {
      $this->drupalGet($path, ['query' => $filters + ['page' => $page]]);
      $assert->statusCodeEquals(200);
      $assert->pageTextContains('Page ' . ($page + 1) . ' of 41');
      $assert->responseNotContains('private_marker');
      $assert->elementsCount('css', '.content-doctor-results tbody tr', 25);
      $links = $this->getSession()->getPage()->findAll('css', '.content-doctor-results tbody a');
      $this->assertCount(50, $links);
      foreach ($links as $link) {
        $url = parse_url($link->getAttribute('href'));
        parse_str($url['query'], $args);
        $seen[] = basename($url['path']) . '/' . $args['translation'];
      }
    }
    $this->assertEqualsCanonicalizing($expected, $seen);
    $drush = InstalledVersions::getInstallPath('drush/drush') . '/drush.php';
    $env = getenv() ?: [];
    $env['HTTP_USER_AGENT'] = drupal_generate_test_ua($this->databasePrefix);
    $process = new Process([
      PHP_BINARY,
      $drush,
      '--root=' . $this->root,
      '--uri=' . (getenv('SIMPLETEST_BASE_URL') ?: 'http://127.0.0.1:8888'),
      '--yes',
      'content-doctor:scan',
      '--type=node',
      '--code=script',
      '--severity=high',
    ], $this->root, $env, NULL, 120);
    $process->mustRun();
    $this->assertStringNotContainsString('private_marker', $process->getOutput() . $process->getErrorOutput());
    $export = [];
    foreach (explode("\n", trim($process->getOutput())) as $line) {
      $row = json_decode($line, TRUE, 512, JSON_THROW_ON_ERROR);
      $export[] = $row['id'] . '/' . $row['language'];
    }
    $this->assertEqualsCanonicalizing($seen, $export);
    $node->setNewRevision(TRUE);
    $node->set('field_copy', 'Clean English');
    $node->getTranslation('fr')->set('field_copy', 'Clean French');
    $node->save();
    $this->drupalGet($path, ['query' => $filters]);
    $assert->elementsCount('css', '.content-doctor-results tbody tr', 24);
    $assert->linkNotExists('Review English 1024 (English)');
    $assert->linkNotExists('Review French 1024 (French)');
  }

}
