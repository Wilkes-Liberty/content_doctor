<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks enablement, settings round trips and uninstall.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class ReadinessTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'filter', 'text', 'content_doctor',
  ];

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installSchema('user', ['users_data']);
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'field', 'filter', 'node']);
    User::create(['name' => 'editor', 'uid' => 1, 'status' => 1])->save();
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $storage = FieldStorageConfig::create([
      'field_name' => 'field_copy',
      'entity_type' => 'node',
      'type' => 'text_long',
    ]);
    $storage->save();
    FieldConfig::create([
      'field_storage' => $storage,
      'bundle' => 'article',
      'label' => 'Copy',
    ])->save();
  }

  /**
   * Restores site severity choices after uninstall and clears review history.
   */
  public function testSettingsRoundTripAndUninstall(): void {
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer'])
      ->grantPermission('access content')
      ->grantPermission('review content doctor findings')
      ->grantPermission('record content doctor reviews')
      ->save();
    $reviewer = User::create(['name' => 'reviewer', 'status' => 1, 'roles' => ['reviewer']]);
    $reviewer->save();
    $this->container->get('current_user')->setAccount($reviewer);
    $node = Node::create([
      'type' => 'article',
      'title' => 'River',
      'status' => 1,
      'uid' => 1,
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ]);
    $node->save();
    $storage = $this->container->get('entity_type.manager')->getStorage('node');
    $node = $storage->loadUnchanged($node->id());
    $this->assertInstanceOf(NodeInterface::class, $node);
    $this->config('content_doctor.settings')->set('severity', [
      'script' => 'low',
      'rule_empty_link' => 'high',
    ])->save();
    $inspector = $this->container->get(Inspector::class);
    $this->assertSame('low', $inspector->priority('script'));
    $findings = $inspector->review($node, $limited);
    $this->assertNotEmpty($findings);
    $log = $this->container->get(ReviewLog::class);
    $summary = $log->summary($node, $findings, $limited);
    $this->assertTrue($log->record((int) $node->id(), 'en', 'claim', $summary['token']));
    $key = $node->uuid() . ':en';
    $this->assertNotNull($this->container->get('keyvalue.expirable')->get('content_doctor.reviews')->get($key));
    $snapshot = $this->config('content_doctor.settings')->get();
    $this->config('content_doctor.settings')->setData($snapshot)->save();
    $this->assertSame($snapshot, $this->config('content_doctor.settings')->get());
    $this->assertNotNull($this->container->get('keyvalue')->get('content_doctor.reviewed')->get($key));
    $this->container->get('module_installer')->uninstall(['content_doctor']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('content_doctor'));
    $this->assertNull($this->container->get('keyvalue.expirable')->get('content_doctor.reviews')->get($key));
    $this->assertNull($this->container->get('keyvalue')->get('content_doctor.reviewed')->get($key));
    $this->assertSame($node->getRevisionId(), $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id())->getRevisionId());
    $this->container->get('module_installer')->install(['content_doctor']);
    $this->container->get('current_user')->setAccount($reviewer);
    $this->assertNull($this->config('content_doctor.settings')->get('severity.script'));
    $this->config('content_doctor.settings')->setData($snapshot)->save();
    $this->assertSame('low', $this->container->get(Inspector::class)->priority('script'));
    $this->assertSame('high', $this->container->get(Inspector::class)->priority('rule_empty_link'));
    $this->assertNull($this->container->get('keyvalue.expirable')->get('content_doctor.reviews')->get($key));
    $this->assertStringNotContainsString('private_marker', json_encode($snapshot, JSON_THROW_ON_ERROR));
  }

  /**
   * Repeats a populated priority export and import without rewriting nodes.
   */
  public function testDoubleConfigExportImport(): void {
    $this->config('content_doctor.settings')->set('severity', [
      'script' => 'low',
      'iframe' => 'high',
      'rule_empty_link' => 'high',
      'deprecated' => 'medium',
    ])->save();
    $storage = $this->container->get('config.storage');
    $first = $storage->read('content_doctor.settings');
    $this->assertIsArray($first);
    $this->assertSame('low', $first['severity']['script']);
    $this->config('content_doctor.settings')->set('severity.script', 'high')->save();
    $this->assertTrue($storage->write('content_doctor.settings', $first));
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $this->assertSame('low', $this->container->get(Inspector::class)->priority('script'));
    $second = $storage->read('content_doctor.settings');
    $this->assertSame($first, $second);
    $this->assertTrue($storage->write('content_doctor.settings', $second));
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $third = $storage->read('content_doctor.settings');
    $this->assertSame($first, $third);
    $this->assertSame('high', $this->container->get(Inspector::class)->priority('iframe'));
    $this->assertSame('high', $this->container->get(Inspector::class)->priority('rule_empty_link'));
  }

  /**
   * Restores populated alpha-era priorities after uninstall.
   *
   * Nodes keep their original revision IDs.
   */
  public function testPopulatedAlphaPrioritiesRollback(): void {
    $alpha = [
      'script' => 'high',
      'iframe' => 'medium',
      'style' => 'low',
      'deprecated' => 'medium',
      'active' => 'high',
      'rule_empty_link' => 'high',
    ];
    $this->config('content_doctor.settings')->set('severity', $alpha)->save();
    $storage = $this->container->get('config.storage');
    $snapshot = $storage->read('content_doctor.settings');
    $this->assertIsArray($snapshot);
    $node = Node::create([
      'type' => 'article',
      'title' => 'Alpha route',
      'status' => 1,
      'uid' => 1,
      'field_copy' => ['value' => '<script>private_marker</script>', 'format' => 'plain_text'],
    ]);
    $node->save();
    $revision = $node->getRevisionId();
    $this->config('content_doctor.settings')->set('severity.script', 'low')->save();
    $this->assertSame('low', $this->container->get(Inspector::class)->priority('script'));
    $this->assertTrue($storage->write('content_doctor.settings', $snapshot));
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $this->assertTrue($storage->write('content_doctor.settings', $snapshot));
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $this->assertSame($alpha, $this->config('content_doctor.settings')->get('severity'));
    $this->assertSame('high', $this->container->get(Inspector::class)->priority('script'));
    $this->container->get('module_installer')->uninstall(['content_doctor']);
    $this->container->get('module_installer')->install(['content_doctor']);
    $this->assertNull($this->config('content_doctor.settings')->get('severity.script'));
    $storage = $this->container->get('config.storage');
    $this->assertTrue($storage->write('content_doctor.settings', $snapshot));
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $this->assertSame($alpha, $this->config('content_doctor.settings')->get('severity'));
    $this->assertSame($revision, $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id())->getRevisionId());
    $this->assertStringNotContainsString('private_marker', json_encode($snapshot, JSON_THROW_ON_ERROR));
  }

}
