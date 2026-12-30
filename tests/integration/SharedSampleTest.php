<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_doctor\Inspector;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\paragraphs\Entity\Paragraph;
use Drupal\paragraphs\Entity\ParagraphsType;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks the bounded usage sample when many hosts share a translated block.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class SharedSampleTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'language', 'file', 'node',
    'block', 'block_content', 'content_doctor',
  ];

  /**
   * Reviewer with ordinary content access.
   */
  private UserInterface $viewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    foreach (['user', 'node', 'file', 'block_content'] as $type) {
      $this->installEntitySchema($type);
    }
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('file', ['file_usage']);
    $this->installConfig(['system', 'user', 'language', 'field', 'filter', 'file', 'node']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->viewer = User::create(['name' => 'reader', 'roles' => ['reader'], 'status' => 1]);
    Role::create(['id' => 'reader', 'label' => 'Reader'])
      ->grantPermission('access content')
      ->grantPermission('review content doctor findings')
      ->grantPermission('record content doctor reviews')
      ->save();
    $this->viewer->save();
    $this->assertFalse($this->container->get('module_handler')->moduleExists('mcp_sentinel'));
    $this->asReviewer();
  }

  /**
   * Restores the viewer after a container rebuild.
   */
  private function asReviewer(): void {
    $this->container->get('current_user')->setAccount($this->viewer);
  }

  /**
   * Adds a reference or text field.
   */
  private function field(string $type, string $bundle, string $name, ?string $target = NULL): void {
    $kind = match ($target) {
      NULL => 'text_long',
      'paragraph' => 'entity_reference_revisions',
      default => 'entity_reference',
    };
    $storage = FieldStorageConfig::loadByName($type, $name) ?? FieldStorageConfig::create([
      'entity_type' => $type,
      'field_name' => $name,
      'type' => $kind,
      'settings' => $target ? ['target_type' => $target] : [],
      'translatable' => $target === NULL,
    ]);
    if ($storage->isNew()) {
      $storage->save();
    }
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => $bundle,
      'label' => $name,
      'translatable' => $target === NULL,
    ])->save();
  }

  /**
   * Saves two layers of translated Paragraphs referencing a reusable block.
   */
  private function host(string $type, BlockContent $block): NodeInterface {
    $inner = Paragraph::create(['type' => 'detail', 'langcode' => 'en', 'field_shared' => [$block]]);
    $inner->addTranslation('fr', ['status' => 1]);
    $inner->save();
    $outer = Paragraph::create(['type' => 'section', 'langcode' => 'en', 'field_inner' => [$inner]]);
    $outer->addTranslation('fr', ['status' => 1]);
    $outer->save();
    $node = Node::create([
      'type' => $type,
      'langcode' => 'en',
      'title' => 'English ' . $type,
      'field_sections' => [$outer],
      'status' => 1,
    ]);
    $node->addTranslation('fr', ['title' => 'French ' . $type, 'status' => 1]);
    $node->save();
    return Node::load($node->id());
  }

  /**
   * Checks each host before and after correcting the shared translation.
   */
  public function testTranslatedUsage(): void {
    foreach (['paragraphs', 'entity_usage'] as $module) {
      if (!$this->container->get('extension.list.module')->exists($module)) {
        $this->markTestSkipped('Requires Paragraphs and Entity Usage.');
      }
    }
    $this->container->get('module_installer')->install(['paragraphs', 'entity_usage']);
    $this->asReviewer();
    Role::load('reader')->grantPermission('access entity usage statistics')->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $this->field('block_content', 'basic', 'field_copy');
    ParagraphsType::create(['id' => 'detail', 'label' => 'Detail'])->save();
    ParagraphsType::create(['id' => 'section', 'label' => 'Section'])->save();
    $this->field('paragraph', 'detail', 'field_shared', 'block_content');
    $this->field('paragraph', 'section', 'field_inner', 'paragraph');
    $this->field('node', 'article', 'field_sections', 'paragraph');
    $block = BlockContent::create(['type' => 'basic', 'info' => 'Shared', 'langcode' => 'en', 'status' => 1]);
    $block->addTranslation('fr', ['info' => 'Partagé', 'field_copy' => ['value' => '<img>'], 'status' => 1]);
    $block->save();
    $inspector = $this->container->get(Inspector::class);
    $pages = [];
    for ($i = 0; $i < 60; $i++) {
      $pages[] = $this->host('article', $block);
    }
    $found = 0;
    $largest_sample = 0;
    foreach ($pages as $page) {
      $this->assertSame([], $inspector->review($page));
      $hosts = [];
      $matches = $inspector->review($page->getTranslation('fr'), $limited, $hosts);
      $this->assertFalse($limited);
      $this->assertCount(1, $matches);
      $this->assertCount(3, $matches[0]['trail']);
      $this->assertLessThanOrEqual(5, count($hosts));
      $this->assertArrayNotHasKey($page->id(), $hosts);
      $largest_sample = max($largest_sample, count($hosts));
      $found += count($matches);
    }
    $this->assertSame(60, $found);
    $this->assertGreaterThan(0, $largest_sample);
    $block_rows = iterator_to_array($inspector->inventory(['block_content']), FALSE);
    $this->assertCount(1, $block_rows);
    $this->assertSame('fr', $block_rows[0]['language']);
    $this->assertSame([], iterator_to_array($inspector->inventory(['node']), FALSE));
    $block->getTranslation('fr')->set('field_copy', ['value' => 'Texte sans image']);
    $block->save();
    $this->container->get('entity.memory_cache')->deleteAll();
    foreach ($pages as $page) {
      $fresh = Node::load($page->id());
      $this->assertSame([], $inspector->review($fresh->getTranslation('fr')));
    }
  }

}
