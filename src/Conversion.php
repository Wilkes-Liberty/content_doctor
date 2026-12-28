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
    private readonly Inspector $inspector,
  ) {}

  /**
   * Accepts an exact approved embed and one empty visualization destination.
   */
  public function plan(NodeInterface $node): ?array {
    if (!$this->catalog || !$this->account->hasPermission('review content doctor findings')
      || !$this->account->hasPermission('create content doctor drafts')
      || !$this->inspector->canReview($node) || !$node->access('update') || !$node->isPublished()
      || !$this->writer->allowsDraft($node)
      || $this->manager->getStorage('node')->getLatestRevisionId($node->id()) != $node->getRevisionId()) {
      return NULL;
    }
    // Sites with their own conversion workflow can veto this path.
    if (in_array(FALSE, $this->modules->invokeAll('content_doctor_allow_conversion', [$node]), TRUE)) {
      return NULL;
    }
    $translated = count($node->getTranslationLanguages()) > 1;
    $sources = [];
    $targets = [];
    foreach ($node->getFields() as $name => $field) {
      $definition = $field->getFieldDefinition();
      if ($definition->isComputed()) {
        continue;
      }
      $type = $definition->getType();
      if ($type === 'visualization') {
        if (($translated && !$definition->isTranslatable()) || !$field->access('view') || !$field->access('edit') || !$field->isEmpty()) {
          return NULL;
        }
        $targets[] = $name;
      }
      if (!in_array($type, ['text_long', 'text_with_summary'], TRUE)) {
        continue;
      }
      // Guided conversion requires ruling out other embedded content.
      // Never infer eligibility from a field the reviewer cannot inspect.
      if (!$field->access('view')) {
        return NULL;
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
        if (($translated && !$definition->isTranslatable()) || count($field) !== 1 || !$field->access('edit')
          || !$this->account->hasPermission('use text format ' . $values['format'])
          || !preg_match('@^\s*<iframe\s+[^>]+>\s*</iframe>\s*$@iD', $value)
          || array_values(array_diff(Markup::findings($value), ['deprecated', 'frame_label', 'remote'])) !== ['iframe']) {
          return NULL;
        }
        $sources[$name] = $value;
      }
    }
    if (count($sources) !== 1 || count($targets) !== 1) {
      return NULL;
    }
    $embed = Markup::extract(reset($sources));
    $match = $embed ? $this->match($embed['source'], $this->catalog->providers()) : NULL;
    if (!$match) {
      return NULL;
    }
    $plan = [
      'language' => $node->language()->getId(),
      'source' => array_key_first($sources),
      'target' => reset($targets),
      'reference' => $match['reference'],
      'label' => $match['label'],
      'link' => $embed['html'],
    ];
    $context = [$node->id(), $node->getRevisionId(), $node->toUrl()->toString()];
    $plan['digest'] = hash('sha256', serialize([$context, $sources, $plan, $match]));
    return $plan;
  }

  /**
   * Matches native ArcGIS viewers or one explicitly registered report source.
   */
  private function match(string $url, array $providers): ?array {
    if (Arcgis::isOnline($url)) {
      $map = Arcgis::map($url);
      $id = $map ?? Arcgis::scene($url);
      $kind = $map ? 'map' : 'scene';
      if (!$id || parse_url($url, PHP_URL_QUERY) !== 'web' . $kind . '=' . $id) {
        return NULL;
      }
      $provider = $providers['arcgis_item'] ?? [];
      $item = $provider['items'][$id] ?? NULL;
      $approval = $this->settings->get('arcgis.settings')->get('catalog')[$id] ?? [];
      if (($approval['kind'] ?? NULL) !== $kind || ($item['configuration']['portal_id'] ?? NULL) !== $id) {
        return NULL;
      }
      return [
        'reference' => 'arcgis_item/' . $id,
        'label' => $item['label'],
        'block' => $provider['block'],
        'configuration' => $item['configuration'],
        'approval' => $approval,
      ];
    }

    $match = NULL;
    foreach ($providers as $provider_id => $provider) {
      if ($provider_id === 'arcgis_item') {
        continue;
      }
      foreach ($provider['items'] as $key => $item) {
        $sources = $item['content_doctor_report_sources'] ?? [];
        if (!is_array($sources) || !in_array($url, $sources, TRUE)) {
          continue;
        }
        if ($match) {
          return NULL;
        }
        $match = [
          'reference' => $provider_id . '/' . $key,
          'label' => $item['label'],
          'block' => $provider['block'],
          'configuration' => $item['configuration'],
        ];
      }
    }
    return $match;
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
  public function save(int $id, string $digest, string $text, ?string $langcode = NULL): bool {
    if (trim($text) === '' || strpbrk($text, '<>') !== FALSE) {
      return FALSE;
    }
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
    }, 'Replaced a reviewed frame with a visualization.', $langcode);
  }

}
