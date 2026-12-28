<?php

namespace Drupal\content_doctor;

use Drupal\content_doctor\Plugin\RuleManager;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityPublishedInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Field\FieldItemListInterface;
use Drupal\Core\Plugin\Context\Context;
use Drupal\Core\Plugin\Context\ContextDefinition;
use Drupal\Core\Plugin\Context\EntityContext;
use Drupal\Core\Session\AccountInterface;
use Drupal\entity_usage\EntityUsageInterface;
use Drupal\field_guard\FieldAccess;
use Drupal\layout_builder\SectionStorage\SectionStorageManagerInterface;
use Drupal\node\NodeInterface;

/**
 * Produces field locations and diagnostic codes without collecting raw markup.
 */
final class Inspector {

  /**
   * Constructs the inspector.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly ModuleHandlerInterface $modules,
    private readonly ?SectionStorageManagerInterface $layouts = NULL,
    private readonly ?RuleManager $ruleManager = NULL,
    private readonly ?ConfigFactoryInterface $config = NULL,
    private readonly ?AccountInterface $account = NULL,
    private readonly ?EntityUsageInterface $usage = NULL,
    private readonly ?FieldAccess $guard = NULL,
  ) {}

  /**
   * Stateless rule instances shared across values within this scan.
   *
   * @var \Drupal\content_doctor\Plugin\RuleInterface[]|null
   */
  private ?array $rules = NULL;

  /**
   * Resolves a configured priority or falls back to the built-in ranking.
   */
  public function priority(string $code): string {
    $priority = $this->config?->get('content_doctor.settings')->get('severity.' . $code);
    return in_array($priority, ['high', 'medium', 'low'], TRUE) ? $priority : Markup::severity($code);
  }

  /**
   * Applies the same priority policy to report and inventory filters.
   */
  public function matches(array $codes, string $rule, string $severity): bool {
    return Markup::matches($codes, $rule, $severity, $this->priority(...));
  }

  /**
   * Checks the metadata displayed in a report, review or inventory row.
   */
  public function canReview(ContentEntityInterface $entity, bool $check_access = TRUE): bool {
    if ($check_access && !$entity->access('view')) {
      return FALSE;
    }
    // Report and review stay on published translations. Inventory still
    // inspects unpublished default revisions when entity grants are skipped.
    if ($check_access && $entity instanceof EntityPublishedInterface && !$entity->isPublished()) {
      return FALSE;
    }
    $keys = ['id', 'revision', 'langcode'];
    if ($check_access && $entity instanceof NodeInterface) {
      $keys[] = 'label';
    }
    foreach ($keys as $key) {
      $name = $entity->getEntityType()->getKey($key);
      if ($name && !$this->visible($entity->get($name), $check_access)) {
        return FALSE;
      }
    }
    return TRUE;
  }

  /**
   * Keeps Field Guard active even on trusted inventory and layout paths.
   */
  private function visible(FieldItemListInterface $items, bool $check_access): bool {
    if ($check_access) {
      return $items->access('view');
    }
    // Field Guard is a veto, never a substitute for Drupal access grants.
    return !$this->guard || ($this->account && !$this->guard
      ->entityFieldAccess('view', $items->getFieldDefinition(), $this->account, $items)->isForbidden());
  }

  /**
   * Examines one translation. Only the operator inventory skips entity grants.
   */
  public function inspect(ContentEntityInterface $entity, bool $check_access = TRUE): array {
    $results = [];
    if (!$this->canReview($entity, $check_access)) {
      return [];
    }
    foreach ($entity->getFields() as $field => $items) {
      $definition = $items->getFieldDefinition();
      if ($definition->isComputed() || !in_array($definition->getType(), [
        'text', 'text_long', 'text_with_summary', 'string_long',
      ], TRUE) || !$this->visible($items, $check_access)) {
        continue;
      }
      foreach ($items as $delta => $item) {
        $values = $item->getValue();
        foreach (['value', 'summary'] as $property) {
          $value = $values[$property] ?? '';
          if (!is_string($value) || $value === '') {
            continue;
          }
          $this->rules ??= $this->ruleManager?->rules() ?? [];
          $codes = Markup::findings($value, $this->rules);
          $context = [
            'entity_type' => $entity->getEntityTypeId(),
            'id' => $entity->id(),
            'revision' => $entity->getRevisionId(),
            'language' => $entity->language()->getId(),
            'field' => $field,
            'delta' => $delta,
            'property' => $property,
          ];
          $this->modules->alter('content_doctor_findings', $codes, $context, $value);
          if ($codes) {
            $results[] = $context + [
              'sha256' => hash('sha256', $value),
              'codes' => array_values(array_unique($codes)),
            ];
          }
        }
      }
    }
    return $results;
  }

