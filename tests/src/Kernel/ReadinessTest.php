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
    $this->container->get('module_installer')->uninstall(['content_doctor']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('content_doctor'));
    $this->assertNull($this->container->get('keyvalue.expirable')->get('content_doctor.reviews')->get($key));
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

}
