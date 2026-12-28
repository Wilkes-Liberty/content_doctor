<?php

declare(strict_types=1);

namespace Drupal\content_doctor_audit_chain\Hook;

use Drupal\audit_chain\AuditChainLoggerInterface;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Logger\LoggerChannelFactoryInterface;

/**
 * Appends completed diagnostic review actions to Audit Chain.
 */
final class ReviewHooks {

  /**
   * Constructs the review observer.
   */
  public function __construct(
    private readonly AuditChainLoggerInterface $chain,
    private readonly LoggerChannelFactoryInterface $loggers,
  ) {}

  /**
   * Implements hook_content_doctor_review_recorded().
   */
  #[Hook('content_doctor_review_recorded')]
  public function record(string $action, int $node_id, int $revision_id, string $language): void {
    $operation = match ($action) {
      'claim' => 'review_claim',
      'rescan' => 'review_rescan',
      'rollback' => 'review_rollback_scan',
      'release' => 'review_release',
      'approve' => 'review_approve',
      default => NULL,
    };
    if ($operation === NULL) {
      return;
    }
    $metadata = [
      'entity_type' => 'node',
      'id' => $node_id,
      'revision' => $revision_id,
    ];
    if (preg_match('/^[a-zA-Z][a-zA-Z0-9_-]{0,11}$/D', $language)) {
      $metadata['language'] = $language;
    }
    try {
      $this->chain->log('content_doctor', $operation, $metadata);
    }
    catch (\Throwable) {
      // The review is already stored. Do not prompt a duplicate submission.
      try {
        $this->loggers->get('content_doctor')->error('Could not append the completed review action to Audit Chain.');
      }
      catch (\Throwable) {
        // A secondary logging outage must also leave the review intact.
      }
    }
  }

}
