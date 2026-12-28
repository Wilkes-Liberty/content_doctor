<?php

declare(strict_types=1);

namespace Drupal\content_doctor;

use Drupal\Component\Uuid\Php;
use Drupal\layout_builder\Entity\LayoutBuilderEntityViewDisplay;
use Drupal\layout_builder\Section;
use Drupal\layout_builder\SectionComponent;
use Drupal\layout_builder\SectionListInterface;
use Drupal\node\NodeInterface;

/**
 * Prepares Layout Builder changes in memory for reviewed repairs.
 *
 * Callers must authorize the layout operation and the chosen block first.
 */
final class Layout {

  /**
   * Copies overrides or defaults without modifying shared display objects.
   *
   * @return \Drupal\layout_builder\Section[]
   *   Detached sections for this node.
   */
  public static function sections(NodeInterface $node, LayoutBuilderEntityViewDisplay $display): array {
    $layout = $node->hasField('layout_builder__layout') ? $node->get('layout_builder__layout') : NULL;
    if (!$display->isOverridable() || !$layout instanceof SectionListInterface) {
      throw new \DomainException('Enable individual layout overrides before placing a block.');
    }
    return array_map(
      static fn(Section $section) => Section::fromArray($section->toArray()),
      $layout->getSections() ?: $display->getSections(),
    );
  }

  /**
   * Inserts one approved component after an unambiguous field block.
   *
   * @param \Drupal\layout_builder\Section[] $sections
   *   Detached sections to edit.
   * @param string $anchor
   *   The complete field block plugin ID.
   * @param array $configuration
   *   Trusted configuration for the new block.
   * @param callable $matches
   *   Checks existing configurations of this plugin for a duplicate.
   */
  public static function insertAfter(array $sections, string $anchor, array $configuration, callable $matches): void {
    $position = NULL;
    foreach ($sections as $section) {
      foreach ($section->getComponents() as $component) {
        if ($component->getPluginId() === $configuration['id'] && $matches($component->get('configuration'))) {
          throw new \DomainException('This item is already present in the layout.');
        }
        if ($component->getPluginId() === $anchor) {
          if ($position) {
            throw new \DomainException('More than one field placement matches. Review the layout manually.');
          }
          $position = [$section, $component];
        }
      }
    }
    if (!$position) {
      throw new \DomainException('The source field is missing from the layout. Place the block manually.');
    }
    [$section, $after] = $position;
    $block = new SectionComponent((new Php())->generate(), $after->getRegion(), $configuration);
    $section->insertAfterComponent($after->getUuid(), $block);
  }

  /**
   * Updates the override on the supplied entity without saving it.
   */
  public static function apply(NodeInterface $node, array $sections): void {
    $node->set('layout_builder__layout', array_map(static fn(Section $section) => ['section' => $section], $sections));
  }

}
