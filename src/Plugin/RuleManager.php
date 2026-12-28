<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Plugin;

use Drupal\content_doctor\Attribute\ContentDoctorRule;
use Drupal\Core\Cache\CacheBackendInterface;
use Drupal\Core\Extension\ModuleHandlerInterface;
use Drupal\Core\Plugin\DefaultPluginManager;

/**
 * Discovers diagnostic extensions in enabled modules.
 */
final class RuleManager extends DefaultPluginManager {

  /**
   * Constructs the rule manager.
   */
  public function __construct(\Traversable $namespaces, CacheBackendInterface $cache, ModuleHandlerInterface $modules) {
    parent::__construct('Plugin/ContentDoctorRule', $namespaces, $modules, RuleInterface::class, ContentDoctorRule::class);
    $this->setCacheBackend($cache, 'content_doctor.rules');
  }

  /**
   * Creates stateless rules once per inspection batch.
   *
   * @return \Drupal\content_doctor\Plugin\RuleInterface[]
   *   Rules keyed by finding code. Prefixes protect built-in findings.
   */
  public function rules(): array {
    $rules = [];
    foreach ($this->getDefinitions() as $id => $definition) {
      $rules['rule_' . $id] = $this->createInstance($id);
    }
    return $rules;
  }

}
