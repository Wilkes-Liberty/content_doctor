<?php

namespace Drupal\content_doctor;

use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\node\NodeInterface;

/**
 * Plans a narrowly scoped replacement without interpreting embedded code.
 */
final class Conversion {

  /**
   * Constructs the converter with optional provider and workflow services.
   */
  public function __construct(
    private readonly EntityTypeManagerInterface $manager,
    private readonly AccountInterface $account,
    private readonly ?object $catalog,
    private readonly DraftWriter $writer,
    private readonly ConfigFactoryInterface $settings,
    private readonly ModuleHandlerInterface $modules,
  ) {}

  /**
   * Accepts only an approved, unmodified direct map and one empty destination.
   */
  public function plan(NodeInterface $node): ?array {
    if (!$this->catalog || !$this->account->hasPermission('create content doctor drafts')
      || !$node->access('view') || !$node->access('update') || !$node->isPublished()
      || count($node->getTranslationLanguages()) !== 1 || !$this->writer->allowsDraft($node)
      || $this->manager->getStorage('node')->getLatestRevisionId($node->id()) != $node->getRevisionId()) {
      return NULL;
    }
    // Sites with their own conversion workflow can veto this path.
    if (in_array(FALSE, $this->modules->invokeAll('content_doctor_allow_conversion', [$node]), TRUE)) {
      return NULL;
    }
    $sources = [];
    $targets = [];
    foreach ($node->getFields() as $name => $field) {
      $definition = $field->getFieldDefinition();
      if ($definition->isComputed()) {
        continue;
      }
      $type = $definition->getType();
      if ($type === 'visualization') {
        if (!$field->isEmpty() || !$field->access('view') || !$field->access('edit')) {
          return NULL;
        }
        $targets[] = $name;
      }
      if (!in_array($type, ['text_long', 'text_with_summary'], TRUE)) {
        continue;
      }
      foreach ($field as $item) {
        $values = $item->getValue();
        $value = $values['value'] ?? '';
        if (Markup::hasCode($values['summary'] ?? '')) {
          return NULL;
        }
        if (!Markup::hasCode($value)) {
          continue;
        }
        // Mixed content needs human review. Never move text across fields.
        if (count($field) !== 1 || !$field->access('view') || !$field->access('edit')
          || !$this->account->hasPermission('use text format ' . $values['format'])
          || !preg_match('@^\s*<iframe\s+[^>]+>\s*</iframe>\s*$@iD', $value)
          || Markup::findings($value) !== ['iframe']) {
          return NULL;
        }
        $sources[$name] = $value;
      }
    }
    if (count($sources) !== 1 || count($targets) !== 1) {
      return NULL;
    }
    $embed = Markup::extract(reset($sources));
    $id = $embed ? Arcgis::map($embed['source']) : NULL;
    if (!$id || parse_url($embed['source'], PHP_URL_QUERY) !== 'webmap=' . $id) {
      return NULL;
    }
    $item = $this->catalog->providers()['arcgis_item']['items'][$id] ?? NULL;
    $entry = $this->settings->get('arcgis.settings')->get('catalog')[$id] ?? [];
    if (!$item || ($entry['kind'] ?? NULL) !== 'map' || $item['configuration']['portal_id'] !== $id) {
      return NULL;
    }
    $plan = [
      'source' => array_key_first($sources),
      'target' => reset($targets),
      'reference' => 'arcgis_item/' . $id,
      'label' => $item['label'],
      'link' => $embed['html'],
    ];
    $context = [$node->id(), $node->getRevisionId(), $node->toUrl()->toString()];
    $plan['digest'] = hash('sha256', serialize([$context, $sources, $plan]));
    return $plan;
  }

  /**
   * Uses the provider's own access-checked viewer with on-request loading.
   */
  public function preview(array $plan, string $text): array {
    return $this->catalog->render($plan['reference'], $text, 'request');
  }

  /**
   * Rechecks permissions, approval and revision immediately before saving.
   */
  public function save(int $id, string $digest, string $text): bool {
    return $this->writer->write($id, function (NodeInterface $node) use ($digest, $text): bool {
      $plan = $this->plan($node);
      if (!$plan || !hash_equals($plan['digest'], $digest) || !isset($this->preview($plan, $text)['viewer'])) {
        return FALSE;
      }
      $node->get($plan['source'])->first()->set('value', $plan['link']);
      $node->set($plan['target'], [
        'value' => $plan['reference'],
        'alternative' => $text,
        'loading' => 'request',
      ]);
      return TRUE;
    }, 'Replaced a reviewed frame with a visualization.');
  }

}
