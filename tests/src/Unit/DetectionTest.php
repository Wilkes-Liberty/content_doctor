<?php

namespace Drupal\Tests\content_doctor\Unit;

use Drupal\content_doctor\Arcgis;
use Drupal\content_doctor\Markup;
use Drupal\content_doctor\Plugin\RuleInterface;
use Drupal\Tests\UnitTestCase;

/**
 * Covers detection boundaries and conservative native viewer matching.
 *
 * @group content_doctor
 */
#[\PHPUnit\Framework\Attributes\Group('content_doctor')]
final class DetectionTest extends UnitTestCase {

  /**
   * Distinguishes active markup from text alternatives and prose.
   */
  public function testFindings(): void {
    $this->assertFalse(Markup::hasCode('<p>Read about &lt;script&gt;</p>'));
    $this->assertTrue(Markup::hasCode('<a href="java&#x09;script:void(0)">Text</a>'));
    $this->assertTrue(Markup::hasCode('<div ONCLICK="example">Text</div>'));
    $this->assertTrue(Markup::hasCode('<?php example ?>'));
    $this->assertSame(['alternative'], Markup::findings('<img>'));
    $this->assertSame([], Markup::findings('<img alt="">'));
    // Outdated markup needs editorial attention but runs no code.
    foreach (['<center>Text</center>', '<p align="left">Text</p>', '<table bgcolor="#fff"></table>'] as $outdated) {
      $this->assertSame(['deprecated'], Markup::findings($outdated));
      $this->assertFalse(Markup::hasCode($outdated));
    }
    $this->assertSame([], Markup::findings('<div data-align="left" class="center">Text</div>'));
    $this->assertTrue(Markup::hasCode('<applet code="example"></applet>'));
    $this->assertTrue(Markup::hasCode('<object data="example.swf"></object>'));
    $this->assertTrue(Markup::hasCode('<embed src="example.swf">'));
    $this->assertSame(['deprecated'], Markup::findings('<marquee>News</marquee>'));
    // Descriptions are never followed as URLs.
    $this->assertSame([], Markup::findings('<img alt="Data: annual totals"><p title="JavaScript: a primer">Text</p>'));
    $this->assertSame([], Markup::findings('<table aria-label="Data: by state" summary="Data: 2024"></table>'));
    foreach (['src', 'href', 'action', 'formaction', 'poster', 'xlink:href', 'data-url'] as $name) {
      $this->assertSame(['scheme'], Markup::findings('<div ' . $name . '="data:text/html,x"></div>'));
    }
    foreach ([
      '<video poster="http://example.org/a.png"></video>',
      '<form action="http://example.org/"></form>',
      '<img alt="" srcset="/a.png 1x, http://example.org/b.png 2x">',
    ] as $insecure) {
      $this->assertSame(['http'], Markup::findings($insecure));
    }
    $this->assertNull(Markup::extract('<iframe src="https://example.org/?%74oken=value"></iframe>'));
    $this->assertNull(Markup::extract('<iframe src="https://example.org/"></iframe><iframe></iframe>'));
  }

  /**
   * Distinguishes embedded resources from ordinary navigation.
   */
  public function testRemoteResources(): void {
    $this->assertSame([], Markup::findings('<a href="https://example.org/">Guide</a>'));
    $this->assertSame(['remote'], Markup::findings('<img alt="" src="//example.org/chart.png">'));
    $stylesheet = Markup::findings('<link rel="stylesheet" href="https://example.org/site.css">');
    $this->assertContains('remote', $stylesheet);
    $this->assertContains('style', $stylesheet);
    $this->assertEqualsCanonicalizing(['object', 'remote'], Markup::findings('<object data="//example.org/widget.swf"></object>'));
    $this->assertContains('frame_label', Markup::findings('<iframe title=" " src="/map"></iframe>'));
    $this->assertSame(['iframe'], Markup::findings('<iframe title="Park" src="/map"></iframe>'));
    $this->assertContains('scheme', Markup::findings('<img alt="" srcset="/a 1x, data:image/png,x 2x">'));
    $this->assertFalse(Markup::hasCode('<img alt="Lake" src="https://example.org/lake.jpg">'));
  }