  /**
   * Inspects visible nested content once per revision and language.
   *
   * References follow a bounded breadth-first search. Keep the first visible
   * path to a shared finding. The CLI inventories stored entities separately.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $entity
   *   The translation being reviewed.
   * @param bool|null $limited
   *   TRUE if the traversal exceeded its allowance.
   * @param \Drupal\node\NodeInterface[]|null $hosts
   *   Pass an empty array on individual reviews to request other visible
   *   node translations that currently reference a flagged component.
   *
   * @param-out bool $limited
   */
  public function review(ContentEntityInterface $entity, ?bool &$limited = NULL, ?array &$hosts = NULL): array {
    $limited = FALSE;
    if ($hosts !== NULL) {
      $hosts = [];
    }
    if (!$this->canReview($entity)) {
      return [];
    }
    $language = $entity->language()->getId();
    $results = $this->inspect($entity);
    $pending = [[$entity, []]];
    $seen = [];
    $remaining = 32;
    // Never request an unbounded index on older Entity Usage versions.
    $lookups = $hosts !== NULL && $this->usage
      && $this->account?->hasPermission('access entity usage statistics')
      && $this->account->hasPermission('review content doctor findings')
      && (new \ReflectionMethod($this->usage, 'listSources'))->getNumberOfParameters() >= 3 ? 4 : 0;
    $references = 32;
    $checked = [];
    while ($pending) {
      [$parent, $trail] = array_shift($pending);
      foreach ($this->references($parent) as [$field, $delta, $child]) {
        if (--$remaining < 0) {
          $limited = TRUE;
          return $results;
        }
        if (!$child instanceof ContentEntityInterface || !$child->hasTranslation($language)) {
          continue;
        }
        $translation = $child->getTranslation($language);
        $key = implode(':', [$child->getEntityTypeId(), $child->id(), $child->getRevisionId(), $language]);
        if (isset($seen[$key]) || !$this->canReview($translation)
          || (!$translation->isDefaultRevision() && !$translation->access('view revision'))) {
          continue;
        }
        $seen[$key] = TRUE;
        $path = [...$trail, [$field, $delta + 1, $parent->getFieldDefinition($field)->getLabel()]];
        $findings = $this->inspect($translation);
        if ($findings && $hosts !== NULL && $lookups > 0 && $references > 0
          && $translation->isDefaultRevision() && $translation->getUntranslated()->access('view')) {
          $this->collectHosts($entity, $translation, $hosts, $references, $lookups, $checked);
        }
        foreach ($findings as $result) {
          $results[] = $result + [
            'parent_field' => $path[0][0],
            'position' => $path[0][1],
            'trail' => $path,
            'label' => $translation->getFieldDefinition($result['field'])->getLabel(),
          ];
        }
        $pending[] = [$translation, $path];
      }
    }
    return $results;
  }

