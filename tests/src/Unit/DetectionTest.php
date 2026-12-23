<?php

namespace Drupal\Tests\content_doctor\Unit;

use Drupal\content_doctor\Arcgis;
use Drupal\content_doctor\Markup;
use Drupal\Tests\UnitTestCase;

/**
 * Covers detection boundaries and conservative public map matching.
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
    $this->assertNull(Markup::extract('<iframe src="https://example.org/?%74oken=value"></iframe>'));
    $this->assertNull(Markup::extract('<iframe src="https://example.org/"></iframe><iframe></iframe>'));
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

}
