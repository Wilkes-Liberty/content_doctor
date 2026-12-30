<?php

declare(strict_types=1);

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
 * Checks revision history after an editor restores a converted page.
 *
 * @group content_doctor
 */
#[\PHPUnit\Framework\Attributes\Group('content_doctor')]
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class RollbackTest extends BrowserTestBase {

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
   * Leaves a preview, publishes a reviewed draft and restores the old revision.
   */
  public function testRevertPublishedConversion(): void {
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
    $assert->pageTextContains('matches exactly one approved item');
    $report = 'admin/content/content-doctor';
    $this->drupalGet($report);
    $this->submitForm(['embedded' => 'manual'], 'Run diagnostics');
    $assert->linkExists('Review Cycle routes');
    $assert->responseNotContains($id);
    $this->submitForm(['embedded' => 'preview'], 'Run diagnostics');
    $assert->linkNotExists('Review Cycle routes');
    $catalog = [$id => ['kind' => 'map', 'name' => 'Cycle network']];
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $this->drupalGet($report, ['query' => ['embedded' => 'manual']]);
    $assert->linkNotExists('Review Cycle routes');
    $this->submitForm(['embedded' => 'preview'], 'Run diagnostics');
    $assert->responseNotContains($id);
    $assert->pageTextNotContains('Cycle network');
    $this->clickLink('Review Cycle routes');
    $assert->pageTextContains('Cycle network');
    $assert->pageTextNotContains('Manual review');
    $assert->elementsCount('css', '.content-doctor-comparison > div', 2);
    $assert->elementNotExists('css', '.content-doctor-comparison iframe');
    $assert->linkExists('Open published page (new tab)');
    $assert->buttonNotExists('Save unpublished draft');
    $description = 'The cycle route follows the river.';
    $this->submitForm(['alternative' => $description], 'Preview replacement');
    $this->clickLink('Back to Content Doctor');
    $assert->fieldValueEquals('embedded', 'preview');
    $nodes = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($node->getRevisionId(), $nodes->getLatestRevisionId($node->id()));
    $this->drupalGet($path);
    $this->submitForm(['alternative' => $description], 'Preview replacement');
    $this->submitForm([], 'Save unpublished draft');
    $assert->pageTextContains('Unpublished draft saved.');
    $this->drupalGet($report, ['query' => ['embedded' => 'preview']]);
    $assert->linkNotExists('Review Cycle routes');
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
    $original_revision = $published->getRevisionId();
    $draft_revision = $draft->getRevisionId();
    $draft->setNewRevision(TRUE);
    $draft->set('moderation_state', 'published')->save();
    $nodes->resetCache();
    $promoted = $nodes->loadUnchanged($node->id());
    $this->assertTrue($promoted->isPublished());
    $this->assertSame('arcgis_item/' . $id, $promoted->get('field_map')->value);
    $older = $nodes->loadRevision($original_revision);
    $this->assertInstanceOf(NodeInterface::class, $older);
    $older->setNewRevision(TRUE);
    $older->setRevisionLogMessage('Revert to the reviewed source.');
    $older->set('moderation_state', 'published')->save();
    $nodes->resetCache();
    $restored = $nodes->loadUnchanged($node->id());
    $this->assertGreaterThan($promoted->getRevisionId(), $restored->getRevisionId());
    $this->assertSame($html, $restored->get('body')->value);
    $this->assertTrue($restored->get('field_map')->isEmpty());
    $this->assertSame('/routes', $this->container->get('path_alias.manager')->getAliasByPath('/node/' . $node->id()));
    $preserved = $nodes->loadRevision($draft_revision);
    $this->assertInstanceOf(NodeInterface::class, $preserved);
    $this->assertSame('arcgis_item/' . $id, $preserved->get('field_map')->value);
    $this->drupalGet($path);
    $assert->buttonExists('Preview replacement');
  }

}
