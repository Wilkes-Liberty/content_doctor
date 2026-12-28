<?php

namespace Drupal\content_doctor;

use Drupal\content_moderation\ContentModerationState;
use Drupal\Core\Database\Connection;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Lock\LockBackendInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Protects guided repairs with revision, access and transaction checks.
 */
final class DraftWriter {

  /**
   * Constructs the writer with optional moderation support.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
    private readonly Connection $database,
    private readonly LockBackendInterface $lock,
    private readonly ?object $transitions,
  ) {}

  /**
   * Checks the current account's transition to a non-default draft.
   */
  public function allowsDraft(NodeInterface $node): bool {
    if (!$this->transitions || !$node->hasField('moderation_state') || $node->get('moderation_state')->isEmpty()) {
      return FALSE;
    }
    foreach ($this->transitions->getValidTransitions($node, $this->account) as $transition) {
      $state = $transition->to();
      if ($state instanceof ContentModerationState && $state->id() === 'draft' && !$state->isPublishedState() && !$state->isDefaultRevisionState()) {
        return TRUE;
      }
    }
    return FALSE;
  }

  /**
   * Drupal versions before 11.5 release transactions on destruction.
   */
  private function finish(object $transaction): void {
    if (method_exists($transaction, 'commitOrRelease')) {
      $transaction->commitOrRelease();
    }
  }

  /**
   * Applies an in-memory repair to a fresh copy, then verifies draft isolation.
   *
   * The callback must check field access and compare the reviewed changes.
   * Supply the reviewed language to select an existing translation.
   * Returning FALSE cancels the save. Exceptions roll back related changes.
   */
  public function write(int $id, callable $prepare, string $message, ?string $langcode = NULL): bool {
    $key = 'content_doctor:node:' . $id;
    if (!$this->lock->acquire($key)) {
      return FALSE;
    }
    $storage = $this->manager->getStorage('node');
    try {
      $node = $storage->loadUnchanged($id);
      if ($langcode !== NULL) {
        if (!$node instanceof NodeInterface || !$node->hasTranslation($langcode)) {
          return FALSE;
        }
        $node = $node->getTranslation($langcode);
      }
      if (!$node instanceof NodeInterface || !$node->access('view') || !$node->access('update')
        || !$node->isPublished() || !$this->allowsDraft($node)
        || $storage->getLatestRevisionId($id) != $node->getRevisionId()) {
        return FALSE;
      }
      $original = $node->getRevisionId();
      $url = $node->toUrl()->toString();
      $transaction = $this->database->startTransaction();
      try {
        if (!$prepare($node)) {
          $transaction->rollBack();
          return FALSE;
        }
        $node->setNewRevision(TRUE);
        $node->set('moderation_state', 'draft');
        $node->setRevisionUserId($this->account->id());
        $node->setRevisionLogMessage($message);
        if ($node->validate()->count() || $storage->getLatestRevisionId($id) != $original) {
          $transaction->rollBack();
          return FALSE;
        }
        $node->save();
        $published = $storage->loadUnchanged($id);
        $language = $node->language()->getId();
        if ($node->isPublished() || $node->isDefaultRevision() || !$published instanceof NodeInterface
          || $published->getRevisionId() != $original || !$published->hasTranslation($language)
          || $published->getTranslation($language)->toUrl()->toString() !== $url) {
          $transaction->rollBack();
          return FALSE;
        }
        // Use the explicit commit API where available.
        $this->finish($transaction);
        unset($transaction);
        return TRUE;
      }
      catch (\Throwable $error) {
        $transaction->rollBack();
        throw $error;
      }
    }
    finally {
      $storage->resetCache([$id]);
      $this->lock->release($key);
    }
  }

}
