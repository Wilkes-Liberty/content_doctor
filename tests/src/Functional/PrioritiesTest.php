<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\content_doctor\Inspector;
use Drupal\Tests\BrowserTestBase;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Exercises delegated settings access and priority overrides.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class PrioritiesTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['content_doctor', 'block', 'help'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Distinguishes the settings permission from access to individual findings.
   */
  public function testPriorities(): void {
    $path = 'admin/config/content/content-doctor';
    $assert = $this->assertSession();
    $this->drupalLogin($this->drupalCreateUser(['review content doctor findings', 'access help pages']));
    $this->drupalGet('admin/help/topic/content_doctor.setup');
    $assert->linkByHrefNotExists('/' . $path);
    $this->drupalGet($path);
    $assert->statusCodeEquals(403);
    $this->drupalLogin($this->drupalCreateUser([
      'administer content doctor priorities',
      'access administration pages',
      'administer modules',
      'access help pages',
    ]));
    $this->drupalGet('admin/modules');
    $assert->linkByHrefExists('/' . $path);
    $this->drupalGet('admin/help/topic/content_doctor.setup');
    $assert->linkByHrefExists('/' . $path);
    $this->drupalGet('admin/content/content-doctor');
    $assert->statusCodeEquals(403);
    $this->drupalGet('admin/config/content');
    $this->clickLink('Content Doctor priorities');
    $assert->addressEquals($path);
    $assert->elementExists('css', '.content-doctor table');
    $assert->fieldValueEquals('priorities[script][priority]', 'default');
    $assert->pageTextContains('Default (High)');
    $assert->linkNotExists('Review findings');
    $this->submitForm([
      'priorities[script][priority]' => 'medium',
      'priorities[rule_empty_link][priority]' => 'high',
    ], 'Save configuration');
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $inspector = $this->container->get(Inspector::class);
    $this->assertSame('medium', $inspector->priority('script'));
    $this->assertTrue($inspector->matches(['rule_empty_link'], '', 'high'));
    $this->assertSame(['script' => 'medium', 'rule_empty_link' => 'high'], $this->config('content_doctor.settings')->get('severity'));
    $this->config('content_doctor.settings')->set('severity.rule_inactive', 'low')->save();
    $settings['config']['content_doctor.settings']['severity']['script'] = (object) [
      'value' => 'high',
      'required' => TRUE,
    ];
    $this->writeSettings($settings);
    $this->drupalGet($path);
    $assert->pageTextContains('Managed outside this form');
    $assert->fieldValueEquals('priorities[script][priority]', 'high');
    $this->assertTrue($assert->fieldExists('priorities[script][priority]')->hasAttribute('disabled'));
    $this->submitForm(['priorities[rule_empty_link][priority]' => 'default'], 'Save configuration');
    $this->container->get('config.factory')->reset('content_doctor.settings');
    $this->assertSame(['script' => 'medium', 'rule_inactive' => 'low'], $this->config('content_doctor.settings')->get('severity'));
    $this->assertSame('medium', $inspector->priority('rule_empty_link'));
  }

}