  /**
   * Verifies bounded index hints against current revisions and field access.
   *
   * @param \Drupal\Core\Entity\ContentEntityInterface $origin
   *   The node being reviewed.
   * @param \Drupal\Core\Entity\ContentEntityInterface $target
   *   A visible translation of a flagged component.
   * @param \Drupal\node\NodeInterface[] $hosts
   *   Other verified translations keyed by node ID.
   * @param int $remaining
   *   Remaining references allowed across all checks.
   * @param int $lookups
   *   Remaining index queries across this review.
   * @param array $checked
   *   Already checked targets, including intermediate Paragraphs.
   */
  private function collectHosts(
    ContentEntityInterface $origin,
    ContentEntityInterface $target,
    array &$hosts,
    int &$remaining,
    int &$lookups,
    array &$checked,
  ): void {
    $language = $target->language()->getId();
    $pending = [$target];
    while ($pending && $lookups > 0 && $remaining > 0) {
      $target = array_shift($pending);
      $key = $target->getEntityTypeId() . ':' . $target->id();
      if (isset($checked[$key])) {
        continue;
      }
      $checked[$key] = TRUE;
      $lookups--;
      foreach ($this->usage->listSources($target, FALSE, 5) as $source) {
        if ($remaining <= 0) {
          return;
        }
        $type = $source['source_type'];
        $id = $source['source_id'];
        if ($source['source_langcode'] !== $language || !in_array($type, ['node', 'paragraph'], TRUE)
          || !$this->manager->hasDefinition($type)
          || ($type === 'node' && ($id == $origin->id() || isset($hosts[$id])))) {
          continue;
        }
        // Recheck access after a host was withdrawn in this same request.
        $this->manager->getAccessControlHandler($type)->resetCache();
        $entity = $this->manager->getStorage($type)->loadUnchanged($id);
        if (!$entity instanceof ContentEntityInterface || !$entity->hasTranslation($language)
          || $entity->getRevisionId() != $source['source_vid'] || !$entity->access('view')) {
          continue;
        }
        $host = $entity->getTranslation($language);
        if (!$this->canReview($host) || !$this->referencesTarget($host, $source['field_name'], $target, $remaining)) {
          continue;
        }
        if ($type === 'paragraph') {
          // Entity Usage 2.x tracks a nested Paragraph as an individual source.
          $pending[] = $host;
        }
        elseif ($host instanceof NodeInterface) {
          $hosts[$id] = $host;
        }
      }
    }
  }

  /**
   * Revalidates the full visible path behind an inline or direct index entry.
   */
  private function referencesTarget(ContentEntityInterface $host, string $field, ContentEntityInterface $target, int &$remaining): bool {
    $language = $host->language()->getId();
    $pending = [[$host, $field]];
    $seen = [];
    while ($pending && $remaining > 0) {
      [$parent, $only] = array_shift($pending);
      foreach ($this->references($parent, $only) as [, , $child]) {
        if (--$remaining < 0) {
          return FALSE;
        }
        if (!$child instanceof ContentEntityInterface || !$child->hasTranslation($language)) {
          continue;
        }
        $translation = $child->getTranslation($language);
        if (!$translation->isDefaultRevision() || !$this->canReview($translation)) {
          continue;
        }
        if ($target->getEntityTypeId() === $translation->getEntityTypeId()
          && $target->id() == $translation->id() && $target->getRevisionId() == $translation->getRevisionId()) {
          return TRUE;
        }
        // Entity Usage 5.x associates nested targets with the outer node field.
        if ($translation->getEntityTypeId() === 'paragraph' && !isset($seen[$translation->id()])) {
          $seen[$translation->id()] = TRUE;
          $pending[] = [$translation, NULL];
        }
      }
    }
    return FALSE;
  }

