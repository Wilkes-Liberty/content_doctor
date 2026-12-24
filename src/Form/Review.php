<?php

namespace Drupal\content_doctor\Form;

use Drupal\content_doctor\Comparison;
use Drupal\content_doctor\Conversion;
use Drupal\content_doctor\Inspector;
use Drupal\Core\Form\FormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Drupal\node\NodeInterface;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Reviews safe diagnostics without rendering the original field or its URL.
 */
final class Review extends FormBase {

  /**
   * Constructs the review form.
   */
  public function __construct(protected Inspector $inspector, protected Conversion $conversion) {}

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new self($container->get(Inspector::class), $container->get(Conversion::class));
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
    $filters = array_intersect_key($this->getRequest()->query->all(), array_flip(['page', 'title', 'rule']));
    $form['return'] = [
      '#type' => 'link',
      '#title' => $this->t('Back to Content Doctor'),
      '#url' => Url::fromRoute('content_doctor.report', [], ['query' => $filters]),
    ];
    $form['heading'] = ['#markup' => $this->t('<h2>@title</h2>', ['@title' => $candidate->label()])];
    $rules = content_doctor_guidance();
    $rows = [];
    foreach (array_keys($candidate->getTranslationLanguages()) as $language) {
      $translation = $candidate->getTranslation($language);
      foreach ($this->inspector->review($translation) as $finding) {
        $field = $finding['label'] ?? $translation->getFieldDefinition($finding['field'])->getLabel();
        if (isset($finding['parent_field'])) {
          $field = $this->t('@parent, paragraph @position, @child', [
            '@parent' => $translation->getFieldDefinition($finding['parent_field'])->getLabel(),
            '@position' => $finding['position'],
            '@child' => $field,
          ]);
        }
        foreach ($finding['codes'] as $code) {
          [$label, $advice] = $rules[$code] ?? [$this->t('Manual review'), $this->t('Ask the content owner.')];
          $rows[] = [
            $this->t('@field (@language), item @number, @property', [
              '@field' => $field,
              '@language' => $language,
              '@number' => $finding['delta'] + 1,
              '@property' => $finding['property'],
            ]),
            $this->t('<strong>@label</strong><br>@advice', ['@label' => $label, '@advice' => $advice]),
          ];
        }
      }
    }
    $form['findings'] = [
      '#type' => 'table',
      '#header' => [$this->t('Location'), $this->t('Finding and recommendation')],
      '#rows' => $rows,
      '#empty' => $this->t('No current findings in fields you can view.'),
    ];
    $edit = $candidate->toUrl('edit-form');
    if ($edit->access()) {
      $form['edit'] = ['#type' => 'link', '#title' => $this->t('Edit content'), '#url' => $edit];
    }
    $plan = $this->conversion->plan($candidate);
    if (!$plan) {
      if ($rows) {
        $form['manual'] = ['#markup' => $this->t('<p>Manual review required. Guided conversion needs a single approved map, an empty Visualization field and permission to create a moderated draft.</p>')];
      }
      return $form;
    }
    if (!Comparison::bind($form, $form_state, $plan['digest'])) {
      return $form;
    }
    $form_state->set('id', (int) $candidate->id());
    $text = $form_state->get('preview');
    $current = [
      'source' => [
        '#markup' => $this->t('<p>@source contains an embedded map. Review the published page to check its tools and layers.</p>', [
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
        '#description' => $this->t('Describe the key findings for readers who cannot use the interactive map.'),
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
      $form_state->set('preview', trim($form_state->getValue('alternative')))->setRebuild();
      return;
    }
    if (!isset($form['actions']['save']) || !$this->conversion->save($form_state->get('id'), $form_state->get('digest'), $form_state->get('preview'))) {
      $this->messenger()->addWarning($this->t('The source, approval, permissions or validation changed. No draft was saved. Review the current page again.'));
    }
    else {
      $this->messenger()->addStatus($this->t('Unpublished draft saved. Review the new revision before publishing.'));
    }
    $form_state->setRedirect('content_doctor.report');
  }

}
