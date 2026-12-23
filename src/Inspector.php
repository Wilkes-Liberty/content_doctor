<?php

namespace Drupal\content_doctor;

use Drupal\Core\Entity\ContentEntityInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Entity\RevisionableStorageInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;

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
  ) {}

  /**
   * Examines one translation. Only trusted command-line callers bypass access.
   */
  public function inspect(ContentEntityInterface $entity, bool $check_access = TRUE): array {
    $results = [];
    if ($check_access && !$entity->access('view')) {
      return [];
    }
    foreach ($entity->getFields() as $field => $items) {
      $definition = $items->getFieldDefinition();
      if ($definition->isComputed() || !in_array($definition->getType(), [
        'text', 'text_long', 'text_with_summary', 'string_long',
      ], TRUE) || ($check_access && !$items->access('view'))) {
        continue;
      }
      foreach ($items as $delta => $item) {
        $values = $item->getValue();
        foreach (['value', 'summary'] as $property) {
          $value = $values[$property] ?? '';
          if (!is_string($value) || $value === '') {
            continue;
          }
          $codes = Markup::findings($value);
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
   * Includes directly referenced paragraph revisions visible to the reviewer.
   *
   * The CLI visits paragraph entities separately. The interactive report
   * follows the host's revision references without scanning shared subtrees.
   */
  public function review(ContentEntityInterface $entity): array {
    if (!$entity->access('view')) {
      return [];
    }
    $results = $this->inspect($entity);
    foreach ($entity->getFields() as $field => $items) {
      $definition = $items->getFieldDefinition();
      if ($definition->getType() !== 'entity_reference_revisions' || $definition->getSetting('target_type') !== 'paragraph'
        || !$items->access('view')) {
        continue;
      }
      foreach ($items as $delta => $item) {
        $child = $item->get('entity')->getValue();
        $language = $entity->language()->getId();
        if (!$child instanceof ContentEntityInterface || !$child->hasTranslation($language)) {
          continue;
        }
        $translation = $child->getTranslation($language);
        foreach ($this->inspect($translation) as $result) {
          $results[] = $result + [
            'parent_field' => $field,
            'position' => $delta + 1,
            'label' => $translation->getFieldDefinition($result['field'])->getLabel(),
          ];
        }
      }
    }
    return $results;
  }

  /**
   * Streams a trusted CLI inventory, with bounded entity and revision loads.
   */
  public function inventory(array $types, bool $history = FALSE): \Generator {
    foreach ($types as $type) {
      if (!$this->manager->hasDefinition($type)) {
        continue;
      }
      $definition = $this->manager->getDefinition($type);
      $storage = $this->manager->getStorage($type);
      $revisions = $history && $storage instanceof RevisionableStorageInterface;
      $cursor = 0;
      $key = $definition->getKey($revisions ? 'revision' : 'id');
      do {
        $query = $storage->getQuery()->accessCheck(FALSE)->condition($key, $cursor, '>')->sort($key)->range(0, 50);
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
      } while (count($batch) === 50);
    }
  }

}