  /**
   * Reads saved references only. Never instantiate or render a layout plugin.
   */
  private function references(ContentEntityInterface $entity, ?string $only = NULL): \Generator {
    foreach ($entity->getFields() as $field => $items) {
      $definition = $items->getFieldDefinition();
      if (($only !== NULL && $only !== $field) || $definition->isComputed()) {
        continue;
      }
      if (in_array($definition->getType(), ['entity_reference', 'entity_reference_revisions'], TRUE)
        && in_array($definition->getSetting('target_type'), ['paragraph', 'media', 'block_content'], TRUE)
        && $items->access('view')) {
        foreach ($items as $delta => $item) {
          yield [$field, $delta, $item->get('entity')->getValue()];
        }
      }
    }

    // Core hides the raw layout field. Use the same access decision as the
    // saved overrides UI, which also handles non-default translations.
    $field = 'layout_builder__layout';
    if (($only !== NULL && $only !== $field) || !$this->layouts || !$entity->hasField($field)
      || !$this->visible($entity->get($field), FALSE) || $entity->get($field)->isEmpty() || !$this->manager->hasDefinition('block_content')) {
      return;
    }
    $layout = $this->layouts->load('overrides', [
      'entity' => EntityContext::fromEntity($entity),
      'view_mode' => new Context(new ContextDefinition('string'), 'default'),
    ]);
    if (!$layout || !$layout->access('view')) {
      return;
    }
    $storage = $this->manager->getStorage('block_content');
    foreach ($layout->getSections() as $delta => $section) {
      foreach ($section->getComponents() as $component) {
        $configuration = $component->get('configuration');
        $id = $configuration['id'] ?? '';
        if (!is_string($id)) {
          continue;
        }
        if (str_starts_with($id, 'inline_block:') && empty($configuration['block_serialized'])
          && !empty($configuration['block_revision_id']) && is_numeric($configuration['block_revision_id'])) {
          yield [$field, $delta, $storage->loadRevision($configuration['block_revision_id'])];
        }
        elseif (str_starts_with($id, 'block_content:')) {
          $blocks = $storage->loadByProperties(['uuid' => substr($id, 14)]);
          yield [$field, $delta, reset($blocks)];
        }
      }
    }
  }

  /**
   * Streams a trusted CLI inventory, with bounded entity and revision loads.
   *
   * @param array $types
   *   Entity type IDs to scan in order.
   * @param bool $history
   *   Whether to scan every revision instead of default revisions.
   * @param int $after
   *   Skip IDs up to and including this one. With history these are revision
   *   IDs. Applies to every listed type, so pass one type when resuming.
   * @param callable|null $progress
   *   Receives the entity type, last completed ID and number of entities or
   *   revisions in the batch after the caller has consumed its findings.
   *   The fourth argument is the fixed upper ID for the current run.
   * @param int|null $through
   *   Inclusive upper bound from a previous run, or NULL for a fresh scan.
   */
  public function inventory(array $types, bool $history = FALSE, int $after = 0, ?callable $progress = NULL, ?int $through = NULL): \Generator {
    foreach ($types as $type) {
      if (!$this->manager->hasDefinition($type)) {
        continue;
      }
      $definition = $this->manager->getDefinition($type);
      $storage = $this->manager->getStorage($type);
      $revisions = $history && $storage instanceof RevisionableStorageInterface;
      $cursor = $after;
      $key = $definition->getKey($revisions ? 'revision' : 'id');
      // Continuous edits must not keep extending a scan. Capture one ceiling
      // per type and carry it into subsequent resume commands.
      $end = $through;
      if ($end === NULL) {
        $last = $storage->getQuery()->accessCheck(FALSE)->sort($key, 'DESC')->range(0, 1);
        if ($revisions) {
          $last->allRevisions();
        }
        $result = $last->execute();
        $end = (int) ($revisions ? array_key_first($result) : reset($result));
      }
      do {
        $query = $storage->getQuery()->accessCheck(FALSE)->condition($key, $cursor, '>')->condition($key, $end, '<=')->sort($key)->range(0, 50);
        if ($revisions) {
          $query->allRevisions();
        }
        $batch = $query->execute();
        if (!$batch) {
          break;
        }
        // Advance by the requested IDs even if a concurrent deletion means
        // storage returns fewer entities. Several revisions can share a node.
        $ids = $revisions ? array_keys($batch) : array_values($batch);
        $cursor = end($ids);
        $entities = $history && $storage instanceof RevisionableStorageInterface
          ? $storage->loadMultipleRevisions($ids)
          : $storage->loadMultiple($ids);
        foreach ($entities as $entity) {
          if ($entity instanceof ContentEntityInterface) {
            foreach (array_keys($entity->getTranslationLanguages()) as $language) {
              foreach ($this->inspect($entity->getTranslation($language), FALSE) as $result) {
                yield $result;
              }
            }
          }
        }
        $storage->resetCache(array_unique(array_values($batch)));
        if ($progress) {
          $progress($type, (int) $cursor, count($batch), $end);
        }
      } while (count($batch) === 50);
    }
  }

}
