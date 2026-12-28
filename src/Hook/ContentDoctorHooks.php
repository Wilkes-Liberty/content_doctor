<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Hook;

use Drupal\content_doctor\ReviewLog;
use Drupal\Core\Hook\Attribute\Hook;
use Drupal\Core\Routing\RouteMatchInterface;
use Drupal\Core\Routing\RouteProviderInterface;
use Drupal\Core\StringTranslation\StringTranslationTrait;
use Drupal\Core\StringTranslation\TranslationInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;

/**
 * Object-oriented hook implementations for Content Doctor.
 */
final class ContentDoctorHooks {

  use StringTranslationTrait;

  /**
   * Constructs the hook implementations.
   */
  public function __construct(
    private readonly ReviewLog $reviews,
    private readonly RouteProviderInterface $routes,
    TranslationInterface $string_translation,
  ) {
    $this->stringTranslation = $string_translation;
  }

  /**
   * Implements hook_help().
   */
  #[Hook('help')]
  public function help(string $route_name, RouteMatchInterface $route_match): string|array|null {
    switch ($route_name ?: $route_match->getRouteName()) {
      case 'help.page.content_doctor':
        $output = '<p>' . $this->t('Content Doctor inspects stored markup for embedded code and recommended repairs. Running diagnostics never saves or publishes content.') . '</p>';
        if ($this->routes->getRoutesByNames(['help.help_topic'])) {
          $output .= '<p>' . $this->t('See the <a href=":url">Reviewing stored content safely</a> help topic for setup, access and verification.', [
            ':url' => Url::fromRoute('help.help_topic', ['id' => 'content_doctor.setup'])->toString(),
          ]) . '</p>';
        }
        else {
          $output .= '<p>' . $this->t('Open Content Doctor under Content to scan published translations. Review a finding before making changes.') . '</p>';
        }
        return $output;

      default:
        return NULL;
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_delete() for nodes.
   */
  #[Hook('node_delete')]
  public function nodeDelete(NodeInterface $node): void {
    foreach (array_keys($node->getTranslationLanguages()) as $language) {
      $this->nodeTranslationDelete($node->getTranslation($language));
    }
  }

  /**
   * Implements hook_ENTITY_TYPE_translation_delete() for nodes.
   */
  #[Hook('node_translation_delete')]
  public function nodeTranslationDelete(NodeInterface $translation): void {
    $this->reviews->forget($translation);
  }

}
