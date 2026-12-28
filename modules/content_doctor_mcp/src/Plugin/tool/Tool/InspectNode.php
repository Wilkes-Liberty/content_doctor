<?php

declare(strict_types=1);

namespace Drupal\content_doctor_mcp\Plugin\tool\Tool;

use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\StringTranslation\TranslatableMarkup;
use Drupal\content_doctor\Inspector;
use Drupal\mcp_sentinel\Plugin\tool\Tool\McpEntityToolTrait;
use Drupal\mcp_sentinel\Plugin\tool\Tool\McpGovernedToolBase;
use Drupal\tool\Attribute\Tool;
use Drupal\tool\ExecutableResult;
use Drupal\tool\Tool\ToolOperation;
use Drupal\tool\TypedData\InputDefinition;
use Drupal\tool\TypedData\OutputDefinition;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Summarizes findings on a published translation the caller can view.
 */
#[Tool(
  id: 'content_doctor_inspect_node',
  label: new TranslatableMarkup('Content Doctor · inspect node'),
  description: new TranslatableMarkup('Inspect a visible published node translation for markup issues. Return counts by diagnostic and severity without source text.'),
  operation: ToolOperation::Read,
  permission: 'use content doctor mcp,review content doctor findings',
  input_definitions: [
    'node_id' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Node ID'),
      description: new TranslatableMarkup('Node ID.'),
      required: TRUE,
      constraints: ['Regex' => ['pattern' => '/^[1-9][0-9]{0,17}$/D']],
    ),
    'language' => new InputDefinition(
      data_type: 'string',
      label: new TranslatableMarkup('Exact translation code'),
      description: new TranslatableMarkup('Exact translation code.'),
      required: TRUE,
      constraints: ['Regex' => ['pattern' => '/^[a-z][a-z0-9_-]{0,31}$/D']],
    ),
  ],
  output_definitions: [
    'translation' => new OutputDefinition(
      'string',
      new TranslatableMarkup('Translation'),
      new TranslatableMarkup('Translation.'),
    ),
    'revision' => new OutputDefinition(
      'integer',
      new TranslatableMarkup('Revision'),
      new TranslatableMarkup('Revision.'),
    ),
    'locations' => new OutputDefinition(
      'integer',
      new TranslatableMarkup('Locations'),
      new TranslatableMarkup('Locations.'),
    ),
    'diagnostics' => new OutputDefinition(
      'map',
      new TranslatableMarkup('Diagnostics'),
      new TranslatableMarkup('Diagnostics.'),
    ),
    'severity' => new OutputDefinition(
      'map',
      new TranslatableMarkup('Severity'),
      new TranslatableMarkup('Severity.'),
    ),
    'limited' => new OutputDefinition(
      'boolean',
      new TranslatableMarkup('Limited'),
      new TranslatableMarkup('Limited.'),
    ),
  ],
)]
final class InspectNode extends McpGovernedToolBase {

  use McpEntityToolTrait;

  /**
   * The inspector service.
   */
  protected Inspector $inspector;

  /**
   * Entity storage manager.
   */
  protected EntityTypeManagerInterface $entities;

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container, array $configuration, $plugin_id, $plugin_definition) {
    $instance = parent::create($container, $configuration, $plugin_id, $plugin_definition);
    $instance->inspector = $container->get(Inspector::class);
    $instance->entities = $container->get('entity_type.manager');
    return $instance;
  }

  /**
   * {@inheritdoc}
   */
  protected function checkGovernedDiscoveryAccess(AccountInterface $account): AccessResultInterface {
    return $this->checkGovernedAccess([], $account);
  }

  /**
   * {@inheritdoc}
   */
  protected function checkGovernedAccess(array $values, AccountInterface $account): AccessResultInterface {
    $profile = $this->governancePolicyResolver?->resolve($account);
    if (!$profile?->allowsRead()) {
      return AccessResult::forbidden()->setCacheMaxAge(0);
    }
    return AccessResult::allowedIfHasPermissions($account, [
      'use content doctor mcp',
      'review content doctor findings',
    ])->setCacheMaxAge(0);
  }

  /**
   * {@inheritdoc}
   */
  protected function doExecute(array $values): ExecutableResult {
    $refusal = ExecutableResult::failure($this->t('This report is unavailable.'));
    try {
      // Direct Tool API execution can omit the discovery and access steps.
      if (!$this->checkAccess($values, $this->currentUser)) {
        return $refusal;
      }
      $profile = $this->governancePolicyResolver?->resolve($this->currentUser);
      if (!$profile || !$this->governanceExfiltrationGuard || !$this->governanceRateLimiter) {
        return $refusal;
      }
      if ($limited = $this->checkRateLimit($profile, $this->getPluginId())) {
        return $limited;
      }
      if (!is_string($values['node_id'] ?? NULL) || !preg_match('/^[1-9][0-9]{0,17}$/D', $values['node_id'])) {
        return $refusal;
      }
      if (!is_string($values['language'] ?? NULL) || !preg_match('/^[a-z][a-z0-9_-]{0,31}$/D', $values['language'])) {
        return $refusal;
      }
      $report = $this->report($values);
      if ($report === NULL) {
        return $refusal;
      }
      $size = strlen(json_encode($report, JSON_THROW_ON_ERROR));
      if ($size > 8192 || $this->governanceExfiltrationGuard->exceedsResponseSizeCap($size, $profile)) {
        return $refusal;
      }
      return ExecutableResult::success($this->t('Report available.'), $report);
    }
    catch (\Throwable $exception) {
      // Never relay the exception text, identifiers or source content.
      $this->logger->warning('Report unavailable (@type).', ['@type' => get_class($exception)]);
      return $refusal;
    }
  }

  /**
   * Returns only the approved report fields.
   */
  private function report(array $values): ?array {
    $node = $this->entities->getStorage('node')->loadUnchanged($values['node_id']);
    $language = $values['language'];
    if (!$node || !$node->hasTranslation($language)) {
      return NULL;
    }
    $translation = $node->getTranslation($language);
    if (!$translation->isPublished() || !$translation->access('view', $this->currentUser)
      || !$translation->get('vid')->access('view', $this->currentUser)
      || !$translation->get('langcode')->access('view', $this->currentUser)) {
      return NULL;
    }
    $counts = ['other' => 0];
    $severity = ['high' => 0, 'medium' => 0, 'low' => 0];
    $limited = FALSE;
    $findings = $this->inspector->review($translation, $limited);
    foreach ($findings as $finding) {
      foreach ($finding['codes'] as $code) {
        // Extensions may supply free text. Keep only built-in identifiers.
        $key = in_array($code, [
          'script', 'style', 'object', 'embed', 'iframe', 'base', 'frame_label',
          'deprecated', 'alternative', 'event', 'srcdoc', 'remote', 'scheme',
          'http', 'processing',
        ], TRUE) ? $code : 'other';
        $counts[$key] = ($counts[$key] ?? 0) + 1;
        $severity[$this->inspector->priority($code)]++;
      }
    }
    return [
      'translation' => $language,
      'revision' => (int) $translation->getRevisionId(),
      'locations' => count($findings),
      'diagnostics' => $counts,
      'severity' => $severity,
      'limited' => $limited,
    ];
  }

}
