<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\content_doctor\Inspector;
use Drupal\Core\Database\Database;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\KernelTests\KernelTestBase;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\user\Entity\User;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Bounds memory and resume across a multi-hundred node inventory.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class InventoryScaleTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'node', 'field', 'filter', 'text', 'content_doctor',
  ];

  /**
   * Number of published nodes with a stored script finding.
   */
  private const CORPUS = 1000;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'field', 'filter', 'node']);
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
   * Streams 1000 nodes in 50-item batches without retaining field text.
   */
  public function testBoundedInventoryAcrossHundredsOfNodes(): void {
    $secret = '<script>private_marker_' . bin2hex(random_bytes(8)) . '</script>';
    $ids = [];
    for ($index = 0; $index < self::CORPUS; $index++) {
      $node = Node::create([
        'type' => 'article',
        'title' => 'Route ' . $index,
        'status' => 1,
        'uid' => 1,
        'field_copy' => ['value' => $secret, 'format' => 'plain_text'],
      ]);
      $node->save();
      $ids[] = (int) $node->id();
    }
    $inspector = $this->container->get(Inspector::class);
    $before = memory_get_usage(TRUE);
    Database::startLog('content_doctor_scale');
    $batches = [];
    $rows = [];
    foreach ($inspector->inventory(['node'], FALSE, 0, static function (string $type, int $last, int $count, int $end) use (&$batches): void {
      $batches[] = [$type, $last, $count, $end];
    }) as $row) {
      $rows[] = $row;
    }
    $queries = Database::getLog('content_doctor_scale');
    $after = memory_get_usage(TRUE);
    $this->assertCount(self::CORPUS, $rows);
    $this->assertCount(self::CORPUS, array_unique(array_column($rows, 'id')));
    $this->assertSame(['script'], array_unique(array_merge(...array_column($rows, 'codes'))));
    $encoded = json_encode($rows, JSON_THROW_ON_ERROR);
    $this->assertStringNotContainsString('private_marker', $encoded);
    $this->assertStringNotContainsString($secret, $encoded);
    $this->assertSame(20, count($batches));
    $this->assertSame(50, $batches[0][2]);
    $this->assertSame(50, $batches[18][2]);
    $this->assertSame(50, $batches[19][2]);
    $this->assertLessThan(200, count($queries));
    $this->assertLessThan(32 * 1024 * 1024, $after - $before);
    $last = 0;
    $partial = [];
    foreach ($inspector->inventory(['node'], FALSE, 0, static function (string $type, int $id) use (&$last): void {
      $last = $id;
    }) as $row) {
      $partial[] = $row['id'];
      if ($last) {
        break;
      }
    }
    $this->assertGreaterThan(0, $last);
    $this->assertSame(51, count($partial));
    $rest = array_column(iterator_to_array($inspector->inventory(['node'], FALSE, $last), FALSE), 'id');
    $this->assertSame(self::CORPUS, count(array_unique([...$partial, ...$rest])));
    $this->assertSame([], array_intersect(array_slice($partial, 0, -1), $rest));
    $this->assertContains((int) end($partial), array_map('intval', $rest));
    $this->assertSame($ids[0], (int) $rows[0]['id']);
    $this->assertSame($ids[self::CORPUS - 1], (int) $rows[self::CORPUS - 1]['id']);
  }

}
