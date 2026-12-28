<?php

declare(strict_types=1);

namespace Drupal\content_doctor;

use Drupal\Component\Datetime\TimeInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\KeyValueStore\KeyValueExpirableFactoryInterface;
use Drupal\Core\KeyValueStore\KeyValueFactoryInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Records explicit editorial decisions without changing content or grants.
 */
final class ReviewLog {

  private const COLLECTION = 'content_doctor.reviews';
  private const MARKERS = 'content_doctor.reviewed';
  private const CLAIM_SECONDS = 604800;
  private const RETENTION_SECONDS = 7776000;

  /**
   * Constructs the review log.
   */
  public function __construct(
    private readonly Inspector $inspector,
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
    private readonly KeyValueExpirableFactoryInterface $records,
    private readonly LockBackendInterface $lock,
    private readonly TimeInterface $time,
    private readonly ?ModuleHandlerInterface $modules = NULL,
    private readonly ?KeyValueFactoryInterface $markers = NULL,
  ) {}

  /**
   * Describes a diagnostic review from the visible findings already on screen.
   */
  public function summary(NodeInterface $node, array $findings, bool $limited): array {
    $can_record = $this->account->hasPermission('record content doctor reviews');
    $can_approve = $this->account->hasPermission('approve content doctor reviews');
    if ((!$can_record && !$can_approve) || !$this->account->isAuthenticated()
      || !$this->account->hasPermission('review content doctor findings')
      || !$this->inspector->canReview($node) || !$node->isDefaultRevision()) {
      return [];
    }
    $key = $this->key($node);
    $record = $this->records->get(self::COLLECTION)->get($key, []);
    $owner = ($record['until'] ?? 0) > $this->time->getCurrentTime() ? $record['owner'] : NULL;
    $mine = $owner === (int) $this->account->id();
    $history = $record['history'] ?? [];
    // Omit display labels, which can depend on the interface language.
    $values = [];
    foreach ($findings as $row) {
      // A priority change requires a fresh review even for unchanged text.
      $values[] = array_map($this->inspector->priority(...), $row['codes']);
      $values[] = array_intersect_key($row, array_flip([
        'entity_type', 'id', 'revision', 'language', 'field', 'delta',
        'property', 'sha256', 'codes',
      ]));
    }
    $latest = $this->manager->getStorage('node')->getLatestRevisionId($node->id());
    $scan = hash('sha256', serialize([$key, $node->getRevisionId(), $latest, $values, $limited]));
    $current = !$limited && $latest == $node->getRevisionId() && ($record['scan'] ?? '') === $scan;
    $approved = $current && !empty($record['approved']);
    $actions = [];
    if ($can_record && !$owner) {
      $actions[] = 'claim';
    }
    if ($can_record && $mine) {
      $actions[] = 'rescan';
      if (!$limited && $latest == $node->getRevisionId()) {
        $actions[] = 'rollback';
      }
    }
    if ($owner && (($can_record && $mine) || $this->account->hasPermission('administer nodes'))) {
      $actions[] = 'release';
    }
    if ($can_approve && $owner && !$mine && $current && !$approved) {
      $actions[] = 'approve';
    }
    return [
      'state' => $approved ? 'approved' : ($owner ? ($mine ? 'mine' : 'assigned') : 'open'),
      'actions' => $actions,
      'history' => $history,
      'token' => hash('sha256', serialize([$scan, $this->account->id(), $record['version'] ?? NULL, $owner])),
      'scan' => $scan,
    ];
  }

  /**
   * Recomputes the visible findings and checks ownership inside the lock.
   */
  public function record(int $id, string $language, string $action, string $token): bool {
    $lock = 'content_doctor:node:' . $id;
    if (!$this->account->isAuthenticated() || !$this->account->hasPermission('review content doctor findings')
      || !$this->lock->acquire($lock, 60)) {
      return FALSE;
    }
    try {
      $node = $this->manager->getStorage('node')->loadUnchanged($id);
      if (!$node instanceof NodeInterface || !$node->hasTranslation($language)) {
        return FALSE;
      }
      $translation = $node->getTranslation($language);
      $findings = $this->inspector->review($translation, $limited);
      $summary = $this->summary($translation, $findings, $limited);
      if (!$summary || !hash_equals($summary['token'], $token) || !in_array($action, $summary['actions'], TRUE)) {
        return FALSE;
      }
      $now = $this->time->getCurrentTime();
      $active = in_array($action, ['claim', 'rescan', 'rollback'], TRUE);
      $history = $summary['history'];
      $history[] = [
        'action' => $action,
        'time' => $now,
        'revision' => $node->getRevisionId(),
        'count' => in_array($action, ['rescan', 'rollback'], TRUE) ? count($findings) : NULL,
        'limited' => $limited,
      ];
      $this->records->get(self::COLLECTION)->setWithExpire($this->key($translation), [
        'version' => bin2hex(random_bytes(16)),
        'owner' => $active ? (int) $this->account->id() : NULL,
        'until' => $active ? $now + self::CLAIM_SECONDS : 0,
        'scan' => in_array($action, ['rescan', 'rollback', 'approve'], TRUE) ? $summary['scan'] : NULL,
        'approved' => $action === 'approve',
        'history' => array_slice($history, -20),
      ], self::RETENTION_SECONDS);
      $this->markers?->get(self::MARKERS)->set($this->key($translation), 1);
      // Notify observers once after storage, before releasing the review lock.
      $this->modules?->invokeAll('content_doctor_review_recorded', [
        $action,
        $id,
        (int) $node->getRevisionId(),
        $translation->language()->getId(),
      ]);
      return TRUE;
    }
    finally {
      $this->lock->release($lock);
    }
  }

  /**
   * Clears the language-specific log when its translation is removed.
   */
  public function forget(NodeInterface $translation): void {
    $key = $this->key($translation);
    $this->records->get(self::COLLECTION)->delete($key);
    $this->markers?->get(self::MARKERS)->delete($key);
  }

  /**
   * Returns stored history without checking whether the viewer can record.
   *
   * @return array
   *   The recorded events, or an empty list when none remain.
   */
  public function history(NodeInterface $node): array {
    $record = $this->records->get(self::COLLECTION)->get($this->key($node), []);
    return $record['history'] ?? [];
  }

  /**
   * Reports whether a review was recorded before the 90-day history expired.
   */
  public function wasRecorded(NodeInterface $node): bool {
    return (bool) $this->markers?->get(self::MARKERS)->get($this->key($node));
  }

  /**
   * Keeps records separate even when numeric IDs are reused.
   */
  private function key(NodeInterface $node): string {
    return $node->uuid() . ':' . $node->language()->getId();
  }

}
