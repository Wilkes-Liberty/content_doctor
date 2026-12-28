<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Kernel;

use Drupal\content_doctor\Form\Report;
use Drupal\content_doctor\Form\Review;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\Core\Form\FormState;
use Drupal\Core\Logger\RfcLogLevel;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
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

/**
 * Checks expired review history, Audit Chain pointers and silent views.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class ExpiredHistoryTest extends KernelTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = [
    'system', 'user', 'field', 'filter', 'text', 'language', 'node',
    'dblog', 'content_doctor',
  ];

  /**
   * The published article under review.
   */
  private NodeInterface $node;

  /**
   * The reviewer who records scans.
   */
  private UserInterface $reviewer;

  /**
   * {@inheritdoc}
   */
  protected function setUp(): void {
    parent::setUp();
    $this->installEntitySchema('user');
    $this->installEntitySchema('node');
    $this->installSchema('user', ['users_data']);
    $this->installSchema('node', ['node_access']);
    $this->installSchema('dblog', ['watchdog']);
    $this->installConfig(['system', 'user', 'language', 'field', 'node']);
    ConfigurableLanguage::createFromLangcode('fr')->save();
    User::create(['uid' => 1, 'name' => 'root', 'status' => 1])->save();
    Role::create(['id' => 'reviewer', 'label' => 'Reviewer'])
      ->grantPermission('access content')
      ->grantPermission('review content doctor findings')
      ->grantPermission('record content doctor reviews')
      ->grantPermission('approve content doctor reviews')
      ->save();
    $this->reviewer = $this->account('first');
    NodeType::create(['type' => 'article', 'name' => 'Article'])->save();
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
    $this->node = Node::create([
      'type' => 'article',
      'title' => 'River',
      'langcode' => 'en',
      'status' => 1,
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ]);
    $this->node->addTranslation('fr', [
      'title' => 'Fleuve',
      'status' => 1,
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ]);
    $this->node->save();
    $this->container->get('current_user')->setAccount($this->reviewer);
  }

  /**
   * Creates an ordinary reviewer account.
   */
  private function account(string $name, array $roles = ['reviewer']): UserInterface {
    $account = User::create([
      'name' => $name,
      'roles' => $roles,
      'status' => 1,
    ]);
    $account->save();
    return $account;
  }

  /**
   * Records a review action through the same API as the form.
   */
  private function record(string $action, string $language = 'en'): bool {
    $translation = $this->node->getTranslation($language);
    $findings = $this->container->get(Inspector::class)->review($translation, $limited);
    $token = $this->container->get(ReviewLog::class)->summary($translation, $findings, $limited)['token'];
    return $this->container->get(ReviewLog::class)->record((int) $this->node->id(), $language, $action, $token);
  }

  /**
   * Drops the expiring local history while leaving the recorded marker.
   */
  private function expire(string $language = 'en'): void {
    $this->container->get('keyvalue.expirable')
      ->get('content_doctor.reviews')
      ->delete($this->node->uuid() . ':' . $language);
  }

  /**
   * Builds the review form for a translation.
   */
  private function reviewForm(string $language = 'en'): array {
    $this->container->get('request_stack')->getCurrentRequest()->query->set('translation', $language);
    return Review::create($this->container)->buildForm([], new FormState(), $this->node);
  }

  /**
   * Builds the report form filtered to this article.
   */
  private function reportForm(): array {
    $this->container->get('request_stack')->getCurrentRequest()->query->replace([
      'title' => 'River',
      'rule' => 'script',
      'severity' => 'high',
    ]);
    return Report::create($this->container)->buildForm([], new FormState());
  }

  /**
   * Returns the expired-history notice markup, if present.
   */
  private function notice(array $form): string {
    if (!isset($form['record']['expired']['#value'])) {
      return '';
    }
    return (string) $form['record']['expired']['#value'];
  }

  /**
   * Counts Audit Chain rows for this consumer, if the table exists.
   */
  private function chainRows(): int {
    $database = $this->container->get('database');
    if (!$database->schema()->tableExists('audit_chain_log')) {
      return 0;
    }
    return (int) $database->select('audit_chain_log', 'a')
      ->condition('channel', 'content_doctor')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Counts watchdog entries at error severity or worse.
   */
  private function errors(): int {
    return (int) $this->container->get('database')->select('watchdog', 'w')
      ->condition('severity', RfcLogLevel::WARNING, '<=')
      ->condition('type', ['content_doctor', 'audit_chain', 'php'], 'IN')
      ->countQuery()
      ->execute()
      ->fetchField();
  }

  /**
   * Installs Audit Chain and the optional observer when they are available.
   */
  private function installChain(): void {
    if (!$this->container->get('extension.list.module')->exists('audit_chain')
      || version_compare(\Drupal::VERSION, '11.4.0', '<')) {
      $this->markTestSkipped('Install Audit Chain 1.14.2 or later on Drupal 11.4.');
    }
    $this->container->get('module_installer')->install([
      'key',
      'encrypt',
      'audit_chain',
      'content_doctor_audit_chain',
    ]);
    $this->container->get('current_user')->setAccount($this->reviewer);
  }

  /**
   * Grants the Audit Chain report permission to a dedicated role.
   */
  private function grantChainView(UserInterface $account): void {
    $role = Role::create(['id' => 'auditor', 'label' => 'Auditor']);
    $role->grantPermission('view audit chain reports')->save();
    $account->addRole('auditor');
    $account->save();
  }

  /**
   * Approves the current English scan with a second reviewer.
   */
  private function approveEnglish(): void {
    $this->assertTrue($this->record('claim'));
    $this->assertTrue($this->record('rescan'));
    $second = $this->account('second');
    $this->container->get('current_user')->setAccount($second);
    $this->assertTrue($this->record('approve'));
    $this->container->get('current_user')->setAccount($this->reviewer);
  }

  /**
   * Leaves never-reviewed translations on the existing empty state.
   */
  public function testNeverReviewedEmptyStateUnchanged(): void {
    $form = $this->reviewForm();
    $this->assertArrayNotHasKey('expired', $form['record']);
    $this->assertSame('No reviews recorded.', (string) $form['record']['history']['#empty']);
    $this->assertSame([], $form['record']['history']['#rows']);
    $this->assertStringNotContainsString('private_marker', json_encode($form, JSON_THROW_ON_ERROR));
  }

  /**
   * Keeps the history table when the 90-day record is still present.
   */
  public function testRecentHistoryUnchanged(): void {
    $this->assertTrue($this->record('claim'));
    $form = $this->reviewForm();
    $this->assertArrayNotHasKey('expired', $form['record']);
    $this->assertCount(1, $form['record']['history']['#rows']);
    $this->assertArrayHasKey('#empty', $form['record']['history']);
    $report = $this->reportForm();
    $cell = $report['results']['#rows'][0][3]['data'];
    $this->assertSame('item_list', $cell['#theme']);
    $this->assertArrayNotHasKey('history', $cell);
  }

  /**
   * Expired history without Audit Chain states the loss and adds no link.
   */
  public function testExpiredWithoutAuditChain(): void {
    $this->assertFalse($this->container->get('module_handler')->moduleExists('audit_chain'));
    $this->assertTrue($this->record('claim'));
    $this->expire();
    $errors = $this->errors();
    $form = $this->reviewForm();
    $notice = $this->notice($form);
    $this->assertStringContainsString('has expired', $notice);
    $this->assertStringNotContainsString('Audit Chain', $notice);
    $this->assertStringNotContainsString('href=', $notice);
    $this->assertArrayNotHasKey('#empty', $form['record']['history']);
    $french = $this->reviewForm('fr');
    $this->assertArrayNotHasKey('expired', $french['record']);
    $this->assertSame('No reviews recorded.', (string) $french['record']['history']['#empty']);
    $report = $this->reportForm();
    $cell = $report['results']['#rows'][0][3]['data'];
    $this->assertNotEmpty($cell['history']);
    $this->assertStringContainsString('has expired', (string) $cell['history'][0]['#value']);
    $this->assertStringNotContainsString('href=', (string) $cell['history'][0]['#value']);
    $this->assertSame($errors, $this->errors());
    $this->assertSame($this->node->getRevisionId(), $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->node->id())->getRevisionId());
  }

  /**
   * Permitted reviewers get a working Audit Chain pointer after expiry.
   */
  public function testExpiredWithAuditChainPointer(): void {
    $this->installChain();
    $this->grantChainView($this->reviewer);
    $this->container->get('current_user')->setAccount($this->reviewer);
    $this->approveEnglish();
    $before = $this->chainRows();
    $this->assertGreaterThan(0, $before);
    $this->expire();
    $errors = $this->errors();
    $form = $this->reviewForm();
    $notice = $this->notice($form);
    $this->assertStringContainsString('kept in', $notice);
    $this->assertStringContainsString('admin/reports/audit-chain', $notice);
    $this->assertStringContainsString('href=', $notice);
    $this->assertStringNotContainsString('private_marker', $notice);
    $this->reviewForm();
    $this->assertSame($before, $this->chainRows());
    $this->assertSame($errors, $this->errors());
    $french = $this->reviewForm('fr');
    $this->assertArrayNotHasKey('expired', $french['record']);
    $report = $this->reportForm();
    $cell = $report['results']['#rows'][0][3]['data'];
    $this->assertStringContainsString('admin/reports/audit-chain', (string) $cell['history'][0]['#value']);
    $this->assertSame($before, $this->chainRows());
    $this->assertFalse($this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($this->node->id())->isNew());
  }

  /**
   * Reviewers without Audit Chain view access see no link or extra detail.
   */
  public function testExpiredWithoutViewAccess(): void {
    $this->installChain();
    $this->approveEnglish();
    $this->expire();
    $form = $this->reviewForm();
    $notice = $this->notice($form);
    $this->assertStringContainsString('kept in Audit Chain', $notice);
    $this->assertStringNotContainsString('href=', $notice);
    $this->assertStringNotContainsString('admin/reports/audit-chain', $notice);
    $this->assertStringNotContainsString('private_marker', $notice);
    $report = $this->reportForm();
    $html = (string) $report['results']['#rows'][0][3]['data']['history'][0]['#value'];
    $this->assertStringContainsString('kept in Audit Chain', $html);
    $this->assertStringNotContainsString('href=', $html);
  }

  /**
   * A claim without approval is not presented as an Audit Chain pointer.
   */
  public function testExpiredClaimIsNotAnApprovalPointer(): void {
    $this->installChain();
    $this->grantChainView($this->reviewer);
    $this->container->get('current_user')->setAccount($this->reviewer);
    $this->assertTrue($this->record('claim'));
    $this->assertGreaterThan(0, $this->chainRows());
    $this->expire();
    $notice = $this->notice($this->reviewForm());
    $this->assertStringContainsString('has expired', $notice);
    $this->assertStringNotContainsString('href=', $notice);
  }

}
