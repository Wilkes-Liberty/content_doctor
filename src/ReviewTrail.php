<?php

declare(strict_types=1);

namespace Drupal\content_doctor;

use Drupal\Core\Database\Connection;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Points reviewers to Audit Chain after the local 90-day history expires.
 */
final class ReviewTrail {

  use StringTranslationTrait;

  /**
   * Approval row ids already read for this request, keyed by translation.
   *
   * @var array<string, int|null>
   */
  private array $approvals = [];

  /**
   * Constructs the expired-history pointer.
   */
  public function __construct(
    private readonly ModuleHandlerInterface $modules,
    private readonly Connection $database,
    private readonly AccountInterface $account,
    private readonly ?object $chain = NULL,
  ) {}

  /**
   * Builds an accessible notice when the translation's local history is gone.
   *
   * Viewing this notice never records a review or appends an audit row.
   *
   * @param \Drupal\node\NodeInterface $node
   *   The translation being reviewed.
   * @param array $history
   *   The local history still stored for this translation.
   * @param bool $recorded
   *   Whether a local review was recorded before the history expired.
   *
   * @return array
   *   A render array, or empty when the 90-day history still applies or
   *   nothing was ever recorded.
   */
  public function notice(NodeInterface $node, array $history, bool $recorded): array {
    $approval = $history ? NULL : $this->approval($node);
    if ($history || (!$recorded && !$approval)) {
      return [];
    }
    $url = $approval ? $this->viewUrl() : NULL;
    $message = $url
      ? $this->t('Review history older than 90 days is kept in <a href=":url">Audit Chain</a>.', [
        ':url' => $url->toString(),
      ])
      : ($approval
        ? $this->t('Review history older than 90 days is kept in Audit Chain.')
        : $this->t('Review history older than 90 days has expired.'));
    return [
      '#type' => 'html_tag',
      '#tag' => 'p',
      '#attributes' => [
        'class' => ['content-doctor-expired-history'],
        'role' => 'status',
      ],
      '#value' => $message,
    ];
  }

  /**
   * Returns the latest matching approval row id, if one can be read.
   */
  private function approval(NodeInterface $node): ?int {
    $cid = $node->uuid() . ':' . $node->language()->getId();
    if (array_key_exists($cid, $this->approvals)) {
      return $this->approvals[$cid];
    }
    $this->approvals[$cid] = $this->lookup($node);
    return $this->approvals[$cid];
  }

  /**
   * Reads the latest matching approval without writing to the chain.
   */
  private function lookup(NodeInterface $node): ?int {
    if (!$this->modules->moduleExists('audit_chain')) {
      return NULL;
    }
    try {
      if (!$this->database->schema()->tableExists('audit_chain_log')) {
        return NULL;
      }
      $fields = ['id', 'metadata'];
      if ($this->database->schema()->fieldExists('audit_chain_log', 'encryption_profile')) {
        $fields[] = 'encryption_profile';
      }
      $rows = $this->database->select('audit_chain_log', 'a')
        ->fields('a', $fields)
        ->condition('channel', 'content_doctor')
        ->condition('operation', 'review_approve')
        ->condition('entity_type', 'node')
        ->condition('entity_id', (string) $node->id())
        ->orderBy('id', 'DESC')
        ->range(0, 12)
        ->execute()
        ->fetchAll();
    }
    catch (\Throwable) {
      // A missing table or query error must not interrupt the review screen.
      return NULL;
    }
    $language = $node->language()->getId();
    foreach ($rows as $row) {
      $meta = [];
      if ($this->chain && method_exists($this->chain, 'decodeMetadata')) {
        try {
          $meta = $this->chain->decodeMetadata(
            (string) ($row->metadata ?? ''),
            (string) ($row->encryption_profile ?? ''),
          );
        }
        catch (\Throwable) {
          // Encrypted metadata that cannot be read still matches this language.
          $meta = [];
        }
      }
      if (($meta['language'] ?? $language) === $language) {
        return (int) $row->id;
      }
    }
    return NULL;
  }

  /**
   * Returns the Audit Chain report URL when the current account may open it.
   */
  private function viewUrl(): ?Url {
    try {
      $url = Url::fromRoute('audit_chain.dashboard');
    }
    catch (\Throwable) {
      // A missing dashboard route is treated as no view access.
      return NULL;
    }
    return $url->access($this->account) ? $url : NULL;
  }

}
