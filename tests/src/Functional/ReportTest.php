<?php

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\Markup;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;

/**
 * Verifies report access and inspection of stored values without rendering.
 *
 * @group content_doctor
 */
#[\PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses]
final class ReportTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Opens each matching language directly and omits a withdrawn translation.
   */
  public function testLanguageLinks(): void {
    $this->container->get('module_installer')->install(['language']);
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
    $values = ['status' => 1, 'field_copy' => ['value' => '<img><img>']];
    $node = $this->drupalCreateNode(['type' => 'article', 'langcode' => 'en', 'title' => 'River'] + $values);
    $node->addTranslation('fr', ['title' => 'Fleuve'] + $values);
    $node->save();
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path, ['query' => ['rule' => 'alternative', 'severity' => 'medium']]);
    $assert = $this->assertSession();
    $assert->linkExists('Review River (English)');
    $assert->linkExists('Review Fleuve (French)');
    $this->clickLink('Review Fleuve (French)');
    $assert->elementExists('xpath', '//h2[normalize-space(.)="Fleuve"]');
    $this->clickLink('Back to Content Doctor');
    $assert->fieldValueEquals('rule', 'alternative');
    $assert->fieldValueEquals('severity', 'medium');
    $node->getTranslation('fr')->setUnpublished()->save();
    $this->drupalGet($path);
    $assert->linkExists('Review River');
    $assert->responseNotContains('Fleuve');
    $assert->responseNotContains('translation=fr');
  }

  /**
   * Checks the published report, private revision inventory and safe output.
   */
  public function testReport(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    // The default body type varies across core versions.
    $type = $this->container->get('entity_field.manager')->getFieldStorageDefinitions('node')['body']->getType();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_details',
      'entity_type' => 'node',
      'type' => $type,
      'cardinality' => 2,
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article'])->save();
    $value = '<script>private_marker</script><img src="http://example.com/x">';
    $styled = '<p style="color: red">Example</p>';
    $details = $type === 'text_with_summary'
      ? [['value' => $value, 'summary' => $styled]]
      : [['value' => $value], ['value' => $styled]];
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Trail map',
      'status' => 1,
      'field_details' => $details,
    ]);
    $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Unpublished report',
      'status' => 0,
      'body' => ['value' => $value],
    ]);
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(403);
    $this->drupalGet($path . '/' . $node->id());
    $assert->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $this->drupalGet($path);
    $assert->statusCodeEquals(200);
    $assert->pageTextNotContains('Unpublished report');
    $assert->elementTextContains('css', 'table tbody', 'Missing image alternative');
    $assert->elementTextContains('css', 'table tbody', 'Styles');
    $assert->responseNotContains('private_marker');
    $this->submitForm(['rule' => 'iframe'], 'Run diagnostics');
    $assert->linkNotExists('Review Trail map');
    $this->clickLink('Reset');
    $this->submitForm(['revision' => (string) $node->getRevisionId(), 'severity' => 'high'], 'Run diagnostics');
    $assert->elementTextContains('css', 'table tbody', 'High');
    $assert->elementTextNotContains('css', 'table tbody', 'Styles');
    $this->clickLink('Review Trail map');
    $assert->pageTextContains('Revision ' . $node->getRevisionId());
    $assert->responseNotContains('private_marker');
    $assert->pageTextContains('Move the behavior to a reviewed library.');
    $assert->buttonNotExists('Save unpublished draft');
    $assert->linkNotExists('Edit content');
    $this->clickLink('Back to Content Doctor');
    $assert->fieldValueEquals('revision', (string) $node->getRevisionId());
    $revision = $node->getRevisionId();
    $node = $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id());
    $this->assertEquals($revision, $node->getRevisionId());
    $node->setNewRevision(TRUE);
    $node->set('field_details', ['value' => 'Reviewed']);
    $node->save();
    $this->drupalGet($path, ['query' => ['revision' => $revision]]);
    $assert->linkNotExists('Review Trail map');
    $this->drupalGet($path . '/' . $node->id(), ['query' => ['revision' => $revision]]);
    $assert->pageTextContains('This revision is unavailable.');
    $inspector = $this->container->get(Inspector::class);
    $this->assertCount(1, iterator_to_array($inspector->inventory(['node']), FALSE));
    $history = iterator_to_array($inspector->inventory(['node'], TRUE), FALSE);
    $this->assertCount(3, $history);
    $this->assertStringNotContainsString('private_marker', json_encode($history, JSON_THROW_ON_ERROR));
    $this->assertContains(hash('sha256', $value), array_column($history, 'sha256'));
    // Cross a full batch and check that multiple revisions are not lost.
    for ($index = 0; $index < 50; $index++) {
      $this->drupalCreateNode([
        'type' => 'article',
        'title' => 'Route ' . $index,
        'status' => 1,
        'body' => ['value' => '<iframe></iframe>'],
      ]);
    }
    $current = iterator_to_array($inspector->inventory(['node']));
    $this->assertCount(51, $current);
    $this->assertCount(51, array_unique(array_column($current, 'id')));
    $this->assertCount(53, iterator_to_array($inspector->inventory(['node'], TRUE)));
    // Stop in the second batch and resume from the last completed one.
    foreach ([FALSE, TRUE] as $history) {
      $full = array_column(iterator_to_array($inspector->inventory(['node'], $history)), 'revision');
      $last = 0;
      $progress = function (string $type, int $id) use (&$last): void {
        $last = $id;
      };
      $partial = [];
      foreach ($inspector->inventory(['node'], $history, 0, $progress) as $row) {
        $partial[] = $row['revision'];
        if ($last) {
          break;
        }
      }
      $this->assertGreaterThan(0, $last);
      $rest = array_column(iterator_to_array($inspector->inventory(['node'], $history, $last)), 'revision');
      $this->assertNotEmpty($rest);
      $this->assertEqualsCanonicalizing(array_unique($full), array_unique([...$partial, ...$rest]));
      $this->assertSame([], array_intersect(array_slice($partial, 0, -1), $rest));
    }
    $this->drupalGet($path, ['query' => ['rule' => 'iframe', 'title' => 'Route']]);
    $assert->linkExists('Review Route 49');
    $this->clickLink('Next page');
    $assert->linkExists('Review Route 0');
    $assert->fieldValueEquals('rule', 'iframe');
    $this->clickLink('Review Route 0');
    $this->clickLink('Back to Content Doctor');
    $assert->linkExists('Review Route 0');
    $this->assertNull(Markup::extract('<iframe srcdoc="a"></iframe>'));
  }

  /**
   * Keeps unpublished translations off the report even with view unpublished.
   */
  public function testUnpublishedTranslationsStayHidden(): void {
    $this->container->get('module_installer')->install(['language']);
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
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'article',
      'label' => 'Copy',
      'translatable' => TRUE,
    ])->save();
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'view own unpublished content',
    ]);
    $values = [
      'uid' => $reviewer->id(),
      'status' => 1,
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ];
    $node = $this->drupalCreateNode(['type' => 'article', 'langcode' => 'en', 'title' => 'River'] + $values);
    $node->addTranslation('fr', ['title' => 'Fleuve', 'status' => 0] + $values);
    $node->save();
    $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Draft only',
      'status' => 0,
      'uid' => $reviewer->id(),
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ]);
    $this->drupalLogin($reviewer);
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->linkExists('Review River');
    $assert->pageTextNotContains('Fleuve');
    $assert->pageTextNotContains('Draft only');
    $assert->responseNotContains('private_marker');
    $this->drupalGet($path . '/' . $node->id(), ['query' => ['translation' => 'fr']]);
    $assert->pageTextContains('unavailable');
    $assert->buttonNotExists('Save unpublished draft');
    $inspector = $this->container->get(Inspector::class);
    $this->assertSame([], $inspector->inspect($node->getTranslation('fr')));
    $inventory = iterator_to_array($inspector->inventory(['node']), FALSE);
    $this->assertContains((int) $node->id(), array_map('intval', array_column($inventory, 'id')));
    $this->assertContains('fr', array_column($inventory, 'language'));
    $this->assertStringNotContainsString('private_marker', json_encode($inventory, JSON_THROW_ON_ERROR));
  }

  /**
   * Reviews published translations without displaying the unpublished source.
   */
  public function testPublishedTranslationsWithoutSource(): void {
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    ConfigurableLanguage::createFromLangcode('es')->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    $values = ['body' => ['value' => '<img>'], 'status' => 1];
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'langcode' => 'en',
      'title' => 'Hidden source',
      'status' => 0,
    ] + $values);
    $node->addTranslation('fr', ['title' => 'Fleuve'] + $values);
    $node->addTranslation('es', ['title' => 'Rio'] + $values);
    $node->save();
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->linkExists('Review Fleuve (French)');
    $assert->linkExists('Review Rio (Spanish)');
    $assert->responseNotContains('Hidden source');
    $this->clickLink('Review Fleuve (French)');
    $assert->statusCodeEquals(200);
    $assert->elementExists('xpath', '//h2[normalize-space(.)="Fleuve"]');
    $assert->responseNotContains('Hidden source');
    $this->clickLink('Review Spanish');
    $assert->elementExists('xpath', '//h2[normalize-space(.)="Rio"]');
    $this->drupalGet($path . '/' . $node->id(), ['query' => ['translation' => 'en']]);
    $assert->statusCodeEquals(403);
    $assert->responseNotContains('Hidden source');
  }

  /**
   * Applies publication to the matching title before counting and paging.
   */
  public function testPublishedTitlePager(): void {
    $this->container->get('module_installer')->install(['language']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'view own unpublished content',
    ]);
    $values = [
      'type' => 'article',
      'uid' => $reviewer->id(),
      'langcode' => 'en',
      'body' => ['value' => '<img>'],
    ];
    $this->drupalCreateNode(['title' => 'Route published', 'status' => 1] + $values);
    $node = $this->drupalCreateNode(['title' => 'Other article', 'status' => 1] + $values);
    $node->addTranslation('fr', ['title' => 'Route hidden', 'status' => 0]);
    $node->save();
    for ($i = 0; $i < 25; $i++) {
      $this->drupalCreateNode(['title' => 'Route draft ' . $i, 'status' => 0] + $values);
    }
    $this->drupalLogin($reviewer);
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path, ['query' => ['title' => 'Route']]);
    $assert = $this->assertSession();
    $assert->pageTextContains('Checked on this page: 1. Matching items: 1.');
    $assert->linkExists('Review Route published');
    $assert->linkNotExists('Review Other article');
    $assert->linkNotExists('Next page');
    $this->drupalGet($path, ['query' => ['title' => 'Route hidden']]);
    $assert->pageTextContains('Checked on this page: 0. Matching items: 0.');
    $assert->linkNotExists('Review Other article');
  }

  /**
   * Rechecks access without a cache rebuild and keeps Help from saving content.
   */
  public function testHelpAndPermissionChange(): void {
    $this->container->get('module_installer')->install(['help']);
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Trail map',
      'status' => 1,
      'body' => ['value' => '<img>'],
    ]);
    $revision = $node->getRevisionId();
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'access help pages',
    ]);
    $other = $this->drupalCreateUser(['access content']);
    $this->drupalLogin($reviewer);
    $path = 'admin/content/content-doctor';
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->linkExists('Review Trail map');
    $this->drupalGet('admin/help/content_doctor');
    $assert->statusCodeEquals(200);
    $assert->linkExists('Reviewing stored content safely');
    $this->drupalGet('admin/help/topic/content_doctor.setup');
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Running diagnostics leaves your content unchanged');
    $assert->pageTextContains('never saves a correction');
    $assert->pageTextContains('Approval never publishes');
    $this->drupalGet($path . '/' . $node->id());
    $assert->buttonNotExists('Save unpublished draft');
    $this->drupalLogout();
    $this->drupalLogin($other);
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalLogout();
    $this->drupalLogin($reviewer);
    $roles = $reviewer->getRoles(TRUE);
    $role = Role::load(reset($roles));
    $role->revokePermission('review content doctor findings')->save();
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalGet($path . '/' . $node->id());
    $assert->statusCodeEquals(403);
    $this->assertEquals($revision, $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id())->getRevisionId());
  }

  /**
   * Pages 26 matching nodes at 25 per page and keeps the finding filter.
   */
  public function testPagerKeepsFiltersAcrossPages(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    for ($index = 0; $index < 26; $index++) {
      $this->drupalCreateNode([
        'type' => 'article',
        'title' => sprintf('Corpus %02d', $index),
        'status' => 1,
        'body' => ['value' => '<script>private_marker</script>'],
      ]);
    }
    $this->drupalLogin($this->drupalCreateUser(['access content', 'review content doctor findings']));
    $this->drupalGet('admin/content/content-doctor', ['query' => ['rule' => 'script']]);
    $assert = $this->assertSession();
    $assert->pageTextContains('Page 1 of 2');
    $assert->linkExists('Next page');
    $assert->linkNotExists('Previous page');
    $assert->elementsCount('css', '.content-doctor-results tbody tr', 25);
    $assert->responseNotContains('private_marker');
    $this->clickLink('Next page');
    $assert->pageTextContains('Page 2 of 2');
    $assert->linkExists('Previous page');
    $assert->linkNotExists('Next page');
    $assert->elementsCount('css', '.content-doctor-results tbody tr', 1);
    $assert->fieldValueEquals('rule', 'script');
    $assert->linkExists('Review Corpus 00');
    $this->clickLink('Previous page');
    $assert->pageTextContains('Page 1 of 2');
    $assert->linkExists('Review Corpus 25');
    $assert->linkNotExists('Review Corpus 00');
  }

}
