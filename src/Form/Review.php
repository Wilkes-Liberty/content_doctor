<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Form;

use Drupal\content_doctor\Comparison;
use Drupal\content_doctor\Conversion;
use Drupal\content_doctor\Guidance;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\content_doctor\ReviewTrail;
use Drupal\Core\Access\AccessResult;
use Drupal\Core\Access\AccessResultInterface;
use Drupal\Core\Datetime\DateFormatterInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Session\AccountInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\HttpFoundation\Request;

/**
 * Reviews safe diagnostics without rendering the original field or its URL.
 */
final class Review extends FormBase {

  private const FILTERS = ['page', 'title', 'rule', 'severity', 'revision'];

  /**
   * Constructs the review form.
   */
  public function __construct(
    protected Inspector $inspector,
    protected Conversion $conversion,
    protected ReviewLog $reviews,
    protected DateFormatterInterface $dates,
    protected Guidance $guidance,
    protected ReviewTrail $trail,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get(Inspector::class),
      $container->get(Conversion::class),
      $container->get(ReviewLog::class),
      $container->get('date.formatter'),
      $container->get(Guidance::class),
      $container->get(ReviewTrail::class),
    );
  }

  /**
   * Checks the requested translation even when the route uses another language.
   */
  public static function access(NodeInterface $candidate, AccountInterface $account, ?Request $request = NULL): AccessResultInterface {
    $language = $request?->query->get('translation') ?? $candidate->language()->getId();
    $allowed = $candidate->hasTranslation($language) && $candidate->getTranslation($language)->access('view', $account);
    return ($allowed ? AccessResult::allowed() : AccessResult::forbidden())->setCacheMaxAge(0);
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_doctor_review';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state, ?NodeInterface $candidate = NULL): array {
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'content_doctor/review';
    $form['#attributes']['class'][] = 'content-doctor';
    $filters = array_intersect_key($this->getRequest()->query->all(), array_flip(self::FILTERS));
    $form['return'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to Content Doctor'),
      '#url' => Url::fromRoute('content_doctor.report', [], ['query' => $filters]),
    ];
    if (!$candidate) {
      $form['unavailable'] = ['#plain_text' => $this->t('This review is unavailable.')];
      return $form;
    }
    $requested = $this->getRequest()->query->get('translation', $candidate->language()->getId());
    if (!$candidate->hasTranslation($requested) || !$this->inspector->canReview($candidate->getTranslation($requested))) {
      $form['unavailable'] = ['#plain_text' => $this->t('The requested translation is unavailable. Return to the report to select another item.')];
      return $form;
    }
    $candidate = $candidate->getTranslation($requested);
    if (isset($filters['revision']) && $filters['revision'] !== (string) $candidate->getRevisionId()) {
      $form['unavailable'] = ['#plain_text' => $this->t('This revision is unavailable. Return to the report to check the current revision.')];
      return $form;
    }
    $form['heading'] = ['#markup' => $this->t('<h2>@title</h2>', ['@title' => $candidate->label()])];
    $languages = $candidate->getTranslationLanguages();
    if (count($languages) > 1) {
      $items = [];
      foreach ($languages as $code => $language) {
        if ($code !== $requested && $this->inspector->canReview($candidate->getTranslation($code))) {
          $items[] = [
            '#type' => 'link',
            '#title' => $this->t('Review @language', ['@language' => $language->getName()]),
            '#url' => Url::fromRoute('content_doctor.review', ['candidate' => $candidate->id()], ['query' => $filters + ['translation' => $code]]),
          ];
        }
      }
      $form['languages'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Reviewing @language. A draft changes only this translation.', ['@language' => $candidate->language()->getName()]),
        '#items' => $items,
      ];
    }
    $rules = $this->guidance->labels();
    $priorities = $this->guidance->priorities();
    $groups = [];
    $hosts = [];
    $findings = $this->inspector->review($candidate, $limited, $hosts);
    foreach ($findings as $finding) {
      $field = $finding['label'] ?? $candidate->getFieldDefinition($finding['field'])->getLabel();
      foreach (array_reverse($finding['trail'] ?? []) as [, $position, $label]) {
        $field = $this->t('@parent, item @position, @child', [
          '@parent' => $label,
          '@position' => $position,
          '@child' => $field,
        ]);
      }
      foreach ($finding['codes'] as $code) {
        [$label, $advice] = $rules[$code] ?? [$this->t('Manual review'), $this->t('Ask the content owner.')];
        $priority = $this->inspector->priority($code);
        $groups[$priority][] = [
          $this->t('@field (@language), item @number, @property', [
            '@field' => $field,
            '@language' => $requested,
            '@number' => $finding['delta'] + 1,
            '@property' => $finding['property'],
          ]),
          $this->t('<strong>@priority — @label</strong><br>@advice', [
            '@priority' => $priorities[$priority],
            '@label' => $label,
            '@advice' => $advice,
          ]),
          $this->t('@type @id, Revision @revision', [
            '@type' => $finding['entity_type'],
            '@id' => $finding['id'],
            '@revision' => $finding['revision'] ?? $this->t('Unavailable'),
          ]),
        ];
      }
    }
    if ($limited) {
      $form['limited'] = ['#plain_text' => $this->t('Only the first 32 references were checked. Ask an administrator for a full inventory.')];
    }
    $rows = [];
    foreach (array_keys($priorities) as $priority) {
      $rows = array_merge($rows, $groups[$priority] ?? []);
    }
    $form['findings'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['content-doctor-findings']],
      '#rows' => $rows,
      'table' => [
        '#type' => 'table',
        '#header' => [$this->t('Location'), $this->t('Priority, finding and recommendation'), $this->t('Source')],
        '#rows' => $rows,
        '#empty' => $this->t('No current findings in fields you can view.'),
      ],
    ];
    if ($hosts) {
      $items = [];
      foreach ($hosts as $host) {
        $query = ['translation' => $requested, 'revision' => $host->getRevisionId()];
        $items[] = [
          '#type' => 'link',
          '#title' => $this->t('Review @title', ['@title' => $host->label()]),
          '#url' => Url::fromRoute('content_doctor.review', ['candidate' => $host->id()], ['query' => $query]),
        ];
      }
      $form['hosts'] = [
        '#theme' => 'item_list',
        '#title' => $this->t('Other content using flagged components (sample from Entity Usage)'),
        '#items' => $items,
      ];
    }
    $summary = $this->reviews->summary($candidate, $findings, $limited);
    if ($summary) {
      $form_state->set('review_node', (int) $candidate->id());
      $form_state->set('review_language', $requested);
      $form['record'] = $this->reviewPanel($summary, $candidate);
    }
    else {
      $form['record'] = [
        '#type' => 'container',
        '#weight' => 50,
        '#attributes' => ['class' => ['content-doctor-review-again']],
        'intro' => [
          '#markup' => '<p>' . $this->t('With review permissions, assign this translation to yourself and record a scan.') . '</p>',
        ],
      ];
    }
    $edit = $candidate->toUrl('edit-form');
    if ($edit->access()) {
      $form['edit'] = ['#type' => 'link', '#title' => $this->t('Edit content'), '#url' => $edit];
    }
    $plan = $this->conversion->plan($candidate);
    if (!$plan) {
      if ($rows) {
        $form['manual'] = ['#markup' => $this->t('<p>@review required. Guided conversion needs an exact match to one approved visualization, an empty Visualization field and permission to create a moderated draft.</p>', [
          '@review' => $this->t('Manual review'),
        ])];
      }
      return $form;
    }
    if (!Comparison::bind($form, $form_state, $plan['digest'])) {
      return $form;
    }
    $form_state->set('id', (int) $candidate->id());
    $form_state->set('language', $plan['language']);
    $text = $form_state->get('preview');
    $current = [
      'source' => [
        '#markup' => $this->t('<p>@source contains an embedded visualization. Review the published page to check its data and controls.</p>', [
          '@source' => $candidate->getFieldDefinition($plan['source'])->getLabel(),
        ]),
      ],
      'page' => $candidate->toLink($this->t('Open published page (new tab)'), 'canonical', [
        'attributes' => ['target' => '_blank', 'rel' => 'noopener noreferrer'],
      ])->toRenderable(),
    ];
    $proposed = [
      'description' => [
        '#markup' => $this->t('<p>Keep a link in @source and place @item in @target. The published page stays unchanged.</p>', [
          '@source' => $candidate->getFieldDefinition($plan['source'])->getLabel(),
          '@item' => $plan['label'],
          '@target' => $candidate->getFieldDefinition($plan['target'])->getLabel(),
        ]),
      ],
    ];
    $form['actions'] = ['#type' => 'actions'];
    if ($text === NULL) {
      $form['alternative'] = [
        '#default_value' => $form_state->get('description') ?? '',
        '#type' => 'textarea',
        '#title' => $this->t('Text alternative'),
        '#description' => $this->t('Describe the key findings for readers who cannot use the interactive visualization.'),
        '#required' => TRUE,
      ];
      $form['actions']['preview'] = ['#type' => 'submit', '#value' => $this->t('Preview replacement')];
    }
    else {
      $proposed['preview'] = $this->conversion->preview($plan, $text);
      $form['actions']['revise'] = [
        '#type' => 'submit',
        '#value' => $this->t('Revise description'),
        '#submit' => ['::revise'],
      ];
      if (isset($proposed['preview']['viewer'])) {
        $form['actions']['save'] = ['#type' => 'submit', '#value' => $this->t('Save unpublished draft')];
      }
    }
    $form['comparison'] = Comparison::build($current, $proposed);
    return $form;
  }

  /**
   * Keeps review actions separate from drafting or publishing a change.
   */
  private function reviewPanel(array $summary, NodeInterface $candidate): array {
    $states = [
      'open' => $this->t('Available for review'),
      'mine' => $this->t('Assigned to you'),
      'assigned' => $this->t('Assigned to another reviewer'),
      'approved' => $this->t('Current findings approved'),
    ];
    $labels = [
      'claim' => $this->t('Assign to me'),
      'rescan' => $this->t('Record a new scan'),
      'rollback' => $this->t('Record a scan after rollback'),
      'release' => $this->t('Release assignment'),
      'approve' => $this->t('Approve findings'),
    ];
    $events = [
      'claim' => $this->t('Assigned'),
      'rescan' => $this->t('Rescanned'),
      'rollback' => $this->t('Scanned after reported rollback'),
      'release' => $this->t('Released'),
      'approve' => $this->t('Approved'),
    ];
    $panel = [
      '#type' => 'details',
      '#weight' => 50,
      '#title' => $this->t('Diagnostic review — @state', ['@state' => $states[$summary['state']]]),
      '#open' => TRUE,
      '#attributes' => ['class' => ['content-doctor-review-again']],
      '#description' => $this->t('Record a scan to request a second review. A different reviewer can approve a complete scan of the current revision. Use the rollback scan only after restoring a revision through editorial controls. These actions leave publication and drafts unchanged. Assignments expire after seven days.'),
      'review_stamp' => ['#type' => 'hidden', '#default_value' => $summary['token']],
    ];
    foreach ($summary['actions'] as $action) {
      $panel[$action] = [
        '#type' => 'submit',
        '#value' => $labels[$action],
        '#name' => 'review_' . $action,
        '#review_action' => $action,
        '#submit' => ['::recordReview'],
        '#limit_validation_errors' => [['review_stamp']],
        '#attributes' => ['formnovalidate' => 'formnovalidate'],
      ];
    }
    $rows = [];
    foreach (array_reverse($summary['history']) as $event) {
      $rows[] = [
        $this->dates->format($event['time'], 'short'),
        $event['revision'],
        $events[$event['action']],
        $event['limited'] ? $this->t('Partial') : ($event['count'] ?? '—'),
      ];
    }
    $notice = $this->trail->notice($candidate, $summary['history'], $this->reviews->wasRecorded($candidate));
    if ($notice) {
      $panel['expired'] = $notice;
    }
    $panel['history'] = [
      '#type' => 'table',
      '#caption' => $this->t('Recent decisions for this translation'),
      '#header' => [$this->t('Date'), $this->t('Revision'), $this->t('Action'), $this->t('Flagged values')],
      '#rows' => $rows,
    ];
    if (!$notice) {
      $panel['history']['#empty'] = $this->t('No reviews recorded.');
    }
    return $panel;
  }

  /**
   * Rechecks the current translation before recording the requested action.
   */
  public function recordReview(array &$form, FormStateInterface $form_state): void {
    $id = $form_state->get('review_node');
    $language = $form_state->get('review_language');
    $action = $form_state->getTriggeringElement()['#review_action'];
    // The first submit button can be selected implicitly by Form API.
    // Only a named action with the original posted token can change a record.
    $input = $form_state->getUserInput();
    $stamp = $input['review_stamp'] ?? NULL;
    if (isset($input['review_' . $action]) && is_string($stamp) && $this->reviews->record($id, $language, $action, $stamp)) {
      $this->messenger()->addStatus($this->t('Review updated. Content has not changed.'));
    }
    else {
      $this->messenger()->addWarning($this->t('The assignment, findings or access changed. Check this translation before trying again.'));
    }
    $filters = array_intersect_key($this->getRequest()->query->all(), array_flip(self::FILTERS));
    $form_state->setRedirect('content_doctor.review', ['candidate' => $id], ['query' => $filters + ['translation' => $language]]);
  }

  /**
   * Returns to the description without changing the node.
   */
  public function revise(array &$form, FormStateInterface $form_state): void {
    $form_state->set('description', $form_state->get('preview'))->set('preview', NULL)->setRebuild();
  }

  /**
   * {@inheritdoc}
   */
  public function validateForm(array &$form, FormStateInterface $form_state): void {
    $text = trim((string) $form_state->getValue('alternative'));
    if (isset($form['alternative']) && ($text === '' || strpbrk($text, '<>') !== FALSE)) {
      $form_state->setErrorByName('alternative', $this->t('Enter a description in plain text.'));
    }
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    if ($form_state->get('preview') === NULL) {
      if (!isset($form['actions']['preview'])) {
        return;
      }
      $form_state->set('preview', trim($form_state->getValue('alternative')))->setRebuild();
      return;
    }
    if (!isset($form['actions']['save']) || !$this->conversion->save($form_state->get('id'), $form_state->get('digest'), $form_state->get('preview'), $form_state->get('language'))) {
      $this->messenger()->addWarning($this->t('The source, approval, permissions or validation changed. No draft was saved. Review the current page again.'));
    }
    else {
      $this->messenger()->addStatus($this->t('Unpublished draft saved. Review the new revision before publishing.'));
    }
    $form_state->setRedirect('content_doctor.report');
  }

}
