<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_doctor\Form\Report;
use Drupal\content_doctor\Form\Review;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\Core\Form\FormState;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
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
 * Checks optional field restrictions and translated usage discovery.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class AccessPolicyTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'language', 'file', 'node',
    'block', 'block_content', 'content_doctor',
  ];

  /**
   * Ordinary reviewer with no connector or administrative privileges.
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
    foreach (['article', 'related'] as $type) {
      NodeType::create(['type' => $type, 'name' => $type])->save();
    }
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
   * Asserts the report still works without any optional extension.
   */
  public function testReportAccess(): void {
    $this->field('node', 'article', 'field_copy');
    $node = Node::create([
      'type' => 'article',
      'title' => 'Confidential title',
      'status' => 1,
      'field_copy' => ['value' => '<img>'],
    ]);
    $node->save();
    $report = fn() => Report::create($this->container)->buildForm([], new FormState());
    $review = fn() => Review::create($this->container)->buildForm([], new FormState(), $node);
    $assertInventory = function (int $expected): void {
      $items = $this->container->get(Inspector::class)->inventory(['node']);
      $this->assertCount($expected, iterator_to_array($items));
    };
    $this->assertCount(1, $report()['results']['#rows']);
    $this->assertCount(1, $review()['findings']['#rows']);
    $assertInventory(1);
    if (!$this->container->get('extension.list.module')->exists('field_guard')) {
      return;
    }
    $this->container->get('module_installer')->install(['field_guard']);
    $this->asReviewer();
    $guard = $this->config('field_guard.settings');
    $protect = static fn(string $name) => $guard->set('protected', ['node' => ['article' => [$name => ['view' => 'approve content doctor reviews']]]])->save();
    $stamp = $review()['record']['review_stamp']['#default_value'];
    $protect('title');
    $this->assertFalse($node->get('title')->access('view'));
    $this->assertEmpty($report()['results']['#rows']);
    $this->assertFalse($report()['filters']['title']['#access']);
    $this->assertArrayHasKey('unavailable', $review());
    $this->assertFalse($this->container->get(ReviewLog::class)->record((int) $node->id(), 'en', 'claim', $stamp));
    // An explicit grant reveals this one title. The cross-bundle filter
    // still cannot use a protected field without an entity context.
    $role = Role::load('reader');
    $role->grantPermission('approve content doctor reviews')->save();
    $query = $this->container->get('request_stack')->getCurrentRequest()->query;
    $query->set('title', 'Never matches this title');
    $filtered = $report();
    $this->assertFalse($filtered['filters']['title']['#access']);
    $this->assertCount(1, $filtered['results']['#rows']);
    $link = $filtered['results']['#rows'][0][0]['data']['#url'];
    $this->assertArrayNotHasKey('title', $link->getOption('query'));
    $query->remove('title');
    $role->revokePermission('approve content doctor reviews')->save();
    $this->assertEmpty($report()['results']['#rows']);
    $protect('langcode');
    $assertInventory(0);
    $this->assertArrayHasKey('unavailable', $review());
    $protect('vid');
    $this->assertFalse($report()['filters']['revision']['#access']);
    $this->assertArrayHasKey('unavailable', $review());
    $assertInventory(0);
    $protect('field_copy');
    $assertInventory(0);
    $this->assertEmpty($review()['findings']['#rows']);
    $role->grantPermission('approve content doctor reviews')->save();
    $this->assertCount(1, $review()['findings']['#rows']);
    $assertInventory(1);
    $role->revokePermission('approve content doctor reviews')->save();
    $assertInventory(0);
    $this->container->get('module_installer')->uninstall(['field_guard']);
    $this->asReviewer();
    $this->assertCount(1, $report()['results']['#rows']);
    $assertInventory(1);
  }

  /**
   * Applies the field restriction in addition to overrides UI access.
   */
  public function testGuardedLayout(): void {
    if (!$this->container->get('extension.list.module')->exists('field_guard')) {
      $this->markTestSkipped('Requires Field Guard.');
    }
    $this->container->get('module_installer')->install(['layout_builder', 'field_guard']);
    $this->asReviewer();
    Role::load('reader')->grantPermission('configure any layout')->grantPermission('edit any article content')->save();
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $this->field('block_content', 'basic', 'field_copy');
    $block = BlockContent::create([
      'type' => 'basic',
      'info' => 'Details',
      'status' => 1,
      'field_copy' => ['value' => '<img>'],
    ]);
    $block->save();
    LayoutBuilderEntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'article',
      'mode' => 'default',
      'status' => TRUE,
    ])->enableLayoutBuilder()->setOverridable()->save();
    $node = Node::create(['type' => 'article', 'title' => 'Layout', 'status' => 1]);
    $section = new Section('layout_onecol');
    $configuration = ['id' => 'block_content:' . $block->uuid()];
    $section->appendComponent(new SectionComponent($this->container->get('uuid')->generate(), 'content', $configuration));
    $node->set('layout_builder__layout', [['section' => $section]])->save();
    $inspector = $this->container->get(Inspector::class);
    $this->assertCount(1, $inspector->review($node));
    $guard = $this->config('field_guard.settings');
    $guard->set('protected', [
      'node' => [
        'article' => [
          'layout_builder__layout' => ['view' => 'approve content doctor reviews'],
        ],
      ],
    ])->save();
    $this->assertSame([], $inspector->review($node));
    $guard->set('protected', [])->save();
    $this->assertCount(1, $inspector->review($node));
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
   * Uses real tracking on save, then rechecks current fields and grants.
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
    $this->field('node', 'related', 'field_sections', 'paragraph');
    $block = BlockContent::create(['type' => 'basic', 'info' => 'Shared', 'langcode' => 'en', 'status' => 1]);
    $block->addTranslation('fr', ['info' => 'Partagé', 'field_copy' => ['value' => '<img>'], 'status' => 1]);
    $block->save();
    $first = $this->host('article', $block);
    $other = $this->host('related', $block);
    $usage = $this->container->get('entity_usage.usage');
    $rows = $usage->listSources($block, FALSE, 5);
    $this->assertContains('fr', array_column($rows, 'source_langcode'));
    $translation = $first->getTranslation('fr');
    $read = function () use ($translation): array {
      $hosts = [];
      $results = $this->container->get(Inspector::class)->review($translation, $limited, $hosts);
      return [$results, $hosts];
    };
    [$rows, $hosts] = $read();
    $this->assertCount(1, $rows);
    $this->assertCount(3, $rows[0]['trail']);
    $this->assertSame([(int) $other->id()], array_keys($hosts));
    $this->assertSame('French related', current($hosts)->label());
    $review = Review::create($this->container)->buildForm([], new FormState(), $translation);
    $link = $review['hosts']['#items'][0];
    $this->assertSame('Review French related', (string) $link['#title']);
    $this->assertSame($other->id(), $link['#url']->getRouteParameters()['candidate']);
    $this->assertSame(['translation' => 'fr', 'revision' => $other->getRevisionId()], $link['#url']->getOption('query'));
    $role = Role::load('reader');
    $role->revokePermission('access entity usage statistics')->save();
    [$rows, $hosts] = $read();
    $this->assertCount(1, $rows);
    $this->assertSame([], $hosts);
    $role->grantPermission('access entity usage statistics')->save();
    [$rows, $hosts] = $read();
    $this->assertCount(1, $rows);
    $this->assertCount(1, $hosts);
    $this->assertSame([], $this->container->get(Inspector::class)->review($first));
    if ($this->container->get('extension.list.module')->exists('field_guard')) {
      $this->container->get('module_installer')->install(['field_guard']);
      $this->asReviewer();
      $guard = $this->config('field_guard.settings');
      foreach (['field_sections', 'title'] as $name) {
        $guard->set('protected', ['node' => ['related' => [$name => ['view' => 'approve content doctor reviews']]]])->save();
        [$rows, $hosts] = $read();
        $this->assertCount(1, $rows);
        $this->assertSame([], $hosts);
      }
      $guard->set('protected', ['paragraph' => ['section' => ['field_inner' => ['view' => 'approve content doctor reviews']]]])->save();
      [$rows, $hosts] = $read();
      $this->assertSame([], $rows);
      $this->assertSame([], $hosts);
      $guard->set('protected', [])->save();
      [$rows, $hosts] = $read();
      $this->assertCount(1, $rows);
      $this->assertCount(1, $hosts);
    }
    // The published host remains reviewable when its source is withdrawn.
    $other->setUnpublished()->save();
    [$rows, $hosts] = $read();
    $this->assertSame([(int) $other->id()], array_keys($hosts));
    $this->assertSame('French related', current($hosts)->label());
    $other->getTranslation('fr')->setUnpublished()->save();
    [$rows, $hosts] = $read();
    $this->assertCount(1, $rows);
    $this->assertSame([], $hosts);
    $this->container->get('module_installer')->uninstall(['entity_usage']);
    $this->asReviewer();
    [$rows, $hosts] = $read();
    $this->assertCount(1, $rows);
    $this->assertSame([], $hosts);
  }

}
