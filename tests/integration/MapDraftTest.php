<?php

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\Component\Serialization\Yaml;
use Drupal\content_doctor\Conversion;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\node\NodeInterface;
use Drupal\Tests\BrowserTestBase;
use Drupal\workflows\Entity\Workflow;

/**
 * Exercises the optional integrations with both provider projects installed.
 *
 * @group content_doctor
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class MapDraftTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'block',
    'content_moderation',
    'content_doctor',
    'visualizations',
    'arcgis',
    'path',
  ];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Tests approval, preview, draft isolation and duplicate prevention.
   */
  public function testDraft(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'guide']);
    FilterFormat::create(['format' => 'legacy', 'name' => 'Legacy'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_map',
      'entity_type' => 'node',
      'type' => 'visualization',
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'guide', 'label' => 'Map'])->save();
    $guarded = $this->container->get('extension.list.module')->exists('field_guard');
    if ($guarded) {
      $this->container->get('module_installer')->install(['field_guard']);
      $storage = FieldStorageConfig::create([
        'field_name' => 'field_notes',
        'entity_type' => 'node',
        'type' => 'text_long',
      ]);
      $storage->save();
      FieldConfig::create(['field_storage' => $storage, 'bundle' => 'guide', 'label' => 'Notes'])->save();
    }
    $workflow = Yaml::decode(file_get_contents(DRUPAL_ROOT . '/core/profiles/standard/config/optional/workflows.workflow.editorial.yml'));
    $workflow['type_settings']['entity_types']['node'] = ['guide'];
    Workflow::create($workflow)->save();
    $id = str_repeat('b', 32);
    $html = '<iframe src="https://www.arcgis.com/apps/mapviewer/index.html?webmap=' . $id . '" frameborder="0"></iframe>';
    $node = $this->drupalCreateNode([
      'title' => 'Cycle routes',
      'type' => 'guide',
      'body' => ['value' => $html, 'format' => 'legacy'],
      'moderation_state' => 'published',
      'path' => ['alias' => '/routes'],
    ]);
    $original = $node->toUrl()->toString();
    $this->drupalLogin($this->drupalCreateUser([], NULL, TRUE));
    $path = 'admin/content/content-doctor/' . $node->id();
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->buttonNotExists('Preview replacement');
    $catalog = [$id => ['kind' => 'map', 'name' => 'Cycle network']];
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $this->drupalGet($path);
    $assert->pageTextContains('Cycle network');
    $assert->elementsCount('css', '.content-doctor-comparison > div', 2);
    $assert->elementNotExists('css', '.content-doctor-comparison iframe');
    $assert->linkExists('Open published page (new tab)');
    $assert->buttonNotExists('Save unpublished draft');
    $description = 'The cycle route follows the river.';
    if ($guarded) {
      // An empty hidden field must be indistinguishable from one with code.
      // Even an administrator needs an explicit grant from a non-admin role.
      $guard = $this->config('field_guard.settings');
      foreach (['field_notes', 'field_map', 'body', 'title'] as $name) {
        $guard->set('protected', ['node' => ['guide' => [$name => ['view' => 'approve content doctor reviews']]]])->save();
        $this->drupalGet($path);
        $assert->buttonNotExists('Preview replacement');
        $assert->pageTextNotContains('Cycle network');
      }
      $guard->set('protected', [])->save();
      $this->drupalGet($path);
      $this->submitForm(['alternative' => $description], 'Preview replacement');
      $assert->buttonExists('Save unpublished draft');
      $guard->set('protected', ['node' => ['guide' => ['field_notes' => ['view' => 'approve content doctor reviews']]]])->save();
      $this->submitForm([], 'Save unpublished draft');
      $nodes = $this->container->get('entity_type.manager')->getStorage('node');
      $this->assertEquals($node->getRevisionId(), $nodes->getLatestRevisionId($node->id()));
      $guard->set('protected', [])->save();
      $this->drupalGet($path);
    }
    // A renamed approval requires a fresh comparison, even with the same ID.
    $renamed = $catalog;
    $renamed[$id]['name'] = 'Revised network';
    $this->config('arcgis.settings')->set('catalog', $renamed)->save();
    $this->submitForm(['alternative' => $description], 'Preview replacement');
    $assert->buttonNotExists('Save unpublished draft');
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $this->drupalGet($path);
    $this->submitForm(['alternative' => $description], 'Preview replacement');
    $assert->elementExists('css', '.content-doctor-comparison figure[data-arcgis-auto="0"]');
    $assert->elementTextContains('css', '.content-doctor-comparison', $description);
    $this->submitForm([], 'Revise description');
    $assert->fieldValueEquals('alternative', $description);
    $this->submitForm([], 'Preview replacement');
    $this->config('arcgis.settings')->set('catalog', [])->save();
    $this->submitForm([], 'Save unpublished draft');
    $nodes = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($node->getRevisionId(), $nodes->getLatestRevisionId($node->id()));
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $this->drupalGet($path);
    $this->submitForm(['alternative' => $description], 'Preview replacement');
    $this->submitForm([], 'Save unpublished draft');
    $assert->pageTextContains('Unpublished draft saved.');
    $nodes->resetCache();
    $published = $nodes->loadUnchanged($node->id());
    $draft = $nodes->loadRevision($nodes->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertFalse($draft->isPublished());
    $this->assertSame($html, $published->get('body')->getValue()[0]['value']);
    $this->assertSame('/routes', $this->container->get('path_alias.manager')->getAliasByPath('/node/' . $node->id()));
    $this->assertSame($original, $published->toUrl()->toString());
    $this->assertSame('arcgis_item/' . $id, $draft->get('field_map')->getValue()[0]['value']);
    $this->assertStringNotContainsString('<iframe', $draft->get('body')->getValue()[0]['value']);
    $this->assertNull($this->container->get(Conversion::class)->plan($published));
    $this->drupalGet($path);
    $assert->buttonNotExists('Preview replacement');
  }

}
