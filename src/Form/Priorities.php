<?php

declare(strict_types=1);

namespace Drupal\content_doctor\Form;

use Drupal\content_doctor\Guidance;
use Drupal\content_doctor\Inspector;
use Drupal\content_doctor\Markup;
use Drupal\Core\Config\ConfigFactoryInterface;
use Drupal\Core\Config\TypedConfigManagerInterface;
use Drupal\Core\Form\ConfigFormBase;
use Drupal\Core\Form\FormStateInterface;
use Drupal\Core\Url;
use Symfony\Component\DependencyInjection\ContainerInterface;

/**
 * Sets review priorities without modifying content or running diagnostics.
 */
final class Priorities extends ConfigFormBase {

  /**
   * Constructs the review priorities form.
   */
  public function __construct(
    ConfigFactoryInterface $config_factory,
    TypedConfigManagerInterface $typedConfigManager,
    protected Guidance $guidance,
    protected Inspector $inspector,
  ) {
    parent::__construct($config_factory, $typedConfigManager);
  }

  /**
   * {@inheritdoc}
   */
  public static function create(ContainerInterface $container): static {
    return new static(
      $container->get('config.factory'),
      $container->get('config.typed'),
      $container->get(Guidance::class),
      $container->get(Inspector::class),
    );
  }

  /**
   * {@inheritdoc}
   */
  public function getFormId(): string {
    return 'content_doctor_priorities';
  }

  /**
   * {@inheritdoc}
   */
  protected function getEditableConfigNames(): array {
    return ['content_doctor.settings'];
  }

  /**
   * {@inheritdoc}
   */
  public function buildForm(array $form, FormStateInterface $form_state): array {
    $active = $this->configFactory()->get('content_doctor.settings');
    $options = $this->guidance->priorities();
    $form['#attached']['library'][] = 'content_doctor/review';
    $form['#attributes']['class'][] = 'content-doctor';
    $form['intro'] = [
      '#markup' => $this->t('Choose which findings to review first. Changing a priority affects reports and inventory filters across the site. Reviewers must rescan affected findings before approval. All checks stay active and content stays unchanged.'),
    ];
    $form['priorities'] = [
      '#type' => 'table',
      '#header' => [$this->t('Finding'), $this->t('Review priority')],
      '#empty' => $this->t('No findings are available.'),
    ];
    foreach ($this->guidance->labels() as $code => [$label]) {
      $managed = $active->hasOverrides('severity.' . $code);
      $default = $options[Markup::severity($code)];
      $form['priorities'][$code]['finding'] = [
        '#markup' => $this->t('@label<br><code>@code</code>', ['@label' => $label, '@code' => $code]),
      ];
      $form['priorities'][$code]['priority'] = [
        '#type' => 'select',
        '#title' => $this->t('Review priority for @label (@code)', ['@label' => $label, '@code' => $code]),
        '#title_display' => 'invisible',
        '#options' => ['default' => $this->t('Default (@priority)', ['@priority' => $default])] + $options,
        '#default_value' => $active->get('severity.' . $code) === NULL ? 'default' : $this->inspector->priority($code),
        '#disabled' => $managed,
        '#description' => $managed ? $this->t('Managed outside this form. Contact your site administrator to change this priority.') : '',
      ];
    }
    $report = Url::fromRoute('content_doctor.report');
    $form['report'] = [
      '#type' => 'link',
      '#title' => $this->t('Review findings'),
      '#url' => $report,
      '#access' => $report->access($this->currentUser(), TRUE),
    ];
    return parent::buildForm($form, $form_state);
  }

  /**
   * {@inheritdoc}
   */
  public function submitForm(array &$form, FormStateInterface $form_state): void {
    $settings = $this->config('content_doctor.settings');
    $active = $this->configFactory()->get('content_doctor.settings');
    // Retain priorities for rules that are temporarily unavailable.
    $priorities = $settings->get('severity') ?? [];
    foreach (array_keys($this->guidance->labels()) as $code) {
      $choice = $form_state->getValue(['priorities', $code, 'priority']);
      if ($active->hasOverrides('severity.' . $code) || $choice === NULL) {
        continue;
      }
      if ($choice === 'default') {
        unset($priorities[$code]);
      }
      else {
        $priorities[$code] = $choice;
      }
    }
    $settings->set('severity', $priorities)->save();
    parent::submitForm($form, $form_state);
  }

}