  /**
   * Both filters must apply to the same code on mixed-content fields.
   */
  public function testSeverityFilter(): void {
    $codes = Markup::findings('<script>sample</script><img>');
    $this->assertTrue(Markup::matches($codes, 'script', 'high'));
    $this->assertTrue(Markup::matches($codes, 'alternative', 'medium'));
    $this->assertFalse(Markup::matches($codes, 'alternative', 'high'));
    $this->assertFalse(Markup::matches($codes, '', 'low'));
    $this->assertTrue(Markup::matches(['custom'], '', 'medium'));
    $this->assertSame('low', Markup::severity('deprecated'));
    $this->assertSame('medium', Markup::severity('remote'));
    $this->assertSame('medium', Markup::severity('rule_empty_link'));
  }

  /**
   * Includes plugin matches without retaining or fetching field text.
   */
  public function testPluginFindings(): void {
    $match = $this->createMock(RuleInterface::class);
    $match->method('matches')->willReturn(TRUE);
    $this->assertSame(['rule_empty_link'], Markup::findings('<p>Guide</p>', ['rule_empty_link' => $match]));
    $skip = $this->createMock(RuleInterface::class);
    $skip->method('matches')->willReturn(FALSE);
    $this->assertSame([], Markup::findings('<p>Guide</p>', ['rule_empty_link' => $skip]));
  }

  /**
   * Keeps the existing format and rejects an outdated approval.
   */
  public function testReplacement(): void {
    $item = ['value' => '<iframe></iframe>', 'format' => 'basic'];
    $digest = hash('sha256', $item['value']);
    $clean = Markup::replacement($item, $digest, 'Read the guide');
    $this->assertSame('basic', $clean['format']);
    $this->assertSame('Read the guide', $clean['value']);
    $this->expectException(\InvalidArgumentException::class);
    Markup::replacement($clean, $digest, '');
  }

  /**
   * Checks exact map views and rejects ambiguous applications and lookalikes.
   */
  public function testMap(): void {
    $id = str_repeat('a', 32);
    $url = 'https://www.arcgis.com/apps/mapviewer/index.html?webmap=' . $id;
    $this->assertSame($id, Arcgis::map($url));
    $this->assertNull(Arcgis::map($url . '&webmap=' . $id));
    $this->assertNull(Arcgis::map(str_replace('arcgis.com', 'arcgis.com.example.org', $url)));
    $this->assertNull(Arcgis::map(str_replace('mapviewer', 'dashboards', $url)));
    $this->assertSame('-3,1,5,7', Arcgis::extent($url . '&extent=-3,1,5,7', $id));
    $this->assertSame('', Arcgis::extent($url . '&extent=0,0,5,94', $id));
  }

  /**
   * Checks native scene paths and rejects ambiguous IDs and applications.
   */
  public function testScene(): void {
    $id = str_repeat('b', 32);
    $url = 'https://www.arcgis.com/home/webscene/viewer.html?webscene=' . $id;
    $this->assertSame($id, Arcgis::scene($url));
    $this->assertNull(Arcgis::map($url));
    $this->assertNull(Arcgis::scene($url . '&webscene=' . $id));
    $this->assertNull(Arcgis::scene($url . '&%77ebscene=' . $id));
    $this->assertNull(Arcgis::scene(str_replace('/home/webscene/viewer.html', '/apps/instant/3dviewer/index.html', $url)));
    $this->assertNull(Arcgis::scene(str_replace('arcgis.com', 'arcgis.com.example.org', $url)));
    $this->assertTrue(Arcgis::isOnline('https://EXPERIENCE.ARCGIS.COM./experience/' . $id));
    $this->assertFalse(Arcgis::isOnline('https://arcgis.com.example.org/'));
  }

}
