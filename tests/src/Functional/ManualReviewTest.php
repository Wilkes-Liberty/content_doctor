<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\media\Entity\Media;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks manual review advice with and without reusable Media types.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class ManualReviewTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
  }

  /**
   * Ordinary findings and embedded resources need different next steps.
   */
  public function testManualGuidance(): void {
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'status' => 1,
      'body' => ['value' => '<img src="/picture.png">'],
    ]);
    $path = 'admin/content/content-doctor/' . $node->id();
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Missing image alternative');
    $assert->pageTextNotContains('Visualization field');
    $assert->pageTextContains('Share the locations and recommendations with the content owner.');
    $assert->linkNotExists('Edit content');

    $storage = FieldStorageConfig::create([
      'field_name' => 'field_resource',
      'entity_type' => 'node',
      'type' => 'text_long',
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article', 'label' => 'Resource'])->save();
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'status' => 1,
      'body' => ['value' => '<object data="/private-marker.obj"></object>'],
      'field_resource' => ['value' => '<embed src="/private-marker.stl">'],
    ]);
    $path = 'admin/content/content-doctor/' . $node->id();
    $this->drupalGet('admin/content/content-doctor');
    $assert->optionNotExists('embedded', 'preview');
    $this->submitForm(['embedded' => 'all'], 'Run diagnostics');
    $assert->elementsCount('css', '.content-doctor-results tbody tr', 1);
    $assert->responseNotContains('private-marker');
    $assert->elementTextNotContains('css', '.content-doctor-results', 'Missing image alternative');
    $this->drupalGet($path);
    $assert->pageTextContains('Review each location separately.');
    $assert->responseNotContains('private-marker');
    $assert->pageTextNotContains('Replacing an embedded 3D viewer?');
    $assert->buttonNotExists('Preview replacement');

    $node->set('field_resource', [])->set('body', ['value' => '<iframe src="/private-marker"></iframe>'])->save();
    $this->drupalGet($path);
    $assert->pageTextNotContains('Review each location separately.');
    $assert->pageTextContains('Check the original viewer with the content owner');
    $assert->responseNotContains('private-marker');
    $assert->elementNotExists('css', 'iframe, object, embed');
    $assert->buttonNotExists('Save unpublished draft');

    $node->set('body', ['value' => 'Plain text.'])->save();
    $this->drupalGet($path);
    $assert->pageTextNotContains('Manual review');
    $assert->pageTextContains('No current findings');
  }

  /**
   * Creation links require the bundle and the relevant editorial permissions.
   */
  public function testOptionalMediaActions(): void {
    foreach (['models_3d_library', 'models_3d_scene', 'upload_guard'] as $module) {
      if (!$this->container->get('extension.list.module')->exists($module)) {
        $this->markTestSkipped('Requires 3D Models Library, 3D Model Scenes and Upload Guard.');
      }
    }
    $this->container->get('module_installer')->install(['models_3d_library', 'models_3d_scene']);
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'status' => 1,
      'body' => ['value' => '<object data="/private-marker.obj"></object>'],
    ]);
    $revision = $node->getRevisionId();
    $path = 'admin/content/content-doctor/' . $node->id();
    $permissions = ['access content', 'review content doctor findings'];
    $this->drupalLogin($this->drupalCreateUser([...$permissions, 'create model media']));
    $this->drupalGet($path);
    $this->assertSession()->linkNotExists('Edit content');
    $this->assertSession()->pageTextNotContains('Replacing an embedded 3D viewer?');

    $permissions[] = 'edit any article content';
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->linkExists('Edit content');
    $assert->pageTextNotContains('Replacing an embedded 3D viewer?');

    $permissions[] = 'create model media';
    $permissions[] = 'create model_scene media';
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->drupalGet($path);
    $assert->pageTextContains('Replacing an embedded 3D viewer?');
    $assert->linkByHrefExists('/media/add/model');
    $assert->linkByHrefNotExists('/media/add/model_scene');
    $assert->linkNotExists('Browse Media (opens in a new tab)');
    $assert->pageTextContains('Anyone with the file link can download it');
    $assert->responseNotContains('private-marker');

    $permissions[] = 'assemble 3d scenes';
    $permissions[] = 'access media overview';
    $this->drupalLogin($this->drupalCreateUser($permissions));
    $this->drupalGet($path);
    $assert->linkByHrefExists('/media/add/model_scene');
    $assert->linkExists('Browse Media (opens in a new tab)');
    $assert->pageTextContains('Creating Media leaves this page unchanged.');
    $assert->pageTextContains('Viewers can retrieve hidden parts too.');
    $assert->elementsCount('css', 'details a[target="_blank"][rel="noopener"]', 3);
    $assert->linkExists('Create a 3D model (opens in a new tab)');
    $assert->linkExists('Create a 3D scene (opens in a new tab)');
    $assert->buttonNotExists('Preview replacement');
    $assert->buttonNotExists('Save unpublished draft');
    $this->clickLink('Create a 3D scene (opens in a new tab)');
    $assert->statusCodeEquals(200);
    $assert->buttonExists('Preview parts');
    $this->drupalGet($path);
    $this->clickLink('Create a 3D model (opens in a new tab)');
    $assert->statusCodeEquals(200);
    $assert->fieldExists('name[0][value]');
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($revision, $storage->getLatestRevisionId($node->id()));
    $this->assertCount(0, Media::loadMultiple());
    $node->set('body', ['value' => '<img>'])->save();
    $this->drupalGet($path);
    $assert->pageTextNotContains('Replacing an embedded 3D viewer?');
    $assert->pageTextContains('Use Edit content');
    $assert->pageTextNotContains('Visualization field');
  }

}
