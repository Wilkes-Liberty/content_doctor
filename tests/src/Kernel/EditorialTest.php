<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\block_content\Entity\BlockContent;
use Drupal\block_content\Entity\BlockContentType;
use Drupal\content_doctor\Conversion;
use Drupal\content_doctor\DraftWriter;
use Drupal\content_doctor\Drush\Commands\ContentDoctorCommands;
use Drupal\content_doctor\Form\Report;
use Drupal\content_doctor\Form\Review;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\Core\Database\Database;
use Drupal\Core\Form\FormState;
use Drupal\Core\KeyValueStore\KeyValueStoreExpirableInterface;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\filter\Entity\FilterFormat;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\Tests\content_moderation\Traits\ContentModerationTestTrait;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drush\Commands\DrushCommands;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Exercises translated drafts and bounded inventory using real node revisions.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class EditorialTest extends KernelTestBase {

  use ContentModerationTestTrait;

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'filter', 'text', 'language',
    'content_moderation', 'workflows', 'content_doctor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installEntitySchema('content_moderation_state');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'filter', 'node', 'content_moderation']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    $user = User::create(['name' => 'editor', 'uid' => 1, 'status' => 1]);
    $user->save();
    $this->container->get('current_user')->setAccount($user);
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->addEntityTypeAndBundleToWorkflow($this->createEditorialWorkflow(), 'node', 'article');
    FilterFormat::create(['format' => 'legacy', 'name' => 'Legacy'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_article',
      'entity_type' => 'node',
      'type' => 'text_long',
      'translatable' => TRUE,
    ]);
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'article',
      'label' => 'Article',
      'translatable' => TRUE,
    ])->save();
  }

  /**
   * Creates a published node with matching observations in two translations.
   */
  private function article(): NodeInterface {
    $values = [
      'title' => 'River',
      'moderation_state' => 'published',
      'field_article' => ['value' => '<script>private_marker</script>', 'format' => 'legacy'],
    ];
    $node = Node::create(['type' => 'article', 'langcode' => 'en', 'uid' => 1] + $values);
    $node->addTranslation('fr', ['title' => 'Fleuve'] + $values);
    $node->save();
    return $node;
  }

  /**
   * Checks draft language, unchanged publication and pending revision denial.
   */
  public function testTranslation(): void {
    $node = $this->article();
    $writer = $this->container->get(DraftWriter::class);
    $save = static function (NodeInterface $translation): bool {
      if ($translation->language()->getId() !== 'fr') {
        return FALSE;
      }
      $translation->get('field_article')->first()->set('value', 'Fleuve');
      return TRUE;
    };
    $this->assertFalse($writer->write((int) $node->id(), $save, 'Unavailable translation', 'es'));
    $this->assertTrue($writer->write((int) $node->id(), $save, 'Reviewed translation', 'fr'));
    $this->assertFalse($writer->write((int) $node->id(), $save, 'Duplicate', 'fr'));
    $store = $this->container->get('entity_type.manager')->getStorage('node');
    $published = $store->loadUnchanged($node->id());
    $draft = $store->loadRevision($store->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertEquals($node->getRevisionId(), $published->getRevisionId());
    $this->assertSame('Fleuve', $draft->getTranslation('fr')->get('field_article')->value);
    $this->assertFalse($draft->getTranslation('fr')->isPublished());
    $this->assertSame($node->get('field_article')->value, $draft->get('field_article')->value);
    $this->assertSame($node->get('field_article')->value, $published->getTranslation('fr')->get('field_article')->value);
    $inspector = $this->container->get(Inspector::class);
    $current = iterator_to_array($inspector->inventory(['node']));
    $this->assertCount(2, $current);
    $this->assertEqualsCanonicalizing(['en', 'fr'], array_column($current, 'language'));
    $this->assertStringNotContainsString('private_marker', json_encode($current, JSON_THROW_ON_ERROR));
    $history = iterator_to_array($inspector->inventory(['node'], TRUE, (int) $node->getRevisionId()));
    $this->assertCount(1, $history);
    $this->assertSame('en', $history[0]['language']);
  }

  /**
   * Requires a separate review for each language and live map approval.
   */
  public function testGuidedTranslation(): void {
    $extensions = $this->container->get('extension.list.module');
    if (!$extensions->exists('visualizations') || !$extensions->exists('arcgis')) {
      $this->markTestSkipped('The optional map workflow requires both provider modules.');
    }
    $this->enableModules([
      'block', 'file', 'image', 'media', 'layout_discovery',
      'layout_builder', 'visualizations', 'arcgis',
    ]);
    $this->installConfig('arcgis');
    $field = $this->addVisualizationField(FALSE);
    $node = $this->article();
    $id = str_repeat('a', 32);
    $html = '<iframe src="https://www.arcgis.com/apps/mapviewer/index.html?webmap=' . $id . '" frameborder="0"></iframe>';
    foreach (['en', 'fr'] as $language) {
      $node->getTranslation($language)->set('field_article', ['value' => $html, 'format' => 'legacy']);
    }
    $node->save();
    $catalog = [$id => ['kind' => 'map', 'name' => 'River']];
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $converter = $this->container->get(Conversion::class);
    $this->assertNull($converter->plan($node->getTranslation('fr')));
    $field->setTranslatable(TRUE)->save();
    $store = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $store->loadUnchanged($node->id());
    $plan = $converter->plan($node->getTranslation('fr'));
    $this->assertNotNull($plan);
    $this->assertSame('fr', $plan['language']);
    $this->assertNotSame($converter->plan($node)['digest'], $plan['digest']);
    $this->assertFalse($converter->save((int) $node->id(), $plan['digest'], 'River', 'en'));
    $this->assertFalse($converter->save((int) $node->id(), $plan['digest'], '   ', 'fr'));
    $this->config('arcgis.settings')->set('catalog', [])->save();
    $this->assertFalse($converter->save((int) $node->id(), $plan['digest'], 'Fleuve', 'fr'));
    $this->config('arcgis.settings')->set('catalog', $catalog)->save();
    $this->assertTrue($converter->save((int) $node->id(), $plan['digest'], 'Fleuve', 'fr'));
    $draft = $store->loadRevision($store->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertSame('Fleuve', $draft->getTranslation('fr')->get('field_map')->getValue()[0]['alternative']);
    $this->assertTrue($draft->get('field_map')->isEmpty());
    $this->assertSame($html, $draft->get('field_article')->value);
    $this->assertSame($html, $store->loadUnchanged($node->id())->getTranslation('fr')->get('field_article')->value);
  }

  /**
   * Exercises exact scene and report matching, with an unpublished save.
   */
  public function testGuidedSceneAndReport(): void {
    $extensions = $this->container->get('extension.list.module');
    if (!$extensions->exists('visualizations') || !$extensions->exists('arcgis')) {
      $this->markTestSkipped('The optional visualization workflow requires both provider modules.');
    }
    $this->enableModules([
      'block', 'file', 'image', 'media', 'layout_discovery', 'layout_builder',
      'visualizations', 'arcgis', 'content_doctor_report_test',
    ]);
    $this->installConfig('arcgis');
    $this->addVisualizationField(TRUE);
    $node = $this->article();
    $converter = $this->container->get(Conversion::class);
    $setFrame = static function (string $url) use ($node): void {
      $html = '<iframe src="' . htmlspecialchars($url, ENT_QUOTES, 'UTF-8') . '" title="Summary"></iframe>';
      $node->set('field_article', ['value' => $html, 'format' => 'legacy'])->save();
    };
    $id = str_repeat('b', 32);
    $scene = 'https://www.arcgis.com/home/webscene/viewer.html?webscene=' . $id;
    $application = 'https://www.arcgis.com/apps/instant/3dviewer/index.html?webscene=' . $id;
    $item = 'https://reports.example.org/views/summary?period=2026';
    $setFrame($scene);
    $this->assertNull($converter->plan(clone $node));
    $approval = $this->config('arcgis.settings');
    $approval->set('catalog', [$id => ['kind' => 'map', 'name' => 'River']])->save();
    $this->assertNull($converter->plan(clone $node));
    $approval->set('catalog', [$id => ['kind' => 'scene', 'name' => 'River']])->save();
    $scenePlan = $converter->plan($node);
    $this->assertIsArray($scenePlan);
    $this->assertSame('arcgis_item/' . $id, $scenePlan['reference']);
    $this->assertArrayHasKey('viewer', $converter->preview($scenePlan, 'River terrain'));
    $setFrame($scene . '#1');
    $this->assertNull($converter->plan(clone $node));
    $setFrame($scene . '&ui=min');
    $this->assertNull($converter->plan(clone $node));

    $state = $this->container->get('state');
    $report = [
      'label' => 'Annual totals',
      'configuration' => [],
      'content_doctor_report_sources' => [$item, $application],
    ];
    $state->set('content_doctor_report_test.items', ['annual' => $report]);
    $setFrame($application);
    $this->assertNull($converter->plan(clone $node));
    $setFrame(str_replace('2026', '2025', $item));
    $this->assertNull($converter->plan(clone $node));
    $setFrame($item);
    $state->set('content_doctor_report_test.items', ['annual' => $report, 'other' => $report]);
    $this->assertNull($converter->plan(clone $node));
    $state->set('content_doctor_report_test.items', ['annual' => $report]);
    $plan = $converter->plan($node);
    $this->assertIsArray($plan);
    $this->assertSame('summary_report/annual', $plan['reference']);
    $this->assertArrayHasKey('viewer', $converter->preview($plan, 'Annual totals'));
    $changed = $report;
    $changed['configuration'] = ['changed' => TRUE];
    $state->set('content_doctor_report_test.items', ['annual' => $changed]);
    $this->assertFalse($converter->save((int) $node->id(), $plan['digest'], 'Annual totals'));
    $state->set('content_doctor_report_test.items', []);
    $this->assertFalse($converter->save((int) $node->id(), $plan['digest'], 'Annual totals'));
    $state->set('content_doctor_report_test.items', ['annual' => $report]);
    $this->assertTrue($converter->save((int) $node->id(), $plan['digest'], 'Annual totals'));
    $store = $this->container->get('entity_type.manager')->getStorage('node');
    $draft = $store->loadRevision($store->getLatestRevisionId($node->id()));
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertSame('summary_report/annual', $draft->get('field_map')->value);
    $this->assertSame('request', $draft->get('field_map')->getValue()[0]['loading']);
    $this->assertStringContainsString('href="' . $item . '"', $draft->get('field_article')->value);
    $this->assertFalse($draft->isPublished());
    $this->assertSame($node->get('field_article')->value, $store->loadUnchanged($node->id())->get('field_article')->value);

    $sceneNode = $this->article();
    $sceneNode->set('field_article', [
      'value' => '<iframe title="River terrain" src="' . $scene . '"></iframe>',
      'format' => 'legacy',
    ])->save();
    $scenePlan = $converter->plan($sceneNode);
    $this->assertTrue($converter->save((int) $sceneNode->id(), $scenePlan['digest'], 'River terrain'));
    $draft = $store->loadRevision($store->getLatestRevisionId($sceneNode->id()));
    $this->assertInstanceOf(NodeInterface::class, $draft);
    $this->assertSame('arcgis_item/' . $id, $draft->get('field_map')->value);
    $this->assertFalse($draft->isPublished());
    $this->assertSame($sceneNode->get('field_article')->value, $store->loadUnchanged($sceneNode->id())->get('field_article')->value);
  }

  /**
   * Adds the single visualization field required by the guided workflow.
   */
  private function addVisualizationField(bool $translatable): FieldConfig {
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_map',
      'entity_type' => 'node',
      'type' => 'visualization',
      'translatable' => TRUE,
    ]);
    $storage->save();
    $field = FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'article',
      'label' => 'Map',
      'translatable' => $translatable,
    ]);
    $field->save();
    return $field;
  }

  /**
   * Keeps an in-flight inventory finite and records matching resume flags.
   */
  public function testResume(): void {
    $node = $this->article();
    $inspector = $this->container->get(Inspector::class);
    $later = $this->article();
    $before = iterator_to_array($inspector->inventory(['node'], FALSE, 0, NULL, (int) $node->id()));
    $this->assertCount(2, $before);
    $after = iterator_to_array($inspector->inventory(['node'], FALSE, (int) $node->id()));
    $this->assertCount(2, $after);
    $this->assertEquals($later->id(), $after[0]['id']);
    if (class_exists(DrushCommands::class)) {
      $command = new ContentDoctorCommands($inspector);
      $output = new BufferedOutput();
      $command->setOutput($output);
      $command->scan([
        'history' => TRUE,
        'type' => 'node',
        'code' => 'script',
        'severity' => 'high',
        'after' => '0',
        'through' => (string) $node->getRevisionId(),
      ]);
      $text = $output->fetch();
      $this->assertStringNotContainsString('private_marker', $text);
      $this->assertStringContainsString('--through=' . $node->getRevisionId(), $text);
      $this->assertStringContainsString("--history --code='script' --severity=high", $text);
      $this->assertSame(2, substr_count($text, '"codes"'));
    }
  }

  /**
   * Shows the chosen language and retains priority when returning to a report.
   */
  public function testReviewForms(): void {
    $node = $this->article();
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->query->set('severity', 'low');
    $report = Report::create($this->container);
    $this->assertEmpty($report->buildForm([], new FormState())['results']['#rows']);
    $filters = [
      'severity' => 'high',
      'rule' => 'script',
      'title' => 'River',
      'revision' => (string) $node->getRevisionId(),
      'page' => '0',
    ];
    $request->query->replace($filters + ['translation' => 'es', 'destination' => '/other']);
    $results = $report->buildForm([], new FormState())['results']['#rows'];
    $this->assertCount(1, $results);
    $languages = $results[0][1]['data'];
    $this->assertArrayHasKey('#items', $languages);
    $this->assertCount(2, $languages['#items']);
    $links = [];
    foreach ($languages['#items'] as $item) {
      $url = $item['#url'];
      $this->assertSame('content_doctor.review', $url->getRouteName());
      $this->assertSame($node->id(), $url->getRouteParameters()['candidate']);
      $query = $url->getOption('query');
      $langcode = $query['translation'];
      $this->assertEquals($filters + ['translation' => $langcode], $query);
      $links[$langcode] = (string) $item['#title'];
    }
    $this->assertSame('Review River (English)', $links['en']);
    $this->assertSame('Review Fleuve (French)', $links['fr']);
    $request->query->set('translation', 'fr');
    $review = Review::create($this->container);
    $form = $review->buildForm([], new FormState(), $node);
    $this->assertStringContainsString('Fleuve', (string) $form['heading']['#markup']);
    $this->assertSame('high', $form['return']['#url']->getOption('query')['severity']);
    $this->assertCount(1, $form['findings']['#rows']);
    $request->query->set('translation', 'es');
    $this->assertArrayHasKey('unavailable', $review->buildForm([], new FormState(), $node));
  }

  /**
   * Tests a discovered rule, configured priority and rescan after rollback.
   */
  public function testRulePriorities(): void {
    $node = $this->article();
    $node->setNewRevision(TRUE);
    $node->set('field_article', ['value' => '<a href="/info"></a><p style="color:red">Info</p>', 'format' => 'legacy']);
    $node->save();
    $inspector = $this->container->get(Inspector::class);
    $findings = $inspector->review($node, $limited);
    $this->assertSame(['style', 'rule_empty_link'], $findings[0]['codes']);
    $this->assertSame('medium', $inspector->priority('rule_empty_link'));
    $this->assertFalse($inspector->matches($findings[0]['codes'], 'rule_empty_link', 'low'));
    $log = $this->container->get(ReviewLog::class);
    $first = $log->summary($node, $findings, $limited);
    $settings = $this->config('content_doctor.settings');
    $settings->set('severity.rule_empty_link', 'high')->save();
    $this->assertSame('high', $inspector->priority('rule_empty_link'));
    $this->assertTrue($inspector->matches($findings[0]['codes'], 'rule_empty_link', 'high'));
    $id = (int) $node->id();
    $this->assertFalse($log->record($id, 'en', 'claim', $first['token']));
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->query->replace([
      'severity' => 'high',
      'rule' => 'rule_empty_link',
      'revision' => (string) $node->getRevisionId(),
    ]);
    $report = Report::create($this->container);
    $results = $report->buildForm([], new FormState())['results']['#rows'];
    $this->assertCount(1, $results);
    $this->assertSame('en', $results[0][1]['data']['#plain_text']);
    $review = Review::create($this->container);
    $form = $review->buildForm([], new FormState(), $node);
    $this->assertSame((string) $node->getRevisionId(), $form['return']['#url']->getOption('query')['revision']);
    $this->assertCount(2, $form['findings']['#rows']);
    $this->assertStringContainsString('Give the link', (string) $form['findings']['#rows'][0][1]);
    $this->assertTrue($log->record($id, 'en', 'claim', $form['record']['review_stamp']['#default_value']));
    $claimed = $log->summary($node, $findings, $limited);
    $this->assertNotContains('rollback', $log->summary($node, $findings, TRUE)['actions']);
    $this->assertTrue($log->record($id, 'en', 'rollback', $claimed['token']));
    $this->assertFalse($log->record($id, 'en', 'rollback', $claimed['token']));
    $after = $log->summary($node, $findings, $limited);
    $this->assertSame('rollback', $after['history'][1]['action']);
    $this->assertSame(1, $after['history'][1]['count']);
    $this->assertTrue($log->record($id, 'en', 'rescan', $after['token']));
    $this->assertEquals($node->getRevisionId(), $this->container->get('entity_type.manager')->getStorage('node')->getLatestRevisionId($id));
    $rows = array_filter(iterator_to_array($inspector->inventory(['node'])), static fn($row) => $inspector->matches($row['codes'], 'rule_empty_link', 'high'));
    $this->assertCount(count($results), array_unique(array_column($rows, 'id')));
    $request->query->set('revision', 'invalid');
    $this->assertEmpty($report->buildForm([], new FormState())['results']['#rows']);
    $this->assertArrayHasKey('unavailable', $review->buildForm([], new FormState(), $node));
    $node->set('field_article', [
      'value' => '<a href="/info" aria-label="Read more"></a><a href="/news">News</a>',
      'format' => 'legacy',
    ]);
    $this->assertSame([], $inspector->inspect($node));
  }

  /**
   * Reports shared content once across nested paths and stops at the cap.
   */
  public function testNestedReferences(): void {
    $this->enableModules(['block', 'block_content', 'layout_discovery', 'layout_builder']);
    $this->installEntitySchema('block_content');
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    foreach (['node' => 'article', 'block_content' => 'basic'] as $type => $bundle) {
      $storage = FieldStorageConfig::create([
        'field_name' => 'field_related',
        'entity_type' => $type,
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'block_content'],
        'cardinality' => -1,
      ]);
      $storage->save();
      FieldConfig::create(['field_storage' => $storage, 'bundle' => $bundle, 'label' => 'Related'])->save();
    }
    $text = FieldStorageConfig::create([
      'field_name' => 'field_details',
      'entity_type' => 'block_content',
      'type' => 'text_long',
    ]);
    $text->save();
    FieldConfig::create(['field_storage' => $text, 'bundle' => 'basic', 'label' => 'Details'])->save();
    $child = BlockContent::create([
      'type' => 'basic',
      'info' => 'Details',
      'langcode' => 'en',
      'status' => 1,
      'field_details' => ['value' => '<img>', 'format' => 'legacy'],
    ]);
    $child->save();
    $parent = BlockContent::create([
      'type' => 'basic',
      'info' => 'Container',
      'langcode' => 'en',
      'status' => 1,
      'field_related' => [$child, $child],
    ]);
    $parent->save();
    LayoutBuilderEntityViewDisplay::create([
      'targetEntityType' => 'node',
      'bundle' => 'article',
      'mode' => 'default',
      'status' => TRUE,
    ])->enableLayoutBuilder()->setOverridable()->save();
    $node = $this->article();
    $node->set('field_related', [$parent]);
    $inspector = $this->container->get(Inspector::class);
    $findings = $inspector->review($node, $limited);
    $this->assertFalse($limited);
    $this->assertCount(2, $findings);
    $this->assertSame(['alternative'], $findings[1]['codes']);
    $this->assertCount(2, $findings[1]['trail']);
    $node->set('field_related', array_fill(0, 33, $child));
    $this->assertCount(2, $inspector->review($node, $limited));
    $this->assertTrue($limited);
    $node->set('field_related', []);
    foreach ([
      ['id' => 'inline_block:basic', 'block_revision_id' => $child->getRevisionId()],
      ['id' => 'block_content:' . $child->uuid()],
    ] as $configuration) {
      $section = new Section('layout_onecol');
      $section->appendComponent(new SectionComponent($this->container->get('uuid')->generate(), 'content', $configuration));
      $node->set('layout_builder__layout', [['section' => $section]]);
      $findings = $inspector->review($node, $limited);
      $this->assertCount(2, $findings);
      $this->assertSame('layout_builder__layout', $findings[1]['parent_field']);
      $this->assertFalse($limited);
    }
    // Override access is denied for non-default translations by core.
    $this->assertCount(1, $inspector->review($node->getTranslation('fr')));
    $reviewer = User::create(['name' => 'reviewer', 'status' => 1]);
    $reviewer->save();
    $this->container->get('current_user')->setAccount($reviewer);
    $this->assertFalse($node->access('update'));
    $this->assertEmpty($inspector->review($node));
  }

  /**
   * Checks current direct hosts against real optional usage records.
   */
  public function testUsageHosts(): void {
    if (!$this->container->get('extension.list.module')->exists('entity_usage')) {
      $this->markTestSkipped('Optional Entity Usage module unavailable.');
    }
    $this->enableModules(['block', 'block_content', 'entity_usage']);
    $this->installEntitySchema('block_content');
    $this->installSchema('entity_usage', ['entity_usage']);
    $this->installConfig('entity_usage');
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_piece',
      'entity_type' => 'node',
      'type' => 'entity_reference',
      'settings' => ['target_type' => 'block_content'],
      'cardinality' => -1,
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'article', 'label' => 'Piece'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_copy',
      'entity_type' => 'block_content',
      'type' => 'text_long',
    ]);
    $storage->save();
    FieldConfig::create(['field_storage' => $storage, 'bundle' => 'basic', 'label' => 'Copy'])->save();
    $child = BlockContent::create([
      'type' => 'basic',
      'info' => 'Shared details',
      'langcode' => 'en',
      'status' => 1,
      'field_copy' => ['value' => '<img>', 'format' => 'legacy'],
    ]);
    $child->save();
    $source = $this->article();
    $source->set('field_piece', [$child])->save();
    $other = $this->article();
    $other->set('title', 'Second host')->set('field_piece', [$child, $child])->save();
    $stale = $this->article();
    $usage = $this->container->get('entity_usage.usage');
    // Duplicate, removed, wrong language and stale revision entries.
    foreach ([$other, $stale] as $host) {
      $usage->registerUsage($child->id(), 'block_content', $host->id(), 'node', 'en', (int) $host->getRevisionId(), 'test', 'field_piece');
    }
    $usage->registerUsage($child->id(), 'block_content', $other->id(), 'node', 'fr', (int) $other->getRevisionId(), 'test', 'field_piece');
    $usage->registerUsage($child->id(), 'block_content', $other->id(), 'node', 'en', 999, 'test', 'field_piece');
    $inspector = $this->container->get(Inspector::class);
    $hosts = [];
    $inspector->review($source, $limited, $hosts);
    $this->assertSame([(int) $other->id()], array_keys($hosts));
    $form = Review::create($this->container)->buildForm([], new FormState(), $source);
    $this->assertCount(1, $form['hosts']['#items']);
    $this->assertStringContainsString('Second host', (string) $form['hosts']['#items'][0]['#title']);
    $inspector->review($source->getTranslation('fr'), $limited, $hosts);
    $this->assertSame([], $hosts);
    $role = Role::create(['id' => 'reader', 'label' => 'Reader']);
    $role->grantPermission('access content')->grantPermission('review content doctor findings')->save();
    $reader = User::create(['name' => 'reader', 'status' => 1, 'roles' => ['reader']]);
    $reader->save();
    $account = $this->container->get('current_user');
    $owner = $account->getAccount();
    $account->setAccount($reader);
    $inspector->review($source, $limited, $hosts);
    $this->assertSame([], $hosts);
    $account->setAccount($owner);
    $hidden = Node::create([
      'type' => 'article',
      'langcode' => 'en',
      'uid' => 1,
      'title' => 'Private host',
      'moderation_state' => 'draft',
      'field_piece' => [$child],
    ]);
    $hidden->save();
    // Isolate these hints from any automatic tracking in installed versions.
    $usage->deleteByTargetEntity($child->id(), 'block_content');
    foreach ([$hidden, $other] as $host) {
      $usage->registerUsage($child->id(), 'block_content', $host->id(), 'node', 'en', (int) $host->getRevisionId(), 'test', 'field_piece');
    }
    $inspector->review($source, $limited, $hosts);
    // Even a reviewer who can view drafts only sees published hosts.
    $this->assertTrue($hidden->access('view'));
    $this->assertFalse($hidden->isPublished());
    $this->assertSame([(int) $other->id()], array_keys($hosts));
    $role->grantPermission('access entity usage statistics')->save();
    $viewer = User::create(['name' => 'viewer', 'status' => 1, 'roles' => ['reader']]);
    $viewer->save();
    $account->setAccount($viewer);
    $this->assertFalse($hidden->access('view'));
    $inspector->review($source, $limited, $hosts);
    $this->assertSame([(int) $other->id()], array_keys($hosts));
    $account->setAccount($owner);
    $usage->deleteBySourceEntity($hidden->id(), 'node');
    $other->setNewRevision(TRUE);
    $other->set('field_piece', [])->save();
    $inspector->review($source, $limited, $hosts);
    $this->assertSame([], $hosts);
  }

  /**
   * Approval needs a separate reviewer and a fresh, complete translation scan.
   */
  public function testReviewHistory(): void {
    $node = $this->article();
    $id = (int) $node->id();
    $inspector = $this->container->get(Inspector::class);
    $log = $this->container->get(ReviewLog::class);
    $account = $this->container->get('current_user');
    $owner = $account->getAccount();
    $snapshot = function (NodeInterface $node) use ($inspector, $log): array {
      $findings = $inspector->review($node, $limited);
      return $log->summary($node, $findings, $limited);
    };
    $first = $snapshot($node);
    $this->assertSame(['claim'], $first['actions']);
    $this->assertFalse($log->record($id, 'fr', 'claim', $first['token']));
    $this->assertTrue($log->record($id, 'en', 'claim', $first['token']));
    $this->assertFalse($log->record($id, 'en', 'claim', $first['token']));
    $claimed = $snapshot($node);
    $this->assertTrue($log->record($id, 'en', 'rescan', $claimed['token']));
    $scanned = $snapshot($node);
    $this->assertFalse($log->record($id, 'en', 'approve', $scanned['token']));
    $this->assertEmpty($snapshot($node->getTranslation('fr'))['history']);
    $this->assertStringNotContainsString('private_marker', json_encode($scanned, JSON_THROW_ON_ERROR));
    $denied = User::create(['name' => 'reader', 'status' => 1]);
    $denied->save();
    $account->setAccount($denied);
    $visible = $inspector->review($node, $limited);
    $this->assertSame([], $log->summary($node, $visible, $limited));
    $this->assertFalse($log->record($id, 'en', 'approve', $scanned['token']));
    $role = Role::create(['id' => 'checker', 'label' => 'Checker']);
    foreach (['access content', 'review content doctor findings', 'approve content doctor reviews'] as $permission) {
      $role->grantPermission($permission);
    }
    $role->save();
    $reviewer = User::create(['name' => 'reviewer', 'status' => 1, 'roles' => ['checker']]);
    $reviewer->save();
    $account->setAccount($reviewer);
    $review = $snapshot($node);
    $this->assertSame(['approve'], $review['actions']);
    $this->assertFalse($log->record($id, 'en', 'release', $review['token']));
    $this->assertTrue($log->record($id, 'en', 'approve', $review['token']));
    $this->assertSame('approved', $snapshot($node)['state']);
    $this->assertFalse($log->record($id, 'en', 'approve', $review['token']));
    $this->assertFalse($log->record($id, 'en', 'rollback', $snapshot($node)['token']));
    $account->setAccount($owner);
    $approved = $snapshot($node);
    $this->assertCount(3, $approved['history']);
    $this->assertEquals($node->getRevisionId(), $this->container->get('entity_type.manager')->getStorage('node')->getLatestRevisionId($id));
    $node->setNewRevision(TRUE);
    $node->set('field_article', ['value' => 'Updated', 'format' => 'legacy']);
    $node->save();
    $this->assertFalse($log->record($id, 'en', 'claim', $approved['token']));
    $this->assertNotSame('approved', $snapshot($node)['state']);
    $this->assertTrue($log->record($id, 'en', 'claim', $snapshot($node)['token']));
    $this->assertTrue($log->record($id, 'en', 'release', $snapshot($node)['token']));
    $this->assertSame('open', $snapshot($node)['state']);
    $key = $node->uuid() . ':en';
    $store = $this->container->get('keyvalue.expirable')->get('content_doctor.reviews');
    $this->assertNotNull($store->get($key));
    $node->delete();
    $this->assertNull($store->get($key));
  }

  /**
   * Uses the Form API submit pipeline and rejects replay of the old stamp.
   */
  public function testAssignmentSubmit(): void {
    $node = $this->article();
    $review = Review::create($this->container);
    $form = $review->buildForm([], new FormState(), $node);
    $token = $form['record']['review_stamp']['#default_value'];
    $state = new FormState();
    $state->setValues([
      'review_claim' => (string) $form['record']['claim']['#value'],
      'review_stamp' => $token,
    ]);
    $this->container->get('form_builder')->submitForm(Review::class, $state, $node);
    $this->assertSame([], $state->getErrors());
    $new = $review->buildForm([], new FormState(), $node);
    $this->assertArrayHasKey('rescan', $new['record']);
    $this->assertCount(1, $new['record']['history']['#rows']);
    $this->assertNotSame($token, $new['record']['review_stamp']['#default_value']);
    $state = new FormState();
    $state->setValues([
      'review_rescan' => (string) $new['record']['rescan']['#value'],
      'review_stamp' => $token,
    ]);
    $this->container->get('form_builder')->submitForm(Review::class, $state, $node);
    $later = $review->buildForm([], new FormState(), $node);
    $this->assertCount(1, $later['record']['history']['#rows']);
  }

  /**
   * Verifies both optional tours when the Tour module is available.
   */
  public function testTours(): void {
    if (!$this->container->get('extension.list.module')->exists('tour')) {
      $this->markTestSkipped('Optional Tour module unavailable.');
    }
    $this->enableModules(['tour']);
    $this->container->get('config.installer')->installOptionalConfig(NULL, ['module' => 'content_doctor']);
    foreach (['report', 'review'] as $page) {
      $tour = $this->config('tour.tour.content-doctor-' . $page);
      $this->assertTrue($tour->get('status'));
      $this->assertSame('content_doctor.' . $page, $tour->get('routes.0.route_name'));
      $this->assertCount(2, $tour->get('tips'));
    }
  }

  /**
   * Expired claims reopen without letting an old button act for a new owner.
   */
  public function testClaimExpiry(): void {
    $node = $this->article();
    $findings = $this->container->get(Inspector::class)->review($node, $limited);
    $log = $this->container->get(ReviewLog::class);
    $summary = $log->summary($node, $findings, $limited);
    $this->assertTrue($log->record((int) $node->id(), 'en', 'claim', $summary['token']));
    $assigned = $log->summary($node, $findings, $limited);
    $key = $node->uuid() . ':en';
    $store = $this->container->get('keyvalue.expirable')->get('content_doctor.reviews');
    $this->assertInstanceOf(KeyValueStoreExpirableInterface::class, $store);
    $record = $store->get($key);
    $record['until'] = $this->container->get('datetime.time')->getCurrentTime() - 1;
    $store->setWithExpire($key, $record, 3600);
    $this->assertSame('open', $log->summary($node, $findings, $limited)['state']);
    $this->assertFalse($log->record((int) $node->id(), 'en', 'rescan', $assigned['token']));
    $this->assertCount(1, $store->get($key)['history']);
  }

  /**
   * Stops cyclic references without rewriting shared blocks.
   */
  public function testCyclicNestedReferences(): void {
    $this->enableModules(['block', 'block_content']);
    $this->installEntitySchema('block_content');
    BlockContentType::create(['id' => 'basic', 'label' => 'Basic'])->save();
    foreach (['node' => 'article', 'block_content' => 'basic'] as $type => $bundle) {
      $storage = FieldStorageConfig::create([
        'field_name' => 'field_cycle',
        'entity_type' => $type,
        'type' => 'entity_reference',
        'settings' => ['target_type' => 'block_content'],
        'cardinality' => -1,
      ]);
      $storage->save();
      FieldConfig::create(['field_storage' => $storage, 'bundle' => $bundle, 'label' => 'Cycle'])->save();
    }
    $text = FieldStorageConfig::create([
      'field_name' => 'field_details',
      'entity_type' => 'block_content',
      'type' => 'text_long',
    ]);
    $text->save();
    FieldConfig::create(['field_storage' => $text, 'bundle' => 'basic', 'label' => 'Details'])->save();
    $first = BlockContent::create([
      'type' => 'basic',
      'info' => 'First',
      'langcode' => 'en',
      'status' => 1,
      'field_details' => ['value' => '<img>', 'format' => 'legacy'],
    ]);
    $first->save();
    $second = BlockContent::create([
      'type' => 'basic',
      'info' => 'Second',
      'langcode' => 'en',
      'status' => 1,
      'field_cycle' => [$first],
    ]);
    $second->save();
    $first->set('field_cycle', [$second])->save();
    $node = $this->article();
    $node->set('field_cycle', [$first, $first])->save();
    $original = $first->get('field_details')->value;
    $inspector = $this->container->get(Inspector::class);
    $findings = $inspector->review($node, $limited);
    $this->assertFalse($limited);
    $nested = array_values(array_filter($findings, static fn(array $row): bool => ($row['entity_type'] ?? '') === 'block_content'));
    $this->assertCount(1, $nested);
    $this->assertSame(['alternative'], $nested[0]['codes']);
    $this->assertSame($original, $this->container->get('entity_type.manager')->getStorage('block_content')->loadUnchanged($first->id())->get('field_details')->value);
    $this->assertContains('script', $inspector->inspect($node)[0]['codes']);
  }

  /**
   * Keeps site severity overrides when another finding is reconfigured.
   */
  public function testSeverityOverridesPersist(): void {
    $settings = $this->config('content_doctor.settings');
    $settings->set('severity', [
      'script' => 'low',
      'rule_empty_link' => 'high',
    ])->save();
    $inspector = $this->container->get(Inspector::class);
    $this->assertSame('low', $inspector->priority('script'));
    $this->assertSame('high', $inspector->priority('rule_empty_link'));
    $this->assertSame('medium', $inspector->priority('iframe'));
    $this->config('content_doctor.settings')->set('severity.iframe', 'high')->save();
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $inspector = $this->container->get(Inspector::class);
    $this->assertSame('low', $inspector->priority('script'));
    $this->assertSame('high', $inspector->priority('rule_empty_link'));
    $this->assertSame('high', $inspector->priority('iframe'));
    $first = $this->config('content_doctor.settings')->get();
    $this->config('content_doctor.settings')->setData($first)->save();
    $this->assertSame($first, $this->config('content_doctor.settings')->get());
    $this->assertSame('low', $this->container->get(Inspector::class)->priority('script'));
  }

  /**
   * Bounds inventory queries and matches filtered report rows.
   */
  public function testInventoryBudgetAndReportTotals(): void {
    $first = $this->article();
    for ($index = 0; $index < 12; $index++) {
      $copy = $this->article();
      $copy->set('title', 'River ' . $index)->save();
    }
    $inspector = $this->container->get(Inspector::class);
    Database::startLog('content_doctor_inventory');
    $rows = iterator_to_array($inspector->inventory(['node']), FALSE);
    $queries = Database::getLog('content_doctor_inventory');
    $this->assertLessThan(40, count($queries));
    $this->assertCount(26, $rows);
    $this->assertCount(13, array_unique(array_column($rows, 'id')));
    $this->assertEqualsCanonicalizing(['en', 'fr'], array_unique(array_column($rows, 'language')));
    $this->assertStringNotContainsString('private_marker', json_encode($rows, JSON_THROW_ON_ERROR));
    $request = $this->container->get('request_stack')->getCurrentRequest();
    $request->query->replace(['rule' => 'script', 'severity' => 'high']);
    $report = Report::create($this->container)->buildForm([], new FormState());
    $matches = count($report['results']['#rows']);
    $this->assertSame(13, $matches);
    $this->assertStringContainsString('Matching items: 13', html_entity_decode(strip_tags((string) $report['summary']['#markup'])));
    $this->assertStringContainsString('<script>private_marker</script>', $first->get('field_article')->value);
  }

  /**
   * Leaves guided replacement closed without an approved catalog.
   */
  public function testReplacementRequiresApprovedCatalog(): void {
    $node = $this->article();
    $converter = $this->container->get(Conversion::class);
    $this->assertNull($converter->plan($node));
    $id = str_repeat('a', 32);
    $source = 'https://www.arcgis.com/apps/mapviewer/index.html?webmap=' . $id;
    $html = '<iframe title="River" src="' . $source . '"></iframe>';
    $node->set('field_article', ['value' => $html, 'format' => 'legacy'])->save();
    $this->assertNull($converter->plan($node));
    $digest = str_repeat('0', 64);
    $this->assertFalse($converter->save((int) $node->id(), $digest, 'River map'));
    $this->assertFalse($converter->save((int) $node->id(), $digest, '<b>River</b>'));
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $this->assertEquals($node->getRevisionId(), $storage->getLatestRevisionId($node->id()));
  }

  /**
   * Skips unpublished translations on review while inventory still lists them.
   */
  public function testUnpublishedTranslationsStayOffReport(): void {
    $node = $this->article();
    $inspector = $this->container->get(Inspector::class);
    $french = $node->getTranslation('fr');
    $this->assertNotEmpty($inspector->inspect($french));
    $french->setUnpublished();
    $this->assertFalse($french->isPublished());
    $this->assertSame([], $inspector->inspect($french));
    $inventory = iterator_to_array($inspector->inventory(['node']), FALSE);
    $this->assertContains('fr', array_column($inventory, 'language'));
    $this->assertStringNotContainsString('private_marker', json_encode($inventory, JSON_THROW_ON_ERROR));
  }

}
