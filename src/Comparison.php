<?php

namespace Drupal\content_doctor;

use Drupal\Core\Form\FormStateInterface;

/**
 * Presents a safe description alongside a proposed change in reading order.
 */
final class Comparison {

  /**
   * Keeps a multi-step review tied to the revision and approvals first shown.
   *
   * The caller must still authorize and recheck the plan when writing a draft.
   */
  public static function bind(array &$form, FormStateInterface $state, string $digest): bool {
    if ($state->has('digest') && !hash_equals($state->get('digest'), $digest)) {
      $form['changed'] = ['#plain_text' => t('The source or approval changed. Reload this page before continuing.')];
      return FALSE;
    }
    $state->set('digest', $digest);
    $form['fingerprint'] = [
      '#type' => 'hidden',
      '#default_value' => $digest,
      '#element_validate' => [[self::class, 'validateFingerprint']],
    ];
    return TRUE;
  }

  /**
   * Checks the initial submission even when the form was rebuilt from scratch.
   */
  public static function validateFingerprint(array $element, FormStateInterface $state): void {
    if (!hash_equals($state->get('digest'), (string) $element['#value'])) {
      $state->setError($element, t('The source or approval changed. Reload this page before continuing.'));
    }
  }

  /**
   * Pairs trusted render arrays. Never pass unfiltered source markup here.
   */
  public static function build(array $current, array $proposed): array {
    $build = [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-doctor-comparison']],
      '#attached' => ['library' => ['content_doctor/comparison']],
    ];
    foreach (['current' => t('Published page'), 'proposed' => t('Proposed draft')] as $key => $title) {
      $build[$key] = [
        '#type' => 'container',
        'heading' => ['#type' => 'html_tag', '#tag' => 'h2', '#value' => $title],
      ] + ($key === 'current' ? $current : $proposed);
    }
    return $build;
  }

}
