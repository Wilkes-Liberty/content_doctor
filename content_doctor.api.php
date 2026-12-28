<?php

/**
 * @file
 * Describes the Content Doctor diagnostic extension points.
 *
 * For HTML checks, see the EmptyLink rule in src/Plugin/ContentDoctorRule.
 * Its diagnostic code is rule_empty_link. Reserve the rule_ prefix for
 * plugin findings. Hooks can still add field-specific codes and guidance.
 */

use Drupal\node\NodeInterface;

/**
 * Adds a diagnostic code for an affected field property.
 *
 * @param array $codes
 *   List of stable codes. Never add raw field data to this list.
 * @param array $context
 *   Entity type, ID, revision, language, field, delta and property.
 * @param string $value
 *   Untrusted text. Inspect locally without rendering or fetching resources.
 */
function hook_content_doctor_findings_alter(array &$codes, array $context, string $value): void {
  if ($context['field'] === 'field_notice' && str_contains($value, '[retired]')) {
    $codes[] = 'retired_notice';
  }
}

/**
 * Adds labels and recommendations for custom diagnostic codes.
 *
 * @param array $rules
 *   Pairs of finding labels and editorial instructions, keyed by code.
 */
function hook_content_doctor_guidance_alter(array &$rules): void {
  $rules['retired_notice'] = [
    t('Retired notice'),
    t('Confirm whether the notice is still required.'),
  ];
}

/**
 * Prevents generic conversion when an item requires a specialized workflow.
 *
 * @param \Drupal\node\NodeInterface $node
 *   The current page being reviewed.
 *
 * @return bool
 *   FALSE to veto conversion. TRUE does not grant access.
 */
function hook_content_doctor_allow_conversion(NodeInterface $node): bool {
  return $node->bundle() !== 'archived_notice';
}

/**
 * Observes a stored diagnostic review action for a single translation.
 *
 * Runs once after a successful write under the review lock. Observers must
 * handle their own failures and must not attempt a second review action.
 *
 * @param string $action
 *   One of claim, rescan, rollback, release or approve. The rollback action
 *   records a scan after the reviewer reports a rollback.
 * @param int $node_id
 *   The reviewed node ID.
 * @param int $revision_id
 *   The reviewed default revision ID.
 * @param string $language
 *   The language code of the reviewed translation.
 */
function hook_content_doctor_review_recorded(string $action, int $node_id, int $revision_id, string $language): void {
  // Record only the action and identifiers required by the site policy.
}
