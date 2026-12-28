<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor_audit_chain\Kernel;

use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\Core\Session\AnonymousUserSession;
use Drupal\KernelTests\KernelTestBase;
use Drupal\language\Entity\ConfigurableLanguage;
use Drupal\node\Entity\Node;
use Drupal\node\Entity\NodeType;
use Drupal\node\NodeInterface;
use Drupal\user\Entity\Role;
use Drupal\user\Entity\User;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;
use Psr\Log\LoggerInterface;

/**
 * Exercises the optional integration with real reviews and Audit Chain.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class ReviewAuditTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'language', 'node',
    'content_doctor',
  ];

  /**
   * The translated test content.
   */
  private NodeInterface $node;

  /**
   * The first reviewer.
   */
  private UserInterface $reviewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    if (!$this->container->get('extension.list.module')->exists('audit_chain')
      || version_compare(\Drupal::VERSION, '11.4.0', '<')) {
      $this->markTestSkipped('Install Audit Chain 1.14.2 or later on Drupal 11.4.');
    }
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installConfig(['system', 'user', 'language', 'field', 'node']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer'])
      ->grantPermission('access content')
      ->grantPermission('review content doctor findings')
      ->grantPermission('record content doctor reviews')
      ->grantPermission('approve content doctor reviews')
      ->save();
    $this->reviewer = $this->reviewer('first');
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
    $this->node = Node::create([
      'type' => 'article',
      'title' => 'Private title',
      'langcode' => 'en',
      'status' => 1,
    ]);
    $this->node->addTranslation('fr', ['title' => 'Private translation', 'status' => 1]);
    $this->node->save();
  }

  /**
   * Creates an ordinary account with review permissions only.
   */
  private function reviewer(string $name): UserInterface {
    $account = User::create(['name' => $name, 'roles' => ['reviewer'], 'status' => 1]);
    $account->save();
    return $account;
  }

  /**
   * Gets the current review stamp through the read-only API.
   */
  private function stamp(): string {
    $translation = $this->node->getTranslation('fr');
    $findings = $this->container->get(Inspector::class)->review($translation, $limited);
    return $this->container->get(ReviewLog::class)->summary($translation, $findings, $limited)['token'];
  }

  /**
   * Calls the same write API as the review form.
   */
  private function record(string $action, ?string $stamp = NULL): bool {
    return $this->container->get(ReviewLog::class)->record((int) $this->node->id(), 'fr', $action, $stamp ?? $this->stamp());
  }

  /**
   * Returns only the consumer's audit records.
   */
  private function rows(): array {
    return $this->container->get('database')->select('audit_chain_log', 'a')
      ->fields('a')->condition('channel', 'content_doctor')
      ->orderBy('id')->execute()->fetchAll();
  }

  /**
   * Checks opt-in, successful operations, replay rejection and removal.
   */
  public function testLifecycle(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('audit_chain'));
    $this->container->get('current_user')->setAccount($this->reviewer);
    $this->assertTrue($this->record('claim'));
    $this->container->get('module_installer')->install(['audit_chain']);
    $this->container->get('current_user')->setAccount($this->reviewer);
    $this->assertTrue($this->record('release'));
    $this->assertSame([], $this->rows());
    $this->container->get('module_installer')->install(['content_doctor_audit_chain']);
    $this->assertFalse($this->container->get('module_handler')->moduleExists('mcp_sentinel'));
    $account = $this->container->get('current_user');
    $account->setAccount($this->reviewer);
    $original = $this->stamp();
    $account->setAccount(new AnonymousUserSession());
    $this->assertFalse($this->record('claim', $original));
    $account->setAccount(User::load(1));
    $this->node->setNewRevision(TRUE);
    $this->node->save();
    $account->setAccount($this->reviewer);
    $this->assertFalse($this->record('claim', $original));
    $stamp = $this->stamp();
    $this->assertSame($stamp, $this->stamp());
    $this->assertFalse($this->record('unrecognized', $stamp));
    $this->assertSame([], $this->rows());
    $this->assertTrue($this->record('claim', $stamp));
    $this->assertFalse($this->record('claim', $stamp));
    $this->assertTrue($this->record('rescan'));
    $this->assertFalse($this->record('approve'));
    $this->assertTrue($this->record('rollback'));
    $stamp = $this->stamp();
    $second = $this->reviewer('second');
    $account->setAccount($second);
    $this->assertFalse($this->record('approve', $stamp));
    $this->assertTrue($this->record('approve'));
    $this->assertTrue($this->record('claim'));
    $this->assertTrue($this->record('release'));
    $rows = $this->rows();
    $this->assertSame([
      'review_claim', 'review_rescan', 'review_rollback_scan',
      'review_approve', 'review_claim', 'review_release',
    ], array_column($rows, 'operation'));
    $chain = $this->container->get(AuditChainLoggerInterface::class);
    foreach ($rows as $index => $row) {
      $this->assertSame('node', $row->entity_type);
      $this->assertSame((string) $this->node->id(), $row->entity_id);
      $this->assertNull($row->entity_label);
      $this->assertNull($row->bundle);
      $this->assertEquals(($index < 3 ? $this->reviewer : $second)->id(), $row->uid);
      $this->assertEquals([
        'revision' => (int) $this->node->getRevisionId(),
        'language' => 'fr',
      ], $chain->decodeMetadata($row->metadata));
      $this->assertStringNotContainsString('Private', $row->metadata);
      $this->assertStringNotContainsString($stamp, $row->metadata);
    }
    $this->container->get('module_installer')->uninstall(['content_doctor_audit_chain']);
    $this->container->get('current_user')->setAccount($this->reviewer);
    $this->assertTrue($this->record('claim'));
    $this->assertEquals($rows, $this->rows());
  }

  /**
   * A missing audit mutex must leave the saved decision and stamp intact.
   */
  public function testUnavailableChain(): void {
    $this->enableModules(['key', 'encrypt', 'audit_chain', 'content_doctor_audit_chain']);
    $this->installConfig('audit_chain');
    // No mutex row in this fresh fixture until the normal install hook runs.
    $this->installSchema('audit_chain', ['audit_chain_log', 'audit_chain_mutex']);
    $this->container->get('current_user')->setAccount($this->reviewer);
    $logger = $this->createMock(LoggerInterface::class);
    $logger->expects($this->once())->method('log')
      ->with($this->anything(), 'Could not append the completed review action to Audit Chain.', $this->anything());
    $this->container->get('logger.factory')->get('content_doctor')->addLogger($logger);
    $stamp = $this->stamp();
    $this->assertTrue($this->record('claim', $stamp));
    $this->assertFalse($this->record('claim', $stamp));
    $this->assertSame([], $this->rows());
    $this->container->get('database')->insert('audit_chain_mutex')
      ->fields(['id' => 1, 'locked' => 1])->execute();
    $this->assertTrue($this->record('release'));
    $this->assertSame(['review_release'], array_column($this->rows(), 'operation'));
  }

}
