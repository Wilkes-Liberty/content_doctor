<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\content_doctor\Guidance;
use Drupal\content_doctor\Hook\ContentDoctorHooks;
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
 * Checks object-oriented hooks, guidance and review-log cleanup.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class HookImplementationTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'filter', 'text', 'help', 'content_doctor',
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
   * Serves module help from the hook class and keeps procedural wrappers.
   */
  public function testHelpAndGuidanceUseInjectedServices(): void {
    $guidance = $this->container->get(Guidance::class);
    $this->assertInstanceOf(Guidance::class, $guidance);
    $labels = $guidance->labels();
    $this->assertArrayHasKey('script', $labels);
    $this->assertArrayHasKey('rule_empty_link', $labels);
    $this->assertSame(
      $this->plainCatalog($labels),
      $this->plainCatalog(content_doctor_guidance()),
    );
    $this->assertSame(
      $this->plainCatalog($guidance->priorities()),
      $this->plainCatalog(content_doctor_priorities()),
    );
    $hooks = $this->container->get(ContentDoctorHooks::class);
    $this->assertInstanceOf(ContentDoctorHooks::class, $hooks);
    $route = $this->container->get('current_route_match');
    $help = $hooks->help('help.page.content_doctor', $route);
    $this->assertIsString($help);
    $this->assertStringContainsString('never saves or publishes content', $help);
    $this->assertTrue(
      str_contains($help, 'Reviewing stored content safely')
      || str_contains($help, 'Open Content Doctor under Content'),
    );
    $this->assertNull($hooks->help('system.admin', $route));
    $this->assertSame($help, content_doctor_help('help.page.content_doctor', $route));
  }

  /**
   * Clears review history when a node or translation is removed.
   */
  public function testNodeHooksClearReviewHistory(): void {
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
    $log = $this->container->get(ReviewLog::class);
    $limited = NULL;
    $findings = $this->container->get(Inspector::class)->review($node, $limited);
    $this->assertNotEmpty($findings);
    $summary = $log->summary($node, $findings, $limited);
    $this->assertTrue($log->record((int) $node->id(), 'en', 'claim', $summary['token']));
    $key = $node->uuid() . ':en';
    $store = $this->container->get('keyvalue.expirable')->get('content_doctor.reviews');
    $this->assertNotNull($store->get($key));
    $node->delete();
    $this->assertNull($store->get($key));
  }

  /**
   * Converts guidance markup to strings for wrapper comparisons.
   *
   * @param array<string, mixed> $catalog
   *   Labels, advice pairs or priority labels.
   *
   * @return array<string, mixed>
   *   The same catalog with markup cast to strings.
   */
  private function plainCatalog(array $catalog): array {
    $plain = [];
    foreach ($catalog as $key => $value) {
      if (is_array($value)) {
        $plain[$key] = array_map(static fn($item) => (string) $item, $value);
      }
      else {
        $plain[$key] = (string) $value;
      }
    }
    return $plain;
  }

}
