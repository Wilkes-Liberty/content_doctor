<?php

declare(strict_types=1);

namespace Drupal\Tests\content_doctor\Functional;

use Drupal\Tests\BrowserTestBase;
use Drupal\user\Entity\Role;
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\Attributes\RunTestsInSeparateProcesses;

/**
 * Checks Help, optional Tour and stylesheet rules for keyboard and 320px use.
 *
 * @group content_doctor
 */
#[Group('content_doctor')]
#[RunTestsInSeparateProcesses]
final class GuideAndViewportTest extends BrowserTestBase {

  /**
   * {@inheritdoc}
   */
  protected static $modules = ['block', 'help', 'content_doctor'];

  /**
   * {@inheritdoc}
   */
  protected $defaultTheme = 'stark';

  /**
   * Help, tours and styles never save content and stay usable at 320px.
   */
  public function testHelpTourAndStyles(): void {
    $this->drupalPlaceBlock('system_main_block');
    $this->drupalCreateContentType(['type' => 'article']);
    $node = $this->drupalCreateNode([
      'type' => 'article',
      'title' => 'Trail map',
      'status' => 1,
      'body' => ['value' => '<img><iframe title="Park" src="/map"></iframe>'],
    ]);
    $revision = $node->getRevisionId();
    $reviewer = $this->drupalCreateUser([
      'access content',
      'review content doctor findings',
      'access help pages',
    ]);
    $this->drupalLogin($reviewer);
    $this->drupalGet('admin/help/topic/content_doctor.setup');
    $assert = $this->assertSession();
    $assert->statusCodeEquals(200);
    $assert->pageTextContains('Running diagnostics leaves your content unchanged');
    $assert->pageTextContains('never saves a correction');
    $assert->pageTextContains('Approval never publishes');
    $assert->pageTextContains('Unpublished translations stay off the report');
    $this->drupalGet('admin/content/content-doctor');
    $assert->elementExists('css', '.content-doctor-filters');
    $assert->linkExists('Review Trail map');
    $module = $this->container->get('extension.list.module')->getPath('content_doctor');
    $report = file_get_contents($module . '/css/content-doctor.css');
    $this->assertNotFalse($report);
    $this->assertStringContainsString(':focus-visible', $report);
    $this->assertStringContainsString('outline: 2px solid #005ea2', $report);
    $this->assertStringContainsString('@media (max-width: 20rem)', $report);
    $this->assertStringContainsString('.content-doctor-filters', $report);
    $this->assertStringContainsString('flex-direction: column', $report);
    $comparison = file_get_contents($module . '/css/comparison.css');
    $this->assertNotFalse($comparison);
    $this->assertStringContainsString('@media (prefers-reduced-motion: reduce)', $comparison);
    $this->assertStringContainsString('position: static', $comparison);
    if ($this->container->get('extension.list.module')->exists('tour')) {
      $this->container->get('module_installer')->install(['tour']);
      $this->container->get('config.installer')->installOptionalConfig(NULL, ['module' => 'content_doctor']);
      $roles = $reviewer->getRoles(TRUE);
      Role::load(reset($roles))->grantPermission('access tour')->save();
      $this->drupalLogin($reviewer);
      $this->drupalGet('admin/content/content-doctor');
      $assert->responseContains('Narrow the list');
      $this->drupalGet('admin/content/content-doctor/' . $node->id());
      $assert->responseContains('Check the field and source');
      $assert->buttonNotExists('Save unpublished draft');
    }
    $this->assertEquals($revision, $this->container->get('entity_type.manager')->getStorage('node')->loadUnchanged($node->id())->getRevisionId());
  }

}
