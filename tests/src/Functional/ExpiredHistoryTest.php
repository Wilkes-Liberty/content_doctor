<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\Core\Logger\RfcLogLevel;
use Drupal\field\Entity\FieldConfig;
use Drupal\field\Entity\FieldStorageConfig;
use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use Drupal\user\UserInterface;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks expired review notices over HTTP without writing content or audits.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class ExpiredHistoryTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'dblog', 'content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Counts stored errors for this module and PHP.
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
   * Creates a published article with a stored script finding.
   */
  private function article(UserInterface $owner): int {
    $this->drupalCreateContentType(['type' => 'article']);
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
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'River',
      'status' => 1,
      'uid' => $owner->id(),
      'field_copy' => ['value' => '<script>private_marker</script>'],
    ]);
    return (int) $node->id();
  }

  /**
   * Drops the expiring history for the default translation.
   */
  private function expire(int $id): void {
    $node = $this->container->get('entity_type.manager')->getStorage('node')->load($id);
    $this->container->get('keyvalue.expirable')
      ->get('content_doctor.reviews')
      ->delete($node->uuid() . ':' . $node->language()->getId());
  }

  /**
   * Expired history without Audit Chain stays readable and unlinked.
   */
  public function testExpiredNoticeWithoutAuditChain(): void {
    $this->drupalPlaceBlock('system_main_block');
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'record content doctor reviews',
    ]);
    $id = $this->article($reviewer);
    $this->drupalLogin($reviewer);
    $path = 'admin/content/content-doctor/' . $id;
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('No reviews recorded.');
    $assert->elementNotExists('css', '.content-doctor-expired-history');
    $this->submitForm([], 'Assign to me');
    $assert->pageTextContains('Review updated. Content has not changed.');
    $this->expire($id);
    $errors = $this->errors();
    $this->drupalGet($path);
    $assert->statusCodeEquals(200);
    $assert->elementExists('css', '.content-doctor-expired-history');
    $assert->pageTextContains('Review history older than 90 days has expired.');
    $assert->linkNotExists('Audit Chain');
    $assert->responseNotContains('admin/reports/audit-chain');
    $assert->responseNotContains('private_marker');
    $assert->buttonNotExists('Save unpublished draft');
    $this->drupalGet('admin/content/content-doctor');
    $assert->pageTextContains('Review history older than 90 days has expired.');
    $assert->linkNotExists('Audit Chain');
    $this->assertSame($errors, $this->errors());
    $this->assertEquals(
      $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($id)->getRevisionId(),
      $this->container->get('entity_type.manager')->getStorage('node')->load($id)->getRevisionId(),
    );
  }

  /**
   * Permitted reviewers follow the Audit Chain pointer; others see no link.
   */
  public function testExpiredNoticeRespectsAuditChainAccess(): void {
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
    $this->drupalPlaceBlock('system_main_block');
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'record content doctor reviews',
      'approve content doctor reviews',
    ]);
    $id = $this->article($reviewer);
    $this->drupalLogin($reviewer);
    $path = 'admin/content/content-doctor/' . $id;
    $this->drupalGet($path);
    $this->submitForm([], 'Assign to me');
    $this->submitForm([], 'Record a new scan');
    $approver = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'approve content doctor reviews',
      'view audit chain reports',
    ]);
    $this->drupalLogin($approver);
    $this->drupalGet($path);
    $this->submitForm([], 'Approve findings');
    $before = (int) $this->container->get('database')->select('audit_chain_log', 'a')
      ->condition('channel', 'content_doctor')
      ->countQuery()
      ->execute()
      ->fetchField();
    $this->expire($id);
    $errors = $this->errors();
    $this->drupalGet($path);
    $assert = $this->assertSession();
    $assert->elementExists('css', '.content-doctor-expired-history');
    $assert->linkExists('Audit Chain');
    $assert->linkByHrefExists('/admin/reports/audit-chain');
    $this->clickLink('Audit Chain');
    $assert->statusCodeEquals(200);
    $this->drupalGet('admin/content/content-doctor');
    $assert->linkExists('Audit Chain');
    $this->drupalLogin($reviewer);
    $this->drupalGet($path);
    $assert->pageTextContains('Review history older than 90 days is kept in Audit Chain.');
    $assert->linkNotExists('Audit Chain');
    $assert->responseNotContains('admin/reports/audit-chain');
    $roles = $reviewer->getRoles(TRUE);
    $denied = Role::load(reset($roles));
    $this->assertNotNull($denied);
    $this->assertFalse($denied->hasPermission('view audit chain reports'));
    $this->assertSame($before, (int) $this->container->get('database')->select('audit_chain_log', 'a')
      ->condition('channel', 'content_doctor')
      ->countQuery()
      ->execute()
      ->fetchField());
    $this->assertSame($errors, $this->errors());
  }

}
