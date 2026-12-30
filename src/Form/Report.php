<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Form;

use Drupal\content_doctor\Conversion;
use Drupal\content_doctor\Guidance;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\ReviewLog;
use Drupal\content_doctor\ReviewTrail;
use Drupal\Core\Entity\EntityFieldManagerInterface;
use Drupal\Core\Entity\EntityTypeManagerInterface;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Pager\PagerManagerInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Scans one page of accessible content at a time without retaining results.
 */
final class Report extends FormBase {

  /**
   * Constructs the report.
   */
  public function __construct(
    protected Inspector $inspector,
    protected EntityTypeManagerInterface $manager,
    protected PagerManagerInterface $pagers,
    protected EntityFieldManagerInterface $fields,
    protected Guidance $guidance,
    protected ReviewLog $reviews,
    protected ReviewTrail $trail,
    protected Conversion $conversion,
  ) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self(
      $container->get(Inspector::class),
      $container->get('entity_type.manager'),
      $container->get('pager.manager'),
      $container->get('entity_field.manager'),
      $container->get(Guidance::class),
      $container->get(ReviewLog::class),
      $container->get(ReviewTrail::class),
      $container->get(Conversion::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_doctor_report';
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $params = $this->getRequest()->query;
    // Never use a protected value as a query condition without field access.
    $fields = $this->fields->getBaseFieldDefinitions('node');
    $handler = $this->manager->getAccessControlHandler('node');
    $can_title = $handler->fieldAccess('view', $fields['title']);
    $can_revision = $handler->fieldAccess('view', $fields['vid']);
    $title = $can_title ? trim($params->get('title', '')) : '';
    $rule = $params->get('rule', '');
    $severity = $params->get('severity', '');
    $revision = $can_revision ? $params->get('revision', '') : '';
    $priorities = $this->guidance->priorities();
    $rules = $this->guidance->labels();
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'content_doctor/review';
    $form['#attributes']['class'][] = 'content-doctor';
    $form['scope'] = ['#markup' => $this->t('<p>Each page checks up to 25 accessible items, including published translations. Review a finding before making changes. Scanning does not save or publish content.</p>')];
    $form['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline', 'content-doctor-filters']],
    ];
    $form['filters']['title'] = [
      '#type' => 'search',
      '#access' => $can_title,
      '#title' => $this->t('Content title'),
      '#description' => $this->t('Enter part of a title or leave this blank to check all accessible titles.'),
      '#size' => 25,
      '#default_value' => $title,
    ];
    $form['filters']['revision'] = [
      '#type' => 'number',
      '#access' => $can_revision,
      '#title' => $this->t('Content revision ID'),
      '#description' => $this->t('Search accessible default node revisions. Historical revisions and pending drafts are excluded.'),
      '#min' => 1,
      '#step' => 1,
      '#default_value' => $revision,
    ];
    $form['filters']['rule'] = [
      '#type' => 'select',
      '#title' => $this->t('Finding'),
      '#description' => $this->t('Filter the current page of results by issue. Check the next page for more matches. @diagnostics leave your content unchanged.', [
        '@diagnostics' => $this->t('Diagnostics'),
      ]),
      '#options' => array_map(static fn($entry) => $entry[0], $rules),
      '#empty_option' => $this->t('All findings'),
      '#default_value' => $rule,
    ];
    $form['filters']['severity'] = [
      '#type' => 'select',
      '#title' => $this->t('Review priority'),
      '#description' => $this->t('Priority guides review order. A finding alone does not confirm harm.'),
      '#empty_option' => $this->t('All priorities'),
      '#options' => $priorities,
      '#default_value' => $severity,
    ];
    $options = ['all' => $this->t('Any embedded frame, object or resource')];
    if ($this->currentUser()->hasPermission('create content doctor drafts')) {
      $options['preview'] = $this->t('Guided preview available to me');
      $options['manual'] = $this->t('Manual review needed');
    }
    $embedded = $params->get('embedded', '');
    if (!isset($options[$embedded])) {
      $embedded = '';
    }
    $form['filters']['embedded'] = [
      '#type' => 'select',
      '#title' => $this->t('Embedded content'),
      '#description' => $this->t('Checks each translation on this page. Opening a review does not change the content.'),
      '#empty_option' => $this->t('All content'),
      '#options' => $options,
      '#default_value' => $embedded,
    ];
    $form['filters']['actions'] = ['#type' => 'actions'];
    $form['filters']['actions']['apply'] = ['#type' => 'submit', '#value' => $this->t('Run diagnostics')];
    $form['filters']['actions']['clear'] = [
      '#type' => 'link',
      '#title' => $this->t('Reset'),
      '#url' => Url::fromRoute('content_doctor.report'),
    ];
    $storage = $this->manager->getStorage('node');
    // Keep status and title in the same condition group so the matching
    // translation must be published before the pager counts the node.
    $query = $storage->getQuery()
      ->accessCheck(TRUE)
      ->condition('status', 1)
      ->sort('nid', 'DESC')
      ->pager(25, 0);
    if ($title !== '') {
      $query->condition('title', $title, 'CONTAINS');
    }
    if ($revision !== '') {
      $id = filter_var($revision, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
      $query->condition('vid', $id ?: 0);
    }
    $filters = array_intersect_key($params->all(), array_flip(['title', 'rule', 'page', 'severity', 'revision']));
    if ($embedded !== '') {
      $filters['embedded'] = $embedded;
    }
    if (!$can_title) {
      unset($filters['title']);
    }
    if (!$can_revision) {
      unset($filters['revision']);
    }
    $count = 0;
    $incomplete = FALSE;
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $node) {
      $checked = FALSE;
      $labels = [];
      $matches = [];
      foreach (array_keys($node->getTranslationLanguages()) as $lang) {
        $translation = $node->getTranslation($lang);
        if (!$this->inspector->canReview($translation)) {
          continue;
        }
        $checked = TRUE;
        $findings = $this->inspector->review($translation, $limited);
        $incomplete = $incomplete || $limited;
        if ($embedded !== '') {
          // Work only with visible findings. Do not retain the source URL,
          // approval details or the plan. Review checks eligibility again.
          $findings = array_filter($findings, static fn(array $finding): bool => (bool) array_intersect(
            ['iframe', 'embed', 'object'], $finding['codes'],
          ));
          if (!$findings) {
            continue;
          }
          if ($embedded !== 'all') {
            $eligible = $this->conversion->plan($translation) !== NULL;
            if ($eligible !== ($embedded === 'preview')) {
              continue;
            }
          }
        }
        foreach ($findings as $finding) {
          foreach ($finding['codes'] as $code) {
            if ($this->inspector->matches([$code], $rule, $severity)) {
              $matches[$lang] = $translation;
              $priority = $this->inspector->priority($code);
              $labels[$priority][$code] = $rules[$code][0] ?? $this->t('Manual review');
            }
          }
        }
      }
      if ($checked) {
        $count++;
      }
      if ($labels) {
        $groups = [];
        foreach ($priorities as $priority => $label) {
          if (isset($labels[$priority])) {
            $groups[] = $this->t('@priority — @findings', [
              '@priority' => $label,
              '@findings' => implode(', ', $labels[$priority]),
            ]);
          }
        }
        // Each visible match gets one link, even with multiple findings.
        // The source language can be unpublished or inaccessible.
        $first = reset($matches);
        $single = count($matches) === 1;
        $links = [];
        foreach ($matches as $lang => $translation) {
          $query = $filters + ['translation' => $lang];
          $links[] = [
            '#type' => 'link',
            '#title' => $single
              ? $this->t('Review @title', ['@title' => $translation->label()])
              : $this->t('Review @title (@language)', [
                '@title' => $translation->label(),
                '@language' => $translation->language()->getName(),
              ]),
            '#url' => Url::fromRoute('content_doctor.review', ['candidate' => $translation->id()], ['query' => $query]),
          ];
        }
        $languages = $single
          ? ['#plain_text' => array_key_first($matches)]
          : ['#theme' => 'item_list', '#items' => $links];
        $findings = ['#theme' => 'item_list', '#items' => $groups];
        $notices = [];
        foreach ($matches as $translation) {
          $notice = $this->trail->notice(
            $translation,
            $this->reviews->history($translation),
            $this->reviews->wasRecorded($translation),
          );
          if ($notice) {
            $notices[] = $notice;
          }
        }
        $cell = $notices ? [
          'findings' => $findings,
          'history' => $notices,
        ] : $findings;
        $rows[] = [
          ['data' => $single ? $links[0] : ['#plain_text' => $first->label()]],
          ['data' => $languages],
          $first->getRevisionId(),
          ['data' => $cell],
        ];
      }
    }
    if ($incomplete) {
      $form['limited'] = ['#plain_text' => $this->t('Some translations exceeded the 32-reference review limit. Ask an administrator for a full inventory.')];
    }
    $form['summary']['#markup'] = $this->t('<p>Checked on this page: @total. Matching items: @matches.</p>', [
      '@total' => $count,
      '@matches' => count($rows),
    ]);
    $form['results'] = [
      '#type' => 'table',
      '#attributes' => ['class' => ['content-doctor-results']],
      '#caption' => $this->t('Findings on this page'),
      '#header' => [$this->t('Content'), $this->t('Languages'), $this->t('Revision'), $this->t('Findings by priority')],
      '#rows' => $rows,
      '#empty' => $this->t('No matches on this page. Check other pages or broaden the filters.'),
    ];
    $pager = $this->pagers->getPager(0);
    if ($pager && $pager->getTotalPages() > 1) {
      $current = $pager->getCurrentPage();
      $total = $pager->getTotalPages();
      $form['pager'] = [
        '#type' => 'html_tag',
        '#tag' => 'nav',
        '#attributes' => ['aria-label' => $this->t('Diagnostic pages')],
        'position' => [
          '#plain_text' => $this->t('Page @current of @total', ['@current' => $current + 1, '@total' => $total]),
        ],
      ];
      foreach ([-1 => $this->t('Previous page'), 1 => $this->t('Next page')] as $step => $label) {
        $page = $current + $step;
        if ($page >= 0 && $page < $total) {
          $filters['page'] = $page;
          $form['pager']['page_' . $page] = [
            '#type' => 'link',
            '#weight' => $step,
            '#title' => $label,
            '#url' => Url::fromRoute('content_doctor.report', [], ['query' => $filters]),
          ];
        }
      }
    }
    return $form;
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $filters = [
      'title' => trim((string) $form_state->getValue('title')),
      'revision' => (string) $form_state->getValue('revision'),
      'rule' => $form_state->getValue('rule'),
      'severity' => $form_state->getValue('severity'),
      'embedded' => $form_state->getValue('embedded'),
    ];
    $form_state->setRedirect('content_doctor.report', [], ['query' => array_filter($filters, static fn($value) => $value !== '')]);
  }

}
