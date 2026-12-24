<?php

namespace Drupal\content_doctor\Form;

use Drupal\content_doctor\Inspector;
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
  public function __construct(protected Inspector $inspector, protected EntityTypeManagerInterface $manager, protected PagerManagerInterface $pagers) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self($container->get(Inspector::class), $container->get('entity_type.manager'), $container->get('pager.manager'));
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
    $title = trim($params->get('title', ''));
    $rule = $params->get('rule', '');
    $rules = content_doctor_guidance();
    $form['#cache']['max-age'] = 0;
    $form['#attached']['library'][] = 'content_doctor/review';
    $form['#attributes']['class'][] = 'content-doctor';
    $form['scope'] = ['#markup' => $this->t('<p>Each page checks up to 25 accessible items, including translations. Review a finding before making changes. Scanning does not save or publish content.</p>')];
    $form['filters'] = [
      '#type' => 'container',
      '#attributes' => ['class' => ['form--inline']],
    ];
    $form['filters']['title'] = [
      '#type' => 'search',
      '#title' => $this->t('Content title'),
      '#description' => $this->t('Enter part of a title or leave this blank to check all accessible titles.'),
      '#size' => 25,
      '#default_value' => $title,
    ];
    $form['filters']['rule'] = [
      '#type' => 'select',
      '#title' => $this->t('Finding'),
      '#description' => $this->t('Filter the current page of results by issue. Check the next page for more matches. Diagnostics leave your content unchanged.'),
      '#options' => array_map(static fn($entry) => $entry[0], $rules),
      '#empty_option' => $this->t('All findings'),
      '#default_value' => $rule,
    ];
    $form['filters']['actions'] = ['#type' => 'actions'];
    $form['filters']['actions']['apply'] = ['#type' => 'submit', '#value' => $this->t('Run diagnostics')];
    $form['filters']['actions']['clear'] = [
      '#type' => 'link',
      '#title' => $this->t('Reset'),
      '#url' => Url::fromRoute('content_doctor.report'),
    ];
    $storage = $this->manager->getStorage('node');
    $query = $storage->getQuery()->accessCheck(TRUE)->sort('nid', 'DESC')->pager(25, 0);
    if ($title !== '') {
      $query->condition('title', $title, 'CONTAINS');
    }
    $filters = array_intersect_key($params->all(), array_flip(['title', 'rule', 'page']));
    $count = 0;
    $rows = [];
    foreach ($storage->loadMultiple($query->execute()) as $node) {
      if (!$node->access('view')) {
        continue;
      }
      $count++;
      $labels = [];
      foreach (array_keys($node->getTranslationLanguages()) as $lang) {
        foreach ($this->inspector->review($node->getTranslation($lang)) as $finding) {
          foreach ($finding['codes'] as $code) {
            if ($rule === '' || $code === $rule) {
              $labels[$code] = $rules[$code][0] ?? $this->t('Manual review');
            }
          }
        }
      }
      if ($labels) {
        $rows[] = [
          [
            'data' => [
              '#type' => 'link',
              '#title' => $this->t('Review @title', ['@title' => $node->label()]),
              '#url' => Url::fromRoute('content_doctor.review', ['candidate' => $node->id()], ['query' => $filters]),
            ],
          ],
          ['data' => ['#plain_text' => implode(', ', $labels)]],
        ];
      }
    }
    $form['summary']['#markup'] = $this->t('<p>Checked on this page: @total. Matching items: @matches.</p>', [
      '@total' => $count,
      '@matches' => count($rows),
    ]);
    $form['results'] = [
      '#type' => 'table',
      '#caption' => $this->t('Findings on this page'),
      '#header' => [$this->t('Content'), $this->t('Findings')],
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
      'title' => trim($form_state->getValue('title')),
      'rule' => $form_state->getValue('rule'),
    ];
    $form_state->setRedirect('content_doctor.report', [], ['query' => array_filter($filters, static fn($value) => $value !== '')]);
  }

}
